<?php

use Tangible\Connect\Connect;
use Tangible\Connect\Identity;
use Tangible\Connect\SiteConnection;

/**
 * The site's connection, wp-admin side: start, return (exchange and confirm),
 * the verify endpoint, disconnect. tangible.one is faked at the HTTP layer.
 * Ported from the framework's Connect_TestCase, with the cases after it.
 */
class SiteConnectionTest extends WP_UnitTestCase {

  const TOKEN = 'tgo_site_AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';
  const CODE  = 'tgo_code_BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB';

  private array $requests = [];
  private int $admin;
  private SiteConnection $site;

  function setUp(): void {
    parent::setUp();
    $this->requests = [];
    $this->admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
    if ( is_multisite() ) grant_super_admin( $this->admin );
    wp_set_current_user( $this->admin );
    $this->site = $this->register( 'site-a' )->site();
  }

  function tearDown(): void {
    $_GET = $_REQUEST = [];
    parent::tearDown();
  }

  private function register( string $slug ): Connect {
    return Connect::register( connect_test_plugin( $slug ), [ 'identity' => Identity::siteConnection() ] );
  }

  /** What the framework stores, and this package with it. */
  private function stored( $state ): void {
    update_option( 'tangible_connect_site', $state, false );
  }

  /** $routes: path suffix => [code, body]. Records url and args. */
  private function fake_platform( array $routes ): void {
    add_filter( 'pre_http_request', function ( $pre, $args, $url ) use ( $routes ) {
      $this->requests[] = [ 'url' => $url, 'args' => $args ];
      foreach ( $routes as $suffix => [ $code, $body ] ) {
        if ( str_ends_with( strtok( $url, '?' ), $suffix ) ) {
          return [ 'response' => [ 'code' => $code ], 'body' => wp_json_encode( $body ), 'headers' => [] ];
        }
      }
      return new WP_Error( 'http', 'no route ' . $url );
    }, 10, 3 );
  }

  private function as_public_site(): void {
    add_filter( 'tangible_connect_is_local_site', '__return_false' );
  }

  private function as_local_site(): void {
    add_filter( 'tangible_connect_is_local_site', '__return_true' );
  }

  /** The authorize URL's query. */
  private function start(): array {
    parse_str( (string) wp_parse_url( $this->site->start( $this->admin, admin_url( 'admin.php?page=x' ), 'site-a' ), PHP_URL_QUERY ), $q );
    return $q;
  }

  private function return_with( array $q, array $query = [] ): array {
    return $this->site->handleReturn( $this->admin, $query + [ 'state' => $q['state'], 'code' => self::CODE ] );
  }

  private function challenge_for( string $verifier ): string {
    return rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' );
  }

  private function call( string $method, ...$args ) {
    return ( new ReflectionMethod( SiteConnection::class, $method ) )->invoke( $this->site, ...$args );
  }

  // ── start ────────────────────────────────────────────────────────────────

  function test_pkce_challenge_matches_rfc_7636() {
    $this->assertSame( 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM',
      $this->call( 'challenge', 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk' ) );
  }

  function test_start_sends_an_authorize_url_bound_to_this_site_and_user() {
    $url = $this->site->start( $this->admin, admin_url(), 'site-a' );
    parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
    $this->assertStringStartsWith( 'https://tangible.one/connect/authorize?', $url );
    $this->assertSame( site_url(), $q['site_url'] );
    $this->assertSame( 'S256', $q['code_challenge_method'] );
    $this->assertStringStartsWith( site_url( '/wp-admin/admin-post.php' ), $q['redirect_uri'] );
    // The verifier never leaves the site; only its challenge does.
    $flow = get_transient( 'tangible_wp_connect_flow_' . $this->admin );
    $this->assertSame( $this->challenge_for( $flow['verifier'] ), $q['code_challenge'] );
    $this->assertStringNotContainsString( $flow['verifier'], $url );
  }

  function test_approval_and_exchange_use_the_same_platform() {
    $origin = $this->call( 'origin', 'https://api.staging.tangible.one/api/edd' );
    $this->assertSame( 'https://api.staging.tangible.one', $origin );
    $this->assertSame( 'https://staging.tangible.one', $this->call( 'appFor', $origin ) );
    $this->assertSame( 'https://dev-site.tangible.one', $this->call( 'appFor', 'https://dev-site.tangible.one' ) );
    $this->assertSame( '', $this->call( 'origin', 'not a url' ) );
    $this->assertSame( $this->call( 'appFor', $this->call( 'apiBase' ) ), $this->call( 'appBase' ) );
  }

  // ── return ───────────────────────────────────────────────────────────────

  function test_return_refuses_a_wrong_state_and_another_user() {
    $q = $this->start();
    $this->fake_platform( [] );
    $this->assertSame( 'error', $this->return_with( $q, [ 'state' => 'nope' ] )['status'] );
    $other = self::factory()->user->create( [ 'role' => 'administrator' ] );
    $this->assertSame( 'error', $this->site->handleReturn( $other, [ 'state' => $q['state'], 'code' => self::CODE ] )['status'] );
    $this->assertCount( 0, $this->requests );
  }

  function test_return_ignores_fields_that_are_not_text() {
    $q = $this->start();
    $this->fake_platform( [] );
    $this->assertSame( 'error', $this->return_with( $q, [ 'state' => [ 'x' ] ] )['status'] );
    $this->assertSame( 'error', $this->return_with( $q, [ 'code' => [ 'x' ] ] )['status'] );
    $this->assertCount( 0, $this->requests );
  }

  function test_a_full_return_exchanges_server_side_stores_the_token_and_confirms() {
    $this->as_public_site();
    $q = $this->start();
    $this->fake_platform( [
      '/api/v1/connect/exchange' => [ 200, [ 'status' => 'pending', 'token' => self::TOKEN,
        'account' => [ 'name' => 'Acme', 'owner_email_masked' => 'o***@acme.example' ] ] ],
      '/api/v1/connect/confirm'  => [ 200, [ 'status' => 'active' ] ],
    ] );
    $connected = did_action( 'tangible_connect_connected' );
    $result = $this->return_with( $q );
    $this->assertSame( [ 'connected', admin_url( 'admin.php?page=x' ) ], [ $result['status'], $result['return_to'] ] );
    $this->assertTrue( $this->site->isConnected() );
    $this->assertTrue( $this->site->isVerified() );
    $this->assertSame( 'Acme', $this->site->accountName() );
    $this->assertSame( 'o***@acme.example', $this->site->accountEmail() );
    $this->assertSame( $connected + 1, did_action( 'tangible_connect_connected' ) );

    [ $exchange, $confirm ] = $this->requests;
    $sent = json_decode( $exchange['args']['body'], true );
    $this->assertSame( self::CODE, $sent['code'] );
    $this->assertSame( wp_get_environment_type(), $sent['environment_type'] );
    $this->assertSame( $q['redirect_uri'], $sent['redirect_uri'] );
    $this->assertSame( $this->challenge_for( $sent['code_verifier'] ), $q['code_challenge'] );
    // Verified TLS, and the token only ever in a header.
    foreach ( $this->requests as $r ) {
      $this->assertNotSame( false, $r['args']['sslverify'] ?? true );
      $this->assertStringNotContainsString( self::TOKEN, $r['url'] );
      $this->assertStringNotContainsString( self::TOKEN, (string) $r['args']['body'] );
    }
    $this->assertSame( self::TOKEN, $confirm['args']['headers']['X-Tangible-Site-Token'] );
    // Single use: replaying the redirect does nothing.
    $this->assertSame( 'error', $this->return_with( $q )['status'] );
  }

  function test_an_unverified_site_is_connected() {
    $this->as_public_site();
    $q = $this->start();
    $this->fake_platform( [
      '/api/v1/connect/exchange' => [ 200, [ 'status' => 'unverified', 'token' => self::TOKEN ] ],
      '/api/v1/connect/confirm'  => [ 200, [ 'status' => 'unverified', 'error' => 'verification_failed', 'reason' => 'unreachable' ] ],
    ] );
    $this->assertSame( 'connected', $this->return_with( $q )['status'] );
    $this->assertTrue( $this->site->isConnected() );
    $this->assertFalse( $this->site->isVerified() );
    $this->assertSame( self::TOKEN, $this->site->token() );
    $this->assertSame( 'unreachable', get_option( 'tangible_connect_site' )['verify_error'] );
  }

  function test_a_cancelled_grant_stores_nothing() {
    $q = $this->start();
    $this->fake_platform( [] );
    $result = $this->return_with( $q, [ 'error' => 'access_denied' ] );
    $this->assertSame( [ 'denied', admin_url( 'admin.php?page=x' ) ], [ $result['status'], $result['return_to'] ] );
    $this->assertFalse( get_option( 'tangible_connect_site' ) );
    $this->assertCount( 0, $this->requests );
  }

  function test_a_refused_or_failed_exchange_stores_nothing() {
    $q = $this->start();
    $this->fake_platform( [ '/api/v1/connect/exchange' => [ 400, [ 'error' => 'invalid_grant' ] ] ] );
    $this->assertSame( 'error', $this->return_with( $q )['status'] );
    remove_all_filters( 'pre_http_request' );
    $q = $this->start();
    $this->fake_platform( [] );   // unreachable
    $this->assertSame( 'error', $this->return_with( $q )['status'] );
    $this->assertFalse( get_option( 'tangible_connect_site' ) );
  }

  function test_a_connection_revoked_during_confirm_is_not_kept() {
    $this->as_public_site();
    $q = $this->start();
    $this->fake_platform( [
      '/api/v1/connect/exchange' => [ 200, [ 'status' => 'unverified', 'token' => self::TOKEN ] ],
      '/api/v1/connect/confirm'  => [ 401, [ 'error' => 'connection_revoked' ] ],
    ] );
    $this->assertSame( 'error', $this->return_with( $q )['status'] );
    $this->assertFalse( $this->site->isConnected() );
  }

  function test_a_local_site_is_connected_without_ever_asking_to_verify() {
    $this->as_local_site();
    $q = $this->start();
    // An older server's `pending` reads as unverified.
    $this->fake_platform( [ '/api/v1/connect/exchange' => [ 200, [ 'status' => 'pending', 'token' => self::TOKEN ] ] ] );
    $this->assertSame( 'connected', $this->return_with( $q )['status'] );
    $this->assertCount( 1, $this->requests, 'no confirm call' );
    $this->assertSame( 'unverified', get_option( 'tangible_connect_site' )['status'] );
  }

  // ── what is stored, shared with the framework ────────────────────────────

  function test_connected_means_unverified_or_active_including_a_legacy_pending_state() {
    foreach ( [ 'pending' => [ true, false ], 'unverified' => [ true, false ], 'active' => [ true, true ], 'revoked' => [ false, false ], '' => [ false, false ] ] as $status => [ $connected, $verified ] ) {
      $this->stored( [ 'token' => self::TOKEN, 'status' => $status ] );
      $this->assertSame( [ $connected, $verified ], [ $this->site->isConnected(), $this->site->isVerified() ], "status '$status'" );
      $this->assertSame( $connected ? self::TOKEN : '', $this->site->token() );
    }
  }

  function test_it_reads_a_connection_the_framework_stored() {
    $this->stored( [ 'token' => self::TOKEN, 'status' => 'active', 'site_url' => site_url(), 'account_name' => 'Acme',
      'owner_email_masked' => 'o***@acme.example', 'connected_at' => 1, 'connected_by' => 1, 'verified_at' => 1 ] );
    $this->assertTrue( $this->register( 'site-a' )->isConnected() );
    $this->assertSame( self::TOKEN, $this->site->token() );
    $this->assertSame( 'Acme', $this->site->accountName() );
  }

  function test_a_damaged_option_reads_as_not_connected() {
    foreach ( [ 'x', [], 5, [ 'token' => 5, 'status' => 'active' ], [ 'token' => 'short', 'status' => 'active' ],
      [ 'token' => self::TOKEN ], [ 'token' => self::TOKEN, 'status' => [ 'active' ] ] ] as $damaged ) {
      $this->stored( $damaged );
      $this->assertFalse( $this->site->isConnected(), wp_json_encode( $damaged ) );
      $this->assertFalse( $this->site->isVerified() );
      $this->assertSame( '', $this->site->token() );
      $this->assertSame( '', $this->site->accountName() );
    }
  }

  // ── what the account already answered ────────────────────────────────────

  private function connect_with_answers( array $ask ): void {
    $this->as_local_site();
    $q = $this->start();
    $this->fake_platform( [ '/api/v1/connect/exchange' => [ 200, [ 'status' => 'unverified', 'token' => self::TOKEN,
      'onboarding' => [ 'accountId' => 'a1', 'ask' => $ask ] ] ] ] );
    $this->assertSame( 'connected', $this->return_with( $q )['status'] );
  }

  function test_the_account_answers_arrive_with_the_exchange() {
    $this->connect_with_answers( [ 'telemetry_extended' => 'ask', 'marketing' => 'skip' ] );
    $this->assertTrue( $this->site->accountHasAnswered( 'marketing' ) );
    $this->assertFalse( $this->site->accountHasAnswered( 'telemetry_extended' ) );
  }

  function test_the_account_answers_can_arrive_with_confirm() {
    $this->as_public_site();
    $q = $this->start();
    $this->fake_platform( [
      '/api/v1/connect/exchange' => [ 200, [ 'status' => 'unverified', 'token' => self::TOKEN ] ],
      '/api/v1/connect/confirm'  => [ 200, [ 'status' => 'active', 'onboarding' => [ 'ask' => [ 'marketing' => 'skip' ] ] ] ],
    ] );
    $this->return_with( $q );
    $this->assertTrue( $this->site->accountHasAnswered( 'marketing' ) );
  }

  function test_account_answers_are_forgotten_with_the_connection() {
    $this->connect_with_answers( [ 'marketing' => 'skip' ] );
    // What the framework does when it disconnects.
    delete_option( 'tangible_connect_site' );
    do_action( 'tangible_connect_cleared' );
    $this->assertFalse( $this->site->accountHasAnswered( 'marketing' ) );
    $this->assertFalse( get_option( 'tangible_connect_account_answers' ) );
  }

  function test_one_accounts_answers_never_speak_for_another() {
    $this->connect_with_answers( [ 'marketing' => 'skip' ] );
    // Replaced by the framework while this package wasn't loaded to hear of it.
    $this->stored( [ 'token' => str_replace( 'A', 'C', self::TOKEN ), 'status' => 'active' ] );
    $this->assertFalse( $this->site->accountHasAnswered( 'marketing' ) );
  }

  // ── verification ─────────────────────────────────────────────────────────

  function test_local_hosts() {
    foreach ( [ 'localhost', 'shop.local', 'site.test', 'a.localhost', 'box.internal', 'nas.lan', 'pi.home.arpa', 'x.ddev.site',
      '127.0.0.1', '10.1.2.3', '192.168.0.10', '172.16.0.1', '169.254.1.1', '[::1]', 'fe80::1', 'fd00::1' ] as $host ) {
      $this->assertTrue( $this->call( 'isLocalHost', $host ), $host );
    }
    foreach ( [ 'example.com', 'tangible.one', 'local.example.com', 'testsite.com', '8.8.8.8', '2606:4700::1', '' ] as $host ) {
      $this->assertFalse( $this->call( 'isLocalHost', $host ), $host );
    }
  }

  private function verify( string $challenge ): WP_REST_Response {
    $request = new WP_REST_Request( 'POST', '/tangible/v1/connect/verify' );
    $request->set_param( 'challenge', $challenge );
    return rest_do_request( $request );
  }

  function test_the_verify_address_answers_only_while_unverified_with_the_proof() {
    wp_set_current_user( 0 );   // tangible.one is the caller
    foreach ( [ 'pending', 'unverified' ] as $status ) {
      $this->stored( [ 'token' => self::TOKEN, 'status' => $status ] );
      $response = $this->verify( 'ChallengeChallenge42' );
      $this->assertSame( 200, $response->get_status(), $status );
      $this->assertSame( hash_hmac( 'sha256', 'ChallengeChallenge42', hash( 'sha256', self::TOKEN ) ), $response->get_data()['proof'] );
      $this->assertStringNotContainsString( self::TOKEN, wp_json_encode( $response->get_data() ) );
    }
    $this->assertSame( 400, $this->verify( 'x' )->get_status() );
    $this->stored( [ 'token' => self::TOKEN, 'status' => 'active' ] );
    $this->assertSame( 404, $this->verify( 'ChallengeChallenge42' )->get_status() );
  }

  function test_site_gate_lets_only_the_verify_address_through() {
    $bypass = function ( string $path ): bool {
      $_SERVER['REQUEST_URI'] = $path;
      return apply_filters( 'tangible_site_gate_bypass', false );
    };
    $before = $_SERVER['REQUEST_URI'] ?? '';
    $this->assertTrue( $bypass( '/wp-json/tangible/v1/connect/verify' ) );
    $this->assertFalse( $bypass( '/wp-json/tangible/v1/connect/verify/more' ) );
    $this->assertFalse( $bypass( '/wp-json/wp/v2/users' ) );
    $this->assertTrue( apply_filters( 'tangible_site_gate_bypass', true ), 'an open gate stays open' );
    $_SERVER['REQUEST_URI'] = $before;
  }

  // ── disconnect ───────────────────────────────────────────────────────────

  function test_disconnect_revokes_server_side_then_clears_even_if_that_fails() {
    $this->stored( [ 'token' => self::TOKEN, 'status' => 'active' ] );
    $this->fake_platform( [] );   // every call fails
    $cleared = did_action( 'tangible_connect_cleared' );
    $this->site->disconnect();
    $this->assertFalse( get_option( 'tangible_connect_site' ) );
    $this->assertSame( $cleared + 1, did_action( 'tangible_connect_cleared' ) );
    $this->assertStringEndsWith( '/api/v1/connect/disconnect', $this->requests[0]['url'] );
    $this->assertSame( self::TOKEN, $this->requests[0]['args']['headers']['X-Tangible-Site-Token'] );
  }

  function test_disconnecting_an_unconnected_site_contacts_nobody() {
    $this->fake_platform( [] );
    $this->site->disconnect();
    $this->assertCount( 0, $this->requests );
  }

  // ── the links and their handlers ─────────────────────────────────────────

  /** Follow one of the package's links. Returns where it redirects. */
  private function follow( string $url ): string {
    parse_str( (string) wp_parse_url( html_entity_decode( $url ), PHP_URL_QUERY ), $_GET );
    $_REQUEST = $_GET;
    $to = '';
    $stop = function ( $location ) use ( &$to ) {
      $to = $location;
      throw new RuntimeException( 'redirected' );
    };
    add_filter( 'wp_redirect', $stop );
    try {
      do_action( 'admin_post_' . $_GET['action'] );
    } catch ( RuntimeException $e ) {
      if ( 'redirected' !== $e->getMessage() ) throw $e;
    } finally {
      remove_filter( 'wp_redirect', $stop );
    }
    return $to;
  }

  function test_the_start_link_leads_to_tangible_one_and_back_to_where_it_was() {
    $this->as_local_site();
    $this->fake_platform( [ '/api/v1/connect/exchange' => [ 200, [ 'status' => 'unverified', 'token' => self::TOKEN ] ] ] );
    $back = admin_url( 'admin.php?page=site-a-setup' );
    $to = $this->follow( $this->site->startUrl( $back, 'site-a' ) );
    $this->assertStringStartsWith( 'https://tangible.one/connect/authorize?', $to );
    $this->assertCount( 0, $this->requests, 'nothing is sent before the person approves' );

    parse_str( (string) wp_parse_url( $to, PHP_URL_QUERY ), $q );
    $this->assertSame( $back, $this->follow( add_query_arg( [ 'state' => $q['state'], 'code' => self::CODE ], $q['redirect_uri'] ) ) );
    $this->assertTrue( $this->site->isConnected() );
  }

  function test_it_never_sends_the_admin_back_to_another_site() {
    $to = $this->follow( $this->site->startUrl( 'https://evil.example/', 'site-a' ) );
    parse_str( (string) wp_parse_url( $to, PHP_URL_QUERY ), $q );
    $back = $this->follow( add_query_arg( [ 'state' => $q['state'], 'error' => 'access_denied' ], $q['redirect_uri'] ) );
    $this->assertSame( admin_url(), $back );
  }

  function test_two_plugins_wire_the_handlers_once() {
    $this->register( 'site-b' );
    $this->assertSame( $this->site, $this->register( 'site-b' )->site() );
    $this->stored( [ 'token' => self::TOKEN, 'status' => 'active' ] );
    $this->fake_platform( [ '/api/v1/connect/disconnect' => [ 200, [ 'status' => 'revoked' ] ] ] );
    $this->assertSame( admin_url(), $this->follow( $this->site->disconnectUrl( admin_url() ) ) );
    $this->assertCount( 1, $this->requests );
    global $wp_filter;
    foreach ( [ 'start', 'return', 'disconnect' ] as $action ) {
      $callbacks = $wp_filter[ 'admin_post_tangible_wp_connect_' . $action ]->callbacks;
      $this->assertCount( 1, array_merge( ...array_values( $callbacks ) ), $action );
    }
  }

  function test_the_handlers_refuse_without_a_nonce_or_capability() {
    $this->stored( [ 'token' => self::TOKEN, 'status' => 'active' ] );
    $this->fake_platform( [] );
    $refused = function ( string $url ): bool {
      try {
        $this->follow( $url );
      } catch ( WPDieException $e ) {
        return true;
      }
      return false;
    };
    $urls = [ $this->site->startUrl( admin_url(), 'site-a' ), $this->site->disconnectUrl( admin_url() ),
      admin_url( 'admin-post.php?action=tangible_wp_connect_return&_wpnonce=' . wp_create_nonce( 'tangible_wp_connect_return' ) ) ];
    foreach ( $urls as $url ) {
      $this->assertTrue( $refused( remove_query_arg( '_wpnonce', html_entity_decode( $url ) ) ), "no nonce: $url" );
    }
    wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
    foreach ( [ 'start', 'return', 'disconnect' ] as $action ) {
      $url = admin_url( "admin-post.php?action=tangible_wp_connect_{$action}&_wpnonce=" . wp_create_nonce( "tangible_wp_connect_{$action}" ) );
      $this->assertTrue( $refused( $url ), "editor: $action" );
    }
    $this->assertTrue( $this->site->isConnected() );
    $this->assertCount( 0, $this->requests );
  }
}

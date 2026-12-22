<?php

use Tangible\Connect\Connect;
use Tangible\Connect\Hub;
use Tangible\Connect\Identity;

require_once __DIR__ . '/framework-hub.php';

/** Settings → Tangible Hub: one page per site, where the setup answers can be changed. */
class HubTest extends WP_UnitTestCase {

  const TOKEN = 'tgo_site_AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';

  private array $requests = [];
  private Connect $connect;
  private Hub $hub;

  function setUp(): void {
    parent::setUp();
    // A fresh page for each test: only the plugins it registers.
    ( new ReflectionProperty( Connect::class, 'registered' ) )->setValue( null, [] );
    ( new ReflectionProperty( Connect::class, 'siteHub' ) )->setValue( null, null );
    $GLOBALS['connect_test_framework_hub'] = false;
    $GLOBALS['submenu'] = [];
    $admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
    if ( is_multisite() ) grant_super_admin( $admin );
    wp_set_current_user( $admin );
    $this->requests = [];
    add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
      $this->requests[] = [ 'url' => $url, 'args' => $args ];
      return [ 'response' => [ 'code' => 200 ], 'body' => '{"success":true,"status":"active"}', 'headers' => [] ];
    }, 10, 3 );
    $this->connect = $this->register( 'hub-a', 'First Plugin' );
    $this->hub = ( new ReflectionProperty( Connect::class, 'siteHub' ) )->getValue();
  }

  function tearDown(): void {
    $_GET = $_POST = $_REQUEST = [];
    unset( $GLOBALS['connect_test_framework_hub'] );
    parent::tearDown();
  }

  private function register( string $slug, string $title ): Connect {
    return Connect::register( connect_test_plugin( $slug, [ 'title' => $title, 'version' => '3.1.0' ] ), [ 'identity' => Identity::siteConnection() ] );
  }

  private function connected( string $status = 'active' ): void {
    update_option( 'tangible_connect_site', [ 'token' => self::TOKEN, 'status' => $status, 'account_name' => 'Acme', 'owner_email_masked' => 'o***@acme.example' ], false );
  }

  private function pages(): array {
    $GLOBALS['submenu'] = [];
    $this->hub->addPage();
    return array_column( $GLOBALS['submenu']['options-general.php'] ?? [], 2 );
  }

  private function html(): string {
    ob_start();
    $this->hub->render();
    return ob_get_clean();
  }

  private function text(): string {
    return trim( preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( $this->html() ), ENT_QUOTES ) ) );
  }

  /** Run an admin-post handler. Returns where it redirects. */
  private function post( string $action, array $fields ): string {
    $_POST = $_REQUEST = $fields;
    $to = '';
    $stop = function ( $location ) use ( &$to ) {
      $to = $location;
      throw new RuntimeException( 'redirected' );
    };
    add_filter( 'wp_redirect', $stop );
    try {
      do_action( "admin_post_{$action}" );
    } catch ( RuntimeException $e ) {
      if ( 'redirected' !== $e->getMessage() ) throw $e;
    } finally {
      remove_filter( 'wp_redirect', $stop );
    }
    return $to;
  }

  // ── when it shows ────────────────────────────────────────────────────────

  function test_the_hub_appears_for_a_free_plugin_connected_or_not() {
    $this->assertSame( [ 'tangible-home' ], $this->pages() );
    $this->connected();
    $this->assertSame( [ 'tangible-home' ], $this->pages() );
    $this->assertNotFalse( has_action( 'admin_menu', [ $this->hub, 'addPage' ] ) );
  }

  function test_only_one_hub_while_the_frameworks_is_showing() {
    $GLOBALS['connect_test_framework_hub'] = true;
    $this->assertSame( [], $this->pages() );
  }

  function test_the_hub_appears_when_the_frameworks_is_loaded_but_not_showing() {
    $this->assertTrue( function_exists( 'tangible\\hub\\is_enabled' ) );
    $this->assertSame( [ 'tangible-home' ], $this->pages() );
  }

  function test_two_plugins_share_one_hub_that_lists_both() {
    $this->register( 'hub-b', 'Second Plugin' );
    $this->assertSame( $this->hub, ( new ReflectionProperty( Connect::class, 'siteHub' ) )->getValue() );
    $this->assertCount( 1, $this->pages() );
    $text = $this->text();
    $this->assertStringContainsString( '2 installed', $text );
    $this->assertStringContainsString( 'First Plugin', $text );
    $this->assertStringContainsString( 'Second Plugin', $text );
    $this->assertStringContainsString( '3.1.0', $text );
  }

  // ── what it says ─────────────────────────────────────────────────────────

  function test_an_unconnected_site_is_offered_connect() {
    $text = $this->text();
    $this->assertStringContainsString( 'Not connected', $text );
    $this->assertStringContainsString( 'Connect this site', $text );
    $this->assertStringNotContainsString( 'Disconnect', $text );
    $this->assertStringContainsString( 'tangible_wp_connect_start', $this->html() );
  }

  function test_a_connected_site_shows_the_account_and_disconnect() {
    $this->connected();
    $text = $this->text();
    $this->assertStringContainsString( 'Connected as Acme', $text );
    $this->assertStringContainsString( 'o***@acme.example', $text );
    $this->assertStringContainsString( 'Via your tangible.one connection', $text );
    $this->assertStringContainsString( 'Manage on tangible.one', $text );
    $this->assertStringContainsString( 'Disconnect', $text );
    $this->assertStringNotContainsString( 'Why?', $text );
    $this->assertStringContainsString( 'https://tangible.one/websites/connected', $this->html() );
  }

  function test_an_unverified_public_site_says_why_and_can_check_again() {
    add_filter( 'tangible_connect_is_local_site', '__return_false' );
    $this->connected( 'unverified' );
    $this->assertStringContainsString( 'We\'ll finish linking this site once it\'s online.', $this->text() );
    $this->assertStringContainsString( 'could not reach', $this->text() );
    $this->assertStringContainsString( 'Check again', $this->text() );
  }

  function test_an_unverified_local_site_has_nothing_to_check() {
    add_filter( 'tangible_connect_is_local_site', '__return_true' );
    $this->connected( 'unverified' );
    $this->assertStringContainsString( 'is a local site, which tangible.one cannot reach', $this->text() );
    $this->assertStringNotContainsString( 'Check again', $this->text() );
  }

  function test_usage_data_says_what_the_site_does() {
    $this->assertStringContainsString( 'Nobody here has been asked', $this->text() );
    $this->assertStringContainsString( 'Send usage data', $this->text() );
    $this->connected();
    $this->assertStringContainsString( 'Shared under your tangible.one terms.', $this->text() );
    $this->assertStringContainsString( 'Stop sending usage data', $this->text() );
    $this->connect->record( 'telemetry', granted: false, wording: 'x' );
    $this->assertStringContainsString( 'Not sent from this site, by any Tangible plugin.', $this->text() );
  }

  function test_rendering_makes_no_request() {
    $this->html();
    $this->connected();
    $this->html();
    $this->assertCount( 0, $this->requests );
  }

  function test_only_an_admin_sees_it() {
    wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
    $this->expectException( WPDieException::class );
    $this->hub->render();
  }

  // ── the outcome of connecting ────────────────────────────────────────────

  function test_an_outcome_is_shown_once() {
    set_transient( 'tangible_wp_connect_outcome_' . get_current_user_id(), 'denied', 60 );
    $this->assertStringContainsString( 'Connection cancelled.', $this->text() );
    $this->assertStringNotContainsString( 'Connection cancelled.', $this->text() );
  }

  function test_checking_again_reports_what_it_found() {
    add_filter( 'tangible_connect_is_local_site', '__return_false' );
    $this->connected( 'unverified' );
    parse_str( (string) wp_parse_url( $this->connect->site()->confirmUrl( $this->hub->url() ), PHP_URL_QUERY ), $_GET );
    $query = $_GET;
    $this->assertSame( $this->hub->url(), $this->post( 'tangible_wp_connect_confirm', $query ) );
    $this->assertStringEndsWith( '/api/v1/connect/confirm', $this->requests[0]['url'] );
    $this->assertStringContainsString( 'tangible.one has verified this site.', $this->text() );
    // Verified now: nothing left to check, so nobody is asked again.
    $_GET = $query;
    $this->post( 'tangible_wp_connect_confirm', $query );
    $this->assertCount( 1, $this->requests );
  }

  function test_disconnecting_says_so() {
    $this->connected();
    parse_str( (string) wp_parse_url( $this->connect->site()->disconnectUrl( $this->hub->url() ), PHP_URL_QUERY ), $_GET );
    $this->post( 'tangible_wp_connect_disconnect', $_GET );
    $this->assertStringContainsString( 'This site is no longer connected.', $this->text() );
  }

  function test_an_expired_return_lands_on_the_hub_with_the_reason() {
    $_GET = [ '_wpnonce' => wp_create_nonce( 'tangible_wp_connect_return' ), 'state' => 'x', 'code' => 'y' ];
    $this->assertSame( $this->hub->url(), $this->post( 'tangible_wp_connect_return', $_GET ) );
    $this->assertStringContainsString( 'Connecting did not work. Start again.', $this->text() );
  }

  // ── the usage data switch ────────────────────────────────────────────────

  private function switch_fields( string $send ): array {
    return [ 'send' => $send, '_wpnonce' => wp_create_nonce( 'tangible_wp_connect_usage_data' ) ];
  }

  function test_turning_usage_data_off_applies_at_once_and_is_sent() {
    $this->connected();
    $this->assertSame( $this->hub->url(), $this->post( 'tangible_wp_connect_usage_data', $this->switch_fields( '0' ) ) );
    $this->assertSame( 'refused', $this->connect->answers()->usageDataState() );
    $entry = get_option( 'tangible_consent_outbox' )['telemetry_extended'];
    $this->assertSame( "Don't send usage data from this site to Tangible (site setting, telemetry v2)", $entry['consent_text'] );
    $this->assertCount( 1, $this->requests );
    $this->assertSame( 'declined', json_decode( $this->requests[0]['args']['body']['answers'], true )[0]['answer'] );

    $this->post( 'tangible_wp_connect_usage_data', $this->switch_fields( '1' ) );
    $this->assertSame( 'granted', $this->connect->answers()->usageDataState() );
  }

  function test_the_switch_refuses_without_a_nonce_or_capability() {
    foreach ( [ 'nonce', 'capability' ] as $missing ) {
      $fields = 'nonce' === $missing ? [ 'send' => '1' ] : null;
      if ( null === $fields ) {
        wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
        $fields = $this->switch_fields( '1' );
      }
      try {
        $this->post( 'tangible_wp_connect_usage_data', $fields );
        $this->fail( $missing );
      } catch ( WPDieException $e ) {
        $this->assertFalse( get_option( 'tangible_consent_outbox' ), $missing );
      }
    }
  }

  function test_opening_the_hub_sends_only_what_is_waiting() {
    $this->hub->retry();
    $this->assertCount( 0, $this->requests );
    update_option( 'tangible_consent_outbox', [ 'marketing' => [ 'email' => '', 'answer' => 'granted', 'consent_text' => 'x', 'at' => 1, 'synced' => false, 'op' => 'o' ] ], false );
    $this->hub->retry();
    $this->assertCount( 1, $this->requests );
  }

  // ── leaving setup ────────────────────────────────────────────────────────

  function test_setup_exits_to_the_hub_for_its_own_plugins() {
    $exit = fn ( string $slug ) => apply_filters( 'tangible_onboarder_exit_url', admin_url(), $slug );
    $this->assertSame( $this->hub->url(), $exit( 'hub-a' ) );
    $this->assertSame( admin_url(), $exit( 'somebody-else' ) );
  }

  function test_done_names_the_hub_when_it_leads_there() {
    $done = fn ( string $url ) => apply_filters( 'tangible_onboarder_done', [ 'primary' => [ 'label' => 'Finish setup', 'url' => $url ] ], $this->connect->plugin )['primary']['label'];
    $this->assertSame( 'Go to Tangible Hub', $done( $this->hub->url() ) );
    $this->assertSame( 'Finish setup', $done( admin_url( 'plugins.php' ) ) );
  }
}

<?php

use Tangible\Connect\Connect;
use Tangible\Connect\Identity;

/**
 * What people answered: stored on the site first, then delivered to
 * tangible.one, which is faked at the HTTP layer. Ported from the framework's
 * consent tests, with the cases after them.
 */
class AnswersTest extends WP_UnitTestCase {

  const TOKEN = 'tgo_site_AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';
  const WORDING = 'Share usage data from this site? Exactly what would be sent: Theme.';

  /** @var list<array{url: string, args: array}> */
  private array $requests = [];
  private Connect $connect;

  function setUp(): void {
    parent::setUp();
    $this->requests = [];
    $this->connect = Connect::register( connect_test_plugin( 'answers', [ 'version' => '3.1.0' ] ), [ 'identity' => Identity::siteConnection() ] );
  }

  private function as_connected(): void {
    update_option( 'tangible_connect_site', [ 'token' => self::TOKEN, 'status' => 'active', 'account_name' => 'Acme' ], false );
  }

  /** tangible.one answers every request with this, or can't be reached. */
  private function platform( int $code = 200, array $body = [ 'success' => true ], ?callable $during = null ): void {
    remove_all_filters( 'pre_http_request' );
    add_filter( 'pre_http_request', function ( $pre, $args, $url ) use ( $code, $body, $during ) {
      $this->requests[] = [ 'url' => $url, 'args' => $args ];
      if ( $during ) $during();
      return [ 'response' => [ 'code' => $code ], 'body' => wp_json_encode( $body ), 'headers' => [] ];
    }, 10, 3 );
  }

  private function offline(): void {
    remove_all_filters( 'pre_http_request' );
    add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
      $this->requests[] = [ 'url' => $url, 'args' => $args ];
      return new WP_Error( 'offline', 'no network in tests' );
    }, 10, 3 );
  }

  private function outbox( string $key ): ?array {
    return get_option( 'tangible_consent_outbox', [] )[ $key ] ?? null;
  }

  private function sent( int $i = 0 ): array {
    $body = $this->requests[ $i ]['args']['body'];
    return [ 'answers' => json_decode( $body['answers'], true ) ] + $body;
  }

  private function telemetry( bool $granted ): void {
    $this->connect->record( 'telemetry', granted: $granted, wording: self::WORDING );
  }

  // ── recording ────────────────────────────────────────────────────────────

  function test_an_answer_is_stored_with_the_exact_wording_shown() {
    $this->offline();
    $this->assertFalse( $this->connect->isAnswered( 'telemetry' ) );
    $this->telemetry( true );
    $entry = $this->outbox( 'telemetry_extended' );
    $this->assertSame( [ 'granted', self::WORDING, false ], [ $entry['answer'], $entry['consent_text'], $entry['synced'] ] );
    $this->assertEqualsWithDelta( time(), $entry['at'], 2 );
    $this->assertTrue( wp_is_uuid( $entry['op'] ) );
    $this->assertTrue( $this->connect->isAnswered( 'telemetry' ) );
    $this->assertFalse( $this->connect->isAnswered( 'marketing' ) );
  }

  function test_only_questions_with_an_answer_can_be_recorded() {
    foreach ( [ 'connect', 'markting' ] as $question ) {
      try {
        $this->connect->record( $question, granted: true, wording: 'x' );
        $this->fail( $question );
      } catch ( InvalidArgumentException $e ) {
        $this->assertStringContainsString( $question, $e->getMessage() );
      }
    }
    $this->assertFalse( get_option( 'tangible_consent_outbox' ) );
  }

  function test_one_answer_covers_every_plugin_on_the_site() {
    $this->offline();
    $other = Connect::register( connect_test_plugin( 'answers-other' ), [ 'identity' => Identity::siteConnection() ] );
    $this->telemetry( false );
    $this->assertTrue( $other->isAnswered( 'telemetry' ) );
  }

  function test_the_accounts_answer_counts() {
    $this->as_connected();
    update_option( 'tangible_connect_account_answers', [ 'connection' => hash( 'sha256', self::TOKEN ), 'answered' => [ 'marketing' ] ], false );
    $this->assertTrue( $this->connect->isAnswered( 'marketing' ) );
    $this->assertFalse( $this->connect->isAnswered( 'telemetry' ) );
  }

  function test_it_reads_an_answer_the_framework_stored() {
    update_option( 'tangible_consent_outbox', [ 'telemetry_extended' => [ 'email' => '', 'answer' => 'declined',
      'consent_text' => 'x', 'at' => 1, 'synced' => false, 'op' => 'op-1' ] ], false );
    $this->assertTrue( $this->connect->isAnswered( 'telemetry' ) );
    $this->assertSame( 'refused', $this->connect->answers()->usageDataState() );
  }

  function test_a_damaged_option_reads_as_unanswered() {
    $this->platform();
    foreach ( [ 'x', 5, [ 'telemetry_extended' => 'x' ], [ 'telemetry_extended' => [] ], [ 'telemetry_extended' => [ 'answer' => [ 'granted' ] ] ] ] as $damaged ) {
      update_option( 'tangible_consent_outbox', $damaged, false );
      $this->assertFalse( $this->connect->isAnswered( 'telemetry' ), wp_json_encode( $damaged ) );
      $this->connect->sendPending();
    }
    $this->assertCount( 0, $this->requests );
  }

  function test_what_the_site_does_with_usage_data() {
    $this->offline();
    $state = fn () => $this->connect->answers()->usageDataState();
    $this->assertSame( 'none', $state() );
    $this->as_connected();
    $this->assertSame( 'terms', $state(), 'the account accepted the Terms' );
    $this->telemetry( true );
    $this->assertSame( 'granted', $state() );
    $this->telemetry( false );
    $this->assertSame( 'refused', $state(), 'a no wins over the Terms' );
  }

  // ── delivering ───────────────────────────────────────────────────────────

  function test_an_unconnected_site_delivers_with_its_address_and_plugin_alone() {
    $this->platform();
    $this->telemetry( true );
    $this->assertCount( 1, $this->requests );
    $this->assertSame( 'https://api.tangible.one/api/edd', $this->requests[0]['url'] );
    $sent = $this->sent();
    $this->assertSame( [ 'tangible_sync_consent', '', home_url(), 'answers', '3.1.0' ],
      [ $sent['edd_action'], $sent['license'], $sent['url'], $sent['slug'], $sent['version'] ] );
    $entry = $this->outbox( 'telemetry_extended' );
    $this->assertSame( [ [ 'key' => 'telemetry_extended', 'answer' => 'granted', 'consentText' => self::WORDING, 'at' => $entry['at'] * 1000 ] ], $sent['answers'] );
    $this->assertSame( 'wizard-batch:' . md5( $entry['op'] ), $sent['source_operation_id'] );
    $this->assertArrayNotHasKey( 'X-Tangible-Site-Token', $this->requests[0]['args']['headers'] );
    $this->assertNotSame( false, $this->requests[0]['args']['sslverify'] ?? true );
    $this->assertTrue( $entry['synced'] );
    $this->assertEqualsWithDelta( time(), $entry['synced_at'], 2 );
  }

  function test_a_connected_site_delivers_as_its_connection() {
    $this->as_connected();
    $this->platform();
    $this->telemetry( false );
    $this->assertSame( self::TOKEN, $this->requests[0]['args']['headers']['X-Tangible-Site-Token'] );
    $this->assertSame( [ '', site_url() ], [ $this->sent()['license'], $this->sent()['url'] ] );
    $this->assertSame( 'declined', $this->sent()['answers'][0]['answer'] );
    $this->assertTrue( $this->outbox( 'telemetry_extended' )['synced'] );
  }

  function test_only_an_unconnected_site_sends_the_typed_address() {
    $this->platform();
    $this->connect->record( 'marketing', granted: true, wording: 'x', email: 'someone@example.com' );
    $this->assertSame( 'someone@example.com', $this->sent()['answers'][0]['email'] );
    $this->as_connected();
    $this->connect->record( 'marketing', granted: true, wording: 'x', email: 'someone@example.com' );
    $this->assertArrayNotHasKey( 'email', $this->sent( 1 )['answers'][0] );
  }

  function test_a_failed_delivery_is_retried_as_the_same_operation() {
    $this->offline();
    $this->telemetry( true );
    $this->platform( 200, [ 'success' => false, 'error' => 'rate_limited' ] );
    $this->connect->sendPending();
    $this->assertFalse( $this->outbox( 'telemetry_extended' )['synced'] );
    $this->platform();
    $this->connect->sendPending();
    $this->assertTrue( $this->outbox( 'telemetry_extended' )['synced'] );
    $this->assertCount( 3, $this->requests );
    $this->assertCount( 1, array_unique( array_map( fn ( $i ) => $this->sent( $i )['source_operation_id'], [ 0, 1, 2 ] ) ) );
  }

  function test_nothing_pending_contacts_nobody() {
    $this->platform();
    $this->connect->sendPending();
    $this->telemetry( true );
    $this->connect->sendPending();
    $this->assertCount( 1, $this->requests );
  }

  function test_an_answer_changed_while_sending_is_kept_unsent() {
    global $wpdb;
    // Another request writes a newer answer to the database meanwhile.
    $this->platform( during: function () use ( $wpdb ) {
      $newer = get_option( 'tangible_consent_outbox' );
      $newer['telemetry_extended'] = [ 'answer' => 'declined', 'op' => 'newer' ] + $newer['telemetry_extended'];
      $newer['marketing'] = [ 'email' => '', 'answer' => 'granted', 'consent_text' => 'x', 'at' => 1, 'synced' => false, 'op' => 'also-new' ];
      $wpdb->update( $wpdb->options, [ 'option_value' => serialize( $newer ) ], [ 'option_name' => 'tangible_consent_outbox' ] );
    } );
    $this->telemetry( true );
    $entry = $this->outbox( 'telemetry_extended' );
    $this->assertSame( [ 'declined', 'newer', false ], [ $entry['answer'], $entry['op'], $entry['synced'] ] );
    $this->assertSame( 'also-new', $this->outbox( 'marketing' )['op'] );
  }

  function test_a_revoked_connection_is_dropped_and_the_answer_kept() {
    $this->as_connected();
    $this->platform( 401, [ 'success' => false, 'error' => 'connection_revoked' ] );
    $this->telemetry( true );
    $this->assertFalse( $this->connect->isConnected() );
    $this->assertFalse( $this->outbox( 'telemetry_extended' )['synced'] );
  }

  // ── a typed address ──────────────────────────────────────────────────────

  private function sign_up( string $email = 'someone@example.com' ): void {
    $this->connect->record( 'marketing', granted: true, wording: 'x', email: $email );
  }

  function test_an_undelivered_sign_up_is_kept_from_the_framework() {
    $this->offline();
    $this->sign_up();
    $this->assertNull( $this->outbox( 'marketing' ), 'the framework sends whatever is unsent in there, under its own license' );
    $this->assertTrue( $this->connect->isAnswered( 'marketing' ), 'and nobody is asked twice' );
  }

  function test_a_delivered_sign_up_is_shared_as_sent() {
    $this->offline();
    $this->sign_up();
    $this->platform();
    $this->requests = [];
    $this->connect->sendPending();
    $this->assertSame( 'someone@example.com', $this->sent()['answers'][0]['email'] );
    $entry = $this->outbox( 'marketing' );
    $this->assertSame( [ 'granted', true ], [ $entry['answer'], $entry['synced'] ] );
    $this->assertFalse( get_option( 'tangible_connect_signup' ) );
    $this->connect->sendPending();
    $this->assertCount( 1, $this->requests );
  }

  function test_a_sign_up_waiting_when_the_site_connects_is_still_the_typed_address() {
    $this->offline();
    $this->sign_up();
    $this->telemetry( true );
    $this->as_connected();
    $this->platform();
    $this->requests = [];
    $this->connect->sendPending();
    $this->assertCount( 2, $this->requests );
    $by_key = [];
    foreach ( [ 0, 1 ] as $i ) {
      $this->assertCount( 1, $this->sent( $i )['answers'] );
      $by_key[ $this->sent( $i )['answers'][0]['key'] ] = $i;
    }
    $this->assertSame( 'someone@example.com', $this->sent( $by_key['marketing'] )['answers'][0]['email'] );
    $this->assertSame( home_url(), $this->sent( $by_key['marketing'] )['url'] );
    $this->assertArrayNotHasKey( 'X-Tangible-Site-Token', $this->requests[ $by_key['marketing'] ]['args']['headers'] );
    $this->assertSame( self::TOKEN, $this->requests[ $by_key['telemetry_extended'] ]['args']['headers']['X-Tangible-Site-Token'] );
    $this->assertTrue( $this->outbox( 'marketing' )['synced'] );
    $this->assertTrue( $this->outbox( 'telemetry_extended' )['synced'] );
  }

  function test_a_later_answer_replaces_a_waiting_sign_up() {
    $this->offline();
    $this->sign_up();
    $this->connect->record( 'marketing', granted: false, wording: 'x' );
    $this->platform();
    $this->requests = [];
    $this->connect->sendPending();
    $this->assertCount( 0, $this->requests );
    $this->assertSame( 'declined', $this->connect->answers()->answer( 'marketing' ) );
  }

  function test_a_later_answer_on_the_framework_replaces_a_waiting_sign_up() {
    $this->offline();
    $this->sign_up();
    update_option( 'tangible_consent_outbox', [ 'marketing' => [ 'email' => '', 'answer' => 'declined',
      'consent_text' => 'x', 'at' => time(), 'synced' => true, 'op' => 'op-1' ] ], false );
    $this->assertSame( 'declined', $this->connect->answers()->answer( 'marketing' ) );
    $this->platform();
    $this->requests = [];
    $this->connect->sendPending();
    $this->assertCount( 0, $this->requests );
    delete_option( 'tangible_consent_outbox' );
    $this->connect->sendPending();
    $this->assertCount( 0, $this->requests, 'and it does not come back' );
  }

  function test_a_sign_up_replaces_an_unsent_no() {
    $this->offline();
    $this->connect->record( 'marketing', granted: false, wording: 'x' );
    $this->sign_up();
    $this->assertNull( $this->outbox( 'marketing' ) );
    $this->assertSame( 'granted', $this->connect->answers()->answer( 'marketing' ) );
  }

  function test_going_back_drops_a_waiting_sign_up() {
    $this->offline();
    $this->sign_up();
    $this->connect->answers()->clear( 'marketing' );
    $this->assertFalse( $this->connect->isAnswered( 'marketing' ) );
    $this->assertFalse( get_option( 'tangible_connect_signup' ) );
  }

  function test_a_no_after_a_second_waiting_sign_up_still_takes_back_the_first() {
    $this->platform();
    $this->sign_up();
    $this->offline();
    $this->sign_up( 'other@example.com' );
    $this->platform();
    $this->requests = [];
    $this->connect->record( 'marketing', granted: false, wording: 'x' );
    $this->assertCount( 1, $this->requests );
    $this->assertSame( 'declined', $this->sent()['answers'][0]['answer'] );
  }

  function test_a_damaged_sign_up_reads_as_none() {
    $this->platform();
    foreach ( [ 'x', 5, [], [ 'answer' => [ 'granted' ] ] ] as $damaged ) {
      update_option( 'tangible_connect_signup', $damaged, false );
      $this->assertFalse( $this->connect->isAnswered( 'marketing' ), wp_json_encode( $damaged ) );
      $this->connect->sendPending();
    }
    $this->assertCount( 0, $this->requests );
  }

  // ── no ───────────────────────────────────────────────────────────────────

  function test_a_no_applies_at_once_when_offline() {
    $this->offline();
    $this->telemetry( false );
    $this->assertSame( 'refused', $this->connect->answers()->usageDataState() );
  }

  function test_an_unconnected_no_never_leaves_the_site() {
    $this->platform();
    $this->telemetry( false );
    $this->connect->sendPending();
    $this->assertCount( 0, $this->requests );
    $this->assertFalse( $this->outbox( 'telemetry_extended' )['synced'] );
  }

  function test_a_plain_no_is_sent_once_the_site_connects() {
    $this->platform();
    $this->telemetry( false );
    $this->as_connected();
    $this->connect->sendPending();
    $this->assertSame( 'declined', $this->sent()['answers'][0]['answer'] );
  }

  function test_an_unconnected_no_that_takes_back_a_delivered_yes_is_sent() {
    $this->platform();
    $this->telemetry( true );
    $this->telemetry( false );
    $this->assertCount( 2, $this->requests );
    $this->assertSame( 'declined', $this->sent( 1 )['answers'][0]['answer'] );
  }

  function test_a_no_after_going_back_still_takes_back_the_delivered_yes() {
    $this->platform();
    $this->telemetry( true );
    $this->connect->answers()->clear( 'telemetry_extended' );
    $this->assertFalse( $this->connect->isAnswered( 'telemetry' ), 'asked again' );
    $this->connect->sendPending();
    $this->assertCount( 1, $this->requests, 'an open question is not an answer to send' );
    $this->telemetry( false );
    $this->assertCount( 2, $this->requests );
    $this->assertSame( 'declined', $this->sent( 1 )['answers'][0]['answer'] );
  }

  function test_a_no_after_a_second_undelivered_yes_still_takes_back_the_first() {
    $this->platform();
    $this->telemetry( true );
    $this->offline();
    $this->telemetry( true );
    $this->platform();
    $this->telemetry( false );
    $this->assertSame( 'declined', $this->sent( 2 )['answers'][0]['answer'] );
  }

  function test_going_back_on_an_undelivered_answer_leaves_nothing() {
    $this->offline();
    $this->telemetry( true );
    $this->connect->answers()->clear( 'telemetry_extended' );
    $this->assertNull( $this->outbox( 'telemetry_extended' ) );
    $this->platform();
    $this->requests = [];
    $this->telemetry( false );
    $this->assertCount( 0, $this->requests );
  }

  // ── retrying ─────────────────────────────────────────────────────────────

  function test_opening_the_plugins_setup_sends_what_is_waiting() {
    $this->offline();
    $this->telemetry( true );
    $this->platform();
    $this->requests = [];
    $_GET['page'] = 'another-page';
    wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
    $this->connect->retryOnSetup();
    $_GET['page'] = 'answers-setup';
    $this->assertCount( 0, $this->requests );
    wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
    $this->connect->retryOnSetup();
    $this->assertCount( 0, $this->requests, 'not for an editor' );
    wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
    $this->connect->retryOnSetup();
    $this->assertCount( 1, $this->requests );
    $this->assertNotFalse( has_action( 'admin_init', [ $this->connect, 'retryOnSetup' ] ) );
    unset( $_GET['page'] );
  }
}

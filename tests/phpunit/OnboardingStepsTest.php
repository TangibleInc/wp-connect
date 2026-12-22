<?php

use Tangible\Connect\Connect;
use Tangible\Connect\Identity;
use Tangible\Foundation\Plugin;

/**
 * What the package adds to a plugin's setup: the account card on Welcome, the
 * usage data step, and the release notes band on Done. The onboarder isn't
 * installed here; its hooks are fired as it fires them.
 */
class OnboardingStepsTest extends WP_UnitTestCase {

  const TOKEN = 'tgo_site_AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';

  private Plugin $plugin;
  private Connect $connect;
  private array $requests = [];

  function setUp(): void {
    parent::setUp();
    wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator', 'user_email' => 'admin-person@example.com' ] ) );
    $this->requests = [];
    add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
      $this->requests[] = $url;
      return new WP_Error( 'offline', 'no network in tests' );
    }, 10, 3 );
    $this->plugin = connect_test_plugin( 'steps', [ 'title' => 'Steps for LearnDash' ] );
    $this->connect = $this->register( $this->plugin, [ 'short_title' => 'Steps' ] );
  }

  function tearDown(): void {
    $_POST = [];
    parent::tearDown();
  }

  private function register( Plugin $plugin, array $args = [] ): Connect {
    return Connect::register( $plugin, $args + [ 'identity' => Identity::siteConnection() ] );
  }

  private function as_connected( string $status = 'active' ): void {
    update_option( 'tangible_connect_site', [ 'token' => self::TOKEN, 'status' => $status,
      'account_name' => 'Acme & Co', 'owner_email_masked' => 'o***@acme.example' ], false );
  }

  private function printed( string $action, Plugin $plugin ): string {
    ob_start();
    do_action( $action, $plugin );
    return trim( ob_get_clean() );
  }

  private function card( ?Plugin $plugin = null ): string {
    return $this->printed( 'tangible_onboarder_welcome_form', $plugin ?? $this->plugin );
  }

  private function band( ?Plugin $plugin = null ): string {
    return $this->printed( 'tangible_onboarder_done_after', $plugin ?? $this->plugin );
  }

  private function steps( string $slug = 'steps' ): array {
    return apply_filters( 'tangible_onboarder_steps', [], (object) [], $slug );
  }

  private function usage_step(): array {
    $steps = $this->steps();
    $this->assertSame( [ 'usage' ], array_column( $steps, 'id' ) );
    return $steps[0];
  }

  private function usage_html(): string {
    ob_start();
    $this->usage_step()['render']( $this->plugin, (object) [], [] );
    return ob_get_clean();
  }

  private function usage_needed(): bool {
    return $this->usage_step()['needed']( (object) [] );
  }

  private function done( ?Plugin $plugin = null ): array {
    return apply_filters( 'tangible_onboarder_done', [ 'submit_in_body' => false ], $plugin ?? $this->plugin );
  }

  private function submit_done( array $post = [], $ok = true ) {
    $_POST = wp_slash( $post );
    return apply_filters( 'tangible_onboarder_done_submit', $ok, $this->plugin );
  }

  private function stored( string $key ): ?array {
    return get_option( 'tangible_consent_outbox', [] )[ $key ] ?? null;
  }

  /** An address typed while tangible.one can't be reached, as in these tests, waits apart. */
  private function waiting_sign_up(): array {
    return get_option( 'tangible_connect_signup' );
  }

  private function text( string $html ): string {
    return trim( preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES ) ) );
  }

  // ── Welcome's card ───────────────────────────────────────────────────────

  function test_the_card_offers_connect_and_shows_the_account_once_connected() {
    $html = $this->card();
    $this->assertStringContainsString( 'Connect this site to tangible.one', $html );
    $this->assertStringContainsString( 'One connection covers every free Tangible plugin on this site', $html );
    $this->assertStringContainsString( 'action=tangible_wp_connect_start', $html );
    $this->assertStringContainsString( rawurlencode( admin_url( 'admin.php?page=steps-setup' ) ), $html );
    $this->assertStringNotContainsString( 'Disconnect', $html );

    $this->as_connected();
    $html = $this->card();
    $this->assertStringContainsString( 'Connected as Acme &amp; Co', $html );
    $this->assertStringContainsString( 'action=tangible_wp_connect_disconnect', $html );
    $this->assertStringNotContainsString( 'tangible_wp_connect_start', $html );
    $this->assertCount( 0, $this->requests );
  }

  function test_an_unverified_site_shows_the_connected_box_with_one_plain_line() {
    $this->as_connected( 'unverified' );
    add_filter( 'tangible_connect_is_local_site', '__return_true' );
    $this->assertStringContainsString( "This is a local site, so it's linked to your account without the online check.", $this->text( $this->card() ) );
    remove_filter( 'tangible_connect_is_local_site', '__return_true' );
    add_filter( 'tangible_connect_is_local_site', '__return_false' );
    $this->assertStringContainsString( "We'll finish linking this site once it's online.", $this->text( $this->card() ) );
    $this->as_connected();
    $this->assertStringNotContainsString( 'finish linking', $this->card() );
  }

  // ── usage data ───────────────────────────────────────────────────────────

  function test_the_usage_step_is_the_frameworks() {
    $step = $this->usage_step();
    $this->assertSame( [ 20, 'plugin', 'narrow', false, true ],
      [ $step['weight'], $step['scope'], $step['width'], $step['skippable'], $step['hidden_when_skipped'] ] );
    $this->assertSame( [ 'declined' => "Don't share", 'granted' => 'Share usage data' ], array_map( fn ( $a ) => $a['label'], $step['actions'] ) );
    $this->assertStringContainsString( 'Steps works exactly the same either way', $this->text( $this->usage_html() ) );
  }

  function test_usage_data_is_asked_only_when_unconnected_and_unanswered() {
    $this->assertTrue( $this->usage_needed() );
    $this->as_connected();
    $this->assertFalse( $this->usage_needed(), 'the account accepted the Terms' );
    delete_option( 'tangible_connect_site' );
    $this->connect->record( 'telemetry', granted: false, wording: 'x' );
    $this->assertFalse( $this->usage_needed() );
  }

  function test_usage_data_records_the_exact_wording_shown() {
    add_filter( 'tangible_connect_usage_rows', fn ( $rows ) => $rows + [ 'Courses' => '7' ] );
    $shown = $this->text( $this->usage_html() );
    foreach ( [ 'granted', 'declined' ] as $answer ) {
      $_POST['answer'] = $answer;
      $this->assertTrue( $this->usage_step()['handle']( $this->plugin, [] ) );
      $entry = $this->stored( 'telemetry_extended' );
      $this->assertSame( $answer, $entry['answer'] );
      $this->assertSame( 'Share usage data from this site? Exactly what would be sent: WordPress and PHP versions, Theme, Active plugins, '
        . 'Users and roles, Published content, Hosting provider, Page speed, Courses. '
        . 'Never your content, your users or your visitors. One answer covers every Tangible plugin on this site, and you can change it any time in Settings. '
        . '(telemetry v2, site answer, wizard v3)', $entry['consent_text'] );
    }
    foreach ( [ 'Share usage data from this site?', 'Exactly what would be sent', 'Courses', 'Page speed',
      'Never your content, your users or your visitors.' ] as $text ) {
      $this->assertStringContainsString( $text, $shown );
    }
    $this->assertCount( 1, $this->requests, 'the yes was sent, the plain no was not' );
  }

  function test_anything_but_an_answer_keeps_usage_data_open() {
    foreach ( [ null, '', 'maybe', [ 'granted' ] ] as $answer ) {
      $_POST['answer'] = $answer;
      $this->assertFalse( $this->usage_step()['handle']( $this->plugin, [] ) );
    }
    $this->assertFalse( $this->connect->isAnswered( 'telemetry' ) );
  }

  function test_back_reopens_the_usage_question() {
    $this->connect->record( 'telemetry', granted: true, wording: 'x' );
    $this->usage_step()['on_back']( $this->plugin, [] );
    $this->assertTrue( $this->usage_needed() );
  }

  function test_the_usage_rows_show_this_sites_values() {
    self::factory()->post->create_many( 3 );
    add_filter( 'tangible_connect_content_counts', fn ( $counts, $plugin ) => $counts + [ 'courses by ' . $plugin->slug => 1234 ], 10, 2 );
    add_filter( 'tangible_connect_host', fn () => 'Example Hosting' );
    $text = $this->text( $this->usage_html() );
    $this->assertStringContainsString( get_bloginfo( 'version' ), $text );
    $this->assertMatchesRegularExpression( '/\d+ posts and pages · 1,234 courses by steps/', $text );
    $this->assertStringContainsString( 'Hosting provider Example Hosting', str_replace( 'providerExample', 'provider Example', $text ) );
    $this->assertStringNotContainsString( PHP_VERSION . '.', $text );
  }

  // ── Done's band ──────────────────────────────────────────────────────────

  function test_done_brings_its_own_finish_button_only_while_marketing_is_unanswered() {
    $this->assertTrue( $this->done()['submit_in_body'] );
    $band = $this->band();
    $this->assertStringContainsString( 'Get release notes from the makers of Steps', $band );
    $this->assertStringContainsString( 'name="do" value="continue"', $band );
    $this->assertStringContainsString( 'Finish Setup 🎉', $this->text( $band ) );

    $this->connect->record( 'marketing', granted: true, wording: 'x' );
    $this->assertFalse( $this->done()['submit_in_body'] );
    $this->assertSame( '', $this->band() );
    $this->assertTrue( $this->submit_done() );
    $this->assertSame( 'x', $this->stored( 'marketing' )['consent_text'], 'nothing recorded again' );
  }

  function test_an_unconnected_site_types_an_address_and_a_bad_one_keeps_done_open() {
    $this->assertStringContainsString( 'value="admin-person@example.com"', $this->band() );
    foreach ( [ [], [ 'marketing_email' => 'nope' ], [ 'marketing_email' => [ 'a@example.com' ] ] ] as $post ) {
      $refused = $this->submit_done( $post );
      $this->assertWPError( $refused );
      $this->assertSame( 'Enter an email address for the release notes.', $refused->get_error_message() );
    }
    $this->assertFalse( $this->connect->isAnswered( 'marketing' ) );

    $this->assertTrue( $this->submit_done( [ 'marketing_email' => "o'neil@example.com" ] ) );
    $entry = $this->waiting_sign_up();
    $this->assertSame( [ 'granted', "o'neil@example.com" ], [ $entry['answer'], $entry['email'] ] );
    $this->assertSame( 'Get release notes from the makers of Steps. Recorded when Finish Setup is pressed with this box shown. (plugin wizard opt-in v3, Done band)', $entry['consent_text'] );
  }

  function test_a_connected_site_shows_the_account_email_and_types_nothing() {
    $this->as_connected();
    $band = $this->band();
    $this->assertStringContainsString( 'o***@acme.example, your tangible.one account email', $this->text( $band ) );
    $this->assertStringNotContainsString( '<input', $band );
    $this->assertTrue( $this->submit_done() );
    $this->assertSame( [ 'granted', '' ], [ $this->stored( 'marketing' )['answer'], $this->stored( 'marketing' )['email'] ] );
  }

  function test_done_kept_open_by_someone_else_records_nothing() {
    $error = new WP_Error( 'x', 'Not yet.' );
    $this->assertSame( $error, $this->submit_done( [ 'marketing_email' => 'a@example.com' ], $error ) );
    $this->assertFalse( $this->submit_done( [ 'marketing_email' => 'a@example.com' ], false ) );
    $this->assertFalse( $this->connect->isAnswered( 'marketing' ) );
  }

  function test_a_plugin_can_word_the_release_notes_question_and_the_record_follows() {
    $plugin = connect_test_plugin( 'worded' );
    $this->register( $plugin, [ 'release_notes_title' => ' Hear about new styles ' ] );
    $this->assertStringContainsString( 'Hear about new styles', $this->band( $plugin ) );
    $_POST = [ 'marketing_email' => 'a@example.com' ];
    apply_filters( 'tangible_onboarder_done_submit', true, $plugin );
    $this->assertStringStartsWith( 'Hear about new styles. Recorded when', $this->waiting_sign_up()['consent_text'] );
  }

  // ── only where it belongs ────────────────────────────────────────────────

  private function assert_untouched( Plugin $plugin ): void {
    $this->assertSame( '', $this->card( $plugin ) );
    $this->assertSame( '', $this->band( $plugin ) );
    $this->assertSame( [], $this->steps( $plugin->slug ) );
    $this->assertSame( [ 'submit_in_body' => false ], $this->done( $plugin ) );
    $_POST = [ 'marketing_email' => 'a@example.com' ];
    $this->assertTrue( apply_filters( 'tangible_onboarder_done_submit', true, $plugin ) );
    $this->assertFalse( get_option( 'tangible_consent_outbox' ) );
  }

  function test_nothing_is_added_to_another_plugins_screens() {
    $this->assert_untouched( connect_test_plugin( 'foreign' ) );
  }

  function test_a_question_left_out_is_never_shown() {
    $silent = connect_test_plugin( 'silent' );
    $this->register( $silent, [ 'onboarding' => false ] );
    $this->assert_untouched( $silent );

    $some = connect_test_plugin( 'only-marketing' );
    $this->register( $some, [ 'onboarding' => [ 'marketing' ] ] );
    $this->assertSame( '', $this->card( $some ) );
    $this->assertSame( [], $this->steps( 'only-marketing' ) );
    $this->assertNotSame( '', $this->band( $some ) );
  }

  function test_two_plugins_each_get_their_own_once() {
    $other = connect_test_plugin( 'steps-two' );
    $this->register( $other );
    $this->register( $other );
    $this->assertSame( 1, substr_count( $this->card( $other ), 'tgbl-card__title' ) );
    $this->assertCount( 1, $this->steps( 'steps-two' ) );
    $this->assertStringContainsString( 'makers of steps-two', $this->band( $other ) );
  }
}

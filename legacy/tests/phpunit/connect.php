<?php
namespace tests\framework;

use tangible\connect;
use tangible\onboarding;

/*
 * The updater is not in the framework's wp-env. Stand in the one function the
 * Connect step reads, with the real storage contract (the server's verdict
 * cached as `{prefix}_distribution`). Other suites never set it, so for them
 * nothing changes.
 */
if (!function_exists('tangible\\updater\\is_free_distribution')) {
  eval('namespace tangible\\updater;
    function is_free_distribution($plugin) {
      return get_option((($plugin->setting_prefix ?? $plugin->name) ?? "") . "_distribution") === "free";
    }');
}
if (!function_exists('tangible\\updater\\is_distribution_known')) {
  eval('namespace tangible\\updater;
    function is_distribution_known($plugin) {
      return in_array(get_option((($plugin->setting_prefix ?? $plugin->name) ?? "") . "_distribution"), ["free", "licensed"], true);
    }');
}

/**
 * Tangible Connect, wp-admin side: start → return (exchange + confirm) →
 * verify endpoint → token on update checks and consent sync → disconnect.
 * The platform is faked at the HTTP layer (pre_http_request).
 */
class Connect_TestCase extends \WP_UnitTestCase {

  const TOKEN = 'tgo_site_AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';
  const CODE  = 'tgo_code_BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB';

  private $requests = [];
  private $admin;

  function setUp(): void {
    parent::setUp();
    $this->admin = self::factory()->user->create([ 'role' => 'administrator' ]);
    wp_set_current_user($this->admin);
  }

  function tearDown(): void {
    connect\clear();
    delete_option(connect\SITE_ID_OPTION);
    remove_all_filters('pre_http_request');
    remove_all_filters('tangible_connect_is_local_site');
    $this->requests = [];
    parent::tearDown();
  }

  /** $routes: path suffix => [code, body]. Records url, args. */
  private function fake_platform($routes) {
    add_filter('pre_http_request', function ($pre, $args, $url) use ($routes) {
      $this->requests[] = [ 'url' => $url, 'args' => $args ];
      foreach ($routes as $suffix => [$code, $body]) {
        if (substr(strtok($url, '?'), -strlen($suffix)) === $suffix) {
          return [ 'response' => [ 'code' => $code ], 'body' => wp_json_encode($body), 'headers' => [] ];
        }
      }
      return new \WP_Error('http', 'no route ' . $url);
    }, 10, 3);
  }

  private function as_public_site() {
    // wp-env's test site is localhost; most tests here are about a public one.
    add_filter('tangible_connect_is_local_site', '__return_false');
  }

  private function start() {
    $url = connect\start_flow($this->admin, admin_url('admin.php?page=x'), '');
    parse_str((string) wp_parse_url($url, PHP_URL_QUERY), $q);
    return [$url, $q];
  }

  function test_update_checks_carry_the_header_only_when_connected_keyless_and_to_the_api_host() {
    $plugin = \tangible\framework\register_plugin([ 'name' => 'freeplug', 'title' => 'F', 'cloud_id' => 'freeplug', 'setting_prefix' => 'freeplug' ]);
    $plugin->updater_url = connect\api_base() . '/api/edd';
    $legacy = \tangible\framework\register_plugin([ 'name' => 'legacyplug', 'title' => 'L', 'setting_prefix' => 'legacyplug' ]);
    $legacy->updater_url = 'https://updater.tangible.one';
    $this->assertArrayNotHasKey('headers', connect\with_token_header([], 'freeplug'));
    connect\save_state([ 'token' => self::TOKEN, 'status' => 'revoked' ]);
    $this->assertArrayNotHasKey(connect\HEADER, connect\with_token_header([ 'headers' => [] ], 'freeplug')['headers']);
    connect\save_state([ 'token' => self::TOKEN, 'status' => 'unverified' ]);
    $this->assertSame(self::TOKEN, connect\with_token_header([ 'headers' => [] ], 'freeplug')['headers'][connect\HEADER]);
    connect\save_state([ 'token' => self::TOKEN, 'status' => 'active' ]);
    $opts = connect\with_token_header([ 'headers' => [ 'Accept' => 'application/json' ] ], 'freeplug');
    $this->assertSame(self::TOKEN, $opts['headers'][connect\HEADER]);
    $this->assertSame('application/json', $opts['headers']['Accept']);
    // Never to another update server.
    $this->assertArrayNotHasKey('headers', connect\with_token_header([], 'legacyplug'));
  }

  function test_metadata_results_cache_the_block_and_a_revoke_drops_the_token() {
    connect\save_state([ 'token' => self::TOKEN, 'status' => 'unverified' ]);
    $block = [ 'accountId' => 'a1', 'accountName' => 'Acme', 'ask' => [ 'telemetry_extended' => 'skip', 'marketing' => 'ask' ] ];
    // The server says `active` for any working token and flags verification separately.
    connect\read_metadata_result('freeplug', [ 'body' => wp_json_encode([ 'connection' => 'active', 'verified' => false, 'onboarding' => $block ]) ]);
    $this->assertSame('skip', onboarding\build_facts('freeplug')->ask['telemetry_extended']);
    $this->assertTrue(connect\is_connected());
    $this->assertFalse(connect\is_verified());
    // Verified in the background: the next update check says so.
    connect\read_metadata_result('freeplug', [ 'body' => wp_json_encode([ 'connection' => 'active', 'verified' => true ]) ]);
    $this->assertTrue(connect\is_verified());

    connect\read_metadata_result('freeplug', [ 'body' => wp_json_encode([ 'connection' => 'revoked' ]) ]);
    $this->assertSame('', connect\get_token());
    delete_option('tangible_onboarding_facts_cache__freeplug');
  }

  /** Two free plugins on one site; returns the block exchange/confirm carry. */
  private function two_free_plugins() {
    foreach (['freeone', 'freetwo'] as $name) {
      if (!\tangible\framework\get_plugin($name)) {
        \tangible\framework\register_plugin([ 'name' => $name, 'title' => $name, 'setting_prefix' => $name ]);
      }
      update_option($name . '_distribution', 'free', false);
      delete_option('tangible_onboarding_facts_cache__' . $name);
    }
    return [ 'accountId' => 'a1', 'accountName' => 'Acme', 'ask' => [ 'telemetry_extended' => 'ask', 'marketing' => 'skip' ] ];
  }

  function test_the_exchange_answer_caches_the_onboarding_block_for_every_free_plugin() {
    $block = $this->two_free_plugins();
    [, $q] = $this->start();   // a local site: exchange only, no confirm
    $this->fake_platform([
      '/api/v1/connect/exchange' => [200, [ 'status' => 'unverified', 'token' => self::TOKEN, 'onboarding' => $block ]],
    ]);
    $this->assertSame('connected', connect\handle_return($this->admin, [ 'state' => $q['state'], 'code' => self::CODE ])['status']);
    foreach (['freeone', 'freetwo'] as $name) {
      $this->assertSame('skip', onboarding\build_facts($name)->ask['marketing'], $name);
      $this->assertSame('Acme', onboarding\build_facts($name)->account_name, $name);
    }
    // Facts from the connection go with it.
    connect\clear();
    $this->assertFalse(get_option('tangible_onboarding_facts_cache__freeone'));
  }

  function test_the_confirm_answer_caches_the_onboarding_block_for_every_free_plugin() {
    $block = $this->two_free_plugins();
    $this->as_public_site();
    [, $q] = $this->start();
    $this->fake_platform([
      '/api/v1/connect/exchange' => [200, [ 'status' => 'unverified', 'token' => self::TOKEN ]],
      '/api/v1/connect/confirm'  => [200, [ 'status' => 'active', 'onboarding' => $block ]],
    ]);
    $this->assertSame('connected', connect\handle_return($this->admin, [ 'state' => $q['state'], 'code' => self::CODE ])['status']);
    foreach (['freeone', 'freetwo'] as $name) {
      $this->assertSame('skip', onboarding\build_facts($name)->ask['marketing'], $name);
    }
  }

  function test_no_onboarding_block_leaves_the_cache_untouched() {
    $this->two_free_plugins();
    $before = [ 'at' => 1, 'data' => [ 'ask' => [ 'marketing' => 'ask' ] ] ];
    update_option('tangible_onboarding_facts_cache__freeone', $before, false);
    $this->as_public_site();
    [, $q] = $this->start();
    $this->fake_platform([
      '/api/v1/connect/exchange' => [200, [ 'status' => 'unverified', 'token' => self::TOKEN ]],
      '/api/v1/connect/confirm'  => [200, [ 'status' => 'active' ]],
    ]);
    $this->assertSame('connected', connect\handle_return($this->admin, [ 'state' => $q['state'], 'code' => self::CODE ])['status']);
    $this->assertSame($before, get_option('tangible_onboarding_facts_cache__freeone'));
    $this->assertFalse(get_option('tangible_onboarding_facts_cache__freetwo'));
    delete_option('tangible_onboarding_facts_cache__freeone');
  }

}

/**
 * The `connect` onboarder step and connected consent sync.
 */
class Connect_Step_TestCase extends \WP_UnitTestCase {

  private $plugin;
  private $requests = [];

  function setUp(): void {
    parent::setUp();
    $this->plugin = \tangible\framework\register_plugin([
      'name' => 'freeconnect', 'title' => 'Free Connect', 'cloud_id' => 'freeconnect',
      'setting_prefix' => 'freeconnect',
    ]);
    $this->plugin->activation_url = 'https://api.example.test/api/edd';
    onboarding\register_wizard($this->plugin);
    update_option('freeconnect_distribution', 'free', false);
  }

  function tearDown(): void {
    connect\clear();
    delete_option('freeconnect_distribution');
    delete_option('tangible_onboarding_state__site');
    delete_option('tangible_onboarding_state__freeconnect');
    delete_option(onboarding\CONSENT_OUTBOX);
    delete_option(onboarding\STEWARD_OPTION);
    remove_all_filters('pre_http_request');
    $_POST = [];
    parent::tearDown();
  }

  private function ids() {
    return array_column(onboarding\resolve_plan('freeconnect', onboarding\build_facts('freeconnect'))['steps'], 'id');
  }

  private function rail() {
    return array_column(onboarding\resolve_plan('freeconnect', onboarding\build_facts('freeconnect'))['rail'], 'id');
  }

  private function welcome_html() {
    ob_start(); onboarding\render_welcome($this->plugin); return ob_get_clean();
  }

  function test_anonymous_free_is_welcome_usage_data_done() {
    // Figma "[Core] Free 01": Welcome · Usage data · Done.
    $this->assertSame(['welcome', 'usage', 'done'], $this->ids());
    $this->assertSame(['welcome', 'usage', 'done'], $this->rail());
    $this->assertStringContainsString('Connect to tangible.one', $this->welcome_html());
  }

  function test_connected_free_is_welcome_then_done() {
    // Figma "[Core] Free 01b": the usage step leaves the rail entirely.
    connect\save_state([ 'token' => Connect_TestCase::TOKEN, 'status' => 'active', 'account_name' => 'Oakhill Learning' ]);
    $this->assertSame(['welcome', 'done'], $this->ids());
    $this->assertSame(['welcome', 'done'], $this->rail());
    $html = $this->welcome_html();
    $this->assertStringContainsString('Connected as Oakhill Learning', $html);
    $this->assertStringContainsString('answer:disconnect', $html);
    $this->assertStringNotContainsString('answer:connect"', $html);
  }

  function test_connect_starts_the_grant_and_records_nothing_yet() {
    wp_set_current_user(self::factory()->user->create([ 'role' => 'administrator' ]));
    $_POST = [ 'steward_client' => '1' ];
    $this->assertNull(onboarding\handle_step_submission('freeconnect', [ 'step' => 'welcome', 'do' => 'answer:connect' ]));
    $_POST = [];
    $this->assertStringStartsWith(connect\app_base() . '/connect/authorize?', onboarding\pending_redirect());
    $this->assertSame('welcome', $this->ids()[0]);
    // No steward answer is recorded while the question is off (ASK_STEWARD).
    $this->assertNull(onboarding\get_steward());
    // tangible.one is an allowed redirect host only inside the step submission.
    $this->assertSame('nope', wp_validate_redirect(onboarding\pending_redirect(), 'nope'));
    delete_option(onboarding\STEWARD_OPTION);
  }

  function test_disconnect_from_welcome_brings_the_usage_question_back() {
    wp_set_current_user(self::factory()->user->create([ 'role' => 'administrator' ]));
    connect\save_state([ 'token' => Connect_TestCase::TOKEN, 'status' => 'active' ]);
    add_filter('pre_http_request', function () { return new \WP_Error('offline', 'no network in tests'); });
    $this->assertNull(onboarding\handle_step_submission('freeconnect', [ 'step' => 'welcome', 'do' => 'answer:disconnect' ]));
    $_POST = [];
    $this->assertSame('', connect\get_token());
    $this->assertSame(['welcome', 'usage', 'done'], $this->ids());
  }

  function test_usage_data_records_either_answer_and_stays_on_the_rail_as_done() {
    add_filter('pre_http_request', function () { return new \WP_Error('offline', 'no network in tests'); });
    onboarding\mark('freeconnect', 'welcome', 'done');
    // No answer is not an answer.
    $this->assertNull(onboarding\handle_step_submission('freeconnect', [ 'step' => 'usage', 'do' => 'continue' ]));

    foreach (['declined', 'granted'] as $answer) {
      $this->assertSame('usage', onboarding\handle_step_submission('freeconnect', [ 'step' => 'usage', 'do' => 'answer:' . $answer ]));
      $entry = get_option(onboarding\CONSENT_OUTBOX)['telemetry_extended'];
      $this->assertSame($answer, $entry['answer']);
      // The exact wording shown, rows included — provable later.
      $this->assertStringContainsString('Active plugins', $entry['consent_text']);
      $plan = onboarding\resolve_plan('freeconnect', onboarding\build_facts('freeconnect'));
      $this->assertSame('done', $plan['current']);
      $this->assertSame('done', array_column($plan['rail'], 'state', 'id')['usage']);
      // Back reopens the question.
      $this->assertSame('usage', onboarding\handle_step_submission('freeconnect', [ 'step' => 'done', 'do' => 'back' ]));
      $this->assertArrayNotHasKey('telemetry_extended', get_option(onboarding\CONSENT_OUTBOX));
    }
    unset($_POST['answer']);
  }

  function test_the_done_band_asks_an_anonymous_site_for_an_address() {
    add_filter('pre_http_request', function () { return new \WP_Error('offline', 'no network in tests'); });
    onboarding\mark('freeconnect', 'welcome', 'done');
    onboarding\record_consent_answer('telemetry_extended', 'declined', 'wording v1');
    $plan = onboarding\resolve_plan('freeconnect', onboarding\build_facts('freeconnect'));
    $this->assertSame('done', $plan['current']);
    ob_start(); ($plan['steps'][0]['render'])($this->plugin); $html = ob_get_clean();
    $this->assertStringContainsString('name="marketing_email"', $html);

    $_POST = [ 'marketing_email' => 'not an address' ];
    $this->assertNull(onboarding\handle_step_submission('freeconnect', [ 'step' => 'done', 'do' => 'continue' ]));
    $this->assertArrayNotHasKey('marketing', get_option(onboarding\CONSENT_OUTBOX));

    $_POST = [ 'marketing_email' => 'owner@example.test' ];
    $this->assertSame('done', onboarding\handle_step_submission('freeconnect', [ 'step' => 'done', 'do' => 'continue' ]));
    $_POST = [];
    $entry = get_option(onboarding\CONSENT_OUTBOX)['marketing'];
    $this->assertSame([ 'granted', 'owner@example.test' ], [ $entry['answer'], $entry['email'] ]);
  }

  function test_connected_consent_sync_sends_the_token_header_and_no_key() {
    onboarding\record_consent_answer('telemetry_extended', 'granted', 'wording v1');
    connect\save_state([ 'token' => Connect_TestCase::TOKEN, 'status' => 'active' ]);
    add_filter('pre_http_request', function ($pre, $args, $url) {
      $this->requests[] = $args;
      return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode([ 'success' => true, 'synced' => 1 ]) ];
    }, 10, 3);
    onboarding\attempt_consent_sync($this->plugin);
    $this->assertCount(1, $this->requests);
    $this->assertSame(Connect_TestCase::TOKEN, $this->requests[0]['headers'][connect\HEADER]);
    $this->assertSame('', (string) $this->requests[0]['body']['license']);
    $this->assertNotFalse($this->requests[0]['sslverify'] ?? true);   // WP's verified default
    $this->assertTrue(get_option(onboarding\CONSENT_OUTBOX)['telemetry_extended']['synced']);
  }

  private function consent_needed() {
    // Marketing answered elsewhere, so `needed` is the telemetry question alone.
    $facts = onboarding\build_facts('freeconnect');
    $facts->ask['marketing'] = 'skip';
    foreach (onboarding\resolve_plan('freeconnect', $facts)['steps'] as $s) {
      if ($s['id'] === 'usage') return ($s['needed'])($facts);
    }
    return false;
  }

  function test_only_an_unconnected_free_site_is_asked_about_usage_data() {
    // ADR-011 §4: licensed and connected accounts accepted the Terms.
    $this->assertTrue($this->consent_needed());
    connect\save_state([ 'token' => Connect_TestCase::TOKEN, 'status' => 'active' ]);
    $this->assertFalse($this->consent_needed());
    connect\clear();
    update_option('freeconnect_distribution', 'licensed', false);
    $this->assertFalse($this->consent_needed());
  }

  function test_the_site_setting_is_one_answer_for_the_site() {
    add_filter('pre_http_request', function () { return new \WP_Error('offline', 'no network in tests'); });
    onboarding\set_site_telemetry(false);
    $this->assertTrue(onboarding\site_telemetry_refused());
    $entry = get_option(onboarding\CONSENT_OUTBOX)['telemetry_extended'];
    $this->assertSame('declined', $entry['answer']);
    $this->assertSame(onboarding\SITE_TELEMETRY_OFF_TEXT, $entry['consent_text']);
    // Answered, so the wizard never asks it again.
    $this->assertFalse($this->consent_needed());
    onboarding\set_site_telemetry(true);
    $this->assertFalse(onboarding\site_telemetry_refused());
  }

  function test_coexists_with_a_plugin_step_named_connect() {
    // SearchSync's backend step is `connect`; the framework's must not collide.
    add_filter('tangible_onboarding_steps', function ($steps, $facts, $name = '') {
      if ($name === 'freeconnect') $steps[] = [ 'id' => 'connect', 'label' => 'Backend', 'weight' => 50 ];
      return $steps;
    }, 10, 3);
    $ids = $this->ids();
    $this->assertContains('connect', $ids);
    $this->assertContains('welcome', $ids);
  }

  function test_unverified_shows_the_connected_box_with_one_plain_line() {
    // Spec §4 (amended 2026-10-14): one connected state; no reasons, no Check again.
    connect\save_state([ 'token' => Connect_TestCase::TOKEN, 'status' => 'unverified', 'account_name' => 'Acme' ]);
    $lines = [
      'public' => 'We&#039;ll finish linking this site once it&#039;s online.',
      'local'  => 'This is a local site, so it&#039;s linked to your account without the online check.',
    ];
    foreach ($lines as $kind => $line) {
      add_filter('tangible_connect_is_local_site', $kind === 'local' ? '__return_true' : '__return_false');
      $html = $this->welcome_html();
      remove_all_filters('tangible_connect_is_local_site');
      $this->assertStringContainsString('Connected as Acme', $html);
      $this->assertStringContainsString('answer:disconnect', $html);
      $this->assertStringContainsString($line, $html);
      $this->assertStringNotContainsString($lines[$kind === 'local' ? 'public' : 'local'], $html);
      $this->assertStringNotContainsString('connect_check', $html);
      $this->assertStringNotContainsString('wp-json', $html);
    }
    // Verified: the line goes away.
    connect\save_state([ 'token' => Connect_TestCase::TOKEN, 'status' => 'active', 'account_name' => 'Acme' ]);
    $this->assertStringNotContainsString('finish linking', $this->welcome_html());
  }

  function test_get_started_with_a_pending_connection_moves_on() {
    connect\save_state([ 'token' => Connect_TestCase::TOKEN, 'status' => 'pending' ]);
    $_POST = [];
    $this->assertSame('welcome', onboarding\handle_step_submission('freeconnect', [ 'step' => 'welcome', 'do' => 'continue' ]));
    $this->assertSame(Connect_TestCase::TOKEN, connect\get_token());
  }

  function test_a_revoked_token_on_consent_sync_falls_back_to_anonymous() {
    onboarding\record_consent_answer('telemetry_extended', 'granted', 'wording v1');
    connect\save_state([ 'token' => Connect_TestCase::TOKEN, 'status' => 'active' ]);
    add_filter('pre_http_request', function () {
      return [ 'response' => [ 'code' => 401 ], 'body' => wp_json_encode([ 'success' => false, 'error' => 'connection_revoked' ]) ];
    });
    onboarding\attempt_consent_sync($this->plugin);
    $this->assertSame('', connect\get_token());
    $this->assertFalse(get_option(onboarding\CONSENT_OUTBOX)['telemetry_extended']['synced']);
  }
}

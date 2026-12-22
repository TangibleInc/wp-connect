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

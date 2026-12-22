<?php
/**
 * The shell's own steps — Cristian's core screens (Plugin Wizard Figma,
 * "[Core] Free/Pro 01–03", 2026-10-14). Three appear in a wizard:
 *
 *   Welcome     every plugin, first (welcome.php). Carries the licence key
 *               (paid), the Connect card (free) and the "installing this for
 *               a client" checkbox (the steward answer). Licence, Connect and
 *               steward used to be rail steps of their own; their logic is
 *               below and in connect/step.php, called from Welcome.
 *   Usage data  anonymous sites only (free, not connected — ADR-011): the
 *               telemetry ask, once per site. Paid and connected sites never
 *               see it; their Terms are the grant.
 *   Done        every plugin, last. Next-step links, plugin notices, and the
 *               release-notes band whose button finishes setup.
 *
 * Choice / Credentials / Verified-state are plugin archetypes: whatever a
 * plugin needs there is its business, the shell just supplies the infra
 * (render/handle contract, the WP_Error test path, submit_label).
 *
 * ## The usage-data ask, in the Wordfence shape
 *
 * The competitive teardown found exactly one decent consent flow shipping at
 * 4M+ installs: forced, unbiased Yes/No that refuses a non-answer. The
 * properties survive the redesign: two footer buttons of equal standing,
 * nothing preselected, no Continue that could mean either — and the payload
 * is SHOWN, this site's actual values, not a policy link.
 *
 * ## The consent outbox
 *
 * Account facts live server-side and this module records no local shadow of
 * them. But an answer given in a wizard must reach the server, and the site
 * may not reach our API at that moment — so the answer lands in a local
 * outbox (option `tangible_consent_outbox`): exact wording shown, answer,
 * time, synced=false. The platform client claims and syncs it; until then
 * build_facts reads it as "answered, sync pending" so the wizard never
 * re-asks its own unsynced answer. Client half of the integrationOutbox
 * pattern — the envelope, not the record.
 */
namespace tangible\onboarding;

use tangible\framework;
use tangible\onboarding;

/**
 * Free (distribution decided by the server, cached by the updater from its
 * update check). Before the first answer is cached there is nothing to go on,
 * and the licence step's own machinery predicate decides alone.
 */
/** Free and not connected: the server knows only a URL and a plugin name. */
function is_anonymous($plugin) {
  $connected = function_exists('tangible\\connect\\get_active_token')
    && \tangible\connect\get_active_token() !== '';
  return is_free_distribution($plugin) && !$connected;
}

function is_free_distribution($plugin) {
  if (!$plugin) return false;
  if (function_exists('tangible\\updater\\is_free_distribution')
    && \tangible\updater\is_free_distribution($plugin)) return true;
  $known = function_exists('tangible\\updater\\is_distribution_known')
    && \tangible\updater\is_distribution_known($plugin);
  // No verdict, and THIS plugin never registered with the updater: a build that
  // ships without it (wordpress.org forbids self-updating). Nothing can hold a
  // licence key or unlock paid features in it, so it is free by construction —
  // otherwise it would stay "unknown" forever and never be asked anything a free
  // plugin is asked. A registered plugin waits for the server's verdict.
  return !$known && !registered_with_updater($plugin);
}

/**
 * The updater registered THIS plugin — another plugin's updater on the site
 * doesn't count. Evidence: its update checker, or the activation_url the
 * updater's register_plugin() gives it (see licence_applies()). A wordpress.org
 * build must not pass activation_url itself, or it reads as registered.
 */
function registered_with_updater($plugin) {
  if (!empty($plugin->activation_url)) return true;
  if (!class_exists('tangible\\updater') || !isset(\tangible\updater::$instance)) return false;
  $checkers = (array) (\tangible\updater::$instance->update_checkers ?? []);
  return isset($checkers[ $plugin->name ?? '' ]);
}

/**
 * Paid: the server has answered and the answer was not free. Unknown is not
 * paid, and neither is a plugin without the updater (a wordpress.org build).
 */
function is_licensed_distribution($plugin) {
  return $plugin && function_exists('tangible\\updater\\is_distribution_known')
    && \tangible\updater\is_distribution_known($plugin)
    && !is_free_distribution($plugin);
}

/**
 * A development site: WordPress's own environment type when set to local or
 * development, else a host that only resolves on a developer's machine.
 * WP_ENVIRONMENT_TYPE defaults to production, so the host check does most of
 * the work in practice. Staging is not dev: a staging clone of a live site
 * normally carries the licence.
 */
function is_dev_site() {
  $dev = in_array(wp_get_environment_type(), ['local', 'development'], true);
  if (!$dev) {
    // One host rule, shared with Connect's is_local_site().
    $dev = \tangible\connect\is_local_host(wp_parse_url(home_url(), PHP_URL_HOST));
  }
  return (bool) apply_filters('tangible_onboarding_is_dev_site', $dev);
}

/**
 * Whether the platform knows who this site belongs to: a licence key (paid)
 * or an active Connect token (connected free). With neither, an email answer
 * has no account to land on, so the wizard asks for the address itself and
 * the platform confirms it first (double opt-in).
 */
function has_account_identity($plugin) {
  $key = $plugin && function_exists('tangible\\updater\\get_license_key')
    ? \tangible\updater\get_license_key($plugin) : '';
  $connected = function_exists('tangible\\connect\\get_active_token')
    && \tangible\connect\get_active_token() !== '';
  return !empty($key) || $connected;
}

/** The name a sentence uses ("Design Upgrade works…"); the title otherwise. */
function short_title($plugin) {
  $args = $plugin ? wizard_args($plugin->name) : [];
  return (string) ($args['short_title'] ?? ($plugin->title ?? ($plugin->name ?? '')));
}

// ── Licence — part of Welcome on paid builds ─────────────────────────────

/**
 * A licence ask needs activation machinery behind it, or it could only end
 * in an error, and "no machinery" has three spellings:
 *
 *   no cloud_id            — a free build, nothing to activate
 *   no updater functions   — the wp.org build deliberately ships without the
 *                            updater (two things claiming one slug)
 *   no activation_url      — THIS plugin never registered with the updater,
 *                            even though another plugin on the site loaded
 *                            its functions. activation_url is only defaulted
 *                            inside the updater's own register_plugin(), so
 *                            without it the key would be posted to null.
 *
 * function_exists() answers a site-wide question; activation_url answers the
 * per-plugin one, which is the question that actually matters here. Same
 * predicate attempt_consent_sync() uses above, for the same reason.
 */
function licence_applies($plugin) {
  return $plugin && !empty($plugin->cloud_id) && !empty($plugin->activation_url)
    && function_exists('tangible\\updater\\get_license_key')
    && !is_free_distribution($plugin);
}

function licence_is_active($plugin) {
  return $plugin && function_exists('tangible\\updater\\get_license_status')
    && in_array(\tangible\updater\get_license_status($plugin), ['valid', 'active'], true);
}

const LICENCE_INFO_OPTION = 'tangible_onboarding_licence__';

/** What the last activation said about the licence: item name, expiry. */
function licence_info($plugin) {
  $info = get_option(LICENCE_INFO_OPTION . $plugin->name, []);
  return is_array($info) ? $info : [];
}

/**
 * Activate $key for $plugin — a REAL activation, through the updater's own
 * machinery; no second activation path exists. Returns true or a WP_Error
 * whose message the shell shows. The outcome rules, so no state leaks water:
 *
 *   key rejected (invalid/expired/revoked/no seats/site inactive)
 *     → WP_Error with the updater's own message; Welcome stays open.
 *       A wrong key fails HERE, not at the first missed update.
 *   our API unreachable (timeout, DNS, firewall)
 *     → the key is SAVED, status set to the real error-free unknown, and
 *       setup goes on. OUR outage never blocks THEIR setup; the updater's
 *       cron checker retries and the plugins-row notice reappears if the
 *       key turns out bad.
 *   success
 *     → status stored where settings page, plugins row and hub all read it,
 *       so no surface can disagree. If the response carries an `onboarding`
 *       block (steward, consent decisions), it is cached as facts for the
 *       rest of this wizard; its expiry is kept for Welcome's status line.
 */
function activate_licence($plugin, $key) {
  if (!function_exists('tangible\\updater\\cloud_endpoint')) {
    return new \WP_Error('tangible_onboarding', __('The updater module is not available on this site.', 'tangible-framework'));
  }

  // A different key can mean a different ACCOUNT: stale decisions from the
  // old account must never govern the new one's wizard, so the facts cache
  // dies with the old key. The activation response repopulates it.
  delete_option('tangible_onboarding_facts_cache__' . $plugin->name);
  delete_option(LICENCE_INFO_OPTION . $plugin->name);

  // Save first — the exact subfield the update checker reads. Even on the
  // deferred path, updates must query with this key.
  framework\update_plugin_settings($plugin, [
    \tangible\updater\get_license_key_setting_field() => $key,
  ]);

  $response = \tangible\updater\cloud_endpoint($plugin, $key, 'activate_license');

  if (is_wp_error($response)) {
    // Unreachable ≠ rejected. Defer, don't block.
    \tangible\updater\set_license_status($plugin, 'pending');
    return true;
  }

  $body = \tangible\updater\response_body($response);
  $code = \tangible\updater\response_code($response);

  if ($code === 403 || empty($body->success)) {
    \tangible\updater\set_license_status($plugin, $body->license ?? 'invalid');
    $failed = __('License validation failed.', 'tangible-framework');
    $message = $code === 403
      ? ($body->error ?? $failed)
      : \tangible\updater\check_license_response($body, $plugin);
    return new \WP_Error('tangible_onboarding', is_string($message) ? $message : $failed);
  }

  \tangible\updater\set_license_status($plugin, $body->license ?? 'valid');
  update_option(LICENCE_INFO_OPTION . $plugin->name, array_filter([
    'item'    => sanitize_text_field($body->item_name ?? ''),
    'expires' => sanitize_text_field($body->expires ?? ''),
  ]), false);

  // The facts seam: when the platform's activate response carries onboarding
  // decisions, they land here and build_facts reads them.
  if (!empty($body->onboarding)) {
    // Deep-convert: a (array) cast is shallow and leaves nested stdClass
    // objects, which the reader's is_array guard then rejects — the bug
    // where a good skip/skip block was ignored and answered questions were
    // asked again.
    $data = json_decode(wp_json_encode($body->onboarding), true);
    update_option('tangible_onboarding_facts_cache__' . $plugin->name,
      [ 'at' => time(), 'data' => is_array($data) ? $data : [] ], false);
  }
  // Answers given before the key existed can be delivered now.
  attempt_consent_sync($plugin);
  return true;
}

/**
 * Welcome's Get started, for the licence half. Paid stays mandatory: no
 * active licence (or a deferred one, see above) means no way past Welcome.
 */
function handle_licence_field($plugin) {
  $key = sanitize_text_field(wp_unslash($_POST['license_key'] ?? ''));
  $existing = (string) \tangible\updater\get_license_key($plugin);
  if (licence_is_active($plugin) && ($key === '' || $key === $existing)) return true;
  if ($key === '') {
    return new \WP_Error('tangible_onboarding',
      __('Enter your license key to continue. You can find it in your tangible.one account.', 'tangible-framework'));
  }
  return activate_licence($plugin, $key);
}

/** The licence half of Welcome's form card (Figma "[Core] Pro 01 Welcome"). */
function render_licence_field($plugin) {
  $existing = (string) \tangible\updater\get_license_key($plugin);
  $status = function_exists('tangible\\updater\\get_license_status')
    ? (string) \tangible\updater\get_license_status($plugin) : '';
  $info = licence_info($plugin);
  ?>
  <h3 class="tgbl-card__title"><?php esc_html_e('Your license key', 'tangible-framework'); ?></h3>
  <p class="tgbl-card__text"><?php
    printf(
      /* translators: %s: link to the customer's tangible.one account, "tangible.one account" */
      esc_html__('Find it in your %s. It activates this site and unlocks updates.', 'tangible-framework'),
      '<a href="https://tangible.one/licensing" target="_blank" rel="noopener">' . esc_html__('tangible.one account', 'tangible-framework') . '</a>'
    ); ?></p>
  <label class="tui-visually-hidden" for="tgbl-license-key"><?php esc_html_e('License key', 'tangible-framework'); ?></label>
  <input type="text" id="tgbl-license-key" name="license_key" class="tgbl-input code" autocomplete="off"
         spellcheck="false" value="<?php echo esc_attr($existing); ?>" placeholder="TGBL-XXXX-XXXX-XXXX" />
  <?php
  if (licence_is_active($plugin)) {
    $line = __('Your license is valid.', 'tangible-framework');
    $item = $info['item'] ?? ($plugin->title ?? '');
    $expires = $info['expires'] ?? '';
    /* translators: %s: product name on the licence */
    if ($expires === 'lifetime') $line .= ' ' . sprintf(__('%s, lifetime.', 'tangible-framework'), $item);
    /* translators: 1: product name on the licence, 2: renewal date */
    elseif ($expires !== '' && strtotime($expires)) $line .= ' ' . sprintf(__('%1$s, renews %2$s.', 'tangible-framework'), $item, date_i18n('j F Y', strtotime($expires)));
    echo '<p class="tgbl-status is-ok">' . check_svg() . '<span>' . esc_html($line) . '</span></p>';
  } elseif ($status === 'pending' && $existing !== '') {
    echo '<p class="tgbl-status">' . esc_html__('Saved. tangible.one could not be reached to confirm it, so it will be checked again shortly.', 'tangible-framework') . '</p>';
  }
}

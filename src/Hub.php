<?php

declare(strict_types=1);

namespace Tangible\Connect;

use Tangible\Foundation\Plugin;

\defined('ABSPATH') || exit;

/**
 * Settings → Tangible Hub: the site's Tangible plugins, its connection to
 * tangible.one, and whether it sends usage data. It is where someone changes
 * what they chose in a plugin's setup, and it works without the onboarder.
 *
 * One page per site, however many plugins register. The page's address is the
 * framework's Hub's. While that one is showing, this one isn't: both read the
 * same connection and answers.
 *
 * Opening the page contacts tangible.one only to send an answer someone
 * already gave that couldn't be delivered before.
 */
final class Hub {
    public const PAGE = 'tangible-home';

    private const USAGE_ACTION = 'tangible_wp_connect_usage_data';

    /** The wording recorded with the switch, as the framework's. The version tag stays English, and so does the record. */
    private const USAGE_ON = 'Send usage data from this site to Tangible (site setting, telemetry v2)';
    private const USAGE_OFF = "Don't send usage data from this site to Tangible (site setting, telemetry v2)";

    /** @var array<string, Connect> */
    private array $plugins = [];

    public function __construct(
        private readonly SiteConnection $site,
        private readonly Answers $answers,
    ) {
    }

    /** List a plugin, and put the page in WordPress. Safe to call again. */
    public function add(Connect $connect): void {
        $this->plugins[$connect->plugin->slug] = $connect;
        if (false !== has_action('admin_menu', [$this, 'addPage'])) {
            return;
        }
        add_action('admin_menu', [$this, 'addPage']);
        add_action('admin_post_'.self::USAGE_ACTION, [$this, 'receiveUsageData']);
        // Early, so a plugin's own choice comes after.
        add_filter('tangible_onboarder_exit_url', [$this, 'exitSetup'], 5, 2);
        add_filter('tangible_onboarder_done', [$this, 'nameHubOnDone'], 5, 2);
    }

    public function url(): string {
        return admin_url('options-general.php?page='.self::PAGE);
    }

    // ── WordPress calls these ─────────────────────────────────────────────

    public function addPage(): void {
        // The framework's code can be loaded without its Hub showing, so ask it.
        // @phan-suppress-next-line PhanUndeclaredFunctionInCallable -- the framework's, when a plugin on the site brings it.
        if (\function_exists('tangible\hub\is_enabled') && \call_user_func('tangible\hub\is_enabled')) {
            return;
        }
        $title = __('Tangible Hub', 'tangible-connect');
        $hook = add_submenu_page('options-general.php', $title, $title, 'manage_options', self::PAGE, [$this, 'render']);
        if (\is_string($hook)) {
            add_action('load-'.$hook, [$this, 'retry']);
        }
    }

    /** Another chance to send answers still waiting. */
    public function retry(): void {
        if (current_user_can('manage_options')) {
            $this->first()?->sendPending();
        }
    }

    /**
     * Leaving a plugin's setup leads here, unless the plugin says where.
     *
     * @param mixed $url
     *
     * @return mixed
     */
    public function exitSetup($url, string $slug = '') {
        return isset($this->plugins[$slug]) ? $this->url() : $url;
    }

    /**
     * Done's button says where it goes when that is here.
     *
     * @param mixed $done
     *
     * @return mixed
     */
    public function nameHubOnDone($done, Plugin $plugin) {
        if (\is_array($done) && isset($this->plugins[$plugin->slug]) && ($done['primary']['url'] ?? null) === $this->url()) {
            $done['primary']['label'] = __('Go to Tangible Hub', 'tangible-connect');
        }

        return $done;
    }

    public function receiveUsageData(): never {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Sorry, you are not allowed to do that.', 'tangible-connect'), '', ['response' => 403]);
        }
        check_admin_referer(self::USAGE_ACTION);
        $send = '1' === ($_POST['send'] ?? '');
        $this->first()?->record('telemetry', $send, $send ? self::USAGE_ON : self::USAGE_OFF);
        wp_safe_redirect($this->url());
        exit;
    }

    public function render(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Sorry, you are not allowed to do that.', 'tangible-connect'), '', ['response' => 403]);
        }
        $this->printStyle(); ?>
        <?php // WordPress moves admin notices to after this marker: above the page, not inside it.?>
        <hr class="wp-header-end tgbl-hub-notices" />
        <div class="wrap tui-interface tgbl-hub">
          <header class="tgbl-hub__header">
            <h1><?php esc_html_e('Tangible Hub', 'tangible-connect'); ?></h1>
          </header>
          <div class="tgbl-hub__content">
            <?php $this->printOutcome($this->site->takeOutcome()); ?>
            <div class="tgbl-hub__grid">
              <div class="tgbl-hub__main"><?php $this->printPlugins(); ?></div>
              <div class="tgbl-hub__rail">
                <?php
                $this->printThisSite();
        $this->printConnection(); ?>
              </div>
            </div>
          </div>
        </div>
        <?php
    }

    // ── the page ──────────────────────────────────────────────────────────

    /** How connecting, checking or disconnecting went, once. */
    private function printOutcome(string $outcome): void {
        [$theme, $text] = match ($outcome) {
            'connected' => ['success', __('This site is connected to tangible.one.', 'tangible-connect')],
            'verified' => ['success', __('tangible.one has verified this site.', 'tangible-connect')],
            'disconnected' => ['success', __('This site is no longer connected.', 'tangible-connect')],
            'unverified' => ['warning', __('tangible.one still could not reach this site. It keeps trying, and the connection works in the meantime.', 'tangible-connect')],
            'denied' => ['neutral', __('Connection cancelled.', 'tangible-connect')],
            'error' => ['danger', __('Connecting did not work. Start again.', 'tangible-connect')],
            'revoked' => ['danger', __('The connection was revoked on tangible.one.', 'tangible-connect')],
            default => ['', ''],
        };
        if ('' === $text) {
            return;
        } ?>
        <section class="tui-notice is-theme-<?php echo esc_attr($theme); ?> tgbl-hub__flash" role="<?php echo 'danger' === $theme ? 'alert' : 'status'; ?>">
          <div class="tui-notice__inner"><div class="tui-notice__body"><?php echo esc_html($text); ?></div></div>
        </section>
        <?php
    }

    private function printPlugins(): void {
        $count = \count($this->plugins);
        $connected = $this->site->isConnected(); ?>
        <article class="tui-card is-style-solid tgbl-hub__plugins" aria-labelledby="tgbl-hub-installed">
          <div class="tui-card__inner">
            <div class="tui-card__head">
              <h2 id="tgbl-hub-installed"><?php esc_html_e('Your Tangible plugins', 'tangible-connect'); ?></h2>
              <span class="tgbl-hub__small"><?php
                /* translators: %s: number of installed Tangible plugins */
                echo esc_html(\sprintf(_n('%s installed', '%s installed', $count, 'tangible-connect'), number_format_i18n($count))); ?></span>
            </div>
            <table class="tgbl-hub__table">
              <thead>
                <tr>
                  <th scope="col"><?php esc_html_e('Plugin', 'tangible-connect'); ?></th>
                  <th scope="col"><?php esc_html_e('Version', 'tangible-connect'); ?></th>
                  <th scope="col"><?php esc_html_e('License', 'tangible-connect'); ?></th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($this->plugins as $connect) { ?>
                  <tr>
                    <th scope="row">
                      <div class="tgbl-hub__plugin">
                        <span class="tgbl-hub__tile" aria-hidden="true"><svg viewBox="0 0 24 24" width="24" height="24" fill="currentColor" focusable="false"><path fill-rule="evenodd" clip-rule="evenodd" d="M10.5 4v4h3V4H15v4h1.5a1 1 0 0 1 1 1v4l-3 4v2a1 1 0 0 1-1 1h-3a1 1 0 0 1-1-1v-2l-3-4V9a1 1 0 0 1 1-1H9V4h1.5ZM11 16.5v2h2v-2l3-4v-3H8v3l3 4Z"/></svg></span>
                        <div class="tgbl-hub__text"><span class="tgbl-hub__name"><?php echo esc_html($connect->plugin->title); ?></span></div>
                      </div>
                    </th>
                    <td><span class="tgbl-hub__value"><?php echo esc_html($connect->plugin->version); ?></span></td>
                    <td>
                      <span class="tui-chip is-size-sm is-theme-<?php echo $connected ? 'primary' : 'secondary'; ?> tgbl-hub__chip"><span class="tgbl-hub__dot" aria-hidden="true"></span><span class="tui-chip__text"><?php
                        echo esc_html($connected ? _x('Free', 'plugin edition: no license needed', 'tangible-connect') : __('Not connected', 'tangible-connect')); ?></span></span>
                      <span class="tgbl-hub__small"><?php
                        echo esc_html($connected ? __('Via your tangible.one connection', 'tangible-connect') : _x('Free', 'plugin edition: no license needed', 'tangible-connect')); ?></span>
                    </td>
                  </tr>
                <?php } ?>
              </tbody>
            </table>
          </div>
        </article>
        <?php
    }

    /** One answer about usage data, for every Tangible plugin here. */
    private function printThisSite(): void {
        $state = $this->answers->usageDataState();
        $sending = \in_array($state, ['granted', 'terms'], true);
        $text = match ($state) {
            'terms' => __('Shared under your tangible.one terms.', 'tangible-connect').' '.$this->usageDataDescription(),
            'granted' => $this->usageDataDescription(),
            'refused' => __('Not sent from this site, by any Tangible plugin.', 'tangible-connect'),
            default => __('Not sent from this site. Nobody here has been asked, and nothing is sent until someone says yes.', 'tangible-connect'),
        }; ?>
        <article class="tui-card is-style-solid" id="tgbl-hub-site" aria-labelledby="tgbl-hub-site-title">
          <div class="tui-card__inner">
            <div class="tui-card__head"><h2 id="tgbl-hub-site-title"><?php esc_html_e('This site', 'tangible-connect'); ?></h2></div>
            <div class="tui-card__body">
              <div class="tgbl-hub__usage">
                <h3><?php esc_html_e('Usage data', 'tangible-connect'); ?></h3>
                <p class="tgbl-hub__small"><?php echo esc_html($text); ?></p>
                <form class="tgbl-hub__form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                  <input type="hidden" name="action" value="<?php echo esc_attr(self::USAGE_ACTION); ?>" />
                  <input type="hidden" name="send" value="<?php echo $sending ? '0' : '1'; ?>" />
                  <?php wp_nonce_field(self::USAGE_ACTION); ?>
                  <button type="submit" class="tui-button is-size-md is-theme-primary is-style-link"><span><?php
                    echo esc_html($sending ? __('Stop sending usage data', 'tangible-connect') : __('Send usage data', 'tangible-connect')); ?></span></button>
                </form>
              </div>
            </div>
          </div>
        </article>
        <?php
    }

    private function usageDataDescription(): string {
        return __("Helps us make Tangible plugins work better on sites like yours. Shares the basics about this site: the software versions it runs, its theme and other plugins, its hosting, its page speed, and how many users and how much content it has. Never what's in your content, and never who your users or visitors are.", 'tangible-connect');
    }

    private function printConnection(): void {
        $site = $this->site; ?>
        <article class="tui-card is-style-solid" aria-labelledby="tgbl-hub-one">
          <div class="tui-card__inner">
            <div class="tui-card__head"><h2 id="tgbl-hub-one">tangible.one</h2></div>
            <div class="tui-card__body">
              <?php if ($site->isConnected()) {
                  $account = '' !== $site->accountName() ? $site->accountName() : __('your account', 'tangible-connect');
                  $email = $site->accountEmail(); ?>
                <h3><?php
                  /* translators: %s: tangible.one account name */
                  echo esc_html(\sprintf(__('Connected as %s', 'tangible-connect'), $account)); ?></h3>
                <p class="tgbl-hub__small"><?php
                  echo esc_html(('' !== $email ? $email.'. ' : '').__('Free Tangible plugins on this site take their setup answers from this account.', 'tangible-connect')); ?></p>
                <?php if (!$site->isVerified()) { ?>
                  <p class="tgbl-hub__small"><?php echo esc_html($site->unverifiedNote()); ?></p>
                  <details class="tgbl-hub__why">
                    <summary class="tgbl-hub__small"><?php esc_html_e('Why?', 'tangible-connect'); ?></summary>
                    <p class="tgbl-hub__small"><?php echo esc_html($this->unverifiedReason()); ?></p>
                    <?php if (!$site->isLocalSite()) { ?>
                      <p class="tgbl-hub__links"><?php $this->printLink($site->confirmUrl($this->url()), __('Check again', 'tangible-connect')); ?></p>
                    <?php } ?>
                  </details>
                <?php } ?>
                <p class="tgbl-hub__links">
                  <a href="<?php echo esc_url($site->manageUrl()); ?>" target="_blank" rel="noopener"><?php
                    esc_html_e('Manage on tangible.one', 'tangible-connect'); ?> <span aria-hidden="true">↗</span><span class="tui-visually-hidden"> <?php
                    esc_html_e('(opens in a new tab)', 'tangible-connect'); ?></span></a>
                  <?php $this->printLink($site->disconnectUrl($this->url()), __('Disconnect', 'tangible-connect')); ?>
                </p>
              <?php } else { ?>
                <h3><?php esc_html_e('Not connected', 'tangible-connect'); ?></h3>
                <p class="tgbl-hub__small"><?php esc_html_e('Licensed plugins work through their keys either way. Connecting keeps your free plugins\' setup answers in your account.', 'tangible-connect'); ?></p>
                <p class="tgbl-hub__links"><?php $this->printLink($site->startUrl($this->url(), (string) array_key_first($this->plugins)), __('Connect this site', 'tangible-connect')); ?></p>
              <?php } ?>
            </div>
          </div>
        </article>
        <?php
    }

    /** The technical reason tangible.one hasn't verified the site. Only here, never in a setup. */
    private function unverifiedReason(): string {
        $host = strtolower((string) wp_parse_url(site_url(), \PHP_URL_HOST));
        if ($this->site->isLocalSite()) {
            /* translators: %s: this site's host name */
            return \sprintf(__('%s is a local site, which tangible.one cannot reach from the internet, so it skips the online check. Everything the connection does for your free plugins works without it.', 'tangible-connect'), $host);
        }

        /* translators: %s: this site's host name */
        return \sprintf(__('tangible.one could not reach %s/wp-json/ to verify that this site is yours. Check that the site is public and its REST API is not blocked (Tangible Site Gate lets the check through automatically). tangible.one keeps trying; you can also check again now.', 'tangible-connect'), $host);
    }

    private function printLink(string $url, string $label): void {
        ?><a class="tui-button is-size-md is-theme-primary is-style-link" href="<?php echo esc_url($url); ?>"><span><?php echo esc_html($label); ?></span></a><?php
    }

    /** Printed on the spot, through WordPress's own style API. The version is in the address. */
    private function printStyle(): void {
        $root = \dirname(__DIR__);
        $url = set_url_scheme(plugins_url('assets/hub.css', $root.'/composer.json'));
        $built = @filemtime($root.'/assets/hub.css');
        // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- in the address, so an edit is never served from a cache.
        wp_register_style('tangible-connect-hub', $url.($built ? '?v='.$built : ''), [], null);
        wp_print_styles('tangible-connect-hub');
    }

    /** Any plugin here can carry the site's answers. */
    private function first(): ?Connect {
        $slug = array_key_first($this->plugins);

        return null === $slug ? null : $this->plugins[$slug];
    }
}

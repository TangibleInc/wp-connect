<?php

declare(strict_types=1);

namespace Tangible\Connect;

use Tangible\Foundation\Plugin;

\defined('ABSPATH') || exit;

/**
 * A plugin's questions about tangible.one, in its setup:
 *
 *   connect    the account card on Welcome
 *   telemetry  the usage data step
 *   marketing  the release notes band on Done
 *
 * They join `tangible/wp-onboarder` through its hooks and use none of its
 * code. Without it those hooks never fire, and nothing here runs. The hooks
 * fire for every plugin with a setup, so each callback first checks that the
 * plugin is its own.
 *
 * The onboarder has checked the nonce and the capability before it passes a
 * submission on. The markup uses its stylesheet.
 */
final class OnboardingSteps {
    private readonly UsageData $usageData;

    /**
     * @param string $shortTitle the plugin's name in a sentence
     * @param string $releaseNotesTitle the band's title, or '' for the default
     */
    public function __construct(
        private readonly Connect $connect,
        private readonly string $shortTitle,
        private readonly string $releaseNotesTitle,
    ) {
        $this->usageData = new UsageData($connect->site());
    }

    /** Join the onboarder's hooks. Safe to call again. */
    public function hook(): void {
        if (false !== has_filter('tangible_onboarder_steps', [$this, 'addUsageData'])) {
            return;
        }
        add_filter('tangible_onboarder_steps', [$this, 'addUsageData'], 5, 3);
        add_action('tangible_onboarder_welcome_form', [$this, 'printCard']);
        add_filter('tangible_onboarder_done', [$this, 'bringOwnButton'], 10, 2);
        add_action('tangible_onboarder_done_after', [$this, 'printBand']);
        add_filter('tangible_onboarder_done_submit', [$this, 'receiveBand'], 10, 2);
    }

    // ── Welcome: the account card ─────────────────────────────────────────

    /** Connecting is optional: Welcome's own button moves on either way. */
    public function printCard(Plugin $plugin): void {
        if (!$this->offers('connect', $plugin->slug)) {
            return;
        }
        $site = $this->connect->site();
        $setup = admin_url('admin.php?page='.$plugin->slug.'-setup');
        if ($site->isConnected()) {
            $account = '' !== $site->accountName() ? $site->accountName() : __('your tangible.one account', 'tangible-connect');
            $note = $site->unverifiedNote(); ?>
            <h3 class="tgbl-card__title"><?php esc_html_e('Connect this site to tangible.one', 'tangible-connect'); ?></h3>
            <div class="tgbl-connected" role="status">
              <span class="tgbl-connected__icon"><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="16px" height="16px" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M10.687 16.567 18.14 3.99l1.72 1.02-8.547 14.423-7.382-5.111 1.138-1.644z" clip-rule="evenodd"/></svg></span>
              <div class="tgbl-connected__body">
                <p class="tgbl-connected__title"><?php
                  /* translators: %s: tangible.one account name */
                  echo esc_html(\sprintf(__('Connected as %s', 'tangible-connect'), $account)); ?></p>
                <p><?php esc_html_e('Every free Tangible plugin on this site now uses this connection, and your setup answers follow the account.', 'tangible-connect'); ?></p>
                <?php if ('' !== $note) { ?>
                  <p><?php echo esc_html($note); ?></p>
                <?php } ?>
                <a class="tgbl-textlink" style="display:inline-block" href="<?php echo esc_url($site->disconnectUrl($setup)); ?>"><?php esc_html_e('Disconnect', 'tangible-connect'); ?></a>
              </div>
            </div>
            <?php
            return;
        } ?>
        <h3 class="tgbl-card__title"><?php esc_html_e('Connect this site to tangible.one', 'tangible-connect'); ?></h3>
        <p class="tgbl-card__text"><?php esc_html_e('Optional and free. One connection covers every free Tangible plugin on this site, so you answer setup questions once instead of once per plugin.', 'tangible-connect'); ?></p>
        <a class="tui-button is-style-outline tgbl-card__button" href="<?php echo esc_url($site->startUrl($setup, $plugin->slug)); ?>"><?php esc_html_e('Connect to tangible.one', 'tangible-connect'); ?></a>
        <?php
    }

    // ── the usage data step ───────────────────────────────────────────────

    /**
     * @param mixed $steps
     * @param mixed $facts
     *
     * @return mixed
     */
    public function addUsageData($steps, $facts, string $slug = '') {
        if (!\is_array($steps) || !$this->offers('telemetry', $slug)) {
            return $steps;
        }
        $steps[] = [
            'id' => 'usage',
            'label' => __('Usage data', 'tangible-connect'),
            'weight' => 20,
            // Kept per plugin, so this setup shows it as done. The answer
            // itself is the site's, which every plugin reads.
            'scope' => 'plugin',
            'width' => 'narrow',
            // "Don't share" is a complete answer, so there is nothing to skip.
            'skippable' => false,
            'hidden_when_skipped' => true,
            // A connected site isn't asked: its account accepted the Terms.
            'needed' => fn (): bool => !$this->connect->isConnected() && !$this->connect->isAnswered('telemetry'),
            'skip_note' => _x('on file', 'setup step state', 'tangible-connect'),
            'actions' => [
                'declined' => ['label' => __("Don't share", 'tangible-connect'), 'style' => 'outline'],
                'granted' => ['label' => __('Share usage data', 'tangible-connect'), 'style' => 'primary'],
            ],
            'render' => function (): void {
                $this->printUsageData();
            },
            'handle' => fn (): bool => $this->receiveUsageData(),
            'on_back' => function (): void {
                $this->connect->answers()->clear('telemetry_extended');
            },
        ];

        return $steps;
    }

    private function printUsageData(): void {
        ?>
        <h2><?php esc_html_e('Share usage data from this site?', 'tangible-connect'); ?></h2>
        <p class="step-intro"><?php
          /* translators: %s: plugin's short name */
          echo esc_html(\sprintf(__('Optional. %s works exactly the same either way, so No is a complete answer.', 'tangible-connect'), $this->shortTitle)); ?></p>
        <section class="tgbl-card">
          <h3 class="tgbl-card__title"><?php esc_html_e('Exactly what would be sent', 'tangible-connect'); ?></h3>
          <dl class="tgbl-facts">
            <?php foreach ($this->usageData->rows($this->connect->plugin) as $key => $value) { ?>
              <div class="tgbl-facts__row"><dt><?php echo esc_html($this->usageData->label((string) $key)); ?></dt><dd><?php echo esc_html($value); ?></dd></div>
            <?php } ?>
          </dl>
          <p class="tgbl-card__note"><?php echo esc_html($this->usageData->note()); ?></p>
        </section>
        <?php
    }

    private function receiveUsageData(): bool {
        $answer = $this->posted('answer');
        if (!\in_array($answer, ['granted', 'declined'], true)) {
            return false;
        }
        $wording = $this->usageData->wording($this->usageData->rows($this->connect->plugin));
        $this->connect->record('telemetry', 'granted' === $answer, $wording);

        return true;
    }

    // ── Done: the release notes band ──────────────────────────────────────

    /**
     * The band has its own finishing button, so Done leaves its own out.
     *
     * @param mixed $done
     *
     * @return mixed
     */
    public function bringOwnButton($done, Plugin $plugin) {
        if (\is_array($done) && $this->asksMarketing($plugin->slug)) {
            $done['submit_in_body'] = true;
        }

        return $done;
    }

    public function printBand(Plugin $plugin): void {
        if (!$this->asksMarketing($plugin->slug)) {
            return;
        } ?>
        <section class="tgbl-band tgbl-optin">
          <h3 class="tgbl-band__title"><?php echo esc_html($this->bandTitle()); ?></h3>
          <?php if (!$this->connect->isConnected()) { ?>
            <label class="tgbl-band__label" for="tgbl-marketing-email"><?php esc_html_e('Send to', 'tangible-connect'); ?></label>
            <input type="email" id="tgbl-marketing-email" name="marketing_email" class="tgbl-input" required
                   value="<?php echo esc_attr(wp_get_current_user()->user_email); ?>" />
          <?php } else { ?>
            <p class="tgbl-band__label"><?php esc_html_e('Send to', 'tangible-connect'); ?></p>
            <p class="tgbl-band__value"><?php echo esc_html($this->accountAddress()); ?></p>
          <?php } ?>
          <button class="tui-button is-theme-primary tgbl-band__submit" type="submit" name="do" value="continue"><?php esc_html_e('Finish Setup', 'tangible-connect'); ?> 🎉</button>
        </section>
        <?php
    }

    /**
     * Record the opt-in when Done is finished with the band shown.
     *
     * @param mixed $ok true, or what keeps Done open: false or a WP_Error
     *
     * @return mixed
     */
    public function receiveBand($ok, Plugin $plugin) {
        if (true !== $ok || !$this->asksMarketing($plugin->slug)) {
            return $ok;
        }
        $email = '';
        if (!$this->connect->isConnected()) {
            // Confirmed by email before anything is sent to it.
            $email = sanitize_email($this->posted('marketing_email'));
            if (!is_email($email)) {
                return new \WP_Error('tangible_connect', __('Enter an email address for the release notes.', 'tangible-connect'));
            }
        }
        $wording = $this->bandTitle().'. Recorded when Finish Setup is pressed with this box shown. (plugin wizard opt-in v3, Done band)';
        $this->connect->record('marketing', true, $wording, $email);

        return true;
    }

    /** What the band is titled, and what the record says it was. */
    private function bandTitle(): string {
        if ('' !== $this->releaseNotesTitle) {
            return $this->releaseNotesTitle;
        }

        /* translators: %s: plugin name */
        return \sprintf(__('Get release notes from the makers of %s', 'tangible-connect'), $this->shortTitle);
    }

    private function accountAddress(): string {
        $masked = $this->connect->site()->accountEmail();

        return '' !== $masked
            /* translators: %s: the account's email address, partly masked */
            ? \sprintf(__('%s, your tangible.one account email', 'tangible-connect'), $masked)
            : __('The email on your tangible.one account', 'tangible-connect');
    }

    // ── shared ────────────────────────────────────────────────────────────

    /** Whether a screen is this plugin's, and the plugin asks this there. */
    private function offers(string $question, string $slug): bool {
        return $slug === $this->connect->plugin->slug && $this->connect->offers($question);
    }

    private function asksMarketing(string $slug): bool {
        return $this->offers('marketing', $slug) && !$this->connect->isAnswered('marketing');
    }

    private function posted(string $key): string {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- the onboarder verified the nonce; each caller checks the value.
        $value = wp_unslash($_POST[$key] ?? '');

        return \is_string($value) ? $value : '';
    }
}

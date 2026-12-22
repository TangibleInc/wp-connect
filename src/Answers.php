<?php

declare(strict_types=1);

namespace Tangible\Connect;

use Tangible\Foundation\Plugin;

\defined('ABSPATH') || exit;

/**
 * What people on this site agreed to or refused: usage data and marketing.
 *
 * One answer per question for the whole site, whichever Tangible plugin asked.
 * An answer is stored first and applies at once, whether or not tangible.one
 * can be reached. It is then delivered, and kept as unsent until that works.
 *
 * The option and the shape of its entries are the framework's
 * (`tangible\onboarding`, the consent outbox), so a no given to a plugin on
 * either one stops both. An entry:
 *
 *   answer        'granted' or 'declined'
 *   consent_text  the exact wording shown
 *   email         the address typed, for marketing on an unconnected site
 *   at            when, in seconds
 *   op            this answer's own id, so a retry is recorded once
 *   synced        whether tangible.one has it; synced_at says since when
 *   withdraws     tangible.one holds an earlier yes, which a no takes back
 *
 * An entry with no answer is a question that was reopened with Back after a
 * yes was delivered. It counts as unanswered, and remembers that yes.
 *
 * One kind of answer waits elsewhere: a marketing yes with a typed address, the
 * sign-up. The framework sends whatever is unsent in the shared option as its
 * own license's account, without the address, which would sign up someone else.
 * So a sign-up stays in an option of this package's own until it is delivered,
 * and is then recorded in the shared one as sent.
 */
final class Answers {
    private const OPTION = 'tangible_consent_outbox';

    /** The waiting sign-up: one entry, as above. */
    private const SIGN_UP_OPTION = 'tangible_connect_signup';

    private const SIGN_UP = 'marketing';

    public function __construct(private readonly SiteConnection $site) {
    }

    /** This site's answer, 'granted' or 'declined', or null when nobody has answered here. */
    public function answer(string $wireKey): ?string {
        return $this->answerIn($this->entries()[$wireKey] ?? null);
    }

    /** Whether there is an answer, given on this site or already held by the connected account. */
    public function isAnswered(string $wireKey): bool {
        return null !== $this->answer($wireKey) || $this->site->accountHasAnswered($wireKey);
    }

    /** Store an answer. $wording is the exact text the person saw. Sending it is send()'s job. */
    public function record(string $wireKey, bool $granted, string $wording, string $email = ''): void {
        $entries = $this->freshSharedEntries();
        $holdsYes = $this->platformHoldsYes($entries[$wireKey] ?? null);
        $answer = $granted ? 'granted' : 'declined';
        $entry = [
            'email' => $email,
            'answer' => $answer,
            'consent_text' => $wording,
            'at' => time(),
            'synced' => false,
            'op' => wp_generate_uuid4(),
        ] + ($holdsYes ? ['withdraws' => true] : []);
        // Either way, an earlier answer to the question is replaced in both places.
        if (self::SIGN_UP === $wireKey && $granted && '' !== $email && !$this->site->isConnected()) {
            $this->clear($wireKey);
            update_option(self::SIGN_UP_OPTION, $entry, false);
        } else {
            $entries[$wireKey] = $entry;
            update_option(self::OPTION, $entries, false);
            if (self::SIGN_UP === $wireKey) {
                delete_option(self::SIGN_UP_OPTION);
            }
        }
        do_action('tangible_consent_recorded', $wireKey, $answer);
    }

    /** Reopen a question, for Back. A yes already delivered isn't forgotten: a later no must take it back. */
    public function clear(string $wireKey): void {
        $entries = $this->freshSharedEntries();
        if ($this->platformHoldsYes($entries[$wireKey] ?? null)) {
            $entries[$wireKey] = ['withdraws' => true, 'synced' => true];
        } else {
            unset($entries[$wireKey]);
        }
        update_option(self::OPTION, $entries, false);
        if (self::SIGN_UP === $wireKey) {
            delete_option(self::SIGN_UP_OPTION);
        }
    }

    /**
     * What this site does with usage data:
     *
     *   refused  someone said no: nothing is sent, whatever else applies
     *   granted  someone said yes
     *   terms    connected, and the account's Terms are the yes
     *   none     nobody was asked: nothing is sent
     */
    public function usageDataState(): string {
        return match ($this->answer('telemetry_extended')) {
            'declined' => 'refused',
            'granted' => 'granted',
            default => $this->site->isConnected() ? 'terms' : 'none',
        };
    }

    /**
     * Deliver what is waiting on behalf of a plugin. Does nothing when nothing
     * is waiting. A failure of any kind leaves the answers for the next try.
     *
     * It takes one request, or two when the site connected while a sign-up was
     * waiting: that one still belongs to the address typed, not to the account.
     */
    public function send(Plugin $plugin): void {
        $signUp = $this->signUp();
        if (null === $signUp) {
            // A newer answer replaced it, or there is none. It mustn't come back.
            delete_option(self::SIGN_UP_OPTION);
        } elseif ($this->site->isConnected()) {
            $this->deliver($plugin, [self::SIGN_UP => $signUp], false);
            $this->deliver($plugin, $this->sharedEntries(), true);

            return;
        }
        $this->deliver($plugin, $this->entries(), $this->site->isConnected());
    }

    /**
     * Deliver those of these entries that are waiting, in one request.
     *
     * @param array<string, mixed> $entries
     * @param bool $connected as the connected account, or as nobody in particular
     */
    private function deliver(Plugin $plugin, array $entries, bool $connected): void {
        $answers = $ops = [];
        foreach ($entries as $wireKey => $entry) {
            if (!$this->isWaiting($entry, $connected)) {
                continue;
            }
            $answer = [
                'key' => (string) $wireKey,
                'answer' => (string) $this->answerIn($entry),
                'consentText' => (string) ($entry['consent_text'] ?? ''),
                'at' => (int) ($entry['at'] ?? 0) * 1000, // tangible.one counts in milliseconds
            ];
            // Connected, tangible.one uses the account's own verified address.
            if (!$connected && self::SIGN_UP === $wireKey && !empty($entry['email'])) {
                $answer['email'] = (string) $entry['email'];
            }
            $answers[] = $answer;
            $ops[$wireKey] = $this->operation((string) $wireKey, $entry);
        }
        if ([] === $answers) {
            return;
        }

        $result = $this->site->post('/api/edd', [
            'edd_action' => 'tangible_sync_consent',
            'license' => '',
            // A connection is bound to the address wp-admin lives at.
            'url' => $connected ? site_url() : home_url(),
            'slug' => $plugin->slug,
            'version' => $plugin->version,
            // The same answers retried are the same operation, recorded once.
            'source_operation_id' => 'wizard-batch:'.md5(implode('|', $ops)),
            'answers' => (string) wp_json_encode($answers),
        ], false, $connected);
        if (is_wp_error($result)) {
            return;
        }
        [$code, $body] = $result;
        if ($connected && 401 === $code) {
            // Revoked on tangible.one. The answers wait for whatever comes next.
            $this->site->forget();

            return;
        }
        if (!empty($body['success'])) {
            $this->markSent($ops);
        }
    }

    /**
     * Mark what was delivered, and only that: an answer changed while the
     * request was out has another id, and stays waiting.
     *
     * @param array<string, string> $ops
     */
    private function markSent(array $ops): void {
        $entries = $this->freshSharedEntries();
        $signUp = $this->signUp();
        $signedUp = null !== $signUp && $this->operation(self::SIGN_UP, $signUp) === ($ops[self::SIGN_UP] ?? null);
        if ($signedUp) {
            // Delivered, so it can be shared.
            $entries[self::SIGN_UP] = $signUp;
        }
        foreach ($ops as $wireKey => $op) {
            $entry = $entries[$wireKey] ?? null;
            if (\is_array($entry) && $this->operation($wireKey, $entry) === $op) {
                $entries[$wireKey]['synced'] = true;
                $entries[$wireKey]['synced_at'] = time();
            }
        }
        update_option(self::OPTION, $entries, false);
        if ($signedUp) {
            delete_option(self::SIGN_UP_OPTION);
        }
    }

    /**
     * Whether an entry may leave the site now. An unconnected site's plain no
     * stays here: sending it would be the very contact the person refused. It
     * waits in case the site connects. A no that takes back a delivered yes goes.
     *
     * @param mixed $entry
     */
    private function isWaiting($entry, bool $connected): bool {
        $answer = $this->answerIn($entry);
        if (null === $answer || !empty($entry['synced'])) {
            return false;
        }

        return $connected || 'granted' === $answer || !empty($entry['withdraws']);
    }

    /** @param mixed $entry */
    private function platformHoldsYes($entry): bool {
        return \is_array($entry)
            && (!empty($entry['withdraws']) || (!empty($entry['synced']) && 'granted' === $this->answerIn($entry)));
    }

    /** @param mixed $entry */
    private function answerIn($entry): ?string {
        $answer = \is_array($entry) ? $entry['answer'] ?? null : null;

        return \in_array($answer, ['granted', 'declined'], true) ? $answer : null;
    }

    /** @param array<string, mixed> $entry */
    private function operation(string $wireKey, array $entry): string {
        return (string) ($entry['op'] ?? $wireKey.':'.($entry['at'] ?? 0));
    }

    /**
     * Every answer in force: the shared ones, and a waiting sign-up.
     *
     * @return array<string, mixed>
     */
    private function entries(): array {
        $signUp = $this->signUp();

        return (null !== $signUp ? [self::SIGN_UP => $signUp] : []) + $this->sharedEntries();
    }

    /**
     * The waiting sign-up, or null. record() empties the shared entry when it
     * stores one, so an answer there came later, from a plugin on the
     * framework, and wins.
     *
     * @return array<string, mixed>|null
     */
    private function signUp(): ?array {
        $entry = get_option(self::SIGN_UP_OPTION);
        if (!\is_array($entry) || null === $this->answerIn($entry)) {
            return null;
        }

        return null === $this->answerIn($this->sharedEntries()[self::SIGN_UP] ?? null) ? $entry : null;
    }

    /** @return array<string, mixed> */
    private function sharedEntries(): array {
        $entries = get_option(self::OPTION, []);

        return \is_array($entries) ? $entries : [];
    }

    /**
     * The shared entries as they are now, not as this request first read them:
     * another request may have written since. For reading just before a write.
     *
     * @return array<string, mixed>
     */
    private function freshSharedEntries(): array {
        wp_cache_delete(self::OPTION, 'options');
        wp_cache_delete(self::SIGN_UP_OPTION, 'options');

        return $this->sharedEntries();
    }
}

<?php

declare(strict_types=1);

namespace Tangible\Connect;

use Tangible\Foundation\Identity;
use Tangible\Foundation\Plugin;

\defined('ABSPATH') || exit;

/**
 * A plugin's way to talk to tangible.one.
 *
 *   $connect = Connect::register($plugin, [
 *       'identity' => new SiteIdentity(),
 *   ]);
 *
 * register() is the package's one static entry point. What it returns is an
 * ordinary object that belongs to the plugin.
 */
final class Connect {
    /** The questions a plugin can offer in its setup. */
    private const QUESTIONS = ['connect', 'telemetry', 'marketing'];

    /** The questions that get an answer, and tangible.one's names for them. */
    private const WIRE_KEYS = ['telemetry' => 'telemetry_extended', 'marketing' => 'marketing'];

    /** @var array<string, self> */
    private static array $registered = [];

    /** One per site, whatever the number of plugins. */
    private static ?SiteConnection $siteConnection = null;

    /** One per site too: an answer covers every plugin on it. */
    private static ?Answers $siteAnswers = null;

    /** And one page to change them on. */
    private static ?Hub $siteHub = null;

    private readonly OnboardingSteps $steps;

    /**
     * @param list<string> $questions
     * @param array<string, mixed> $args
     */
    private function __construct(
        public readonly Plugin $plugin,
        public readonly Identity $identity,
        private readonly array $questions,
        private readonly SiteConnection $site,
        private readonly Answers $answers,
        private readonly Hub $hub,
        array $args,
    ) {
        $text = static fn (string $key): string => \is_string($args[$key] ?? null) ? trim($args[$key]) : '';
        $shortTitle = $text('short_title');
        $this->steps = new OnboardingSteps($this, '' !== $shortTitle ? $shortTitle : $plugin->title, $text('release_notes_title'));
    }

    /**
     * Tell Connect about a plugin.
     *
     * $args:
     *
     *   identity             required: how the plugin identifies itself. A free
     *                        plugin's is a SiteIdentity, the only kind
     *                        supported so far
     *   onboarding           the questions its setup may ask: any of
     *                        'connect', 'telemetry' and 'marketing', or false
     *                        for none. Default: all of them
     *   short_title          the plugin's name in a sentence. Default: its
     *                        title
     *   release_notes_title  the question 'marketing' asks, already
     *                        translated. Default: "Get release notes from the
     *                        makers of …"
     *
     * The same plugin registering again gets the Connect it already has. A
     * different plugin (another file) under a slug already taken is refused.
     *
     * @param array{identity?: Identity, onboarding?: list<string>|false, short_title?: string, release_notes_title?: string} $args
     */
    public static function register(Plugin $plugin, array $args): self {
        $slug = $plugin->slug;
        $site = self::$siteConnection ??= new SiteConnection();
        $site->wire();
        $answers = self::$siteAnswers ??= new Answers($site);
        $hub = self::$siteHub ??= new Hub($site, $answers);
        $known = self::$registered[$slug] ?? null;
        if (null !== $known) {
            if ($known->plugin->file !== $plugin->file) {
                throw new \LogicException(esc_html("Connect::register(): the slug \"{$slug}\" is already registered by another plugin"));
            }

            $known->wire();

            return $known;
        }

        $identity = $args['identity'] ?? null;
        if (!$identity instanceof Identity) {
            throw new \InvalidArgumentException(esc_html("Connect::register(): \"{$slug}\" needs an identity, such as new SiteIdentity()"));
        }
        if (!$identity instanceof SiteIdentity) {
            // Everything here still answers as the site. Accepting a license
            // would send a paid plugin's answers as the connected account.
            throw new \InvalidArgumentException(esc_html("Connect::register(): \"{$slug}\" has an identity Connect can't use yet, only SiteIdentity"));
        }

        $questions = $args['onboarding'] ?? self::QUESTIONS;
        $questions = false === $questions ? [] : array_values($questions);
        foreach ($questions as $question) {
            self::refuseUnknown($question);
        }

        $connect = self::$registered[$slug] = new self($plugin, $identity, $questions, $site, $answers, $hub, $args);
        $connect->wire();

        return $connect;
    }

    /** Whether the plugin's setup may ask this question: 'connect', 'telemetry' or 'marketing'. */
    public function offers(string $question): bool {
        self::refuseUnknown($question);

        return \in_array($question, $this->questions, true);
    }

    /** Whether the site is connected to a tangible.one account. One answer for every free plugin on it. */
    public function isConnected(): bool {
        return $this->site->isConnected();
    }

    /** The connection this plugin shares with the site's other free plugins. */
    public function site(): SiteConnection {
        return $this->site;
    }

    /**
     * Whether a question already has an answer: 'telemetry' or 'marketing'.
     * One answer covers the whole site, and an answer the connected account
     * gave elsewhere counts.
     */
    public function isAnswered(string $question): bool {
        return $this->answers->isAnswered(self::wireKey($question));
    }

    /**
     * Store someone's answer to 'telemetry' or 'marketing', and try to send
     * it. It applies at once; if tangible.one can't be reached it is sent
     * later.
     *
     * The caller has checked that this person may answer for the site.
     *
     * @param string $wording the exact text they saw, kept as the record
     * @param string $email the address they typed, for marketing on a site that isn't connected
     */
    public function record(string $question, bool $granted, string $wording, string $email = ''): void {
        $this->answers->record(self::wireKey($question), $granted, $wording, $email);
        $this->sendPending();
    }

    /** Send any answers still waiting. Contacts nobody when there are none. */
    public function sendPending(): void {
        $this->answers->send($this->plugin);
    }

    /** The site's answers, shared by every plugin on it. */
    public function answers(): Answers {
        return $this->answers;
    }

    /** WordPress calls this: opening the plugin's setup is another chance to send what is waiting. */
    public function retryOnSetup(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only compares which page is open.
        if (($_GET['page'] ?? '') === $this->plugin->slug.'-setup' && current_user_can('manage_options')) {
            $this->sendPending();
        }
    }

    private function wire(): void {
        $this->steps->hook();
        $this->hub->add($this);
        if (false === has_action('admin_init', [$this, 'retryOnSetup'])) {
            add_action('admin_init', [$this, 'retryOnSetup']);
        }
    }

    private static function wireKey(string $question): string {
        return self::WIRE_KEYS[$question]
            ?? throw new \InvalidArgumentException(esc_html("Connect: \"{$question}\" isn't a question with an answer, only ".implode(', ', array_keys(self::WIRE_KEYS))));
    }

    /** A misspelt question would otherwise go unasked, and nobody would know why. */
    private static function refuseUnknown(string $question): void {
        if (!\in_array($question, self::QUESTIONS, true)) {
            throw new \InvalidArgumentException(esc_html("Connect: there is no question \"{$question}\", only ".implode(', ', self::QUESTIONS)));
        }
    }
}

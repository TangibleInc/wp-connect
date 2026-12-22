<?php

declare(strict_types=1);

namespace Tangible\Connect;

use Tangible\Foundation\Plugin;

\defined('ABSPATH') || exit;

/**
 * A plugin's way to talk to tangible.one.
 *
 *   $connect = Connect::register($plugin, [
 *       'identity' => Identity::siteConnection(),
 *   ]);
 *
 * register() is the package's one static entry point. What it returns is an
 * ordinary object that belongs to the plugin.
 */
final class Connect {
    /** The questions a plugin can offer in its setup. */
    private const QUESTIONS = ['connect', 'telemetry', 'marketing'];

    /** @var array<string, self> */
    private static array $registered = [];

    /** One per site, whatever the number of plugins. */
    private static ?SiteConnection $siteConnection = null;

    /** @param list<string> $questions */
    private function __construct(
        public readonly Plugin $plugin,
        public readonly Identity $identity,
        private readonly array $questions,
        private readonly SiteConnection $site,
    ) {
    }

    /**
     * Tell Connect about a plugin.
     *
     * $args:
     *
     *   identity    required: how the plugin identifies itself. See Identity
     *   onboarding  the questions its setup may ask: any of 'connect',
     *               'telemetry' and 'marketing', or false for none.
     *               Default: all of them
     *
     * The same plugin registering again gets the Connect it already has. A
     * different plugin (another file) under a slug already taken is refused.
     *
     * @param array{identity?: Identity, onboarding?: list<string>|false} $args
     */
    public static function register(Plugin $plugin, array $args): self {
        $slug = $plugin->slug;
        $site = self::$siteConnection ??= new SiteConnection();
        $site->wire();
        $known = self::$registered[$slug] ?? null;
        if (null !== $known) {
            if ($known->plugin->file !== $plugin->file) {
                throw new \LogicException(esc_html("Connect::register(): the slug \"{$slug}\" is already registered by another plugin"));
            }

            return $known;
        }

        $identity = $args['identity'] ?? null;
        if (!$identity instanceof Identity) {
            throw new \InvalidArgumentException(esc_html("Connect::register(): \"{$slug}\" needs an identity, such as Identity::siteConnection()"));
        }

        $questions = $args['onboarding'] ?? self::QUESTIONS;
        $questions = false === $questions ? [] : array_values($questions);
        foreach ($questions as $question) {
            self::refuseUnknown($question);
        }

        return self::$registered[$slug] = new self($plugin, $identity, $questions, $site);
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

    /** A misspelt question would otherwise go unasked, and nobody would know why. */
    private static function refuseUnknown(string $question): void {
        if (!\in_array($question, self::QUESTIONS, true)) {
            throw new \InvalidArgumentException(esc_html("Connect: there is no question \"{$question}\", only ".implode(', ', self::QUESTIONS)));
        }
    }
}

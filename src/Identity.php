<?php

declare(strict_types=1);

namespace Tangible\Connect;

\defined('ABSPATH') || exit;

/**
 * How a plugin identifies itself to tangible.one. A plugin has exactly one.
 *
 * A free plugin uses the connection the site shares between all its free
 * Tangible plugins. A paid plugin uses its own license key and never the
 * site's connection; that identity arrives with the licensing package.
 */
final readonly class Identity {
    private function __construct() {
    }

    /** The site's shared connection to a tangible.one account, for a free plugin. */
    public static function siteConnection(): self {
        return new self();
    }
}

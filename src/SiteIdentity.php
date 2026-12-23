<?php

declare(strict_types=1);

namespace Tangible\Connect;

use Tangible\Foundation\Identity;

\defined('ABSPATH') || exit;

/**
 * A free plugin's identity: the connection to a tangible.one account that the
 * site shares between all its free Tangible plugins.
 *
 * A paid plugin uses its own license key and never this connection.
 */
final readonly class SiteIdentity implements Identity {
    /** The site's token, or null while the site isn't connected. */
    public function credential(): ?string {
        $token = (new SiteConnection())->token();

        return '' !== $token ? $token : null;
    }
}

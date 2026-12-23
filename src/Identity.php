<?php

declare(strict_types=1);

namespace Tangible\Connect;

\defined('ABSPATH') || exit;

/**
 * Only for Design Upgrade for LearnDash 3.0.0. Use SiteIdentity.
 *
 * That release registers with Identity::siteConnection(), and a newer copy of
 * this package on the same site serves it too. Without this class the site
 * would stop with a fatal error. It can go once hardly any site runs 3.0.0.
 *
 * @deprecated
 */
final class Identity {
    public static function siteConnection(): SiteIdentity {
        return new SiteIdentity();
    }
}

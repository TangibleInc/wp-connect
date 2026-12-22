<?php

declare(strict_types=1);

namespace Tangible\Connect;

use Tangible\Foundation\Plugin;

\defined('ABSPATH') || exit;

/**
 * What usage data is, as the person is shown it before they answer: each group
 * of facts that would be sent, with this site's own value beside it.
 *
 * It only describes. Nothing here, or anywhere in this package, collects usage
 * data or sends it.
 *
 * A plugin adds its own content to the "Published content" row, as
 * label => count, through `tangible_connect_content_counts`:
 *
 *   add_filter('tangible_connect_content_counts', function ($counts, $plugin) {
 *     $counts['courses and lessons'] = $n;
 *     return $counts;
 *   }, 10, 2);
 *
 * Whole rows change through `tangible_connect_usage_rows` ($rows, $plugin).
 */
final class UsageData {
    public function __construct(private readonly SiteConnection $site) {
    }

    /**
     * Label => this site's value. The package's own labels stay English here,
     * so a filter can find them in any language: see label().
     *
     * @return array<string, string>
     */
    public function rows(Plugin $plugin): array {
        $theme = wp_get_theme();
        $users = count_users();
        $roles = array_filter(
            $users['avail_roles'],
            static fn ($count, $role): bool => $count > 0 && 'none' !== $role,
            \ARRAY_FILTER_USE_BOTH
        );
        $host = $this->host();
        $rows = apply_filters('tangible_connect_usage_rows', [
            'WordPress and PHP versions' => get_bloginfo('version').' · PHP '.\PHP_MAJOR_VERSION.'.'.\PHP_MINOR_VERSION,
            'Theme' => $theme->exists() ? (string) $theme->get('Name') : '—',
            'Active plugins' => number_format_i18n(\count((array) get_option('active_plugins', []))),
            /* translators: 1: number of users, 2: number of roles */
            'Users and roles' => \sprintf(__('%1$s users · %2$s roles', 'tangible-connect'), number_format_i18n($users['total_users']), number_format_i18n(\count($roles))),
            'Published content' => $this->content($plugin),
            'Hosting provider' => '' !== $host ? $host : __('Not detected', 'tangible-connect'),
            'Page speed' => __('Weekly averages, measured on this site', 'tangible-connect'),
        ], $plugin);

        return \is_array($rows) ? array_map('strval', array_filter($rows, 'is_scalar')) : [];
    }

    /** A row's label as shown: the package's own translated, a plugin's as given. */
    public function label(string $key): string {
        return [
            'WordPress and PHP versions' => __('WordPress and PHP versions', 'tangible-connect'),
            'Theme' => __('Theme', 'tangible-connect'),
            'Active plugins' => __('Active plugins', 'tangible-connect'),
            'Users and roles' => __('Users and roles', 'tangible-connect'),
            'Published content' => __('Published content', 'tangible-connect'),
            'Hosting provider' => __('Hosting provider', 'tangible-connect'),
            'Page speed' => __('Page speed', 'tangible-connect'),
        ][$key] ?? $key;
    }

    /** The line under the rows. */
    public function note(): string {
        return __('Never your content, your users or your visitors. One answer covers every Tangible plugin on this site, and you can change it any time in Settings.', 'tangible-connect');
    }

    /**
     * The exact wording shown, labels included, kept with the answer as proof
     * of what was agreed to. In the language it was shown in; the version tag
     * stays English, so a record can be recognised in any of them.
     *
     * @param array<string, string> $rows
     */
    public function wording(array $rows): string {
        /* translators: %s: comma-separated list of what would be sent */
        return \sprintf(__('Share usage data from this site? Exactly what would be sent: %s.', 'tangible-connect'), implode(', ', array_map($this->label(...), array_map('strval', array_keys($rows)))))
            .' '.$this->note().' (telemetry v2, site answer, wizard v3)';
    }

    private function content(Plugin $plugin): string {
        $counts = apply_filters('tangible_connect_content_counts', [
            'posts and pages' => (int) (wp_count_posts('post')->publish ?? 0) + (int) (wp_count_posts('page')->publish ?? 0),
        ], $plugin);
        $content = [];
        foreach ((array) $counts as $label => $count) {
            if ('posts and pages' === $label) {
                $label = __('posts and pages', 'tangible-connect');
            }
            $content[] = number_format_i18n((int) $count).' '.$label;
        }

        return implode(' · ', $content);
    }

    /**
     * The hosting provider, from the constants and environment each one sets,
     * never from the IP address. '' when nothing matches; the
     * `tangible_connect_host` filter names one this list misses.
     */
    private function host(): string {
        $signs = [
            'Kinsta' => \defined('KINSTAMU_VERSION') || \defined('KINSTA_CACHE_ZONE'),
            'WP Engine' => \defined('WPE_APIKEY') || \function_exists('is_wpe'),
            'Pressable' => \defined('IS_PRESSABLE'),
            'WordPress.com' => \defined('IS_ATOMIC') || \defined('WPCOMSH_VERSION'),
            'Pantheon' => isset($_ENV['PANTHEON_ENVIRONMENT']) || \defined('PANTHEON_ENVIRONMENT'),
            'Flywheel' => \defined('FLYWHEEL_CONFIG_DIR'),
            // @phan-suppress-next-line PhanUndeclaredConstant -- WordPress defines it while loading.
            'SiteGround' => \defined('SG_OPTIMIZER_VERSION') || is_dir(WP_CONTENT_DIR.'/mu-plugins/sg-security'),
            'GoDaddy' => \defined('GD_SYSTEM_PLUGIN_DIR') || class_exists('\WPaaS\Plugin'),
            'Cloudways' => str_ends_with((string) wp_parse_url(home_url(), \PHP_URL_HOST), '.cloudwaysapps.com'),
            'DreamHost' => \defined('DREAMPRESS_VERSION'),
            'Bluehost' => \defined('BLUEHOST_PLUGIN_VERSION') || class_exists('\Bluehost\Plugin'),
        ];
        $host = (string) array_search(true, $signs, true);
        // The others are names; this one is a description, so it is translated.
        if ('' === $host && $this->site->isLocalSite()) {
            $host = __('Local development', 'tangible-connect');
        }

        return (string) apply_filters('tangible_connect_host', $host);
    }
}

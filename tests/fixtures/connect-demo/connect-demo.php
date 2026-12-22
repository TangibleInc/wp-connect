<?php
/**
 * Plugin Name:       Connect Demo
 * Description:       Test fixture for tangible/wp-connect. Bundles the packages the way a real plugin does.
 * Version:           0.1.0
 * Requires at least: 6.7
 * Requires PHP:      8.2
 * Author:            Tangible
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       connect-demo
 */

defined( 'ABSPATH' ) || exit;

// The Jetpack autoloader: across every plugin on the site, the newest tagged copy of a package wins.
require_once __DIR__ . '/vendor/autoload_packages.php';

// Packages keep their own text domain; this plugin's language pack translates them.
\Tangible\PackageTranslations\PackageTranslations::register( __DIR__ . '/jetpack_vendor/i18n-map.php' );

// The plugin describes itself once, and hands that to each package it uses.
$connect_demo = new \Tangible\Foundation\Plugin(
	slug: 'connect-demo',
	title: 'Connect Demo',
	version: '0.1.0',
	file: __FILE__,
);

// The browser tests run the same plugin without Connect, to show that setup is whole without it.
if ( ! defined( 'CONNECT_DEMO_WITHOUT_CONNECT' ) ) {
	\Tangible\Connect\Connect::register(
		$connect_demo,
		array(
			'identity'    => \Tangible\Connect\Identity::siteConnection(),
			'short_title' => 'Demo',
		)
	);
}

\Tangible\Onboarder\Onboarder::register(
	$connect_demo,
	array(
		'exit_url'    => admin_url( 'plugins.php' ),
		'short_title' => 'Demo',
		'welcome'     => array(
			'headline' => 'Connected,',
			'accent'   => 'if you like.',
			'bullets'  => array( 'Works without an account', 'Asks before sending', 'One connection per site' ),
			'stats'    => array(
				array(
					'value' => '3',
					'label' => 'packages',
				),
				array(
					'value' => '1',
					'label' => 'connection',
				),
			),
		),
	)
);

add_filter(
	'tangible_onboarder_done',
	function ( $done, $plugin ) {
		if ( 'connect-demo' === $plugin->slug ) {
			$done['summary'] = __( 'Everything here can be changed later.', 'connect-demo' );
			$done['links'][] = array(
				'label' => __( 'What Connect does', 'connect-demo' ),
				'url'   => 'https://github.com/TangibleInc/wp-connect#readme',
				'kind'  => __( 'Article', 'connect-demo' ),
			);
		}
		return $done;
	},
	10,
	2
);

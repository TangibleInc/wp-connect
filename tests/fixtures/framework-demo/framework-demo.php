<?php
/**
 * Plugin Name: Framework Demo
 * Description: Test fixture: a plugin still on tangible/framework, to run beside one on the packages.
 * Version:     1.0.0
 *
 * Mounted under two names, so that it loads before the other plugin on one demo site and after
 * it on the other. The framework itself is fetched by `npm run fixture:framework`.
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/vendor/tangible/framework/index.php';

add_action(
	'plugins_loaded',
	function () {
		$config = array(
			'name'      => 'framework-demo',
			'title'     => 'Framework Demo',
			'version'   => '1.0.0',
			'file_path' => __FILE__,
		);
		// A plugin that only uses the framework as a library doesn't bring its Hub.
		if ( get_option( 'framework_demo_library' ) ) {
			\tangible\framework\register_plugin( $config );
			return;
		}
		$plugin = \tangible\framework\register_plugin( $config + array( 'cloud_id' => 'framework-demo' ) );
		\tangible\onboarding\register_wizard( $plugin, array( 'short_title' => 'Framework Demo' ) );
	}
);

// For the tests: which of the two it is, and what it makes of the shared connection and answers.
add_action(
	'init',
	function () {
		switch ( $_GET['framework-demo'] ?? '' ) {
			case 'library':
				update_option( 'framework_demo_library', 1 );
				break;
			case 'product':
				delete_option( 'framework_demo_library' );
				break;
			case 'state':
				wp_send_json(
					array(
						'connected' => \tangible\connect\is_connected(),
						'answer'    => \tangible\onboarding\get_consent_answer( 'telemetry_extended' ),
						'active'    => array_values( (array) get_option( 'active_plugins' ) ),
					)
				);
		}
	}
);

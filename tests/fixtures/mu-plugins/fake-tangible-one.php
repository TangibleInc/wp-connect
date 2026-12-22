<?php
/**
 * Stands in for tangible.one on the demo sites, so nothing ever contacts the
 * real one: the page an admin approves on, and the API behind it. Every request
 * WordPress tries to make is answered or refused here, and written down for the
 * tests to read at /?fake-tangible-one=requests.
 *
 * Only mounted on the Playground demo sites. It isn't part of the demo plugin.
 */

define( 'TANGIBLE_CLOUD_API', 'https://api.fake-tangible-one.test' );
define( 'TANGIBLE_CONNECT_APP_URL', ( is_ssl() ? 'https://' : 'http://' ) . ( $_SERVER['HTTP_HOST'] ?? '127.0.0.1' ) . '/fake-tangible-one' );

add_filter(
	'pre_http_request',
	function ( $pre, $args, $url ) {
		$body = is_array( $args['body'] ?? null ) ? $args['body'] : json_decode( (string) ( $args['body'] ?? '' ), true );
		if ( isset( $body['answers'] ) ) {
			$body['answers'] = json_decode( $body['answers'], true );
		}
		$path = str_starts_with( $url, TANGIBLE_CLOUD_API ) ? substr( $url, strlen( TANGIBLE_CLOUD_API ) ) : null;
		if ( null !== $path ) {
			$requests   = get_option( 'fake_tangible_one_requests', array() );
			$requests[] = array(
				'path'  => $path,
				'token' => $args['headers']['X-Tangible-Site-Token'] ?? null,
				'body'  => $body,
			);
			update_option( 'fake_tangible_one_requests', $requests, false );
		}
		$answers = array(
			'/api/v1/connect/exchange'   => array(
				'status'  => 'unverified',
				'token'   => 'tgo_site_' . str_repeat( 'F', 43 ),
				'account' => array(
					'name'               => 'Fake Account',
					'owner_email_masked' => 'f***@example.com',
				),
			),
			'/api/v1/connect/disconnect' => array( 'status' => 'revoked' ),
			'/api/edd'                   => array( 'success' => true ),
		);
		if ( ! isset( $answers[ $path ] ) ) {
			return new WP_Error( 'fake_tangible_one', 'The demo site makes no real requests.' );
		}
		return array(
			'headers'  => array(),
			'cookies'  => array(),
			'filename' => null,
			'response' => array( 'code' => 200, 'message' => 'OK' ),
			'body'     => wp_json_encode( $answers[ $path ] ),
		);
	},
	PHP_INT_MAX,
	3
);

add_action(
	'init',
	function () {
		if ( str_ends_with( (string) wp_parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH ), '/fake-tangible-one/connect/authorize' ) ) {
			$back    = wp_unslash( $_GET['redirect_uri'] );
			$state   = wp_unslash( $_GET['state'] );
			$approve = add_query_arg( array( 'state' => $state, 'code' => 'tgo_code_' . str_repeat( 'F', 32 ) ), $back );
			$cancel  = add_query_arg( array( 'state' => $state, 'error' => 'access_denied' ), $back );
			status_header( 200 );
			echo '<!doctype html><title>Fake tangible.one</title><h1>Connect ' . esc_html( wp_unslash( $_GET['site_url'] ) ) . '?</h1>';
			echo '<p><a href="' . esc_url( $approve ) . '">Approve</a> <a href="' . esc_url( $cancel ) . '">Cancel</a></p>';
			exit;
		}
		switch ( $_GET['fake-tangible-one'] ?? '' ) {
			case 'requests':
				wp_send_json( get_option( 'fake_tangible_one_requests', array() ) );
				// No break: wp_send_json() exits.
			case 'reset':
				foreach ( array( 'fake_tangible_one_requests', 'tangible_connect_site', 'tangible_connect_account_answers', 'tangible_consent_outbox', 'tangible_connect_signup', 'tangible_onboarder_state__connect-demo', 'tangible_onboarding_state__framework-demo', 'tangible_onboarding_facts_cache__framework-demo' ) as $option ) {
					delete_option( $option );
				}
				wp_send_json( array() );
		}
	}
);

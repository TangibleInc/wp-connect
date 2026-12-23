<?php

/**
 * The calls released plugins make, word for word.
 *
 * One copy of this package serves every plugin on a site, so a released plugin
 * runs against copies newer than its own. Add a plugin's calls here when a
 * release of it ships, and take them out only when hardly any site runs it.
 */
class ReleasedPluginsTest extends WP_UnitTestCase {

  /** Design Upgrade for LearnDash 3.0.0, wordpress.org, 22 December 2026: inc/onboarding.php. */
  function test_design_upgrade_for_learndash_3_0_0() {
    $ldx_free_plugin = connect_test_plugin( 'design-upgrade-learndash', [ 'title' => 'Design Upgrade for LearnDash', 'version' => '3.0.0' ] );

    $connect = \Tangible\Connect\Connect::register( $ldx_free_plugin, array(
      'identity'    => \Tangible\Connect\Identity::siteConnection(),
      'short_title' => 'Design Upgrade',
    ) );

    $this->assertInstanceOf( \Tangible\Foundation\Identity::class, $connect->identity );
    foreach ( [ 'connect', 'telemetry', 'marketing' ] as $question ) {
      $this->assertTrue( $connect->offers( $question ), $question );
    }
  }
}

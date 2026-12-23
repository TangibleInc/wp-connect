<?php

use Tangible\Connect\Connect;
use Tangible\Connect\SiteIdentity;
use Tangible\Foundation\Identity;

/** What a plugin writes: Connect::register(), and which questions it offers. */
class ConnectTest extends WP_UnitTestCase {

  private function register( string $slug, array $args = [] ): Connect {
    return Connect::register( connect_test_plugin( $slug ), $args + [ 'identity' => new SiteIdentity() ] );
  }

  function test_register_returns_the_plugins_connect() {
    $plugin = connect_test_plugin( 'returns' );
    $connect = Connect::register( $plugin, [ 'identity' => new SiteIdentity() ] );
    $this->assertSame( $plugin, $connect->plugin );
  }

  function test_identity_is_required() {
    $this->expectException( InvalidArgumentException::class );
    $this->expectExceptionMessage( 'identity' );
    Connect::register( connect_test_plugin( 'no-identity' ), [] );
  }

  function test_another_kind_of_identity_is_refused_for_now() {
    $license = new class implements Identity {
      public function credential(): ?string {
        return 'a-license-key';
      }
    };
    try {
      Connect::register( connect_test_plugin( 'paid' ), [ 'identity' => $license ] );
      $this->fail( 'accepted' );
    } catch ( InvalidArgumentException $e ) {
      $this->assertStringContainsString( 'paid', $e->getMessage() );
      $this->assertStringNotContainsString( 'a-license-key', $e->getMessage() );
    }
  }

  function test_the_sites_identity_is_its_token_while_connected() {
    $token = 'tgo_site_' . str_repeat( 'A', 43 );
    $identity = new SiteIdentity();
    $this->assertNull( $identity->credential() );
    update_option( 'tangible_connect_site', [ 'token' => $token, 'status' => 'active' ], false );
    $this->assertSame( $token, $identity->credential(), 'read when asked, not when made' );
    delete_option( 'tangible_connect_site' );
    $this->assertNull( $identity->credential() );
  }

  function test_every_question_is_offered_by_default() {
    $connect = $this->register( 'all-questions' );
    foreach ( [ 'connect', 'telemetry', 'marketing' ] as $question ) {
      $this->assertTrue( $connect->offers( $question ), $question );
    }
  }

  function test_a_plugin_can_keep_only_some_questions() {
    $connect = $this->register( 'some-questions', [ 'onboarding' => [ 'marketing' ] ] );
    $this->assertTrue( $connect->offers( 'marketing' ) );
    $this->assertFalse( $connect->offers( 'connect' ) );
    $this->assertFalse( $connect->offers( 'telemetry' ) );
  }

  function test_a_plugin_can_ask_nothing() {
    $connect = $this->register( 'no-questions', [ 'onboarding' => false ] );
    foreach ( [ 'connect', 'telemetry', 'marketing' ] as $question ) {
      $this->assertFalse( $connect->offers( $question ), $question );
    }
  }

  function test_an_unknown_question_is_refused() {
    $this->expectException( InvalidArgumentException::class );
    $this->expectExceptionMessage( 'markting' );
    $this->register( 'typo', [ 'onboarding' => [ 'markting' ] ] );
  }

  function test_asking_about_an_unknown_question_is_refused() {
    $connect = $this->register( 'asks-typo' );
    $this->expectException( InvalidArgumentException::class );
    $connect->offers( 'markting' );
  }

  function test_registering_twice_gives_the_same_connect() {
    $this->assertSame( $this->register( 'twice' ), $this->register( 'twice' ) );
  }

  function test_another_plugin_with_the_same_slug_is_refused() {
    $this->register( 'taken' );
    $this->expectException( LogicException::class );
    $this->expectExceptionMessage( 'taken' );
    Connect::register(
      connect_test_plugin( 'taken', [ 'file' => WP_PLUGIN_DIR . '/other/other.php' ] ),
      [ 'identity' => new SiteIdentity() ]
    );
  }
}

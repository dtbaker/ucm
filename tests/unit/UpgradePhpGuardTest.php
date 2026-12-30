<?php

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/plugin_config/class.upgrade_server.php';

/**
 * The update server refuses a client whose PHP the release no longer runs on.
 *
 * The minimum is written in three places that must agree: index.php (the check that stops the
 * application), composer.json, and ucm_upgrade_server::MINIMUM_PHP (what the server tells a
 * client). If they drift, either a buyer is sent files that stop the site, or is refused an
 * update that would have worked.
 */
class UpgradePhpGuardTest extends TestCase
{
	public function test_the_three_places_that_state_the_minimum_agree()
	{
		$index = file_get_contents( dirname( __DIR__, 2 ) . '/index.php' );
		$this->assertSame( 1, preg_match( '#\$required_php_version\s*=\s*\'([0-9.]+)\'#', $index, $m ), 'index.php has no required version' );
		$this->assertSame( $m[1], ucm_upgrade_server::MINIMUM_PHP, 'index.php and ucm_upgrade_server::MINIMUM_PHP disagree' );
		$this->assertStringContainsString( 'PHP version of ' . implode( '.', array_slice( explode( '.', $m[1] ), 0, 2 ) ) . ' or above', $index, 'the message in index.php names another version' );

		$composer = json_decode( file_get_contents( dirname( __DIR__, 2 ) . '/composer.json' ), true );
		$this->assertSame( '^' . implode( '.', array_slice( explode( '.', $m[1] ), 0, 2 ) ), $composer['require']['php'], 'composer.json requires another PHP' );
	}

	public function test_a_client_that_did_not_say_is_never_refused()
	{
		$this->assertSame( '', ucm_upgrade_server::client_php_version( null ) );
		$this->assertFalse( ucm_upgrade_server::php_too_old( '' ) );
	}

	public function test_only_a_plain_version_is_taken_from_the_request()
	{
		$this->assertSame( '8.4.1', ucm_upgrade_server::client_php_version( '8.4.1' ) );
		$this->assertSame( '8.5.0-dev', ucm_upgrade_server::client_php_version( ' 8.5.0-dev ' ) );
		$this->assertSame( '8.3.12-1+deb.sury.org+1', ucm_upgrade_server::client_php_version( '8.3.12-1+deb.sury.org+1' ) );
		foreach ( array( '<script>', '8', 'latest', '8.4.1; DROP', str_repeat( '8', 40 ), array( '8.4' ), '' ) as $bad ) {
			$this->assertSame( '', ucm_upgrade_server::client_php_version( $bad ), var_export( $bad, true ) );
		}
	}

	public function test_a_php_below_the_minimum_is_too_old_and_the_minimum_is_not()
	{
		$minimum = ucm_upgrade_server::MINIMUM_PHP;
		$this->assertTrue( ucm_upgrade_server::php_too_old( '7.4.33' ) );
		$this->assertTrue( ucm_upgrade_server::php_too_old( '8.1.30' ) );
		$this->assertFalse( ucm_upgrade_server::php_too_old( $minimum ) );
		$this->assertFalse( ucm_upgrade_server::php_too_old( '9.0.0' ) );
	}

	public function test_the_refusal_has_the_nothing_to_update_shape_and_names_both_versions()
	{
		$answer = ucm_upgrade_server::php_refusal( '8.1.30' );
		$offer  = $answer['available_updates'];
		$this->assertSame( 0, $offer['new_version'] );
		$this->assertSame( array(), $offer['plugins'] );
		$this->assertSame( 0, $offer['check_again'] );
		$this->assertSame( array(), $answer['licence_codes'] );
		$this->assertStringContainsString( 'PHP 8.1.30', $offer['message'] );
		$this->assertStringContainsString( 'Nothing has been changed', $offer['message'] );
		$this->assertSame( ucm_upgrade_server::MINIMUM_PHP, $offer['php_required'] );
	}
}

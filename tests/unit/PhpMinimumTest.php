<?php

use PHPUnit\Framework\TestCase;

/**
 * The minimum PHP is stated in several places that have to agree: index.php (the check that
 * stops the application), composer.json, the lock file's platform, the phpcs compatibility
 * range and the Docker default. The update server, in the website repository, states it a
 * sixth time and its own test reads index.php, so a change here that the server does not
 * follow fails there.
 */
class PhpMinimumTest extends TestCase
{
	public function test_every_statement_of_the_minimum_agrees() {
		$root = dirname( __DIR__, 2 ) . '/';

		$this->assertSame( 1, preg_match( '#\$required_php_version\s*=\s*\'(\d+\.\d+)\.0\'#', file_get_contents( $root . 'index.php' ), $m ), 'index.php has no required version' );
		$minimum = $m[1];
		$this->assertStringContainsString( "PHP version of $minimum or above", file_get_contents( $root . 'index.php' ), 'the message in index.php names another version' );

		$composer = json_decode( file_get_contents( $root . 'composer.json' ), true );
		$this->assertSame( "^$minimum", $composer['require']['php'], 'composer.json requires another PHP' );
		$this->assertSame( "$minimum.0", $composer['config']['platform']['php'], 'composer.json resolves for another PHP' );

		$lock = json_decode( file_get_contents( $root . 'composer.lock' ), true );
		$this->assertSame( "^$minimum", $lock['platform']['php'], 'composer.lock was resolved for another PHP' );

		$this->assertStringContainsString( 'name="testVersion" value="' . $minimum . '-"', file_get_contents( $root . 'phpcs.xml.dist' ), 'phpcs checks compatibility with another PHP' );
		$this->assertMatchesRegularExpression( '#^ARG PHP_VERSION=' . preg_quote( $minimum, '#' ) . '$#m', file_get_contents( $root . 'Dockerfile' ), 'the Docker default is another PHP' );
	}
}

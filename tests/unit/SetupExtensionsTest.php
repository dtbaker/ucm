<?php

use PHPUnit\Framework\TestCase;

/**
 * What the setup wizard treats as a missing requirement.
 *
 * IMAP used to be reported as an error although nothing but ticket and newsletter reply
 * collection uses it, while GD, which signature and PDF images cannot do without, was never
 * checked. The wizard now asks ucm_setup_requirements::missing_extensions().
 */
class SetupExtensionsTest extends TestCase {

	public static function setUpBeforeClass(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/plugin_setup/class.setup_requirements.php';
	}

	private function without( array $missing ) {
		return function ( $extension ) use ( $missing ) {
			return ! in_array( $extension, $missing, true );
		};
	}

	public function test_a_missing_imap_is_not_a_setup_error() {
		$problems = ucm_setup_requirements::missing_extensions( $this->without( array( 'imap' ) ) );

		$this->assertSame( array(), $problems );
	}

	public function test_a_missing_gd_is_reported_and_says_why() {
		$problems = ucm_setup_requirements::missing_extensions( $this->without( array( 'gd' ) ) );

		$this->assertSame( array( 'gd' ), array_keys( $problems ) );
		$this->assertStringContainsString( 'GD', $problems['gd'] );
		$this->assertStringContainsString( 'Signature', $problems['gd'] );
	}

	public function test_the_pdf_extensions_are_reported() {
		$problems = ucm_setup_requirements::missing_extensions( $this->without( array( 'mbstring', 'dom' ) ) );

		$this->assertSame( array( 'mbstring', 'dom' ), array_keys( $problems ) );
	}

	public function test_nothing_is_reported_when_everything_is_there() {
		$this->assertSame( array(), ucm_setup_requirements::missing_extensions( function () {
			return true;
		} ) );
	}

	public function test_the_wizard_no_longer_checks_imap() {
		$wizard = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/plugin_setup/pages/setup0.php' );

		$this->assertStringNotContainsString( 'imap_open', $wizard );
		$this->assertStringContainsString( 'ucm_setup_requirements::missing_extensions', $wizard );
	}
}

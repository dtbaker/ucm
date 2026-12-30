<?php

class module_setup extends module_base
{
	public function __construct() {
		$this->module_name     = 'setup';
		$this->module_position = 20;
		$this->version         = 2.328;
	}

	public static function can_i( $actions, $name = false, $category = false, $module = false ) {
		if ( ! $module ) {
			$module = __CLASS__;
		}

		return parent::can_i( $actions, $name, $category, $module );
	}

	public static function get_class() {
		return __CLASS__;
	}

	public function init() {
		// 2.328 - 2026-12-30 - the setup wizard no longer calls a missing IMAP an error, and checks for GD, mbstring and DOM, which signatures and PDFs cannot work without
		// 2.326 - 2026-10-22 - the setup wizard on an installed site needs the permission to edit settings
		// 2.3 - 2014-07-07 - initial setup improvements
		// 2.31 - 2014-07-25 - initial setup improvements
		// 2.32 - 2014-09-18 - sql mode fix
		// 2.321 - 2015-03-18 - db prefix fix
		// 2.322 - 2016-07-10 - big update to mysqli
		// 2.323 - 2016-08-12 - mysqli fixes
		// 2.324 - 2017-05-02 - file path configuration
		// 2.325 - 2026-10-17 - 4.0.0 relaunch: installer completes, no licence code needed, database settings from the environment

	}
}

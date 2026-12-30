<?php

/**
 * What the setup wizard treats as a missing requirement.
 *
 * Kept in the setup plugin, next to the wizard page that calls it, so that updating the plugin
 * can never leave the wizard calling a function that the core files do not have yet.
 */
class ucm_setup_requirements
{
	/**
	 * The PHP extensions that stop a feature dead when they are missing.
	 *
	 * Only extensions whose absence breaks something the buyer will use are listed. IMAP is
	 * not one of them: it is only used to pull replies into tickets and newsletters, and
	 * everything else works without it, so it must not be reported as a setup error.
	 *
	 * @param callable|null $is_loaded takes an extension name and says whether it is loaded;
	 *                                 defaults to extension_loaded(), and is a parameter so a
	 *                                 test can pretend an extension is missing
	 *
	 * @return string[] one message for each extension that is missing, keyed by extension name
	 */
	public static function missing_extensions( $is_loaded = null ) {
		if ( null === $is_loaded ) {
			$is_loaded = 'extension_loaded';
		}
		$needed  = array(
			'gd'       => 'Sorry GD is not enabled on your hosting account. Signature images and images in PDFs cannot be drawn without it, and quote signing fails. Please contact your host to have this enabled.',
			'mbstring' => 'Sorry mbstring is not enabled on your hosting account. PDFs for invoices, quotes and contracts cannot be made without it. Please contact your host to have this enabled.',
			'dom'      => 'Sorry DOM is not enabled on your hosting account. PDFs for invoices, quotes and contracts cannot be made without it. Please contact your host to have this enabled.',
		);
		$missing = array();
		foreach ( $needed as $extension => $message ) {
			if ( ! call_user_func( $is_loaded, $extension ) ) {
				$missing[ $extension ] = $message;
			}
		}

		return $missing;
	}
}

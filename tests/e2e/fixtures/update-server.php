<?php
/**
 * Stands in for ucm-web/api/upgrade.php in the e2e suite, so the update server that ships in
 * includes/plugin_config/upgrade_server.php can be exercised over HTTP from the dev container.
 * Never part of a release.
 *
 * The real wrapper checks the purchase code with Envato (and a database cache), then boots this
 * tree and includes the server with a verdict left in $GLOBALS['ucm_upgrade_licence']. This one
 * knows one code instead of asking anyone, and answers a refusal in the same shape:
 *
 * 00000000-e2e0-4000-8000-000000000001  a purchase of UCM
 * anything else                          not recognised
 * no code at all                         needs a licence code
 *
 * ?verdict=none includes the server without leaving a verdict, to prove it refuses on its own.
 */

const E2E_LICENCE = '00000000-e2e0-4000-8000-000000000001';

$code = isset( $_REQUEST['installation_code'] ) && is_string( $_REQUEST['installation_code'] )
	? strtolower( trim( $_REQUEST['installation_code'] ) ) : '';
$verdict_wanted = ! isset( $_GET['verdict'] ) || 'none' !== $_GET['verdict'];

if ( $verdict_wanted && E2E_LICENCE !== $code ) {
	header( 'Content-Type: application/json; charset=utf-8' );
	echo json_encode( array(
		'available_updates' => array(
			'message'          => '' === $code
				? 'Automated updates need a licence code. Enter the purchase code from your CodeCanyon downloads page.'
				: 'This licence code was not recognised as a purchase of Ultimate Client Manager, so automated updates are not available.',
			'new_version'      => 0,
			'plugins'          => array(),
			'check_again'      => 0,
			'licence_required' => true,
		),
		'licence_codes'     => array(),
	) );
	exit;
}

chdir( dirname( __DIR__, 3 ) );
$disable_sessions = true;
$noredirect       = true;
require_once dirname( __DIR__, 3 ) . '/init.php';

if ( $verdict_wanted ) {
	$GLOBALS['ucm_upgrade_licence'] = array( 'status' => 'valid', 'codes' => array( $code => $code ) );
}
define( '_UCM_UPGRADE_SERVER', true );
require _UCM_FOLDER . 'includes/plugin_config/upgrade_server.php';

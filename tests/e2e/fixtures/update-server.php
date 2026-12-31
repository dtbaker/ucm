<?php
/**
 * Stands in for the update server (the website repository's api/upgrade.php) in the e2e suite, so
 * the client half in includes/plugin_config can be exercised over HTTP from the dev container.
 * Never part of a release.
 *
 * The real server checks the purchase code with Envato, then answers from the tree being
 * published. This one knows a few codes instead, and its one offer is the `config` plugin read
 * from this working copy, so installing it writes every file back byte for byte:
 *
 * 00000000-e2e0-4000-8000-000000000001  a purchase of UCM: offers `config` while the client has an older one
 * 00000000-e2e0-4000-8000-000000000003  the same code, but the answer is "this release needs a newer PHP"
 * no code at all                         needs a licence code
 * anything else                          not recognised
 *
 * The answers have the wire format of the real server (protocol 2), which the website
 * repository's tests/server hold it to. A change to that format has to be made in both places.
 */

const E2E_LICENCE      = '00000000-e2e0-4000-8000-000000000001';
const E2E_PHP_TOO_OLD  = '00000000-e2e0-4000-8000-000000000003';

function e2e_json( array $answer ) {
	header( 'Content-Type: application/json; charset=utf-8' );
	echo json_encode( $answer );
	exit;
}

function e2e_nothing_to_update( $message, array $extra = array() ) {
	e2e_json( array(
		'available_updates' => array_merge( array(
			'message'     => $message,
			'new_version' => 0,
			'plugins'     => array(),
			'check_again' => 0,
		), $extra ),
		'licence_codes'     => array(),
	) );
}

$code = isset( $_REQUEST['installation_code'] ) && is_string( $_REQUEST['installation_code'] )
	? strtolower( trim( $_REQUEST['installation_code'] ) ) : '';

if ( '' === $code ) {
	e2e_nothing_to_update( 'Automated updates need a licence code. Enter the purchase code from your CodeCanyon downloads page.', array( 'licence_required' => true ) );
}
if ( E2E_PHP_TOO_OLD === $code ) {
	e2e_nothing_to_update(
		'This release needs PHP 8.5 or newer, and this server runs PHP 8.1.0. Nothing has been changed. Ask your host to switch your account to PHP 8.5 or newer.',
		array( 'php_required' => '8.5.0' )
	);
}
if ( E2E_LICENCE !== $code ) {
	e2e_nothing_to_update( 'This licence code was not recognised as a purchase of Ultimate Client Manager, so automated updates are not available.', array( 'licence_required' => true ) );
}

$root      = dirname( __DIR__, 3 ) . '/';
$plugin    = 'config';
$directory = 'includes/plugin_' . $plugin . '/';

$version = 0;
if ( preg_match( '#\$this->version\s*=\s*([0-9.]+);#', (string) file_get_contents( $root . $directory . $plugin . '.php' ), $m ) ) {
	$version = (float) $m[1];
}

$current_plugins = isset( $_REQUEST['current_plugins'] ) && is_string( $_REQUEST['current_plugins'] ) ? json_decode( $_REQUEST['current_plugins'], true ) : array();
$current_plugins = is_array( $current_plugins ) ? $current_plugins : array();
$requested       = isset( $_REQUEST['requested_plugin'] ) && is_string( $_REQUEST['requested_plugin'] ) ? $_REQUEST['requested_plugin'] : '';
$with_contents   = ! empty( $_REQUEST['get_file_contents'] );

$offer = ! isset( $current_plugins[ $plugin ] ) || (float) $current_plugins[ $plugin ] < $version || $plugin === $requested;
if ( ! $offer ) {
	// The real server prints nothing at all when it has nothing to offer.
	exit;
}

$files   = array();
$folders = array();
$items   = new RecursiveIteratorIterator(
	new RecursiveDirectoryIterator( $root . $directory, FilesystemIterator::SKIP_DOTS ),
	RecursiveIteratorIterator::SELF_FIRST
);
foreach ( $items as $item ) {
	$relative = $directory . str_replace( '\\', '/', substr( $item->getPathname(), strlen( $root . $directory ) ) );
	if ( $item->isDir() ) {
		$folders[] = $relative . '/';
	} else {
		$files[] = $relative;
	}
}
sort( $files );
sort( $folders );

$row = array(
	'key'               => $plugin,
	'installed_version' => isset( $current_plugins[ $plugin ] ) ? $current_plugins[ $plugin ] : 'N/A',
	'available_version' => $version,
	'file_contents'     => array(),
	'licence_type'      => 'everyone',
	'description'       => 'Update to plugin: ' . $plugin,
	'files'             => $files,
	'folders'           => $folders,
	'recommended'       => true,
);
if ( $with_contents ) {
	$row['file_checksums'] = array();
	foreach ( $files as $file ) {
		$body                           = (string) file_get_contents( $root . $file );
		$row['file_contents'][ $file ]  = base64_encode( $body );
		$row['file_checksums'][ $file ] = hash( 'sha256', $body );
	}
}

e2e_json( array(
	'protocol'          => 2,
	'available_updates' => array(
		'message'     => '',
		'new_version' => $version,
		'plugins'     => array( $plugin => $row ),
		'check_again' => false,
	),
	'licence_codes'     => array( $code => $code ),
) );

<?php
/**
 * Brings the demo's database up to date with the files a deployment has just put there.
 *
 * Run from a shell on the demo server, from the site's root folder, by the "Deploy to demo"
 * workflow before it repairs the logins:
 *
 *   php -q custom/demo/upgrade.php
 *
 * Replacing the files of a running site is only half of an upgrade. Each plugin also has
 * database changes for the versions it has not had yet, and the site's record of which version
 * each plugin is. That is what Settings > Upgrade > "Run Manual Upgrades" does for a buyer, and
 * this does the same thing through the same function, ucm_upgrade_manager::run_database_upgrades().
 * Without it the demo's schema falls behind its code, and the plugins whose version was never
 * recorded do not apply their themes.
 *
 * It has to say it is trusted, because demo mode refuses to save a plugin's version when the
 * plugin's name contains "_theme" (it stops a visitor changing the theme). Doing this by hand
 * used to mean turning demo mode off in config.local.php and back on, once per release.
 *
 * Safe to run when there is nothing to do, and on every deploy. Its last line says how many plugins
 * moved ("Upgraded: 3 (config, user, ...)"). Exit codes: 0 fine, 1 failed.
 */

require_once __DIR__ . '/shell-only.php';
if ( ! ucm_demo_is_shell( PHP_SAPI, $_SERVER ) ) {
	http_response_code( 404 );
	exit( 1 );
}

if ( ! defined( 'STDERR' ) ) {
	define( 'STDERR', fopen( 'php://stderr', 'w' ) );
}
@set_time_limit( 0 );

$root = dirname( __DIR__, 2 );
chdir( $root );
require_once $root . '/includes/config.php';

if ( ! defined( '_DEMO_MODE' ) || ! _DEMO_MODE ) {
	fwrite( STDERR, "Refusing to run: this is not the demo (_DEMO_MODE is off). Use Settings > Upgrade on a real site.\n" );
	exit( 1 );
}

// The same way cron.php starts the application with no web request: no host, no login, no
// session, and $external so that it does not save the address it would otherwise have to guess
// into the settings.
$_SERVER['REMOTE_ADDR'] = false;
$_SERVER['HTTP_HOST']   = false;
$_SERVER['REQUEST_URI'] = false;
$noredirect             = true;
$disable_sessions       = true;
$external               = true;
require_once $root . '/init.php';
require_once $root . '/includes/plugin_config/class.upgrade.php';

error_reporting( E_ALL );

$result = ucm_upgrade_manager::run_database_upgrades(
	function ( $html ) {
		// The page's markup, made fit for a log: line breaks where it breaks, no tags.
		$text = preg_replace( '#<br\s*/?>#i', "\n", $html );
		$text = html_entity_decode( strip_tags( $text ), ENT_QUOTES, 'UTF-8' );
		echo preg_replace( '/[ \t\x{00A0}]+/u', ' ', $text );
	},
	true
);
echo "\n";

if ( $result['fail'] ) {
	fwrite( STDERR, 'The database upgrade failed for: ' . implode( ', ', $result['failed'] ) . "\n" );
	exit( 1 );
}
echo 'The database is up to date (version ' . $result['system_version'] . ").\n";
// The workflow reads this line to decide whether the snapshot, which the daily reset puts back,
// has to be taken again: a snapshot of the old schema would undo the upgrade tomorrow.
echo 'Upgraded: ' . count( $result['changed'] ) . ( $result['changed'] ? ' (' . implode( ', ', $result['changed'] ) . ')' : '' ) . "\n";
exit( 0 );

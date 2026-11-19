<?php
/**
 * jhwpl selftest — kör utan WordPress.
 *
 *   php infra/jhwpl/selftest.php
 *
 * Stubbar de WP-funktioner update_checker.php rör och verifierar:
 *   1. moved_to i info.json ger en notis-rad under pluginets rad
 *   2. utan moved_to skrivs ingenting ut (tyst i normalfallet)
 *   3. moved_to stoppar INTE en erbjuden uppdatering (sista releasen måste nå fram)
 *   4. moved_to som ren sträng fungerar
 *   5. det bakåtkompatibla aliaset JHWPL\UpdateChecker finns
 *
 * Exit 0 = allt grönt.
 */

define( 'ABSPATH', __DIR__ );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'MINUTE_IN_SECONDS', 60 );

$GLOBALS['jhwpl_test_body']       = '';
$GLOBALS['jhwpl_test_transients'] = [];
$GLOBALS['jhwpl_test_hooks']      = [];

function add_filter( $hook, $cb, $prio = 10, $args = 1 ) { $GLOBALS['jhwpl_test_hooks'][ $hook ][] = $cb; }
function add_action( $hook, $cb, $prio = 10, $args = 1 ) { $GLOBALS['jhwpl_test_hooks'][ $hook ][] = $cb; }
function get_transient( $k ) { return $GLOBALS['jhwpl_test_transients'][ $k ] ?? false; }
function set_transient( $k, $v, $t = 0 ) { $GLOBALS['jhwpl_test_transients'][ $k ] = $v; return true; }
function delete_transient( $k ) { unset( $GLOBALS['jhwpl_test_transients'][ $k ] ); return true; }
function wp_remote_get( $url, $args = [] ) { return [ 'code' => 200, 'body' => $GLOBALS['jhwpl_test_body'] ]; }
function wp_remote_retrieve_response_code( $r ) { return $r['code']; }
function wp_remote_retrieve_body( $r ) { return $r['body']; }
function is_wp_error( $r ) { return false; }
function current_user_can( $cap ) { return true; }
function get_bloginfo( $what ) { return '6.9'; }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_url( $s ) { return (string) $s; }
function wp_kses_post( $s ) { return (string) $s; }
function wp_strip_all_tags( $s ) { return strip_tags( (string) $s ); }

require_once __DIR__ . '/update_checker.php';

$fails = 0;
function check( $label, $ok ) {
	global $fails;
	echo ( $ok ? "  OK   " : "  FAIL " ) . $label . "\n";
	if ( ! $ok ) { $fails++; }
}

function boot( $installed_version = '1.0.6' ) {
	$GLOBALS['jhwpl_test_transients'] = [];
	$GLOBALS['jhwpl_test_hooks']      = [];
	return new \JHWPL\UpdateChecker_2_2( [
		'version'       => $installed_version,
		'basename_dir'  => 'gammal-slug',
		'basename_file' => 'gammal-slug/gammal-slug.php',
		'slug'          => 'gammal-slug',
		'info_url'      => 'https://plugins.example.test/gammal-slug/info.json',
	] );
}

$base = [
	'name'         => 'Jalma Testplugin',
	'slug'         => 'gammal-slug',
	'version'      => '1.1.7',
	'download_url' => 'https://plugins.example.test/gammal-slug/gammal-slug.zip',
	'requires'     => '6.0',
	'requires_php' => '7.4',
];

echo "jhwpl selftest\n";

// 1. moved_to som objekt → notis-rad, med varning om att slug byter
$GLOBALS['jhwpl_test_body'] = json_encode( $base + [
	'moved_to' => [
		'url'  => 'https://wordpress.org/plugins/ny-slug/',
		'slug' => 'ny-slug',
	],
] );
$uc = boot();
ob_start();
$uc->moved_row( 'gammal-slug/gammal-slug.php', [], 'all' );
$out = ob_get_clean();
check( 'moved_to (objekt) skriver notis-rad', str_contains( $out, 'plugin-update-tr' ) );
check( 'notisen länkar till wp.org', str_contains( $out, 'https://wordpress.org/plugins/ny-slug/' ) );
check( 'notisen nämner plugin-namnet', str_contains( $out, 'Jalma Testplugin' ) );
check( 'ny slug → varnar för separat installation', str_contains( $out, 'separate plugin' ) );

// 2. utan moved_to → tyst
$GLOBALS['jhwpl_test_body'] = json_encode( $base );
$uc = boot();
ob_start();
$uc->moved_row( 'gammal-slug/gammal-slug.php', [], 'all' );
$out = ob_get_clean();
check( 'utan moved_to skrivs ingenting ut', '' === trim( $out ) );

// 3. moved_to hindrar inte att sista releasen erbjuds
$GLOBALS['jhwpl_test_body'] = json_encode( $base + [
	'moved_to' => [ 'url' => 'https://wordpress.org/plugins/ny-slug/' ],
] );
$uc        = boot( '1.0.6' );
$transient = new stdClass();
$transient->response = [];
$transient = $uc->update( $transient );
check( 'uppdatering till 1.1.7 erbjuds trots moved_to',
	isset( $transient->response['gammal-slug/gammal-slug.php'] )
	&& '1.1.7' === $transient->response['gammal-slug/gammal-slug.php']->new_version );

// …men inte när man redan står på den frusna versionen
$uc        = boot( '1.1.7' );
$transient = new stdClass();
$transient->response = [];
$transient = $uc->update( $transient );
check( 'ingen uppdatering när installerad = frusen version', empty( $transient->response ) );

// 4. moved_to som ren sträng
$GLOBALS['jhwpl_test_body'] = json_encode( $base + [
	'moved_to' => 'https://wordpress.org/plugins/ny-slug/',
] );
$uc = boot();
ob_start();
$uc->moved_row( 'gammal-slug/gammal-slug.php', [], 'all' );
$out = ob_get_clean();
check( 'moved_to som sträng fungerar', str_contains( $out, 'https://wordpress.org/plugins/ny-slug/' ) );
check( 'samma slug → ingen separat-installation-varning', ! str_contains( $out, 'separate plugin' ) );

// 6. Efter en uppdatering körs en ny kontroll i SAMMA anrop med den GAMLA koden i minnet (bootstrap anger 1.0.6)
//    medan filerna på disk redan är 1.1.7. Ingen uppmaning får skapas (Jonas 2026-11-19).
$GLOBALS['jhwpl_test_body'] = json_encode( $base );
$uc        = boot( '1.0.6' );
$transient = new stdClass();
$transient->response = [];
$transient->checked  = [ 'gammal-slug/gammal-slug.php' => '1.1.7' ];
$transient = $uc->update( $transient );
check( 'gammal kod i minnet men 1.1.7 på disk → ingen uppmaning', empty( $transient->response ) );

// 7. En redan sparad, nu inaktuell uppmaning rensas bort
$uc        = boot( '1.1.7' );
$transient = new stdClass();
$transient->response = [ 'gammal-slug/gammal-slug.php' => (object) [ 'new_version' => '1.1.7' ] ];
$transient->checked  = [ 'gammal-slug/gammal-slug.php' => '1.1.7' ];
$transient = $uc->update( $transient );
check( 'kvarliggande uppmaning till redan installerad version tas bort', ! isset( $transient->response['gammal-slug/gammal-slug.php'] ) );

// 8. Negativkontroll: en RIKTIG uppdatering erbjuds fortfarande (disk 1.0.6, nyast 1.1.7)
$uc        = boot( '1.0.6' );
$transient = new stdClass();
$transient->response = [];
$transient->checked  = [ 'gammal-slug/gammal-slug.php' => '1.0.6' ];
$transient = $uc->update( $transient );
check( 'verklig uppdatering (1.0.6 → 1.1.7) erbjuds fortfarande',
	isset( $transient->response['gammal-slug/gammal-slug.php'] ) && '1.1.7' === $transient->response['gammal-slug/gammal-slug.php']->new_version );

// 5. bakåtkompatibelt alias
check( 'JHWPL\UpdateChecker finns som alias', class_exists( 'JHWPL\UpdateChecker' ) );
check( 'aliaset ärver 2.2-implementationen',
	is_subclass_of( 'JHWPL\UpdateChecker', 'JHWPL\UpdateChecker_2_2' ) );

echo $fails ? "\n$fails FEL\n" : "\nAllt grönt.\n";
exit( $fails ? 1 : 0 );

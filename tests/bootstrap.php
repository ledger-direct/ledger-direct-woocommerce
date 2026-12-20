<?php
/**
 * PHPUnit bootstrap file.
 *
 * @package My_Woo_Tests
 */

$_tests_dir = getenv( 'WP_TESTS_DIR' );

if ( ! $_tests_dir ) {
	$_tests_dir = rtrim( sys_get_temp_dir(), '/\\' ) . '/wordpress-tests-lib';
}

// Forward custom PHPUnit Polyfills configuration to PHPUnit bootstrap file.
$_phpunit_polyfills_path = getenv( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH' );
if ( false !== $_phpunit_polyfills_path ) {
	define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', $_phpunit_polyfills_path );
}

if ( ! file_exists( "{$_tests_dir}/includes/functions.php" ) ) {
	echo "Could not find {$_tests_dir}/includes/functions.php, have you run bin/install-wp-tests.sh ?" . PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	exit( 1 );
}

// Give access to tests_add_filter() function.
require_once "{$_tests_dir}/includes/functions.php";

/**
 * Manually load the plugin being tested.
 */
function _manually_load_plugin() {
    require_once ABSPATH . '/wp-content/plugins/woocommerce/woocommerce.php';
    // CI links the checkout into wp-content/plugins/ledger-direct. Registered like WordPress does for
    // an active plugin, so plugin_basename() and the bundled translations resolve as in a shop.
    if ( file_exists( WP_PLUGIN_DIR . '/ledger-direct/ledger-direct.php' ) ) {
        wp_register_plugin_realpath( WP_PLUGIN_DIR . '/ledger-direct/ledger-direct.php' );
    }
    $GLOBALS['ledger_direct_tests_woocommerce_first'] = class_exists( 'WooCommerce', false );
    require dirname( dirname( __FILE__ ) ) . '/ledger-direct.php';
}

tests_add_filter( 'muplugins_loaded', '_manually_load_plugin' );

/**
 * What exists when init starts, before any other callback: PluginLoadTest checks that no gateway
 * was built before it.
 */
function _record_ledger_direct_before_init() {
    $gateway = 'Hardcastle\LedgerDirect\Woocommerce\LedgerDirectPaymentGateway';
    $GLOBALS['ledger_direct_tests_before_init'] = [
        'gateway'   => class_exists( $gateway, false ) && $gateway::$_instance !== null,
        'save_hook' => has_action( 'woocommerce_update_options_payment_gateways_ledger-direct' ),
    ];
}

tests_add_filter( 'init', '_record_ledger_direct_before_init', PHP_INT_MIN );

/**
 * Create the plugin's tables once WordPress core (and dbDelta) is available.
 * The activation hook does not fire just from requiring the plugin file above.
 */
function _create_ledger_direct_tables() {
    LedgerDirectInstall::create_tables();
}

tests_add_filter( 'init', '_create_ledger_direct_tables' );

// Start up the WP testing environment.
require "{$_tests_dir}/includes/bootstrap.php";

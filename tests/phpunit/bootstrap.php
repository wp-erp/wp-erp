<?php
/**
 * PHPUnit bootstrap for the WP ERP integration tests.
 *
 * The tests run inside the WordPress test suite, against a real database, with
 * WP ERP installed and the HR, CRM and Accounting modules active. Run them from
 * tests/pw with `npm run test:php` (wp-env), or anywhere WP_TESTS_DIR points at
 * a WordPress test library.
 */

$erp_tests_dir = getenv( 'WP_TESTS_DIR' );

if ( ! $erp_tests_dir ) {
	$erp_tests_dir = rtrim( sys_get_temp_dir(), '/\\' ) . '/wordpress-tests-lib';
}

if ( ! file_exists( $erp_tests_dir . '/includes/functions.php' ) ) {
	echo "Could not find the WordPress test library in {$erp_tests_dir}. Set WP_TESTS_DIR." . PHP_EOL;
	exit( 1 );
}

define( 'ERP_TESTS_PLUGIN_DIR', dirname( __DIR__, 2 ) );

require_once ERP_TESTS_PLUGIN_DIR . '/vendor/yoast/phpunit-polyfills/phpunitpolyfills-autoload.php';
require_once $erp_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	function () {
		require ERP_TESTS_PLUGIN_DIR . '/wp-erp.php';
	}
);

// WP ERP boots on `init` (priority 1). Create its tables, roles and default
// modules before that, the way plugin activation does.
tests_add_filter(
	'init',
	function () {
		add_filter( 'erp_enable_setup_wizard', '__return_false' );

		$installer = new \WeDevs\ERP\WeDevsERPInstaller();

		// A new install switches on HR only; the tests cover all three modules.
		// Set before activation, which boots the plugin.
		$modules = new \WeDevs\ERP\Framework\Modules();
		update_option( 'erp_modules', $modules->get_modules() );

		$installer->activate();
	},
	0
);

require $erp_tests_dir . '/includes/bootstrap.php';

require_once __DIR__ . '/ErpTestCase.php';

// The CRM registers its admin-ajax handlers only inside wp-admin.
if ( ! has_action( 'wp_ajax_erp-crm-customer-get' ) ) {
	new \WeDevs\ERP\CRM\AjaxHandler();
}

// On a first install the sign-up form class is built before the database
// version is stamped, so it skips its hooks for that one request.
if ( ! has_action( 'wp_ajax_nopriv_erp_subscript_form_save_data' ) ) {
	$erp_subscription = \WeDevs\ERP\CRM\Subscription::instance();

	add_action( 'wp_ajax_erp_subscript_form_save_data', [ $erp_subscription, 'save_form_data' ] );
	add_action( 'wp_ajax_nopriv_erp_subscript_form_save_data', [ $erp_subscription, 'save_form_data' ] );
}

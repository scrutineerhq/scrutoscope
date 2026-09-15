<?php
/**
 * PHPUnit bootstrap.
 *
 * Most classes under test have no WordPress dependencies. The few that touch a
 * handful of WP functions/constants (Sanitizer, Storage's URL reduction) are
 * exercised against lightweight stubs defined here — no full WP test suite
 * required. Integration tests that need WP_UnitTestCase remain a future suite.
 *
 * @package Scrutoscope
 */

// --- Minimal WordPress stubs -------------------------------------------------

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', '/var/www/html/' );
}
if ( ! defined( 'WP_CONTENT_DIR' ) ) {
	define( 'WP_CONTENT_DIR', '/var/www/html/wp-content' );
}
if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
	define( 'WP_PLUGIN_DIR', '/var/www/html/wp-content/plugins' );
}
if ( ! defined( 'WPMU_PLUGIN_DIR' ) ) {
	define( 'WPMU_PLUGIN_DIR', '/var/www/html/wp-content/mu-plugins' );
}
// Known secret values, to assert hard redaction.
if ( ! defined( 'AUTH_SALT' ) ) {
	define( 'AUTH_SALT', 'k9Q-super-secret-salt-value-x7' );
}
if ( ! defined( 'DB_PASSWORD' ) ) {
	define( 'DB_PASSWORD', 'hunter2-db-pass' );
}

if ( ! function_exists( 'wp_upload_dir' ) ) {
	function wp_upload_dir() {
		return array( 'basedir' => '/var/www/html/wp-content/uploads' );
	}
}
if ( ! function_exists( 'get_template_directory' ) ) {
	function get_template_directory() {
		return '/var/www/html/wp-content/themes/parent';
	}
}
if ( ! function_exists( 'get_stylesheet_directory' ) ) {
	function get_stylesheet_directory() {
		return '/var/www/html/wp-content/themes/child';
	}
}
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( $url, $component );
	}
}
if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $data, $options = 0, $depth = 512 ) {
		return json_encode( $data, $options, $depth );
	}
}
if ( ! function_exists( 'site_url' ) ) {
	function site_url( $path = '' ) {
		return 'https://example.test' . $path;
	}
}
if ( ! function_exists( 'rest_url' ) ) {
	function rest_url( $path = '' ) {
		return 'https://example.test/wp-json/' . ltrim( (string) $path, '/' );
	}
}
if ( ! function_exists( 'get_option' ) ) {
	function get_option( $name, $default = false ) {
		// Test-controlled store. Empty by default so existing tests keep
		// seeing $default; SecretsTest populates it via update_option().
		$store = isset( $GLOBALS['scrutoscope_test_options'] ) && is_array( $GLOBALS['scrutoscope_test_options'] )
			? $GLOBALS['scrutoscope_test_options']
			: array();
		return array_key_exists( $name, $store ) ? $store[ $name ] : $default;
	}
}
if ( ! function_exists( 'update_option' ) ) {
	function update_option( $name, $value, $autoload = null ) {
		if ( ! isset( $GLOBALS['scrutoscope_test_options'] ) || ! is_array( $GLOBALS['scrutoscope_test_options'] ) ) {
			$GLOBALS['scrutoscope_test_options'] = array();
		}
		$GLOBALS['scrutoscope_test_options'][ $name ] = $value;
		return true;
	}
}
if ( ! function_exists( 'get_bloginfo' ) ) {
	function get_bloginfo( $show = '' ) {
		return 'Test Site';
	}
}
if ( ! function_exists( 'get_plugins' ) ) {
	// Defined so Prompt::build() skips require'ing wp-admin/includes/plugin.php.
	function get_plugins() {
		return array();
	}
}
if ( ! function_exists( 'WP_Filesystem' ) ) {
	// Stub WP_Filesystem so Prompt::build() and Commands don't require wp-admin/includes/file.php.
	$GLOBALS['wp_filesystem'] = new class {
		public function get_contents( $file ) {
			return file_get_contents( $file );
		}
		public function put_contents( $file, $data, $mode = null ) {
			return file_put_contents( $file, $data ) !== false;
		}
	};
	function WP_Filesystem() {
		return true;
	}
}
if ( ! defined( 'FS_CHMOD_FILE' ) ) {
	define( 'FS_CHMOD_FILE', 0644 );
}

// --- Classes under test ------------------------------------------------------

require_once __DIR__ . '/../includes/Profiler/QueryReducer.php';
require_once __DIR__ . '/../includes/Profiler/CallStack.php';
require_once __DIR__ . '/../includes/Api/Sanitizer.php';
require_once __DIR__ . '/../includes/Api/RestApi.php';
require_once __DIR__ . '/../includes/Profiler/Storage.php';
require_once __DIR__ . '/../includes/Api/Prompt.php';
require_once __DIR__ . '/../includes/Profiler/StorageRouteAggregates.php';
require_once __DIR__ . '/../includes/Profiler/Schema.php';
require_once __DIR__ . '/../includes/Profiler/Cleanup.php';
require_once __DIR__ . '/../includes/Profiler/ModuleGraph.php';
require_once __DIR__ . '/../includes/Profiler/Frontend.php';

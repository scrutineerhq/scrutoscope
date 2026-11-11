<?php
/**
 * Tests for the Secrets API visibility layer (Scrutoscope\Util\Secrets).
 *
 * The WordPress Secrets API may not exist (feature plugin / WP 7.2+ only),
 * so its functions are defined lazily via eval in SecretsTest::setUpBeforeClass
 * instead of at file top level. SecretsAbsentTest runs in a separate process
 * where those functions stay undefined, proving the absent-API behavior.
 *
 * @package Scrutoscope
 */

use PHPUnit\Framework\TestCase;
use Scrutoscope\Util\Secrets;

if ( ! function_exists( '__' ) ) {
	function __( $text, $domain = 'default' ) {
		return $text;
	}
}

if ( ! class_exists( 'Scrutoscope_Test_Fake_Wpdb' ) ) {
	/**
	 * Minimal $wpdb stand-in: captures prepare() args, serves fixture rows.
	 */
	class Scrutoscope_Test_Fake_Wpdb {
		public $options = 'wp_options';
		public $sitemeta = 'wp_sitemeta';
		public $last_prepare_args = array();

		public function prepare( $query ) {
			$args = array_slice( func_get_args(), 1 );
			$this->last_prepare_args = $args;
			return $query;
		}

		public function get_results( $query, $output = 'ARRAY_A' ) {
			if ( false !== strpos( $query, 'sitemeta' ) ) {
				return $GLOBALS['scrutoscope_test_sitemeta_rows'];
			}
			return $GLOBALS['scrutoscope_test_option_rows'];
		}
	}
}

if ( ! class_exists( 'Scrutoscope_Test_Fake_Provider' ) ) {
	class Scrutoscope_Test_Fake_Provider {
	}
}

require_once __DIR__ . '/../includes/Util/Secrets.php';

/**
 * Secrets API present: inventory, sizing, keyring, lifecycle.
 */
class SecretsTest extends TestCase {

	public static function setUpBeforeClass(): void {
		if ( ! class_exists( 'WP_Error' ) ) {
			eval( 'class WP_Error { private $code; private $message; public function __construct( $code = "", $message = "" ) { $this->code = $code; $this->message = $message; } public function get_error_code() { return $this->code; } public function get_error_message() { return $this->message; } }' );
		}
		if ( ! function_exists( 'wp_set_secret' ) ) {
			eval(
				<<<'PHP'
				function wp_set_secret( $name, $value, $args = array() ) { return true; }
				function wp_list_secrets( $namespace = '' ) {
					$fixture = isset( $GLOBALS['scrutoscope_test_secrets'] ) ? $GLOBALS['scrutoscope_test_secrets'] : array();
					if ( 'error' === $fixture ) {
						return new WP_Error( 'secrets_unavailable', 'nope' );
					}
					return $fixture;
				}
				function wp_list_network_secrets( $namespace = '' ) {
					return isset( $GLOBALS['scrutoscope_test_network_secrets'] ) ? $GLOBALS['scrutoscope_test_network_secrets'] : array();
				}
				function wp_is_secrets_api_available() {
					return ! empty( $GLOBALS['scrutoscope_test_secrets_available'] );
				}
				function wp_using_secrets_dropin() {
					return ! empty( $GLOBALS['scrutoscope_test_dropin'] );
				}
				function is_wp_error( $thing ) { return $thing instanceof WP_Error; }
				function is_multisite() { return ! empty( $GLOBALS['scrutoscope_test_is_multisite'] ); }
				function get_gmt_from_date( $date ) {
					// Simulate a UTC-7 site timezone (e.g. America/Los_Angeles).
					return gmdate( 'Y-m-d H:i:s', strtotime( $date . ' UTC' ) + 7 * 3600 );
				}
PHP
			);
		}
		if ( ! defined( 'ARRAY_A' ) ) {
			define( 'ARRAY_A', 'ARRAY_A' );
		}
	}

	protected function setUp(): void {
		$GLOBALS['scrutoscope_test_options']           = array();
		$GLOBALS['scrutoscope_test_secrets_available'] = true;
		$GLOBALS['scrutoscope_test_secrets']           = array();
		$GLOBALS['scrutoscope_test_network_secrets']   = array();
		$GLOBALS['scrutoscope_test_option_rows']       = array();
		$GLOBALS['scrutoscope_test_sitemeta_rows']     = array();
		$GLOBALS['scrutoscope_test_dropin']            = false;
		$GLOBALS['scrutoscope_test_is_multisite']      = false;
		unset( $GLOBALS['wpdb'] );
		unset( $GLOBALS['wp_secrets_provider'] );
		unset( $GLOBALS['wp_secrets_keyring'] );
		unset( $GLOBALS['wp_secrets_store'] );
	}

	public function test_api_present_reports_available() {
		$this->assertTrue( Secrets::is_available() );
	}

	public function test_unavailable_when_core_reports_unusable() {
		// WP 7.2 Beta 5 removed the WP_SECRETS_KEY salt fallback: the
		// API functions exist but no key is defined, so core's own
		// availability check returns false. Scrutoscope must agree
		// instead of reporting the API as available while no secret
		// can actually be stored (lab2, Beta 5 retest Nov 10, 2026).
		$GLOBALS['scrutoscope_test_secrets_available'] = false;

		$this->assertFalse( Secrets::is_available() );
		$this->assertSame( array( 'available' => false ), Secrets::get_snapshot() );
	}

	public function test_available_when_core_reports_usable() {
		$GLOBALS['scrutoscope_test_secrets_available'] = true;

		$this->assertTrue( Secrets::is_available() );
	}

	public function test_inventory_contains_metadata_only() {
		$GLOBALS['scrutoscope_test_secrets'] = array(
			array(
				'name'           => 'stripe/api-key',
				'fingerprint'    => 'fp-must-never-appear',
				'created'        => 1726000000,
				'has_previous'   => true,
				'needs_rotation' => false,
			),
			array(
				'name'           => 'simple-token',
				'fingerprint'    => 'fp-2-must-never-appear',
				'created'        => 1726000100,
				'has_previous'   => false,
				'needs_rotation' => true,
			),
		);

		$snapshot = Secrets::get_snapshot();

		$this->assertTrue( $snapshot['available'] );
		$this->assertSame( 2, $snapshot['count'] );
		$this->assertStringNotContainsString( 'fp-must-never-appear', wp_json_encode_safe( $snapshot ) );

		// Sorted by name.
		$this->assertSame( 'simple-token', $snapshot['secrets'][0]['name'] );
		$this->assertSame( 'stripe/api-key', $snapshot['secrets'][1]['name'] );

		// Only the approved metadata keys survive.
		foreach ( $snapshot['secrets'] as $entry ) {
			$this->assertSame(
				array( 'name', 'namespace', 'size_bytes', 'versions', 'oversized' ),
				array_keys( $entry ),
				'Inventory entries must carry metadata only — no fingerprint, no value'
			);
		}

		$this->assertSame( '', $snapshot['secrets'][0]['namespace'] );
		$this->assertSame( 'stripe', $snapshot['secrets'][1]['namespace'] );
		$this->assertSame( 1, $snapshot['secrets'][0]['versions'] );
		$this->assertSame( 2, $snapshot['secrets'][1]['versions'] );
	}

	public function test_storage_sizes_come_from_option_rows() {
		$GLOBALS['scrutoscope_test_secrets']     = array(
			array( 'name' => 'stripe/api-key', 'has_previous' => false ),
			array( 'name' => 'simple-token', 'has_previous' => false ),
		);
		$GLOBALS['scrutoscope_test_option_rows'] = array(
			array( 'option_name' => '_wp_secret_stripe/api-key', 'size_bytes' => 512 ),
			array( 'option_name' => '_wp_secret_simple-token', 'size_bytes' => 204800 ),
		);
		$GLOBALS['wpdb']                         = new Scrutoscope_Test_Fake_Wpdb();

		$snapshot = Secrets::get_snapshot();

		$this->assertSame( 204800, $snapshot['secrets'][0]['size_bytes'] );
		$this->assertSame( 512, $snapshot['secrets'][1]['size_bytes'] );
		$this->assertSame( 205312, $snapshot['total_bytes'] );
		$this->assertTrue( $snapshot['secrets'][0]['oversized'] );
		$this->assertFalse( $snapshot['secrets'][1]['oversized'] );
	}

	public function test_like_pattern_escapes_underscores() {
		$GLOBALS['scrutoscope_test_secrets'] = array(
			array( 'name' => 'a', 'has_previous' => false ),
		);
		$wpdb = new Scrutoscope_Test_Fake_Wpdb();
		$GLOBALS['wpdb'] = $wpdb;

		Secrets::get_snapshot();

		$this->assertSame( '\_wp\_secret\_%', $wpdb->last_prepare_args[0] );
	}

	public function test_oversized_boundary_is_exclusive() {
		$GLOBALS['scrutoscope_test_secrets']     = array(
			array( 'name' => 'at-limit', 'has_previous' => false ),
			array( 'name' => 'over-limit', 'has_previous' => false ),
		);
		$GLOBALS['scrutoscope_test_option_rows'] = array(
			array( 'option_name' => '_wp_secret_at-limit', 'size_bytes' => 102400 ),
			array( 'option_name' => '_wp_secret_over-limit', 'size_bytes' => 102401 ),
		);
		$GLOBALS['wpdb']                         = new Scrutoscope_Test_Fake_Wpdb();

		$snapshot = Secrets::get_snapshot();

		$this->assertFalse( $snapshot['secrets'][0]['oversized'] );
		$this->assertTrue( $snapshot['secrets'][1]['oversized'] );
	}

	public function test_sizes_unknown_without_wpdb_rows() {
		$GLOBALS['scrutoscope_test_secrets'] = array(
			array( 'name' => 'custom-store-secret', 'has_previous' => false ),
		);
		$GLOBALS['wpdb']                     = new Scrutoscope_Test_Fake_Wpdb();

		$snapshot = Secrets::get_snapshot();

		$this->assertNull( $snapshot['secrets'][0]['size_bytes'] );
		$this->assertFalse( $snapshot['secrets'][0]['oversized'] );
		$this->assertSame( 0, $snapshot['total_bytes'] );
	}

	public function test_record_change_caps_at_fifty() {
		for ( $i = 0; $i < 55; $i++ ) {
			Secrets::on_secret_changed( "secret-{$i}", 'updated', 1, 1000 + $i );
		}

		$events = $GLOBALS['scrutoscope_test_options'][ Secrets::EVENTS_OPTION ];

		$this->assertCount( 50, $events );
		$this->assertSame( 'secret-5', $events[0]['name'] );
		$this->assertSame( 'secret-54', $events[49]['name'] );
		$this->assertSame( 1054, $events[49]['ts'] );
	}

	public function test_record_change_normalizes_fields() {
		Secrets::on_secret_changed( str_repeat( 'n', 300 ), str_repeat( 'a', 30 ), '7', '1726000000' );

		$events = $GLOBALS['scrutoscope_test_options'][ Secrets::EVENTS_OPTION ];

		$this->assertCount( 1, $events );
		$this->assertSame( array( 'ts', 'name', 'action', 'actor_id' ), array_keys( $events[0] ) );
		$this->assertSame( 200, strlen( $events[0]['name'] ) );
		$this->assertSame( 20, strlen( $events[0]['action'] ) );
		$this->assertSame( 7, $events[0]['actor_id'] );
		$this->assertSame( 1726000000, $events[0]['ts'] );
	}

	public function test_recent_changes_are_newest_first_and_limited() {
		for ( $i = 0; $i < 7; $i++ ) {
			Secrets::on_secret_changed( "s{$i}", 'created', 0, 1000 + $i );
		}

		$recent = Secrets::get_recent_changes( 5 );

		$this->assertCount( 5, $recent );
		$this->assertSame( 's6', $recent[0]['name'] );
		$this->assertSame( 's2', $recent[4]['name'] );
	}

	public function test_changes_between_window_is_exclusive_start_inclusive_end() {
		foreach ( array( 50, 100, 150, 200, 250 ) as $ts ) {
			Secrets::on_secret_changed( "t{$ts}", 'rotated', 3, $ts );
		}

		$window = Secrets::get_changes_between( 100, 200 );

		$this->assertSame( array( 150, 200 ), array_column( $window, 'ts' ) );
		$this->assertSame( 't150', $window[0]['name'] );

		// Swapped bounds give the same result.
		$this->assertSame( $window, Secrets::get_changes_between( 200, 100 ) );
	}

	public function test_keyring_default_label() {
		$keyring = Secrets::get_keyring();

		$this->assertSame( 'default', $keyring['type'] );
		$this->assertStringContainsString( 'Default', $keyring['label'] );
		$this->assertArrayNotHasKey( 'fail_closed', $keyring );
	}

	public function test_keyring_dropin_label_names_provider_class() {
		$GLOBALS['scrutoscope_test_dropin'] = true;
		$GLOBALS['wp_secrets_provider']     = new Scrutoscope_Test_Fake_Provider();

		$keyring = Secrets::get_keyring();

		$this->assertSame( 'dropin', $keyring['type'] );
		$this->assertStringContainsString( 'Scrutoscope_Test_Fake_Provider', $keyring['label'] );
		$this->assertStringContainsString( 'fail closed', $keyring['fail_closed'] );
	}

	public function test_network_secrets_on_multisite() {
		$GLOBALS['scrutoscope_test_is_multisite']    = true;
		$GLOBALS['scrutoscope_test_network_secrets'] = array(
			array( 'name' => 'team-token', 'has_previous' => false ),
		);
		$GLOBALS['scrutoscope_test_sitemeta_rows']   = array(
			array( 'meta_key' => '_wp_network_secret_team-token', 'size_bytes' => 64 ),
		);
		$GLOBALS['wpdb']                             = new Scrutoscope_Test_Fake_Wpdb();

		$snapshot = Secrets::get_snapshot();

		$this->assertSame( 1, $snapshot['count'] );
		$this->assertSame( 'network/team-token', $snapshot['secrets'][0]['name'] );
		$this->assertSame( 'network', $snapshot['secrets'][0]['namespace'] );
		$this->assertSame( 64, $snapshot['secrets'][0]['size_bytes'] );
	}

	public function test_snapshot_reports_provider_error_when_api_errors() {
		$GLOBALS['scrutoscope_test_secrets'] = 'error';

		$snapshot = Secrets::get_snapshot();

		// API present but backend failed closed: surfaced, not silently zero.
		$this->assertTrue( $snapshot['available'] );
		$this->assertTrue( $snapshot['provider_error'] );
		$this->assertSame( 'secrets_unavailable', $snapshot['error_code'] );
		$this->assertSame( 'nope', $snapshot['error_message'] );
		$this->assertSame( 0, $snapshot['count'] );
		$this->assertSame( array(), $snapshot['secrets'] );
	}

	public function test_captured_at_to_unix_uses_site_timezone() {
		// 2026-09-15 12:00:00 site-local (UTC-7 stub) == 19:00:00 UTC.
		$this->assertSame(
			gmmktime( 19, 0, 0, 9, 15, 2026 ),
			Secrets::captured_at_to_unix( '2026-09-15 12:00:00' )
		);
		$this->assertFalse( Secrets::captured_at_to_unix( '' ) );
		$this->assertFalse( Secrets::captured_at_to_unix( 'not a date' ) );
	}
}

/**
 * Secrets API absent: nothing collected, nothing stored, no fatals.
 *
 * Runs in a separate process so wp_set_secret / wp_list_secrets stay
 * undefined — SecretsTest's lazy stubs never load here.
 *
 * @runTestsInSeparateProcesses
 */
class SecretsAbsentTest extends TestCase {

	public function test_unavailable_without_api() {
		$this->assertFalse( function_exists( 'wp_set_secret' ) );
		$this->assertFalse( Secrets::is_available() );
		$this->assertSame( array( 'available' => false ), Secrets::get_snapshot() );
	}

	public function test_lifecycle_reads_empty_without_api() {
		$this->assertSame( array(), Secrets::get_recent_changes() );
		$this->assertSame( array(), Secrets::get_changes_between( 1, 9999999999 ) );
	}
}

/**
 * json_encode without wp_json_encode (not stubbed in this suite).
 *
 * @param mixed $data Data to encode.
 * @return string
 */
function wp_json_encode_safe( $data ) {
	$json = json_encode( $data );
	return false === $json ? '' : $json;
}

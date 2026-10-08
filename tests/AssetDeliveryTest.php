<?php
/**
 * Unit tests for asset delivery mode derivation (7.2 asset-strategy spec §4a).
 *
 * Covers the pure seam: Profiler::derive_delivery_mode(). The registry
 * read itself (wp_scripts()->do_concat at shutdown) is exercised in
 * the lab, not here.
 *
 * @package Scrutoscope
 */

use PHPUnit\Framework\TestCase;
use Scrutoscope\Profiler\Profiler;

if ( ! class_exists( Profiler::class, false ) ) {
	require_once __DIR__ . '/../includes/Profiler/Profiler.php';
}

/**
 * Asset delivery mode derivation tests.
 *
 * @covers \Scrutoscope\Profiler\Profiler
 */
class AssetDeliveryTest extends TestCase {

	/**
	 * Both flags on reads as one concatenated delivery.
	 */
	public function test_both_concatenated() {
		$this->assertSame( 'concatenated', Profiler::derive_delivery_mode( true, true ) );
	}

	/**
	 * Both flags off reads as individual files.
	 */
	public function test_both_individual() {
		$this->assertSame( 'individual', Profiler::derive_delivery_mode( false, false ) );
	}

	/**
	 * Scripts-only concatenation is a mixed delivery.
	 */
	public function test_scripts_only_concatenated_is_mixed() {
		$this->assertSame( 'mixed', Profiler::derive_delivery_mode( true, false ) );
	}

	/**
	 * Styles-only concatenation is a mixed delivery.
	 */
	public function test_styles_only_concatenated_is_mixed() {
		$this->assertSame( 'mixed', Profiler::derive_delivery_mode( false, true ) );
	}

	/**
	 * A missing scripts registry cannot support a mode claim.
	 */
	public function test_missing_scripts_registry_is_unknown() {
		$this->assertSame( 'unknown', Profiler::derive_delivery_mode( null, true ) );
		$this->assertSame( 'unknown', Profiler::derive_delivery_mode( null, false ) );
	}

	/**
	 * A missing styles registry cannot support a mode claim.
	 */
	public function test_missing_styles_registry_is_unknown() {
		$this->assertSame( 'unknown', Profiler::derive_delivery_mode( true, null ) );
		$this->assertSame( 'unknown', Profiler::derive_delivery_mode( false, null ) );
	}

	/**
	 * No registries at all reads as unknown, never as individual.
	 */
	public function test_both_registries_missing_is_unknown() {
		$this->assertSame( 'unknown', Profiler::derive_delivery_mode( null, null ) );
	}
}

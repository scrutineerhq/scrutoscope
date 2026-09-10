<?php
/**
 * Unit tests for the frontend performance experiment intake.
 *
 * Covers the pure seams: beacon payload sanitization (the aggregate-only
 * contract — no URLs, cookies, or user data may survive) and token shape
 * validation. Network/cookie/transient behavior is exercised in the lab.
 *
 * @package Scrutoscope
 */

use PHPUnit\Framework\TestCase;
use Scrutoscope\Profiler\Frontend;

/**
 * @covers \Scrutoscope\Profiler\Frontend
 */
class FrontendBeaconTest extends TestCase {

	/**
	 * Well-formed payloads pass through with rounding.
	 */
	public function test_sanitize_beacon_passes_clean_payload() {
		$result = Frontend::sanitize_beacon(
			array(
				'lcp_ms' => '1234.56',
				'inp_ms' => '78.9',
				'ir'     => '1',
			)
		);

		$this->assertSame( 1234.6, $result['lcp_ms'] );
		$this->assertSame( 78.9, $result['inp_ms'] );
		$this->assertTrue( $result['has_interactivity_runtime'] );
	}

	/**
	 * Missing fields default to zero / false — never null, never error.
	 */
	public function test_sanitize_beacon_defaults_missing_fields() {
		$result = Frontend::sanitize_beacon( array() );

		$this->assertSame( 0.0, $result['lcp_ms'] );
		$this->assertSame( 0.0, $result['inp_ms'] );
		$this->assertFalse( $result['has_interactivity_runtime'] );
	}

	/**
	 * Negative and absurd values are clamped to the valid range.
	 */
	public function test_sanitize_beacon_clamps_range() {
		$result = Frontend::sanitize_beacon(
			array(
				'lcp_ms' => '-50',
				'inp_ms' => '99999999',
			)
		);

		$this->assertSame( 0.0, $result['lcp_ms'] );
		$this->assertSame( 3600000.0, $result['inp_ms'] );
	}

	/**
	 * Non-numeric timing values cast to zero rather than leaking through.
	 */
	public function test_sanitize_beacon_rejects_non_numeric() {
		$result = Frontend::sanitize_beacon(
			array(
				'lcp_ms' => 'not-a-number',
				'inp_ms' => array( 'nested' => 'array' ),
			)
		);

		$this->assertSame( 0.0, $result['lcp_ms'] );
		$this->assertSame( 0.0, $result['inp_ms'] );
	}

	/**
	 * Extra payload keys (URLs, cookies, anything else) are dropped — the
	 * aggregate-only contract.
	 */
	public function test_sanitize_beacon_drops_extra_keys() {
		$result = Frontend::sanitize_beacon(
			array(
				'lcp_ms' => '100',
				'url'    => 'https://example.com/secret',
				'cookie' => 'session=abc',
			)
		);

		$this->assertArrayNotHasKey( 'url', $result );
		$this->assertArrayNotHasKey( 'cookie', $result );
		$this->assertCount( 3, $result );
	}

	/**
	 * UUID v4 tokens validate; everything else fails.
	 */
	public function test_is_valid_token() {
		$this->assertTrue( Frontend::is_valid_token( '123e4567-e89b-12d3-a456-426614174000' ) );
		$this->assertFalse( Frontend::is_valid_token( '' ) );
		$this->assertFalse( Frontend::is_valid_token( 'short' ) );
		$this->assertFalse( Frontend::is_valid_token( '../../etc/passwd' ) );
		$this->assertFalse( Frontend::is_valid_token( null ) );
		$this->assertFalse( Frontend::is_valid_token( array( 'x' ) ) );
	}

	/**
	 * The experiment option key is stable — the dashboard, uninstall, and
	 * AJAX handler all reference the constant.
	 */
	public function test_option_key_stable() {
		$this->assertSame( 'scrutoscope_frontend_profiling', Frontend::OPTION );
	}
}

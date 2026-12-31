<?php
/**
 * Tests for the PHP lifecycle annotation (Scrutoscope\Util\Environment).
 *
 * The lifecycle table is static and the reference timestamp is injected,
 * so these cases are deterministic: supported, EOL-soon (90-day window),
 * past EOL, unknown future branch, and unparseable input.
 *
 * @package Scrutoscope
 */

use PHPUnit\Framework\TestCase;
use Scrutoscope\Util\Environment;

require_once __DIR__ . '/../includes/Util/Environment.php';

/**
 * PHP branch lifecycle annotation cases.
 */
class EnvironmentPhpLifecycleTest extends TestCase {

	/**
	 * Midnight-UTC timestamp for an ISO date, the helper's reference point.
	 *
	 * @param string $iso Date as YYYY-MM-DD.
	 * @return int
	 */
	private function ts( $iso ) {
		return strtotime( $iso . 'T00:00:00+00:00' );
	}

	/**
	 * A branch well inside its security window reads as supported.
	 */
	public function test_supported_branch() {
		$lc = Environment::php_lifecycle_for( '8.3.36', $this->ts( '2026-12-23' ) );
		$this->assertSame( '8.3', $lc['branch'] );
		$this->assertSame( '2027-12-31', $lc['eol'] );
		$this->assertSame( 'supported', $lc['status'] );
	}

	/**
	 * PHP 8.2 eight days before its EOL is inside the 90-day warning window.
	 */
	public function test_eol_soon_inside_90_days() {
		$lc = Environment::php_lifecycle_for( '8.2.26', $this->ts( '2026-12-23' ) );
		$this->assertSame( '8.2', $lc['branch'] );
		$this->assertSame( '2026-12-31', $lc['eol'] );
		$this->assertSame( 'eol_soon', $lc['status'] );
	}

	/**
	 * The day after the EOL date the branch reads as past EOL.
	 */
	public function test_past_eol_after_the_date() {
		$lc = Environment::php_lifecycle_for( '8.2.26', $this->ts( '2027-01-01' ) );
		$this->assertSame( 'past_eol', $lc['status'] );
	}

	/**
	 * An older branch whose window closed earlier reads as past EOL.
	 */
	public function test_past_eol_older_branch() {
		$lc = Environment::php_lifecycle_for( '8.1.31', $this->ts( '2026-06-01' ) );
		$this->assertSame( '2025-12-31', $lc['eol'] );
		$this->assertSame( 'past_eol', $lc['status'] );
	}

	/**
	 * The window edge: exactly 90 days out is eol_soon, 91 is supported.
	 */
	public function test_boundary_90_days_is_eol_soon_91_is_supported() {
		$this->assertSame(
			'eol_soon',
			Environment::php_lifecycle_for( '8.3.36', $this->ts( '2027-10-02' ) )['status']
		);
		$this->assertSame(
			'supported',
			Environment::php_lifecycle_for( '8.3.36', $this->ts( '2027-10-01' ) )['status']
		);
	}

	/**
	 * On the EOL date itself the branch is eol_soon, not yet past EOL.
	 */
	public function test_eol_day_itself_is_eol_soon_not_past() {
		$this->assertSame(
			'eol_soon',
			Environment::php_lifecycle_for( '8.2.26', $this->ts( '2026-12-31' ) )['status']
		);
	}

	/**
	 * A branch newer than the table reports unknown with no EOL date.
	 */
	public function test_unknown_future_branch() {
		$lc = Environment::php_lifecycle_for( '9.1.0', $this->ts( '2026-12-23' ) );
		$this->assertSame( '9.1', $lc['branch'] );
		$this->assertNull( $lc['eol'] );
		$this->assertSame( 'unknown', $lc['status'] );
	}

	/**
	 * Garbage, empty, and null versions report unknown with no branch.
	 */
	public function test_unparseable_versions() {
		foreach ( array( 'not-a-version', '', null ) as $bad ) {
			$lc = Environment::php_lifecycle_for( $bad, $this->ts( '2026-12-23' ) );
			$this->assertNull( $lc['branch'] );
			$this->assertNull( $lc['eol'] );
			$this->assertSame( 'unknown', $lc['status'] );
		}
	}

	/**
	 * env_health carries the annotation for the running PHP.
	 */
	public function test_env_health_carries_lifecycle_for_running_php() {
		$health = Environment::get_env_health();
		$this->assertArrayHasKey( 'php_lifecycle', $health );
		$this->assertSame( PHP_VERSION, $health['php_version'] );
		$this->assertSame(
			Environment::php_lifecycle_for( PHP_VERSION ),
			$health['php_lifecycle']
		);
	}
}

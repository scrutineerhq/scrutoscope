<?php
/**
 * Unit tests for the script module dependency graph.
 *
 * ModuleGraph is pure: no WordPress functions, no fixtures. These tests pin
 * the graph contract — dependents inversion, unknown-dep/self-edge handling,
 * deterministic ordering, and Interactivity API detection.
 *
 * @package Scrutoscope
 */

use PHPUnit\Framework\TestCase;
use Scrutoscope\Profiler\ModuleGraph;

/**
 * @covers \Scrutoscope\Profiler\ModuleGraph
 */
class ModuleGraphTest extends TestCase {

	/**
	 * Dependents are the inverse of deps edges.
	 */
	public function test_add_dependents_inverts_edges() {
		$modules = array(
			array(
				'handle' => 'a',
				'deps'   => array( 'b' ),
			),
			array(
				'handle' => 'b',
				'deps'   => array(),
			),
			array(
				'handle' => 'c',
				'deps'   => array( 'b', 'a' ),
			),
		);

		$result = ModuleGraph::add_dependents( $modules );

		$this->assertSame( array( 'c' ), $result[0]['dependents'] );
		$this->assertSame( array( 'a', 'c' ), $result[1]['dependents'] );
		$this->assertSame( array(), $result[2]['dependents'] );
	}

	/**
	 * Deps naming modules outside the inventory are ignored — no phantom nodes.
	 */
	public function test_add_dependents_ignores_unknown_deps() {
		$modules = array(
			array(
				'handle' => 'a',
				'deps'   => array( 'ghost-module' ),
			),
		);

		$result = ModuleGraph::add_dependents( $modules );

		$this->assertSame( array(), $result[0]['dependents'] );
	}

	/**
	 * Self-edges are dropped.
	 */
	public function test_add_dependents_drops_self_edges() {
		$modules = array(
			array(
				'handle' => 'a',
				'deps'   => array( 'a' ),
			),
		);

		$result = ModuleGraph::add_dependents( $modules );

		$this->assertSame( array(), $result[0]['dependents'] );
	}

	/**
	 * Duplicate dep entries collapse to one dependent.
	 */
	public function test_add_dependents_deduplicates() {
		$modules = array(
			array(
				'handle' => 'a',
				'deps'   => array( 'b', 'b' ),
			),
			array(
				'handle' => 'b',
				'deps'   => array(),
			),
		);

		$result = ModuleGraph::add_dependents( $modules );

		$this->assertSame( array( 'a' ), $result[1]['dependents'] );
	}

	/**
	 * Modules without a deps key get an empty dependents list, not an error.
	 */
	public function test_add_dependents_handles_missing_deps() {
		$modules = array(
			array( 'handle' => 'a' ),
		);

		$result = ModuleGraph::add_dependents( $modules );

		$this->assertSame( array(), $result[0]['dependents'] );
	}

	/**
	 * Non-array input returns an empty graph.
	 */
	public function test_add_dependents_rejects_non_array() {
		$this->assertSame( array(), ModuleGraph::add_dependents( null ) );
		$this->assertSame( array(), ModuleGraph::add_dependents( 'nope' ) );
	}

	/**
	 * The canonical Interactivity runtime handle is detected.
	 */
	public function test_detect_interactivity_finds_runtime() {
		$modules = array(
			array( 'handle' => '@wordpress/interactivity' ),
			array( 'handle' => 'some-block' ),
		);

		$this->assertTrue( ModuleGraph::detect_interactivity( $modules )['has_interactivity'] );
	}

	/**
	 * Prefixed interactivity handles (router, etc.) count as present.
	 */
	public function test_detect_interactivity_finds_prefixed_handles() {
		$modules = array(
			array( 'handle' => '@wordpress/interactivity-router' ),
		);

		$this->assertTrue( ModuleGraph::detect_interactivity( $modules )['has_interactivity'] );
	}

	/**
	 * No interactivity module enqueued means no interactivity.
	 */
	public function test_detect_interactivity_absent() {
		$modules = array(
			array( 'handle' => 'some-block' ),
		);

		$this->assertFalse( ModuleGraph::detect_interactivity( $modules )['has_interactivity'] );
		$this->assertFalse( ModuleGraph::detect_interactivity( array() )['has_interactivity'] );
	}

	/**
	 * WordPress 6.8+ reports dependencies as array( 'id' => ..., 'import' =>
	 * 'static'|'dynamic' ) entries. The graph must resolve the id instead of
	 * casting the array to string (which raised "Array to string conversion"
	 * on WP 7.0 and silently dropped every edge).
	 */
	public function test_add_dependents_resolves_wp68_array_deps() {
		$modules = array(
			array(
				'handle' => '@wordpress/block-library',
				'deps'   => array(
					array(
						'id'     => '@wordpress/interactivity',
						'import' => 'static',
					),
				),
			),
			array(
				'handle' => '@wordpress/interactivity',
				'deps'   => array(),
			),
		);

		$result = ModuleGraph::add_dependents( $modules );

		$this->assertSame( array(), $result[0]['dependents'] );
		$this->assertSame( array( '@wordpress/block-library' ), $result[1]['dependents'] );
	}

	/**
	 * Mixed string and array dep entries in one list.
	 */
	public function test_add_dependents_handles_mixed_dep_shapes() {
		$modules = array(
			array(
				'handle' => 'a',
				'deps'   => array(
					'b',
					array(
						'id'     => 'c',
						'import' => 'dynamic',
					),
					array( 'no-id' => true ),
				),
			),
			array(
				'handle' => 'b',
				'deps'   => array(),
			),
			array(
				'handle' => 'c',
				'deps'   => array(),
			),
		);

		$result = ModuleGraph::add_dependents( $modules );

		$this->assertSame( array( 'a' ), $result[1]['dependents'] );
		$this->assertSame( array( 'a' ), $result[2]['dependents'] );
	}

	/**
	 * normalize_id accepts string IDs and array('id' => ...) shapes.
	 */
	public function test_normalize_id() {
		$this->assertSame( 'foo', ModuleGraph::normalize_id( 'foo' ) );
		$this->assertSame(
			'foo',
			ModuleGraph::normalize_id(
				array(
					'id'     => 'foo',
					'import' => 'static',
				)
			)
		);
		$this->assertSame( '', ModuleGraph::normalize_id( array( 'no-id' => true ) ) );
		$this->assertSame( '', ModuleGraph::normalize_id( array( 'id' => array( 'nested' ) ) ) );
		$this->assertSame( '', ModuleGraph::normalize_id( null ) );
		$this->assertSame( '', ModuleGraph::normalize_id( 42 ) );
	}
}

<?php
/**
 * Script module dependency graph.
 *
 * Pure functions over the module inventory collected by
 * Profiler::get_script_modules(). No WordPress dependencies — unit-testable.
 *
 * The graph answers "who depends on this module?" by inverting the `deps`
 * edges each module declares. Only edges between modules present in the
 * inventory are linked.
 *
 * @package Scrutoscope
 */

namespace Scrutoscope\Profiler;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the modules → dependents graph for the Assets tab.
 */
class ModuleGraph {

	/**
	 * Attach a `dependents` list to each module by inverting `deps` edges.
	 *
	 * Dep IDs naming modules outside the inventory are ignored — they may be
	 * registered but not enqueued on this request, and linking them would
	 * fabricate graph nodes. Self-edges are dropped.
	 *
	 * @param array $modules  Module list; each entry needs `handle` (string)
	 *                        and optionally `deps` (array of handles).
	 * @return array  Same list with `dependents` (sorted array of handles) added.
	 */
	public static function add_dependents( $modules ) {
		if ( ! is_array( $modules ) ) {
			return array();
		}

		$known = array();
		foreach ( $modules as $i => $module ) {
			if ( isset( $module['handle'] ) && '' !== $module['handle'] ) {
				$known[ (string) $module['handle'] ] = $i;
			}
		}

		$dependents = array_fill( 0, count( $modules ), array() );

		foreach ( $modules as $i => $module ) {
			$handle = isset( $module['handle'] ) ? (string) $module['handle'] : '';
			$deps   = isset( $module['deps'] ) && is_array( $module['deps'] ) ? $module['deps'] : array();

			foreach ( $deps as $dep ) {
				$dep = (string) $dep;
				if ( '' === $dep || $dep === $handle ) {
					continue;
				}
				if ( isset( $known[ $dep ] ) ) {
					$dependents[ $known[ $dep ] ][] = $handle;
				}
			}
		}

		foreach ( $modules as $i => $module ) {
			$list = array_values( array_unique( $dependents[ $i ] ) );
			sort( $list );
			$modules[ $i ]['dependents'] = $list;
		}

		return $modules;
	}

	/**
	 * Detect Interactivity API presence from the module inventory.
	 *
	 * Server-side we can only say whether the `@wordpress/interactivity`
	 * runtime module was enqueued. Per-block store/watch cost is measured
	 * client-side by the frontend beacon when the experiment is enabled.
	 *
	 * @param array $modules  Module list with `handle` keys.
	 * @return array  {has_interactivity: bool}
	 */
	public static function detect_interactivity( $modules ) {
		$has = false;

		if ( is_array( $modules ) ) {
			foreach ( $modules as $module ) {
				$handle = isset( $module['handle'] ) ? (string) $module['handle'] : '';
				if ( '@wordpress/interactivity' === $handle || 0 === strpos( $handle, '@wordpress/interactivity-' ) ) {
					$has = true;
					break;
				}
			}
		}

		return array( 'has_interactivity' => $has );
	}
}

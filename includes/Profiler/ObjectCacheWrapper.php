<?php
/**
 * Object cache wrapper for hit/miss attribution.
 *
 * @package Scrutoscope
 */

namespace Scrutoscope\Profiler;

defined( 'ABSPATH' ) || exit;

/**
 * Proxies WP_Object_Cache and logs cache gets for deepening analysis.
 *
 * Wraps the global $wp_object_cache instance. All known methods are
 * explicitly forwarded to preserve signature compatibility, including
 * reference parameters such as $found in get(). Unknown methods are
 * forwarded via __call().
 *
 * This class is intentionally standalone and does not extend
 * WP_Object_Cache so it remains loadable even when core object-cache
 * class is not present (drop-in replacement scenario).
 */
class ObjectCacheWrapper {

	/**
	 * Wrapped original cache object.
	 *
	 * @var object
	 */
	private $wrapped;

	/**
	 * Profiler instance for recording calls.
	 *
	 * @var Profiler|null
	 */
	private $profiler;

	/**
	 * Constructor.
	 *
	 * @param object        $wrapped  Original WP_Object_Cache instance.
	 * @param Profiler|null $profiler Profiler orchestrator for logging.
	 */
	public function __construct( $wrapped, $profiler = null ) {
		$this->wrapped  = $wrapped;
		$this->profiler = $profiler;
	}

	/**
	 * Magic getter — proxy to inner object by reference.
	 *
	 * Returning by reference allows `&$wp_object_cache->cache` style mutation
	 * to affect the underlying instance when permitted.
	 *
	 * @param string $name Property name.
	 * @return mixed
	 */
	public function &__get( $name ) {
		if ( 'wrapped' === $name || 'profiler' === $name ) {
			$ref = &$this->$name;
			return $ref;
		}
		if ( is_object( $this->wrapped ) && ( isset( $this->wrapped->$name ) || property_exists( $this->wrapped, $name ) ) ) {
			$val = &$this->wrapped->$name;
			return $val;
		}
		// Fallback for dynamic properties stored on wrapper itself.
		if ( property_exists( $this, $name ) || isset( $this->$name ) ) {
			$val = &$this->$name;
			return $val;
		}
		static $null = null;
		return $null;
	}

	/**
	 * Magic setter — proxy to inner object.
	 *
	 * @param string $name  Property name.
	 * @param mixed  $value Property value.
	 */
	public function __set( $name, $value ) {
		if ( 'wrapped' === $name || 'profiler' === $name ) {
			$this->$name = $value;
			return;
		}
		if ( is_object( $this->wrapped ) ) {
			$this->wrapped->$name = $value;
		}
		$this->$name = $value;
	}

	/**
	 * Magic isset.
	 *
	 * @param string $name Property name.
	 * @return bool
	 */
	public function __isset( $name ) {
		if ( 'wrapped' === $name || 'profiler' === $name ) {
			return isset( $this->$name );
		}
		if ( is_object( $this->wrapped ) && isset( $this->wrapped->$name ) ) {
			return true;
		}
		return isset( $this->$name );
	}

	/**
	 * Magic unset.
	 *
	 * @param string $name Property name.
	 */
	public function __unset( $name ) {
		if ( is_object( $this->wrapped ) && isset( $this->wrapped->$name ) ) {
			unset( $this->wrapped->$name );
		}
		if ( isset( $this->$name ) ) {
			unset( $this->$name );
		}
	}

	/* Core object-cache methods explicitly forwarded */

	/**
	 * Get a cache entry.
	 *
	 * @param string    $key   Cache key.
	 * @param string    $group Cache group.
	 * @param bool      $force Force refresh.
	 * @param bool|null $found Set to true on hit, false on miss when passed by reference.
	 * @return mixed
	 */
	public function get( $key, $group = 'default', $force = false, &$found = null ) {
		$found  = null;
		$result = false;

		if ( is_object( $this->wrapped ) && method_exists( $this->wrapped, 'get' ) ) {
			$result = $this->wrapped->get( $key, $group, $force, $found );
		}

		// Hit detection: honor $found when supplied, else infer via !== false.
		$hit = false;
		if ( null !== $found ) {
			$hit = ( true === $found );
		} else {
			$hit = ( false !== $result );
		}

		$this->record( $key, $group, 'get', $hit );
		return $result;
	}

	/**
	 * Set a cache entry.
	 *
	 * @param string $key    Key.
	 * @param mixed  $data   Value.
	 * @param string $group  Group.
	 * @param int    $expire TTL seconds.
	 * @return bool
	 */
	public function set( $key, $data, $group = 'default', $expire = 0 ) {
		$this->record( $key, $group, 'set', null );
		if ( is_object( $this->wrapped ) && method_exists( $this->wrapped, 'set' ) ) {
			return $this->wrapped->set( $key, $data, $group, $expire );
		}
		return false;
	}

	/**
	 * Add a cache entry if it does not already exist.
	 *
	 * @param string $key    Key.
	 * @param mixed  $data   Value.
	 * @param string $group  Group.
	 * @param int    $expire TTL.
	 * @return bool
	 */
	public function add( $key, $data, $group = 'default', $expire = 0 ) {
		$this->record( $key, $group, 'add', null );
		if ( is_object( $this->wrapped ) && method_exists( $this->wrapped, 'add' ) ) {
			return $this->wrapped->add( $key, $data, $group, $expire );
		}
		return false;
	}

	/**
	 * Replace a cache entry.
	 *
	 * @param string $key    Key.
	 * @param mixed  $data   Value.
	 * @param string $group  Group.
	 * @param int    $expire TTL.
	 * @return bool
	 */
	public function replace( $key, $data, $group = 'default', $expire = 0 ) {
		$this->record( $key, $group, 'replace', null );
		if ( is_object( $this->wrapped ) && method_exists( $this->wrapped, 'replace' ) ) {
			return $this->wrapped->replace( $key, $data, $group, $expire );
		}
		return false;
	}

	/**
	 * Delete a cache entry.
	 *
	 * @param string $key   Key.
	 * @param string $group Group.
	 * @param bool   $force Whether to force delete.
	 * @return bool
	 */
	public function delete( $key, $group = 'default', $force = false ) {
		$this->record( $key, $group, 'delete', null );
		if ( ! is_object( $this->wrapped ) || ! method_exists( $this->wrapped, 'delete' ) ) {
			return false;
		}
		// Core's delete signature varies: some drop-ins take 3 args, core 2.
		try {
			$ref = new \ReflectionMethod( $this->wrapped, 'delete' );
			if ( $ref->getNumberOfParameters() >= 3 ) {
				return $this->wrapped->delete( $key, $group, $force );
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		return $this->wrapped->delete( $key, $group );
	}

	/**
	 * Increment a numeric value.
	 *
	 * @param string $key    Key.
	 * @param int    $offset Increment.
	 * @param string $group  Group.
	 * @return int|false
	 */
	public function incr( $key, $offset = 1, $group = 'default' ) {
		$this->record( $key, $group, 'incr', null );
		if ( is_object( $this->wrapped ) && method_exists( $this->wrapped, 'incr' ) ) {
			return $this->wrapped->incr( $key, $offset, $group );
		}
		return false;
	}

	/**
	 * Decrement a numeric value.
	 *
	 * @param string $key    Key.
	 * @param int    $offset Decrement.
	 * @param string $group  Group.
	 * @return int|false
	 */
	public function decr( $key, $offset = 1, $group = 'default' ) {
		$this->record( $key, $group, 'decr', null );
		if ( is_object( $this->wrapped ) && method_exists( $this->wrapped, 'decr' ) ) {
			return $this->wrapped->decr( $key, $offset, $group );
		}
		return false;
	}

	/**
	 * Flush the entire cache.
	 *
	 * @return bool
	 */
	public function flush() {
		$this->record( '', 'default', 'flush', null );
		if ( is_object( $this->wrapped ) && method_exists( $this->wrapped, 'flush' ) ) {
			return $this->wrapped->flush();
		}
		return false;
	}

	/**
	 * Flush a single group.
	 *
	 * @param string $group Group name.
	 * @return bool
	 */
	public function flush_group( $group ) {
		$this->record( '', $group, 'flush_group', null );
		if ( is_object( $this->wrapped ) && method_exists( $this->wrapped, 'flush_group' ) ) {
			return $this->wrapped->flush_group( $group );
		}
		return false;
	}

	/**
	 * Get multiple entries.
	 *
	 * @param array  $keys  Keys.
	 * @param string $group Group.
	 * @param bool   $force Force.
	 * @return array
	 */
	public function get_multiple( $keys, $group = 'default', $force = false ) {
		$result = array();
		if ( is_object( $this->wrapped ) && method_exists( $this->wrapped, 'get_multiple' ) ) {
			$result = $this->wrapped->get_multiple( $keys, $group, $force );
		}

		if ( is_array( $keys ) ) {
			foreach ( $keys as $k ) {
				$hit = false;
				if ( is_array( $result ) && array_key_exists( $k, $result ) ) {
					$hit = ( false !== $result[ $k ] );
					// If the value is null or false persisted as valid, core get_multiple may still return it;
					// treat presence as hit.
					if ( null === $result[ $k ] ) {
						$hit = true;
					}
				}
				$this->record( (string) $k, $group, 'get', $hit );
			}
		}

		return $result;
	}

	/**
	 * Set multiple entries.
	 *
	 * @param array  $data   Key => value map.
	 * @param string $group  Group.
	 * @param int    $expire TTL.
	 * @return array
	 */
	public function set_multiple( $data, $group = 'default', $expire = 0 ) {
		if ( is_array( $data ) ) {
			foreach ( $data as $k => $v ) {
				$this->record( (string) $k, $group, 'set', null );
				unset( $v );
			}
		}
		if ( is_object( $this->wrapped ) && method_exists( $this->wrapped, 'set_multiple' ) ) {
			return $this->wrapped->set_multiple( $data, $group, $expire );
		}
		return array();
	}

	/**
	 * Add multiple entries.
	 *
	 * @param array  $data   Key => value map.
	 * @param string $group  Group.
	 * @param int    $expire TTL.
	 * @return array
	 */
	public function add_multiple( $data, $group = 'default', $expire = 0 ) {
		if ( is_array( $data ) ) {
			foreach ( $data as $k => $v ) {
				$this->record( (string) $k, $group, 'add', null );
				unset( $v );
			}
		}
		if ( is_object( $this->wrapped ) && method_exists( $this->wrapped, 'add_multiple' ) ) {
			return $this->wrapped->add_multiple( $data, $group, $expire );
		}
		return array();
	}

	/**
	 * Delete multiple entries.
	 *
	 * @param array  $keys  Keys.
	 * @param string $group Group.
	 * @return array
	 */
	public function delete_multiple( $keys, $group = 'default' ) {
		if ( is_array( $keys ) ) {
			foreach ( $keys as $k ) {
				$this->record( (string) $k, $group, 'delete', null );
			}
		}
		if ( is_object( $this->wrapped ) && method_exists( $this->wrapped, 'delete_multiple' ) ) {
			return $this->wrapped->delete_multiple( $keys, $group );
		}
		return array();
	}

	/**
	 * Switch blog context for multisite.
	 *
	 * @param int $blog_id Blog ID.
	 */
	public function switch_to_blog( $blog_id ) {
		if ( is_object( $this->wrapped ) && method_exists( $this->wrapped, 'switch_to_blog' ) ) {
			$this->wrapped->switch_to_blog( $blog_id );
		}
	}

	/**
	 * Add global cache groups.
	 *
	 * @param array|string $groups Groups.
	 */
	public function add_global_groups( $groups ) {
		if ( is_object( $this->wrapped ) && method_exists( $this->wrapped, 'add_global_groups' ) ) {
			$this->wrapped->add_global_groups( $groups );
		}
	}

	/**
	 * Add non-persistent groups.
	 *
	 * @param array|string $groups Groups.
	 */
	public function add_non_persistent_groups( $groups ) {
		if ( is_object( $this->wrapped ) && method_exists( $this->wrapped, 'add_non_persistent_groups' ) ) {
			$this->wrapped->add_non_persistent_groups( $groups );
		}
	}

	/**
	 * Reset internal cache (non-persistent backend helper).
	 *
	 * @return bool
	 */
	public function reset() {
		if ( is_object( $this->wrapped ) && method_exists( $this->wrapped, 'reset' ) ) {
			return $this->wrapped->reset();
		}
		return false;
	}

	/**
	 * Close the cache connection.
	 *
	 * @return bool
	 */
	public function close() {
		if ( is_object( $this->wrapped ) && method_exists( $this->wrapped, 'close' ) ) {
			return $this->wrapped->close();
		}
		return true;
	}

	/**
	 * Unknown method proxy.
	 *
	 * @param string $method Method name.
	 * @param array  $args   Arguments.
	 * @return mixed|null
	 */
	public function __call( $method, $args ) {
		if ( is_object( $this->wrapped ) && method_exists( $this->wrapped, $method ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions
			$result = call_user_func_array( array( $this->wrapped, $method ), $args );

			// Best-effort logging for get-adjacent dynamic methods.
			if ( 'get' === $method && isset( $args[0] ) ) {
				$hit = ( false !== $result );
				$this->record( (string) $args[0], isset( $args[1] ) ? (string) $args[1] : 'default', 'get', $hit );
			} elseif ( in_array( $method, array( 'set', 'add', 'replace', 'delete', 'incr', 'decr' ), true ) && isset( $args[0] ) ) {
				$this->record( (string) $args[0], isset( $args[1] ) ? (string) $args[1] : 'default', $method, null );
			}

			return $result;
		}
		return null;
	}

	/**
	 * Record a cache operation to the profiler.
	 *
	 * @param string    $key   Cache key.
	 * @param string    $group Cache group.
	 * @param string    $op    Operation name.
	 * @param bool|null $hit   Hit status.
	 */
	private function record( $key, $group, $op, $hit ) {
		static $in_record = false;
		if ( $in_record ) {
			return;
		}
		$in_record = true;

		try {
			if ( null === $this->profiler ) {
				return;
			}
			if ( ! method_exists( $this->profiler, 'add_cache_call' ) ) {
				return;
			}

			// Resolve caller similar to Profiler::get_http_caller().
			$caller = $this->resolve_caller();

			$entry = array(
				'key'         => (string) $key,
				'group'       => (string) $group,
				'op'          => (string) $op,
				'hit'         => $hit,
				'caller'      => isset( $caller['caller'] ) ? $caller['caller'] : '',
				'attribution' => isset( $caller['attribution'] ) ? $caller['attribution'] : array(
					'type' => 'unknown',
					'slug' => '',
					'name' => '',
				),
				't'           => hrtime( true ),
			);

			// Profiler expects array entry; tolerate future signature variants.
			try {
				$this->profiler->add_cache_call( $entry );
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		} finally {
			$in_record = false;
		}
	}

	/**
	 * Resolve attribution of the cache call.
	 *
	 * Finds the first file outside the profiler stack and classifies it.
	 * Mirrors Profiler::get_http_caller() logic.
	 *
	 * @return array{caller: string, attribution: array}
	 */
	private function resolve_caller() {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
		$trace        = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 20 );
		$skip_subs    = array(
			'Profiler.php',
			'Instrumentor.php',
			'ObjectCacheWrapper.php',
			'class-wp-hook.php',
			'plugin.php',
		);
		$skip_classes = array(
			'Scrutoscope\\Profiler\\ObjectCacheWrapper',
			'Scrutoscope\\Profiler\\Profiler',
			'Scrutoscope\\Profiler\\Instrumentor',
			'WP_Hook',
		);

		$caller_parts = array();
		$source_file  = '';

		foreach ( $trace as $frame ) {
			$file  = isset( $frame['file'] ) ? $frame['file'] : '';
			$class = isset( $frame['class'] ) ? $frame['class'] : '';
			$func  = isset( $frame['function'] ) ? $frame['function'] : '';

			$should_skip = false;
			if ( '' !== $file ) {
				foreach ( $skip_subs as $sub ) {
					if ( false !== strpos( $file, $sub ) ) {
						$should_skip = true;
						break;
					}
				}
			}
			if ( $should_skip ) {
				continue;
			}
			if ( '' !== $class ) {
				foreach ( $skip_classes as $sc ) {
					if ( $class === $sc || 0 === strpos( $class, $sc ) ) {
						$should_skip = true;
						break;
					}
				}
			}
			if ( $should_skip ) {
				continue;
			}

			if ( '' === $source_file && '' !== $file ) {
				$source_file = $file;
			}

			if ( '' !== $func ) {
				$label = $func;
				if ( '' !== $class ) {
					$label = $class . '::' . $func;
				}
				$caller_parts[] = $label;
			}

			if ( count( $caller_parts ) >= 3 ) {
				break;
			}
		}

		$attribution = array(
			'type' => 'unknown',
			'slug' => '',
			'name' => '',
		);

		if ( '' !== $source_file && class_exists( '\\Scrutoscope\\Profiler\\Attribution' ) ) {
			try {
				$attribution = \Scrutoscope\Profiler\Attribution::classify( $source_file );
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}

		return array(
			'caller'      => implode( ' → ', $caller_parts ),
			'attribution' => $attribution,
		);
	}

	/**
	 * Get inner object for restore.
	 *
	 * @return object
	 */
	public function get_inner() {
		return $this->wrapped;
	}
}

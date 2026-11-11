<?php
/**
 * Secrets API visibility — profiler-lane signals only.
 *
 * Read-only view over the WordPress Secrets API (7.2 / feature plugin):
 * storage cost per secret, a capped lifecycle log, and a one-line keyring
 * label. Never collects values or fingerprints — ciphertext metadata only.
 *
 * Everything here is defensive: when the Secrets API is absent (no
 * wp_set_secret/wp_list_secrets) or unusable (present but no key
 * defined, WP 7.2 Beta 5+), the snapshot reports unavailable and the
 * lifecycle hook is never registered, so non-secret sites see nothing.
 *
 * @package Scrutoscope
 */

namespace Scrutoscope\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Secrets inventory + lifecycle collector.
 */
class Secrets {

	/**
	 * Option holding the capped lifecycle event list.
	 */
	const EVENTS_OPTION = 'scrutoscope_secret_events';

	/**
	 * Maximum lifecycle entries kept. Oldest entries are dropped first.
	 */
	const MAX_EVENTS = 50;

	/**
	 * Size above which a secret is flagged as "blob, not credential".
	 */
	const OVERSIZED_BYTES = 102400;

	/**
	 * Default-store option prefix for site-scope secrets.
	 */
	const SITE_PREFIX = '_wp_secret_';

	/**
	 * Default-store option prefix for network-scope secrets.
	 */
	const NETWORK_PREFIX = '_wp_network_secret_';

	/**
	 * Whether the Secrets API is present AND usable on this site.
	 *
	 * Presence alone is not enough: WP 7.2 Beta 5 removed the
	 * WP_SECRETS_KEY salt fallback, so on a site with no key defined the
	 * API functions exist but every call that needs the key fails, and
	 * core's own wp_is_secrets_api_available() returns false. Trust
	 * core's verdict when it exists; on older cores / feature-plugin
	 * versions without that function, fall back to the function-exists
	 * check (the salt fallback made the API usable there).
	 *
	 * @return bool
	 */
	public static function is_available() {
		if ( ! function_exists( 'wp_set_secret' ) || ! function_exists( 'wp_list_secrets' ) ) {
			return false;
		}
		if ( function_exists( 'wp_is_secrets_api_available' ) ) {
			return (bool) wp_is_secrets_api_available();
		}
		return true;
	}

	/**
	 * Point-in-time secrets snapshot for a profile's environment health.
	 *
	 * Per secret: name, namespace, ciphertext size in bytes, version slots.
	 * Values and fingerprints are never collected.
	 *
	 * @return array
	 */
	public static function get_snapshot() {
		if ( ! self::is_available() ) {
			return array( 'available' => false );
		}

		$listing = self::list_all();
		$keyring = self::get_keyring();

		if ( null !== $listing['error'] ) {
			// API present, but the backend failed closed — report it
			// explicitly instead of silently showing an empty inventory.
			return array(
				'available'      => true,
				'provider_error' => true,
				'error_code'     => $listing['error']['code'],
				'error_message'  => $listing['error']['message'],
				'count'          => 0,
				'total_bytes'    => 0,
				'secrets'        => array(),
				'keyring'        => $keyring,
			);
		}

		$sizes   = self::get_storage_sizes();
		$entries = array();

		foreach ( $listing['items'] as $item ) {
			$name = isset( $item['name'] ) ? (string) $item['name'] : '';
			if ( '' === $name ) {
				continue;
			}
			$slash     = strpos( $name, '/' );
			$namespace = false !== $slash ? substr( $name, 0, $slash ) : '';
			$size      = isset( $sizes[ $name ] ) ? (int) $sizes[ $name ] : null;

			$entries[] = array(
				'name'       => $name,
				'namespace'  => $namespace,
				'size_bytes' => $size,
				'versions'   => ! empty( $item['has_previous'] ) ? 2 : 1,
				'oversized'  => null !== $size && $size > self::OVERSIZED_BYTES,
			);
		}

		usort(
			$entries,
			function ( $a, $b ) {
				return strcmp( $a['name'], $b['name'] );
			}
		);

		$total_bytes = 0;
		foreach ( $entries as $entry ) {
			if ( null !== $entry['size_bytes'] ) {
				$total_bytes += $entry['size_bytes'];
			}
		}

		return array(
			'available'      => true,
			'provider_error' => false,
			'count'          => count( $entries ),
			'total_bytes'    => $total_bytes,
			'secrets'        => $entries,
			'keyring'        => self::get_keyring(),
		);
	}

	/**
	 * Convert a WordPress-local mysql datetime (profile captured_at) to a
	 * Unix timestamp.
	 *
	 * Profile captured_at values are written with current_time( 'mysql' ) —
	 * site-local time — while lifecycle events carry Unix timestamps, so the
	 * conversion has to go through the site timezone. get_gmt_from_date()
	 * does the offset math; the trailing ' UTC' anchors the parse so it never
	 * depends on PHP's default timezone.
	 *
	 * @param mixed $captured_at WordPress-local datetime string.
	 * @return int|false Unix timestamp, or false when unparseable.
	 */
	public static function captured_at_to_unix( $captured_at ) {
		if ( ! is_string( $captured_at ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?$/', $captured_at ) ) {
			return false;
		}
		if ( function_exists( 'get_gmt_from_date' ) ) {
			$captured_at = get_gmt_from_date( $captured_at );
		}
		$ts = strtotime( $captured_at . ' UTC' );
		return false === $ts ? false : $ts;
	}

	/**
	 * List site (+ network on multisite) secrets via the API.
	 *
	 * Picks only the fields the profiler lane needs. Fingerprints are
	 * deliberately dropped here so they can never reach storage or shares.
	 * A WP_Error from the provider (fail-closed backend) is surfaced as
	 * error info rather than swallowed into an empty list.
	 *
	 * @return array{items: array[], error: ?array{code: string, message: string}}
	 */
	private static function list_all() {
		$items = array();
		$error = null;

		$record_error = function ( $result ) use ( &$error ) {
			if ( null === $error && is_wp_error( $result ) ) {
				$error = array(
					'code'    => (string) $result->get_error_code(),
					'message' => (string) $result->get_error_message(),
				);
			}
		};

		$site = wp_list_secrets();
		$record_error( $site );
		if ( is_array( $site ) ) {
			foreach ( $site as $secret ) {
				if ( is_array( $secret ) && isset( $secret['name'] ) ) {
					$items[] = array(
						'name'         => (string) $secret['name'],
						'has_previous' => ! empty( $secret['has_previous'] ),
					);
				}
			}
		}

		if ( function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'wp_list_network_secrets' ) ) {
			$network = wp_list_network_secrets();
			$record_error( $network );
			if ( is_array( $network ) ) {
				foreach ( $network as $secret ) {
					if ( is_array( $secret ) && isset( $secret['name'] ) ) {
						$items[] = array(
							'name'         => 'network/' . (string) $secret['name'],
							'has_previous' => ! empty( $secret['has_previous'] ),
						);
					}
				}
			}
		}

		return array(
			'items' => $items,
			'error' => $error,
		);
	}

	/**
	 * Escape a literal string for use inside a SQL LIKE pattern.
	 *
	 * @param string $literal Literal text to match.
	 * @return string Pattern matching the literal, with % appended.
	 */
	private static function like_prefix( $literal ) {
		return str_replace(
			array( '\\', '_', '%' ),
			array( '\\\\', '\\_', '\\%' ),
			$literal
		) . '%';
	}

	/**
	 * Ciphertext storage sizes per secret name, in bytes.
	 *
	 * Single SQL per scope using LENGTH() on the raw option value — the row
	 * is never unserialized, so plaintext can never be touched here even in
	 * principle. With a custom store drop-in the options table holds no rows
	 * and sizes come back unknown (null).
	 *
	 * @return array<string,int> Secret name => bytes.
	 */
	private static function get_storage_sizes() {
		$sizes = array();

		if ( ! isset( $GLOBALS['wpdb'] ) || ! is_object( $GLOBALS['wpdb'] ) ) {
			return $sizes;
		}
		$wpdb = $GLOBALS['wpdb'];

		if ( isset( $wpdb->options ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- ciphertext metadata for the profiler; uncacheable by design.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT option_name, LENGTH(option_value) AS size_bytes FROM {$wpdb->options} WHERE option_name LIKE %s ESCAPE '\\\\'",
					self::like_prefix( self::SITE_PREFIX )
				),
				ARRAY_A
			);
			if ( is_array( $rows ) ) {
				foreach ( $rows as $row ) {
					$name = substr( (string) $row['option_name'], strlen( self::SITE_PREFIX ) );
					if ( '' !== $name ) {
						$sizes[ $name ] = (int) $row['size_bytes'];
					}
				}
			}
		}

		if ( function_exists( 'is_multisite' ) && is_multisite() && isset( $wpdb->sitemeta ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- ciphertext metadata for the profiler; uncacheable by design.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT meta_key, LENGTH(meta_value) AS size_bytes FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s ESCAPE '\\\\'",
					self::like_prefix( self::NETWORK_PREFIX )
				),
				ARRAY_A
			);
			if ( is_array( $rows ) ) {
				foreach ( $rows as $row ) {
					$name = substr( (string) $row['meta_key'], strlen( self::NETWORK_PREFIX ) );
					if ( '' !== $name ) {
						$sizes[ 'network/' . $name ] = (int) $row['size_bytes'];
					}
				}
			}
		}

		return $sizes;
	}

	/**
	 * One-line keyring label: default vs secrets.php drop-in.
	 *
	 * @return array{type: string, label: string, fail_closed?: string}
	 */
	public static function get_keyring() {
		$dropin = function_exists( 'wp_using_secrets_dropin' ) && wp_using_secrets_dropin();

		if ( ! $dropin ) {
			return array(
				'type'  => 'default',
				'label' => __( 'Default — local options store, local keyring', 'scrutoscope' ),
			);
		}

		$components = array();
		foreach ( array(
			'wp_secrets_provider' => 'provider',
			'wp_secrets_keyring'  => 'keyring',
			'wp_secrets_store'    => 'store',
		) as $global => $role ) {
			if ( isset( $GLOBALS[ $global ] ) && is_object( $GLOBALS[ $global ] ) ) {
				$components[] = $role . ' ' . get_class( $GLOBALS[ $global ] );
			}
		}

		$label = __( 'Custom drop-in (wp-content/secrets.php)', 'scrutoscope' );
		if ( ! empty( $components ) ) {
			$label .= ': ' . implode( ', ', $components );
		}

		return array(
			'type'        => 'dropin',
			'label'       => $label,
			'fail_closed' => __( 'External backends fail closed: if the store or key backend is unreachable, reads and writes return an error instead of falling back to local storage.', 'scrutoscope' ),
		);
	}

	/**
	 * Handle the wp_secret_changed action.
	 *
	 * Registered with 4 accepted args, so the old/new fingerprint arguments
	 * never reach us. Only name, action, actor, timestamp are stored.
	 *
	 * @param string $name      Secret name.
	 * @param string $action    One of created, updated, deleted, imported, retired.
	 * @param int    $actor_id  Current user ID, or 0.
	 * @param int    $timestamp Unix timestamp of the change.
	 */
	public static function on_secret_changed( $name, $action, $actor_id, $timestamp ) {
		self::record_change( $name, $action, $actor_id, $timestamp );
	}

	/**
	 * Append a lifecycle event, keeping the list capped at MAX_EVENTS.
	 *
	 * @param string $name      Secret name.
	 * @param string $action    Change action.
	 * @param int    $actor_id  Actor user ID, or 0.
	 * @param int    $timestamp Unix timestamp.
	 */
	public static function record_change( $name, $action, $actor_id, $timestamp ) {
		$events = get_option( self::EVENTS_OPTION, array() );
		if ( ! is_array( $events ) ) {
			$events = array();
		}

		$events[] = array(
			'ts'       => (int) $timestamp,
			'name'     => substr( (string) $name, 0, 200 ),
			'action'   => substr( (string) $action, 0, 20 ),
			'actor_id' => (int) $actor_id,
		);

		if ( count( $events ) > self::MAX_EVENTS ) {
			$events = array_slice( $events, -self::MAX_EVENTS );
		}

		update_option( self::EVENTS_OPTION, $events, false );
	}

	/**
	 * Most recent lifecycle events, newest first.
	 *
	 * @param int $limit Maximum events to return.
	 * @return array[]
	 */
	public static function get_recent_changes( $limit = 5 ) {
		$events = get_option( self::EVENTS_OPTION, array() );
		if ( ! is_array( $events ) ) {
			return array();
		}

		$events = array_slice( $events, - (int) $limit );

		usort(
			$events,
			function ( $a, $b ) {
				return (int) $b['ts'] - (int) $a['ts'];
			}
		);

		return array_values( $events );
	}

	/**
	 * Lifecycle events inside a capture window, oldest first.
	 *
	 * Used by compare to correlate secret changes with profile windows.
	 *
	 * @param int $from_ts Window start (exclusive).
	 * @param int $to_ts   Window end (inclusive).
	 * @return array[]
	 */
	public static function get_changes_between( $from_ts, $to_ts ) {
		$from_ts = (int) $from_ts;
		$to_ts   = (int) $to_ts;
		if ( $from_ts > $to_ts ) {
			$tmp     = $from_ts;
			$from_ts = $to_ts;
			$to_ts   = $tmp;
		}

		$events = get_option( self::EVENTS_OPTION, array() );
		if ( ! is_array( $events ) ) {
			return array();
		}

		$matched = array();
		foreach ( $events as $event ) {
			if ( ! is_array( $event ) || ! isset( $event['ts'] ) ) {
				continue;
			}
			$ts = (int) $event['ts'];
			if ( $ts > $from_ts && $ts <= $to_ts ) {
				$matched[] = $event;
			}
		}

		usort(
			$matched,
			function ( $a, $b ) {
				return (int) $a['ts'] - (int) $b['ts'];
			}
		);

		return array_values( $matched );
	}
}

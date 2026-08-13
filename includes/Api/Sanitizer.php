<?php
/**
 * Hard sanitization for all API and report output.
 *
 * Strips filesystem paths, credentials, IPs, auth keys/salts,
 * and user PII from any data before it leaves the plugin.
 * This is a safety-by-construction layer — it runs regardless
 * of user checkbox settings.
 *
 * @package Scrutoscope
 */

namespace Scrutoscope\Api;

defined( 'ABSPATH' ) || exit;

use Scrutoscope\Profiler\QueryReducer;
use Scrutoscope\Profiler\Storage;

/**
 * Recursively sanitize data structures for external output.
 */
class Sanitizer {

	/**
	 * Patterns that are always scrubbed from string values.
	 *
	 * Each entry is a regex => replacement pair.
	 *
	 * @var array
	 */
	private static $patterns = array();

	/**
	 * Sensitive constant names that must never leak.
	 *
	 * Only actual secrets — not config values like DB_NAME/DB_HOST
	 * which can cause false positives when they contain common words.
	 *
	 * @var string[]
	 */
	private static $redacted_constants = array(
		'DB_PASSWORD',
		'AUTH_KEY',
		'SECURE_AUTH_KEY',
		'LOGGED_IN_KEY',
		'NONCE_KEY',
		'AUTH_SALT',
		'SECURE_AUTH_SALT',
		'LOGGED_IN_SALT',
		'NONCE_SALT',
	);

	/**
	 * Build regex patterns from the current WordPress environment.
	 *
	 * Called once per request, then cached in the static property.
	 */
	private static function compile_patterns() {
		if ( ! empty( self::$patterns ) ) {
			return;
		}

		$paths = array_filter(
			array_unique(
				array(
					defined( 'ABSPATH' ) ? ABSPATH : '',
					defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : '',
					defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : '',
					defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : '',
					function_exists( 'get_template_directory' ) ? get_template_directory() : '',
					function_exists( 'get_stylesheet_directory' ) ? get_stylesheet_directory() : '',
					wp_upload_dir()['basedir'] ?? '',
				)
			)
		);

		// Sort longest first so longer paths match before shorter prefixes.
		usort(
			$paths,
			function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);

		foreach ( $paths as $path ) {
			if ( '' !== $path ) {
				self::$patterns[ '#' . preg_quote( $path, '#' ) . '[^\s"\']*#' ] = '[path]';
			}
		}

		// IPv4 addresses.
		self::$patterns['#\b\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}\b#'] = '[ip]';

		// Email addresses.
		self::$patterns['#[a-zA-Z0-9._%+\-]+@[a-zA-Z0-9.\-]+\.[a-zA-Z]{2,}#'] = '[email]';
	}

	/**
	 * Sanitize a value for external output.
	 *
	 * Recursively walks arrays and objects. Strings are scrubbed
	 * against compiled patterns. Other scalar types pass through.
	 *
	 * @param mixed $data  The data to sanitize.
	 * @return mixed  Sanitized data.
	 */
	public static function sanitize( $data ) {
		self::compile_patterns();

		if ( is_string( $data ) ) {
			return self::scrub_string( $data );
		}

		if ( is_array( $data ) ) {
			$clean = array();
			foreach ( $data as $key => $value ) {
				// Defense-in-depth: reduce any "sql" string to verb + table on
				// every output path (write-time reduction has regressed twice),
				// so a residual full query can never leak through a share/export.
				if ( 'sql' === $key && is_string( $value ) ) {
					$clean[ $key ] = QueryReducer::reduce( $value );
				} elseif ( 'http_calls' === $key && is_array( $value ) ) {
					// Outbound URLs embed secret tokens in their PATH; reduce to
					// scheme+host on every output path — same defense-in-depth as
					// SQL, since a write-time reduction can regress or predate a
					// stored profile.
					// Preserve 'provider' (AI tag) verbatim — it's a short
					// controlled vocab string and must not be scrubbed as a secret.
					$sanitized = array();
					foreach ( $value as $idx => $call ) {
						if ( ! is_array( $call ) ) {
							$sanitized[ $idx ] = self::sanitize( $call );
							continue;
						}
						$provider          = isset( $call['provider'] ) ? $call['provider'] : null;
						$sanitized[ $idx ] = self::sanitize( $call );
						if ( null !== $provider ) {
							$sanitized[ $idx ]['provider'] = $provider;
						}
					}
					$clean[ $key ] = self::reduce_http_call_urls( $sanitized );
				} elseif ( 'http_red_list' === $key && is_array( $value ) ) {
					$clean[ $key ] = self::sanitize_red_list( self::sanitize( $value ) );
				} elseif ( 'cache_calls' === $key || 'option_writes' === $key ) {
					// MUST #2 v1.6: cache hit/miss attribution + option write-trace.
					// Keys are operation + caller + attribution only — no values per
					// Constitution hard never-collect (file contents / option values).
					// Preserve structure but run through generic sanitizer to strip
					// filesystem paths that may appear in caller/backtrace fields.
					$clean[ $key ] = self::sanitize( $value );
				} elseif ( 'ability_calls' === $key && is_array( $value ) ) {
					// Ability names are controlled vocab — don't scrub.
					$clean[ $key ] = $value;
				} else {
					$clean[ $key ] = self::sanitize( $value );
				}
			}
			return $clean;
		}

		if ( is_object( $data ) ) {
			$clone = clone $data;
			foreach ( get_object_vars( $clone ) as $prop => $value ) {
				$clone->$prop = self::sanitize( $value );
			}
			return $clone;
		}

		return $data;
	}

	/**
	 * Reduce each outbound HTTP call's URL to scheme + host.
	 *
	 * @param array $calls Already-scrubbed http_calls entries.
	 * @return array
	 */
	private static function reduce_http_call_urls( $calls ) {
		if ( ! is_array( $calls ) ) {
			return $calls;
		}
		foreach ( $calls as $i => $call ) {
			if ( is_array( $call ) && isset( $call['url'] ) && is_string( $call['url'] ) ) {
				$calls[ $i ]['url'] = Storage::strip_url_to_host( $call['url'] );
			}
			// MUST #2/#3 v1.6: drop internal host/path helpers — url (host-only) is the output.
			foreach ( array( 'url_host', 'url_path', 'host', 'path' ) as $k ) {
				if ( isset( $calls[ $i ][ $k ] ) ) {
					unset( $calls[ $i ][ $k ] );
				}
			}
		}
		return $calls;
	}

	/**
	 * Sanitize http_red_list for output — strip secret path data.
	 *
	 * Retry_groups/failure_groups may contain 'path' and nested calls with url.
	 * Host-only url reduction remains per D46; path replaced with [redacted-path]
	 * placeholder to indicate grouping used path without leaking secret tokens
	 * (e.g. Slack webhook /services/T...).
	 *
	 * @param array $red_list Red-list array.
	 * @return array
	 */
	private static function sanitize_red_list( $red_list ) {
		if ( ! is_array( $red_list ) ) {
			return $red_list;
		}
		if ( ! empty( $red_list['retry_groups'] ) && is_array( $red_list['retry_groups'] ) ) {
			foreach ( $red_list['retry_groups'] as $ri => $rg ) {
				if ( isset( $red_list['retry_groups'][ $ri ]['path'] ) ) {
					$red_list['retry_groups'][ $ri ]['path'] = '[redacted-path]';
				}
				if ( ! empty( $rg['calls'] ) && is_array( $rg['calls'] ) ) {
					$red_list['retry_groups'][ $ri ]['calls'] = self::reduce_http_call_urls( $rg['calls'] );
				}
			}
		}
		if ( ! empty( $red_list['failure_groups'] ) && is_array( $red_list['failure_groups'] ) ) {
			foreach ( $red_list['failure_groups'] as $fi => $fg ) {
				if ( ! empty( $fg['calls'] ) && is_array( $fg['calls'] ) ) {
					$red_list['failure_groups'][ $fi ]['calls'] = self::reduce_http_call_urls( $fg['calls'] );
				}
			}
		}
		return $red_list;
	}

	/**
	 * Scrub a single string value.
	 *
	 * @param string $str  Input string.
	 * @return string  Scrubbed string.
	 */
	private static function scrub_string( $str ) {
		// Replace known sensitive constant values.
		// Skip very short values — they cause false positives (e.g. DB_PASSWORD
		// = "wp" in lab/docker would redact every "/wp-admin/" to
		// "/[redacted]-admin/").
		foreach ( self::$redacted_constants as $const ) {
			if ( defined( $const ) && '' !== constant( $const ) ) {
				$value = constant( $const );
				if ( strlen( $value ) < 6 ) {
					continue;
				}
				$str = str_replace( $value, '[redacted]', $str );
			}
		}

		// Apply regex patterns.
		foreach ( self::$patterns as $pattern => $replacement ) {
			$str = preg_replace( $pattern, $replacement, $str );
		}

		return $str;
	}

	/**
	 * Reduce a SQL query to verb + table name(s) only.
	 *
	 * Defense-in-depth on the API read path. The write path
	 * (Profiler::sanitize_query) already reduces at capture time,
	 * but this ensures no query structure leaks even from old data
	 * or direct DB access.
	 *
	 * Delegates to the shared QueryReducer tokenizer which handles
	 * both already-reduced and unreduced input correctly.
	 *
	 * @see QueryReducer::reduce()
	 *
	 * @param string $sql Raw or pre-reduced SQL string.
	 * @return string Reduced "VERB table[, table2]" string.
	 */
	public static function sanitize_sql( $sql ) {
		return QueryReducer::reduce( $sql );
	}
}

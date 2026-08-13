<?php
/**
 * HTTP red-list detector for retry storms and failure clusters.
 *
 * Flags outbound HTTP patterns that suggest timeouts / 5xx / retry loops:
 * - 3x same host+path in one profile (retry storm).
 * - 2+ failures to same host (status 0, >=400, or is_error).
 *
 * @package Scrutoscope
 */

namespace Scrutoscope\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Shared helper for HTTP health flags.
 */
class HttpRedList {

	/**
	 * Detect red-list groups from a set of HTTP calls.
	 *
	 * Expects normalized calls from Profiler::build_http_calls() plus the
	 * richer url_host / url_path keys when available. Falls back to parsing
	 * the original url when host/path are missing (e.g. legacy rows).
	 *
	 * @param array $http_calls List of HTTP call arrays.
	 * @return array{
	 *     retry_groups: array<int,array{host:string,path:string,count:int,calls:array}>,
	 *     failure_groups: array<int,array{host:string,failure_count:int,status_codes:array,calls:array}>,
	 *     is_red_list: bool,
	 *     retry_count: int,
	 *     failure_host_count: int
	 * }
	 */
	public static function detect( $http_calls ) {
		$by_host_path = array();
		$by_host_fail = array();

		if ( ! is_array( $http_calls ) ) {
			$http_calls = array();
		}

		foreach ( $http_calls as $c ) {
			if ( ! is_array( $c ) ) {
				continue;
			}

			$url = isset( $c['url'] ) ? $c['url'] : '';

			// Prefer explicit host/path added in 1.6, then older 'host'/'path', then parse.
			$host = '';
			$path = '';
			if ( isset( $c['url_host'] ) && '' !== $c['url_host'] ) {
				$host = $c['url_host'];
			} elseif ( isset( $c['host'] ) && '' !== $c['host'] ) {
				$host = $c['host'];
			}
			if ( isset( $c['url_path'] ) && '' !== $c['url_path'] ) {
				$path = $c['url_path'];
			} elseif ( isset( $c['path'] ) && '' !== $c['path'] ) {
				$path = $c['path'];
			}

			if ( '' === $host ) {
				if ( function_exists( 'wp_parse_url' ) ) {
					$parts = \wp_parse_url( $url );
				} else {
					// Fallback for non-WP contexts (unit tests).
					// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
					$parts = \parse_url( $url );
				}
				if ( is_array( $parts ) ) {
					$host = isset( $parts['host'] ) ? $parts['host'] : '';
					if ( '' === $path ) {
						$path = isset( $parts['path'] ) ? $parts['path'] : '/';
					}
				} else {
					// Bare host fallback.
					$host = $url;
					if ( '' === $path ) {
						$path = '/';
					}
				}
			}

			if ( '' === $host ) {
				continue;
			}

			if ( '' === $path ) {
				$path = '/';
			}

			$key = $host . '|' . $path;
			if ( ! isset( $by_host_path[ $key ] ) ) {
				$by_host_path[ $key ] = array(
					'host'  => $host,
					'path'  => $path,
					'count' => 0,
					'calls' => array(),
				);
			}
			$by_host_path[ $key ]['count']++;
			$by_host_path[ $key ]['calls'][] = $c;

			// Failure detection: status 0, >=400, or is_error true.
			$is_error = ! empty( $c['is_error'] );
			$status   = isset( $c['status'] ) ? (int) $c['status'] : 0;
			$is_fail  = $is_error || 0 === $status || $status >= 400;

			if ( $is_fail ) {
				if ( ! isset( $by_host_fail[ $host ] ) ) {
					$by_host_fail[ $host ] = array(
						'host'          => $host,
						'failure_count' => 0,
						'status_codes'  => array(),
						'calls'         => array(),
					);
				}
				$by_host_fail[ $host ]['failure_count']++;
				$by_host_fail[ $host ]['status_codes'][] = $status;
				$by_host_fail[ $host ]['calls'][]         = $c;
			}
		}

		$retry_groups = array();
		foreach ( $by_host_path as $g ) {
			if ( $g['count'] >= 3 ) {
				$retry_groups[] = $g;
			}
		}

		$failure_groups = array();
		foreach ( $by_host_fail as $g ) {
			if ( $g['failure_count'] >= 2 ) {
				// De-duplicate status codes for display brevity but keep count accurate.
				$g['status_codes'] = array_values( array_unique( $g['status_codes'] ) );
				$failure_groups[]  = $g;
			}
		}

		// Sort retry groups by count desc for stable UI.
		usort(
			$retry_groups,
			function ( $a, $b ) {
				return $b['count'] <=> $a['count'];
			}
		);
		usort(
			$failure_groups,
			function ( $a, $b ) {
				return $b['failure_count'] <=> $a['failure_count'];
			}
		);

		return array(
			'retry_groups'       => $retry_groups,
			'failure_groups'     => $failure_groups,
			'is_red_list'        => ! empty( $retry_groups ) || ! empty( $failure_groups ),
			'retry_count'        => count( $retry_groups ),
			'failure_host_count' => count( $failure_groups ),
		);
	}
}

<?php
/**
 * WP-CLI commands for Scrutoscope.
 *
 * @package Scrutoscope
 */

namespace Scrutoscope\Cli;

defined( 'ABSPATH' ) || exit;

use Scrutoscope\Profiler\Storage;
use Scrutoscope\Util\Environment;
use Scrutoscope\Profiler\StorageRouteAggregates;
use Scrutoscope\Profiler\Session;
use Scrutoscope\Api\Sanitizer;
use WP_CLI;
use WP_CLI\Utils;

/**
 * WordPress Performance Profiler — inspect and manage profiling data.
 *
 * ## EXAMPLES
 *
 *     # List recent profiles
 *     wp scrutoscope list
 *
 *     # Show pinned profiles for a specific route
 *     wp scrutoscope list --route="GET:/wp-admin/index.php" --pinned
 *
 *     # View profile detail
 *     wp scrutoscope show 42
 *
 *     # Export a profile as JSON
 *     wp scrutoscope export 42 --file=profile-42.json
 *
 *     # Check profiler status
 *     wp scrutoscope status
 */
class Commands {

	/**
	 * List saved profiles with robust filters (route/route-class, role, duration, date, pinned, search, tag).
	 *
	 * ## OPTIONS
	 *
	 * [--route=<route_key>]
	 * : Filter by route key (e.g. "GET:/wp-admin/index.php").
	 *
	 * [--route-class=<class>]
	 * : Filter by route class (e.g. woocommerce-cart, wp-admin).
	 *
	 * [--role=<role>]
	 * : Filter by user role (logged-in role name or anonymous).
	 *
	 * [--min-duration-ms=<ms>]
	 * : Minimum duration in milliseconds.
	 *
	 * [--max-duration-ms=<ms>]
	 * : Maximum duration in milliseconds.
	 *
	 * [--after=<date>]
	 * : Filter after date (Y-m-d or Y-m-d H:i:s). Alias for --date-from.
	 *
	 * [--before=<date>]
	 * : Filter before date. Alias for --date-to.
	 *
	 * [--date-from=<date>]
	 * : Filter from date (Y-m-d).
	 *
	 * [--date-to=<date>]
	 * : Filter to date (Y-m-d).
	 *
	 * [--search=<text>]
	 * : Free-text search across route key, URL, note, tags.
	 *
	 * [--tag=<tag>]
	 * : Filter by tag (partial match).
	 *
	 * [--pinned]
	 * : Show only pinned profiles.
	 *
	 * [--limit=<number>]
	 * : Maximum rows to return.
	 * ---
	 * default: 20
	 * ---
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp scrutoscope list --limit=10
	 *     wp scrutoscope list --route="POST:/wp-admin/admin-ajax.php" --format=json
	 *     wp scrutoscope list --route-class=woocommerce-cart --min-duration-ms=400
	 *     wp scrutoscope list --role=administrator --pinned
	 *     wp scrutoscope list --search=cart --tag=slow
	 *
	 * @subcommand list
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 */
	public function list_( $args, $assoc_args ) {
		$search_args = array(
			'limit' => (int) Utils\get_flag_value( $assoc_args, 'limit', 20 ),
		);

		$route = Utils\get_flag_value( $assoc_args, 'route', '' );
		if ( $route ) {
			$search_args['route_key'] = $route;
		}

		$route_class = Utils\get_flag_value( $assoc_args, 'route-class', '' );
		if ( $route_class ) {
			$search_args['route_class'] = $route_class;
		}

		$role = Utils\get_flag_value( $assoc_args, 'role', '' );
		if ( $role ) {
			$search_args['role'] = $role;
		}

		$min_ms = Utils\get_flag_value( $assoc_args, 'min-duration-ms', '' );
		if ( '' !== $min_ms && null !== $min_ms ) {
			$search_args['min_duration_ms'] = $min_ms;
		}
		$max_ms = Utils\get_flag_value( $assoc_args, 'max-duration-ms', '' );
		if ( '' !== $max_ms && null !== $max_ms ) {
			$search_args['max_duration_ms'] = $max_ms;
		}

		$after = Utils\get_flag_value( $assoc_args, 'after', '' );
		if ( $after ) {
			$search_args['after'] = $after;
		}
		$before = Utils\get_flag_value( $assoc_args, 'before', '' );
		if ( $before ) {
			$search_args['before'] = $before;
		}
		$date_from = Utils\get_flag_value( $assoc_args, 'date-from', '' );
		if ( $date_from ) {
			$search_args['date_from'] = $date_from;
		}
		$date_to = Utils\get_flag_value( $assoc_args, 'date-to', '' );
		if ( $date_to ) {
			$search_args['date_to'] = $date_to;
		}

		$search = Utils\get_flag_value( $assoc_args, 'search', '' );
		if ( $search ) {
			$search_args['search'] = $search;
		}
		$tag = Utils\get_flag_value( $assoc_args, 'tag', '' );
		if ( $tag ) {
			$search_args['tag'] = $tag;
		}

		if ( Utils\get_flag_value( $assoc_args, 'pinned', false ) ) {
			$search_args['pinned_only'] = true;
		}

		$profiles = Storage::search_profiles( $search_args );

		if ( empty( $profiles ) ) {
			WP_CLI::log( 'No profiles found.' );
			return;
		}

		$rows = array();
		foreach ( $profiles as $p ) {
			$duration_ms = round( $p['duration_ns'] / 1e6, 1 );
			$rows[]      = array(
				'ID'       => $p['id'],
				'Route'    => $p['route_key'] ? $p['route_key'] : $p['route_class'],
				'Method'   => $p['request_method'],
				'Duration' => $duration_ms . ' ms',
				'Captured' => $p['captured_at'],
				'Pinned'   => $p['is_pinned'] ? '📌' : '',
			);
		}

		$format = Utils\get_flag_value( $assoc_args, 'format', 'table' );
		Utils\format_items( $format, $rows, array( 'ID', 'Route', 'Method', 'Duration', 'Captured', 'Pinned' ) );
	}

	/**
	 * Display full detail for a single profile.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Profile ID.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp scrutoscope show 42
	 *     wp scrutoscope show 42 --format=json
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 */
	public function show( $args, $assoc_args ) {
		$id      = (int) $args[0];
		$profile = Storage::get_profile( $id );

		if ( ! $profile ) {
			WP_CLI::error( "Profile {$id} not found." );
		}

		$format = Utils\get_flag_value( $assoc_args, 'format', 'table' );

		if ( 'json' === $format ) {
			WP_CLI::log( wp_json_encode( $profile, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}

		$data    = $profile['profile_data'];
		$summary = isset( $data['summary'] ) ? $data['summary'] : array();

		// Header.
		WP_CLI::log( '' );
		WP_CLI::log( WP_CLI::colorize( '%BProfile #' . $id . '%n' ) );
		WP_CLI::log( str_repeat( '─', 60 ) );

		// Summary.
		$summary_rows = array(
			array(
				'Key'   => 'URL',
				'Value' => $profile['request_url'],
			),
			array(
				'Key'   => 'Method',
				'Value' => $profile['request_method'],
			),
			array(
				'Key'   => 'Route',
				'Value' => $profile['route_key'] ? $profile['route_key'] : $profile['route_class'],
			),
			array(
				'Key'   => 'Duration',
				'Value' => round( isset( $summary['duration_ms'] ) ? $summary['duration_ms'] : 0, 1 ) . ' ms',
			),
			array(
				'Key'   => 'Peak Memory',
				'Value' => self::format_bytes( isset( $summary['memory_peak'] ) ? $summary['memory_peak'] : 0 ),
			),
			array(
				'Key'   => 'DB Queries',
				'Value' => isset( $summary['query_count'] ) ? $summary['query_count'] : 'n/a',
			),
			array(
				'Key'   => 'HTTP Calls',
				'Value' => isset( $summary['http_call_count'] ) ? $summary['http_call_count'] : 0,
			),
			array(
				'Key'   => 'Callbacks',
				'Value' => isset( $summary['callback_count'] ) ? $summary['callback_count'] : 0,
			),
			array(
				'Key'   => 'Sources',
				'Value' => isset( $summary['source_count'] ) ? $summary['source_count'] : 0,
			),
			array(
				'Key'   => 'Role',
				'Value' => $profile['user_role'],
			),
			array(
				'Key'   => 'Captured',
				'Value' => $profile['captured_at'],
			),
			array(
				'Key'   => 'Pinned',
				'Value' => $profile['is_pinned'] ? 'Yes' : 'No',
			),
		);

		if ( ! empty( $profile['note'] ) ) {
			$summary_rows[] = array(
				'Key'   => 'Note',
				'Value' => $profile['note'],
			);
		}
		if ( ! empty( $profile['tags'] ) ) {
			$summary_rows[] = array(
				'Key'   => 'Tags',
				'Value' => $profile['tags'],
			);
		}

		Utils\format_items( 'table', $summary_rows, array( 'Key', 'Value' ) );

		// Sources breakdown.
		$sources = isset( $data['sources'] ) ? $data['sources'] : array();
		if ( ! empty( $sources ) ) {
			WP_CLI::log( '' );
			WP_CLI::log( WP_CLI::colorize( '%BSources%n' ) );

			// Compute total exclusive time for weight percentages.
			$total_excl_ns = 0;
			foreach ( $sources as $s ) {
				$total_excl_ns += isset( $s['exclusive_ns'] ) ? $s['exclusive_ns'] : 0;
			}

			$source_rows = array();
			foreach ( $sources as $s ) {
				$excl_ns = isset( $s['exclusive_ns'] ) ? $s['exclusive_ns'] : 0;
				$excl_ms = round( $excl_ns / 1e6, 2 );
				$weight  = $total_excl_ns > 0 ? round( ( $excl_ns / $total_excl_ns ) * 100, 1 ) : 0;

				$source_rows[] = array(
					'Source' => isset( $s['name'] ) ? $s['name'] : '(unknown)',
					'Type'   => isset( $s['type'] ) ? $s['type'] : '',
					'Excl.'  => $excl_ms . ' ms',
					'Weight' => $weight . '%',
					'Calls'  => isset( $s['call_count'] ) ? $s['call_count'] : '',
				);
			}

			Utils\format_items( 'table', $source_rows, array( 'Source', 'Type', 'Excl.', 'Weight', 'Calls' ) );
		}
	}

	/**
	 * Delete a profile.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Profile ID to delete.
	 *
	 * [--yes]
	 * : Skip confirmation prompt.
	 *
	 * ## EXAMPLES
	 *
	 *     wp scrutoscope delete 42
	 *     wp scrutoscope delete 42 --yes
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 */
	public function delete( $args, $assoc_args ) {
		$id = (int) $args[0];

		$profile = Storage::get_profile( $id );
		if ( ! $profile ) {
			WP_CLI::error( "Profile {$id} not found." );
		}

		WP_CLI::confirm(
			sprintf(
				'Delete profile #%d (%s %s, %s ms)?',
				$id,
				$profile['request_method'],
				$profile['request_url'],
				round( isset( $profile['profile_data']['summary']['duration_ms'] ) ? $profile['profile_data']['summary']['duration_ms'] : 0, 1 )
			),
			$assoc_args
		);

		$deleted = Storage::delete_profile( $id );

		if ( $deleted ) {
			WP_CLI::success( "Deleted profile #{$id}." );
		} else {
			WP_CLI::error( "Failed to delete profile #{$id}." );
		}
	}

	/**
	 * Export a profile as JSON.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Profile ID to export.
	 *
	 * [--file=<path>]
	 * : Write to a file instead of stdout.
	 *
	 * ## EXAMPLES
	 *
	 *     wp scrutoscope export 42
	 *     wp scrutoscope export 42 --file=profile-42.json
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 */
	public function export( $args, $assoc_args ) {
		$id      = (int) $args[0];
		$profile = Storage::get_profile( $id );

		if ( ! $profile ) {
			WP_CLI::error( "Profile {$id} not found." );
		}

		// An export is the artifact people attach to public bug reports, so it
		// must run the same read-time hard sanitization (D26) as the share/REST
		// paths — including the free-text note/tags columns.
		if ( isset( $profile['profile_data'] ) ) {
			$profile['profile_data'] = Sanitizer::sanitize( $profile['profile_data'] );
		}
		foreach ( array( 'note', 'tags', 'request_url' ) as $field ) {
			if ( isset( $profile[ $field ] ) ) {
				$profile[ $field ] = Sanitizer::sanitize( $profile[ $field ] );
			}
		}

		$json = wp_json_encode( $profile, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		$file = Utils\get_flag_value( $assoc_args, 'file', '' );

		if ( $file ) {
			// Resolve relative paths to the plugin's uploads subdirectory.
			if ( ! path_is_absolute( $file ) ) {
				$upload_dir = wp_upload_dir();
				$export_dir = trailingslashit( $upload_dir['basedir'] ) . 'scrutoscope';
				wp_mkdir_p( $export_dir );
				$file = trailingslashit( $export_dir ) . basename( $file );
			} else {
				// Absolute paths must fall within uploads/scrutoscope/.
				$upload_dir = wp_upload_dir();
				$export_dir = trailingslashit( $upload_dir['basedir'] ) . 'scrutoscope';
				wp_mkdir_p( $export_dir );
				$real_base = realpath( $export_dir );
				$real_file = realpath( dirname( $file ) );
				if ( false === $real_base || false === $real_file || 0 !== strpos( $real_file, $real_base ) ) {
					WP_CLI::error( 'Export path must be within uploads/scrutoscope/.' );
				}
			}

			// Use WP_Filesystem for file writes.
			global $wp_filesystem;
			if ( ! function_exists( 'WP_Filesystem' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}
			WP_Filesystem();
			$result = $wp_filesystem->put_contents( $file, $json . "\n", FS_CHMOD_FILE );
			if ( ! $result ) {
				WP_CLI::error( "Could not write to {$file}." );
			}
			$bytes = strlen( $json . "\n" );
			if ( false === $bytes ) {
				WP_CLI::error( "Could not write to {$file}." );
			}
			WP_CLI::success( "Exported profile #{$id} to {$file} ({$bytes} bytes)." );
		} else {
			WP_CLI::log( $json );
		}
	}

	/**

	 * Generate a redacted support report for sharing.
	 *
	 * ## OPTIONS
	 *
	 * [--route=<route_key>]
	 * : Filter by route key (e.g. "GET:/wp-admin/index.php").
	 *
	 * [--route-class=<class>]
	 * : Filter by route class (e.g. woocommerce-cart, wp-admin).
	 *
	 * [--role=<role>]
	 * : Filter by user role (logged-in role name or anonymous).
	 *
	 * [--min-duration-ms=<ms>]
	 * : Minimum duration in milliseconds.
	 *
	 * [--max-duration-ms=<ms>]
	 * : Maximum duration in milliseconds.
	 *
	 * [--after=<date>]
	 * : Filter after date (Y-m-d or Y-m-d H:i:s). Alias for --date-from.
	 *
	 * [--before=<date>]
	 * : Filter before date. Alias for --date-to.
	 *
	 * [--search=<text>]
	 * : Free-text search across route key, URL, note, tags.
	 *
	 * [--tag=<tag>]
	 * : Filter by tag (partial match).
	 *
	 * [--pinned]
	 * : Show only pinned profiles.
	 *
	 * [--limit=<n>]
	 * : Maximum rows to return.
	 * ---
	 * default: 20
	 * ---
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - markdown
	 * ---
	 *
	 * [--redact]
	 * : Strip sensitive values (paths, creds, PII). Default true.
	 *
	 * [--no-redact]
	 * : Disable redaction for local-only inspection.
	 *
	 * [--output-markdown]
	 * : Force markdown output regardless of --format.
	 *
	 * ## EXAMPLES
	 *
	 *     wp scrutoscope report --redact --format=markdown
	 *     wp scrutoscope report --route-class=woocommerce-cart --min-duration-ms=400
	 *     wp scrutoscope report --role=administrator --pinned --limit=10
	 *     wp scrutoscope report --search=cart --tag=slow --output-markdown
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 */
	public function report( $args, $assoc_args ) {
		$search_args = array(
			'limit' => (int) Utils\get_flag_value( $assoc_args, 'limit', 20 ),
		);

		$route = Utils\get_flag_value( $assoc_args, 'route', '' );
		if ( $route ) {
			$search_args['route_key'] = $route;
		}

		$route_class = Utils\get_flag_value( $assoc_args, 'route-class', '' );
		if ( $route_class ) {
			$search_args['route_class'] = $route_class;
		}

		$role = Utils\get_flag_value( $assoc_args, 'role', '' );
		if ( $role ) {
			$search_args['role'] = $role;
		}

		$min_ms = Utils\get_flag_value( $assoc_args, 'min-duration-ms', '' );
		if ( '' !== $min_ms && null !== $min_ms ) {
			$search_args['min_duration_ms'] = $min_ms;
		}
		$max_ms = Utils\get_flag_value( $assoc_args, 'max-duration-ms', '' );
		if ( '' !== $max_ms && null !== $max_ms ) {
			$search_args['max_duration_ms'] = $max_ms;
		}

		$after = Utils\get_flag_value( $assoc_args, 'after', '' );
		if ( $after ) {
			$search_args['after'] = $after;
		}
		$before = Utils\get_flag_value( $assoc_args, 'before', '' );
		if ( $before ) {
			$search_args['before'] = $before;
		}
		$date_from = Utils\get_flag_value( $assoc_args, 'date-from', '' );
		if ( $date_from ) {
			$search_args['date_from'] = $date_from;
		}
		$date_to = Utils\get_flag_value( $assoc_args, 'date-to', '' );
		if ( $date_to ) {
			$search_args['date_to'] = $date_to;
		}

		$search = Utils\get_flag_value( $assoc_args, 'search', '' );
		if ( $search ) {
			$search_args['search'] = $search;
		}
		$tag = Utils\get_flag_value( $assoc_args, 'tag', '' );
		if ( $tag ) {
			$search_args['tag'] = $tag;
		}

		if ( Utils\get_flag_value( $assoc_args, 'pinned', false ) ) {
			$search_args['pinned_only'] = true;
		}

		$search_result = Storage::search_profiles( $search_args );

		// Normalize both legacy (flat array) and paginated results.
		$profiles = $search_result;
		if ( is_array( $search_result ) && isset( $search_result['profiles'] ) ) {
			$profiles = $search_result['profiles'];
		}

		if ( empty( $profiles ) ) {
			WP_CLI::log( 'No profiles found.' );
			return;
		}

		// --redact defaults to true (MUST for GitHub issue sharing). Support --no-redact.
		$redact = true;
		if ( array_key_exists( 'no-redact', $assoc_args ) ) {
			$redact = false;
		} elseif ( array_key_exists( 'redact', $assoc_args ) ) {
			$val = $assoc_args['redact'];
			if ( is_bool( $val ) ) {
				$redact = $val;
			} elseif ( null === $val ) {
				$redact = true;
			} else {
				$lower  = strtolower( (string) $val );
				$redact = ! in_array( $lower, array( '0', 'false', 'no', 'off' ), true );
			}
		}

		if ( $redact ) {
			foreach ( $profiles as $pi => $p ) {
				// profile_data only present when caller fetched full rows; list path is flat.
				if ( isset( $p['profile_data'] ) && is_array( $p['profile_data'] ) ) {
					$profiles[ $pi ]['profile_data'] = Sanitizer::sanitize( $p['profile_data'] );
				} elseif ( isset( $p['profile_data'] ) && is_string( $p['profile_data'] ) ) {
					// Already JSON/gzpacked? Keep raw but sanitize via Storage get.
					// We retrieved flat list, so skip.
					unset( $p );
				}

				foreach ( array( 'note', 'tags', 'request_url' ) as $field ) {
					if ( isset( $profiles[ $pi ][ $field ] ) ) {
						$profiles[ $pi ][ $field ] = Sanitizer::sanitize( $profiles[ $pi ][ $field ] );
					}
				}
			}
		}

		$format          = Utils\get_flag_value( $assoc_args, 'format', 'table' );
		$output_markdown = Utils\get_flag_value( $assoc_args, 'output-markdown', false );

		$is_markdown = ( 'markdown' === $format ) || $output_markdown;

		if ( $is_markdown ) {
			$lines   = array();
			$lines[] = '# Scrutoscope Report';
			$lines[] = '';
			if ( $redact ) {
				$lines[] = '> (redacted for GitHub issues — values removed)';
				$lines[] = '';
			}

			$lines[] = '## Filters';
			$lines[] = '';
			if ( empty( $search_args ) ) {
				$lines[] = '- none (all profiles)';
			} else {
				foreach ( $search_args as $k => $v ) {
					if ( '' === $v || null === $v ) {
						continue;
					}
					$lines[] = '- ' . $k . ': `' . esc_html( (string) $v ) . '`';
				}
			}
			$lines[] = '';
			$lines[] = '## Profiles';
			$lines[] = '';
			$lines[] = '| ID | Route | Duration | Role | Captured | Pinned |';
			$lines[] = '|---:|-------|----------|------|----------|--------|';

			foreach ( $profiles as $p ) {
				$duration_ms = round( ( isset( $p['duration_ns'] ) ? $p['duration_ns'] : 0 ) / 1e6, 1 );
				$route_disp  = isset( $p['route_key'] ) && '' !== $p['route_key'] ? $p['route_key'] : ( isset( $p['route_class'] ) ? $p['route_class'] : '' );
				// Escape pipes in route to keep markdown table valid.
				$route_disp = str_replace( '|', '\\|', $route_disp );
				$lines[]    = sprintf(
					'| %s | %s | %s ms | %s | %s | %s |',
					isset( $p['id'] ) ? $p['id'] : '',
					$route_disp,
					$duration_ms,
					isset( $p['user_role'] ) ? esc_html( $p['user_role'] ) : '',
					isset( $p['captured_at'] ) ? esc_html( $p['captured_at'] ) : '',
					! empty( $p['is_pinned'] ) ? 'yes' : ''
				);
			}

			$lines[] = '';
			$lines[] = '## Top Sources (per-profile, top 3 exclusive)';
			$lines[] = '';

			foreach ( $profiles as $p ) {
				$profile_id = isset( $p['id'] ) ? $p['id'] : '?';
				$lines[]    = '### Profile #' . $profile_id;
				$lines[]    = '';

				$data = isset( $p['profile_data'] ) && is_array( $p['profile_data'] ) ? $p['profile_data'] : null;

				if ( $data && ! empty( $data['sources'] ) && is_array( $data['sources'] ) ) {
					$sources = $data['sources'];
					usort(
						$sources,
						function ( $a, $b ) {
							$ea = isset( $a['exclusive_ns'] ) ? $a['exclusive_ns'] : 0;
							$eb = isset( $b['exclusive_ns'] ) ? $b['exclusive_ns'] : 0;
							if ( $ea === $eb ) {
								return 0;
							}
							return ( $eb > $ea ) ? 1 : -1;
						}
					);

					$top = array_slice( $sources, 0, 3 );
					foreach ( $top as $src ) {
						$name    = isset( $src['name'] ) ? $src['name'] : ( isset( $src['slug'] ) ? $src['slug'] : 'unknown' );
						$type    = isset( $src['type'] ) ? $src['type'] : '';
						$excl_ms = round( ( isset( $src['exclusive_ns'] ) ? $src['exclusive_ns'] : 0 ) / 1e6, 2 );
						$lines[] = '- `' . esc_html( $name ) . '` (' . esc_html( $type ) . ') — ' . $excl_ms . ' ms exclusive';
					}
				} elseif ( isset( $p['id'] ) ) {
					// Flat list without profile_data — pull full detail if we can, lightweight.
					$full = Storage::get_profile( (int) $p['id'] );
					if ( $full && isset( $full['profile_data']['sources'] ) && is_array( $full['profile_data']['sources'] ) ) {
						$srcs = $full['profile_data']['sources'];
						usort(
							$srcs,
							function ( $a, $b ) {
								$ea = isset( $a['exclusive_ns'] ) ? $a['exclusive_ns'] : 0;
								$eb = isset( $b['exclusive_ns'] ) ? $b['exclusive_ns'] : 0;
								if ( $ea === $eb ) {
									return 0;
								}
								return ( $eb > $ea ) ? 1 : -1;
							}
						);
						$top = array_slice( $srcs, 0, 3 );
						foreach ( $top as $src ) {
							$name    = isset( $src['name'] ) ? $src['name'] : ( isset( $src['slug'] ) ? $src['slug'] : 'unknown' );
							$type    = isset( $src['type'] ) ? $src['type'] : '';
							$excl_ms = round( ( isset( $src['exclusive_ns'] ) ? $src['exclusive_ns'] : 0 ) / 1e6, 2 );
							$lines[] = '- `' . esc_html( $name ) . '` (' . esc_html( $type ) . ') — ' . $excl_ms . ' ms exclusive';
						}
					} else {
						$lines[] = '- (no source breakdown — lightweight row)';
					}
				} else {
					$lines[] = '- (no source breakdown)';
				}
				$lines[] = '';
			}

			if ( $redact ) {
				$lines[] = '```json';
				// Keep JSON small for issue paste — first profile only, truncated if many.
				$sample = count( $profiles ) > 0 ? $profiles[0] : array();
				if ( isset( $sample['profile_data'] ) ) {
					// Strip large trace arrays for readability.
					$t = $sample['profile_data'];
					if ( isset( $t['trace'] ) ) {
						unset( $t['trace'] );
					}
					if ( isset( $t['queries'] ) && count( $t['queries'] ) > 5 ) {
						$t['queries'] = array_slice( $t['queries'], 0, 5 );
					}
					if ( isset( $t['http_calls'] ) && count( $t['http_calls'] ) > 5 ) {
						$t['http_calls'] = array_slice( $t['http_calls'], 0, 5 );
					}
					$sample['profile_data'] = $t;
				}
				$lines[] = wp_json_encode( $sample, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
				$lines[] = '```';
				$lines[] = '';
			}

			WP_CLI::log( implode( "\n", $lines ) );
			return;
		}

		if ( 'json' === $format ) {
			WP_CLI::log( wp_json_encode( $profiles, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}

		$rows = array();
		foreach ( $profiles as $p ) {
			$duration_ms = round( ( isset( $p['duration_ns'] ) ? $p['duration_ns'] : 0 ) / 1e6, 1 );
			$rows[]      = array(
				'ID'       => isset( $p['id'] ) ? $p['id'] : '',
				'Route'    => isset( $p['route_key'] ) && '' !== $p['route_key'] ? $p['route_key'] : ( isset( $p['route_class'] ) ? $p['route_class'] : '' ),
				'Method'   => isset( $p['request_method'] ) ? $p['request_method'] : '',
				'Duration' => $duration_ms . ' ms',
				'Role'     => isset( $p['user_role'] ) ? $p['user_role'] : '',
				'Captured' => isset( $p['captured_at'] ) ? $p['captured_at'] : '',
				'Pinned'   => ! empty( $p['is_pinned'] ) ? '📌' : '',
			);
		}

		Utils\format_items( $format, $rows, array( 'ID', 'Route', 'Method', 'Duration', 'Role', 'Captured', 'Pinned' ) );
	}

	/**
	 * Delete all profiles.
	 *
	 * ## OPTIONS
	 *
	 * [--keep-pinned]
	 * : Preserve pinned profiles.
	 *
	 * [--yes]
	 * : Skip confirmation prompt.
	 *
	 * ## EXAMPLES
	 *
	 *     wp scrutoscope clear --yes
	 *     wp scrutoscope clear --keep-pinned --yes
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 */
	public function clear( $args, $assoc_args ) {
		$keep_pinned = Utils\get_flag_value( $assoc_args, 'keep-pinned', false );
		$stats       = Storage::get_table_stats();

		if ( 0 === $stats['rows'] ) {
			WP_CLI::log( 'No profiles to delete.' );
			return;
		}

		$msg = sprintf( 'Delete all %d profiles?', $stats['rows'] );
		if ( $keep_pinned ) {
			$msg = sprintf( 'Delete all unpinned profiles (%d total in table)?', $stats['rows'] );
		}

		WP_CLI::confirm( $msg, $assoc_args );

		$deleted = Storage::delete_all_profiles( $keep_pinned );
		WP_CLI::success( "Deleted {$deleted} profiles." );
	}

	/**
	 * Rebuild the long-term route-stats aggregate from stored profiles.
	 *
	 * The aggregate is maintained incrementally as profiles are saved; run this
	 * to backfill installs that predate it, or after a bulk import.
	 *
	 * ## EXAMPLES
	 *
	 *     wp scrutoscope rebuild-stats
	 *
	 * @subcommand rebuild-stats
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 */
	public function rebuild_stats( $args, $assoc_args ) {
		$count = StorageRouteAggregates::rebuild_route_stats();
		WP_CLI::success( "Rebuilt route stats from {$count} profiles." );
	}

	/**
	 * Show profiler status.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp scrutoscope status
	 *     wp scrutoscope status --format=json
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 */
	public function status( $args, $assoc_args ) {
		$stats = Storage::get_table_stats();
		$qp    = scrutoscope_query_profiling_state();

		// Query profiling state label.
		if ( $qp['managed'] ) {
			$qp_label = $qp['active'] ? 'On (managed by Scrutoscope)' : 'Off (toggle disabled)';
		} else {
			$qp_label = $qp['active'] ? 'On (set in wp-config.php)' : 'Off (blocked by wp-config.php)';
		}

		// PHP version with its security-support lifecycle, when the branch
		// has a known end date.
		$php_value     = PHP_VERSION;
		$php_lifecycle = Environment::php_lifecycle_for( PHP_VERSION );
		if ( ! empty( $php_lifecycle['eol'] ) ) {
			$php_value .= ' (security support ' . ( 'past_eol' === $php_lifecycle['status'] ? 'ended ' : 'ends ' ) . $php_lifecycle['eol'] . ')';
		}

		$rows = array(
			array(
				'Key'   => 'Active Session',
				'Value' => Session::get_session_id() ? Session::get_session_id() : 'None',
			),
			array(
				'Key'   => 'Background Profiling',
				'Value' => get_option( 'scrutoscope_background_profiling', false ) ? 'Enabled' : 'Disabled',
			),
			array(
				'Key'   => 'Sample Rate',
				'Value' => get_option( 'scrutoscope_sample_rate', 5 ) . '%',
			),
			array(
				'Key'   => 'Query Profiling',
				'Value' => $qp_label,
			),
			array(
				'Key'   => 'Total Profiles',
				'Value' => $stats['rows'],
			),
			array(
				'Key'   => 'Table Size',
				'Value' => self::format_bytes( $stats['size_bytes'] ),
			),
			array(
				'Key'   => 'PHP',
				'Value' => $php_value,
			),
			array(
				'Key'   => 'WordPress',
				'Value' => get_bloginfo( 'version' ),
			),
			array(
				'Key'   => 'Plugin Version',
				'Value' => SCRUTOSCOPE_VERSION,
			),
		);

		$format = Utils\get_flag_value( $assoc_args, 'format', 'table' );

		if ( 'json' === $format ) {
			$kv = array();
			foreach ( $rows as $r ) {
				$kv[ $r['Key'] ] = $r['Value'];
			}
			WP_CLI::log( wp_json_encode( $kv, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}

		WP_CLI::log( '' );
		WP_CLI::log( WP_CLI::colorize( '%BScrutoscope Status%n' ) );
		WP_CLI::log( str_repeat( '─', 50 ) );
		Utils\format_items( 'table', $rows, array( 'Key', 'Value' ) );
	}

	/**
	 * Manage the early boot mu-plugin.
	 *
	 * Installs or removes the Scrutoscope mu-plugin that captures
	 * pre-plugin bootstrap timing.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : install, remove, or status.
	 *
	 * ## EXAMPLES
	 *
	 *     wp scrutoscope mu-plugin install
	 *     wp scrutoscope mu-plugin status
	 *     wp scrutoscope mu-plugin remove
	 *
	 * @subcommand mu-plugin
	 *
	 * @param array $args Positional arguments.
	 */
	public function mu_plugin( $args ) {
		$action  = $args[0];
		$mu_file = \Scrutoscope\Admin\EarlyBoot::target_path();

		switch ( $action ) {
			case 'status':
				if ( \Scrutoscope\Admin\EarlyBoot::is_installed() ) {
					$active = defined( 'SCRUTOSCOPE_BOOT_NS' );
					\WP_CLI::success( "Installed at {$mu_file}" . ( $active ? ' (active this request)' : '' ) );
				} else {
					\WP_CLI::log( 'Not installed. Run: wp scrutoscope mu-plugin install' );
				}
				break;

			case 'install':
				$result = \Scrutoscope\Admin\EarlyBoot::install();
				if ( is_wp_error( $result ) ) {
					\WP_CLI::error( $result->get_error_message() );
				}
				update_option( \Scrutoscope\Admin\EarlyBoot::OPTION, true, false );
				\WP_CLI::success( 'Early boot timer installed. New profiles will include bootstrap timing.' );
				break;

			case 'remove':
				if ( ! \Scrutoscope\Admin\EarlyBoot::remove() ) {
					\WP_CLI::error( "Failed to remove {$mu_file}" );
				}
				update_option( \Scrutoscope\Admin\EarlyBoot::OPTION, false, false );
				\WP_CLI::success( 'Early boot timer removed.' );
				break;

			default:
				\WP_CLI::error( "Unknown action: {$action}. Use install, remove, or status." );
		}
	}

	/**
	 * Profile a single cron hook on demand.
	 *
	 * Starts the profiler, fires the hook (with its scheduled arguments),
	 * captures the full trace, and saves the result as a profile. Side
	 * effects from the callback WILL occur (emails, syncs, data changes).
	 *
	 * ## OPTIONS
	 *
	 * <hook>
	 * : The cron hook name to profile (e.g. wp_update_plugins).
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp scrutoscope cron profile wp_update_plugins
	 *     wp scrutoscope cron profile my_custom_hook --format=json
	 *
	 * @subcommand cron-profile
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 */
	public function cron_profile( $args, $assoc_args ) {
		$hook = $args[0];

		// Find scheduled args for this hook.
		$cron_array = _get_cron_array();
		$hook_args  = array();
		$found      = false;

		if ( is_array( $cron_array ) ) {
			foreach ( $cron_array as $cron_hooks ) {
				if ( isset( $cron_hooks[ $hook ] ) ) {
					$events = $cron_hooks[ $hook ];
					$first  = reset( $events );
					if ( isset( $first['args'] ) && is_array( $first['args'] ) ) {
						$hook_args = $first['args'];
					}
					$found = true;
					break;
				}
			}
		}

		if ( ! $found && ! has_action( $hook ) ) {
			WP_CLI::error( sprintf( 'Hook "%s" not found in cron schedule and has no registered callbacks.', $hook ) );
		}

		if ( ! $found ) {
			WP_CLI::warning( sprintf( 'Hook "%s" is not in the cron schedule but has callbacks registered. Profiling anyway.', $hook ) );
		}

		WP_CLI::log( sprintf( 'Profiling cron hook "%s"…', $hook ) );

		$profiler   = \Scrutoscope\Profiler\Profiler::instance();
		$profile_id = $profiler->profile_cron_hook( $hook, $hook_args );

		if ( is_wp_error( $profile_id ) ) {
			WP_CLI::error( $profile_id->get_error_message() );
		}

		$profile = Storage::get_profile( $profile_id );
		if ( ! $profile ) {
			WP_CLI::error( 'Profile was saved but could not be retrieved.' );
		}

		$format = Utils\get_flag_value( $assoc_args, 'format', 'table' );
		$data   = $profile['profile_data'];

		if ( 'json' === $format ) {
			WP_CLI::log( wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}

		$summary    = isset( $data['summary'] ) ? $data['summary'] : array();
		$cron_hooks = isset( $data['cron_hooks'] ) ? $data['cron_hooks'] : array();

		WP_CLI::log( '' );
		WP_CLI::log( WP_CLI::colorize( '%BProfile #' . $profile_id . '%n' ) );
		WP_CLI::log( str_repeat( '─', 60 ) );

		$summary_rows = array(
			array(
				'Key'   => 'Hook',
				'Value' => $hook,
			),
			array(
				'Key'   => 'Duration',
				'Value' => round( isset( $summary['duration_ms'] ) ? $summary['duration_ms'] : 0, 1 ) . ' ms',
			),
			array(
				'Key'   => 'Peak Memory',
				'Value' => self::format_bytes( isset( $summary['memory_peak'] ) ? $summary['memory_peak'] : 0 ),
			),
			array(
				'Key'   => 'DB Queries',
				'Value' => isset( $summary['query_count'] ) ? $summary['query_count'] : 'n/a',
			),
			array(
				'Key'   => 'HTTP Calls',
				'Value' => isset( $summary['http_call_count'] ) ? $summary['http_call_count'] : 0,
			),
			array(
				'Key'   => 'Callbacks',
				'Value' => isset( $summary['callback_count'] ) ? $summary['callback_count'] : 0,
			),
		);

		Utils\format_items( 'table', $summary_rows, array( 'Key', 'Value' ) );

		// Per-hook segments.
		if ( ! empty( $cron_hooks ) ) {
			WP_CLI::log( '' );
			WP_CLI::log( WP_CLI::colorize( '%BCron Hook Segments%n' ) );

			$hook_rows = array();
			foreach ( $cron_hooks as $seg ) {
				$hook_rows[] = array(
					'Hook'      => $seg['hook'],
					'Time'      => $seg['duration_ms'] . ' ms',
					'Callbacks' => $seg['callback_count'],
					'Queries'   => $seg['query_count'],
					'HTTP'      => $seg['http_call_count'],
					'Memory'    => self::format_bytes( $seg['memory_delta'] ),
				);
			}

			Utils\format_items( 'table', $hook_rows, array( 'Hook', 'Time', 'Callbacks', 'Queries', 'HTTP', 'Memory' ) );
		}

		// Sources breakdown.
		$sources = isset( $data['sources'] ) ? $data['sources'] : array();
		if ( ! empty( $sources ) ) {
			WP_CLI::log( '' );
			WP_CLI::log( WP_CLI::colorize( '%BSources%n' ) );

			$total_excl_ns = 0;
			foreach ( $sources as $s ) {
				$total_excl_ns += isset( $s['exclusive_ns'] ) ? $s['exclusive_ns'] : 0;
			}

			$source_rows = array();
			foreach ( $sources as $s ) {
				$excl_ns = isset( $s['exclusive_ns'] ) ? $s['exclusive_ns'] : 0;
				$excl_ms = round( $excl_ns / 1e6, 2 );
				$weight  = $total_excl_ns > 0 ? round( ( $excl_ns / $total_excl_ns ) * 100, 1 ) : 0;

				$source_rows[] = array(
					'Source' => isset( $s['name'] ) ? $s['name'] : '(unknown)',
					'Type'   => isset( $s['type'] ) ? $s['type'] : '',
					'Excl.'  => $excl_ms . ' ms',
					'Weight' => $weight . '%',
					'Calls'  => isset( $s['call_count'] ) ? $s['call_count'] : '',
				);
			}

			Utils\format_items( 'table', $source_rows, array( 'Source', 'Type', 'Excl.', 'Weight', 'Calls' ) );
		}

		WP_CLI::success( sprintf( 'Cron hook "%s" profiled. Profile #%d saved.', $hook, $profile_id ) );
	}

	/**
	 * Format bytes into a human-readable string.
	 *
	 * @param int $bytes  Byte count.
	 * @return string
	 */
	private static function format_bytes( $bytes ) {
		$bytes = (int) $bytes;
		if ( $bytes < 1024 ) {
			return $bytes . ' B';
		}
		if ( $bytes < 1048576 ) {
			return round( $bytes / 1024, 1 ) . ' KB';
		}
		return round( $bytes / 1048576, 1 ) . ' MB';
	}
}

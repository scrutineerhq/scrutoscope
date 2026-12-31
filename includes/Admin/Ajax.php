<?php
/**
 * Admin AJAX handlers.
 *
 * @package Scrutoscope
 */

namespace Scrutoscope\Admin;

defined( 'ABSPATH' ) || exit;

use Scrutoscope\Profiler\Session;
use Scrutoscope\Profiler\Storage;
use Scrutoscope\Profiler\Report;
use Scrutoscope\Profiler\Regression;
use Scrutoscope\Api\Sanitizer;

// REVIEWER NOTE — CENTRALIZED NONCE + CAPABILITY CHECK:
// Every AJAX action in this file is registered through self::add_ajax() (line 98),
// which wraps each handler in a closure that calls self::guard() (line 114) BEFORE
// the handler executes. guard() runs check_ajax_referer('scrutoscope_nonce', 'nonce')
// and current_user_can('manage_options'). No handler can execute without passing both.
// This pattern is verified by AjaxGuardTest in the test suite.
// WPCS's per-function NonceVerification sniff cannot trace across the closure wrapper,
// so it reports false positives for every handler in this file.
// phpcs:disable WordPress.Security.NonceVerification.Recommended
// phpcs:disable WordPress.Security.NonceVerification.Missing

/**
 * Registers and handles AJAX actions for the dashboard.
 */
class Ajax {

	/**
	 * AJAX action suffixes; each maps to a same-named handler method and is
	 * registered through add_ajax() so the nonce + capability guard always
	 * runs first.
	 *
	 * @var string[]
	 */
	private static $actions = array(
		'start_profiling',
		'stop_profiling',
		'get_profiles',
		'get_profiles_grouped',
		'get_route_profiles',
		'get_route_regression',
		'get_profile_detail',
		'delete_profile',
		'delete_profiles_bulk',
		'toggle_background',
		'toggle_only_successful',
		'pin_profile',
		'pin_profiles_bulk',
		'unpin_profile',
		'unpin_profiles_bulk',
		'update_annotation',
		'compare_profiles',
		'compare_targets',
		'get_history',
		'get_cron_inventory',
		'save_diagnostics_fields',
		'create_api_password',
		'revoke_api_password',
		'toggle_query_profiling',
		'toggle_frontend_profiling',
		'toggle_early_boot',
		'toggle_lightweight_mode',
		'toggle_profile_cron',
		'profile_cron_hook',
		'dismiss_early_boot_banner',
		'get_api_log',
		'clear_api_log',
		'get_profile_trace',
		'get_profile_timeline',
		'save_share',
		'get_shares',
		'delete_share',
		'save_retention',
		'save_proxy_trust',
		'save_background_filters',
		'toggle_option_autoload',
	);

	/**
	 * Register AJAX handlers, each wrapped with the security guard.
	 */
	public static function register() {
		foreach ( self::$actions as $action ) {
			self::add_ajax( $action );
		}
	}

	/**
	 * Register one authenticated AJAX action.
	 *
	 * The handler is wrapped so guard() — the nonce + capability check — always
	 * runs before it. Centralizing the gate here means it can never be omitted
	 * from an individual handler.
	 *
	 * @param string $action Action suffix; also the handler method name.
	 */
	private static function add_ajax( $action ) {
		add_action(
			'wp_ajax_scrutoscope_' . $action,
			function () use ( $action ) {
				self::guard();
				call_user_func( array( __CLASS__, $action ) );
			}
		);
	}

	/**
	 * Verify the AJAX nonce and the manage_options capability.
	 *
	 * Dies (via check_ajax_referer / wp_send_json_error) if either fails, so a
	 * wrapped handler never runs for an unauthenticated or unauthorized request.
	 */
	private static function guard() {
		check_ajax_referer( 'scrutoscope_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error(
				array( 'message' => __( 'Permission denied.', 'scrutoscope' ) ),
				403
			);
		}
	}

	/**
	 * Start a profiling session.
	 */
	public static function start_profiling() {
		$target = '';
		if ( isset( $_POST['target'] ) ) {
			$target = sanitize_text_field( wp_unslash( $_POST['target'] ) );
		}

		$activation_url = Session::create_activation_url( $target );

		wp_send_json_success(
			array(
				'activation_url' => $activation_url,
				'message'        => __( 'Profiling session created. Visit the activation URL to begin capturing.', 'scrutoscope' ),
			)
		);
	}

	/**
	 * Stop the active profiling session.
	 */
	public static function stop_profiling() {
		$session_id = Session::get_session_id();
		Session::stop_session();

		$profiles = array();
		if ( ! empty( $session_id ) ) {
			$profiles = Storage::get_profiles( $session_id );
		}

		wp_send_json_success(
			array(
				'session_id'    => $session_id,
				'profile_count' => count( $profiles ),
				'profiles'      => $profiles,
				'message'       => __( 'Profiling session stopped.', 'scrutoscope' ),
			)
		);
	}

	/**
	 * Get profiles for a session.
	 */
	public static function get_profiles() {
		$session_id = '';
		if ( isset( $_GET['session_id'] ) ) {
			$session_id = sanitize_text_field( wp_unslash( $_GET['session_id'] ) );
		}

		if ( empty( $session_id ) ) {
			$session_id = Session::get_session_id();
		}

		if ( empty( $session_id ) ) {
			// No active session — return the most recent profiles across all sessions.
			$profiles = Storage::get_recent_profiles( 50 );
			wp_send_json_success( array( 'profiles' => $profiles ) );
		}

		$profiles = Storage::get_profiles( $session_id );

		wp_send_json_success( array( 'profiles' => $profiles ) );
	}

	/**
	 * Get profiles grouped by route.
	 */
	public static function get_profiles_grouped() {
		$profile_type = '';
		if ( isset( $_GET['profile_type'] ) ) {
			$profile_type = sanitize_text_field( wp_unslash( $_GET['profile_type'] ) );
		}

		$session_id = '';
		if ( isset( $_GET['session_id'] ) ) {
			$session_id = sanitize_text_field( wp_unslash( $_GET['session_id'] ) );
		}

		$status_filter = '';
		if ( isset( $_GET['status_filter'] ) ) {
			$status_filter = sanitize_text_field( wp_unslash( $_GET['status_filter'] ) );
		}

		$groups = Storage::get_profiles_grouped( $profile_type, $session_id, 100, $status_filter );

		wp_send_json_success( array( 'groups' => $groups ) );
	}

	/**
	 * Get individual profiles for a specific route key.
	 */
	public static function get_route_profiles() {
		$route_key = '';
		if ( isset( $_GET['route_key'] ) ) {
			$route_key = sanitize_text_field( wp_unslash( $_GET['route_key'] ) );
		}

		if ( empty( $route_key ) ) {
			wp_send_json_error(
				array( 'message' => __( 'No route specified.', 'scrutoscope' ) ),
				400
			);
		}

		$profiles = Storage::get_profiles_for_route( $route_key );

		wp_send_json_success( array( 'profiles' => $profiles ) );
	}

	/**
	 * Get the regression verdict for a route (recent window vs older baseline).
	 */
	public static function get_route_regression() {
		$route_key = '';
		if ( isset( $_GET['route_key'] ) ) {
			$route_key = sanitize_text_field( wp_unslash( $_GET['route_key'] ) );
		}

		if ( empty( $route_key ) ) {
			wp_send_json_error(
				array( 'message' => __( 'No route specified.', 'scrutoscope' ) ),
				400
			);
		}

		wp_send_json_success( Regression::for_route( $route_key ) );
	}

	/**
	 * Toggle background profiling.
	 */
	public static function toggle_background() {
		$enabled = ! empty( $_POST['enabled'] );
		$rate    = 10.0;
		if ( isset( $_POST['rate'] ) ) {
			$rate = (float) $_POST['rate'];
			$rate = max( 0.0, min( 100.0, $rate ) );
			// Round to one decimal place.
			$rate = round( $rate, 1 );
		}

		update_option( 'scrutoscope_background_profiling', $enabled, true );
		update_option( 'scrutoscope_sample_rate', $rate, true );

		wp_send_json_success(
			array(
				'enabled' => $enabled,
				'rate'    => $rate,
				'message' => $enabled
					? __( 'Background profiling enabled.', 'scrutoscope' )
					: __( 'Background profiling disabled.', 'scrutoscope' ),
			)
		);
	}

	/**
	 * Toggle "only successful requests" filter.
	 */
	public static function toggle_only_successful() {
		$enabled = ! empty( $_POST['enabled'] );
		update_option( 'scrutoscope_only_successful', $enabled, true );

		wp_send_json_success(
			array(
				'enabled' => $enabled,
				'message' => $enabled
					? __( 'Only capturing successful (200) requests.', 'scrutoscope' )
					: __( 'Capturing all requests regardless of status.', 'scrutoscope' ),
			)
		);
	}

	/**
	 * Toggle query profiling (SAVEQUERIES management).
	 *
	 * Only works when the constant isn't externally defined. The change
	 * takes effect on the next request.
	 */
	public static function toggle_query_profiling() {
		if ( ! SCRUTOSCOPE_SAVEQUERIES_MANAGED ) {
			wp_send_json_error(
				array( 'message' => __( 'Query profiling is managed by wp-config.php and cannot be toggled here.', 'scrutoscope' ) )
			);
		}

		$enabled = ! empty( $_POST['enabled'] );
		update_option( 'scrutoscope_query_profiling', $enabled, true );

		wp_send_json_success(
			array(
				'enabled' => $enabled,
				'message' => $enabled
					? __( 'Query profiling enabled. New captures will include SQL timing.', 'scrutoscope' )
					: __( 'Query profiling disabled. New captures will skip SQL timing.', 'scrutoscope' ),
			)
		);
	}

	/**
	 * Toggle the frontend performance experiment (RUM bridge).
	 *
	 * Opt-in and default off. When enabled, profiled requests get a tiny
	 * inline collector that beacons browser timing aggregates (LCP, INP)
	 * back to the same origin on pagehide.
	 */
	public static function toggle_frontend_profiling() {
		$enabled = ! empty( $_POST['enabled'] );
		update_option( \Scrutoscope\Profiler\Frontend::OPTION, $enabled, true );

		wp_send_json_success(
			array(
				'enabled' => $enabled,
				'message' => $enabled
					? __( 'Frontend performance enabled. Profiled requests will collect browser timing (LCP, INP).', 'scrutoscope' )
					: __( 'Frontend performance disabled. No browser timing will be collected.', 'scrutoscope' ),
			)
		);
	}

	/**
	 * Toggle early-boot timing — installs / removes the must-use plugin.
	 *
	 * Enabling writes scrutoscope-early.php into wp-content/mu-plugins (the only
	 * write outside the plugin dir). On a filesystem failure the option is NOT
	 * set and the error is returned so the UI can show an admin notice.
	 */
	public static function toggle_early_boot() {
		$enabled = ! empty( $_POST['enabled'] );

		if ( $enabled ) {
			$result = EarlyBoot::install();
			if ( is_wp_error( $result ) ) {
				wp_send_json_error( array( 'message' => $result->get_error_message() ) );
			}
			update_option( EarlyBoot::OPTION, true, false );
			wp_send_json_success(
				array(
					'enabled' => true,
					'message' => __( 'Early-boot timing enabled. The next profiled request will include the pre-plugin bootstrap.', 'scrutoscope' ),
				)
			);
		}

		EarlyBoot::remove();
		update_option( EarlyBoot::OPTION, false, false );
		wp_send_json_success(
			array(
				'enabled' => false,
				'message' => __( 'Early-boot timing disabled and the must-use plugin removed.', 'scrutoscope' ),
			)
		);
	}

	/**
	 * Persist dismissal of the early-boot discovery banner (per user).
	 */
	public static function dismiss_early_boot_banner() {
		update_user_meta( get_current_user_id(), 'scrutoscope_early_boot_banner_dismissed', 1 );
		wp_send_json_success();
	}

	/**
	 * Toggle lightweight capture mode (source totals only — no timeline/trace).
	 */
	public static function toggle_lightweight_mode() {
		$enabled = ! empty( $_POST['enabled'] );
		update_option( 'scrutoscope_lightweight_mode', $enabled, true );

		wp_send_json_success(
			array(
				'enabled' => $enabled,
				'message' => $enabled
					? __( 'Lightweight mode on. New captures record source totals only — no timeline or per-callback trace — for much smaller profiles, safe for always-on production sampling.', 'scrutoscope' )
					: __( 'Lightweight mode off. New captures include the full timeline and trace.', 'scrutoscope' ),
			)
		);
	}

	/**
	 * Toggle cron profiling — whether WP-Cron runs are sampled.
	 */
	public static function toggle_profile_cron() {
		$enabled = ! empty( $_POST['enabled'] );
		update_option( 'scrutoscope_profile_cron', $enabled, true );

		wp_send_json_success(
			array(
				'enabled' => $enabled,
				'message' => $enabled
					? __( 'Cron profiling on. WP-Cron runs are now sampled (at your background sample rate), so the Cron tab can show per-hook cost.', 'scrutoscope' )
					: __( 'Cron profiling off. WP-Cron runs are no longer sampled.', 'scrutoscope' ),
			)
		);
	}

	/**
	 * Profile a single cron hook on demand.
	 *
	 * Fires the hook with the profiler active, saves the resulting profile,
	 * and returns the profile ID. Side effects from the cron callback will
	 * occur — the JS confirms this with the user before calling.
	 */
	public static function profile_cron_hook() {
		$hook = '';
		if ( isset( $_POST['hook'] ) ) {
			$hook = sanitize_text_field( wp_unslash( $_POST['hook'] ) );
		}

		if ( empty( $hook ) ) {
			wp_send_json_error(
				array( 'message' => __( 'No hook specified.', 'scrutoscope' ) ),
				400
			);
		}

		// Find the hook's scheduled args from the cron array.
		$cron_array = _get_cron_array();
		$hook_args  = array();
		$found      = false;

		if ( is_array( $cron_array ) ) {
			foreach ( $cron_array as $cron_hooks ) {
				if ( isset( $cron_hooks[ $hook ] ) ) {
					// Use args from the first matching event.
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

		// Allow profiling hooks that have callbacks registered even if they
		// are not currently scheduled (e.g. they ran and were removed).
		if ( ! $found && ! has_action( $hook ) ) {
			wp_send_json_error(
				array( 'message' => __( 'Hook not found in cron schedule and has no registered callbacks.', 'scrutoscope' ) ),
				404
			);
		}

		$profiler   = \Scrutoscope\Profiler\Profiler::instance();
		$profile_id = $profiler->profile_cron_hook( $hook, $hook_args );

		if ( is_wp_error( $profile_id ) ) {
			wp_send_json_error(
				array( 'message' => $profile_id->get_error_message() ),
				500
			);
		}

		wp_send_json_success(
			array(
				'profile_id' => $profile_id,
				'hook'       => $hook,
				'message'    => sprintf(
					/* translators: %s: cron hook name */
					__( 'Profiled "%s" successfully.', 'scrutoscope' ),
					$hook
				),
			)
		);
	}

	/**
	 * Get full detail for a single profile.
	 */
	public static function get_profile_detail() {
		$profile_id = 0;
		if ( isset( $_GET['profile_id'] ) ) {
			$profile_id = absint( $_GET['profile_id'] );
		}

		if ( empty( $profile_id ) ) {
			wp_send_json_error(
				array( 'message' => __( 'No profile ID specified.', 'scrutoscope' ) ),
				400
			);
		}

		$profile = Storage::get_profile( $profile_id );

		if ( null === $profile ) {
			wp_send_json_error(
				array( 'message' => __( 'Profile not found.', 'scrutoscope' ) ),
				404
			);
		}

		// Lightweight mode: strip trace (large) and add counts for tab badges.
		$lightweight = isset( $_GET['lightweight'] ) && '1' === $_GET['lightweight'];

		if ( $lightweight && isset( $profile['profile_data'] ) ) {
			$data = &$profile['profile_data'];

			$profile['trace_count']    = isset( $data['trace'] ) ? count( $data['trace'] ) : 0;
			$profile['timeline_count'] = isset( $data['timeline'] ) ? count( $data['timeline'] ) : 0;
			unset( $data['trace'] );
			unset( $data['timeline'] );
		}

		// Hard sanitization (D26) — this endpoint feeds the share/export flow
		// (the relay payload is the full, non-lightweight response), so the
		// read-time safety pass must run here, not only on the REST routes.
		if ( isset( $profile['profile_data'] ) ) {
			$profile['profile_data'] = Sanitizer::sanitize( $profile['profile_data'] );
		}

		// PHP lifecycle is judged at read time, not capture time: a profile
		// captured while its PHP branch was supported must read as past EOL
		// once the date passes, and profiles captured before the annotation
		// shipped carry only php_version.
		if ( isset( $profile['profile_data']['env_health'] ) && is_array( $profile['profile_data']['env_health'] ) ) {
			$env_health = $profile['profile_data']['env_health'];
			if ( ! empty( $env_health['php_version'] ) && class_exists( 'Scrutoscope\\Util\\Environment' ) ) {
				$profile['profile_data']['env_health']['php_lifecycle'] = \Scrutoscope\Util\Environment::php_lifecycle_for( $env_health['php_version'] );
			}
		}

		// Latest Secrets API lifecycle events for the profile detail view.
		// Names/actions only, per the secrets spec — safe for share/export.
		$secret_events = array();
		if ( class_exists( 'Scrutoscope\\Util\\Secrets' ) ) {
			$secret_events = \Scrutoscope\Util\Secrets::get_recent_changes( 5 );
		}

		wp_send_json_success(
			array(
				'profile'       => $profile,
				'secret_events' => $secret_events,
			)
		);
	}

	/**
	 * Get trace data for a profile (lazy-loaded by the Trace tab).
	 */
	public static function get_profile_trace() {
		$profile_id = 0;
		if ( isset( $_GET['profile_id'] ) ) {
			$profile_id = absint( $_GET['profile_id'] );
		}

		if ( empty( $profile_id ) ) {
			wp_send_json_error(
				array( 'message' => __( 'No profile ID specified.', 'scrutoscope' ) ),
				400
			);
		}

		$profile = Storage::get_profile( $profile_id );

		if ( null === $profile ) {
			wp_send_json_error(
				array( 'message' => __( 'Profile not found.', 'scrutoscope' ) ),
				404
			);
		}

		$trace = isset( $profile['profile_data']['trace'] ) ? $profile['profile_data']['trace'] : array();
		$trace = Sanitizer::sanitize( $trace );

		wp_send_json_success( array( 'trace' => $trace ) );
	}

	/**
	 * Get timeline data for a profile (lazy-loaded by the Timeline tab).
	 */
	public static function get_profile_timeline() {
		$profile_id = 0;
		if ( isset( $_GET['profile_id'] ) ) {
			$profile_id = absint( $_GET['profile_id'] );
		}

		if ( empty( $profile_id ) ) {
			wp_send_json_error(
				array( 'message' => __( 'No profile ID specified.', 'scrutoscope' ) ),
				400
			);
		}

		$profile = Storage::get_profile( $profile_id );

		if ( null === $profile ) {
			wp_send_json_error(
				array( 'message' => __( 'Profile not found.', 'scrutoscope' ) ),
				404
			);
		}

		$data          = $profile['profile_data'];
		$timeline      = isset( $data['timeline'] ) ? $data['timeline'] : array();
		$phase_markers = isset( $data['phase_markers'] ) ? $data['phase_markers'] : array();

		wp_send_json_success(
			Sanitizer::sanitize(
				array(
					'timeline'      => $timeline,
					'phase_markers' => $phase_markers,
				)
			)
		);
	}

	/**
	 * Delete a profile.
	 */
	public static function delete_profile() {
		$profile_id = 0;
		if ( isset( $_POST['profile_id'] ) ) {
			$profile_id = absint( $_POST['profile_id'] );
		}

		if ( empty( $profile_id ) ) {
			wp_send_json_error(
				array( 'message' => __( 'No profile ID specified.', 'scrutoscope' ) ),
				400
			);
		}

		$deleted = Storage::delete_profile( $profile_id );

		if ( ! $deleted ) {
			wp_send_json_error(
				array( 'message' => __( 'Failed to delete profile.', 'scrutoscope' ) ),
				500
			);
		}

		wp_send_json_success(
			array( 'message' => __( 'Profile deleted.', 'scrutoscope' ) )
		);
	}

	/**
	 * Delete multiple profiles in one request.
	 */
	public static function delete_profiles_bulk() {
		$ids = isset( $_POST['profile_ids'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['profile_ids'] ) ) : array();
		$ids = array_filter( $ids );

		if ( empty( $ids ) ) {
			wp_send_json_error(
				array( 'message' => __( 'No profile IDs specified.', 'scrutoscope' ) ),
				400
			);
		}

		$deleted = Storage::delete_profiles_bulk( $ids );

		if ( false === $deleted ) {
			wp_send_json_error(
				array( 'message' => __( 'Failed to delete profiles.', 'scrutoscope' ) ),
				500
			);
		}

		wp_send_json_success(
			array(
				'message' => sprintf(
					/* translators: %d: number of deleted profiles */
					__( '%d profile(s) deleted.', 'scrutoscope' ),
					$deleted
				),
				'deleted' => $deleted,
			)
		);
	}

	/**
	 * Pin a profile.
	 */
	public static function pin_profile() {
		$profile_id = 0;
		if ( isset( $_POST['profile_id'] ) ) {
			$profile_id = absint( $_POST['profile_id'] );
		}

		if ( empty( $profile_id ) ) {
			wp_send_json_error(
				array( 'message' => __( 'No profile ID specified.', 'scrutoscope' ) ),
				400
			);
		}

		$note = '';
		if ( isset( $_POST['note'] ) ) {
			$note = sanitize_textarea_field( wp_unslash( $_POST['note'] ) );
		}

		$tags = '';
		if ( isset( $_POST['tags'] ) ) {
			$tags = sanitize_text_field( wp_unslash( $_POST['tags'] ) );
		}

		$result = Storage::pin_profile( $profile_id, $note, $tags );

		if ( ! $result ) {
			wp_send_json_error(
				array( 'message' => __( 'Failed to pin profile.', 'scrutoscope' ) ),
				500
			);
		}

		wp_send_json_success(
			array( 'message' => __( 'Profile pinned.', 'scrutoscope' ) )
		);
	}

	/**
	 * Pin multiple profiles in one request.
	 */
	public static function pin_profiles_bulk() {
		$ids = isset( $_POST['profile_ids'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['profile_ids'] ) ) : array();
		$ids = array_filter( $ids );

		if ( empty( $ids ) ) {
			wp_send_json_error(
				array( 'message' => __( 'No profile IDs specified.', 'scrutoscope' ) ),
				400
			);
		}

		$updated = Storage::pin_profiles_bulk( $ids );

		if ( false === $updated ) {
			wp_send_json_error(
				array( 'message' => __( 'Failed to pin profiles.', 'scrutoscope' ) ),
				500
			);
		}

		wp_send_json_success(
			array(
				'message' => sprintf(
					/* translators: %d: number of pinned profiles */
					__( '%d profile(s) pinned.', 'scrutoscope' ),
					$updated
				),
			)
		);
	}

	/**
	 * Unpin a profile.
	 */
	public static function unpin_profile() {
		$profile_id = 0;
		if ( isset( $_POST['profile_id'] ) ) {
			$profile_id = absint( $_POST['profile_id'] );
		}

		if ( empty( $profile_id ) ) {
			wp_send_json_error(
				array( 'message' => __( 'No profile ID specified.', 'scrutoscope' ) ),
				400
			);
		}

		$result = Storage::unpin_profile( $profile_id );

		if ( ! $result ) {
			wp_send_json_error(
				array( 'message' => __( 'Failed to unpin profile.', 'scrutoscope' ) ),
				500
			);
		}

		wp_send_json_success(
			array( 'message' => __( 'Profile unpinned.', 'scrutoscope' ) )
		);
	}

	/**
	 * Unpin multiple profiles in one request.
	 */
	public static function unpin_profiles_bulk() {
		$ids = isset( $_POST['profile_ids'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['profile_ids'] ) ) : array();
		$ids = array_filter( $ids );

		if ( empty( $ids ) ) {
			wp_send_json_error(
				array( 'message' => __( 'No profile IDs specified.', 'scrutoscope' ) ),
				400
			);
		}

		$updated = Storage::unpin_profiles_bulk( $ids );

		if ( false === $updated ) {
			wp_send_json_error(
				array( 'message' => __( 'Failed to unpin profiles.', 'scrutoscope' ) ),
				500
			);
		}

		wp_send_json_success(
			array(
				'message' => sprintf(
					/* translators: %d: number of unpinned profiles */
					__( '%d profile(s) unpinned.', 'scrutoscope' ),
					$updated
				),
			)
		);
	}

	/**
	 * Update profile annotation (note + tags).
	 */
	public static function update_annotation() {
		$profile_id = 0;
		if ( isset( $_POST['profile_id'] ) ) {
			$profile_id = absint( $_POST['profile_id'] );
		}

		if ( empty( $profile_id ) ) {
			wp_send_json_error(
				array( 'message' => __( 'No profile ID specified.', 'scrutoscope' ) ),
				400
			);
		}

		$note = '';
		if ( isset( $_POST['note'] ) ) {
			$note = sanitize_textarea_field( wp_unslash( $_POST['note'] ) );
		}

		$tags = '';
		if ( isset( $_POST['tags'] ) ) {
			$tags = sanitize_text_field( wp_unslash( $_POST['tags'] ) );
		}

		$result = Storage::update_annotation( $profile_id, $note, $tags );

		if ( ! $result ) {
			wp_send_json_error(
				array( 'message' => __( 'Failed to update annotation.', 'scrutoscope' ) ),
				500
			);
		}

		wp_send_json_success(
			array( 'message' => __( 'Annotation updated.', 'scrutoscope' ) )
		);
	}

	/**
	 * Compare two profiles.
	 */
	public static function compare_profiles() {
		$id_a = 0;
		$id_b = 0;
		if ( isset( $_GET['profile_a'] ) ) {
			$id_a = absint( $_GET['profile_a'] );
		}
		if ( isset( $_GET['profile_b'] ) ) {
			$id_b = absint( $_GET['profile_b'] );
		}

		if ( empty( $id_a ) || empty( $id_b ) ) {
			wp_send_json_error(
				array( 'message' => __( 'Two profile IDs required.', 'scrutoscope' ) ),
				400
			);
		}

		$comparison = Storage::get_comparison( $id_a, $id_b );

		if ( null === $comparison ) {
			wp_send_json_error(
				array( 'message' => __( 'One or both profiles not found.', 'scrutoscope' ) ),
				404
			);
		}

		wp_send_json_success( array( 'comparison' => $comparison ) );
	}

	/**
	 * Get compare target candidates for a profile.
	 *
	 * Returns pinned profiles on the same route (first) and all other pinned profiles.
	 */
	public static function compare_targets() {
		$profile_id = 0;
		if ( isset( $_GET['profile_id'] ) ) {
			$profile_id = absint( $_GET['profile_id'] );
		}

		$route_key = '';
		if ( isset( $_GET['route_key'] ) ) {
			$route_key = sanitize_text_field( wp_unslash( $_GET['route_key'] ) );
		}

		// Get pinned profiles on the same route.
		$route_pinned = array();
		if ( ! empty( $route_key ) ) {
			$route_pinned = Storage::search_profiles(
				array(
					'route_key'   => $route_key,
					'pinned_only' => true,
					'limit'       => 20,
				)
			);
		}

		// Get all other pinned profiles.
		$all_pinned = Storage::get_pinned_profiles( 30 );

		// Exclude the current profile from both lists.
		$route_pinned = array_filter(
			$route_pinned,
			function ( $p ) use ( $profile_id ) {
				return (int) $p['id'] !== $profile_id;
			}
		);

		$all_pinned = array_filter(
			$all_pinned,
			function ( $p ) use ( $profile_id, $route_key ) {
				// Exclude self and anything already in the route list.
				return (int) $p['id'] !== $profile_id
					&& ( empty( $route_key ) || $p['route_key'] !== $route_key );
			}
		);

		wp_send_json_success(
			array(
				'route_matches' => array_values( $route_pinned ),
				'other_pinned'  => array_values( $all_pinned ),
			)
		);
	}

	/**
	 * Get profile history with filtering.
	 */
	public static function get_history() {
		$args = array();

		if ( ! empty( $_GET['profile_type'] ) ) {
			$args['profile_type'] = sanitize_text_field( wp_unslash( $_GET['profile_type'] ) );
		}
		if ( ! empty( $_GET['route_key'] ) ) {
			$args['route_key'] = sanitize_text_field( wp_unslash( $_GET['route_key'] ) );
		}
		if ( ! empty( $_GET['route_class'] ) ) {
			$args['route_class'] = sanitize_text_field( wp_unslash( $_GET['route_class'] ) );
		}
		if ( ! empty( $_GET['tag'] ) ) {
			$args['tag'] = sanitize_text_field( wp_unslash( $_GET['tag'] ) );
		}
		if ( ! empty( $_GET['pinned_only'] ) ) {
			$args['pinned_only'] = true;
		}
		if ( ! empty( $_GET['date_from'] ) ) {
			$args['date_from'] = sanitize_text_field( wp_unslash( $_GET['date_from'] ) );
		}
		if ( ! empty( $_GET['date_to'] ) ) {
			$args['date_to'] = sanitize_text_field( wp_unslash( $_GET['date_to'] ) );
		}

		// Pagination.
		$per_page = isset( $_GET['per_page'] ) ? absint( $_GET['per_page'] ) : 50;
		$page     = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;

		$args['per_page'] = min( $per_page, 200 );
		$args['page']     = $page;

		$result = Storage::search_profiles( $args );

		wp_send_json_success( $result );
	}

	/**
	 * AJAX: Get cron inventory.
	 *
	 * Returns all scheduled WP-Cron events with attribution,
	 * overdue detection, and duplicate warnings.
	 */
	public static function get_cron_inventory() {
		$inventory = \Scrutoscope\Diagnostics\Cron::collect();

		// Attach measured per-hook cost (from profiled cron runs) to each event.
		$costs = get_option( 'scrutoscope_cron_hook_costs', array() );
		if ( is_array( $costs ) && ! empty( $inventory['events'] ) && is_array( $inventory['events'] ) ) {
			foreach ( $inventory['events'] as &$event ) {
				$hook = isset( $event['hook'] ) ? $event['hook'] : '';
				if ( $hook && isset( $costs[ $hook ] ) ) {
					$event['cost'] = array(
						'last_ms' => round( $costs[ $hook ]['last_ns'] / 1e6, 1 ),
						'max_ms'  => round( $costs[ $hook ]['max_ns'] / 1e6, 1 ),
						'runs'    => (int) $costs[ $hook ]['runs'],
					);
				}
			}
			unset( $event );
		}
		$inventory['profiling_enabled'] = (bool) get_option( 'scrutoscope_profile_cron', false );

		wp_send_json_success( $inventory );
	}

	/**
	 * AJAX: Save diagnostics sharing field preferences.
	 */
	public static function save_diagnostics_fields() {
		$fields = isset( $_POST['fields'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['fields'] ) ) : array();

		\Scrutoscope\Api\Diagnostics::set_enabled_fields( $fields );

		wp_send_json_success( array( 'fields' => \Scrutoscope\Api\Diagnostics::get_enabled_fields() ) );
	}

	/**
	 * AJAX: Create a new Scrutoscope Application Password for the current user.
	 *
	 * Revokes any existing one first (auto-rotate per D25a).
	 */
	public static function create_api_password() {
		$result = \Scrutoscope\Api\ApplicationPassword::create_for_user( get_current_user_id() );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error(
				array( 'message' => $result->get_error_message() ),
				500
			);
		}

		// Build the clipboard prompt: short bootstrap that points the agent
		// at the self-documenting /v1/prompt endpoint. The agent reads the
		// full API contract from there — no need to inline it.
		$username = wp_get_current_user()->user_login;
		$site_url = rest_url( 'scrutoscope/v1/prompt' );
		$prompt   = sprintf(
			"Help me understand my WordPress site's performance.\n\nUse these credentials to authenticate all API calls:\n\nUsername: %s\nPassword: %s\n\nFirst, start by reading the Scrutoscope API guide here:\ncurl -u \"%s:%s\" %s",
			$username,
			$result['password'],
			$username,
			$result['password'],
			$site_url
		);

		$ttl_hours = round( $result['ttl'] / 3600, 1 );

		wp_send_json_success(
			array(
				'prompt'    => $prompt,
				'password'  => $result['password'],
				'username'  => $username,
				'ttl_hours' => $ttl_hours,
				'expires'   => gmdate( 'c', $result['expires'] ),
			)
		);
	}

	/**
	 * AJAX: Revoke all Scrutoscope Application Passwords for the current user.
	 */
	public static function revoke_api_password() {
		$revoked = \Scrutoscope\Api\ApplicationPassword::revoke_all_for_user( get_current_user_id() );

		wp_send_json_success( array( 'revoked' => $revoked ) );
	}

	/**
	 * AJAX: Get the API access audit log.
	 */
	public static function get_api_log() {
		$log = \Scrutoscope\Api\RestApi::get_access_log();

		wp_send_json_success( array( 'log' => array_reverse( $log ) ) );
	}

	/**
	 * AJAX: Clear the API access audit log.
	 */
	public static function clear_api_log() {
		\Scrutoscope\Api\RestApi::clear_access_log();

		wp_send_json_success();
	}

	/**
	 * AJAX: Save a shared report record to the ledger.
	 *
	 * Called after a successful relay upload. Stores the share metadata
	 * so the user can manage shared reports from the API tab.
	 */
	public static function save_share() {
		$share_id = '';
		if ( isset( $_POST['share_id'] ) ) {
			$share_id = sanitize_text_field( wp_unslash( $_POST['share_id'] ) );
		}
		if ( empty( $share_id ) ) {
			wp_send_json_error(
				array( 'message' => __( 'Missing share ID.', 'scrutoscope' ) ),
				400
			);
		}

		$record = array(
			'id'            => $share_id,
			'url'           => isset( $_POST['url'] ) ? esc_url_raw( wp_unslash( $_POST['url'] ) ) : '',
			'revoke_token'  => isset( $_POST['revoke_token'] ) ? sanitize_text_field( wp_unslash( $_POST['revoke_token'] ) ) : '',
			'expires_at'    => isset( $_POST['expires_at'] ) ? sanitize_text_field( wp_unslash( $_POST['expires_at'] ) ) : '',
			'created_at'    => gmdate( 'Y-m-d H:i:s' ),
			'profile_id'    => isset( $_POST['profile_id'] ) ? absint( $_POST['profile_id'] ) : 0,
			'profile_route' => isset( $_POST['profile_route'] ) ? sanitize_text_field( wp_unslash( $_POST['profile_route'] ) ) : '',
		);

		$shares   = get_option( 'scrutoscope_shared_reports', array() );
		$shares[] = $record;

		// Cap at 100 entries to prevent option bloat.
		if ( count( $shares ) > 100 ) {
			$shares = array_slice( $shares, -100 );
		}

		update_option( 'scrutoscope_shared_reports', $shares, false );

		wp_send_json_success( array( 'record' => $record ) );
	}

	/**
	 * AJAX: Get all shared report records from the ledger.
	 *
	 * Auto-prunes expired shares before returning.
	 */
	public static function get_shares() {
		$shares = get_option( 'scrutoscope_shared_reports', array() );

		// Auto-prune expired shares.
		$now    = time();
		$pruned = false;
		$active = array();
		foreach ( $shares as $share ) {
			if ( ! empty( $share['expires_at'] ) ) {
				$expiry = strtotime( $share['expires_at'] );
				if ( false !== $expiry && $expiry < $now ) {
					$pruned = true;
					continue;
				}
			}
			$active[] = $share;
		}

		if ( $pruned ) {
			update_option( 'scrutoscope_shared_reports', $active, false );
		}

		wp_send_json_success( array( 'shares' => $active ) );
	}

	/**
	 * AJAX: Remove a shared report from the ledger.
	 *
	 * The client handles the relay DELETE request (cross-origin fetch).
	 * This handler only cleans up the local ledger entry.
	 */
	public static function delete_share() {
		$share_id = '';
		if ( isset( $_POST['share_id'] ) ) {
			$share_id = sanitize_text_field( wp_unslash( $_POST['share_id'] ) );
		}

		if ( empty( $share_id ) ) {
			wp_send_json_error(
				array( 'message' => __( 'Missing share ID.', 'scrutoscope' ) ),
				400
			);
		}

		$shares = get_option( 'scrutoscope_shared_reports', array() );
		$shares = array_values(
			array_filter(
				$shares,
				function ( $s ) use ( $share_id ) {
					return ! isset( $s['id'] ) || $s['id'] !== $share_id;
				}
			)
		);

		update_option( 'scrutoscope_shared_reports', $shares, false );

		wp_send_json_success(
			array( 'message' => __( 'Share record removed.', 'scrutoscope' ) )
		);
	}

	/**
	 * AJAX: Save the profile retention days setting.
	 */
	public static function save_retention() {
		$days = isset( $_POST['retention_days'] ) ? absint( $_POST['retention_days'] ) : 7;

		// Validate: must be one of the allowed values.
		$allowed = array( 0, 7, 14, 30 );
		if ( ! in_array( $days, $allowed, true ) ) {
			$days = 7;
		}

		update_option( 'scrutoscope_retention_days', $days, true );

		wp_send_json_success(
			array(
				'retention_days' => $days,
				'message'        => 0 === $days
					? __( 'Profile retention disabled — profiles kept indefinitely.', 'scrutoscope' )
					: sprintf(
						/* translators: %d: number of days */
						__( 'Profiles will auto-expire after %d days.', 'scrutoscope' ),
						$days
					),
			)
		);
	}

	/**
	 * Save the proxy-trust setting.
	 */
	public static function save_proxy_trust() {
		$enabled = ! empty( $_POST['enabled'] );
		update_option( 'scrutoscope_trust_proxy_headers', $enabled, true );

		wp_send_json_success(
			array(
				'enabled' => $enabled,
				'message' => $enabled
					? __( 'Proxy headers will be trusted for client IP detection.', 'scrutoscope' )
					: __( 'Only REMOTE_ADDR will be used for client IP detection.', 'scrutoscope' ),
			)
		);
	}

	/**
	 * Save background profiling filter settings.
	 */
	public static function save_background_filters() {
		$user_scope = isset( $_POST['user_scope'] ) ? sanitize_text_field( wp_unslash( $_POST['user_scope'] ) ) : 'all';
		if ( ! in_array( $user_scope, array( 'all', 'anonymous', 'logged_in' ), true ) ) {
			$user_scope = 'all';
		}

		$exclude_paths = '';
		if ( isset( $_POST['exclude_paths'] ) ) {
			// Sanitize each line individually, strip empty lines.
			$raw           = sanitize_textarea_field( wp_unslash( $_POST['exclude_paths'] ) );
			$lines         = array_filter( array_map( 'trim', explode( "\n", $raw ) ) );
			$exclude_paths = implode( "\n", $lines );
		}

		update_option( 'scrutoscope_user_scope', $user_scope, true );
		update_option( 'scrutoscope_exclude_paths', $exclude_paths, true );

		wp_send_json_success(
			array(
				'user_scope'    => $user_scope,
				'exclude_paths' => $exclude_paths,
				'message'       => __( 'Background profiling filters saved.', 'scrutoscope' ),
			)
		);
	}

	/**
	 * Toggle an option's autoload value.
	 *
	 * Expects POST: option_name, autoload (on/off).
	 * Uses WP 6.4+ wp_set_option_autoload() when available; falls back to
	 * direct yes/no update for older cores.
	 */
	public static function toggle_option_autoload() {
		$option_name = isset( $_POST['option_name'] ) ? sanitize_text_field( wp_unslash( $_POST['option_name'] ) ) : '';
		$autoload    = isset( $_POST['autoload'] ) ? sanitize_text_field( wp_unslash( $_POST['autoload'] ) ) : '';

		if ( '' === $option_name ) {
			wp_send_json_error( array( 'message' => __( 'Missing option name.', 'scrutoscope' ) ), 400 );
		}

		// Normalize: accept yes/no legacy too, but only store on/off.
		if ( 'yes' === $autoload ) {
			$autoload = 'on';
		} elseif ( 'no' === $autoload ) {
			$autoload = 'off';
		}

		if ( ! in_array( $autoload, array( 'on', 'off' ), true ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid autoload value.', 'scrutoscope' ) ), 400 );
		}

		// Protect special options — matches WP core.
		if ( 'alloptions' === $option_name || 'notoptions' === $option_name ) {
			wp_send_json_error( array( 'message' => __( 'Cannot modify protected option.', 'scrutoscope' ) ), 400 );
		}

		if ( function_exists( 'wp_set_option_autoload' ) ) {
			// WP 6.4+ expects bool true = 'on', false = 'off'.
			$bool_val = ( 'on' === $autoload );
			$result   = wp_set_option_autoload( $option_name, $bool_val );
			// wp_set_option_autoload returns false when option not found OR already that value.
			// Verify by reading current value.
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$current = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $option_name ) );
			if ( null === $current ) {
				wp_send_json_error( array( 'message' => __( 'Option not found.', 'scrutoscope' ) ), 404 );
			}
			// Normalize current for comparison (yes/no are deprecated aliases for on/off).
			$normalized_current = $current;
			if ( 'yes' === $current ) {
				$normalized_current = 'on';
			} elseif ( 'no' === $current ) {
				$normalized_current = 'off';
			}
			if ( $normalized_current !== $autoload && false === $result ) {
				wp_send_json_error( array( 'message' => __( 'Failed to update autoload.', 'scrutoscope' ) ), 500 );
			}
		} else {
			global $wpdb;
			// Pre-6.4 fallback: yes/no.
			$db_val = ( 'on' === $autoload ) ? 'yes' : 'no';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$updated = $wpdb->update( $wpdb->options, array( 'autoload' => $db_val ), array( 'option_name' => $option_name ), array( '%s' ), array( '%s' ) );
			if ( false === $updated ) {
				wp_send_json_error( array( 'message' => __( 'Database error updating autoload.', 'scrutoscope' ) ), 500 );
			}
			if ( 0 === $updated ) {
				// Check if option exists at all.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$exists = $wpdb->get_var( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name = %s", $option_name ) );
				if ( null === $exists ) {
					wp_send_json_error( array( 'message' => __( 'Option not found.', 'scrutoscope' ) ), 404 );
				}
				// Already that value — treat as success.
			}
			// Clear caches for this option.
			wp_cache_delete( $option_name, 'options' );
			if ( 'on' === $autoload || 'yes' === $autoload ) {
				wp_cache_delete( 'alloptions', 'options' );
			}
		}

		wp_send_json_success(
			array(
				'option_name' => $option_name,
				'autoload'    => $autoload,
				'message'     => sprintf(
					/* translators: %1$s option name, %2$s autoload value */
					__( 'Autoload for %1$s set to %2$s.', 'scrutoscope' ),
					$option_name,
					$autoload
				),
			)
		);
	}
}

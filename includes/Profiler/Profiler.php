<?php
/**
 * Profiler orchestrator.
 *
 * @package Scrutoscope
 */

namespace Scrutoscope\Profiler;

defined( 'ABSPATH' ) || exit;

/**
 * Central profiler orchestrator. Singleton.
 *
 * Checks for an active session, instruments hooks, collects timing data,
 * compiles a report, and stores it when the request ends.
 */
class Profiler {

	/**
	 * Singleton instance.
	 *
	 * @var Profiler|null
	 */
	private static $instance = null;

	/**
	 * Whether profiling is active for this request.
	 *
	 * @var bool
	 */
	private $active = false;

	/**
	 * The instrumentor instance.
	 *
	 * @var Instrumentor|null
	 */
	private $instrumentor = null;

	/**
	 * The call stack tracker.
	 *
	 * @var CallStack|null
	 */
	private $call_stack = null;

	/**
	 * Pre-plugin boot timestamp from the mu-plugin (nanoseconds, monotonic).
	 *
	 * Zero when the mu-plugin is not installed.
	 *
	 * @var int
	 */
	private $boot_ns = 0;

	/**
	 * Request start time in nanoseconds (monotonic).
	 *
	 * @var int
	 */
	private $request_start_ns = 0;

	/**
	 * Request start time as microtime(true).
	 *
	 * Bridges wall-clock timestamps (e.g. $wpdb->queries start_time)
	 * to our monotonic hrtime-based timeline.
	 *
	 * @var float
	 */
	private $request_start_microtime = 0.0;

	/**
	 * Route class, refined after WP query is parsed.
	 *
	 * @var string
	 */
	private $route_class = '';

	/**
	 * WordPress lifecycle phase timestamps (nanoseconds).
	 *
	 * Each key is a lifecycle hook name, value is hrtime(true) when it fired.
	 *
	 * @var array<string, int>
	 */
	private $phase_markers = array();

	/**
	 * Memory usage (bytes) sampled at each phase marker, keyed by hook.
	 *
	 * Sampled at the same priority-0 lifecycle hooks as the phase markers, so
	 * the cost is one memory_get_usage() per marker (~a dozen per request) and
	 * the resulting curve aligns exactly to the timeline phases.
	 *
	 * @var array<string, int>
	 */
	private $phase_memory = array();

	/**
	 * Aggregated core-developer signals (deprecations + doing_it_wrong),
	 * keyed by type|name|source so repeats coalesce into a count.
	 *
	 * @var array<string, array>
	 */
	private $dev_signals = array();

	/**
	 * Just-in-time textdomain loads, keyed by domain|hook so repeats coalesce.
	 *
	 * @var array<string, array>
	 */
	private $textdomain_jit = array();

	/**
	 * Completed external HTTP call records.
	 *
	 * @var array<int, array>
	 */
	private $http_calls = array();

	/**
	 * Stack of in-flight HTTP calls (for matching pre/response pairs).
	 *
	 * @var array<int, array>
	 */
	private $http_pending = array();

	/**
	 * Completed Abilities API execution records (WP 6.9+).
	 *
	 * @var array<int, array>
	 */
	private $ability_calls = array();

	/**
	 * Stack of in-flight ability executions.
	 *
	 * @var array<int, array>
	 */
	private $ability_pending = array();

	/**
	 * Cache call records for hit/miss deepening (MUST #2 v1.6).
	 *
	 * @var array<int, array>
	 */
	private $cache_calls = array();

	/**
	 * Option write-trace records (MUST #2 v1.6).
	 *
	 * @var array<int, array>
	 */
	private $option_writes = array();

	/**
	 * Original object cache instance before wrapping.
	 *
	 * @var object|null
	 */
	private $cache_wrapper_original = null;

	/**
	 * Get the singleton instance.
	 *
	 * Public API — external integrations (e.g. Minn Admin) reach the
	 * profiler through instance(). See .context/INVARIANTS.md → Public API
	 * Surface.
	 *
	 * @return Profiler
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Private constructor — use instance().
	 */
	private function __construct() {}

	/**
	 * Whether this is a background-sampled profile.
	 *
	 * @var bool
	 */
	private $is_background = false;

	/**
	 * Lightweight capture: skip the per-callback trace tree and the timeline
	 * (together ~95% of stored profile size), keeping source/attribution totals.
	 *
	 * @var bool
	 */
	private $lightweight = false;

	/**
	 * Snapshot of scheduled cron hook names, taken at start (when DOING_CRON).
	 * Single events are removed from the cron array once they fire, so we must
	 * capture the set before they run to attribute their cost.
	 *
	 * @var array<string, bool>
	 */
	private $cron_hooks = array();

	/**
	 * Initialize the profiler. Called early on `plugins_loaded` priority 0.
	 *
	 * Checks for a valid profiling session or background sampling.
	 */
	public function init() {
		// Don't profile our own AJAX requests — they'd flood the list.
		if ( wp_doing_ajax() ) {
			$action = '';
			// Read-only request-context detection (deciding whether to profile),
			// not form processing — nonce verification does not apply.
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( isset( $_REQUEST['action'] ) ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$action = sanitize_text_field( wp_unslash( $_REQUEST['action'] ) );
			}
			if ( 0 === strpos( $action, 'scrutoscope_' ) ) {
				return;
			}
		}

		// Active session takes priority.
		if ( Session::has_valid_cookie() ) {
			$this->start();
			return;
		}

		// Background sampling — probabilistic, no session required.
		if ( self::should_background_sample() ) {
			$this->is_background = true;
			$this->start();
		}
	}

	/**
	 * Check whether this request should be background-sampled.
	 *
	 * Supports float sample rates from 0.0 to 100.0 (e.g. 0.1% for busy sites).
	 *
	 * @return bool
	 */
	private static function should_background_sample() {
		$enabled = get_option( 'scrutoscope_background_profiling', false );
		if ( ! $enabled ) {
			return false;
		}

		// Don't background-profile WP-CLI or XML-RPC.
		if ( defined( 'WP_CLI' ) || defined( 'XMLRPC_REQUEST' ) ) {
			return false;
		}

		// Cron is excluded by default; profile it only when explicitly enabled.
		if ( defined( 'DOING_CRON' ) && DOING_CRON && ! get_option( 'scrutoscope_profile_cron', false ) ) {
			return false;
		}

		// User scope filter.
		$user_scope = get_option( 'scrutoscope_user_scope', 'all' );
		if ( 'anonymous' === $user_scope && is_user_logged_in() ) {
			return false;
		}
		if ( 'logged_in' === $user_scope && ! is_user_logged_in() ) {
			return false;
		}

		// Exclude paths filter.
		$exclude_paths = get_option( 'scrutoscope_exclude_paths', '' );
		if ( ! empty( $exclude_paths ) && isset( $_SERVER['REQUEST_URI'] ) ) {
			$request_path = wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH );
			if ( $request_path ) {
				$patterns = array_filter( array_map( 'trim', explode( "\n", $exclude_paths ) ) );
				foreach ( $patterns as $pattern ) {
					if ( self::path_matches( $request_path, $pattern ) ) {
						return false;
					}
				}
			}
		}

		$rate = (float) get_option( 'scrutoscope_sample_rate', 10 );
		$rate = max( 0.0, min( 100.0, $rate ) );

		if ( $rate <= 0.0 ) {
			return false;
		}
		if ( $rate >= 100.0 ) {
			return true;
		}

		// Use mt_rand with enough precision for rates like 0.1%.
		// Random value 0–100000, rate scaled to same range.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rand_mt_rand
		return mt_rand( 1, 100000 ) <= (int) round( $rate * 1000 );
	}

	/**
	 * Check if a request path matches a simple wildcard pattern.
	 *
	 * Supports * as a wildcard for any number of characters.
	 * Patterns are matched case-insensitively.
	 *
	 * @param string $path    The request path.
	 * @param string $pattern The pattern to match (e.g. /wp-admin/*).
	 * @return bool
	 */
	private static function path_matches( $path, $pattern ) {
		// Escape regex special chars, then convert * to .* wildcard.
		$regex = str_replace( '\*', '.*', preg_quote( $pattern, '#' ) );
		return (bool) preg_match( '#^' . $regex . '$#i', $path );
	}

	/**
	 * Record per-hook cost for a profiled WP-Cron run.
	 *
	 * Sums the request's exclusive time by hook, keeps only hooks that are real
	 * scheduled cron events, and updates a small bounded option so the Cron view
	 * can show per-hook cost and flag the worst run. Aggregate only.
	 *
	 * @param array $raw_timings Timing entries from the Instrumentor.
	 */
	private function record_cron_hook_costs( $raw_timings ) {
		$cron_hooks = $this->cron_hooks;
		if ( empty( $cron_hooks ) ) {
			return;
		}

		// Exclusive time per cron hook fired this run.
		$by_hook = array();
		foreach ( $raw_timings as $t ) {
			$tag = isset( $t['tag'] ) ? $t['tag'] : '';
			if ( '' === $tag || ! isset( $cron_hooks[ $tag ] ) ) {
				continue;
			}
			if ( ! isset( $by_hook[ $tag ] ) ) {
				$by_hook[ $tag ] = array(
					'ns'    => 0,
					'calls' => 0,
				);
			}
			$by_hook[ $tag ]['ns']    += (int) $t['exclusive_ns'];
			$by_hook[ $tag ]['calls'] += 1;
		}
		if ( empty( $by_hook ) ) {
			return;
		}

		$store = get_option( 'scrutoscope_cron_hook_costs', array() );
		if ( ! is_array( $store ) ) {
			$store = array();
		}
		$now = time();
		foreach ( $by_hook as $hook => $data ) {
			$prev_max       = isset( $store[ $hook ]['max_ns'] ) ? (int) $store[ $hook ]['max_ns'] : 0;
			$prev_runs      = isset( $store[ $hook ]['runs'] ) ? (int) $store[ $hook ]['runs'] : 0;
			$store[ $hook ] = array(
				'last_ns'     => $data['ns'],
				'last_calls'  => $data['calls'],
				'max_ns'      => max( $prev_max, $data['ns'] ),
				'runs'        => $prev_runs + 1,
				'measured_at' => $now,
			);
		}

		// Keep the option bounded — the 50 most recently measured hooks.
		if ( count( $store ) > 50 ) {
			uasort(
				$store,
				function ( $a, $b ) {
					return $b['measured_at'] <=> $a['measured_at'];
				}
			);
			$store = array_slice( $store, 0, 50, true );
		}

		update_option( 'scrutoscope_cron_hook_costs', $store, false );
	}

	/**
	 * Profile a single cron hook on demand.
	 *
	 * Public API — external integrations (e.g. Minn Admin) call this method
	 * and gate on its existence for 1.4+ detection. Do not rename or change
	 * the signature without a deprecation cycle. See .context/INVARIANTS.md
	 * → Public API Surface.
	 *
	 * Starts the profiler, fires the hook (with its scheduled args), compiles
	 * the report, saves it, and returns the profile ID — all within the current
	 * request. The profiler's normal init/stop lifecycle (hooked on
	 * plugins_loaded/shutdown) is bypassed entirely.
	 *
	 * @param string $hook Hook name to fire.
	 * @param array  $args Arguments to pass to the hook (from cron event).
	 * @return int|\WP_Error  Profile row ID on success, WP_Error on failure.
	 */
	public function profile_cron_hook( $hook, $args = array() ) {
		if ( $this->active ) {
			return new \WP_Error( 'already_active', __( 'A profiling session is already in progress.', 'scrutoscope' ) );
		}

		$this->active                  = true;
		$this->request_start_ns        = hrtime( true );
		$this->request_start_microtime = microtime( true );
		$this->is_background           = false;
		$this->lightweight             = false;

		// Mark this single hook as the cron target for segmentation.
		$this->cron_hooks = array( $hook => true );

		$this->phase_markers['profiler_start'] = $this->request_start_ns;
		$this->phase_memory['profiler_start']  = memory_get_usage();

		$this->call_stack   = new CallStack();
		$this->instrumentor = new Instrumentor( $this->call_stack );
		$this->instrumentor->instrument_all();

		// Memory snapshot before the hook fires.
		$mem_before = memory_get_usage();

		// Fire the cron hook.
		do_action_ref_array( $hook, $args );

		$mem_after   = memory_get_usage();
		$end_ns      = hrtime( true );
		$duration_ns = max( 0, $end_ns - $this->request_start_ns );

		$this->active = false;

		$request_url = home_url( '/wp-cron.php?doing_wp_cron=' . time() );

		$raw_timings = $this->instrumentor->get_timings();
		$trace       = $this->call_stack->get_trace();

		$metadata = array(
			'url'                => $request_url,
			'method'             => 'POST',
			'duration_ns'        => $duration_ns,
			'lightweight'        => false,
			'bootstrap_ns'       => 0,
			'boot_phases'        => array(),
			'route_class'        => 'wp-cron',
			'wp_version'         => get_bloginfo( 'version' ),
			'timestamp'          => time(),
			'phase_markers'      => $this->build_phase_offsets(),
			'memory_samples'     => $this->build_memory_samples(),
			'user_role'          => self::get_current_role(),
			'query_count'        => self::get_query_count(),
			'queries'            => $this->get_query_log(),
			'http_calls'         => $this->build_http_calls(),
			'cache_calls'        => $this->build_cache_calls(),
			'option_writes'      => $this->build_option_writes(),
			'ability_calls'      => $this->build_ability_calls(),
			'dev_signals'        => $this->build_dev_signals(),
			'textdomain_jit'     => $this->build_textdomain_jit(),
			'autoloaded_options' => self::get_autoloaded_options(),
			'enqueued_assets'    => self::get_enqueued_assets(),
			'asset_delivery'     => self::get_asset_delivery(),
			'script_modules'     => self::get_script_modules(),
			'env_health'         => class_exists( '\\Scrutoscope\\Util\\Environment' ) ? \Scrutoscope\Util\Environment::get_env_health() : array(),
			'referer'            => '',
			'ajax_action'        => '',
			'response_status'    => 200,
			'label'              => 'Cron: ' . $hook,
			'truncated'          => $this->instrumentor->is_truncated(),
			'cron_on_demand'     => $hook,
		);

		$report = Report::compile( $raw_timings, $trace, $metadata );

		// Record aggregate per-hook cost.
		$this->record_cron_hook_costs( $raw_timings );

		$session_id = 'cron_' . wp_generate_password( 12, false );
		$profile_id = Storage::save_profile( $session_id, $report, 'on_demand', 200 );

		// Reset for any future use in the same request.
		$this->instrumentor->reset();
		$this->call_stack      = null;
		$this->instrumentor    = null;
		$this->cron_hooks      = array();
		$this->phase_markers   = array();
		$this->phase_memory    = array();
		$this->http_calls      = array();
		$this->http_pending    = array();
		$this->ability_calls   = array();
		$this->ability_pending = array();
		$this->dev_signals     = array();
		$this->textdomain_jit  = array();

		if ( false === $profile_id ) {
			return new \WP_Error( 'save_failed', __( 'Failed to save the cron profile.', 'scrutoscope' ) );
		}

		return (int) $profile_id;
	}

	/**
	 * Begin profiling this request.
	 */
	public function start() {
		$this->active = true;

		// Always use hrtime for consistent monotonic clock domain.
		// We lose the few ms between SAPI start and plugin load, but
		// mixing REQUEST_TIME_FLOAT (wall clock) with hrtime (monotonic)
		// produces garbage durations.
		$this->request_start_ns        = hrtime( true );
		$this->request_start_microtime = microtime( true );

		// Capture pre-plugin boot timestamp from the mu-plugin.
		if ( defined( 'SCRUTOSCOPE_BOOT_NS' ) && SCRUTOSCOPE_BOOT_NS > 0 ) {
			$this->boot_ns = (int) SCRUTOSCOPE_BOOT_NS;
		}

		// Record the start as the first phase marker.
		$this->phase_markers['profiler_start'] = $this->request_start_ns;
		$this->phase_memory['profiler_start']  = memory_get_usage();

		$this->call_stack  = new CallStack();
		$this->lightweight = (bool) get_option( 'scrutoscope_lightweight_mode', false );
		$this->call_stack->set_lightweight( $this->lightweight );
		$this->instrumentor = new Instrumentor( $this->call_stack );

		// Snapshot scheduled cron hook names before they fire — single events are
		// removed from the cron array once run, so we capture the set up front.
		if ( defined( 'DOING_CRON' ) && DOING_CRON && function_exists( '_get_cron_array' ) ) {
			$cron = _get_cron_array();
			if ( is_array( $cron ) ) {
				foreach ( $cron as $events ) {
					foreach ( array_keys( (array) $events ) as $hook ) {
						$this->cron_hooks[ $hook ] = true;
					}
				}
			}
		}

		// Instrument all currently registered hooks.
		$this->instrumentor->instrument_all();

		// Register lifecycle phase markers at priority 0 to capture timing
		// as early as possible within each phase.
		$lifecycle_hooks = array(
			// Early boot (may not fire if profiler starts late).
			'muplugins_loaded',
			'plugins_loaded',
			'setup_theme',
			'after_setup_theme',

			// Core init.
			'init',
			'widgets_init',
			'wp_loaded',

			// Front-end request lifecycle.
			'parse_request',
			'wp',
			'template_redirect',
			'get_header',
			'wp_head',
			'wp_enqueue_scripts',
			'the_post',
			'loop_start',
			'loop_end',
			'get_footer',
			'wp_footer',
			'wp_print_footer_scripts',

			// Admin request lifecycle.
			'admin_init',
			'admin_menu',
			'admin_enqueue_scripts',

			// Terminal.
			'shutdown',
		);
		foreach ( $lifecycle_hooks as $hook ) {
			add_action( $hook, array( $this, 'record_phase_marker' ), 0 );
		}

		// Track external HTTP calls via WP HTTP API. Run last (PHP_INT_MAX) so we
		// observe the final short-circuit decision before recording a pending call.
		add_filter( 'pre_http_request', array( $this, 'track_http_start' ), PHP_INT_MAX, 3 );
		// http_api_debug fires for EVERY request — including non-blocking
		// (fire-and-forget) calls, which never reach the http_response filter.
		add_action( 'http_api_debug', array( $this, 'track_http_end' ), PHP_INT_MAX, 2 );

		// Abilities API execution timing (WP 6.9+). Core fires these around WP_Ability::execute().
		add_action( 'wp_before_execute_ability', array( $this, 'track_ability_start' ), 0, 2 );
		add_action( 'wp_after_execute_ability', array( $this, 'track_ability_end' ), PHP_INT_MAX, 3 );
		// Legacy/alternate names seen in pre-release implementations.
		add_action( 'wp_ability_before_execute', array( $this, 'track_ability_start' ), 0, 2 );
		add_action( 'wp_ability_after_execute', array( $this, 'track_ability_end' ), PHP_INT_MAX, 2 );
		add_action( 'wp_abilities_api_before_execute_ability', array( $this, 'track_ability_start' ), 0, 2 );
		add_action( 'wp_abilities_api_after_execute_ability', array( $this, 'track_ability_end' ), PHP_INT_MAX, 2 );
		// Filter-based execution path.
		add_filter( 'pre_execute_ability', array( $this, 'track_ability_start_filter' ), 0, 2 );
		add_filter( 'execute_ability_result', array( $this, 'track_ability_end_filter' ), PHP_INT_MAX, 3 );

		// Core-developer signals: deprecations + doing_it_wrong. Captured only
		// while profiling (non-profiled requests pay nothing). Aggregate only —
		// the API name, the version, and the triggering source; never argument
		// values.
		add_action( 'deprecated_function_run', array( $this, 'record_deprecated_function' ), 10, 3 );
		add_action( 'deprecated_hook_run', array( $this, 'record_deprecated_hook' ), 10, 4 );
		add_action( 'deprecated_argument_run', array( $this, 'record_deprecated_argument' ), 10, 3 );
		add_action( 'deprecated_file_included', array( $this, 'record_deprecated_file' ), 10, 4 );
		add_action( 'doing_it_wrong_run', array( $this, 'record_doing_it_wrong' ), 10, 3 );

		// i18n just-in-time translation loads — a textdomain loaded on demand
		// because a translation function ran before it was registered.
		add_action( 'load_textdomain', array( $this, 'record_textdomain_load' ), 10, 1 );

		// Catch late-registered hooks at key lifecycle points.
		add_action( 'wp_loaded', array( $this, 'reinstrument' ), PHP_INT_MAX );
		add_action( 'admin_init', array( $this, 'reinstrument' ), PHP_INT_MAX );

		// Refine route classification after query parsing.
		add_action( 'wp', array( $this, 'capture_route_class' ), PHP_INT_MAX );

		// Classify admin routes (the `wp` action doesn't fire in wp-admin).
		add_action( 'admin_init', array( $this, 'capture_admin_route_class' ), PHP_INT_MAX );

		// MUST #2 v1.6: Cache hit/miss deepening — wrap object cache.
		try {
			global $wp_object_cache;
			if ( isset( $wp_object_cache ) && is_object( $wp_object_cache ) && ! ( $wp_object_cache instanceof ObjectCacheWrapper ) ) {
				// Preserve original for restore if needed.
				$this->cache_wrapper_original = $wp_object_cache;
				// ObjectCacheWrapper replaces wp_object_cache to measure hit/miss — intentional global override.
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				$GLOBALS['wp_object_cache'] = new ObjectCacheWrapper( $wp_object_cache, $this );
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				$wp_object_cache = $GLOBALS['wp_object_cache'];
			}
		} catch ( \Throwable $e ) {
			unset( $e ); }

		// MUST #2 v1.6: Options write-trace — attribute update/add/delete to source.
		add_action( 'added_option', array( $this, 'track_option_add' ), PHP_INT_MAX, 2 );
		add_action( 'updated_option', array( $this, 'track_option_update' ), PHP_INT_MAX, 3 );
		add_action( 'deleted_option', array( $this, 'track_option_delete' ), PHP_INT_MAX, 1 );
		add_action( 'added_site_option', array( $this, 'track_site_option_add' ), PHP_INT_MAX, 2 );
		add_action( 'updated_site_option', array( $this, 'track_site_option_update' ), PHP_INT_MAX, 3 );
		add_action( 'deleted_site_option', array( $this, 'track_site_option_delete' ), PHP_INT_MAX, 1 );

		// Stop and save at shutdown.
		// WP 6.9 moved _wp_cron from wp_loaded to shutdown priority 10 (Trac #63858).
		// Running at PHP_INT_MAX captured spawn_cron's loopback HTTP (can be ~1s) and
		// inflated total duration vs TTFB. Priority 9 runs before core cron spawn.
		add_action( 'shutdown', array( $this, 'stop' ), 9 );
	}

	/**
	 * Record a lifecycle phase marker timestamp.
	 *
	 * Hooked at priority 0 on key WordPress lifecycle actions.
	 */
	public function record_phase_marker() {
		$hook = current_filter();
		if ( ! isset( $this->phase_markers[ $hook ] ) ) {
			$this->phase_markers[ $hook ] = hrtime( true );
			$this->phase_memory[ $hook ]  = memory_get_usage();
		}
	}

	/**
	 * Re-instrument to catch any hooks registered after the initial pass.
	 *
	 * Hooked at `wp_loaded` and `admin_init` with PHP_INT_MAX priority.
	 */
	public function reinstrument() {
		if ( $this->active && null !== $this->instrumentor ) {
			$this->instrumentor->instrument_all();
		}
	}

	/**
	 * Capture the refined route class after WP parses the query.
	 *
	 * Only applies to frontend requests — admin pages are classified
	 * by capture_admin_route_class() instead.
	 */
	public function capture_route_class() {
		if ( is_admin() ) {
			return;
		}
		$this->route_class = Report::classify_frontend_route();
	}

	/**
	 * Capture route class for admin requests.
	 *
	 * The `wp` action never fires in wp-admin, so admin pages need
	 * their own classification pass.
	 */
	public function capture_admin_route_class() {
		if ( ! empty( $this->route_class ) ) {
			return;
		}

		if ( defined( 'DOING_AJAX' ) && DOING_AJAX ) {
			$this->route_class = 'admin-ajax';
		} else {
			$this->route_class = 'wp-admin';
		}
	}

	/**
	 * Stop profiling: compile the report and store it.
	 */
	public function stop() {
		if ( ! $this->active ) {
			return;
		}

		$this->active = false;
		// MUST #2 v1.6: restore original object cache wrapper if we installed one.
		try {
			if ( null !== $this->cache_wrapper_original ) {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				$GLOBALS['wp_object_cache'] = $this->cache_wrapper_original;
				if ( isset( $GLOBALS['wp_object_cache'] ) ) {
					global $wp_object_cache;
					// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
					$wp_object_cache = $GLOBALS['wp_object_cache'];
				}
				$this->cache_wrapper_original = null;
			}
		} catch ( \Throwable $e ) {
			unset( $e ); }
		$end_ns      = hrtime( true );
		$duration_ns = $end_ns - $this->request_start_ns;

		// Capture HTTP response status before anything else might change it.
		$response_status = http_response_code();
		if ( false === $response_status ) {
			$response_status = 0;
		}

		// Skip non-successful responses when the filter is enabled.
		if ( get_option( 'scrutoscope_only_successful', false ) && 200 !== $response_status ) {
			return;
		}

		// Guard against negative durations from clock issues.
		if ( $duration_ns < 0 ) {
			$duration_ns = 0;
		}

		$session_id = Session::get_session_id();
		if ( empty( $session_id ) && $this->is_background ) {
			$session_id = 'bg_' . wp_generate_password( 12, false );
		}
		if ( empty( $session_id ) ) {
			return;
		}

		$request_url = '';
		if ( isset( $_SERVER['REQUEST_URI'] ) ) {
			$request_url = home_url( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) );
		}

		$request_method = 'GET';
		if ( isset( $_SERVER['REQUEST_METHOD'] ) ) {
			$request_method = sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) );
		}

		// Final route classification fallback.
		// If no hook-based classifier ran (e.g. REST API, wp-cron, or
		// edge cases where admin_init didn't fire), classify from context.
		if ( empty( $this->route_class ) || 'frontend' === $this->route_class ) {
			if ( defined( 'DOING_CRON' ) && DOING_CRON ) {
				$this->route_class = 'wp-cron';
			} elseif ( is_admin() && ! ( defined( 'DOING_AJAX' ) && DOING_AJAX ) ) {
				$this->route_class = 'wp-admin';
			} elseif ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
				$this->route_class = 'rest-api';
			}
		}

		$metadata = array(
			'url'                => $request_url,
			'method'             => $request_method,
			'duration_ns'        => $duration_ns,
			'lightweight'        => $this->lightweight,
			'bootstrap_ns'       => ( $this->boot_ns > 0 ) ? max( 0, $this->request_start_ns - $this->boot_ns ) : 0,
			'boot_phases'        => $this->build_boot_phases(),
			'route_class'        => $this->route_class,
			'wp_version'         => get_bloginfo( 'version' ),
			'timestamp'          => time(),
			'phase_markers'      => $this->build_phase_offsets(),
			'memory_samples'     => $this->build_memory_samples(),
			'user_role'          => self::get_current_role(),
			'query_count'        => self::get_query_count(),
			'queries'            => $this->get_query_log(),
			'http_calls'         => $this->build_http_calls(),
			'cache_calls'        => $this->build_cache_calls(),
			'option_writes'      => $this->build_option_writes(),
			'ability_calls'      => $this->build_ability_calls(),
			'dev_signals'        => $this->build_dev_signals(),
			'textdomain_jit'     => $this->build_textdomain_jit(),
			'autoloaded_options' => self::get_autoloaded_options(),
			'enqueued_assets'    => self::get_enqueued_assets(),
			'asset_delivery'     => self::get_asset_delivery(),
			'script_modules'     => self::get_script_modules(),
			'env_health'         => class_exists( '\\Scrutoscope\\Util\\Environment' ) ? \Scrutoscope\Util\Environment::get_env_health() : array(),
			// Background sampling profiles anonymous visitor traffic, so the
			// visitor's inbound referer is never-collect data. Only capture it
			// for admin-driven session profiling (the admin's own navigation).
			// Request metadata for the profile record — read-only capture, not
			// form processing, so nonce verification does not apply.
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			'referer'            => ( ! $this->is_background && isset( $_SERVER['HTTP_REFERER'] ) ) ? sanitize_url( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '',
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			'ajax_action'        => ( defined( 'DOING_AJAX' ) && DOING_AJAX && isset( $_REQUEST['action'] ) ) ? sanitize_text_field( wp_unslash( $_REQUEST['action'] ) ) : '',
			'response_status'    => (int) $response_status,
			'label'              => self::generate_route_label(),
			// True when the per-invocation cap was hit on a very heavy request;
			// the captured detail is then partial (guards against OOM).
			'truncated'          => $this->instrumentor->is_truncated(),
		);

		try {
			$raw_timings = $this->instrumentor->get_timings();
			$trace       = $this->call_stack->get_trace();
			$report      = Report::compile( $raw_timings, $trace, $metadata );

			if ( defined( 'DOING_CRON' ) && DOING_CRON ) {
				$this->record_cron_hook_costs( $raw_timings );
			}

			$profile_type = $this->is_background ? 'background' : 'session';
			$profile_id   = Storage::save_profile( $session_id, $report, $profile_type, (int) $response_status );

			// Link the frontend beacon token (if one was injected) to the
			// saved row so browser aggregates can be merged in on arrival.
			if ( $profile_id ) {
				Frontend::link_token_to_profile( (int) $profile_id );
			}
		} catch ( \Throwable $e ) {
			// Fail silently — never break the site.
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( 'Scrutoscope profiler error: ' . $e->getMessage() );
			}
		}
	}

	/**
	 * Generate a human-readable label for the current request.
	 *
	 * Used for F9 (two-line route labels in the UI). Stored in
	 * profile_data['request']['label'] and surfaced in grouped route listings.
	 *
	 * @return string|null  Human-readable label or null for fallback.
	 */
	private static function generate_route_label() {
		// AJAX requests: use the action name.
		if ( defined( 'DOING_AJAX' ) && DOING_AJAX ) {
			// Read-only route labelling from the AJAX action, not form
			// processing — nonce verification does not apply.
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$action = isset( $_REQUEST['action'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['action'] ) ) : '';
			return $action ? 'AJAX: ' . $action : null;
		}

		// REST API requests.
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			global $wp;
			if ( ! empty( $wp->query_vars['rest_route'] ) ) {
				return 'REST: ' . $wp->query_vars['rest_route'];
			}
			return 'REST API';
		}

		// WP Login page.
		if ( isset( $GLOBALS['pagenow'] ) && 'wp-login.php' === $GLOBALS['pagenow'] ) {
			return 'Login';
		}

		// Admin pages: use the page title.
		if ( is_admin() ) {
			// Try the specific admin page title first.
			if ( function_exists( 'get_admin_page_title' ) ) {
				$title = get_admin_page_title();
				if ( ! empty( $title ) ) {
					return $title;
				}
			}

			// Fallback to the global $title set by WP admin.
			global $title;
			if ( ! empty( $title ) ) {
				return $title;
			}

			return null;
		}

		// Frontend: singular content.
		if ( function_exists( 'is_singular' ) && is_singular() ) {
			$post_title = get_the_title();
			if ( ! empty( $post_title ) ) {
				return $post_title;
			}
		}

		// Frontend: archives.
		if ( function_exists( 'is_archive' ) && is_archive() ) {
			if ( function_exists( 'get_the_archive_title' ) ) {
				$archive_title = get_the_archive_title();
				if ( ! empty( $archive_title ) ) {
					return $archive_title;
				}
			}
		}

		// Frontend: search.
		if ( function_exists( 'is_search' ) && is_search() ) {
			return 'Search';
		}

		// Frontend: home/blog page.
		if ( function_exists( 'is_home' ) && is_home() ) {
			return 'Blog';
		}

		// Frontend: front page.
		if ( function_exists( 'is_front_page' ) && is_front_page() ) {
			return 'Front Page';
		}

		// Frontend: 404.
		if ( function_exists( 'is_404' ) && is_404() ) {
			return 'Not Found';
		}

		return null;
	}

	/**
	 * Whether profiling is active for this request.
	 *
	 * @return bool
	 */
	public function is_profiling() {
		return $this->active;
	}

	/**
	 * Record the start of an external HTTP call.
	 *
	 * Hooked on `pre_http_request` at PHP_INT_MAX so we see the final preempt.
	 *
	 * @param false|array|\WP_Error $preempt     Short-circuit value.
	 * @param array                 $parsed_args Parsed request arguments.
	 * @param string                $url         The request URL.
	 * @return false|array|\WP_Error  Unchanged preempt value.
	 */
	public function track_http_start( $preempt, $parsed_args, $url ) {
		// A non-false $preempt means a filter short-circuited this request: it
		// won't run and won't reach http_api_debug, so don't record a pending
		// call that could never be completed.
		if ( false !== $preempt ) {
			return $preempt;
		}
		// Capture a small slice of the request body for AI token pill parsing.
		// Must stay bounded (50KB) to avoid memory bloat.
		$req_body_raw = '';
		if ( isset( $parsed_args['body'] ) ) {
			$raw = $parsed_args['body'];
			if ( is_string( $raw ) ) {
				$req_body_raw = $raw;
			} elseif ( is_array( $raw ) ) {
				// WP may pass body as array for form-encoding; turn into JSON for best-effort model detection.
				// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
				$enc = wp_json_encode( $raw );
				if ( is_string( $enc ) ) {
					$req_body_raw = $enc;
				}
			}
			if ( strlen( $req_body_raw ) > 51200 ) {
				$req_body_raw = substr( $req_body_raw, 0, 51200 );
			}
		}

		$this->http_pending[] = array(
			'url'          => $url,
			'method'       => isset( $parsed_args['method'] ) ? strtoupper( $parsed_args['method'] ) : 'GET',
			'start_ns'     => hrtime( true ),
			'caller'       => self::get_http_caller(),
			// WP requests default to blocking. 'blocking' => false is
			// fire-and-forget — PHP doesn't wait for the response.
			'blocking'     => isset( $parsed_args['blocking'] ) ? (bool) $parsed_args['blocking'] : true,
			'request_body' => $req_body_raw,
			'body'         => $req_body_raw,
		);
		return $preempt; // Never interfere with the request.
	}

	/**
	 * Record the completion of an external HTTP call.
	 *
	 * Hooked on the `http_api_debug` action, which fires once per request with
	 * the 'response' context for blocking AND non-blocking calls (the
	 * http_response filter never runs for fire-and-forget requests).
	 *
	 * @param array|\WP_Error $response HTTP response or error.
	 * @param string          $context  Debug context — only 'response' is the end.
	 */
	public function track_http_end( $response, $context ) {
		if ( 'response' !== $context || empty( $this->http_pending ) ) {
			return;
		}

		$pending = array_pop( $this->http_pending );
		$end_ns  = hrtime( true );

		$status   = 0;
		$is_error = is_wp_error( $response );
		if ( ! $is_error && isset( $response['response']['code'] ) ) {
			$status = (int) $response['response']['code'];
		}

		$provider = null;
		if ( class_exists( '\\Scrutoscope\\Util\\AiProvider' ) ) {
			$provider = \Scrutoscope\Util\AiProvider::detect( $pending['url'] );
		}

		// Preserve host + sanitized path (without query) for red-list grouping.
		$url_host = '';
		$url_path = '/';
		if ( function_exists( 'wp_parse_url' ) ) {
			$parsed = \wp_parse_url( $pending['url'] );
		} else {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
			$parsed = \parse_url( $pending['url'] );
		}
		if ( is_array( $parsed ) ) {
			$url_host = isset( $parsed['host'] ) ? $parsed['host'] : '';
			$url_path = isset( $parsed['path'] ) ? $parsed['path'] : '/';
			if ( '' === $url_path ) {
				$url_path = '/';
			}
		} else {
			$url_host = $pending['url'];
		}

		// Request and response bodies for AI token pill parsing.
		$request_body_str = '';
		if ( isset( $pending['request_body'] ) && is_string( $pending['request_body'] ) ) {
			$request_body_str = $pending['request_body'];
		} elseif ( isset( $pending['body'] ) && is_string( $pending['body'] ) ) {
			$request_body_str = $pending['body'];
		}

		$response_body_str = '';
		if ( ! $is_error && is_array( $response ) && isset( $response['body'] ) && is_string( $response['body'] ) ) {
			$response_body_str = $response['body'];
			if ( strlen( $response_body_str ) > 51200 ) {
				$response_body_str = substr( $response_body_str, 0, 51200 );
			}
		}

		$model             = null;
		$prompt_tokens     = null;
		$completion_tokens = null;
		$total_tokens      = null;
		$estimated         = false;
		$cost              = null;

		if ( null !== $provider ) {
			$request_json  = null;
			$response_json = null;

			if ( '' !== $request_body_str ) {
				$decoded = json_decode( $request_body_str, true );
				if ( JSON_ERROR_NONE === json_last_error() && is_array( $decoded ) ) {
					$request_json = $decoded;
				}
			}

			if ( '' !== $response_body_str ) {
				$decoded = json_decode( $response_body_str, true );
				if ( JSON_ERROR_NONE === json_last_error() && is_array( $decoded ) ) {
					$response_json = $decoded;
				}
			}

			if ( is_array( $response_json ) && isset( $response_json['model'] ) && is_string( $response_json['model'] ) ) {
				$model = $response_json['model'];
			} elseif ( is_array( $request_json ) && isset( $request_json['model'] ) && is_string( $request_json['model'] ) ) {
				$model = $request_json['model'];
			} elseif ( is_array( $response_json ) && isset( $response_json['modelId'] ) && is_string( $response_json['modelId'] ) ) {
				$model = $response_json['modelId'];
			}

			if ( is_array( $response_json ) ) {
				// OpenAI: usage.prompt_tokens / completion_tokens / total_tokens.
				if ( isset( $response_json['usage']['prompt_tokens'] ) && is_numeric( $response_json['usage']['prompt_tokens'] ) ) {
					$prompt_tokens = (int) $response_json['usage']['prompt_tokens'];
				} elseif ( isset( $response_json['usage']['input_tokens'] ) && is_numeric( $response_json['usage']['input_tokens'] ) ) {
					$prompt_tokens = (int) $response_json['usage']['input_tokens'];
				} elseif ( isset( $response_json['usageMetadata']['promptTokenCount'] ) && is_numeric( $response_json['usageMetadata']['promptTokenCount'] ) ) {
					$prompt_tokens = (int) $response_json['usageMetadata']['promptTokenCount'];
				}

				if ( isset( $response_json['usage']['completion_tokens'] ) && is_numeric( $response_json['usage']['completion_tokens'] ) ) {
					$completion_tokens = (int) $response_json['usage']['completion_tokens'];
				} elseif ( isset( $response_json['usage']['output_tokens'] ) && is_numeric( $response_json['usage']['output_tokens'] ) ) {
					$completion_tokens = (int) $response_json['usage']['output_tokens'];
				} elseif ( isset( $response_json['usageMetadata']['candidatesTokenCount'] ) && is_numeric( $response_json['usageMetadata']['candidatesTokenCount'] ) ) {
					$completion_tokens = (int) $response_json['usageMetadata']['candidatesTokenCount'];
				}

				if ( isset( $response_json['usage']['total_tokens'] ) && is_numeric( $response_json['usage']['total_tokens'] ) ) {
					$total_tokens = (int) $response_json['usage']['total_tokens'];
				} elseif ( isset( $response_json['usageMetadata']['totalTokenCount'] ) && is_numeric( $response_json['usageMetadata']['totalTokenCount'] ) ) {
					$total_tokens = (int) $response_json['usageMetadata']['totalTokenCount'];
				}
			}

			if ( null === $total_tokens && null !== $prompt_tokens && null !== $completion_tokens ) {
				$total_tokens = $prompt_tokens + $completion_tokens;
			}

			if ( null === $prompt_tokens && null === $completion_tokens && null === $total_tokens ) {
				$combined_len = strlen( $request_body_str ) + strlen( $response_body_str );
				if ( $combined_len > 0 ) {
					$est          = (int) ceil( $combined_len / 4 );
					$total_tokens = $est > 0 ? $est : 1;
					$estimated    = true;
				}
			}

			// Cost only for direct OpenAI / Anthropic + known model + real tokens (high-confidence per GOAL). OpenRouter = tokens only.
			if ( ! $estimated && null !== $model && ( 'openai' === $provider || 'anthropic' === $provider ) ) {
				if ( class_exists( '\\Scrutoscope\\Util\\AiPricing' ) ) {
					$cost = \Scrutoscope\Util\AiPricing::calculate_cost( $prompt_tokens, $completion_tokens, $model );
				}
			}
		}

		$this->http_calls[] = array(
			'url'               => $pending['url'],
			'url_host'          => $url_host,
			'url_path'          => $url_path,
			'host'              => $url_host,
			'path'              => $url_path,
			'method'            => $pending['method'],
			'status'            => $status,
			'start_ns'          => $pending['start_ns'],
			'end_ns'            => $end_ns,
			'duration_ns'       => max( 0, $end_ns - $pending['start_ns'] ),
			'caller'            => $pending['caller'],
			'is_error'          => $is_error,
			'blocking'          => $pending['blocking'],
			'provider'          => $provider,
			'model'             => $model,
			'prompt_tokens'     => $prompt_tokens,
			'completion_tokens' => $completion_tokens,
			'total_tokens'      => $total_tokens,
			'estimated'         => $estimated,
			'cost'              => $cost,
		);
	}


	/**
	 * Build HTTP call data with offsets relative to request start.
	 *
	 * @return array
	 */
	private function build_http_calls() {
		$calls = array();
		foreach ( $this->http_calls as $call ) {
			$offset_ns = max( 0, $call['start_ns'] - $this->request_start_ns );
			$provider  = isset( $call['provider'] ) ? $call['provider'] : null;
			if ( null === $provider && class_exists( '\\Scrutoscope\\Util\\AiProvider' ) && ! empty( $call['url'] ) ) {
				$provider = \Scrutoscope\Util\AiProvider::detect( $call['url'] );
			}
			$calls[] = array(
				'url'               => $call['url'],
				'url_host'          => isset( $call['url_host'] ) ? $call['url_host'] : ( isset( $call['host'] ) ? $call['host'] : '' ),
				'url_path'          => isset( $call['url_path'] ) ? $call['url_path'] : ( isset( $call['path'] ) ? $call['path'] : '/' ),
				'host'              => isset( $call['host'] ) ? $call['host'] : ( isset( $call['url_host'] ) ? $call['url_host'] : '' ),
				'path'              => isset( $call['path'] ) ? $call['path'] : ( isset( $call['url_path'] ) ? $call['url_path'] : '/' ),
				'method'            => $call['method'],
				'status'            => $call['status'],
				'duration_ns'       => $call['duration_ns'],
				'duration_ms'       => round( $call['duration_ns'] / 1e6, 2 ),
				'offset_ns'         => $offset_ns,
				'caller'            => $call['caller'],
				'is_error'          => $call['is_error'],
				'blocking'          => isset( $call['blocking'] ) ? $call['blocking'] : true,
				'provider'          => $provider,
				'model'             => isset( $call['model'] ) ? $call['model'] : null,
				'prompt_tokens'     => isset( $call['prompt_tokens'] ) ? $call['prompt_tokens'] : null,
				'completion_tokens' => isset( $call['completion_tokens'] ) ? $call['completion_tokens'] : null,
				'total_tokens'      => isset( $call['total_tokens'] ) ? $call['total_tokens'] : null,
				'estimated'         => isset( $call['estimated'] ) ? $call['estimated'] : false,
				'cost'              => isset( $call['cost'] ) ? $call['cost'] : null,
			);
		}

		// Sort by offset ascending.
		usort(
			$calls,
			function ( $a, $b ) {
				return $a['offset_ns'] <=> $b['offset_ns'];
			}
		);

		return $calls;
	}

	/**
	 * Track Abilities API execution start (WP 6.9+).
	 *
	 * @param string     $ability_name Ability name.
	 * @param mixed|null $input        Input data.
	 * @return void
	 */
	public function track_ability_start( $ability_name, $input = null ) {
		$this->ability_pending[] = array(
			'name'     => (string) $ability_name,
			'start_ns' => hrtime( true ),
		);
		unset( $input );
	}

	/**
	 * Filter wrapper for ability start.
	 *
	 * @param mixed  $preempt      Short-circuit value.
	 * @param string $ability_name Ability name.
	 * @return mixed
	 */
	public function track_ability_start_filter( $preempt, $ability_name ) {
		$this->track_ability_start( $ability_name, null );
		return $preempt;
	}

	/**
	 * Track Abilities API execution end (WP 6.9+).
	 *
	 * @param string     $ability_name Ability name.
	 * @param mixed|null $input        Input data.
	 * @param mixed|null $result       Execution result.
	 * @return void
	 */
	public function track_ability_end( $ability_name = '', $input = null, $result = null ) {
		if ( empty( $this->ability_pending ) ) {
			return;
		}
		$pending               = array_pop( $this->ability_pending );
		$end_ns                = hrtime( true );
		$name                  = ! empty( $pending['name'] ) ? $pending['name'] : (string) $ability_name;
		$this->ability_calls[] = array(
			'name'        => $name,
			'duration_ns' => max( 0, $end_ns - $pending['start_ns'] ),
			'duration_ms' => round( max( 0, $end_ns - $pending['start_ns'] ) / 1e6, 2 ),
			'start_ns'    => $pending['start_ns'],
			'end_ns'      => $end_ns,
			'is_error'    => is_wp_error( $result ),
		);
		unset( $input );
	}

	/**
	 * Filter wrapper for ability end.
	 *
	 * @param mixed  $result       Execution result.
	 * @param string $ability_name Ability name.
	 * @param mixed  $input        Input data.
	 * @return mixed
	 */
	public function track_ability_end_filter( $result, $ability_name, $input = null ) {
		$this->track_ability_end( $ability_name, null, $result );
		unset( $input );
		return $result;
	}

	/**
	 * Build ability call data with offsets.
	 *
	 * @return array
	 */
	private function build_ability_calls() {
		$calls = array();
		foreach ( $this->ability_calls as $call ) {
			$offset_ns = max( 0, $call['start_ns'] - $this->request_start_ns );
			$calls[]   = array(
				'name'        => $call['name'],
				'duration_ns' => $call['duration_ns'],
				'duration_ms' => $call['duration_ms'],
				'offset_ns'   => $offset_ns,
				'is_error'    => ! empty( $call['is_error'] ),
			);
		}
		usort(
			$calls,
			function ( $a, $b ) {
				return $a['offset_ns'] <=> $b['offset_ns'];
			}
		);
		return $calls;
	}

	/**
	 * Build cache call data with offsets (MUST #2 v1.6).
	 *
	 * Returns sanitized aggregates — operation, key, group, hit/miss flag,
	 * caller chain, and attribution. Values are never persisted.
	 *
	 * @return array
	 */
	private function build_cache_calls() {
		$calls = array();
		foreach ( $this->cache_calls as $c ) {
			if ( ! is_array( $c ) ) {
				continue;
			}
			$offset  = isset( $c['t'] ) ? max( 0, (int) $c['t'] - (int) $this->request_start_ns ) : 0;
			$calls[] = array(
				'key'         => isset( $c['key'] ) ? (string) $c['key'] : '',
				'group'       => isset( $c['group'] ) ? (string) $c['group'] : 'default',
				'op'          => isset( $c['op'] ) ? (string) $c['op'] : 'get',
				'hit'         => array_key_exists( 'hit', $c ) ? ( null === $c['hit'] ? null : ! empty( $c['hit'] ) ) : null,
				'caller'      => isset( $c['caller'] ) ? (string) $c['caller'] : '',
				'attribution' => isset( $c['attribution'] ) ? $c['attribution'] : array(
					'type' => 'unknown',
					'slug' => '',
					'name' => '',
				),
				'offset_ns'   => $offset,
			);
			if ( count( $calls ) >= 1000 ) {
				break;
			}
		}
		return $calls;
	}

	/**
	 * Build option write-trace data (MUST #2 v1.6).
	 *
	 * Aggregate only — option name, action (add/update/delete),
	 * autoload flag when known, caller, attribution, and offset.
	 * Option values are never stored.
	 *
	 * @return array
	 */
	private function build_option_writes() {
		$calls = array();
		foreach ( $this->option_writes as $c ) {
			if ( ! is_array( $c ) ) {
				continue;
			}
			$offset  = isset( $c['t'] ) ? max( 0, (int) $c['t'] - (int) $this->request_start_ns ) : 0;
			$calls[] = array(
				'option'      => isset( $c['option'] ) ? (string) $c['option'] : '',
				'action'      => isset( $c['action'] ) ? (string) $c['action'] : '',
				'autoload'    => isset( $c['autoload'] ) ? (string) $c['autoload'] : '',
				'caller'      => isset( $c['caller'] ) ? (string) $c['caller'] : '',
				'attribution' => isset( $c['attribution'] ) ? $c['attribution'] : array(
					'type' => 'unknown',
					'slug' => '',
					'name' => '',
				),
				'offset_ns'   => $offset,
			);
			if ( count( $calls ) >= 500 ) {
				break;
			}
		}
		return $calls;
	}

	/**
	 * Record a cache operation.
	 *
	 * Supports both signatures:
	 *  - add_cache_call( array $entry )
	 *  - add_cache_call( string $op, string $key, string $group, bool|null $hit, array $caller_info = null )
	 *
	 * The wrapper passes an associative array entry; older call-sites may use
	 * the discrete-argument form. Both funnel to the same capped buffer.
	 *
	 * @param mixed       $entry_or_op Operation name or full entry array.
	 * @param string|null $key    Cache key when using discrete args.
	 * @param string|null $group  Cache group.
	 * @param bool|null   $hit    Hit flag for get operations.
	 * @param array|null  $caller Optional caller attribution override.
	 */
	public function add_cache_call( $entry_or_op, $key = null, $group = null, $hit = null, $caller = null ) {
		// Discrete args path.
		// phpcs:ignore Squiz.PHP.CommentedOutCode.Found -- function signature in comment for doc purposes, not code
		if ( is_string( $entry_or_op ) && null !== $key ) {
			$op    = $entry_or_op;
			$cinfo = is_array( $caller ) ? $caller : $this->get_cache_caller();
			$entry = array(
				'key'         => (string) $key,
				'group'       => null !== $group ? (string) $group : 'default',
				'op'          => $op,
				'hit'         => $hit,
				'caller'      => isset( $cinfo['caller'] ) ? $cinfo['caller'] : '',
				'attribution' => isset( $cinfo['attribution'] ) ? $cinfo['attribution'] : array(
					'type' => 'unknown',
					'slug' => '',
					'name' => '',
				),
				't'           => hrtime( true ),
			);
			if ( count( $this->cache_calls ) < 1200 ) {
				$this->cache_calls[] = $entry;
			}
			return;
		}

		// Array entry path (preferred by wrapper).
		if ( is_array( $entry_or_op ) ) {
			if ( count( $this->cache_calls ) < 1200 ) {
				$this->cache_calls[] = $entry_or_op;
			}
			return;
		}

		// Fallback: treat first arg as generic op.
		if ( count( $this->cache_calls ) < 1200 ) {
			$this->cache_calls[] = array(
				'key'   => null !== $key ? (string) $key : '',
				'group' => null !== $group ? (string) $group : 'default',
				'op'    => (string) $entry_or_op,
				'hit'   => $hit,
				't'     => hrtime( true ),
			);
		}
	}

	/**
	 * Resolve caller for cache operations (discrete-arg path).
	 *
	 * @return array{caller: string, attribution: array}
	 */
	private function get_cache_caller() {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
		$trace = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 20 );
		$skip  = array( 'Profiler', 'ObjectCacheWrapper', 'WP_Hook', 'WP_Object_Cache' );
		$parts = array();
		$file  = '';
		foreach ( $trace as $fr ) {
			$cls = isset( $fr['class'] ) ? $fr['class'] : '';
			$f   = isset( $fr['file'] ) ? $fr['file'] : '';
			$fn  = isset( $fr['function'] ) ? $fr['function'] : '';
			if ( '' !== $cls ) {
				$keep = true;
				foreach ( $skip as $s ) {
					if ( false !== strpos( $cls, $s ) ) {
						$keep = false;
						break;
					}
				}
				if ( ! $keep ) {
					continue;
				}
			}
			if ( '' !== $f && ( false !== strpos( $f, 'Profiler.php' ) || false !== strpos( $f, 'ObjectCacheWrapper.php' ) || false !== strpos( $f, 'class-wp-hook.php' ) ) ) {
				continue;
			}
			if ( '' === $file && '' !== $f ) {
				$file = $f;
			}
			if ( '' !== $fn ) {
				$label = $fn;
				if ( '' !== $cls ) {
					$label = $cls . '::' . $fn;
				}
				$parts[] = $label;
			}
			if ( count( $parts ) >= 3 ) {
				break;
			}
		}
		$attr = array(
			'type' => 'unknown',
			'slug' => '',
			'name' => '',
		);
		if ( '' !== $file && class_exists( '\\Scrutoscope\\Profiler\\Attribution' ) ) {
			try {
				$attr = \Scrutoscope\Profiler\Attribution::classify( $file );
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}
		return array(
			'caller'      => implode( ' → ', $parts ),
			'attribution' => $attr,
		);
	}

	/**
	 * Record an option add action.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  Option value (ignored, not stored).
	 */
	public function track_option_add( $option, $value ) {
		$this->add_option_write( $option, 'add', '', $value );
	}

	/**
	 * Record an option update action.
	 *
	 * @param string $option Option name.
	 * @param mixed  $old_value Old value (ignored).
	 * @param mixed  $value New value (ignored).
	 */
	public function track_option_update( $option, $old_value, $value ) {
		unset( $old_value );
		$this->add_option_write( $option, 'update', '', $value );
	}

	/**
	 * Record an option delete action.
	 *
	 * @param string $option Option name.
	 */
	public function track_option_delete( $option ) {
		$this->add_option_write( $option, 'delete', '', null );
	}

	/**
	 * Record a site-option add action.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  Option value.
	 */
	public function track_site_option_add( $option, $value ) {
		$this->add_option_write( $option, 'add_site', '', $value );
	}

	/**
	 * Record a site-option update action.
	 *
	 * @param string $option    Option name.
	 * @param mixed  $old_value Old value.
	 * @param mixed  $value     New value.
	 */
	public function track_site_option_update( $option, $old_value, $value ) {
		unset( $old_value );
		$this->add_option_write( $option, 'update_site', '', $value );
	}

	/**
	 * Record a site-option delete action.
	 *
	 * @param string $option Option name.
	 */
	public function track_site_option_delete( $option ) {
		$this->add_option_write( $option, 'delete_site', '', null );
	}

	/**
	 * Push an option write entry with attribution.
	 *
	 * Never persists the option value — tracing is key + action + caller only,
	 * per the output boundary invariant. Autoload flag is read when DB row is
	 * determinable without value exposure.
	 *
	 * @param string $option  Option name.
	 * @param string $action  Operation type.
	 * @param string $autoload Autoload flag when known.
	 * @param mixed  $value   Ignored.
	 */
	private function add_option_write( $option, $action, $autoload, $value ) {
		$caller = $this->get_option_caller();

		// Attempt to resolve autoload flag without reading the value.
		$auto = (string) $autoload;
		if ( '' === $auto && '' !== $option ) {
			// For update_option there is an explicit autoload argument only via
			// `add_option`'s fourth param which our hooks do not receive; try
			// $wpdb lookup for autoload column (size-only safe) but cap that
			// work to avoid per-write query on high-churn sites.
			if ( isset( $GLOBALS['wpdb'] ) && count( $this->option_writes ) < 50 ) {
				global $wpdb;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$row = $wpdb->get_row(
					$wpdb->prepare(
						"SELECT autoload FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
						$option
					),
					ARRAY_A
				);
				if ( is_array( $row ) && isset( $row['autoload'] ) ) {
					$auto = (string) $row['autoload'];
				}
			}
		}

		$this->option_writes[] = array(
			'option'      => (string) $option,
			'action'      => (string) $action,
			'autoload'    => $auto,
			'caller'      => isset( $caller['caller'] ) ? $caller['caller'] : '',
			'attribution' => isset( $caller['attribution'] ) ? $caller['attribution'] : array(
				'type' => 'unknown',
				'slug' => '',
				'name' => '',
			),
			't'           => hrtime( true ),
		);
		unset( $value );
	}

	/**
	 * Attribute an option write to its plugin/theme caller.
	 *
	 * @return array{caller: string, attribution: array}
	 */
	private function get_option_caller() {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
		$trace = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 20 );
		$skip  = array( 'Profiler', 'WP_Hook', 'wpdb' );
		$parts = array();
		$file  = '';
		foreach ( $trace as $fr ) {
			$cls = isset( $fr['class'] ) ? $fr['class'] : '';
			$f   = isset( $fr['file'] ) ? $fr['file'] : '';
			$fn  = isset( $fr['function'] ) ? $fr['function'] : '';
			if ( '' !== $cls ) {
				$keep = true;
				foreach ( $skip as $s ) {
					if ( false !== strpos( $cls, $s ) ) {
						$keep = false;
						break;
					}
				}
				if ( ! $keep ) {
					continue;
				}
			}
			if ( '' !== $f && ( false !== strpos( $f, 'Profiler.php' ) || false !== strpos( $f, 'class-wp-hook.php' ) ) ) {
				continue;
			}
			if ( '' === $file && '' !== $f ) {
				$file = $f;
			}
			if ( '' !== $fn ) {
				$label = $fn;
				if ( '' !== $cls ) {
					$label = $cls . '::' . $fn;
				}
				$parts[] = $label;
			}
			if ( count( $parts ) >= 3 ) {
				break;
			}
		}
		$attr = array(
			'type' => 'unknown',
			'slug' => '',
			'name' => '',
		);
		if ( '' !== $file && class_exists( '\\Scrutoscope\\Profiler\\Attribution' ) ) {
			try {
				$attr = \Scrutoscope\Profiler\Attribution::classify( $file );
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}
		return array(
			'caller'      => implode( ' → ', $parts ),
			'attribution' => $attr,
		);
	}

	/**
	 * Walk the debug backtrace to attribute an HTTP call to its source.
	 *
	 * Returns a short caller chain string and an attribution array
	 * compatible with the source classification system.
	 *
	 * @return array{caller: string, attribution: array}
	 */
	private static function get_http_caller() {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
		$trace        = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 30 );
		$caller_parts = array();
		$source_file  = '';

		// Pre-scan: find the first file belonging to a plugin/theme/mu-plugin for attribution.
		// This runs before the skip logic so we don't lose the file from skipped frames.
		foreach ( $trace as $frame ) {
			$f = isset( $frame['file'] ) ? $frame['file'] : '';
			if ( '' === $f
				|| false !== strpos( $f, 'Profiler.php' )
				|| false !== strpos( $f, 'Instrumentor.php' )
				|| false !== strpos( $f, 'class-wp-hook.php' )
				|| false !== strpos( $f, 'class-http.php' )
				|| false !== strpos( $f, 'class-wp-http' )
				|| false !== strpos( $f, 'plugin.php' )
				|| false !== strpos( $f, 'http.php' )
			) {
				continue;
			}
			$source_file = $f;
			break;
		}

		// Function/class names to skip (WP hook dispatch + HTTP internals + PHP glue).
		$skip_functions = array(
			'apply_filters',
			'apply_filters_ref_array',
			'do_action',
			'do_action_ref_array',
			'do_action_deprecated',
			'call_user_func',
			'call_user_func_array',
			'wp_remote_get',
			'wp_remote_post',
			'wp_remote_head',
			'wp_remote_request',
			'wp_safe_remote_get',
			'wp_safe_remote_post',
			'wp_safe_remote_head',
			'wp_safe_remote_request',
			'require',
			'require_once',
			'include',
			'include_once',
		);
		$skip_classes   = array( 'WP_Hook', 'WP_Http', 'WP_Http_Curl', 'WP_Http_Streams', 'Requests', 'WpOrg\\Requests\\Requests' );

		foreach ( $trace as $frame ) {
			$file    = isset( $frame['file'] ) ? $frame['file'] : '';
			$fn_name = isset( $frame['function'] ) ? $frame['function'] : '';
			$class   = isset( $frame['class'] ) ? $frame['class'] : '';

			// Skip frames without file or function.
			if ( '' === $file && '' === $fn_name ) {
				continue;
			}

			// Skip profiler frames — but not user callbacks invoked from Instrumentor.
			if ( false !== strpos( $file, 'Profiler.php' ) ) {
				continue;
			}
			// Instrumentor.php: skip only if it's our own class, not the user callback.
			if ( false !== strpos( $file, 'Instrumentor.php' ) && 0 === strpos( $class, 'Scrutoscope\\' ) ) {
				continue;
			}
			if ( 0 === strpos( $class, 'Scrutoscope\\' ) ) {
				continue;
			}

			// Skip WP hook dispatch and HTTP wrapper functions.
			if ( in_array( $fn_name, $skip_functions, true ) ) {
				continue;
			}

			// Skip WP HTTP implementation classes.
			$skip_class = false;
			foreach ( $skip_classes as $sc ) {
				if ( $class === $sc || ( strlen( $class ) > strlen( $sc ) && substr( $class, -strlen( $sc ) - 1 ) === '\\' . $sc ) ) {
					$skip_class = true;
					break;
				}
			}
			if ( $skip_class ) {
				continue;
			}

			// Build a short caller label.
			$fn = '';
			if ( ! empty( $class ) ) {
				$fn = $class . '::' . $fn_name;
			} elseif ( ! empty( $fn_name ) ) {
				$fn = $fn_name;
			}

			if ( $fn && count( $caller_parts ) < 3 ) {
				$caller_parts[] = $fn;
			}
		}

		$attribution = Attribution::classify( $source_file );

		return array(
			'caller'      => implode( ', ', $caller_parts ),
			'attribution' => $attribution,
		);
	}

	/**
	 * Record a deprecated-function signal (deprecated_function_run).
	 *
	 * @param string $function_name Deprecated function name.
	 * @param string $replacement   Suggested replacement (not stored).
	 * @param string $version       Version it was deprecated in.
	 */
	public function record_deprecated_function( $function_name, $replacement, $version ) {
		$this->add_dev_signal( 'deprecated_function', (string) $function_name, (string) $version );
	}

	/**
	 * Record a deprecated-hook signal (deprecated_hook_run).
	 *
	 * @param string $hook        Deprecated hook name.
	 * @param string $replacement Suggested replacement (not stored).
	 * @param string $version     Version it was deprecated in.
	 * @param string $message     Optional message (not stored).
	 */
	public function record_deprecated_hook( $hook, $replacement, $version, $message ) {
		$this->add_dev_signal( 'deprecated_hook', (string) $hook, (string) $version );
	}

	/**
	 * Record a deprecated-argument signal (deprecated_argument_run).
	 *
	 * @param string $function_name Function called with a deprecated argument.
	 * @param string $message       Optional message (not stored).
	 * @param string $version       Version.
	 */
	public function record_deprecated_argument( $function_name, $message, $version ) {
		$this->add_dev_signal( 'deprecated_argument', (string) $function_name, (string) $version );
	}

	/**
	 * Record a deprecated-file signal (deprecated_file_included).
	 *
	 * @param string $old_file    Deprecated file path (only the basename is kept).
	 * @param string $replacement Suggested replacement (not stored).
	 * @param string $version     Version.
	 * @param string $message     Optional message (not stored).
	 */
	public function record_deprecated_file( $old_file, $replacement, $version, $message ) {
		$this->add_dev_signal( 'deprecated_file', basename( (string) $old_file ), (string) $version );
	}

	/**
	 * Record a _doing_it_wrong() signal (doing_it_wrong_run).
	 *
	 * @param string $function_name Function used incorrectly.
	 * @param string $message       Message (not stored).
	 * @param string $version       Version.
	 */
	public function record_doing_it_wrong( $function_name, $message, $version ) {
		$this->add_dev_signal( 'doing_it_wrong', (string) $function_name, (string) $version );
	}

	/**
	 * Accumulate a dev signal, coalescing repeats by type + name + source.
	 *
	 * @param string $type    Signal type.
	 * @param string $name    API name (function / hook / file).
	 * @param string $version Version string.
	 */
	private function add_dev_signal( $type, $name, $version ) {
		$src = $this->dev_signal_source();
		$key = $type . '|' . $name . '|' . $src['slug'];
		if ( ! isset( $this->dev_signals[ $key ] ) ) {
			$this->dev_signals[ $key ] = array(
				'type'        => $type,
				'name'        => $name,
				'version'     => $version,
				'source'      => $src['name'],
				'source_type' => $src['type'],
				'count'       => 0,
			);
		}
		++$this->dev_signals[ $key ]['count'];
	}

	/**
	 * Attribute the caller that triggered a dev signal to its plugin/theme.
	 *
	 * Walks the backtrace to the first frame outside WordPress core and the
	 * profiler, then classifies it. Returns the source attribution — never a
	 * path or line.
	 *
	 * @return array{type: string, slug: string, name: string}
	 */
	private function dev_signal_source() {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
		$trace = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 25 );
		foreach ( $trace as $frame ) {
			$f = isset( $frame['file'] ) ? wp_normalize_path( $frame['file'] ) : '';
			if ( '' === $f
				|| false !== strpos( $f, '/includes/Profiler/' )
				|| false !== strpos( $f, '/wp-includes/' )
				|| false !== strpos( $f, '/wp-admin/' )
			) {
				continue;
			}
			$attr = Attribution::classify( $f );
			if ( 'unknown' !== $attr['type'] ) {
				return $attr;
			}
		}
		return array(
			'type' => 'unknown',
			'slug' => '',
			'name' => 'unknown',
		);
	}

	/**
	 * Build the aggregated dev-signals list, ordered by count (desc).
	 *
	 * @return array<int, array>
	 */
	private function build_dev_signals() {
		$signals = array_values( $this->dev_signals );
		usort(
			$signals,
			function ( $a, $b ) {
				return $b['count'] <=> $a['count'];
			}
		);
		return $signals;
	}

	/**
	 * Record a just-in-time textdomain load (load_textdomain).
	 *
	 * Flags only loads triggered on demand by _load_textdomain_just_in_time —
	 * a translation function ran before the textdomain was explicitly loaded,
	 * so WordPress loads it mid-request (a real i18n perf topic). Captures the
	 * domain and the hook it fired on. Aggregate only.
	 *
	 * @param string $domain Textdomain being loaded.
	 */
	public function record_textdomain_load( $domain ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
		$trace  = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 15 );
		$is_jit = false;
		foreach ( $trace as $frame ) {
			if ( isset( $frame['function'] ) && '_load_textdomain_just_in_time' === $frame['function'] ) {
				$is_jit = true;
				break;
			}
		}
		if ( ! $is_jit ) {
			return;
		}
		// current_filter() here is 'load_textdomain' (the action we're inside).
		// The useful hook is the OUTER lifecycle hook that was running when the
		// translation fired — read it from the filter stack.
		$stack = isset( $GLOBALS['wp_current_filter'] ) ? (array) $GLOBALS['wp_current_filter'] : array();
		$hook  = '';
		for ( $si = count( $stack ) - 1; $si >= 0; $si-- ) {
			if ( 'load_textdomain' !== $stack[ $si ] ) {
				$hook = $stack[ $si ];
				break;
			}
		}
		$key = $domain . '|' . $hook;
		if ( ! isset( $this->textdomain_jit[ $key ] ) ) {
			$this->textdomain_jit[ $key ] = array(
				'domain' => (string) $domain,
				'hook'   => (string) $hook,
				'count'  => 0,
			);
		}
		++$this->textdomain_jit[ $key ]['count'];
	}

	/**
	 * Build the just-in-time textdomain list, ordered by count (desc).
	 *
	 * @return array<int, array>
	 */
	private function build_textdomain_jit() {
		$loads = array_values( $this->textdomain_jit );
		usort(
			$loads,
			function ( $a, $b ) {
				return $b['count'] <=> $a['count'];
			}
		);
		return $loads;
	}

	/**
	 * Split the pre-plugin bootstrap into the phases we can actually hook.
	 *
	 * The bootstrap window runs from the mu-plugin boot timer to plugins_loaded. The
	 * only hookable point in that window is muplugins_loaded (captured by the
	 * early mu-plugin), so we split into the must-use phase and the
	 * active-plugin-loading phase. Anything before the boot timer (SAPI start,
	 * drop-ins, the must-use plugins loaded before ours) is not measurable and
	 * is deliberately not invented.
	 *
	 * @return array<int, array{phase: string, ns: int}>
	 */
	private function build_boot_phases() {
		if ( $this->boot_ns <= 0 || $this->request_start_ns <= 0 ) {
			return array();
		}
		if ( defined( 'SCRUTOSCOPE_MUPLUGINS_LOADED_NS' ) ) {
			$mu = (int) SCRUTOSCOPE_MUPLUGINS_LOADED_NS;
			return array(
				array(
					'phase' => 'Must-use plugins',
					'ns'    => max( 0, $mu - $this->boot_ns ),
				),
				array(
					'phase' => 'Active plugins loading',
					'ns'    => max( 0, $this->request_start_ns - $mu ),
				),
			);
		}
		return array(
			array(
				'phase' => 'Pre-plugin bootstrap',
				'ns'    => max( 0, $this->request_start_ns - $this->boot_ns ),
			),
		);
	}

	/**
	 * Capture autoloaded options from wp_options.
	 *
	 * Includes guidance flag for options that explicitly force autoload
	 * despite exceeding core's max size (WP 6.6+).
	 *
	 * @return array{total_size: int, count: int, options: array, max_size: int, defies_count: int}
	 */
	private static function get_autoloaded_options() {
		global $wpdb;

		$in_list = \Scrutoscope\Util\Autoload::get_in_list_sql();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in_list is pre-escaped via Autoload::get_in_list_sql()
		$results = $wpdb->get_results(
			"SELECT option_name, autoload, LENGTH(option_value) AS size_bytes FROM {$wpdb->options} WHERE autoload IN ($in_list) ORDER BY LENGTH(option_value) DESC",
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$max_size = 150000;
		if ( class_exists( '\\Scrutoscope\\Util\\Environment' ) ) {
			$max_size = \Scrutoscope\Util\Environment::get_max_autoload_size();
		} elseif ( function_exists( 'wp_max_autoloaded_option_size' ) ) {
			$max_size = (int) wp_max_autoloaded_option_size();
		} elseif ( function_exists( 'apply_filters' ) ) {
			$f = apply_filters( 'wp_max_autoloaded_option_size', 150000 );
			if ( is_int( $f ) && $f > 0 ) {
				$max_size = $f;
			} elseif ( is_numeric( $f ) && (int) $f > 0 ) {
				$max_size = (int) $f;
			}
		}

		if ( empty( $results ) || ! is_array( $results ) ) {
			return array(
				'total_size'   => 0,
				'count'        => 0,
				'options'      => array(),
				'max_size'     => $max_size,
				'defies_count' => 0,
			);
		}

		$total           = 0;
		$options         = array();
		$defies_count    = 0;
		$autoloaded_vals = array( 'yes', 'on', 'auto', 'auto-on' );
		foreach ( $results as $row ) {
			$size     = (int) $row['size_bytes'];
			$autoload = isset( $row['autoload'] ) ? $row['autoload'] : 'yes';
			$total   += $size;
			$defies   = $size > $max_size && in_array( $autoload, $autoloaded_vals, true );
			if ( $defies ) {
				++$defies_count;
			}
			$options[] = array(
				'name'            => $row['option_name'],
				'autoload'        => $autoload,
				'size'            => $size,
				'defies_guidance' => $defies,
			);
		}

		return array(
			'total_size'   => $total,
			'count'        => count( $options ),
			'options'      => $options,
			'max_size'     => $max_size,
			'defies_count' => $defies_count,
		);
	}

	/**
	 * Collect script modules (WP 6.5+ Script Modules API).
	 *
	 * @return array{modules: array, count: int, total_size: int}
	 */
	private static function get_script_modules() {
		$modules    = array();
		$total_size = 0;

		// WP 6.5+ API: wp_script_modules() returns WP_Script_Modules.
		if ( function_exists( 'wp_script_modules' ) ) {
			$registry = wp_script_modules();
			if ( $registry ) {
				// Try common getter names across WP versions - use is_callable to avoid private methods.
				$marked = array();
				if ( is_callable( array( $registry, 'get_queue' ) ) ) {
					$marked = $registry->get_queue();
				} elseif ( is_callable( array( $registry, 'get_marked_for_enqueue' ) ) ) {
					$marked = $registry->get_marked_for_enqueue();
				} elseif ( is_callable( array( $registry, 'get_marked_for_display' ) ) ) {
					$marked = $registry->get_marked_for_display();
				}

				// If no explicit marked list, fall back to all registered that are enqueued.
				if ( empty( $marked ) ) {
					if ( is_callable( array( $registry, 'get_registered_script_modules' ) ) ) {
						$all = $registry->get_registered_script_modules();
						if ( is_array( $all ) ) {
							$marked = array_keys( $all );
						}
					} elseif ( is_callable( array( $registry, 'get_registered' ) ) ) {
						// WP 7.0+ has get_registered() for single, but we can try to get all via reflection as last resort.
						// For now, leave $marked empty and rely on queue.
						$marked = array();
					}
				}

				if ( is_array( $marked ) && ! empty( $marked ) ) {
					$abspath = wp_normalize_path( ABSPATH );
					foreach ( $marked as $id ) {
						// get_queue() returns string IDs on WP 7.x; older shims may
						// return array( 'id' => ... ). Normalize through ModuleGraph
						// so both shapes behave identically.
						$handle = ModuleGraph::normalize_id( $id );
						if ( '' === $handle ) {
							continue;
						}

						// Try to get module data.
						$data = null;
						if ( is_callable( array( $registry, 'get_registered' ) ) ) {
							$data = $registry->get_registered( $handle );
						} elseif ( is_callable( array( $registry, 'get_registered_script_module' ) ) ) {
							$data = $registry->get_registered_script_module( $handle );
						} elseif ( is_callable( array( $registry, 'get_data' ) ) ) {
							$data = $registry->get_data( $handle );
						}

						$src  = '';
						$deps = array();
						$ver  = '';
						if ( is_array( $data ) ) {
							$src  = isset( $data['src'] ) ? $data['src'] : ( isset( $data['source'] ) ? $data['source'] : '' );
							$deps = isset( $data['dependencies'] ) ? $data['dependencies'] : ( isset( $data['deps'] ) ? $data['deps'] : array() );
							$ver  = isset( $data['version'] ) ? $data['version'] : ( isset( $data['ver'] ) ? $data['ver'] : '' );
							if ( ! is_array( $deps ) ) {
								$deps = array();
							}
						} elseif ( is_object( $data ) ) {
							$src  = isset( $data->src ) ? $data->src : '';
							$deps = isset( $data->dependencies ) ? $data->dependencies : ( isset( $data->deps ) ? $data->deps : array() );
							$ver  = isset( $data->version ) ? $data->version : ( isset( $data->ver ) ? $data->ver : '' );
						}

						$size       = 0;
						$local_path = '';
						if ( $src ) {
							$local_path = self::resolve_asset_path( $src, $abspath );
							if ( $local_path && file_exists( $local_path ) ) {
								$size = (int) filesize( $local_path );
							}
						}

						$attribution = array(
							'type' => 'unknown',
							'slug' => '',
							'name' => '',
						);
						if ( $local_path ) {
							$attribution = Attribution::classify( $local_path );
						} elseif ( $src ) {
							$attribution = self::classify_asset_url( $src );
						}
						// Handle-based for @wordpress/* is core.
						if ( 'unknown' === $attribution['type'] && 0 === strpos( $handle, '@wordpress/' ) ) {
							$attribution = array(
								'type' => 'core',
								'slug' => 'wordpress',
								'name' => 'WordPress Core',
							);
						}

						$total_size += $size;
						$modules[]   = array(
							'handle'      => $handle,
							'src'         => $src,
							'version'     => $ver,
							'deps'        => $deps,
							'size'        => $size,
							'attribution' => $attribution,
						);
					}
				}
			}
		}

		// Also check for import map if available (WP 6.8+).
		$import_map = array();
		if ( function_exists( 'wp_get_import_map' ) ) {
			$map = wp_get_import_map();
			if ( is_array( $map ) ) {
				$import_map = $map;
			}
		}

		// Sort by size desc.
		usort(
			$modules,
			function ( $a, $b ) {
				return $b['size'] <=> $a['size'];
			}
		);

		// Dependents graph + Interactivity API presence. Pure functions in
		// ModuleGraph so they stay unit-testable without WordPress.
		$modules       = ModuleGraph::add_dependents( $modules );
		$interactivity = ModuleGraph::detect_interactivity( $modules );

		return array(
			'modules'           => $modules,
			'count'             => count( $modules ),
			'total_size'        => $total_size,
			'import_map'        => $import_map,
			'has_interactivity' => $interactivity['has_interactivity'],
		);
	}

	/**
	 * Build phase marker offsets relative to request start.
	 *
	 * Returns an array of {name, offset_ns} entries for the timeline.
	 *
	 * @return array<int, array{name: string, offset_ns: int}>
	 */
	private function build_phase_offsets() {
		$offsets = array();
		foreach ( $this->phase_markers as $hook => $ts ) {
			if ( 'profiler_start' === $hook ) {
				continue; // Skip the start marker itself.
			}
			$offsets[] = array(
				'name'      => $hook,
				'offset_ns' => max( 0, $ts - $this->request_start_ns ),
			);
		}
		// Sort by offset ascending.
		usort(
			$offsets,
			function ( $a, $b ) {
				return $a['offset_ns'] <=> $b['offset_ns'];
			}
		);
		return $offsets;
	}

	/**
	 * Build the memory-over-time curve from phase-marker samples.
	 *
	 * Memory is sampled at each lifecycle phase marker (hooked at priority 0)
	 * plus a final reading here at compile time, giving an honest usage curve
	 * aligned to the request timeline. Returns ascending {offset_ns, bytes}
	 * points. The peak is reported separately in the summary.
	 *
	 * @return array<int, array{offset_ns: int, bytes: int}>
	 */
	private function build_memory_samples() {
		$samples = array();
		foreach ( $this->phase_memory as $hook => $bytes ) {
			$ts        = isset( $this->phase_markers[ $hook ] ) ? $this->phase_markers[ $hook ] : $this->request_start_ns;
			$samples[] = array(
				'offset_ns' => max( 0, $ts - $this->request_start_ns ),
				'bytes'     => (int) $bytes,
			);
		}
		// Final sample at end of request.
		$samples[] = array(
			'offset_ns' => max( 0, hrtime( true ) - $this->request_start_ns ),
			'bytes'     => memory_get_usage(),
		);
		usort(
			$samples,
			function ( $a, $b ) {
				return $a['offset_ns'] <=> $b['offset_ns'];
			}
		);
		return $samples;
	}

	/**
	 * Get the current user's role for the role pill.
	 *
	 * @return string  Role slug ('administrator', 'editor', etc.) or 'anonymous'.
	 */
	private static function get_current_role() {
		if ( ! function_exists( 'is_user_logged_in' ) || ! is_user_logged_in() ) {
			return 'anonymous';
		}
		$user = wp_get_current_user();
		if ( ! empty( $user->roles ) ) {
			return reset( $user->roles ); // First role.
		}
		return 'authenticated';
	}

	/**
	 * Get total database query count.
	 *
	 * @return int
	 */
	private static function get_query_count() {
		global $wpdb;
		return isset( $wpdb->num_queries ) ? (int) $wpdb->num_queries : 0;
	}

	/**
	 * Get individual query log if SAVEQUERIES is enabled.
	 *
	 * When $wpdb->queries includes a start_time (index 3, available
	 * since WP 5.1), each entry also gets offset_ns and duration_ns
	 * for timeline placement.
	 *
	 * @return array  Array of {sql, time_ms, caller, offset_ns?, duration_ns?} or empty array.
	 */
	private function get_query_log() {
		global $wpdb;

		if ( ! defined( 'SAVEQUERIES' ) || ! SAVEQUERIES ) {
			return array();
		}

		if ( empty( $wpdb->queries ) || ! is_array( $wpdb->queries ) ) {
			return array();
		}

		$has_offsets = $this->request_start_microtime > 0;

		$log = array();
		foreach ( $wpdb->queries as $q ) {
			$time_ms = isset( $q[1] ) ? round( (float) $q[1] * 1000, 2 ) : 0;

			$entry = array(
				'sql'     => isset( $q[0] ) ? self::sanitize_query( $q[0] ) : '',
				'time_ms' => $time_ms,
				'caller'  => isset( $q[2] ) ? $q[2] : '',
			);

			// $wpdb->queries[3] = microtime(true) when the query started.
			if ( $has_offsets && isset( $q[3] ) ) {
				$offset_s             = (float) $q[3] - $this->request_start_microtime;
				$entry['offset_ns']   = max( 0, (int) round( $offset_s * 1e9 ) );
				$entry['duration_ns'] = (int) round( $time_ms * 1e6 );
			}

			$log[] = $entry;
		}

		// Sort by time descending for the dashboard.
		usort(
			$log,
			function ( $a, $b ) {
				return $b['time_ms'] <=> $a['time_ms'];
			}
		);

		return $log;
	}

	/**
	 * Reduce a SQL query to verb + table name(s) only.
	 *
	 * Delegates to QueryReducer for tokenizer-based extraction.
	 *
	 * @see QueryReducer::reduce()
	 *
	 * @param string $sql Raw SQL query.
	 * @return string Reduced "VERB table[, table2]" string.
	 */
	private static function sanitize_query( $sql ) {
		return QueryReducer::reduce( $sql );
	}

	/**
	 * Collect enqueued scripts and styles.
	 *
	 * Called at shutdown, after wp_print_footer_scripts has run, so
	 * wp_scripts()->done and wp_styles()->done are populated.
	 *
	 * Each asset includes handle, src, version, dependencies, file size
	 * (local files only), location (header/footer), and attribution.
	 *
	 * @return array{scripts: array, styles: array, total_size: int, counts: array{scripts: int, styles: int}}
	 */
	private static function get_enqueued_assets() {
		$scripts = self::collect_asset_group( wp_scripts(), 'script' );
		$styles  = self::collect_asset_group( wp_styles(), 'style' );

		$total_size = 0;
		foreach ( $scripts as $s ) {
			$total_size += $s['size'];
		}
		foreach ( $styles as $s ) {
			$total_size += $s['size'];
		}

		return array(
			'scripts'    => $scripts,
			'styles'     => $styles,
			'total_size' => $total_size,
			'counts'     => array(
				'scripts' => count( $scripts ),
				'styles'  => count( $styles ),
			),
		);
	}

	/**
	 * Record how enqueued assets were delivered for this request.
	 *
	 * Core's do_concat registry flags cannot be read at shutdown: both
	 * registries are reset after every print run (WP_Scripts::reset()),
	 * so they always read false by the time a profile is compiled, even
	 * on requests where load-scripts.php chunks were printed. The
	 * settled per-request evidence is the $concatenate_scripts global
	 * that script_concat_settings() computes and print_head_scripts() /
	 * print_admin_styles() use to arm both registries, paired with proof
	 * the registry actually printed something (non-empty done list).
	 * Detects behavior, never constants: works on 7.2+ and usefully on
	 * older WordPress. Enabled-but-nothing-printed (admin-ajax, cron)
	 * honestly reports individual. Additive internal metadata; not
	 * Public API surface.
	 *
	 * @return array{scripts_concat: bool, styles_concat: bool, mode: string}
	 */
	private static function get_asset_delivery() {
		global $concatenate_scripts;

		$concat_enabled = isset( $concatenate_scripts ) ? (bool) $concatenate_scripts : false;
		$scripts_concat = null;
		$styles_concat  = null;

		if ( function_exists( 'wp_scripts' ) ) {
			$wp_scripts = wp_scripts();
			if ( $wp_scripts && isset( $wp_scripts->done ) ) {
				$scripts_concat = $concat_enabled && ! empty( $wp_scripts->done );
			}
		}

		if ( function_exists( 'wp_styles' ) ) {
			$wp_styles = wp_styles();
			if ( $wp_styles && isset( $wp_styles->done ) ) {
				$styles_concat = $concat_enabled && ! empty( $wp_styles->done );
			}
		}

		return array(
			'scripts_concat' => (bool) $scripts_concat,
			'styles_concat'  => (bool) $styles_concat,
			'mode'           => self::derive_delivery_mode( $scripts_concat, $styles_concat ),
		);
	}

	/**
	 * Derive the delivery mode from the two concat flags. Pure function.
	 *
	 * @param bool|null $scripts_concat  Scripts concat flag; null when the registry is unavailable.
	 * @param bool|null $styles_concat   Styles concat flag; null when the registry is unavailable.
	 * @return string  concatenated|individual|mixed|unknown
	 */
	public static function derive_delivery_mode( $scripts_concat, $styles_concat ) {
		if ( null === $scripts_concat || null === $styles_concat ) {
			return 'unknown';
		}
		if ( $scripts_concat && $styles_concat ) {
			return 'concatenated';
		}
		if ( ! $scripts_concat && ! $styles_concat ) {
			return 'individual';
		}
		return 'mixed';
	}

	/**
	 * Collect assets from a WP_Dependencies instance (scripts or styles).
	 *
	 * @param \WP_Dependencies $deps  The WP_Scripts or WP_Styles global.
	 * @param string           $kind  'script' or 'style'.
	 * @return array
	 */
	private static function collect_asset_group( $deps, $kind ) {
		if ( ! $deps || empty( $deps->done ) ) {
			return array();
		}

		$assets  = array();
		$abspath = wp_normalize_path( ABSPATH );

		foreach ( $deps->done as $handle ) {
			if ( ! isset( $deps->registered[ $handle ] ) ) {
				continue;
			}

			$obj = $deps->registered[ $handle ];
			$src = $obj->src ? $obj->src : '';

			// Resolve local path for file size and attribution.
			$local_path = '';
			$size       = 0;
			$location   = 'external';

			if ( empty( $src ) ) {
				// Empty src = inline/generated style (common with block themes).
				$location = 'inline';
			} else {
				$local_path = self::resolve_asset_path( $src, $abspath );
				if ( $local_path && file_exists( $local_path ) ) {
					$size     = (int) filesize( $local_path );
					$location = 'local';
				}
			}

			// Footer vs header (scripts only — styles are always header).
			if ( 'script' === $kind ) {
				$in_footer = isset( $obj->extra['group'] ) && 1 === (int) $obj->extra['group'];
				$location  = $in_footer ? 'footer' : 'header';
			}

			// Attribution via file path.
			$attribution = array(
				'type' => 'unknown',
				'slug' => '',
				'name' => '',
			);
			if ( $local_path ) {
				$attribution = Attribution::classify( $local_path );
			} elseif ( ! empty( $src ) ) {
				// Try attribution from URL path segments for known plugin/theme patterns.
				$attribution = self::classify_asset_url( $src );
			}

			// Handle-based attribution for wp-block-* and theme styles with no src.
			if ( 'unknown' === $attribution['type'] ) {
				if ( 0 === strpos( $handle, 'wp-block-' ) || 0 === strpos( $handle, 'wp-emoji' ) || 'core-block-supports' === $handle ) {
					$attribution = array(
						'type' => 'core',
						'slug' => 'wordpress',
						'name' => 'WordPress Core',
					);
				} elseif ( preg_match( '/^([a-z0-9-]+)-style$/', $handle, $hm ) ) {
					$theme = wp_get_theme( $hm[1] );
					if ( $theme->exists() ) {
						$attribution = array(
							'type' => 'theme',
							'slug' => $hm[1],
							'name' => $theme->get( 'Name' ) ? $theme->get( 'Name' ) : $hm[1],
						);
					}
				}
			}

			$assets[] = array(
				'handle'      => $handle,
				'src'         => $src,
				'version'     => $obj->ver ? $obj->ver : '',
				'deps'        => $obj->deps ? $obj->deps : array(),
				'size'        => $size,
				'location'    => $location,
				'attribution' => $attribution,
			);
		}

		// Sort by size descending (largest first).
		usort(
			$assets,
			function ( $a, $b ) {
				return $b['size'] <=> $a['size'];
			}
		);

		return $assets;
	}

	/**
	 * Resolve an enqueued asset URL to a local filesystem path.
	 *
	 * @param string $src      Asset source URL (relative or absolute).
	 * @param string $abspath  Normalized ABSPATH.
	 * @return string  Local path or empty string if external.
	 */
	private static function resolve_asset_path( $src, $abspath ) {
		// Handle protocol-relative URLs.
		if ( 0 === strpos( $src, '//' ) ) {
			$src = 'https:' . $src;
		}

		// Relative path (starts with /).
		if ( 0 === strpos( $src, '/' ) && 0 !== strpos( $src, '//' ) ) {
			$path = wp_normalize_path( $abspath . ltrim( $src, '/' ) );
			return file_exists( $path ) ? $path : '';
		}

		// Full URL — check if it's on this site.
		$site_url = wp_normalize_path( site_url( '/' ) );
		$home_url = wp_normalize_path( home_url( '/' ) );

		foreach ( array( $site_url, $home_url ) as $base ) {
			if ( 0 === strpos( $src, $base ) ) {
				$relative = substr( $src, strlen( $base ) );
				// Strip query string.
				$relative = strtok( $relative, '?' );
				$path     = wp_normalize_path( $abspath . $relative );
				return file_exists( $path ) ? $path : '';
			}
		}

		return '';
	}

	/**
	 * Attempt attribution from an asset URL's path segments.
	 *
	 * For external CDN assets or when local path resolution fails,
	 * looks for /plugins/slug/ or /themes/slug/ in the URL.
	 *
	 * @param string $src  Asset source URL.
	 * @return array{type: string, slug: string, name: string}
	 */
	private static function classify_asset_url( $src ) {
		$result = array(
			'type' => 'unknown',
			'slug' => '',
			'name' => '',
		);

		// Look for /wp-content/plugins/slug/ or /wp-content/themes/slug/.
		if ( preg_match( '#/wp-content/plugins/([^/]+)/#', $src, $m ) ) {
			$result['type'] = 'plugin';
			$result['slug'] = $m[1];
			$result['name'] = $m[1];
		} elseif ( preg_match( '#/wp-content/themes/([^/]+)/#', $src, $m ) ) {
			$result['type'] = 'theme';
			$result['slug'] = $m[1];
			$result['name'] = $m[1];
		} elseif ( preg_match( '#/wp-(?:admin|includes)/#', $src ) ) {
			$result['type'] = 'core';
			$result['slug'] = 'WordPress';
			$result['name'] = 'WordPress Core';
		}

		return $result;
	}
}

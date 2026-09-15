<?php
/**
 * Frontend performance experiment: RUM bridge + interactivity runtime signal.
 *
 * Opt-in (Settings → Profiling → Frontend Performance, default off). When
 * enabled AND the current request is being profiled, a tiny inline collector
 * is printed in wp_footer. It observes LCP and interaction latency with
 * PerformanceObserver and beacons the aggregates back to admin-ajax on
 * pagehide. Local-only: same-origin POST, no third parties, no cookies or
 * URLs in the payload — just millisecond aggregates and a random token.
 *
 * The token binds the beacon to one profiled request. It is a 128-bit random
 * UUID, single-use, 15-minute TTL, and is only ever printed into a page that
 * is already being profiled.
 *
 * Interactivity API store/watch timing is NOT measured yet: the client
 * currently reports only whether the runtime was present. Per-block watch()
 * cost needs lab verification against the WP 7.1 runtime before the
 * instrumentation is written.
 *
 * @package Scrutoscope
 */

namespace Scrutoscope\Profiler;

defined( 'ABSPATH' ) || exit;

/**
 * Owns the frontend experiment toggle, beacon injection, and beacon intake.
 */
class Frontend {

	/**
	 * Option key for the experiment toggle. Default off.
	 *
	 * @var string
	 */
	const OPTION = 'scrutoscope_frontend_profiling';

	/**
	 * Transient prefix binding a beacon token to its session/background request.
	 *
	 * @var string
	 */
	const TOKEN_PREFIX = 'scrutoscope_fe_token_';

	/**
	 * Transient prefix binding a beacon token to its saved profile row.
	 *
	 * @var string
	 */
	const PROFILE_PREFIX = 'scrutoscope_fe_profile_';

	/**
	 * Transient prefix for beacon payloads that arrived before finalization.
	 *
	 * @var string
	 */
	const PENDING_PREFIX = 'scrutoscope_fe_pending_';

	/**
	 * Token TTL in seconds (15 minutes).
	 *
	 * @var int
	 */
	const TOKEN_TTL = 900;

	/**
	 * Upper clamp for reported millisecond values (1 hour).
	 *
	 * @var float
	 */
	const MAX_MS = 3600000.0;

	/**
	 * Token generated for the current request, if the collector was injected.
	 *
	 * @var string
	 */
	private static $token = '';

	/**
	 * Whether the experiment is enabled.
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		return (bool) get_option( self::OPTION, false );
	}

	/**
	 * Whether RUM debug logging is on. Gates console output in the collector
	 * and error_log lines on the beacon intake, used to diagnose delivery
	 * failures (content blockers, CSP, etc.).
	 *
	 * Enable with: define( 'SCRUTOSCOPE_RUM_DEBUG', true );
	 *
	 * @return bool
	 */
	public static function is_debug() {
		return defined( 'SCRUTOSCOPE_RUM_DEBUG' ) && SCRUTOSCOPE_RUM_DEBUG;
	}

	/**
	 * Debug log helper. No-op unless is_debug().
	 *
	 * @param string $message Message to append after the [scrutoscope][rum] prefix.
	 */
	private static function log_debug( $message ) {
		if ( self::is_debug() ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( '[scrutoscope][rum] ' . $message );
		}
	}

	/**
	 * Register hooks. Called on plugins_loaded for every request; the hooks
	 * themselves bail out cheaply when the experiment is off.
	 */
	public static function register() {
		add_action( 'wp_footer', array( __CLASS__, 'maybe_inject' ), 9999 );
		// No nonce on the beacon: the profiling cookie (HMAC session) plus the
		// single-use token is the auth. nopriv is required because profiling
		// sessions intentionally work in logged-out/incognito browsers.
		add_action( 'wp_ajax_scrutoscope_frontend_beacon', array( __CLASS__, 'handle_beacon' ) );
		add_action( 'wp_ajax_nopriv_scrutoscope_frontend_beacon', array( __CLASS__, 'handle_beacon' ) );
	}

	/**
	 * Print the collector script in wp_footer when appropriate.
	 *
	 * Gate, cheapest checks first: admin/AJAX/cron/REST contexts, experiment
	 * toggle (autoloaded option, in-memory), then "is this request profiled".
	 * The collector never runs on ordinary page loads.
	 */
	public static function maybe_inject() {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
			return;
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return;
		}
		if ( ! self::is_enabled() ) {
			return;
		}
		if ( ! Profiler::instance()->is_profiling() ) {
			return;
		}

		$token       = wp_generate_uuid4();
		self::$token = $token;

		// Bind the token to this request. Background-sampled requests have no
		// session cookie; the token alone (128-bit, single-use, short TTL) is
		// the capability there.
		$binding = array(
			'session_id' => Session::get_session_id(),
			'background' => ! Session::has_valid_cookie(),
		);
		set_transient( self::TOKEN_PREFIX . $token, $binding, self::TOKEN_TTL );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static collector JS with escaped config values.
		echo self::build_collector( admin_url( 'admin-ajax.php' ), $token );
	}

	/**
	 * Token generated for the current request (empty when not injected).
	 *
	 * @return string
	 */
	public static function get_token() {
		return self::$token;
	}

	/**
	 * Validate a beacon token's shape (UUID v4).
	 *
	 * @param string $token  Candidate token.
	 * @return bool
	 */
	public static function is_valid_token( $token ) {
		return is_string( $token ) && 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $token );
	}

	/**
	 * Sanitize a beacon payload. Pure function — unit-tested.
	 *
	 * Returns millisecond aggregates only: no URLs, no cookies, no user data.
	 * INP here is the maximum observed interaction duration (a conservative,
	 * honestly-labeled approximation of Interaction to Next Paint).
	 *
	 * @param array $input  Raw $_POST payload.
	 * @return array  {lcp_ms: float, inp_ms: float, has_interactivity_runtime: bool}
	 */
	public static function sanitize_beacon( $input ) {
		$lcp = isset( $input['lcp_ms'] ) && is_numeric( $input['lcp_ms'] ) ? (float) $input['lcp_ms'] : 0.0;
		$inp = isset( $input['inp_ms'] ) && is_numeric( $input['inp_ms'] ) ? (float) $input['inp_ms'] : 0.0;

		$lcp = max( 0.0, min( $lcp, self::MAX_MS ) );
		$inp = max( 0.0, min( $inp, self::MAX_MS ) );

		return array(
			'lcp_ms'                    => round( $lcp, 1 ),
			'inp_ms'                    => round( $inp, 1 ),
			'has_interactivity_runtime' => ! empty( $input['ir'] ),
		);
	}

	/**
	 * Intake for the frontend beacon. Auth is the single-use token plus, for
	 * session profiling, the HMAC profiling cookie binding.
	 */
	public static function handle_beacon() {
		// Read-only intake of millisecond aggregates, not form processing —
		// the token (not a nonce) is the credential by design.
		// phpcs:ignore WordPress.Security.NonceVerification
		$raw_token = isset( $_POST['token'] ) ? wp_unslash( $_POST['token'] ) : '';
		$token     = is_string( $raw_token ) ? sanitize_text_field( $raw_token ) : '';

		if ( ! self::is_valid_token( $token ) ) {
			self::log_debug( 'beacon rejected: invalid token shape.' );
			wp_send_json_error( array( 'message' => 'Invalid token.' ), 400 );
		}

		$binding = get_transient( self::TOKEN_PREFIX . $token );
		if ( ! is_array( $binding ) ) {
			self::log_debug( 'beacon rejected: unknown or expired token ' . substr( $token, 0, 8 ) . '...' );
			wp_send_json_error( array( 'message' => 'Unknown or expired token.' ), 403 );
		}

		// Session-bound tokens additionally require the live profiling cookie.
		if ( empty( $binding['background'] ) ) {
			$session_id = isset( $binding['session_id'] ) ? $binding['session_id'] : '';
			if ( ! Session::has_valid_cookie() || Session::get_session_id() !== $session_id ) {
				self::log_debug( 'beacon rejected: session mismatch.' );
				wp_send_json_error( array( 'message' => 'Session mismatch.' ), 403 );
			}
		}

		// phpcs:ignore WordPress.Security.NonceVerification
		$clean = self::sanitize_beacon( wp_unslash( $_POST ) );

		// Single-use token.
		delete_transient( self::TOKEN_PREFIX . $token );

		$payload = array(
			'rum'           => array(
				'lcp_ms' => $clean['lcp_ms'],
				'inp_ms' => $clean['inp_ms'],
			),
			'interactivity' => array(
				'runtime_detected' => $clean['has_interactivity_runtime'],
			),
		);

		$profile_id = get_transient( self::PROFILE_PREFIX . $token );
		if ( $profile_id ) {
			delete_transient( self::PROFILE_PREFIX . $token );
			Storage::merge_profile_data( (int) $profile_id, $payload );
			self::log_debug(
				sprintf(
					'beacon received: lcp_ms=%s inp_ms=%s ir=%d profile=%d',
					$clean['lcp_ms'],
					$clean['inp_ms'],
					$clean['has_interactivity_runtime'] ? 1 : 0,
					$profile_id
				)
			);
		} else {
			// Beacon beat finalization (shutdown runs after the response is
			// flushed). Stash it; finalize() merges on save.
			set_transient( self::PENDING_PREFIX . $token, $payload, 5 * MINUTE_IN_SECONDS );
			self::log_debug( 'beacon received before finalize; stashed as pending.' );
		}

		wp_send_json_success( array( 'received' => true ) );
	}

	/**
	 * Called by Profiler::finalize() after the profile row is saved.
	 *
	 * Links the request token to the profile row and merges any beacon
	 * payload that arrived before finalization.
	 *
	 * @param int $profile_id  Saved profile row ID.
	 */
	public static function link_token_to_profile( $profile_id ) {
		if ( '' === self::$token || $profile_id <= 0 ) {
			return;
		}

		set_transient( self::PROFILE_PREFIX . self::$token, (int) $profile_id, self::TOKEN_TTL );

		$pending = get_transient( self::PENDING_PREFIX . self::$token );
		if ( is_array( $pending ) ) {
			delete_transient( self::PENDING_PREFIX . self::$token );
			delete_transient( self::PROFILE_PREFIX . self::$token );
			Storage::merge_profile_data( (int) $profile_id, $pending );
		}
	}

	/**
	 * Build the inline collector script.
	 *
	 * Vanilla JS, no dependencies: PerformanceObserver for LCP and event
	 * timing (INP approximation), sendBeacon with a Blob body (so PHP parses
	 * it as form fields) and a fetch+keepalive fallback. Everything is
	 * wrapped in try/catch — the collector must never break the page.
	 *
	 * @param string $ajax_url  admin-ajax.php URL.
	 * @param string $token     Beacon token for this request.
	 * @return string  Inline <script> tag.
	 */
	public static function build_collector( $ajax_url, $token ) {
		$config = wp_json_encode(
			array(
				'ajaxUrl' => $ajax_url,
				'token'   => $token,
				'debug'   => self::is_debug(),
			)
		);

		$js = <<<'JS'
(function(){
var cfg = __SCRUTOSCOPE_FE_CONFIG__;
if (!cfg || !cfg.token || !cfg.ajaxUrl) { return; }
var rum = { lcp_ms: 0, inp_ms: 0 };
try {
if ('PerformanceObserver' in window) {
var lcpObs = new PerformanceObserver(function(list) {
var entries = list.getEntries();
var last = entries[entries.length - 1];
if (last) { rum.lcp_ms = Math.round(last.renderTime || last.loadTime || 0); }
});
try { lcpObs.observe({ type: 'largest-contentful-paint', buffered: true }); } catch (e) {}
var inpObs = new PerformanceObserver(function(list) {
var entries = list.getEntries();
for (var i = 0; i < entries.length; i++) {
var en = entries[i];
if (en.interactionId && en.duration > rum.inp_ms) { rum.inp_ms = Math.round(en.duration); }
}
});
try { inpObs.observe({ type: 'event', buffered: true }); } catch (e) {}
}
} catch (e) {}
var sent = false;
function log() {
if (!cfg.debug || !window.console || !console.log) { return; }
try { console.log.apply(console, ['[scrutoscope][rum]'].concat(Array.prototype.slice.call(arguments))); } catch (e) {}
}
log('collector init, token ' + String(cfg.token).slice(0, 8) + '...');
function send() {
if (sent) { log('send skipped: already sent'); return; }
sent = true;
var ir = (window.wp && window.wp.interactivity) ? '1' : '0';
log('pagehide: sending beacon', 'lcp_ms=' + rum.lcp_ms, 'inp_ms=' + rum.inp_ms, 'ir=' + ir);
try {
var params = 'action=scrutoscope_frontend_beacon'
+ '&token=' + encodeURIComponent(cfg.token)
+ '&lcp_ms=' + encodeURIComponent(String(rum.lcp_ms))
+ '&inp_ms=' + encodeURIComponent(String(rum.inp_ms))
+ '&ir=' + ir;
if (navigator.sendBeacon) {
var ok = navigator.sendBeacon(cfg.ajaxUrl, new Blob([params], { type: 'application/x-www-form-urlencoded' }));
log('sendBeacon returned', ok);
if (!ok) { log('sendBeacon returned false: request blocked (content blocker or CSP connect-src) or payload too large'); }
} else if (window.fetch) {
log('sendBeacon unavailable, using fetch keepalive fallback');
fetch(cfg.ajaxUrl, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: params, keepalive: true, credentials: 'same-origin' }).then(function(res) { log('fetch fallback response', res.status); }, function(err) { log('fetch fallback failed', String(err && err.message || err)); });
} else {
log('no transport available: neither sendBeacon nor fetch');
}
} catch (e) { log('send threw', String(e && e.message || e)); }
}
window.addEventListener('pagehide', send);
try {
document.addEventListener('visibilitychange', function() {
if (document.visibilityState === 'hidden') { send(); }
});
} catch (e) {}
})();
JS;

		$js = str_replace( '__SCRUTOSCOPE_FE_CONFIG__', $config, $js );

		return '<script>' . $js . '</script>';
	}
}

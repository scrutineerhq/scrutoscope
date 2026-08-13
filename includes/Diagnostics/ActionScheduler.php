<?php
/**
 * Action Scheduler health diagnostic.
 *
 * Provides a read-only lens on WooCommerce's job queue (Action Scheduler)
 * custom tables. Does not schedule or mutate anything — purely inspects.
 *
 * @package Scrutoscope\Diagnostics
 */

namespace Scrutoscope\Diagnostics;

defined( 'ABSPATH' ) || exit;

/**
 * Collect Action Scheduler queue health.
 */
class ActionScheduler {

	/**
	 * Collect queue health snapshot.
	 *
	 * Table: {prefix}actionscheduler_actions (AS 3.0+).
	 * Statuses observed: pending, in-progress, failed, canceled, complete.
	 * Some installations use 'cancelled' (UK spelling) — handled as alias.
	 *
	 * @return array{
	 *   available: bool,
	 *   table?: string,
	 *   counts?: array,
	 *   oldest_pending?: array|null,
	 *   slowest_recent?: array|null,
	 *   recent_failed?: array|null,
	 *   error?: string
	 * }
	 */
	public static function collect() {
		global $wpdb;

		$table = $wpdb->prefix . 'actionscheduler_actions';

		// Check existence.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );

		if ( $exists !== $table ) {
			return array(
				'available' => false,
				'table'     => $table,
			);
		}

		// Counts per status — single GROUP BY query.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$raw_counts = $wpdb->get_results( "SELECT status, COUNT(*) AS cnt FROM {$table} GROUP BY status", ARRAY_A );

		$counts = array(
			'pending'     => 0,
			'in_progress' => 0,
			'failed'      => 0,
			'canceled'    => 0,
			'complete'    => 0,
			'total'       => 0,
		);

		if ( is_array( $raw_counts ) ) {
			foreach ( $raw_counts as $row ) {
				$status = isset( $row['status'] ) ? $row['status'] : '';
				$cnt    = isset( $row['cnt'] ) ? (int) $row['cnt'] : 0;

				// Normalize hyphen/underscore.
				if ( 'in-progress' === $status ) {
					$counts['in_progress'] += $cnt;
				} elseif ( 'pending' === $status ) {
					$counts['pending'] += $cnt;
				} elseif ( 'failed' === $status ) {
					$counts['failed'] += $cnt;
				} elseif ( 'canceled' === $status || 'cancelled' === $status ) {
					$counts['canceled'] += $cnt;
				} elseif ( 'complete' === $status ) {
					$counts['complete'] += $cnt;
				}

				$counts['total'] += $cnt;
			}
		}

		// Oldest pending.
		// Table name is $wpdb->prefix . 'actionscheduler_actions' — safe, not user input. No placeholders for table names in $wpdb->prepare().
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$oldest = $wpdb->get_row(
			"SELECT action_id, hook, scheduled_date_gmt, status FROM {$table} WHERE status = 'pending' ORDER BY scheduled_date_gmt ASC LIMIT 1",
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$oldest_pending = null;
		if ( is_array( $oldest ) && ! empty( $oldest ) ) {
			$scheduled_gmt = isset( $oldest['scheduled_date_gmt'] ) ? $oldest['scheduled_date_gmt'] : '';
			$age_seconds   = 0;
			if ( '' !== $scheduled_gmt ) {
				$ts = strtotime( $scheduled_gmt . ' UTC' );
				if ( false !== $ts ) {
					$age_seconds = time() - $ts;
					if ( $age_seconds < 0 ) {
						$age_seconds = 0;
					}
				}
			}

			$oldest_pending = array(
				'action_id'     => isset( $oldest['action_id'] ) ? (int) $oldest['action_id'] : 0,
				'hook'          => isset( $oldest['hook'] ) ? $oldest['hook'] : '',
				'scheduled_gmt' => $scheduled_gmt,
				'age_seconds'   => $age_seconds,
				'age_human'     => self::human_interval( $age_seconds ),
			);
		}

		// Slowest recent — AS doesn't store runtime natively. We approximate
		// via most-recent completed entries and expose last_attempt_gmt so
		// consumers can see recency. Duration estimate remains null unless
		// future AS versions add it.
		// Table name is $wpdb->prefix . 'actionscheduler_actions' — safe, not user input. No placeholders for table names in $wpdb->prepare().
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$recent_complete = $wpdb->get_row(
			"SELECT action_id, hook, scheduled_date_gmt, last_attempt_gmt FROM {$table} WHERE status = 'complete' ORDER BY last_attempt_gmt DESC LIMIT 1",
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$slowest_recent = null;
		if ( is_array( $recent_complete ) && ! empty( $recent_complete ) ) {
			$sched = isset( $recent_complete['scheduled_date_gmt'] ) ? $recent_complete['scheduled_date_gmt'] : '';
			$last  = isset( $recent_complete['last_attempt_gmt'] ) ? $recent_complete['last_attempt_gmt'] : '';
			$est   = null;

			if ( '' !== $sched && '' !== $last ) {
				$ts_s = strtotime( $sched . ' UTC' );
				$ts_l = strtotime( $last . ' UTC' );
				if ( false !== $ts_s && false !== $ts_l && $ts_l >= $ts_s ) {
					$est = ( $ts_l - $ts_s ) * 1000;
				}
			}

			$slowest_recent = array(
				'action_id'            => isset( $recent_complete['action_id'] ) ? (int) $recent_complete['action_id'] : 0,
				'hook'                 => isset( $recent_complete['hook'] ) ? $recent_complete['hook'] : '',
				'scheduled_gmt'        => $sched,
				'last_attempt_gmt'     => $last,
				'duration_estimate_ms' => $est,
			);
		}

		// Recent failed — useful to surface webhook/renewal breakage.
		// Table name is $wpdb->prefix . 'actionscheduler_actions' — safe, not user input. No placeholders for table names in $wpdb->prepare().
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$recent_failed = $wpdb->get_row(
			"SELECT action_id, hook, scheduled_date_gmt, last_attempt_gmt, status FROM {$table} WHERE status = 'failed' ORDER BY last_attempt_gmt DESC LIMIT 1",
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$recent_failed_out = null;
		if ( is_array( $recent_failed ) && ! empty( $recent_failed ) ) {
			$recent_failed_out = array(
				'action_id'        => isset( $recent_failed['action_id'] ) ? (int) $recent_failed['action_id'] : 0,
				'hook'             => isset( $recent_failed['hook'] ) ? $recent_failed['hook'] : '',
				'scheduled_gmt'    => isset( $recent_failed['scheduled_date_gmt'] ) ? $recent_failed['scheduled_date_gmt'] : '',
				'last_attempt_gmt' => isset( $recent_failed['last_attempt_gmt'] ) ? $recent_failed['last_attempt_gmt'] : '',
			);
		}

		return array(
			'available'      => true,
			'table'          => $table,
			'counts'         => $counts,
			'oldest_pending' => $oldest_pending,
			'slowest_recent' => $slowest_recent,
			'recent_failed'  => $recent_failed_out,
		);
	}

	/**
	 * Human-readable interval.
	 *
	 * @param int $seconds Seconds.
	 * @return string
	 */
	private static function human_interval( $seconds ) {
		$seconds = max( 0, (int) $seconds );

		if ( $seconds < 60 ) {
			return $seconds . 's';
		}
		if ( $seconds < 3600 ) {
			return round( $seconds / 60 ) . 'm';
		}
		if ( $seconds < 86400 ) {
			return round( $seconds / 3600, 1 ) . 'h';
		}
		return round( $seconds / 86400, 1 ) . 'd';
	}
}

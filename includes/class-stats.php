<?php
/**
 * Video stats from Cloudflare GraphQL Analytics (cached) and the
 * "Top videos" dashboard widget.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later):
 * projects/packages/videopress/src/class-stats.php (featured stats idea).
 *
 * @package VideoBlockForCloudflare
 */

namespace VideoBlockForCloudflare;

defined( 'ABSPATH' ) || exit;

/**
 * Stats service.
 */
final class Stats {

	/**
	 * Allowed periods (days).
	 */
	const PERIODS = array( 7, 30, 90 );

	/**
	 * Success cache lifetime.
	 */
	const CACHE_TTL = HOUR_IN_SECONDS;

	/**
	 * Failure cache lifetime (GraphQL is cost-limited; avoid hammering).
	 */
	const ERROR_TTL = 10 * MINUTE_IN_SECONDS;

	/**
	 * Group limit per GraphQL dataset.
	 */
	const GROUP_LIMIT = 10000;

	/**
	 * Number of top videos returned.
	 */
	const TOP_LIMIT = 10;

	/**
	 * Hook up.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'wp_dashboard_setup', array( $this, 'add_dashboard_widget' ) );
	}

	/**
	 * Normalize a period.
	 *
	 * @param mixed $period Raw period.
	 * @return int
	 */
	public static function sanitize_period( $period ): int {
		$period = (int) $period;
		return in_array( $period, self::PERIODS, true ) ? $period : 7;
	}

	/**
	 * Transient key for a query.
	 *
	 * @param int    $period Days.
	 * @param string $uid    Optional uid filter.
	 * @return string
	 */
	public static function cache_key( int $period, string $uid = '' ): string {
		return 'vbfc_stats_' . md5( Options::get_account_id() . '|' . $period . '|' . $uid );
	}

	/**
	 * Get stats (cached).
	 *
	 * @param int    $period  7, 30 or 90 days.
	 * @param string $uid     Optional Stream UID to filter on.
	 * @param bool   $refresh Bypass the cache.
	 * @return array
	 */
	public static function get( int $period = 7, string $uid = '', bool $refresh = false ): array {
		$period = self::sanitize_period( $period );
		$uid    = '' !== $uid ? Utils::sanitize_uid( strtolower( $uid ) ) : '';

		$range = self::date_range( $period );

		if ( ! Status::has_credentials() ) {
			return self::unavailable( $period, $uid, $range, __( 'Cloudflare Stream is not configured.', 'video-block-for-cloudflare' ), 'vbfc_not_configured' );
		}

		$key = self::cache_key( $period, $uid );
		if ( ! $refresh ) {
			$cached = get_transient( $key );
			if ( is_array( $cached ) ) {
				$cached['cached'] = true;
				return $cached;
			}
		}

		$result = self::fetch( $period, $uid, $range );
		set_transient( $key, $result, $result['available'] ? self::CACHE_TTL : self::ERROR_TTL );
		$result['cached'] = false;

		return $result;
	}

	/**
	 * Delete cached stats.
	 *
	 * @return void
	 */
	public static function flush(): void {
		foreach ( self::PERIODS as $period ) {
			delete_transient( self::cache_key( $period ) );
		}
	}

	/**
	 * First/last day (UTC, inclusive) for a period.
	 *
	 * @param int $period Days.
	 * @return array{start: string, end: string}
	 */
	private static function date_range( int $period ): array {
		$now = time();
		return array(
			'start' => gmdate( 'Y-m-d', $now - ( $period - 1 ) * DAY_IN_SECONDS ),
			'end'   => gmdate( 'Y-m-d', $now ),
		);
	}

	/**
	 * Build the GraphQL query.
	 *
	 * @param bool   $with_views Include the playback events dataset.
	 * @param string $uid        Optional uid filter.
	 * @return string
	 */
	private static function build_query( bool $with_views, string $uid ): string {
		$filter    = '{ date_geq: $start, date_leq: $end' . ( '' !== $uid ? ', uid: $uid' : '' ) . ' }';
		$variables = '$accountTag: string!, $start: Date!, $end: Date!' . ( '' !== $uid ? ', $uid: string!' : '' );

		$query  = 'query VbfcStreamStats(' . $variables . ') { viewer { accounts(filter: { accountTag: $accountTag }) { ';
		$query .= 'streamMinutesViewedAdaptiveGroups(limit: ' . self::GROUP_LIMIT . ', filter: ' . $filter . ', orderBy: [sum_minutesViewed_DESC]) { sum { minutesViewed } dimensions { uid date } } ';
		if ( $with_views ) {
			$query .= 'videoPlaybackEventsAdaptiveGroups(limit: ' . self::GROUP_LIMIT . ', filter: ' . $filter . ') { count dimensions { uid date } } ';
		}
		$query .= '} } }';
		return $query;
	}

	/**
	 * Run the GraphQL query and shape the result.
	 *
	 * @param int    $period Days.
	 * @param string $uid    Optional uid filter.
	 * @param array  $range  Date range.
	 * @return array
	 */
	private static function fetch( int $period, string $uid, array $range ): array {
		$variables = array(
			'accountTag' => Options::get_account_id(),
			'start'      => $range['start'],
			'end'        => $range['end'],
		);
		if ( '' !== $uid ) {
			$variables['uid'] = $uid;
		}

		// Try minutes + views; fall back to minutes only when the playback
		// events dataset is not available to this token/account.
		$account = null;
		$error   = '';
		foreach ( array( true, false ) as $with_views ) {
			$response = self::run_query( self::build_query( $with_views, $uid ), $variables );
			if ( is_wp_error( $response ) ) {
				$error = $response->get_error_message();
				continue;
			}
			$account = $response;
			break;
		}

		if ( null === $account ) {
			return self::unavailable( $period, $uid, $range, '' !== $error ? $error : __( 'Analytics are not available for this API token.', 'video-block-for-cloudflare' ), 'vbfc_stats_unavailable' );
		}

		// Aggregate.
		$days = array();
		for ( $ts = strtotime( $range['start'] . ' 00:00:00 UTC' ), $end = strtotime( $range['end'] . ' 00:00:00 UTC' ); $ts <= $end; $ts += DAY_IN_SECONDS ) {
			$days[ gmdate( 'Y-m-d', $ts ) ] = array(
				'date'    => gmdate( 'Y-m-d', $ts ),
				'minutes' => 0.0,
				'views'   => 0,
			);
		}
		$videos = array();

		$minute_groups = isset( $account['streamMinutesViewedAdaptiveGroups'] ) && is_array( $account['streamMinutesViewedAdaptiveGroups'] ) ? $account['streamMinutesViewedAdaptiveGroups'] : array();
		foreach ( $minute_groups as $group ) {
			$minutes = isset( $group['sum']['minutesViewed'] ) ? (float) $group['sum']['minutesViewed'] : 0.0;
			$date    = isset( $group['dimensions']['date'] ) ? (string) $group['dimensions']['date'] : '';
			$g_uid   = isset( $group['dimensions']['uid'] ) ? strtolower( (string) $group['dimensions']['uid'] ) : '';
			if ( isset( $days[ $date ] ) ) {
				$days[ $date ]['minutes'] += $minutes;
			}
			if ( Utils::is_valid_uid( $g_uid ) ) {
				if ( ! isset( $videos[ $g_uid ] ) ) {
					$videos[ $g_uid ] = array(
						'minutes' => 0.0,
						'views'   => 0,
					);
				}
				$videos[ $g_uid ]['minutes'] += $minutes;
			}
		}

		$view_groups = isset( $account['videoPlaybackEventsAdaptiveGroups'] ) && is_array( $account['videoPlaybackEventsAdaptiveGroups'] ) ? $account['videoPlaybackEventsAdaptiveGroups'] : array();
		foreach ( $view_groups as $group ) {
			$count = isset( $group['count'] ) ? (int) $group['count'] : 0;
			$date  = isset( $group['dimensions']['date'] ) ? (string) $group['dimensions']['date'] : '';
			$g_uid = isset( $group['dimensions']['uid'] ) ? strtolower( (string) $group['dimensions']['uid'] ) : '';
			if ( isset( $days[ $date ] ) ) {
				$days[ $date ]['views'] += $count;
			}
			if ( Utils::is_valid_uid( $g_uid ) ) {
				if ( ! isset( $videos[ $g_uid ] ) ) {
					$videos[ $g_uid ] = array(
						'minutes' => 0.0,
						'views'   => 0,
					);
				}
				$videos[ $g_uid ]['views'] += $count;
			}
		}

		uasort(
			$videos,
			static function ( $a, $b ) {
				$cmp = $b['minutes'] <=> $a['minutes'];
				return 0 !== $cmp ? $cmp : $b['views'] <=> $a['views'];
			}
		);

		$top = array();
		foreach ( array_slice( $videos, 0, self::TOP_LIMIT, true ) as $video_uid => $totals ) {
			$attachment_id = class_exists( Attachment::class ) ? Attachment::find_by_uid( (string) $video_uid ) : 0;
			$top[]         = array(
				'uid'           => (string) $video_uid,
				'attachment_id' => $attachment_id,
				'title'         => $attachment_id ? wp_strip_all_tags( (string) get_post_field( 'post_title', $attachment_id, 'raw' ) ) : '',
				'minutes'       => round( $totals['minutes'], 2 ),
				'views'         => (int) $totals['views'],
			);
		}

		$by_day = array_values(
			array_map(
				static function ( $day ) {
					$day['minutes'] = round( $day['minutes'], 2 );
					return $day;
				},
				$days
			)
		);

		$total_minutes = array_sum( array_column( $by_day, 'minutes' ) );
		$total_views   = array_sum( array_column( $by_day, 'views' ) );

		$result = array(
			'available'    => true,
			'period'       => $period,
			'uid'          => $uid,
			'start'        => $range['start'],
			'end'          => $range['end'],
			'has_views'    => ! empty( $view_groups ) || isset( $account['videoPlaybackEventsAdaptiveGroups'] ),
			'totals'       => array(
				'minutes_viewed' => round( (float) $total_minutes, 2 ),
				'views'          => (int) $total_views,
			),
			'by_day'       => $by_day,
			'top'          => $top,
			'generated_at' => time(),
		);

		/**
		 * Filters computed stats before caching.
		 *
		 * @param array $result Stats.
		 */
		return (array) apply_filters( 'vbfc_stats', $result );
	}

	/**
	 * Run a GraphQL query; return the first account node or WP_Error.
	 *
	 * @param string $query     Query.
	 * @param array  $variables Variables.
	 * @return array|\WP_Error
	 */
	private static function run_query( string $query, array $variables ) {
		try {
			$response = Plugin::instance()->client()->graphql( $query, $variables );
		} catch ( \Exception $e ) {
			return new \WP_Error( 'vbfc_stats_error', $e->getMessage() );
		}

		if ( ! is_array( $response ) ) {
			return new \WP_Error( 'vbfc_stats_error', __( 'Unexpected analytics response.', 'video-block-for-cloudflare' ) );
		}

		if ( ! empty( $response['errors'] ) && is_array( $response['errors'] ) ) {
			$first   = reset( $response['errors'] );
			$message = is_array( $first ) && isset( $first['message'] ) ? (string) $first['message'] : __( 'Analytics query failed.', 'video-block-for-cloudflare' );
			return new \WP_Error( 'vbfc_stats_error', $message );
		}

		$data = isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : $response;
		if ( ! isset( $data['viewer']['accounts'] ) || ! is_array( $data['viewer']['accounts'] ) ) {
			return new \WP_Error( 'vbfc_stats_error', __( 'Unexpected analytics response.', 'video-block-for-cloudflare' ) );
		}

		$account = reset( $data['viewer']['accounts'] );
		return is_array( $account ) ? $account : array();
	}

	/**
	 * "Unavailable" result.
	 *
	 * @param int    $period  Days.
	 * @param string $uid     Uid filter.
	 * @param array  $range   Date range.
	 * @param string $message Error message.
	 * @param string $code    Error code.
	 * @return array
	 */
	private static function unavailable( int $period, string $uid, array $range, string $message, string $code ): array {
		return array(
			'available'    => false,
			'period'       => $period,
			'uid'          => $uid,
			'start'        => $range['start'],
			'end'          => $range['end'],
			'error'        => $message,
			'error_code'   => $code,
			'has_views'    => false,
			'totals'       => array(
				'minutes_viewed' => 0,
				'views'          => 0,
			),
			'by_day'       => array(),
			'top'          => array(),
			'generated_at' => time(),
		);
	}

	/**
	 * Register the dashboard widget.
	 *
	 * @return void
	 */
	public function add_dashboard_widget(): void {
		if ( ! current_user_can( 'upload_files' ) || ! Status::has_credentials() ) {
			return;
		}
		wp_add_dashboard_widget(
			'vbfc_top_videos',
			__( 'Top Cloudflare Stream videos', 'video-block-for-cloudflare' ),
			array( $this, 'render_dashboard_widget' )
		);
	}

	/**
	 * Render the dashboard widget (top 5 videos, last 7 days).
	 *
	 * @return void
	 */
	public function render_dashboard_widget(): void {
		if ( ! current_user_can( 'upload_files' ) ) {
			return;
		}

		$stats     = self::get( 7 );
		$stats_url = admin_url( 'upload.php?page=vbfc#/stats' );

		if ( empty( $stats['available'] ) ) {
			echo '<p>' . esc_html__( 'Video statistics are not available.', 'video-block-for-cloudflare' ) . '</p>';
			if ( ! empty( $stats['error'] ) ) {
				echo '<p class="description">' . esc_html( (string) $stats['error'] ) . '</p>';
			}
			echo '<p class="description">' . esc_html__( 'Statistics need an API token with the Account Analytics: Read permission.', 'video-block-for-cloudflare' ) . '</p>';
			return;
		}

		printf(
			'<p>%s</p>',
			esc_html(
				sprintf(
					/* translators: 1: minutes viewed, 2: number of views. */
					__( 'Last 7 days: %1$s minutes viewed, %2$s views.', 'video-block-for-cloudflare' ),
					number_format_i18n( (float) $stats['totals']['minutes_viewed'], 0 ),
					number_format_i18n( (int) $stats['totals']['views'] )
				)
			)
		);

		$top = array_slice( (array) $stats['top'], 0, 5 );
		if ( empty( $top ) ) {
			echo '<p>' . esc_html__( 'No videos were watched in the last 7 days.', 'video-block-for-cloudflare' ) . '</p>';
		} else {
			echo '<table class="widefat striped vbfc-top-videos"><thead><tr>';
			echo '<th scope="col">' . esc_html__( 'Video', 'video-block-for-cloudflare' ) . '</th>';
			echo '<th scope="col" class="num">' . esc_html__( 'Views', 'video-block-for-cloudflare' ) . '</th>';
			echo '<th scope="col" class="num">' . esc_html__( 'Minutes', 'video-block-for-cloudflare' ) . '</th>';
			echo '</tr></thead><tbody>';
			foreach ( $top as $row ) {
				$title = '' !== $row['title'] ? $row['title'] : $row['uid'];
				echo '<tr><td>';
				if ( ! empty( $row['attachment_id'] ) ) {
					echo '<a href="' . esc_url( admin_url( 'upload.php?page=vbfc#/video/' . (int) $row['attachment_id'] ) ) . '">' . esc_html( $title ) . '</a>';
				} else {
					echo '<code>' . esc_html( $title ) . '</code>';
				}
				echo '</td>';
				echo '<td class="num">' . esc_html( number_format_i18n( (int) $row['views'] ) ) . '</td>';
				echo '<td class="num">' . esc_html( number_format_i18n( (float) $row['minutes'], 1 ) ) . '</td>';
				echo '</tr>';
			}
			echo '</tbody></table>';
		}

		echo '<p><a href="' . esc_url( $stats_url ) . '">' . esc_html__( 'View all video stats', 'video-block-for-cloudflare' ) . '</a></p>';
	}
}

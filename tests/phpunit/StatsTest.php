<?php
/**
 * Stats + Rest\Stats_Controller (spec §5.8).
 *
 * @package VideoBlockForCloudflare\Tests
 */

/**
 * @covers \VideoBlockForCloudflare\Stats
 * @covers \VideoBlockForCloudflare\Rest\Stats_Controller
 */
class StatsTest extends VBFC_TestCase {

	public function set_up() {
		parent::set_up();
		$this->require_classes( 'Stats', 'Rest\Stats_Controller' );
	}

	public function test_stats_endpoint() {
		$id = $this->create_stream_attachment( CF_Mock::UID_READY, array( 'title' => 'Sunrise' ) );
		$this->login( 'author' );
		CF_Mock::reset();

		$response = $this->rest( 'GET', '/vbfc/v1/stats', array( 'period' => 7 ) );
		$this->assertStatus( 200, $response );
		$data = $response->get_data();

		$this->assertTrue( $data['available'] );
		$this->assertEquals( 7, $data['period'] );
		// Fixture (7 days, moved by CF_Mock into the requested window): UID_READY 40..70 minutes/day (385)
		// + UID_PROCESSING 52 = 437 minutes. Views are not reported: the playback
		// events dataset is fed by the Stream iframe player, not video.js.
		$this->assertEqualsWithDelta( 437, $data['totals']['minutes_viewed'], 0.01 );
		$this->assertFalse( $data['has_views'] );
		$this->assertEquals( 0, $data['totals']['views'] );

		$this->assertNotEmpty( $data['by_day'] );
		foreach ( $data['by_day'] as $day ) {
			$this->assertArrayHasKey( 'date', $day );
			$this->assertArrayHasKey( 'minutes', $day );
			$this->assertArrayHasKey( 'views', $day );
		}

		$top = $data['top'];
		$this->assertSame( CF_Mock::UID_READY, $top[0]['uid'] );
		$this->assertSame( $id, (int) $top[0]['attachment_id'] );
		$this->assertSame( 'Sunrise', $top[0]['title'] );
		$this->assertEqualsWithDelta( 385, $top[0]['minutes'], 0.01 );
		$this->assertEquals( 0, $top[0]['views'] );
		$this->assertEqualsWithDelta( 52, $top[1]['minutes'], 0.01 );
		$this->assertEqualsWithDelta( $data['totals']['minutes_viewed'], array_sum( wp_list_pluck( $data['by_day'], 'minutes' ) ), 0.01 );
		$this->assertEquals( $data['totals']['views'], array_sum( wp_list_pluck( $data['by_day'], 'views' ) ) );
		$this->assertSame( CF_Mock::UID_PROCESSING, $top[1]['uid'] );

		$request = CF_Mock::last_request( 'POST', '#^/graphql$#' );
		$this->assertNotNull( $request );
		$this->assertStringContainsString( 'streamMinutesViewedAdaptiveGroups', $request['json']['query'] );
		$this->assertStringNotContainsString( 'videoPlaybackEventsAdaptiveGroups', $request['json']['query'] );
		$this->assertSame( 1, CF_Mock::count( 'POST', '#^/graphql$#' ), 'One query per cache miss' );
		$this->assertStringContainsString( CF_Mock::ACCOUNT_ID, wp_json_encode( $request['json']['variables'] ) );
	}

	public function test_stats_are_cached() {
		$this->login( 'author' );
		$this->rest( 'GET', '/vbfc/v1/stats', array( 'period' => 30 ) );
		$this->rest( 'GET', '/vbfc/v1/stats', array( 'period' => 30 ) );
		$this->assertSame( 1, CF_Mock::count( 'POST', '#^/graphql$#' ), 'GraphQL results are cached per range' );

		$this->rest( 'GET', '/vbfc/v1/stats', array( 'period' => 90 ) );
		$this->assertSame( 2, CF_Mock::count( 'POST', '#^/graphql$#' ), 'A different range is a different cache entry' );
	}

	public function test_stats_for_one_uid() {
		$this->login( 'author' );
		$response = $this->rest(
			'GET',
			'/vbfc/v1/stats',
			array(
				'period' => 7,
				'uid'    => CF_Mock::UID_READY,
			)
		);
		$this->assertStatus( 200, $response );
		$this->assertStringContainsString( CF_Mock::UID_READY, wp_json_encode( CF_Mock::last_request( 'POST', '#^/graphql$#' )['json'] ) );
	}

	public function test_stats_graphql_error() {
		$this->login( 'author' );
		CF_Mock::respond( 'POST', '#^/graphql$#', 200, CF_Mock::fixture( 'graphql-error' ) );
		$response = $this->rest( 'GET', '/vbfc/v1/stats', array( 'period' => 7 ) );
		$this->assertStatus( 200, $response );
		$this->assertFalse( $response->get_data()['available'] );
		$this->assertNotEmpty( $response->get_data()['error'] );
	}

	public function test_stats_permission_error() {
		$this->login( 'author' );
		CF_Mock::respond( 'POST', '#^/graphql$#', 403, CF_Mock::fixture( 'error-auth' ) );
		$data = $this->rest( 'GET', '/vbfc/v1/stats', array( 'period' => 7 ) )->get_data();
		$this->assertFalse( $data['available'] );
	}

	public function test_stats_invalid_period() {
		$this->login( 'author' );
		$response = $this->rest( 'GET', '/vbfc/v1/stats', array( 'period' => 365 ) );
		if ( 400 !== $response->get_status() ) {
			$this->assertStatus( 200, $response );
			$this->assertContains( (int) $response->get_data()['period'], array( 7, 30, 90 ), 'Unsupported periods are rejected or clamped' );
		}
	}

	public function test_stats_permissions() {
		$this->assertForbidden( $this->rest( 'GET', '/vbfc/v1/stats' ) );
		$this->login( 'contributor' );
		$this->assertForbidden( $this->rest( 'GET', '/vbfc/v1/stats' ) );
		$this->assertSame( 0, CF_Mock::count( 'POST', '#^/graphql$#' ) );
	}

	public function test_dashboard_widget() {
		require_once ABSPATH . 'wp-admin/includes/dashboard.php';
		require_once ABSPATH . 'wp-admin/includes/template.php';
		set_current_screen( 'dashboard' );

		$this->login( 'author' );
		$GLOBALS['wp_meta_boxes'] = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		do_action( 'wp_dashboard_setup' );
		$this->assertStringContainsString( 'vbfc_top_videos', wp_json_encode( array_keys( $this->flatten_boxes() ) ) );

		$this->login( 'subscriber' );
		$GLOBALS['wp_meta_boxes'] = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		do_action( 'wp_dashboard_setup' );
		$this->assertArrayNotHasKey( 'vbfc_top_videos', $this->flatten_boxes() );
		set_current_screen( 'front' );
	}

	/**
	 * Flatten registered dashboard meta boxes to id => box.
	 *
	 * @return array
	 */
	private function flatten_boxes() {
		$out = array();
		if ( empty( $GLOBALS['wp_meta_boxes']['dashboard'] ) ) {
			return $out;
		}
		foreach ( $GLOBALS['wp_meta_boxes']['dashboard'] as $contexts ) {
			foreach ( $contexts as $boxes ) {
				foreach ( (array) $boxes as $id => $box ) {
					if ( $box ) {
						$out[ $id ] = $box;
					}
				}
			}
		}
		return $out;
	}
}

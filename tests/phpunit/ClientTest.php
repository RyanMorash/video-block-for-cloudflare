<?php
/**
 * Api\Client and Api\Api_Exception (spec §3.8).
 *
 * @package VideoBlockForCloudflare\Tests
 */

use VideoBlockForCloudflare\Api\Client;
use VideoBlockForCloudflare\Api\Api_Exception;

/**
 * @covers \VideoBlockForCloudflare\Api\Client
 * @covers \VideoBlockForCloudflare\Api\Api_Exception
 */
class ClientTest extends VBFC_TestCase {

	const UID = CF_Mock::UID_READY;

	/**
	 * Client under test.
	 *
	 * @var Client
	 */
	private $client;

	public function set_up() {
		parent::set_up();
		$this->require_classes( 'Api\Client', 'Api\Api_Exception' );
		$this->client = new Client( CF_Mock::ACCOUNT_ID, CF_Mock::API_TOKEN );
	}

	/**
	 * Assert the last request.
	 *
	 * @param string $method Method.
	 * @param string $path   Exact account-relative path.
	 * @return array Request.
	 */
	private function assertLastRequest( $method, $path ) {
		$request = end( CF_Mock::$requests );
		$this->assertNotFalse( $request, 'No HTTP request was made' );
		$this->assertSame( $method, $request['method'] );
		$this->assertSame( $path, $request['path'] );
		$this->assertSame( 'Bearer ' . CF_Mock::API_TOKEN, $request['headers']['authorization'] );
		return $request;
	}

	public function test_request_basics() {
		$this->client->get_video( self::UID );
		$request = $this->assertLastRequest( 'GET', '/stream/' . self::UID );
		$this->assertSame( CF_Mock::ACCOUNT_ID, $request['account'] );
		$this->assertStringStartsWith( 'https://api.cloudflare.com/client/v4/accounts/' . CF_Mock::ACCOUNT_ID . '/stream/', $request['url'] );
		$this->assertStringContainsString( 'application/json', $request['headers']['content-type'] );
		$this->assertEquals( 30, $request['timeout'] );
	}

	public function test_timeout_filter() {
		add_filter(
			'vbfc_api_timeout',
			static function () {
				return 7;
			}
		);
		$this->client->get_video( self::UID );
		$this->assertEquals( 7, end( CF_Mock::$requests )['timeout'] );
	}

	public function test_api_base_filter() {
		add_filter(
			'vbfc_api_base',
			static function () {
				return 'https://cf-proxy.example.test/v4';
			}
		);
		try {
			$this->client->get_video( self::UID );
		} catch ( Exception $e ) {
			unset( $e ); // Request is blocked by the mock; we only check the URL.
		}
		$request = end( CF_Mock::$requests );
		$this->assertStringStartsWith( 'https://cf-proxy.example.test/v4/accounts/' . CF_Mock::ACCOUNT_ID . '/stream/' . self::UID, $request['url'] );
	}

	public function test_from_options() {
		$client = Client::from_options();
		$this->assertInstanceOf( Client::class, $client );
		$client->get_video( self::UID );
		$this->assertLastRequest( 'GET', '/stream/' . self::UID );
	}

	public function test_request_raw_envelope_and_query() {
		$envelope = $this->client->request(
			'GET',
			'/stream',
			array(
				'query' => array( 'limit' => 2 ),
				'raw'   => true,
			)
		);
		$this->assertTrue( $envelope['success'] );
		$this->assertArrayHasKey( 'result', $envelope );
		$this->assertSame( '2', (string) end( CF_Mock::$requests )['query']['limit'] );
	}

	public function test_verify_token() {
		$result = $this->client->verify_token();
		$this->assertSame( 'active', $result['status'] );
		$request = end( CF_Mock::$requests );
		$this->assertSame( '/user/tokens/verify', $request['path'] );
		$this->assertSame( '', $request['account'], 'verify_token is not account-scoped' );
	}

	public function test_list_videos() {
		$result  = $this->client->list_videos(
			array(
				'search' => 'mountain',
				'limit'  => 10,
			)
		);
		$request = $this->assertLastRequest( 'GET', '/stream' );
		$this->assertSame( 'mountain', $request['query']['search'] );
		$this->assertSame( '10', (string) $request['query']['limit'] );
		$this->assertArrayHasKey( 'videos', $result );
		$this->assertArrayHasKey( 'total', $result );
		$this->assertArrayHasKey( 'range', $result );
		$this->assertCount( 1, $result['videos'] );
		$this->assertSame( self::UID, $result['videos'][0]['uid'] );
		$this->assertSame( 1, (int) $result['total'] );
	}

	public function test_get_video() {
		$video = $this->client->get_video( self::UID );
		$this->assertSame( self::UID, $video['uid'] );
		$this->assertTrue( $video['readyToStream'] );
	}

	public function test_update_video() {
		$fields  = array(
			'meta'                  => array( 'name' => 'New title' ),
			'requireSignedURLs'     => true,
			'allowedOrigins'        => array( 'example.org' ),
			'thumbnailTimestampPct' => 0.25,
		);
		$video   = $this->client->update_video( self::UID, $fields );
		$request = $this->assertLastRequest( 'POST', '/stream/' . self::UID );
		$this->assertEquals( $fields, $request['json'] );
		$this->assertTrue( $video['requireSignedURLs'] );
	}

	public function test_delete_video() {
		$this->assertTrue( $this->client->delete_video( self::UID ) );
		$this->assertLastRequest( 'DELETE', '/stream/' . self::UID );
	}

	public function test_delete_video_404_is_success() {
		CF_Mock::respond( 'DELETE', '#^/stream/[a-f0-9]{32}$#', 404, CF_Mock::fixture( 'error-not-found' ) );
		$this->assertTrue( $this->client->delete_video( self::UID ) );
	}

	public function test_delete_video_other_errors_throw() {
		CF_Mock::respond( 'DELETE', '#^/stream/[a-f0-9]{32}$#', 500, CF_Mock::error_envelope( 10002, 'Internal error' ) );
		$this->expectException( Api_Exception::class );
		$this->client->delete_video( self::UID );
	}

	public function test_create_direct_upload() {
		$args    = array(
			'maxDurationSeconds' => 21600,
			'requireSignedURLs'  => true,
			'meta'               => array( 'name' => 'x.mp4' ),
		);
		$result  = $this->client->create_direct_upload( $args );
		$request = $this->assertLastRequest( 'POST', '/stream/direct_upload' );
		$this->assertEquals( $args, $request['json'] );
		$this->assertSame( CF_Mock::UID_DIRECT, $result['uid'] );
		$this->assertStringStartsWith( 'https://upload.cloudflarestream.com/', $result['uploadURL'] );
	}

	public function test_create_tus_upload() {
		$metadata = 'name ' . base64_encode( 'clip.mp4' ) . ',maxdurationseconds ' . base64_encode( '21600' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$result   = $this->client->create_tus_upload( 123456, $metadata, array( 'Upload-Creator' => 'wp-1-1' ) );
		$request  = $this->assertLastRequest( 'POST', '/stream' );
		$this->assertSame( 'true', $request['query']['direct_user'] );
		$this->assertSame( '1.0.0', $request['headers']['tus-resumable'] );
		$this->assertSame( '123456', $request['headers']['upload-length'] );
		$this->assertSame( $metadata, $request['headers']['upload-metadata'] );
		$this->assertSame( 'wp-1-1', $request['headers']['upload-creator'] );
		$this->assertSame( CF_Mock::UID_TUS, $result['uid'] );
		$this->assertStringStartsWith( 'https://upload.cloudflarestream.com/tus/' . CF_Mock::UID_TUS, $result['location'] );
	}

	public function test_copy_from_url() {
		$video   = $this->client->copy_from_url(
			'https://example.org/wp-content/uploads/clip.mp4',
			array(
				'meta'              => array( 'name' => 'Clip' ),
				'requireSignedURLs' => false,
			)
		);
		$request = $this->assertLastRequest( 'POST', '/stream/copy' );
		$this->assertSame( 'https://example.org/wp-content/uploads/clip.mp4', $request['json']['url'] );
		$this->assertSame( 'Clip', $request['json']['meta']['name'] );
		$this->assertFalse( $request['json']['requireSignedURLs'] );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{32}$/', $video['uid'] );
	}

	public function test_upload_file_basic() {
		$file = wp_tempnam( 'vbfc-basic.mp4' );
		file_put_contents( $file, 'FAKE-VIDEO-BYTES-123' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$video   = $this->client->upload_file_basic( $file, array( 'name' => 'Basic upload' ) );
		$request = CF_Mock::last_request( 'POST', '#^/stream$#' );
		$this->assertNotNull( $request, 'multipart POST /stream' );
		$this->assertSame( 'Bearer ' . CF_Mock::API_TOKEN, $request['headers']['authorization'] );
		$this->assertStringContainsString( 'multipart/form-data', $request['headers']['content-type'] );
		$this->assertStringContainsString( 'FAKE-VIDEO-BYTES-123', (string) $request['body'] );
		$this->assertStringContainsString( 'name="file"', (string) $request['body'] );
		$this->assertSame( CF_Mock::UID_BASIC, $video['uid'] );
		unlink( $file );
	}

	public function test_tus_upload_file() {
		$file  = wp_tempnam( 'vbfc-tus.mp4' );
		$bytes = str_repeat( 'ABCDEFGHIJ', 130 );
		file_put_contents( $file, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$uid = $this->client->tus_upload_file( $file, array( 'name' => 'Big one' ) );
		$this->assertSame( CF_Mock::UID_TUS, $uid );

		$create = CF_Mock::last_request( 'POST', '#^/stream$#' );
		$this->assertSame( (string) strlen( $bytes ), $create['headers']['upload-length'] );
		$this->assertSame( '1.0.0', $create['headers']['tus-resumable'] );

		$patches = CF_Mock::find_requests( 'PATCH' );
		$this->assertNotEmpty( $patches );
		$uploaded = '';
		foreach ( $patches as $patch ) {
			$this->assertSame( 'upload.cloudflarestream.com', $patch['host'] );
			$this->assertSame( '/tus/' . CF_Mock::UID_TUS, $patch['path'] );
			$this->assertSame( 'application/offset+octet-stream', $patch['headers']['content-type'] );
			$this->assertSame( (string) strlen( $uploaded ), $patch['headers']['upload-offset'] );
			$uploaded .= $patch['body'];
		}
		$this->assertSame( $bytes, $uploaded );
		foreach ( $patches as $patch ) {
			$this->assertArrayNotHasKey( 'x-wp-nonce', $patch['headers'] );
		}
		unlink( $file );
	}

	public function test_captions() {
		$list = $this->client->list_captions( self::UID );
		$this->assertLastRequest( 'GET', '/stream/' . self::UID . '/captions' );
		$this->assertCount( 3, $list );
		$this->assertSame( 'en', $list[0]['language'] );

		$vtt     = "WEBVTT\n\n00:00:00.000 --> 00:00:01.000\nHello\n";
		$result  = $this->client->upload_caption( self::UID, 'en', $vtt );
		$request = $this->assertLastRequest( 'PUT', '/stream/' . self::UID . '/captions/en' );
		$this->assertStringContainsString( 'multipart/form-data', $request['headers']['content-type'] );
		$this->assertStringContainsString( 'name="file"', (string) $request['body'] );
		$this->assertStringContainsString( $vtt, (string) $request['body'] );
		$this->assertSame( 'en', $result['language'] );

		$result = $this->client->generate_caption( self::UID, 'fr' );
		$this->assertLastRequest( 'POST', '/stream/' . self::UID . '/captions/fr/generate' );
		$this->assertSame( 'fr', $result['language'] );
		$this->assertTrue( $result['generated'] );

		$this->assertTrue( $this->client->delete_caption( self::UID, 'fr' ) );
		$this->assertLastRequest( 'DELETE', '/stream/' . self::UID . '/captions/fr' );

		$text = $this->client->get_caption_vtt( self::UID, 'en' );
		$this->assertLastRequest( 'GET', '/stream/' . self::UID . '/captions/en/vtt' );
		$this->assertStringStartsWith( 'WEBVTT', $text );
	}

	public function test_create_clip() {
		$video   = $this->client->create_clip( self::UID, 2.0, 10.0, array( 'meta' => array( 'name' => 'Trimmed' ) ) );
		$request = $this->assertLastRequest( 'POST', '/stream/clip' );
		$this->assertSame( self::UID, $request['json']['clippedFromVideoUID'] );
		$this->assertEquals( 2, $request['json']['startTimeSeconds'] );
		$this->assertEquals( 10, $request['json']['endTimeSeconds'] );
		$this->assertSame( 'Trimmed', $request['json']['meta']['name'] );
		$this->assertSame( CF_Mock::UID_CLIP, $video['uid'] );
	}

	public function test_signing_keys() {
		$key = $this->client->create_signing_key();
		$this->assertLastRequest( 'POST', '/stream/keys' );
		$this->assertSame( CF_Mock::SIGNING_KEY_ID, $key['id'] );
		$this->assertNotEmpty( $key['pem'] );
		$this->assertNotEmpty( $key['jwk'] );

		$keys = $this->client->list_signing_keys();
		$this->assertLastRequest( 'GET', '/stream/keys' );
		$this->assertSame( CF_Mock::SIGNING_KEY_ID, $keys[0]['id'] );
	}

	public function test_webhook() {
		$hook = $this->client->get_webhook();
		$this->assertLastRequest( 'GET', '/stream/webhook' );
		$this->assertArrayHasKey( 'notificationUrl', $hook );

		$hook    = $this->client->set_webhook( 'https://example.org/wp-json/vbfc/v1/webhook' );
		$request = $this->assertLastRequest( 'PUT', '/stream/webhook' );
		$this->assertSame( 'https://example.org/wp-json/vbfc/v1/webhook', $request['json']['notificationUrl'] );
		$this->assertSame( CF_Mock::WEBHOOK_SECRET, $hook['secret'] );

		$this->assertTrue( $this->client->delete_webhook() );
		$this->assertLastRequest( 'DELETE', '/stream/webhook' );
	}

	public function test_downloads() {
		$result = $this->client->create_downloads( self::UID );
		$this->assertLastRequest( 'POST', '/stream/' . self::UID . '/downloads' );
		$this->assertArrayHasKey( 'default', $result );

		$result = $this->client->get_downloads( self::UID );
		$this->assertLastRequest( 'GET', '/stream/' . self::UID . '/downloads' );
		$this->assertSame( 'ready', $result['default']['status'] );
		$this->assertStringEndsWith( '/downloads/default.mp4', $result['default']['url'] );

		$this->assertTrue( $this->client->delete_downloads( self::UID ) );
		$this->assertLastRequest( 'DELETE', '/stream/' . self::UID . '/downloads' );
	}

	public function test_storage_usage() {
		$usage = $this->client->storage_usage();
		$this->assertLastRequest( 'GET', '/stream/storage-usage' );
		$this->assertEquals( 321.5, $usage['totalStorageMinutes'] );
		$this->assertSame( 4, $usage['videoCount'] );
	}

	public function test_graphql() {
		$query   = 'query Q($accountTag: string!) { viewer { accounts(filter: {accountTag: $accountTag}) { streamMinutesViewedAdaptiveGroups(limit: 10) { sum { minutesViewed } } } } }';
		$result  = $this->client->graphql( $query, array( 'accountTag' => CF_Mock::ACCOUNT_ID ) );
		$request = end( CF_Mock::$requests );
		$this->assertSame( 'POST', $request['method'] );
		$this->assertSame( '/graphql', $request['path'] );
		$this->assertSame( '', $request['account'], 'GraphQL endpoint is absolute (not account-scoped)' );
		$this->assertSame( $query, $request['json']['query'] );
		$this->assertSame( CF_Mock::ACCOUNT_ID, $request['json']['variables']['accountTag'] );
		$this->assertIsArray( $result );
		$this->assertStringContainsString( 'streamMinutesViewedAdaptiveGroups', wp_json_encode( $result ) );
	}

	public function test_error_mapping_auth() {
		$client = new Client( CF_Mock::ACCOUNT_ID, CF_Mock::INVALID_TOKEN );
		try {
			$client->get_video( self::UID );
			$this->fail( 'Expected Api_Exception' );
		} catch ( Api_Exception $e ) {
			$this->assertSame( 403, $e->get_status() );
			$this->assertSame( 10000, (int) $e->get_errors()[0]['code'] );
			$this->assertStringContainsString( 'Authentication error', $e->getMessage() );
			$error = $e->to_wp_error();
			$this->assertSame( 'vbfc_api_error', $error->get_error_code() );
			$this->assertWPErrorStatus( 403, $error );
		}
	}

	public function test_error_mapping_success_false_with_200() {
		CF_Mock::respond( 'GET', '#^/stream/[a-f0-9]{32}$#', 200, CF_Mock::error_envelope( 10003, 'Nope' ) );
		$this->expectException( Api_Exception::class );
		$this->client->get_video( self::UID );
	}

	public function test_error_mapping_not_found() {
		CF_Mock::set_video( self::UID, 'missing' );
		try {
			$this->client->get_video( self::UID );
			$this->fail( 'Expected Api_Exception' );
		} catch ( Api_Exception $e ) {
			$this->assertSame( 404, $e->get_status() );
			$this->assertWPErrorStatus( 404, $e->to_wp_error() );
		}
	}

	public function test_error_mapping_rate_limit() {
		CF_Mock::respond( 'GET', '#^/stream$#', 429, CF_Mock::error_envelope( 10429, 'Too many requests' ), array( 'Retry-After' => '30' ) );
		try {
			$this->client->list_videos();
			$this->fail( 'Expected Api_Exception' );
		} catch ( Api_Exception $e ) {
			$this->assertSame( 429, $e->get_status() );
			$this->assertSame( 30, $e->get_retry_after() );
			$this->assertWPErrorStatus( 429, $e->to_wp_error() );
		}
	}

	public function test_error_mapping_server_error_maps_to_502() {
		CF_Mock::respond( 'GET', '#^/stream/[a-f0-9]{32}$#', 500, CF_Mock::error_envelope( 10002, 'Internal' ) );
		try {
			$this->client->get_video( self::UID );
			$this->fail( 'Expected Api_Exception' );
		} catch ( Api_Exception $e ) {
			$this->assertSame( 500, $e->get_status() );
			$this->assertWPErrorStatus( 502, $e->to_wp_error() );
		}
	}

	public function test_error_mapping_payload_too_large() {
		CF_Mock::respond( 'POST', '#^/stream/direct_upload$#', 413, CF_Mock::error_envelope( 10011, 'Too large' ) );
		try {
			$this->client->create_direct_upload( array() );
			$this->fail( 'Expected Api_Exception' );
		} catch ( Api_Exception $e ) {
			$this->assertWPErrorStatus( 413, $e->to_wp_error() );
		}
	}

	public function test_transport_error_throws() {
		CF_Mock::respond(
			'GET',
			'#^/stream/[a-f0-9]{32}$#',
			0,
			static function () {
				return new WP_Error( 'http_request_failed', 'cURL error 28: timed out' );
			}
		);
		try {
			$this->client->get_video( self::UID );
			$this->fail( 'Expected Api_Exception' );
		} catch ( Api_Exception $e ) {
			$this->assertStringContainsString( 'timed out', $e->getMessage() );
			$this->assertWPErrorStatus( 502, $e->to_wp_error() );
		}
	}

	public function test_api_exception_accessors() {
		$e = new Api_Exception( 'Slow down', 429, array( array( 'code' => 1 ) ), 12 );
		$this->assertSame( 'Slow down', $e->getMessage() );
		$this->assertSame( 429, $e->get_status() );
		$this->assertSame( array( array( 'code' => 1 ) ), $e->get_errors() );
		$this->assertSame( 12, $e->get_retry_after() );
		$this->assertInstanceOf( Exception::class, $e );

		$e = new Api_Exception( 'x' );
		$this->assertSame( 0, $e->get_status() );
		$this->assertSame( array(), $e->get_errors() );
		$this->assertSame( 0, $e->get_retry_after() );
	}
}

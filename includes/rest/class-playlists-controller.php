<?php
/**
 * REST: vbfc/v1/playlists.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later):
 * projects/packages/videopress/src/class-playlist-manager.php (REST CRUD).
 *
 * @package VideoBlockForCloudflare
 */

namespace VideoBlockForCloudflare\Rest;

use VideoBlockForCloudflare\Attachment;
use VideoBlockForCloudflare\Playlists;

defined( 'ABSPATH' ) || exit;

/**
 * Playlist CRUD controller.
 */
final class Playlists_Controller {

	const NAMESPACE = 'vbfc/v1';
	const BASE      = 'playlists';

	/**
	 * Hook up.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/' . self::BASE,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'can_read' ),
					'args'                => array(
						'search'  => array(
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'orderby' => array(
							'type'    => 'string',
							'enum'    => array( 'updated', 'title', 'count' ),
							'default' => 'updated',
						),
						'order'   => array(
							'type'    => 'string',
							'enum'    => array( 'asc', 'desc' ),
							'default' => 'desc',
						),
						'embed'   => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'can_write' ),
					'args'                => $this->write_args( false ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/' . self::BASE . '/(?P<id>[a-z0-9]+)',
			array(
				'args' => array(
					'id' => array(
						'type'    => 'string',
						'pattern' => '^[a-z0-9]+$',
					),
				),
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'can_read' ),
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'can_edit_item' ),
					'args'                => $this->write_args( true ),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'can_edit_item' ),
				),
			)
		);
	}

	/**
	 * Body args for create/update.
	 *
	 * @param bool $update Whether this is an update (nothing required).
	 * @return array
	 */
	private function write_args( bool $update ): array {
		unset( $update );
		return array(
			'title'       => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'description' => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_textarea_field',
			),
			'entries'     => array(
				'type'              => 'array',
				'items'             => array(
					'type' => array( 'object', 'string' ),
				),
				'sanitize_callback' => array( Playlists::class, 'sanitize_entries' ),
			),
		);
	}

	/**
	 * Read permission.
	 *
	 * @return bool|\WP_Error
	 */
	public function can_read() {
		if ( current_user_can( 'edit_posts' ) ) {
			return true;
		}
		return new \WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to view playlists.', 'video-block-for-cloudflare' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * Write permission.
	 *
	 * @return bool|\WP_Error
	 */
	public function can_write() {
		if ( current_user_can( 'upload_files' ) ) {
			return true;
		}
		return new \WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to manage playlists.', 'video-block-for-cloudflare' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * Permission to change or delete one playlist.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool|\WP_Error
	 */
	public function can_edit_item( \WP_REST_Request $request ) {
		$allowed = $this->can_write();
		if ( true !== $allowed ) {
			return $allowed;
		}
		$playlist = Playlists::get( (string) $request['id'] );
		if ( ! $playlist ) {
			return $this->not_found();
		}
		if ( Playlists::current_user_can_edit( $playlist ) ) {
			return true;
		}
		return new \WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to change this playlist.', 'video-block-for-cloudflare' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * Reject private library videos the current user cannot edit: adding one to
	 * a playlist published on a page would make it playable there.
	 *
	 * @param array $entries  Sanitized entries.
	 * @param array $previous Entries already in the playlist (allowed as-is).
	 * @return true|\WP_Error
	 */
	private function validate_entries( array $entries, array $previous = array() ) {
		$known = array();
		foreach ( $previous as $entry ) {
			if ( is_array( $entry ) && ! empty( $entry['uid'] ) ) {
				$known[ (string) $entry['uid'] ] = true;
			}
		}
		foreach ( $entries as $entry ) {
			$uid = (string) $entry['uid'];
			if ( isset( $known[ $uid ] ) ) {
				continue;
			}
			$id = Attachment::find_by_uid( $uid );
			if ( $id && Attachment::needs_token( $id ) && ! current_user_can( 'edit_post', $id ) ) {
				return new \WP_Error(
					'vbfc_playlist_forbidden_video',
					/* translators: %s: Stream video id. */
					sprintf( __( 'You cannot add the private video %s to a playlist.', 'video-block-for-cloudflare' ), $uid ),
					array( 'status' => 403 )
				);
			}
		}
		return true;
	}

	/**
	 * GET /playlists.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function get_items( \WP_REST_Request $request ) {
		$playlists = Playlists::all();

		$search = (string) $request->get_param( 'search' );
		if ( '' !== $search ) {
			$playlists = array_values(
				array_filter(
					$playlists,
					static function ( $playlist ) use ( $search ) {
						return false !== stripos( (string) ( $playlist['title'] ?? '' ), $search )
							|| false !== stripos( (string) ( $playlist['description'] ?? '' ), $search );
					}
				)
			);
		}

		$orderby = (string) $request->get_param( 'orderby' );
		$desc    = 'asc' !== $request->get_param( 'order' );
		usort(
			$playlists,
			static function ( $a, $b ) use ( $orderby, $desc ) {
				switch ( $orderby ) {
					case 'title':
						$cmp = strcasecmp( (string) ( $a['title'] ?? '' ), (string) ( $b['title'] ?? '' ) );
						break;
					case 'count':
						$cmp = count( $a['entries'] ?? array() ) <=> count( $b['entries'] ?? array() );
						break;
					default:
						$cmp = (int) ( $a['updated'] ?? 0 ) <=> (int) ( $b['updated'] ?? 0 );
				}
				return $desc ? -$cmp : $cmp;
			}
		);

		$embed = (bool) $request->get_param( 'embed' );
		$data  = array_map(
			function ( $playlist ) use ( $embed ) {
				return $this->prepare( $playlist, $embed );
			},
			$playlists
		);

		$response = rest_ensure_response( $data );
		$response->header( 'X-WP-Total', (string) count( $data ) );
		$response->header( 'X-WP-TotalPages', '1' );
		return $response;
	}

	/**
	 * POST /playlists.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_item( \WP_REST_Request $request ) {
		$title   = (string) $request->get_param( 'title' );
		$entries = Playlists::sanitize_entries( (array) $request->get_param( 'entries' ) );
		$valid   = $this->validate_entries( $entries );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		$saved = Playlists::save(
			array(
				'title'       => '' !== trim( $title ) ? $title : __( 'Untitled playlist', 'video-block-for-cloudflare' ),
				'description' => (string) $request->get_param( 'description' ),
				'entries'     => $entries,
				'author'      => get_current_user_id(),
			)
		);

		$response = rest_ensure_response( $this->prepare( $saved, true ) );
		$response->set_status( 201 );
		return $response;
	}

	/**
	 * GET /playlists/{id}.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_item( \WP_REST_Request $request ) {
		$playlist = Playlists::get( (string) $request['id'] );
		if ( ! $playlist ) {
			return $this->not_found();
		}
		return rest_ensure_response( $this->prepare( $playlist, true ) );
	}

	/**
	 * POST/PUT/PATCH /playlists/{id}.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_item( \WP_REST_Request $request ) {
		$playlist = Playlists::get( (string) $request['id'] );
		if ( ! $playlist ) {
			return $this->not_found();
		}

		$changes = array( 'id' => $playlist['id'] );
		$params  = $request->get_params();
		foreach ( array( 'title', 'description', 'entries' ) as $key ) {
			if ( array_key_exists( $key, $params ) && null !== $params[ $key ] ) {
				$changes[ $key ] = $params[ $key ];
			}
		}
		if ( isset( $changes['entries'] ) ) {
			$changes['entries'] = Playlists::sanitize_entries( $changes['entries'] );
			$valid              = $this->validate_entries( $changes['entries'], (array) ( $playlist['entries'] ?? array() ) );
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}
		}

		$saved = Playlists::save( $changes );
		return rest_ensure_response( $this->prepare( $saved, true ) );
	}

	/**
	 * DELETE /playlists/{id}.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_item( \WP_REST_Request $request ) {
		$playlist = Playlists::get( (string) $request['id'] );
		if ( ! $playlist ) {
			return $this->not_found();
		}
		Playlists::delete( $playlist['id'] );
		return rest_ensure_response(
			array(
				'deleted'  => true,
				'previous' => $this->prepare( $playlist, false ),
			)
		);
	}

	/**
	 * Response shape.
	 *
	 * @param array $playlist Stored playlist.
	 * @param bool  $embed    Include per-entry display data (videos).
	 * @return array
	 */
	private function prepare( array $playlist, bool $embed ): array {
		$entries = isset( $playlist['entries'] ) && is_array( $playlist['entries'] ) ? array_values( $playlist['entries'] ) : array();
		$out     = array(
			'id'          => (string) ( $playlist['id'] ?? '' ),
			'title'       => (string) ( $playlist['title'] ?? '' ),
			'description' => (string) ( $playlist['description'] ?? '' ),
			'entries'     => $entries,
			'count'       => count( $entries ),
			'author'      => (int) ( $playlist['author'] ?? 0 ),
			'can_edit'    => Playlists::current_user_can_edit( $playlist ),
			'updated'     => (int) ( $playlist['updated'] ?? 0 ),
		);

		if ( $embed ) {
			$videos   = array();
			$duration = 0.0;
			foreach ( $entries as $entry ) {
				$data = Playlists::entry_data( (string) $entry['uid'] );
				if ( ! empty( $entry['title'] ) ) {
					$data['title'] = (string) $entry['title'];
				}
				$duration += (float) $data['duration'];
				$videos[]  = $data;
			}
			$out['videos']   = $videos;
			$out['duration'] = $duration;
		}

		return $out;
	}

	/**
	 * 404 error.
	 *
	 * @return \WP_Error
	 */
	private function not_found(): \WP_Error {
		return new \WP_Error( 'vbfc_playlist_not_found', __( 'Playlist not found.', 'video-block-for-cloudflare' ), array( 'status' => 404 ) );
	}
}

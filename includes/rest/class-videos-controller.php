<?php
/**
 * REST: Stream video CRUD, import, promote, trim and downloads.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later).
 *
 * @package VideoBlockForCloudflare
 */

namespace VideoBlockForCloudflare\Rest;

use VideoBlockForCloudflare\Api\Api_Exception;
use VideoBlockForCloudflare\Attachment;
use VideoBlockForCloudflare\Attachment_Sync;
use VideoBlockForCloudflare\Chapters;
use VideoBlockForCloudflare\Options;
use VideoBlockForCloudflare\Plugin;
use VideoBlockForCloudflare\Privacy;
use VideoBlockForCloudflare\Status;
use VideoBlockForCloudflare\Token_Signer;
use VideoBlockForCloudflare\Uploader;
use VideoBlockForCloudflare\Utils;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * `vbfc/v1/videos*` routes.
 */
final class Videos_Controller {

	/**
	 * REST namespace.
	 *
	 * @var string
	 */
	const NAMESPACE = 'vbfc/v1';

	/**
	 * Register hooks.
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
	public function register_routes() {
		$id_arg = array(
			'id' => array(
				'type'     => 'integer',
				'minimum'  => 1,
				'required' => true,
			),
		);

		register_rest_route(
			self::NAMESPACE,
			'/videos',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list_remote' ),
					'permission_callback' => array( $this, 'can_upload' ),
					'args'                => array(
						'search' => array(
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'status' => array(
							'type' => 'string',
							'enum' => array( '', 'pendingupload', 'downloading', 'queued', 'inprogress', 'ready', 'error' ),
						),
						'after'  => array(
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'before' => array(
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'limit'  => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 100,
							'default' => 30,
						),
						'asc'    => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/videos/import',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'import' ),
					'permission_callback' => array( $this, 'can_upload' ),
					'args'                => array(
						'uid'     => array( 'type' => 'string' ),
						'url'     => array( 'type' => 'string' ),
						'post_id' => array(
							'type'    => 'integer',
							'minimum' => 0,
						),
						'privacy' => array(
							'type' => 'integer',
							'enum' => array( Privacy::PUBLIC, Privacy::PRIVATE, Privacy::SITE_DEFAULT ),
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/videos/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'can_edit' ),
					'args'                => $id_arg,
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'can_edit' ),
					'args'                => array_merge( $id_arg, $this->update_args() ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'can_delete' ),
					'args'                => $id_arg,
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/videos/(?P<id>\d+)/status',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_status' ),
					'permission_callback' => array( $this, 'can_edit' ),
					'args'                => $id_arg,
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/videos/(?P<id>\d+)/promote',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'promote' ),
					'permission_callback' => array( $this, 'can_promote' ),
					'args'                => $id_arg,
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/videos/(?P<id>\d+)/clip',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'clip' ),
					'permission_callback' => array( $this, 'can_edit' ),
					'args'                => array_merge(
						$id_arg,
						array(
							'start' => array(
								'type'     => 'number',
								'minimum'  => 0,
								'required' => true,
							),
							'end'   => array(
								'type'     => 'number',
								'minimum'  => 0,
								'required' => true,
							),
						)
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/videos/(?P<id>\d+)/restore',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'restore' ),
					'permission_callback' => array( $this, 'can_edit' ),
					'args'                => $id_arg,
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/videos/(?P<id>\d+)/download',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'download' ),
					'permission_callback' => array( $this, 'can_edit' ),
					'args'                => $id_arg,
				),
			)
		);
	}

	/**
	 * Update route args.
	 *
	 * @return array
	 */
	private function update_args(): array {
		return array(
			'title'           => array( 'type' => 'string' ),
			'description'     => array( 'type' => 'string' ),
			'privacy'         => array(
				'type' => 'integer',
				'enum' => array( Privacy::PUBLIC, Privacy::PRIVATE, Privacy::SITE_DEFAULT ),
			),
			'allow_download'  => array( 'type' => 'boolean' ),
			'display_embed'   => array( 'type' => 'boolean' ),
			'rating'          => array(
				'type' => 'string',
				'enum' => array_merge( array( '' ), Attachment::RATINGS ),
			),
			'poster_id'       => array(
				'type'    => 'integer',
				'minimum' => 0,
			),
			'thumbnail_time'  => array(
				'type'    => 'number',
				'minimum' => 0,
			),
			'allowed_origins' => array(
				'type'  => 'array',
				'items' => array( 'type' => 'string' ),
			),
		);
	}

	/**
	 * Permission: upload_files.
	 *
	 * @return bool
	 */
	public function can_upload() {
		return current_user_can( 'upload_files' );
	}

	/**
	 * Permission: edit_post on the attachment.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function can_edit( WP_REST_Request $request ) {
		$id = (int) $request['id'];
		if ( ! $id || 'attachment' !== get_post_type( $id ) ) {
			return new WP_Error( 'vbfc_not_found', __( 'Video not found.', 'video-block-for-cloudflare' ), array( 'status' => 404 ) );
		}
		return current_user_can( 'edit_post', $id );
	}

	/**
	 * Permission: delete_post on the attachment.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function can_delete( WP_REST_Request $request ) {
		$id = (int) $request['id'];
		if ( ! $id || 'attachment' !== get_post_type( $id ) ) {
			return new WP_Error( 'vbfc_not_found', __( 'Video not found.', 'video-block-for-cloudflare' ), array( 'status' => 404 ) );
		}
		return current_user_can( 'delete_post', $id );
	}

	/**
	 * Permission: upload_files + edit_post.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function can_promote( WP_REST_Request $request ) {
		if ( ! current_user_can( 'upload_files' ) ) {
			return false;
		}
		return $this->can_edit( $request );
	}

	/**
	 * 400 when credentials are missing.
	 *
	 * @return WP_Error|null
	 */
	public static function require_credentials() {
		if ( Status::has_credentials() ) {
			return null;
		}
		return new WP_Error(
			'vbfc_not_configured',
			__( 'Cloudflare Stream is not configured. Add your account ID and API token in the settings.', 'video-block-for-cloudflare' ),
			array( 'status' => 400 )
		);
	}

	/**
	 * Ensure the attachment is a Stream video.
	 *
	 * @param int $id Attachment id.
	 * @return string|WP_Error UID.
	 */
	private function require_uid( int $id ) {
		$uid = Attachment::get_uid( $id );
		if ( '' === $uid ) {
			return new WP_Error( 'vbfc_not_stream_video', __( 'This attachment is not on Cloudflare Stream.', 'video-block-for-cloudflare' ), array( 'status' => 404 ) );
		}
		return $uid;
	}

	/**
	 * Whether a Cloudflare video was uploaded by this site (`meta.wp_site`).
	 * The account may be shared with other sites or used from the Cloudflare
	 * dashboard; only administrators may act on those videos.
	 *
	 * @param array $video Cloudflare video object.
	 * @return bool
	 */
	public static function belongs_to_site( array $video ): bool {
		$site = isset( $video['meta']['wp_site'] ) && is_string( $video['meta']['wp_site'] ) ? $video['meta']['wp_site'] : '';
		if ( '' === $site ) {
			return false;
		}
		$normalize = static function ( $url ) {
			$url = strtolower( untrailingslashit( trim( (string) $url ) ) );
			return (string) preg_replace( '#^https?://(www\.)?#', '', $url );
		};
		return $normalize( $site ) === $normalize( home_url() );
	}

	/**
	 * Whether the current user may act on Stream videos that are not in this
	 * site's library and were not uploaded by it.
	 *
	 * @return bool
	 */
	public static function can_manage_account(): bool {
		/**
		 * Filters whether the current user may list, import or preview Stream
		 * videos that were not uploaded by this site.
		 *
		 * @param bool $can Default: manage_options.
		 */
		return (bool) apply_filters( 'vbfc_can_manage_account_videos', current_user_can( 'manage_options' ) );
	}

	/**
	 * GET /videos — remote listing.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function list_remote( WP_REST_Request $request ) {
		$error = self::require_credentials();
		if ( $error ) {
			return $error;
		}

		$query = array(
			'limit' => min( 100, max( 1, (int) $request['limit'] ) ),
			'asc'   => (bool) $request['asc'],
		);
		foreach ( array( 'search', 'status', 'after', 'before' ) as $key ) {
			if ( ! empty( $request[ $key ] ) ) {
				$query[ $key ] = (string) $request[ $key ];
			}
		}

		$all_videos = self::can_manage_account();
		$limit      = $query['limit'];
		$filtered   = false;
		$videos     = array();
		$result     = array();

		// Non-administrators only see this site's videos (the account may be
		// shared). Keep reading pages until the requested number is reached so
		// cursor pagination (fewer than `limit` = last page) keeps working.
		for ( $page = 0; $page < 5; $page++ ) {
			try {
				$result = Plugin::instance()->client()->list_videos( $query );
			} catch ( Api_Exception $e ) {
				if ( $page > 0 ) {
					break;
				}
				return $e->to_wp_error();
			}

			$page_videos = isset( $result['videos'] ) && is_array( $result['videos'] ) ? $result['videos'] : array();
			$last        = '';
			foreach ( $page_videos as $video ) {
				if ( ! is_array( $video ) || empty( $video['uid'] ) ) {
					continue;
				}
				$last                   = isset( $video['created'] ) && is_string( $video['created'] ) ? $video['created'] : $last;
				$uid                    = Utils::sanitize_uid( (string) $video['uid'] );
				$video['attachment_id'] = Attachment::find_by_uid( $uid );
				if ( ! $all_videos && ! $video['attachment_id'] && ! self::belongs_to_site( $video ) ) {
					$filtered = true;
					continue;
				}
				if ( count( $videos ) >= $limit ) {
					break;
				}
				$video['title']     = isset( $video['meta']['name'] ) && is_string( $video['meta']['name'] ) ? $video['meta']['name'] : '';
				$video['state']     = isset( $video['status']['state'] ) ? (string) $video['status']['state'] : '';
				$video['poster']    = empty( $video['requireSignedURLs'] ) ? Utils::thumbnail_url( $uid, array( 'height' => 180 ) ) : '';
				$video['watch_url'] = Utils::watch_url( $uid );
				$videos[]           = $video;
			}

			if ( $all_videos || count( $videos ) >= $limit || count( $page_videos ) < $limit || '' === $last ) {
				break;
			}
			// Next remote page.
			if ( $query['asc'] ) {
				$query['after'] = $last;
			} else {
				$query['before'] = $last;
			}
		}

		return rest_ensure_response(
			array(
				'videos'   => $videos,
				'total'    => $filtered ? null : ( $result['total'] ?? null ),
				'range'    => $result['range'] ?? null,
				'filtered' => $filtered,
			)
		);
	}

	/**
	 * POST /videos/import.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function import( WP_REST_Request $request ) {
		$error = self::require_credentials();
		if ( $error ) {
			return $error;
		}

		$uid  = Utils::sanitize_uid( (string) $request['uid'] );
		$url  = trim( (string) $request['url'] );
		$args = array( 'author' => get_current_user_id() );

		$post_id = (int) $request['post_id'];
		if ( $post_id > 0 ) {
			if ( ! current_user_can( 'edit_post', $post_id ) ) {
				return new WP_Error( 'vbfc_forbidden', __( 'You cannot attach videos to this post.', 'video-block-for-cloudflare' ), array( 'status' => 403 ) );
			}
			$args['post_parent'] = $post_id;
		}
		if ( null !== $request['privacy'] ) {
			$args['privacy'] = Privacy::sanitize( $request['privacy'] );
		}

		if ( '' === $uid && '' !== $url ) {
			$uid = Utils::parse_uid_from_url( $url );
		}

		$client = Plugin::instance()->client();

		try {
			if ( '' === $uid ) {
				if ( '' === $url || ! wp_http_validate_url( $url ) || ! preg_match( '#^https?://#i', $url ) ) {
					return new WP_Error( 'vbfc_invalid_source', __( 'Provide a Cloudflare Stream video id or a public video URL.', 'video-block-for-cloudflare' ), array( 'status' => 400 ) );
				}
				$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
				$name  = sanitize_text_field( rawurldecode( wp_basename( $path ) ) );
				$title = preg_replace( '/\.[^.]+$/', '', $name );

				$upload_args = Uploader::upload_args(
					array(
						'privacy' => $args['privacy'] ?? Privacy::SITE_DEFAULT,
						'name'    => $title ? $title : $name,
					)
				);
				$video       = $client->copy_from_url( esc_url_raw( $url ), $upload_args );
				$uid         = Utils::sanitize_uid( (string) ( $video['uid'] ?? '' ) );
				if ( '' === $uid ) {
					return new WP_Error( 'vbfc_upload_failed', __( 'Cloudflare Stream did not return a video id.', 'video-block-for-cloudflare' ), array( 'status' => 502 ) );
				}
				$args['title']  = $title ? $title : '';
				$args['status'] = 'downloading';
				$id             = Attachment::create_for_uid( $uid, $video, $args );
				Attachment_Sync::schedule_poll( 30 );
			} else {
				$id = Attachment::find_by_uid( $uid );
				if ( $id ) {
					if ( ! current_user_can( 'edit_post', $id ) ) {
						return new WP_Error( 'vbfc_forbidden', __( 'You cannot edit this video.', 'video-block-for-cloudflare' ), array( 'status' => 403 ) );
					}
					Attachment::sync( $id );
				} else {
					if ( Attachment::find_by_original_uid( $uid ) ) {
						return new WP_Error( 'vbfc_uid_in_use', __( 'This video is the original of a trimmed video in the media library and cannot be imported separately.', 'video-block-for-cloudflare' ), array( 'status' => 409 ) );
					}
					$video = $client->get_video( $uid );
					if ( ! self::can_manage_account() && ! self::belongs_to_site( is_array( $video ) ? $video : array() ) ) {
						return new WP_Error( 'vbfc_forbidden', __( 'Only administrators can import videos that were not uploaded from this site.', 'video-block-for-cloudflare' ), array( 'status' => 403 ) );
					}
					$args['status'] = isset( $video['status']['state'] ) ? (string) $video['status']['state'] : 'queued';
					$id             = Attachment::create_for_uid( $uid, is_array( $video ) ? $video : array(), $args );
					if ( $id && Attachment::is_processing( $id ) ) {
						Attachment_Sync::schedule_poll( 30 );
					}
				}
			}
		} catch ( Api_Exception $e ) {
			return $e->to_wp_error();
		}

		if ( ! $id ) {
			return new WP_Error( 'vbfc_attachment_failed', __( 'Could not create the media library item.', 'video-block-for-cloudflare' ), array( 'status' => 500 ) );
		}

		return rest_ensure_response( Attachment::to_rest( $id ) );
	}

	/**
	 * GET /videos/{id}.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_item( WP_REST_Request $request ) {
		$id  = (int) $request['id'];
		$uid = $this->require_uid( $id );
		if ( is_wp_error( $uid ) ) {
			return $uid;
		}
		if ( Status::has_credentials() && Attachment::is_stale( $id, 30 ) ) {
			Attachment::sync( $id );
		}
		return rest_ensure_response( Attachment::to_rest( $id ) );
	}

	/**
	 * POST /videos/{id} — update details and push to Stream.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( WP_REST_Request $request ) {
		$error = self::require_credentials();
		if ( $error ) {
			return $error;
		}
		$id  = (int) $request['id'];
		$uid = $this->require_uid( $id );
		if ( is_wp_error( $uid ) ) {
			return $uid;
		}

		$params = $request->get_params();
		$post   = get_post( $id );

		// --- Local updates.
		$postarr             = array( 'ID' => $id );
		$description_changed = false;
		if ( array_key_exists( 'title', $params ) && null !== $params['title'] ) {
			$postarr['post_title'] = sanitize_text_field( (string) $params['title'] );
		}
		if ( array_key_exists( 'description', $params ) && null !== $params['description'] ) {
			$description             = sanitize_textarea_field( (string) $params['description'] );
			$description_changed     = $description !== (string) $post->post_content;
			$postarr['post_content'] = $description;
		}
		if ( count( $postarr ) > 1 ) {
			// This route pushes the change to Stream itself below.
			$updated = Attachment::without_push(
				static function () use ( $postarr ) {
					return wp_update_post( wp_slash( $postarr ), true );
				}
			);
			if ( is_wp_error( $updated ) ) {
				return $updated;
			}
		}

		$privacy_changed = false;
		if ( isset( $params['privacy'] ) ) {
			$privacy         = Privacy::sanitize( $params['privacy'] );
			$privacy_changed = Attachment::get_privacy( $id ) !== $privacy;
			update_post_meta( $id, '_vbfc_privacy', $privacy );
		}

		$download_changed = false;
		if ( isset( $params['allow_download'] ) ) {
			$allow            = (bool) $params['allow_download'];
			$download_changed = (bool) get_post_meta( $id, '_vbfc_allow_download', true ) !== $allow;
			update_post_meta( $id, '_vbfc_allow_download', $allow );
		}

		if ( isset( $params['display_embed'] ) ) {
			update_post_meta( $id, '_vbfc_display_embed', (bool) $params['display_embed'] );
		}

		if ( array_key_exists( 'rating', $params ) && null !== $params['rating'] ) {
			$rating = in_array( $params['rating'], Attachment::RATINGS, true ) ? $params['rating'] : '';
			update_post_meta( $id, '_vbfc_rating', $rating );
		}

		if ( isset( $params['poster_id'] ) ) {
			$poster_id = (int) $params['poster_id'];
			if ( $poster_id > 0 ) {
				if ( ! wp_attachment_is_image( $poster_id ) || ! current_user_can( 'read_post', $poster_id ) ) {
					return new WP_Error( 'vbfc_invalid_poster', __( 'The poster must be an image from the media library.', 'video-block-for-cloudflare' ), array( 'status' => 400 ) );
				}
			}
			update_post_meta( $id, '_vbfc_poster_id', max( 0, $poster_id ) );
		}

		$origins_changed = false;
		if ( isset( $params['allowed_origins'] ) && is_array( $params['allowed_origins'] ) ) {
			$origins = array();
			foreach ( $params['allowed_origins'] as $origin ) {
				$clean = Uploader::sanitize_origin( (string) $origin );
				if ( '' !== $clean ) {
					$origins[] = $clean;
				}
			}
			$origins = array_values( array_unique( $origins ) );
			update_post_meta( $id, '_vbfc_allowed_origins', $origins );
			$origins_changed = true;
		}

		// --- Push to Stream.
		$client = Plugin::instance()->client();
		$fields = array();

		try {
			if ( isset( $postarr['post_title'] ) || isset( $postarr['post_content'] ) ) {
				$remote = $client->get_video( $uid );
				$meta   = isset( $remote['meta'] ) && is_array( $remote['meta'] ) ? $remote['meta'] : array();
				$fresh  = get_post( $id );

				$meta['name'] = html_entity_decode( (string) $fresh->post_title, ENT_QUOTES, get_bloginfo( 'charset' ) );
				if ( '' !== (string) $fresh->post_content ) {
					$meta['description'] = (string) $fresh->post_content;
				} else {
					unset( $meta['description'] );
				}
				if ( empty( $meta['wp_site'] ) ) {
					$meta['wp_site'] = home_url();
				}
				$fields['meta'] = array_map( 'strval', array_filter( $meta, 'is_scalar' ) );
			}

			// Always reconcile signed-URL requirement with the effective privacy.
			$fields['requireSignedURLs'] = Attachment::is_private( $id );

			if ( isset( $params['thumbnail_time'] ) ) {
				$duration = (float) get_post_meta( $id, '_vbfc_duration', true );
				if ( $duration > 0 ) {
					$fields['thumbnailTimestampPct'] = round( min( 1.0, max( 0.0, (float) $params['thumbnail_time'] / $duration ) ), 6 );
				}
			}

			if ( $origins_changed ) {
				$origins                  = Attachment::get_allowed_origins( $id );
				$fields['allowedOrigins'] = $origins ? $origins : Uploader::site_allowed_origins();
			}

			$video = $client->update_video( $uid, $fields );
			if ( is_array( $video ) && ! empty( $video ) ) {
				Attachment::apply_remote( $id, $video );
			} else {
				update_post_meta( $id, '_vbfc_require_signed', (bool) $fields['requireSignedURLs'] );
				if ( isset( $fields['thumbnailTimestampPct'] ) ) {
					update_post_meta( $id, '_vbfc_thumbnail_pct', $fields['thumbnailTimestampPct'] );
				}
			}

			if ( $download_changed ) {
				$this->toggle_downloads( $id, $uid, (bool) get_post_meta( $id, '_vbfc_allow_download', true ) );
			}
		} catch ( Api_Exception $e ) {
			return $e->to_wp_error();
		}

		// The untrimmed original kept for "restore" must never be publicly playable.
		if ( $privacy_changed ) {
			$this->protect_original( $id );
		}

		if ( $description_changed && class_exists( Chapters::class ) ) {
			Chapters::update_for_attachment( $id );
		}

		if ( $privacy_changed ) {
			/**
			 * Fires when a video's privacy setting changes.
			 *
			 * @param int $id      Attachment id.
			 * @param int $privacy New privacy value.
			 */
			do_action( 'vbfc_privacy_changed', $id, Attachment::get_privacy( $id ) );
		}

		return rest_ensure_response( Attachment::to_rest( $id ) );
	}

	/**
	 * Enable/disable MP4 downloads on Stream.
	 *
	 * @param int    $id    Attachment id.
	 * @param string $uid   UID.
	 * @param bool   $allow Whether downloads are allowed.
	 * @return void
	 * @throws Api_Exception On API failure.
	 */
	private function toggle_downloads( int $id, string $uid, bool $allow ) {
		$client = Plugin::instance()->client();
		if ( $allow ) {
			if ( Options::get( 'download_disabled', false ) || ! get_post_meta( $id, '_vbfc_ready', true ) ) {
				// Created by Attachment_Sync::on_ready once the video is ready.
				return;
			}
			$downloads = $client->create_downloads( $uid );
			update_post_meta( $id, '_vbfc_download_url', Attachment_Sync::download_url_from( $downloads, $uid ) );
		} else {
			$client->delete_downloads( $uid );
			update_post_meta( $id, '_vbfc_download_url', '' );
		}
	}

	/**
	 * DELETE /videos/{id}.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_item( WP_REST_Request $request ) {
		$id = (int) $request['id'];
		if ( '' === Attachment::get_uid( $id ) && 0 !== strpos( (string) get_post_mime_type( $id ), 'video/' ) ) {
			return new WP_Error( 'vbfc_not_found', __( 'Video not found.', 'video-block-for-cloudflare' ), array( 'status' => 404 ) );
		}
		$deleted = wp_delete_attachment( $id, true );
		if ( ! $deleted ) {
			return new WP_Error( 'vbfc_delete_failed', __( 'The video could not be deleted.', 'video-block-for-cloudflare' ), array( 'status' => 500 ) );
		}
		return rest_ensure_response(
			array(
				'deleted' => true,
				'id'      => $id,
			)
		);
	}

	/**
	 * GET /videos/{id}/status — force sync.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_status( WP_REST_Request $request ) {
		$id  = (int) $request['id'];
		$uid = $this->require_uid( $id );
		if ( is_wp_error( $uid ) ) {
			return $uid;
		}
		if ( Status::has_credentials() ) {
			$result = Attachment::sync( $id );
			if ( is_wp_error( $result ) && 404 !== (int) ( $result->get_error_data()['status'] ?? 0 ) ) {
				return $result;
			}
		}
		return rest_ensure_response( Attachment::status_subset( $id ) );
	}

	/**
	 * POST /videos/{id}/promote.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function promote( WP_REST_Request $request ) {
		$error = self::require_credentials();
		if ( $error ) {
			return $error;
		}
		$result = Uploader::promote( (int) $request['id'] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return rest_ensure_response( $result );
	}

	/**
	 * POST /videos/{id}/clip — trim.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function clip( WP_REST_Request $request ) {
		$error = self::require_credentials();
		if ( $error ) {
			return $error;
		}
		$id  = (int) $request['id'];
		$uid = $this->require_uid( $id );
		if ( is_wp_error( $uid ) ) {
			return $uid;
		}

		$start    = (float) $request['start'];
		$end      = (float) $request['end'];
		$duration = (float) get_post_meta( $id, '_vbfc_duration', true );

		if ( ! get_post_meta( $id, '_vbfc_ready', true ) ) {
			return new WP_Error( 'vbfc_not_ready', __( 'The video must finish processing before it can be trimmed.', 'video-block-for-cloudflare' ), array( 'status' => 409 ) );
		}
		if ( $end <= $start ) {
			return new WP_Error( 'vbfc_invalid_range', __( 'The end time must be after the start time.', 'video-block-for-cloudflare' ), array( 'status' => 400 ) );
		}
		if ( $duration > 0 && $end > $duration + 0.5 ) {
			return new WP_Error( 'vbfc_invalid_range', __( 'The end time is past the end of the video.', 'video-block-for-cloudflare' ), array( 'status' => 400 ) );
		}
		if ( $duration > 0 ) {
			$end = min( $end, $duration );
		}

		$post        = get_post( $id );
		$upload_args = Uploader::upload_args(
			array(
				'privacy' => Attachment::get_privacy( $id ),
				'name'    => html_entity_decode( (string) $post->post_title, ENT_QUOTES, get_bloginfo( 'charset' ) ),
			)
		);
		$clip_args   = array(
			'meta'              => $upload_args['meta'],
			'requireSignedURLs' => $upload_args['requireSignedURLs'],
			'creator'           => $upload_args['creator'],
		);
		$origins     = Attachment::get_allowed_origins( $id );
		if ( $origins ) {
			$clip_args['allowedOrigins'] = $origins;
		} elseif ( isset( $upload_args['allowedOrigins'] ) ) {
			$clip_args['allowedOrigins'] = $upload_args['allowedOrigins'];
		}

		try {
			$video = Plugin::instance()->client()->create_clip( $uid, $start, $end, $clip_args );
		} catch ( Api_Exception $e ) {
			return $e->to_wp_error();
		}

		$new_uid = Utils::sanitize_uid( (string) ( $video['uid'] ?? '' ) );
		if ( '' === $new_uid ) {
			return new WP_Error( 'vbfc_clip_failed', __( 'Cloudflare Stream did not return the trimmed video.', 'video-block-for-cloudflare' ), array( 'status' => 502 ) );
		}

		$original = Utils::sanitize_uid( (string) get_post_meta( $id, '_vbfc_original_uid', true ) );
		if ( '' === $original ) {
			update_post_meta( $id, '_vbfc_original_uid', $uid );
		} elseif ( $original !== $uid ) {
			// The previous clip is superseded; keep only the original and the new clip.
			try {
				Plugin::instance()->client()->delete_video( $uid );
			} catch ( Api_Exception $e ) {
				Attachment_Sync::log( sprintf( 'Could not delete superseded clip %s: %s', $uid, $e->getMessage() ) );
			}
		}

		$this->switch_uid( $id, $new_uid );
		if ( '' === $original ) {
			// The trimmed-out footage must not stay publicly playable.
			$this->protect_original( $id );
		}
		if ( is_array( $video ) ) {
			Attachment::apply_remote( $id, $video );
		}
		if ( ! in_array( (string) get_post_meta( $id, '_vbfc_status', true ), Attachment::PROCESSING_STATES, true ) ) {
			update_post_meta( $id, '_vbfc_status', 'queued' );
		}
		update_post_meta( $id, '_vbfc_ready', false );
		Attachment_Sync::schedule_poll( 30 );

		return rest_ensure_response( Attachment::to_rest( $id ) );
	}

	/**
	 * POST /videos/{id}/restore — undo trim.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function restore( WP_REST_Request $request ) {
		$error = self::require_credentials();
		if ( $error ) {
			return $error;
		}
		$id  = (int) $request['id'];
		$uid = $this->require_uid( $id );
		if ( is_wp_error( $uid ) ) {
			return $uid;
		}
		$original = Utils::sanitize_uid( (string) get_post_meta( $id, '_vbfc_original_uid', true ) );
		if ( '' === $original ) {
			return new WP_Error( 'vbfc_no_original', __( 'This video has not been trimmed.', 'video-block-for-cloudflare' ), array( 'status' => 400 ) );
		}

		$client = Plugin::instance()->client();
		try {
			$video = $client->get_video( $original );
		} catch ( Api_Exception $e ) {
			return $e->to_wp_error();
		}

		delete_post_meta( $id, '_vbfc_original_uid' );
		$this->switch_uid( $id, $original );
		// Make apply_remote() see a transition to ready so on_ready() rebuilds
		// captions, downloads, privacy and chapters for the restored video.
		update_post_meta( $id, '_vbfc_status', '' );
		update_post_meta( $id, '_vbfc_ready', false );
		if ( is_array( $video ) ) {
			Attachment::apply_remote( $id, $video );
		}

		if ( $uid !== $original ) {
			try {
				$client->delete_video( $uid );
			} catch ( Api_Exception $e ) {
				Attachment_Sync::log( sprintf( 'Could not delete clip %s: %s', $uid, $e->getMessage() ) );
			}
		}

		if ( Attachment::is_processing( $id ) ) {
			Attachment_Sync::schedule_poll( 30 );
		}

		return rest_ensure_response( Attachment::to_rest( $id ) );
	}

	/**
	 * Require signed URLs on the untrimmed original kept for "restore": it is
	 * not played by the site, and its uid must not expose trimmed-out footage.
	 *
	 * @param int $id Attachment id.
	 * @return void
	 */
	private function protect_original( int $id ): void {
		$original = Utils::sanitize_uid( (string) get_post_meta( $id, '_vbfc_original_uid', true ) );
		if ( '' === $original || Attachment::get_uid( $id ) === $original ) {
			return;
		}
		try {
			Plugin::instance()->client()->update_video( $original, array( 'requireSignedURLs' => true ) );
		} catch ( Api_Exception $e ) {
			Attachment_Sync::log( sprintf( 'Could not require signed URLs on original %s: %s', $original, $e->getMessage() ) );
		}
	}

	/**
	 * Point an attachment at a different UID and reset per-video caches.
	 *
	 * @param int    $id  Attachment id.
	 * @param string $uid New UID.
	 * @return void
	 */
	private function switch_uid( int $id, string $uid ): void {
		$old = Attachment::get_uid( $id );
		update_post_meta( $id, '_vbfc_uid', $uid );
		update_post_meta( $id, '_vbfc_pct', 0 );
		update_post_meta( $id, '_vbfc_error', '' );
		update_post_meta( $id, '_vbfc_captions', array() );
		update_post_meta( $id, '_vbfc_download_url', '' );
		delete_post_meta( $id, '_vbfc_ready_uid' );
		delete_post_meta( $id, '_vbfc_ready_attempts' );
		delete_post_meta( $id, '_vbfc_captions_pending' );
		delete_post_meta( $id, '_vbfc_processing_since' );
		if ( '' !== $old ) {
			wp_cache_delete( 'uid_' . $old, Attachment::CACHE_GROUP );
		}
		wp_cache_delete( 'uid_' . $uid, Attachment::CACHE_GROUP );

		if ( VBFC_MIME_TYPE === get_post_mime_type( $id ) ) {
			global $wpdb;
			// The guid column is not updated by wp_update_post for existing posts.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update( $wpdb->posts, array( 'guid' => Utils::watch_url( $uid ) ), array( 'ID' => $id ) );
			clean_post_cache( $id );
		}
	}

	/**
	 * GET /videos/{id}/download — ensure MP4 downloads exist.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function download( WP_REST_Request $request ) {
		$error = self::require_credentials();
		if ( $error ) {
			return $error;
		}
		$id  = (int) $request['id'];
		$uid = $this->require_uid( $id );
		if ( is_wp_error( $uid ) ) {
			return $uid;
		}
		if ( ! get_post_meta( $id, '_vbfc_ready', true ) ) {
			return new WP_Error( 'vbfc_not_ready', __( 'The video is still processing.', 'video-block-for-cloudflare' ), array( 'status' => 409 ) );
		}

		$client = Plugin::instance()->client();
		try {
			$downloads = $client->get_downloads( $uid );
			if ( empty( $downloads['default'] ) ) {
				$downloads = $client->create_downloads( $uid );
			}
		} catch ( Api_Exception $e ) {
			if ( 404 !== $e->get_status() ) {
				return $e->to_wp_error();
			}
			try {
				$downloads = $client->create_downloads( $uid );
			} catch ( Api_Exception $e2 ) {
				return $e2->to_wp_error();
			}
		}

		$default = isset( $downloads['default'] ) && is_array( $downloads['default'] ) ? $downloads['default'] : array();
		$status  = isset( $default['status'] ) ? sanitize_key( (string) $default['status'] ) : 'inprogress';
		$url     = Attachment_Sync::download_url_from( $downloads, $uid );
		update_post_meta( $id, '_vbfc_download_url', $url );

		if ( Attachment::needs_token( $id ) && Status::can_sign() ) {
			try {
				$token = ( new Token_Signer() )->sign( $uid, array( 'downloadable' => true ) );
				if ( $token ) {
					$url = str_replace( '/' . $uid . '/', '/' . $token . '/', $url );
				}
			} catch ( \Exception $e ) {
				// Leave the unsigned URL; the editor can retry.
				unset( $e );
			}
		}

		return rest_ensure_response(
			array(
				'status'  => $status,
				'url'     => $url,
				'percent' => isset( $default['percentComplete'] ) ? (float) $default['percentComplete'] : ( 'ready' === $status ? 100.0 : 0.0 ),
			)
		);
	}
}

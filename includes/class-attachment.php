<?php
/**
 * Attachment data model for Cloudflare Stream videos.
 *
 * Stream-only attachments use the `video/cloudflare-stream` mime type and keep
 * all Stream state in `_vbfc_*` post meta. Promoted local video attachments
 * keep their own mime type and file and simply gain a `_vbfc_uid`.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later).
 *
 * @package VideoBlockForCloudflare
 */

namespace VideoBlockForCloudflare;

use VideoBlockForCloudflare\Api\Api_Exception;
use WP_Error;
use WP_Post;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Attachment meta registry, REST field, query filters and helpers.
 */
final class Attachment {

	/**
	 * Object cache group.
	 *
	 * @var string
	 */
	const CACHE_GROUP = 'vbfc';

	/**
	 * Final (non-processing) Stream states.
	 *
	 * @var string[]
	 */
	const FINAL_STATES = array( 'ready', 'error' );

	/**
	 * Processing (non-final) Stream states.
	 *
	 * @var string[]
	 */
	const PROCESSING_STATES = array( 'pendingupload', 'downloading', 'queued', 'inprogress' );

	/**
	 * VideoPress-compatible rating values.
	 *
	 * @var string[]
	 */
	const RATINGS = array( 'G', 'PG-13', 'R-17', 'X-18' );

	/**
	 * Registered post meta: key => [type, default].
	 *
	 * @return array<string, array{0:string,1:mixed}>
	 */
	public static function meta_schema() {
		return array(
			'_vbfc_uid'             => array( 'string', '' ),
			'_vbfc_status'          => array( 'string', '' ),
			'_vbfc_pct'             => array( 'number', 0 ),
			'_vbfc_error'           => array( 'string', '' ),
			'_vbfc_ready'           => array( 'boolean', false ),
			'_vbfc_duration'        => array( 'number', -1 ),
			'_vbfc_width'           => array( 'integer', 0 ),
			'_vbfc_height'          => array( 'integer', 0 ),
			'_vbfc_size'            => array( 'integer', 0 ),
			'_vbfc_thumbnail_pct'   => array( 'number', 0 ),
			'_vbfc_poster_id'       => array( 'integer', 0 ),
			'_vbfc_privacy'         => array( 'integer', Privacy::SITE_DEFAULT ),
			'_vbfc_require_signed'  => array( 'boolean', false ),
			'_vbfc_allowed_origins' => array( 'array', array() ),
			'_vbfc_allow_download'  => array( 'boolean', false ),
			'_vbfc_download_url'    => array( 'string', '' ),
			'_vbfc_display_embed'   => array( 'boolean', true ),
			'_vbfc_rating'          => array( 'string', '' ),
			'_vbfc_chapters_vtt'    => array( 'string', '' ),
			'_vbfc_original_uid'    => array( 'string', '' ),
			'_vbfc_captions'        => array( 'array', array() ),
			'_vbfc_synced_at'       => array( 'integer', 0 ),
			'_vbfc_upload_lock'     => array( 'integer', 0 ),
		);
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'register_meta' ) );
		add_action( 'rest_api_init', array( $this, 'register_rest_field' ) );

		add_filter( 'rest_attachment_query', array( $this, 'filter_rest_query' ), 10, 2 );
		add_filter( 'rest_attachment_collection_params', array( $this, 'filter_collection_params' ) );
		add_filter( 'ajax_query_attachments_args', array( $this, 'filter_ajax_query' ) );

		add_filter( 'wp_prepare_attachment_for_js', array( $this, 'prepare_attachment_for_js' ), 10, 2 );
		add_filter( 'wp_mime_type_icon', array( $this, 'mime_type_icon' ), 10, 3 );
		add_filter( 'wp_get_attachment_image_src', array( $this, 'attachment_image_src' ), 10, 4 );
		add_filter( 'post_mime_types', array( $this, 'post_mime_types' ) );

		// Keep the uid → attachment lookup cache coherent.
		add_action( 'added_post_meta', array( $this, 'flush_uid_cache' ), 10, 4 );
		add_action( 'updated_post_meta', array( $this, 'flush_uid_cache' ), 10, 4 );
		add_action( 'deleted_post_meta', array( $this, 'flush_uid_cache' ), 10, 4 );

		// Media library integration for Stream-only attachments.
		add_filter( 'get_edit_post_link', array( $this, 'edit_post_link' ), 10, 3 );
		add_action( 'attachment_updated', array( $this, 'attachment_updated' ), 10, 3 );
		add_action( self::PUSH_META_HOOK, array( __CLASS__, 'push_meta' ) );
		add_action( 'wp_enqueue_media', array( $this, 'enqueue_media_integration' ) );
	}

	/**
	 * Cron hook that pushes a title/description edit to Stream.
	 *
	 * @var string
	 */
	const PUSH_META_HOOK = 'vbfc_push_attachment_meta';

	/**
	 * Nesting depth of plugin-initiated attachment updates (no push back to Stream).
	 *
	 * @var int
	 */
	private static $suspend_push = 0;

	/**
	 * Run a callback without pushing the resulting attachment edits to Stream
	 * (the caller pushes them itself, or the data came from Stream).
	 *
	 * @param callable $callback Callback.
	 * @return mixed Callback result.
	 */
	public static function without_push( callable $callback ) {
		++self::$suspend_push;
		try {
			return $callback();
		} finally {
			--self::$suspend_push;
		}
	}

	/**
	 * Point "Edit" links of Stream-only attachments at the plugin's video
	 * screen: the core attachment editor cannot play them.
	 *
	 * @param string $link    Edit link.
	 * @param int    $post_id Post id.
	 * @param string $context Context ('display' escapes ampersands).
	 * @return string
	 */
	public function edit_post_link( $link, $post_id, $context ) {
		unset( $context );
		$post_id = (int) $post_id;
		if ( ! $link || VBFC_MIME_TYPE !== get_post_mime_type( $post_id ) || ! current_user_can( 'upload_files' ) ) {
			return $link;
		}
		return Admin_Page::url( '/video/' . $post_id );
	}

	/**
	 * Title/description edits made in core screens (attachment editor, media
	 * modal sidebar): rebuild chapters and push the change to Stream.
	 *
	 * @param int     $post_id     Attachment id.
	 * @param WP_Post $post_after  Attachment after the update.
	 * @param WP_Post $post_before Attachment before the update.
	 * @return void
	 */
	public function attachment_updated( $post_id, $post_after, $post_before ) {
		$post_id = (int) $post_id;
		if ( self::$suspend_push > 0 || ! $post_after instanceof WP_Post || ! $post_before instanceof WP_Post || '' === self::get_uid( $post_id ) ) {
			return;
		}
		$title_changed       = (string) $post_after->post_title !== (string) $post_before->post_title;
		$description_changed = (string) $post_after->post_content !== (string) $post_before->post_content;
		if ( ! $title_changed && ! $description_changed ) {
			return;
		}

		if ( $description_changed && class_exists( __NAMESPACE__ . '\\Chapters' ) ) {
			Chapters::update_for_attachment( $post_id );
		}

		if ( Status::has_credentials() && ! wp_next_scheduled( self::PUSH_META_HOOK, array( $post_id ) ) ) {
			wp_schedule_single_event( time(), self::PUSH_META_HOOK, array( $post_id ) );
		}
	}

	/**
	 * Cron: push an attachment's title and description to Stream meta.
	 *
	 * @param int $attachment_id Attachment id.
	 * @return void
	 */
	public static function push_meta( $attachment_id ): void {
		$attachment_id = (int) $attachment_id;
		$uid           = self::get_uid( $attachment_id );
		$post          = get_post( $attachment_id );
		if ( '' === $uid || ! $post instanceof WP_Post || ! Status::has_credentials() ) {
			return;
		}
		try {
			$client = Plugin::instance()->client();
			$remote = $client->get_video( $uid );
			$meta   = isset( $remote['meta'] ) && is_array( $remote['meta'] ) ? $remote['meta'] : array();

			$meta['name'] = html_entity_decode( (string) $post->post_title, ENT_QUOTES, get_bloginfo( 'charset' ) );
			if ( '' !== (string) $post->post_content ) {
				$meta['description'] = (string) $post->post_content;
			} else {
				unset( $meta['description'] );
			}
			if ( empty( $meta['wp_site'] ) ) {
				$meta['wp_site'] = home_url();
			}
			$client->update_video( $uid, array( 'meta' => array_map( 'strval', array_filter( $meta, 'is_scalar' ) ) ) );
		} catch ( Api_Exception $e ) {
			$retry = $e->get_retry_after();
			if ( $retry > 0 || $e->get_status() >= 500 || 0 === $e->get_status() ) {
				wp_schedule_single_event( time() + max( 60, $retry ), self::PUSH_META_HOOK, array( $attachment_id ) );
			}
			Attachment_Sync::log( sprintf( 'Could not push title/description of attachment %d to Stream: %s', $attachment_id, $e->getMessage() ) );
		}
	}

	/**
	 * Media modal / Media Library integration: play Stream-only attachments in
	 * the attachment details view with the plugin player, show processing
	 * state, and refresh processing items live through Heartbeat.
	 *
	 * @return void
	 */
	public function enqueue_media_integration() {
		if ( ! current_user_can( 'upload_files' ) ) {
			return;
		}

		// The two-column attachment details (Media Library grid) play Stream
		// videos with the plugin player (the facade is upgraded on insertion).
		global $pagenow;
		if ( is_admin() && 'upload.php' === $pagenow ) {
			Player_Renderer::enqueue();
		}

		$i18n = array(
			'processing' => __( 'This video is still processing on Cloudflare Stream.', 'video-block-for-cloudflare' ),
			/* translators: %s: percentage complete, e.g. 42%. */
			'percent'    => __( 'Processing: %s', 'video-block-for-cloudflare' ),
			'error'      => __( 'Cloudflare Stream could not process this video:', 'video-block-for-cloudflare' ),
			'edit'       => __( 'Edit in Cloudflare Stream', 'video-block-for-cloudflare' ),
		);

		$details = <<<'JS'
( function ( $, _ ) {
	var media = window.wp && window.wp.media;
	if ( ! media || ! media.view || ! media.view.Attachment || ! media.view.Attachment.Details ) {
		return;
	}
	var i18n = window.vbfcMediaI18n || {};
	var FINAL = [ 'ready', 'error' ];

	function decorate( view ) {
		var vbfc = view.model && view.model.get( 'vbfc' );
		if ( ! vbfc ) {
			return;
		}
		var $wrapper = view.$( '.wp-media-wrapper.wp-video' );
		if ( vbfc.player_html && $wrapper.length ) {
			// MediaElement cannot play a Stream source: swap in the plugin player.
			if ( media.mixin && media.mixin.removeAllPlayers ) {
				media.mixin.removeAllPlayers();
			}
			$wrapper.replaceWith( $( '<div class="vbfc-media-player" />' ).html( vbfc.player_html ) );
		}

		view.$( '.vbfc-media-status' ).remove();
		var $status = $( '<div class="vbfc-media-status" />' );
		if ( vbfc.error ) {
			$status.append( $( '<p class="vbfc-media-status__error" />' ).text( ( i18n.error || '' ) + ' ' + vbfc.error ) );
		} else if ( vbfc.status && -1 === _.indexOf( FINAL, vbfc.status ) ) {
			var text = i18n.processing || '';
			if ( vbfc.pct > 0 && i18n.percent ) {
				text += ' ' + i18n.percent.replace( '%s', Math.round( vbfc.pct ) + '%' );
			}
			$status.append( $( '<p class="vbfc-media-status__processing" />' ).text( text ) );
		}
		if ( vbfc.edit_url ) {
			$status.append( $( '<p />' ).append( $( '<a />' ).attr( 'href', vbfc.edit_url ).text( i18n.edit || '' ) ) );
		}
		if ( $status.children().length ) {
			var $target = view.$( '.attachment-info, .details' ).first();
			if ( $target.length ) {
				$target.after( $status );
			} else {
				view.$el.append( $status );
			}
		}
	}

	var Details = media.view.Attachment.Details;
	if ( ! Details.prototype.vbfcPatched ) {
		var render = Details.prototype.render;
		Details.prototype.render = function () {
			var result = render.apply( this, arguments );
			decorate( this );
			return result;
		};
		Details.prototype.vbfcPatched = true;
	}
} )( window.jQuery, window._ );
JS;

		$heartbeat = <<<'JS'
( function ( $, _ ) {
	var FINAL = [ 'ready', 'error' ];

	function models() {
		var media = window.wp && window.wp.media;
		return media && media.model && media.model.Attachments && media.model.Attachments.all ? media.model.Attachments.all : null;
	}

	$( document ).on( 'heartbeat-send', function ( event, data ) {
		var all = models();
		if ( ! all ) {
			return;
		}
		var ids = [];
		all.each( function ( model ) {
			var vbfc = model.get( 'vbfc' );
			if ( vbfc && vbfc.status && -1 === _.indexOf( FINAL, vbfc.status ) && ids.length < 20 ) {
				ids.push( model.id );
			}
		} );
		if ( ids.length ) {
			data.vbfc_processing = ids;
			if ( window.wp && window.wp.heartbeat && window.wp.heartbeat.interval ) {
				window.wp.heartbeat.interval( 15 );
			}
		}
	} );

	$( document ).on( 'heartbeat-tick', function ( event, data ) {
		var all = models();
		if ( ! all || ! data || ! data.vbfc_processing ) {
			return;
		}
		_.each( data.vbfc_processing, function ( status, id ) {
			var model = all.get( parseInt( id, 10 ) );
			if ( ! model || ! status ) {
				return;
			}
			if ( -1 !== _.indexOf( FINAL, status.status ) ) {
				// Reload the full attachment (poster, player markup, sizes).
				model.fetch();
				return;
			}
			var changes = { vbfc: _.extend( {}, model.get( 'vbfc' ), status ) };
			if ( status.poster ) {
				var image = { src: status.poster, width: model.get( 'width' ) || 640, height: model.get( 'height' ) || 360 };
				changes.image = image;
				changes.thumb = image;
			}
			model.set( changes );
		} );
	} );
} )( window.jQuery, window._ );
JS;

		wp_add_inline_script( 'media-views', 'window.vbfcMediaI18n = ' . wp_json_encode( $i18n ) . ";\n" . $details, 'after' );

		wp_enqueue_script( 'heartbeat' );
		wp_add_inline_script( 'heartbeat', $heartbeat, 'after' );
	}

	/**
	 * Register attachment post meta.
	 *
	 * @return void
	 */
	public function register_meta() {
		foreach ( self::meta_schema() as $key => $def ) {
			list( $type, $default ) = $def;

			$args = array(
				'type'          => $type,
				'single'        => true,
				'default'       => $default,
				'show_in_rest'  => false,
				'auth_callback' => static function ( $allowed, $meta_key, $object_id ) {
					return current_user_can( 'edit_post', $object_id );
				},
			);

			if ( 'array' === $type ) {
				$args['sanitize_callback'] = static function ( $value ) {
					return is_array( $value ) ? $value : array();
				};
			}

			register_post_meta( 'attachment', $key, $args );
		}
	}

	/**
	 * Register the `vbfc` REST field on attachments.
	 *
	 * @return void
	 */
	public function register_rest_field() {
		register_rest_field(
			'attachment',
			'vbfc',
			array(
				'get_callback' => static function ( $item ) {
					$id = isset( $item['id'] ) ? (int) $item['id'] : 0;
					if ( ! $id || '' === self::get_uid( $id ) ) {
						return null;
					}
					// Core serves unattached media to anyone: only people who manage
					// media get the full object (original uid, captions, origins...).
					if ( current_user_can( 'upload_files' ) || current_user_can( 'edit_post', $id ) ) {
						return self::to_rest( $id );
					}
					return self::to_public_rest( $id );
				},
				'schema'       => array(
					'description' => __( 'Cloudflare Stream video data.', 'video-block-for-cloudflare' ),
					'type'        => array( 'object', 'null' ),
					'context'     => array( 'view', 'edit', 'embed' ),
					'readonly'    => true,
				),
			)
		);
	}

	/**
	 * Document the custom collection params on /wp/v2/media.
	 *
	 * @param array $params Collection params.
	 * @return array
	 */
	public function filter_collection_params( $params ) {
		$params['vbfc_only']    = array(
			'description' => __( 'Limit results to Cloudflare Stream videos.', 'video-block-for-cloudflare' ),
			'type'        => 'boolean',
		);
		$params['vbfc_local']   = array(
			'description' => __( 'Limit results to local videos not yet on Cloudflare Stream.', 'video-block-for-cloudflare' ),
			'type'        => 'boolean',
		);
		$params['vbfc_privacy'] = array(
			'description' => __( 'Filter Stream videos by privacy setting.', 'video-block-for-cloudflare' ),
			'type'        => 'integer',
			'enum'        => array( Privacy::PUBLIC, Privacy::PRIVATE, Privacy::SITE_DEFAULT ),
		);
		$params['vbfc_status']  = array(
			'description' => __( 'Filter Stream videos by processing status.', 'video-block-for-cloudflare' ),
			'type'        => 'string',
			'enum'        => array( 'ready', 'processing', 'error' ),
		);
		return $params;
	}

	/**
	 * Apply vbfc_* filters to the REST attachment query.
	 *
	 * @param array           $args    WP_Query args.
	 * @param WP_REST_Request $request Request.
	 * @return array
	 */
	public function filter_rest_query( $args, $request ) {
		// The media endpoint is public; the Stream filters (which can enumerate
		// private videos) are for people who manage media.
		if ( ! current_user_can( 'upload_files' ) ) {
			return $args;
		}
		return self::apply_query_filters(
			$args,
			array(
				'vbfc_only'    => $request->get_param( 'vbfc_only' ),
				'vbfc_local'   => $request->get_param( 'vbfc_local' ),
				'vbfc_privacy' => $request->get_param( 'vbfc_privacy' ),
				'vbfc_status'  => $request->get_param( 'vbfc_status' ),
			)
		);
	}

	/**
	 * Apply vbfc_* filters to the media modal (admin-ajax query-attachments) query.
	 *
	 * @param array $query WP_Query args.
	 * @return array
	 */
	public function filter_ajax_query( $query ) {
		// wp_ajax_query_attachments() strips unknown keys, so read ours from the raw request.
		// The AJAX action itself has already verified the upload_files capability.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$raw = isset( $_REQUEST['query'] ) && is_array( $_REQUEST['query'] ) ? wp_unslash( $_REQUEST['query'] ) : array();

		$filters = array();
		foreach ( array( 'vbfc_only', 'vbfc_local', 'vbfc_privacy', 'vbfc_status' ) as $key ) {
			$filters[ $key ] = isset( $raw[ $key ] ) && is_scalar( $raw[ $key ] ) ? sanitize_text_field( (string) $raw[ $key ] ) : null;
		}

		// Make Stream-only attachments appear under the "Video" type filter.
		if ( isset( $query['post_mime_type'] ) ) {
			$mime = $query['post_mime_type'];
			if ( 'video' === $mime ) {
				$query['post_mime_type'] = array( 'video', VBFC_MIME_TYPE );
			} elseif ( is_array( $mime ) && in_array( 'video', $mime, true ) && ! in_array( VBFC_MIME_TYPE, $mime, true ) ) {
				$query['post_mime_type'][] = VBFC_MIME_TYPE;
			}
		}

		return self::apply_query_filters( $query, $filters );
	}

	/**
	 * Apply the vbfc_* filter set to WP_Query args.
	 *
	 * @param array $args    WP_Query args.
	 * @param array $filters vbfc_only, vbfc_local, vbfc_privacy, vbfc_status.
	 * @return array
	 */
	public static function apply_query_filters( array $args, array $filters ) {
		$meta_query = array();

		if ( ! empty( $filters['vbfc_only'] ) && Utils::bool_attr( $filters['vbfc_only'] ) ) {
			$meta_query[] = array(
				'key'     => '_vbfc_uid',
				'compare' => 'EXISTS',
			);
		}

		if ( ! empty( $filters['vbfc_local'] ) && Utils::bool_attr( $filters['vbfc_local'] ) ) {
			$meta_query[]           = array(
				'key'     => '_vbfc_uid',
				'compare' => 'NOT EXISTS',
			);
			$mimes                  = array_values(
				array_filter(
					get_allowed_mime_types(),
					static function ( $mime ) {
						return 0 === strpos( $mime, 'video/' );
					}
				)
			);
			$args['post_mime_type'] = $mimes ? $mimes : 'video';
		}

		if ( isset( $filters['vbfc_privacy'] ) && '' !== $filters['vbfc_privacy'] && null !== $filters['vbfc_privacy'] ) {
			$privacy = Privacy::sanitize( $filters['vbfc_privacy'] );
			if ( Privacy::SITE_DEFAULT === $privacy ) {
				$meta_query[] = array(
					'relation' => 'OR',
					array(
						'key'   => '_vbfc_privacy',
						'value' => (string) Privacy::SITE_DEFAULT,
					),
					array(
						'key'     => '_vbfc_privacy',
						'compare' => 'NOT EXISTS',
					),
				);
			} else {
				$meta_query[] = array(
					'key'   => '_vbfc_privacy',
					'value' => (string) $privacy,
				);
			}
		}

		if ( ! empty( $filters['vbfc_status'] ) ) {
			$status = sanitize_key( (string) $filters['vbfc_status'] );
			if ( 'ready' === $status ) {
				$meta_query[] = array(
					'key'   => '_vbfc_status',
					'value' => 'ready',
				);
			} elseif ( 'error' === $status ) {
				$meta_query[] = array(
					'key'   => '_vbfc_status',
					'value' => 'error',
				);
			} elseif ( 'processing' === $status ) {
				$meta_query[] = array(
					'key'     => '_vbfc_status',
					'value'   => self::PROCESSING_STATES,
					'compare' => 'IN',
				);
			}
		}

		if ( $meta_query ) {
			$existing = isset( $args['meta_query'] ) && is_array( $args['meta_query'] ) ? $args['meta_query'] : array();
			if ( $existing ) {
				$meta_query[] = $existing;
			}
			$meta_query['relation'] = 'AND';
			$args['meta_query']     = $meta_query; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		}

		return $args;
	}

	/**
	 * Add the "Cloudflare Stream" mime label so the media list knows the type.
	 *
	 * @param array $types Post mime types.
	 * @return array
	 */
	public function post_mime_types( $types ) {
		if ( ! isset( $types[ VBFC_MIME_TYPE ] ) ) {
			$types[ VBFC_MIME_TYPE ] = array(
				__( 'Cloudflare Stream', 'video-block-for-cloudflare' ),
				__( 'Manage Cloudflare Stream', 'video-block-for-cloudflare' ),
				/* translators: %s: number of videos. */
				_n_noop( 'Cloudflare Stream <span class="count">(%s)</span>', 'Cloudflare Stream <span class="count">(%s)</span>', 'video-block-for-cloudflare' ),
			);
		}
		return $types;
	}

	/**
	 * Add Stream data to the media modal attachment model.
	 *
	 * @param array   $response   Attachment data for JS.
	 * @param WP_Post $attachment Attachment post.
	 * @return array
	 */
	public function prepare_attachment_for_js( $response, $attachment ) {
		if ( ! $attachment instanceof WP_Post ) {
			return $response;
		}
		$uid = self::get_uid( $attachment->ID );
		if ( '' === $uid ) {
			return $response;
		}

		$data             = self::to_rest( $attachment->ID );
		$response['vbfc'] = array(
			'uid'            => $data['uid'],
			'status'         => $data['status'],
			'pct'            => $data['pct'],
			'ready'          => $data['ready'],
			'error'          => $data['error'],
			'duration'       => $data['duration'],
			'width'          => $data['width'],
			'height'         => $data['height'],
			'privacy'        => $data['privacy'],
			'is_private'     => $data['is_private'],
			'poster'         => $data['poster'],
			'poster_id'      => $data['poster_id'],
			'hls'            => $data['hls'],
			'watch_url'      => $data['watch_url'],
			'rating'         => $data['rating'],
			'allow_download' => $data['allow_download'],
			'display_embed'  => $data['display_embed'],
			'is_local'       => $data['is_local'],
		);

		$response['type'] = 'video';
		if ( VBFC_MIME_TYPE === $attachment->post_mime_type ) {
			$response['subtype'] = 'cloudflare-stream';

			// Attachment details: the core <video> cannot play the Stream watch page.
			if ( current_user_can( 'upload_files' ) ) {
				$response['vbfc']['edit_url'] = Admin_Page::url( '/video/' . $attachment->ID );
				if ( $data['ready'] ) {
					$response['vbfc']['player_html'] = Player_Renderer::render(
						array(
							'uid'    => $uid,
							'id'     => (int) $attachment->ID,
							'postId' => 0,
						)
					);
				}
			}
		}

		$width  = $data['width'] > 0 ? $data['width'] : 640;
		$height = $data['height'] > 0 ? $data['height'] : 360;

		if ( '' !== $data['poster'] ) {
			$image             = array(
				'src'    => $data['poster'],
				'width'  => $width,
				'height' => $height,
			);
			$response['image'] = $image;
			$response['thumb'] = $image;
		}

		if ( $data['duration'] > 0 ) {
			$response['fileLength']              = Utils::format_duration( (float) $data['duration'] );
			$response['fileLengthHumanReadable'] = human_readable_duration( Utils::format_duration( (float) $data['duration'] ) );
		}
		if ( $data['size'] > 0 && empty( $response['filesizeInBytes'] ) ) {
			$response['filesizeInBytes']       = $data['size'];
			$response['filesizeHumanReadable'] = size_format( $data['size'] );
		}
		if ( empty( $response['width'] ) && $data['width'] > 0 ) {
			$response['width']  = $data['width'];
			$response['height'] = $data['height'];
		}

		return $response;
	}

	/**
	 * Use the generic video icon for Stream-only attachments.
	 *
	 * @param string $icon    Icon URL.
	 * @param string $mime    Mime type.
	 * @param int    $post_id Attachment id.
	 * @return string
	 */
	public function mime_type_icon( $icon, $mime, $post_id ) {
		if ( VBFC_MIME_TYPE !== $mime ) {
			return $icon;
		}
		$video_icon = wp_mime_type_icon( 'video/mp4' );
		return $video_icon ? $video_icon : $icon;
	}

	/**
	 * Provide a Stream thumbnail as the image for Stream-only attachments.
	 *
	 * @param array|false  $image         Image data.
	 * @param int          $attachment_id Attachment id.
	 * @param string|int[] $size          Size.
	 * @param bool         $icon          Whether an icon was requested.
	 * @return array|false
	 */
	public function attachment_image_src( $image, $attachment_id, $size, $icon ) {
		if ( $image || VBFC_MIME_TYPE !== get_post_mime_type( $attachment_id ) ) {
			return $image;
		}
		$data = self::to_rest( (int) $attachment_id );
		if ( '' === $data['poster'] ) {
			return $image;
		}
		return array(
			$data['poster'],
			$data['width'] > 0 ? $data['width'] : 640,
			$data['height'] > 0 ? $data['height'] : 360,
			false,
		);
	}

	/**
	 * Flush the uid lookup cache when `_vbfc_uid` changes.
	 *
	 * @param int|int[] $meta_id    Meta id(s).
	 * @param int       $object_id  Post id.
	 * @param string    $meta_key   Meta key.
	 * @param mixed     $meta_value Meta value.
	 * @return void
	 */
	public function flush_uid_cache( $meta_id, $object_id, $meta_key, $meta_value ) {
		if ( '_vbfc_uid' !== $meta_key ) {
			return;
		}
		if ( is_string( $meta_value ) && '' !== $meta_value ) {
			wp_cache_delete( 'uid_' . strtolower( $meta_value ), self::CACHE_GROUP );
		}
	}

	/**
	 * Get the Stream UID of an attachment.
	 *
	 * @param int $attachment_id Attachment id.
	 * @return string '' when none.
	 */
	public static function get_uid( int $attachment_id ): string {
		if ( $attachment_id <= 0 ) {
			return '';
		}
		$uid = get_post_meta( $attachment_id, '_vbfc_uid', true );
		return is_string( $uid ) ? Utils::sanitize_uid( $uid ) : '';
	}

	/**
	 * Find the attachment that holds a Stream UID.
	 *
	 * @param string $uid Stream UID.
	 * @return int Attachment id or 0.
	 */
	public static function find_by_uid( string $uid ): int {
		$uid = Utils::sanitize_uid( $uid );
		if ( '' === $uid ) {
			return 0;
		}

		$cache_key = 'uid_' . $uid;
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( $cached && self::get_uid( (int) $cached ) === $uid && 'attachment' === get_post_type( (int) $cached ) ) {
			return (int) $cached;
		}

		$ids = get_posts(
			array(
				'post_type'        => 'attachment',
				'post_status'      => array( 'inherit', 'private', 'publish', 'draft', 'pending', 'future' ),
				'posts_per_page'   => 1,
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => true,
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'meta_key'         => '_vbfc_uid', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'       => $uid, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);

		$id = $ids ? (int) $ids[0] : 0;
		if ( $id ) {
			wp_cache_set( $cache_key, $id, self::CACHE_GROUP, HOUR_IN_SECONDS );
		}
		return $id;
	}

	/**
	 * Find the attachment that keeps a UID as its pre-trim original.
	 *
	 * @param string $uid Stream UID.
	 * @return int Attachment id or 0.
	 */
	public static function find_by_original_uid( string $uid ): int {
		$uid = Utils::sanitize_uid( $uid );
		if ( '' === $uid ) {
			return 0;
		}
		$ids = get_posts(
			array(
				'post_type'        => 'attachment',
				'post_status'      => 'any',
				'posts_per_page'   => 1,
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => true,
				'meta_key'         => '_vbfc_original_uid', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'       => $uid, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		return $ids ? (int) $ids[0] : 0;
	}

	/**
	 * Count attachments referencing a uid (as current or original uid).
	 *
	 * @param string $uid        Stream UID.
	 * @param int    $exclude_id Attachment id to exclude.
	 * @return int
	 */
	public static function count_references( string $uid, int $exclude_id = 0 ): int {
		$uid = Utils::sanitize_uid( $uid );
		if ( '' === $uid ) {
			return 0;
		}
		$ids = get_posts(
			array(
				'post_type'        => 'attachment',
				'post_status'      => 'any',
				'posts_per_page'   => 5,
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => true,
				'post__not_in'     => $exclude_id ? array( $exclude_id ) : array(),
				'meta_query'       => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					'relation' => 'OR',
					array(
						'key'   => '_vbfc_uid',
						'value' => $uid,
					),
					array(
						'key'   => '_vbfc_original_uid',
						'value' => $uid,
					),
				),
			)
		);
		return count( $ids );
	}

	/**
	 * Create a Stream-only attachment for a UID.
	 *
	 * @param string $uid   Stream UID.
	 * @param array  $video Optional Cloudflare video object.
	 * @param array  $args  title, description, post_parent, privacy, author, status.
	 * @return int Attachment id, 0 on failure.
	 */
	public static function create_for_uid( string $uid, array $video = array(), array $args = array() ): int {
		$uid = Utils::sanitize_uid( $uid );
		if ( '' === $uid ) {
			return 0;
		}

		$existing = self::find_by_uid( $uid );
		if ( $existing ) {
			if ( $video ) {
				self::apply_remote( $existing, $video );
			}
			return $existing;
		}

		$title = isset( $args['title'] ) ? sanitize_text_field( (string) $args['title'] ) : '';
		if ( '' === $title && isset( $video['meta']['name'] ) && is_string( $video['meta']['name'] ) ) {
			$title = sanitize_text_field( $video['meta']['name'] );
		}
		if ( '' === $title ) {
			/* translators: %s: first characters of the Stream video id. */
			$title = sprintf( __( 'Video %s', 'video-block-for-cloudflare' ), substr( $uid, 0, 8 ) );
		}

		$description = isset( $args['description'] ) ? sanitize_textarea_field( (string) $args['description'] ) : '';
		if ( '' === $description && isset( $video['meta']['description'] ) && is_string( $video['meta']['description'] ) ) {
			$description = sanitize_textarea_field( $video['meta']['description'] );
		}

		if ( isset( $args['privacy'] ) ) {
			$privacy = Privacy::sanitize( $args['privacy'] );
		} elseif ( isset( $video['requireSignedURLs'] ) ) {
			// Preserve the remote state for imported videos.
			$remote_private = (bool) $video['requireSignedURLs'];
			$site_private   = Privacy::is_private( Privacy::SITE_DEFAULT );
			if ( $remote_private === $site_private ) {
				$privacy = Privacy::SITE_DEFAULT;
			} else {
				$privacy = $remote_private ? Privacy::PRIVATE : Privacy::PUBLIC;
			}
		} else {
			$privacy = Privacy::SITE_DEFAULT;
		}

		$author = isset( $args['author'] ) ? (int) $args['author'] : get_current_user_id();
		$parent = isset( $args['post_parent'] ) ? (int) $args['post_parent'] : 0;
		$status = isset( $args['status'] ) ? sanitize_key( (string) $args['status'] ) : 'pendingupload';

		$postarr = array(
			'post_title'     => $title,
			'post_content'   => $description,
			'post_excerpt'   => '',
			'post_status'    => 'inherit',
			'post_mime_type' => VBFC_MIME_TYPE,
			'guid'           => Utils::watch_url( $uid ),
			'post_author'    => $author > 0 ? $author : 0,
			'meta_input'     => array(
				'_vbfc_uid'           => $uid,
				'_vbfc_status'        => $status,
				'_vbfc_pct'           => 0,
				'_vbfc_ready'         => false,
				'_vbfc_duration'      => -1,
				'_vbfc_privacy'       => $privacy,
				'_vbfc_display_embed' => true,
			),
		);
		if ( isset( $video['created'] ) && is_string( $video['created'] ) ) {
			$created = strtotime( $video['created'] );
			if ( $created ) {
				$postarr['post_date_gmt'] = gmdate( 'Y-m-d H:i:s', $created );
				$postarr['post_date']     = get_date_from_gmt( $postarr['post_date_gmt'] );
			}
		}

		$id = wp_insert_attachment( wp_slash( $postarr ), false, $parent, true );
		if ( is_wp_error( $id ) || ! $id ) {
			return 0;
		}
		$id = (int) $id;

		update_post_meta(
			$id,
			'_wp_attachment_metadata',
			array(
				'mime_type'  => VBFC_MIME_TYPE,
				'fileformat' => 'm3u8',
				'dataformat' => 'hls',
			)
		);

		wp_cache_set( 'uid_' . $uid, $id, self::CACHE_GROUP, HOUR_IN_SECONDS );

		if ( $video ) {
			self::apply_remote( $id, $video );
		}

		/**
		 * Fires after a Stream-only attachment is created.
		 *
		 * @param int    $id    Attachment id.
		 * @param string $uid   Stream UID.
		 * @param array  $video Cloudflare video object (may be empty).
		 */
		do_action( 'vbfc_attachment_created', $id, $uid, $video );

		return $id;
	}

	/**
	 * Map a Cloudflare video object onto attachment meta.
	 *
	 * @param int   $attachment_id Attachment id.
	 * @param array $video         Cloudflare video object.
	 * @return void
	 */
	public static function apply_remote( int $attachment_id, array $video ): void {
		$post = get_post( $attachment_id );
		if ( ! $post instanceof WP_Post || 'attachment' !== $post->post_type ) {
			return;
		}

		$previous_status = (string) get_post_meta( $attachment_id, '_vbfc_status', true );
		$previous_ready  = (bool) get_post_meta( $attachment_id, '_vbfc_ready', true );

		$status = is_array( $video['status'] ?? null ) ? $video['status'] : array();
		$state  = isset( $status['state'] ) ? sanitize_key( (string) $status['state'] ) : '';
		if ( '' !== $state ) {
			update_post_meta( $attachment_id, '_vbfc_status', $state );
		}

		if ( isset( $status['pctComplete'] ) && is_numeric( $status['pctComplete'] ) ) {
			update_post_meta( $attachment_id, '_vbfc_pct', min( 100.0, max( 0.0, (float) $status['pctComplete'] ) ) );
		} elseif ( 'ready' === $state ) {
			update_post_meta( $attachment_id, '_vbfc_pct', 100.0 );
		}

		$error = '';
		if ( ! empty( $status['errorReasonCode'] ) ) {
			$error = sanitize_text_field( (string) $status['errorReasonCode'] );
			if ( ! empty( $status['errorReasonText'] ) ) {
				$error .= ': ' . sanitize_text_field( (string) $status['errorReasonText'] );
			}
		} elseif ( ! empty( $status['errorReasonText'] ) ) {
			$error = sanitize_text_field( (string) $status['errorReasonText'] );
		}
		update_post_meta( $attachment_id, '_vbfc_error', $error );

		if ( array_key_exists( 'readyToStream', $video ) ) {
			update_post_meta( $attachment_id, '_vbfc_ready', (bool) $video['readyToStream'] );
		}

		$duration = isset( $video['duration'] ) && is_numeric( $video['duration'] ) ? (float) $video['duration'] : null;
		if ( null !== $duration ) {
			update_post_meta( $attachment_id, '_vbfc_duration', $duration );
		}

		$width  = isset( $video['input']['width'] ) ? (int) $video['input']['width'] : 0;
		$height = isset( $video['input']['height'] ) ? (int) $video['input']['height'] : 0;
		if ( $width > 0 && $height > 0 ) {
			update_post_meta( $attachment_id, '_vbfc_width', $width );
			update_post_meta( $attachment_id, '_vbfc_height', $height );
		}

		if ( isset( $video['size'] ) && is_numeric( $video['size'] ) && (int) $video['size'] > 0 ) {
			update_post_meta( $attachment_id, '_vbfc_size', (int) $video['size'] );
		}

		if ( isset( $video['thumbnailTimestampPct'] ) && is_numeric( $video['thumbnailTimestampPct'] ) ) {
			update_post_meta( $attachment_id, '_vbfc_thumbnail_pct', min( 1.0, max( 0.0, (float) $video['thumbnailTimestampPct'] ) ) );
		}

		if ( array_key_exists( 'requireSignedURLs', $video ) ) {
			update_post_meta( $attachment_id, '_vbfc_require_signed', (bool) $video['requireSignedURLs'] );
		}

		if ( '' === trim( (string) $post->post_title ) && ! empty( $video['meta']['name'] ) && is_string( $video['meta']['name'] ) ) {
			// The title comes from Stream: do not push it back.
			self::without_push(
				static function () use ( $attachment_id, $video ) {
					return wp_update_post(
						wp_slash(
							array(
								'ID'         => $attachment_id,
								'post_title' => sanitize_text_field( $video['meta']['name'] ),
							)
						)
					);
				}
			);
		}

		update_post_meta( $attachment_id, '_vbfc_synced_at', time() );

		// Mirror dimensions/length into the standard attachment metadata.
		$metadata = wp_get_attachment_metadata( $attachment_id );
		if ( ! is_array( $metadata ) ) {
			$metadata = array();
		}
		if ( $width > 0 && $height > 0 ) {
			$metadata['width']  = $width;
			$metadata['height'] = $height;
		}
		if ( null !== $duration && $duration > 0 ) {
			$metadata['length']           = (int) round( $duration );
			$metadata['length_formatted'] = Utils::format_duration( $duration );
		}
		if ( VBFC_MIME_TYPE === $post->post_mime_type ) {
			$metadata['mime_type'] = VBFC_MIME_TYPE;
			if ( isset( $video['size'] ) && (int) $video['size'] > 0 ) {
				$metadata['filesize'] = (int) $video['size'];
			}
		}
		wp_update_attachment_metadata( $attachment_id, $metadata );

		// First transition to ready (on_ready() itself is idempotent per uid).
		if ( 'ready' === $state && ( 'ready' !== $previous_status || ! $previous_ready ) ) {
			Attachment_Sync::on_ready( $attachment_id );
		}

		/**
		 * Fires after remote Stream data was applied to an attachment.
		 *
		 * @param int   $attachment_id Attachment id.
		 * @param array $video         Cloudflare video object.
		 */
		do_action( 'vbfc_remote_applied', $attachment_id, $video );
	}

	/**
	 * Fetch the remote video and apply it.
	 *
	 * @param int $attachment_id Attachment id.
	 * @return array|WP_Error Canonical video object.
	 */
	public static function sync( int $attachment_id ) {
		$uid = self::get_uid( $attachment_id );
		if ( '' === $uid ) {
			return new WP_Error( 'vbfc_not_found', __( 'This attachment is not a Cloudflare Stream video.', 'video-block-for-cloudflare' ), array( 'status' => 404 ) );
		}
		if ( ! Status::has_credentials() ) {
			return new WP_Error( 'vbfc_not_configured', __( 'Cloudflare Stream is not configured.', 'video-block-for-cloudflare' ), array( 'status' => 400 ) );
		}

		try {
			$video = Plugin::instance()->client()->get_video( $uid );
		} catch ( Api_Exception $e ) {
			if ( 404 === $e->get_status() ) {
				update_post_meta( $attachment_id, '_vbfc_status', 'error' );
				update_post_meta( $attachment_id, '_vbfc_error', 'ERR_NOT_FOUND' );
				update_post_meta( $attachment_id, '_vbfc_ready', false );
				update_post_meta( $attachment_id, '_vbfc_synced_at', time() );
			}
			return $e->to_wp_error();
		}

		// Captions already pending before this sync; on_ready() (run by
		// apply_remote() on the first ready transition) refreshes them itself.
		$captions_pending = metadata_exists( 'post', $attachment_id, '_vbfc_captions_pending' );
		$ready_uid        = (string) get_post_meta( $attachment_id, '_vbfc_ready_uid', true );

		if ( is_array( $video ) ) {
			self::apply_remote( $attachment_id, $video );
		}

		// Captions still being generated: refresh the cached list.
		if (
			$captions_pending
			&& metadata_exists( 'post', $attachment_id, '_vbfc_captions_pending' )
			&& (string) get_post_meta( $attachment_id, '_vbfc_ready_uid', true ) === $ready_uid
		) {
			try {
				Attachment_Sync::refresh_captions( $attachment_id );
			} catch ( Api_Exception $e ) {
				Attachment_Sync::log( sprintf( 'Caption refresh failed for %s: %s', $uid, $e->getMessage() ) );
			}
		}

		return self::to_rest( $attachment_id );
	}

	/**
	 * Whether the attachment needs a fresh sync.
	 *
	 * @param int $attachment_id Attachment id.
	 * @param int $max_age       Seconds.
	 * @return bool
	 */
	public static function is_stale( int $attachment_id, int $max_age ): bool {
		$synced = (int) get_post_meta( $attachment_id, '_vbfc_synced_at', true );
		return ( time() - $synced ) > $max_age;
	}

	/**
	 * Whether the attachment is still processing.
	 *
	 * @param int $attachment_id Attachment id.
	 * @return bool
	 */
	public static function is_processing( int $attachment_id ): bool {
		$status = (string) get_post_meta( $attachment_id, '_vbfc_status', true );
		return '' === $status || in_array( $status, self::PROCESSING_STATES, true );
	}

	/**
	 * Get the stored privacy setting.
	 *
	 * @param int $attachment_id Attachment id.
	 * @return int Privacy::*.
	 */
	public static function get_privacy( int $attachment_id ): int {
		if ( ! metadata_exists( 'post', $attachment_id, '_vbfc_privacy' ) ) {
			return Privacy::SITE_DEFAULT;
		}
		return Privacy::sanitize( get_post_meta( $attachment_id, '_vbfc_privacy', true ) );
	}

	/**
	 * Whether the attachment is effectively private.
	 *
	 * @param int $attachment_id Attachment id.
	 * @return bool
	 */
	public static function is_private( int $attachment_id ): bool {
		return Privacy::is_private( self::get_privacy( $attachment_id ) );
	}

	/**
	 * Whether playback of this attachment needs a signed token
	 * (private, or Stream currently requires signed URLs).
	 *
	 * @param int $attachment_id Attachment id.
	 * @return bool
	 */
	public static function needs_token( int $attachment_id ): bool {
		return self::is_private( $attachment_id ) || (bool) get_post_meta( $attachment_id, '_vbfc_require_signed', true );
	}

	/**
	 * Poster time in seconds derived from the thumbnail pct.
	 *
	 * @param int $attachment_id Attachment id.
	 * @return float
	 */
	public static function poster_time( int $attachment_id ): float {
		$pct      = (float) get_post_meta( $attachment_id, '_vbfc_thumbnail_pct', true );
		$duration = (float) get_post_meta( $attachment_id, '_vbfc_duration', true );
		return ( $pct > 0 && $duration > 0 ) ? round( $pct * $duration, 3 ) : 0.0;
	}

	/**
	 * Allowed-origins list stored for the attachment.
	 *
	 * @param int $attachment_id Attachment id.
	 * @return string[]
	 */
	public static function get_allowed_origins( int $attachment_id ): array {
		$origins = get_post_meta( $attachment_id, '_vbfc_allowed_origins', true );
		return is_array( $origins ) ? array_values( array_filter( array_map( 'strval', $origins ) ) ) : array();
	}

	/**
	 * Canonical video object (the `vbfc` REST field).
	 *
	 * @param int $attachment_id Attachment id.
	 * @return array
	 */
	public static function to_rest( int $attachment_id ): array {
		$post = get_post( $attachment_id );
		$uid  = self::get_uid( $attachment_id );

		$duration   = (float) get_post_meta( $attachment_id, '_vbfc_duration', true );
		$privacy    = self::get_privacy( $attachment_id );
		$is_private = Privacy::is_private( $privacy );
		$needs      = $is_private || (bool) get_post_meta( $attachment_id, '_vbfc_require_signed', true );
		$poster_id  = (int) get_post_meta( $attachment_id, '_vbfc_poster_id', true );
		$status     = (string) get_post_meta( $attachment_id, '_vbfc_status', true );
		$rating     = (string) get_post_meta( $attachment_id, '_vbfc_rating', true );

		$poster = '';
		if ( $poster_id > 0 ) {
			$poster_url = wp_get_attachment_image_url( $poster_id, 'full' );
			$poster     = $poster_url ? $poster_url : '';
		}
		if ( '' === $poster && '' !== $uid ) {
			$thumb_args = array();
			$time       = self::poster_time( $attachment_id );
			if ( $time > 0 ) {
				$thumb_args['time'] = $time;
			}
			if ( ! $needs ) {
				$poster = Utils::thumbnail_url( $uid, $thumb_args );
			} elseif ( current_user_can( 'upload_files' ) && Status::can_sign() ) {
				// Editors get a short-lived signed thumbnail; never exposed to anonymous visitors.
				try {
					$signer = new Token_Signer();
					$token  = $signer->sign( $uid, array( 'ttl' => (int) Options::get( 'token_ttl', 3600 ) ) );
					$poster = $token ? Utils::thumbnail_url( $token, $thumb_args ) : '';
				} catch ( \Exception $e ) {
					$poster = '';
				}
			}
		}

		$chapters = array();
		if ( $post instanceof WP_Post && '' !== trim( (string) $post->post_content ) && class_exists( __NAMESPACE__ . '\\Chapters' ) ) {
			$parsed   = Chapters::parse( (string) $post->post_content, max( 0.0, $duration ) );
			$chapters = is_array( $parsed ) ? $parsed : array();
		}

		$captions = get_post_meta( $attachment_id, '_vbfc_captions', true );
		$file     = get_attached_file( $attachment_id );
		$is_local = $post instanceof WP_Post && VBFC_MIME_TYPE !== $post->post_mime_type && $file && file_exists( $file );

		$data = array(
			'id'               => $attachment_id,
			'uid'              => $uid,
			'title'            => $post instanceof WP_Post ? html_entity_decode( (string) $post->post_title, ENT_QUOTES, get_bloginfo( 'charset' ) ) : '',
			'description'      => $post instanceof WP_Post ? (string) $post->post_content : '',
			'status'           => $status,
			'pct'              => (float) get_post_meta( $attachment_id, '_vbfc_pct', true ),
			'error'            => (string) get_post_meta( $attachment_id, '_vbfc_error', true ),
			'ready'            => (bool) get_post_meta( $attachment_id, '_vbfc_ready', true ),
			'duration'         => $duration,
			'width'            => (int) get_post_meta( $attachment_id, '_vbfc_width', true ),
			'height'           => (int) get_post_meta( $attachment_id, '_vbfc_height', true ),
			'size'             => (int) get_post_meta( $attachment_id, '_vbfc_size', true ),
			'privacy'          => $privacy,
			'is_private'       => $is_private,
			'require_signed'   => (bool) get_post_meta( $attachment_id, '_vbfc_require_signed', true ),
			'allow_download'   => (bool) get_post_meta( $attachment_id, '_vbfc_allow_download', true ),
			'download_url'     => (string) get_post_meta( $attachment_id, '_vbfc_download_url', true ),
			'display_embed'    => metadata_exists( 'post', $attachment_id, '_vbfc_display_embed' ) ? (bool) get_post_meta( $attachment_id, '_vbfc_display_embed', true ) : true,
			'rating'           => in_array( $rating, self::RATINGS, true ) ? $rating : '',
			'poster'           => $poster,
			'poster_id'        => $poster_id,
			'thumbnail_pct'    => (float) get_post_meta( $attachment_id, '_vbfc_thumbnail_pct', true ),
			'hls'              => ( '' !== $uid && ! $needs ) ? Utils::hls_url( $uid ) : '',
			'watch_url'        => '' !== $uid ? Utils::watch_url( $uid ) : '',
			'allowed_origins'  => self::get_allowed_origins( $attachment_id ),
			'captions'         => is_array( $captions ) ? array_values( $captions ) : array(),
			'chapters'         => $chapters,
			'has_chapters_vtt' => '' !== (string) get_post_meta( $attachment_id, '_vbfc_chapters_vtt', true ),
			'original_uid'     => (string) get_post_meta( $attachment_id, '_vbfc_original_uid', true ),
			'created'          => $post instanceof WP_Post ? (string) mysql_to_rfc3339( $post->post_date_gmt ) : '',
			'author'           => $post instanceof WP_Post ? (int) $post->post_author : 0,
			'is_local'         => (bool) $is_local,
			'mime_type'        => $post instanceof WP_Post ? (string) $post->post_mime_type : '',
			'synced_at'        => (int) get_post_meta( $attachment_id, '_vbfc_synced_at', true ),
		);

		/**
		 * Filters the canonical video object.
		 *
		 * @param array $data          Video data.
		 * @param int   $attachment_id Attachment id.
		 */
		return (array) apply_filters( 'vbfc_video_data', $data, $attachment_id );
	}

	/**
	 * Public subset of the video object for people who do not manage media
	 * (the `vbfc` REST field is readable by anyone who can read the attachment).
	 * Private videos never expose their uid, download URL or editing data.
	 *
	 * @param int $attachment_id Attachment id.
	 * @return array
	 */
	public static function to_public_rest( int $attachment_id ): array {
		$data    = self::to_rest( $attachment_id );
		$private = self::needs_token( $attachment_id );

		$public = array(
			'id'            => $data['id'],
			'uid'           => $private ? '' : $data['uid'],
			'title'         => $data['title'],
			'status'        => $data['status'],
			'ready'         => $data['ready'],
			'duration'      => $data['duration'],
			'width'         => $data['width'],
			'height'        => $data['height'],
			'is_private'    => $private,
			'display_embed' => $data['display_embed'],
			'rating'        => $data['rating'],
			'poster'        => $data['poster'],
			'hls'           => $data['hls'],
			'watch_url'     => $private ? '' : $data['watch_url'],
			'chapters'      => $private ? array() : $data['chapters'],
			'mime_type'     => $data['mime_type'],
		);

		/**
		 * Filters the public subset of the video object.
		 *
		 * @param array $public        Public data.
		 * @param int   $attachment_id Attachment id.
		 */
		return (array) apply_filters( 'vbfc_public_video_data', $public, $attachment_id );
	}

	/**
	 * Small status subset used by heartbeat and the status route.
	 *
	 * @param int $attachment_id Attachment id.
	 * @return array
	 */
	public static function status_subset( int $attachment_id ): array {
		$data = self::to_rest( $attachment_id );
		return array(
			'status'   => $data['status'],
			'pct'      => $data['pct'],
			'ready'    => $data['ready'],
			'error'    => $data['error'],
			'duration' => $data['duration'],
			'poster'   => $data['poster'],
		);
	}
}

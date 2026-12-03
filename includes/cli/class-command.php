<?php
/**
 * WP-CLI: `wp vbfc`.
 *
 * @package VideoBlockForCloudflare
 */

namespace VideoBlockForCloudflare\Cli;

use VideoBlockForCloudflare\Api\Api_Exception;
use VideoBlockForCloudflare\Attachment;
use VideoBlockForCloudflare\Attachment_Sync;
use VideoBlockForCloudflare\Options;
use VideoBlockForCloudflare\Plugin;
use VideoBlockForCloudflare\Privacy;
use VideoBlockForCloudflare\Status;
use VideoBlockForCloudflare\Uploader;
use VideoBlockForCloudflare\Utils;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Manage Cloudflare Stream videos.
 */
final class Command {

	/**
	 * Abort unless credentials are configured.
	 *
	 * @return void
	 */
	private function require_credentials() {
		if ( ! Status::has_credentials() ) {
			WP_CLI::error( 'Cloudflare Stream is not configured. Set the account ID and API token first.' );
		}
	}

	/**
	 * Shows connection status and library counts.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp vbfc status
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Assoc args.
	 * @return void
	 */
	public function status( $args, $assoc_args ) {
		$connection = Status::has_credentials() ? Status::verify_connection() : array(
			'ok'    => false,
			'error' => 'Missing credentials',
		);

		$counts = array(
			'total'      => $this->count_attachments( array() ),
			'ready'      => $this->count_attachments( array( 'vbfc_status' => 'ready' ) ),
			'processing' => $this->count_attachments( array( 'vbfc_status' => 'processing' ) ),
			'error'      => $this->count_attachments( array( 'vbfc_status' => 'error' ) ),
		);

		$rows = array(
			array(
				'key'   => 'account_id',
				'value' => Options::get_account_id(),
			),
			array(
				'key'   => 'has_credentials',
				'value' => Status::has_credentials() ? 'yes' : 'no',
			),
			array(
				'key'   => 'connection',
				'value' => ! empty( $connection['ok'] ) ? 'ok' : 'failed' . ( ! empty( $connection['error'] ) ? ': ' . $connection['error'] : '' ),
			),
			array(
				'key'   => 'customer_code',
				'value' => Options::get_customer_code(),
			),
			array(
				'key'   => 'configured',
				'value' => Status::is_configured() ? 'yes' : 'no',
			),
			array(
				'key'   => 'can_sign',
				'value' => Status::can_sign() ? 'yes' : 'no',
			),
			array(
				'key'   => 'webhook_registered',
				'value' => Options::get( 'webhook_registered', false ) ? 'yes' : 'no',
			),
		);
		foreach ( $counts as $key => $count ) {
			$rows[] = array(
				'key'   => 'videos_' . $key,
				'value' => $count,
			);
		}

		WP_CLI\Utils\format_items( $assoc_args['format'] ?? 'table', $rows, array( 'key', 'value' ) );
	}

	/**
	 * Count Stream attachments matching filters.
	 *
	 * @param array $filters vbfc_* filters.
	 * @return int
	 */
	private function count_attachments( array $filters ): int {
		$query = new \WP_Query(
			Attachment::apply_query_filters(
				array(
					'post_type'      => 'attachment',
					'post_status'    => 'any',
					'posts_per_page' => 1,
					'fields'         => 'ids',
				),
				array_merge( array( 'vbfc_only' => '1' ), $filters )
			)
		);
		return (int) $query->found_posts;
	}

	/**
	 * Lists videos in the Cloudflare Stream account.
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<limit>]
	 * : Maximum number of videos.
	 * ---
	 * default: 50
	 * ---
	 *
	 * [--search=<search>]
	 * : Search by name.
	 *
	 * [--status=<status>]
	 * : Filter by processing state.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 *   - ids
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp vbfc list --limit=10 --search=intro
	 *
	 * @subcommand list
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Assoc args.
	 * @return void
	 */
	public function list_( $args, $assoc_args ) {
		$this->require_credentials();

		$query = array( 'limit' => max( 1, min( 1000, (int) ( $assoc_args['limit'] ?? 50 ) ) ) );
		if ( ! empty( $assoc_args['search'] ) ) {
			$query['search'] = (string) $assoc_args['search'];
		}
		if ( ! empty( $assoc_args['status'] ) ) {
			$query['status'] = (string) $assoc_args['status'];
		}

		try {
			$result = Plugin::instance()->client()->list_videos( $query );
		} catch ( Api_Exception $e ) {
			WP_CLI::error( $e->getMessage() );
			return;
		}

		$rows = array();
		foreach ( $result['videos'] ?? array() as $video ) {
			$uid    = (string) ( $video['uid'] ?? '' );
			$rows[] = array(
				'uid'           => $uid,
				'name'          => (string) ( $video['meta']['name'] ?? '' ),
				'state'         => (string) ( $video['status']['state'] ?? '' ),
				'duration'      => isset( $video['duration'] ) && $video['duration'] > 0 ? Utils::format_duration( (float) $video['duration'] ) : '',
				'private'       => ! empty( $video['requireSignedURLs'] ) ? 'yes' : 'no',
				'created'       => (string) ( $video['created'] ?? '' ),
				'attachment_id' => Attachment::find_by_uid( $uid ),
			);
		}

		$format = $assoc_args['format'] ?? 'table';
		if ( 'ids' === $format ) {
			WP_CLI::line( implode( ' ', wp_list_pluck( $rows, 'uid' ) ) );
			return;
		}
		WP_CLI\Utils\format_items( $format, $rows, array( 'uid', 'name', 'state', 'duration', 'private', 'created', 'attachment_id' ) );
	}

	/**
	 * Imports Stream videos (by uid or Stream URL) or copies public video URLs into Stream.
	 *
	 * ## OPTIONS
	 *
	 * <source>...
	 * : One or more Stream UIDs, Stream URLs or public http(s) video URLs.
	 *
	 * [--privacy=<privacy>]
	 * : Privacy for new attachments: public, private or default.
	 * ---
	 * default: default
	 * ---
	 *
	 * [--post_parent=<id>]
	 * : Attach to this post.
	 *
	 * ## EXAMPLES
	 *
	 *     wp vbfc import 0123456789abcdef0123456789abcdef
	 *     wp vbfc import https://example.com/video.mp4
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Assoc args.
	 * @return void
	 */
	public function import( $args, $assoc_args ) {
		$this->require_credentials();

		$privacy = $this->privacy_arg( $assoc_args['privacy'] ?? 'default' );
		$parent  = (int) ( $assoc_args['post_parent'] ?? 0 );
		$client  = Plugin::instance()->client();
		$errors  = 0;

		foreach ( $args as $source ) {
			$source = trim( (string) $source );
			$uid    = Utils::sanitize_uid( $source );
			if ( '' === $uid ) {
				$uid = Utils::parse_uid_from_url( $source );
			}

			try {
				if ( '' !== $uid ) {
					$existing = Attachment::find_by_uid( $uid );
					if ( $existing ) {
						Attachment::sync( $existing );
						WP_CLI::log( sprintf( '%s already imported as attachment %d (synced).', $uid, $existing ) );
						continue;
					}
					$video = $client->get_video( $uid );
					$id    = Attachment::create_for_uid(
						$uid,
						$video,
						array(
							'post_parent' => $parent,
							'status'      => (string) ( $video['status']['state'] ?? 'queued' ),
						) + ( null === $privacy ? array() : array( 'privacy' => $privacy ) )
					);
				} elseif ( preg_match( '#^https?://#i', $source ) ) {
					$name  = sanitize_text_field( rawurldecode( wp_basename( (string) wp_parse_url( $source, PHP_URL_PATH ) ) ) );
					$title = (string) preg_replace( '/\.[^.]+$/', '', $name );
					$video = $client->copy_from_url(
						$source,
						Uploader::upload_args(
							array(
								'privacy' => null === $privacy ? Privacy::SITE_DEFAULT : $privacy,
								'name'    => $title,
							)
						)
					);
					$uid   = Utils::sanitize_uid( (string) ( $video['uid'] ?? '' ) );
					$id    = '' !== $uid ? Attachment::create_for_uid(
						$uid,
						$video,
						array(
							'title'       => $title,
							'post_parent' => $parent,
							'status'      => 'downloading',
						) + ( null === $privacy ? array() : array( 'privacy' => $privacy ) )
					) : 0;
				} else {
					WP_CLI::warning( sprintf( 'Not a Stream UID, Stream URL or http(s) URL: %s', $source ) );
					++$errors;
					continue;
				}
			} catch ( Api_Exception $e ) {
				WP_CLI::warning( sprintf( '%s: %s', $source, $e->getMessage() ) );
				++$errors;
				continue;
			}

			if ( ! $id ) {
				WP_CLI::warning( sprintf( 'Could not create an attachment for %s.', $source ) );
				++$errors;
				continue;
			}
			if ( Attachment::is_processing( $id ) ) {
				Attachment_Sync::schedule_poll( 30 );
			}
			WP_CLI::success( sprintf( 'Imported %s as attachment %d.', $uid, $id ) );
		}

		if ( $errors ) {
			WP_CLI::error( sprintf( '%d source(s) failed.', $errors ) );
		}
	}

	/**
	 * Creates attachments for every video in the Stream account that is not imported yet.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Only report what would be imported.
	 *
	 * ## EXAMPLES
	 *
	 *     wp vbfc import-all
	 *
	 * @subcommand import-all
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Assoc args.
	 * @return void
	 */
	public function import_all( $args, $assoc_args ) {
		$this->require_credentials();

		$dry     = ! empty( $assoc_args['dry-run'] );
		$client  = Plugin::instance()->client();
		$before  = '';
		$created = 0;
		$skipped = 0;
		$pages   = 0;

		do {
			$query = array( 'limit' => 1000 );
			if ( '' !== $before ) {
				$query['before'] = $before;
			}
			try {
				$result = $client->list_videos( $query );
			} catch ( Api_Exception $e ) {
				WP_CLI::error( $e->getMessage() );
				return;
			}
			$videos = $result['videos'] ?? array();
			foreach ( $videos as $video ) {
				$uid = Utils::sanitize_uid( (string) ( $video['uid'] ?? '' ) );
				if ( '' === $uid ) {
					continue;
				}
				if ( isset( $video['created'] ) ) {
					$before = (string) $video['created'];
				}
				if ( Attachment::find_by_uid( $uid ) ) {
					++$skipped;
					continue;
				}
				if ( $dry ) {
					WP_CLI::log( sprintf( 'Would import %s (%s)', $uid, (string) ( $video['meta']['name'] ?? '' ) ) );
					++$created;
					continue;
				}
				$id = Attachment::create_for_uid(
					$uid,
					$video,
					array(
						'author' => get_current_user_id(),
						'status' => (string) ( $video['status']['state'] ?? 'queued' ),
					)
				);
				if ( $id ) {
					++$created;
					WP_CLI::log( sprintf( 'Imported %s as attachment %d', $uid, $id ) );
				}
			}
			++$pages;
			$more = ! empty( $result['range'] ) && (int) $result['range'] > 0 && count( $videos ) > 0;
		} while ( $more && $pages < 1000 );

		if ( ! $dry && self::has_processing() ) {
			Attachment_Sync::schedule_poll( 30 );
		}

		WP_CLI::success( sprintf( '%s %d video(s); %d already imported.', $dry ? 'Would import' : 'Imported', $created, $skipped ) );
	}

	/**
	 * Whether any attachment is still processing.
	 *
	 * @return bool
	 */
	private static function has_processing(): bool {
		return (bool) Attachment_Sync::processing_ids( 1 );
	}

	/**
	 * Syncs attachments from Cloudflare Stream: refreshes status and captions,
	 * and pushes the effective privacy (requireSignedURLs) when it differs.
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : Attachment ids.
	 *
	 * [--all]
	 * : Sync every Stream attachment.
	 *
	 * ## EXAMPLES
	 *
	 *     wp vbfc sync 123 456
	 *     wp vbfc sync --all
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Assoc args.
	 * @return void
	 */
	public function sync( $args, $assoc_args ) {
		$this->require_credentials();

		$ids = array_map( 'intval', $args );
		if ( ! empty( $assoc_args['all'] ) ) {
			$ids = get_posts(
				array(
					'post_type'      => 'attachment',
					'post_status'    => 'any',
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'meta_key'       => '_vbfc_uid', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_compare'   => 'EXISTS',
				)
			);
		}
		if ( ! $ids ) {
			WP_CLI::error( 'Pass attachment ids or --all.' );
		}

		$progress = \WP_CLI\Utils\make_progress_bar( 'Syncing videos', count( $ids ) );
		$failed   = 0;
		foreach ( $ids as $id ) {
			$result = Attachment::sync( (int) $id );
			if ( ! is_wp_error( $result ) ) {
				$result = Attachment_Sync::reconcile_privacy_for( (int) $id );
			}
			if ( ! is_wp_error( $result ) && 'ready' === (string) get_post_meta( (int) $id, '_vbfc_status', true ) ) {
				try {
					Attachment_Sync::refresh_captions( (int) $id );
				} catch ( Api_Exception $e ) {
					$result = $e->to_wp_error();
				}
			}
			if ( is_wp_error( $result ) ) {
				++$failed;
				WP_CLI::warning( sprintf( 'Attachment %d: %s', $id, $result->get_error_message() ) );
			}
			$progress->tick();
		}
		$progress->finish();

		if ( $failed ) {
			WP_CLI::error( sprintf( '%d of %d failed.', $failed, count( $ids ) ) );
		}
		WP_CLI::success( sprintf( 'Synced %d video(s).', count( $ids ) ) );
	}

	/**
	 * Uploads local video attachments to Cloudflare Stream.
	 *
	 * ## OPTIONS
	 *
	 * <attachment_id>...
	 * : Local video attachment ids.
	 *
	 * ## EXAMPLES
	 *
	 *     wp vbfc promote 42
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Assoc args.
	 * @return void
	 */
	public function promote( $args, $assoc_args ) {
		$this->require_credentials();

		$failed = 0;
		foreach ( $args as $id ) {
			$id     = (int) $id;
			$result = Uploader::promote( $id );
			if ( is_wp_error( $result ) ) {
				++$failed;
				WP_CLI::warning( sprintf( 'Attachment %d: %s', $id, $result->get_error_message() ) );
				continue;
			}
			WP_CLI::success( sprintf( 'Attachment %d uploaded as %s (%s).', $id, $result['uid'], $result['status'] ) );
		}
		if ( $failed ) {
			WP_CLI::error( sprintf( '%d attachment(s) failed.', $failed ) );
		}
	}

	/**
	 * Deletes a video attachment (and, per settings, the Stream video).
	 *
	 * ## OPTIONS
	 *
	 * <attachment_id>
	 * : Attachment id.
	 *
	 * [--yes]
	 * : Skip confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     wp vbfc delete 42 --yes
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Assoc args.
	 * @return void
	 */
	public function delete( $args, $assoc_args ) {
		$id = (int) ( $args[0] ?? 0 );
		if ( ! $id || 'attachment' !== get_post_type( $id ) ) {
			WP_CLI::error( 'Attachment not found.' );
		}
		$uid = Attachment::get_uid( $id );
		WP_CLI::confirm(
			sprintf(
				'Delete attachment %d%s?',
				$id,
				'' !== $uid && Options::get( 'delete_remote', true ) ? ' and Stream video ' . $uid : ''
			),
			$assoc_args
		);
		if ( ! wp_delete_attachment( $id, true ) ) {
			WP_CLI::error( 'The attachment could not be deleted.' );
		}
		WP_CLI::success( sprintf( 'Deleted attachment %d.', $id ) );
	}

	/**
	 * Parse a --privacy value.
	 *
	 * @param string $value public|private|default.
	 * @return int|null Null for "default" (keeps remote state on import).
	 */
	private function privacy_arg( string $value ) {
		switch ( strtolower( $value ) ) {
			case 'public':
			case '0':
				return Privacy::PUBLIC;
			case 'private':
			case '1':
				return Privacy::PRIVATE;
			case 'default':
			case 'site':
			case '2':
				return null;
		}
		WP_CLI::error( 'Invalid --privacy value. Use public, private or default.' );
		return null;
	}
}

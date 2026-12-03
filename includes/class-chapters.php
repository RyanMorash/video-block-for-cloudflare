<?php
/**
 * Video chapters: description timestamps → chapter list → WebVTT.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later):
 * projects/packages/videopress/src/client/utils/video-chapters/
 * (extract-video-chapters, description, generate-chapters-file).
 *
 * Line recognition follows VideoPress exactly: a line is a chapter line when
 * it contains a `H:MM:SS` / `MM:SS` timestamp (optionally wrapped in
 * parentheses); the title is whichever side of the timestamp holds the text
 * (`00:00 Intro`, `Intro - 00:00`, `(0:00) Intro`). Validation follows the
 * plugin spec (§5.4): first chapter at 0:00, at least two chapters, every
 * chapter titled, strictly increasing start times, none past the end of the
 * video when the duration is known.
 *
 * @package VideoBlockForCloudflare
 */

namespace VideoBlockForCloudflare;

defined( 'ABSPATH' ) || exit;

/**
 * Chapters helper (all static).
 */
final class Chapters {

	/**
	 * Minimum number of chapters for a description to produce a chapters track.
	 */
	const MIN_CHAPTERS = 2;

	/**
	 * Fallback length of the last cue when the video duration is unknown.
	 */
	const UNKNOWN_DURATION_TAIL = 3600;

	/**
	 * Timestamp recogniser (port of VideoPress `extractSingleChapter` regex).
	 */
	const TIME_REGEX = '/(\(?(\d{1,2}:\d{2}:\d{2}|\d{1,2}:\d{2})\)?)/';

	/**
	 * Extract a single chapter from one description line.
	 *
	 * @param string $line Line of text.
	 * @return array|null ['start' => int seconds, 'title' => string] or null.
	 */
	public static function extract_line( string $line ) {
		if ( ! preg_match( self::TIME_REGEX, $line, $m, PREG_OFFSET_CAPTURE ) ) {
			return null;
		}

		$time_block  = $m[1][0];
		$block_index = (int) $m[1][1];
		$time        = $m[2][0];

		$parts = array_map( 'intval', explode( ':', $time ) );
		if ( 2 === count( $parts ) ) {
			array_unshift( $parts, 0 );
		}
		list( $hours, $minutes, $seconds ) = $parts;

		// "1:75:00" or "12:99" are not timestamps.
		if ( $seconds > 59 || ( $hours > 0 && $minutes > 59 ) ) {
			return null;
		}

		$block_length     = strlen( $time_block );
		$line_length      = strlen( $line );
		$remaining_length = $line_length - $block_length;

		// Title is on whichever side of the timestamp the bulk of the text sits.
		if ( $block_index < $remaining_length / 2 ) {
			$title = substr( $line, $block_index + $block_length );
		} else {
			$title = substr( $line, 0, $block_index );
		}

		return array(
			'start' => $hours * 3600 + $minutes * 60 + $seconds,
			'title' => self::normalize_title( (string) $title ),
		);
	}

	/**
	 * Trim a title and strip the separators people put between timestamp and
	 * text ("00:00 - Intro", "Intro – 00:00", "00:00: Intro").
	 *
	 * @param string $title Raw title.
	 * @return string
	 */
	public static function normalize_title( string $title ): string {
		$title = trim( wp_strip_all_tags( $title ) );
		for ( $i = 0; $i < 5; $i++ ) {
			$stripped = trim( (string) preg_replace( '/^[\-–—:|]+\s*|\s*[\-–—:|]+$/u', '', $title ) );
			if ( $stripped === $title ) {
				break;
			}
			$title = $stripped;
		}
		// Collapse internal whitespace; titles are single-line cue payloads.
		return trim( (string) preg_replace( '/\s+/u', ' ', $title ) );
	}

	/**
	 * Return every chapter line of a description in document order, without
	 * validating them.
	 *
	 * @param string $description Video description.
	 * @return array<int, array{start:int, title:string}>
	 */
	public static function extract( string $description ): array {
		if ( '' === trim( $description ) ) {
			return array();
		}
		$lines = preg_split( '/\r\n|\r|\n/', $description );
		$rows  = array();
		foreach ( (array) $lines as $line ) {
			$chapter = self::extract_line( (string) $line );
			if ( null !== $chapter ) {
				$rows[] = $chapter;
			}
		}
		return $rows;
	}

	/**
	 * Validate chapter rows.
	 *
	 * @param array $rows     Rows from extract().
	 * @param float $duration Video duration in seconds (0 = unknown).
	 * @return array{valid: bool, errors: array<int, array{code:string, row:int|null, message:string}>}
	 */
	public static function validate( array $rows, float $duration = 0 ): array {
		$errors = array();

		if ( empty( $rows ) ) {
			$errors[] = array(
				'code'    => 'no-chapters',
				'row'     => null,
				'message' => __( 'No chapter timestamps were found in the description.', 'video-block-for-cloudflare' ),
			);
			return array(
				'valid'  => false,
				'errors' => $errors,
			);
		}

		if ( 0 !== (int) $rows[0]['start'] ) {
			$errors[] = array(
				'code'    => 'first-not-zero',
				'row'     => 0,
				'message' => __( 'The first chapter must start at 00:00.', 'video-block-for-cloudflare' ),
			);
		}

		if ( count( $rows ) < self::MIN_CHAPTERS ) {
			$errors[] = array(
				'code'    => 'too-few-chapters',
				'row'     => null,
				'message' => __( 'At least two chapters are required.', 'video-block-for-cloudflare' ),
			);
		}

		foreach ( $rows as $index => $row ) {
			if ( '' === trim( (string) $row['title'] ) ) {
				$errors[] = array(
					'code'    => 'missing-title',
					'row'     => $index,
					'message' => __( 'Every chapter needs a title.', 'video-block-for-cloudflare' ),
				);
			}
			if ( $index > 0 && (int) $row['start'] <= (int) $rows[ $index - 1 ]['start'] ) {
				$errors[] = array(
					'code'    => 'not-ascending',
					'row'     => $index,
					'message' => __( 'Chapters must be in ascending order without repeated timestamps.', 'video-block-for-cloudflare' ),
				);
			}
			if ( $duration > 0 && (float) $row['start'] >= $duration ) {
				$errors[] = array(
					'code'    => 'exceeds-duration',
					'row'     => $index,
					'message' => __( 'Chapters cannot start after the video ends.', 'video-block-for-cloudflare' ),
				);
			}
		}

		return array(
			'valid'  => empty( $errors ),
			'errors' => $errors,
		);
	}

	/**
	 * Parse a description into chapters.
	 *
	 * @param string $description Video description.
	 * @param float  $duration    Video duration in seconds (0 = unknown).
	 * @return array<int, array{start:int, title:string}> Chapters, or [] when the description holds no valid chapter list.
	 */
	public static function parse( string $description, float $duration = 0 ): array {
		$rows = self::extract( $description );
		if ( ! self::validate( $rows, $duration )['valid'] ) {
			return array();
		}
		return array_values(
			array_map(
				static function ( $row ) {
					return array(
						'start' => (int) $row['start'],
						'title' => (string) $row['title'],
					);
				},
				$rows
			)
		);
	}

	/**
	 * Format seconds as a WebVTT timestamp (HH:MM:SS.mmm).
	 *
	 * @param float $seconds Seconds.
	 * @return string
	 */
	public static function vtt_timestamp( float $seconds ): string {
		$ms      = (int) round( max( 0, $seconds ) * 1000 );
		$hours   = intdiv( $ms, 3600000 );
		$ms     -= $hours * 3600000;
		$minutes = intdiv( $ms, 60000 );
		$ms     -= $minutes * 60000;
		$secs    = intdiv( $ms, 1000 );
		$ms     -= $secs * 1000;
		return sprintf( '%02d:%02d:%02d.%03d', $hours, $minutes, $secs, $ms );
	}

	/**
	 * Format seconds as a description timestamp (MM:SS or H:MM:SS), the
	 * normalised form VideoPress writes back into descriptions.
	 *
	 * @param float $seconds Seconds.
	 * @return string
	 */
	public static function format_timestamp( float $seconds ): string {
		$total = (int) floor( max( 0, $seconds ) );
		$h     = intdiv( $total, 3600 );
		$m     = intdiv( $total % 3600, 60 );
		$s     = $total % 60;
		return $h > 0 ? sprintf( '%d:%02d:%02d', $h, $m, $s ) : sprintf( '%02d:%02d', $m, $s );
	}

	/**
	 * Generate a WebVTT chapters file.
	 *
	 * @param array $chapters Chapters from parse() ([['start'=>sec,'title'=>str],…]).
	 * @param float $duration Video duration in seconds (0 = unknown).
	 * @return string WebVTT text, or '' when there are no chapters.
	 */
	public static function generate_vtt( array $chapters, float $duration ): string {
		$chapters = array_values(
			array_filter(
				$chapters,
				static function ( $chapter ) {
					return is_array( $chapter ) && isset( $chapter['start'] );
				}
			)
		);
		if ( empty( $chapters ) ) {
			return '';
		}

		$out = "WEBVTT\n\n";

		$count = count( $chapters );
		foreach ( $chapters as $index => $chapter ) {
			$start = (float) $chapter['start'];
			if ( $index < $count - 1 ) {
				$end = (float) $chapters[ $index + 1 ]['start'];
			} elseif ( $duration > $start ) {
				$end = $duration;
			} else {
				$end = $start + self::UNKNOWN_DURATION_TAIL;
			}
			if ( $end <= $start ) {
				$end = $start + 1;
			}

			$title = isset( $chapter['title'] ) ? (string) $chapter['title'] : '';
			// A cue payload must not contain a blank line or the "-->" arrow.
			$title = str_replace( '-->', '->', $title );
			$title = trim( (string) preg_replace( '/\s+/u', ' ', $title ) );

			$out .= ( $index + 1 ) . "\n";
			$out .= self::vtt_timestamp( $start ) . ' --> ' . self::vtt_timestamp( $end ) . "\n";
			$out .= $title . "\n\n";
		}

		return $out;
	}

	/**
	 * Regenerate and store the chapters track of an attachment from its
	 * description (post_content).
	 *
	 * @param int $id Attachment ID.
	 * @return void
	 */
	public static function update_for_attachment( int $id ): void {
		$post = get_post( $id );
		if ( ! $post || 'attachment' !== $post->post_type ) {
			return;
		}

		$duration = (float) get_post_meta( $id, '_vbfc_duration', true );
		if ( $duration < 0 ) {
			$duration = 0;
		}

		$chapters = self::parse( (string) $post->post_content, $duration );
		$vtt      = empty( $chapters ) ? '' : self::generate_vtt( $chapters, $duration );

		/**
		 * Filters the chapters WebVTT stored for an attachment.
		 *
		 * @param string $vtt      Generated WebVTT ('' = no chapters).
		 * @param int    $id       Attachment ID.
		 * @param array  $chapters Parsed chapters.
		 */
		$vtt = (string) apply_filters( 'vbfc_chapters_vtt', $vtt, $id, $chapters );

		update_post_meta( $id, '_vbfc_chapters_vtt', wp_slash( $vtt ) );
	}
}

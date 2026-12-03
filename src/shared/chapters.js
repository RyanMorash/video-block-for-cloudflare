/**
 * Chapters from the video description (JS twin of PHP `Chapters`).
 *
 * A chapter is a description line starting with a timestamp:
 *
 *     00:00 Intro
 *     1:05 - Setting up
 *     1:02:03 — Wrap up
 *
 * Valid chapter lists start at 0:00, contain at least two chapters and are
 * strictly ascending. The parse rules match PHP `Chapters::parse()` so the
 * editor preview and the served WebVTT agree.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later).
 */

import { __, sprintf } from '@wordpress/i18n';

/**
 * Canonical "timestamp first" chapter line (what formatChapterLine() writes).
 * Parsing is more lenient: see CHAPTER_TIME_REGEX / parseChapterLine().
 *
 * @type {RegExp}
 */
export const CHAPTER_LINE_REGEX =
	/^\s*(?:(\d{1,2}):)?(\d{1,2}):(\d{2})\s*[-–—:]?\s*(.+)$/;

/**
 * Minimum number of chapters for a valid list.
 *
 * @type {number}
 */
export const MIN_CHAPTERS = 2;

/**
 * Timestamp anywhere on a line, optionally wrapped in parentheses. Mirrors
 * PHP `Chapters::TIME_REGEX` (VideoPress `extractSingleChapter`).
 *
 * @type {RegExp}
 */
export const CHAPTER_TIME_REGEX = /(\(?(\d{1,2}:\d{2}:\d{2}|\d{1,2}:\d{2})\)?)/;

/**
 * Strip separators people put between a timestamp and its title, on both
 * ends ("00:00 - Intro", "Intro – 00:00", "00:00: Intro"). Mirrors PHP
 * `Chapters::normalize_title()`.
 *
 * @param {string} raw Raw title.
 * @return {string} Clean title.
 */
function normalizeLineTitle( raw ) {
	let title = String( raw || '' )
		.replace( /<[^>]*>/g, '' )
		.trim();
	for ( let i = 0; i < 5; i++ ) {
		const stripped = title
			.replace( /^[-–—:|]+\s*|\s*[-–—:|]+$/g, '' )
			.trim();
		if ( stripped === title ) {
			break;
		}
		title = stripped;
	}
	return title.replace( /\s+/g, ' ' ).trim();
}

/**
 * Parse one description line into a chapter. The timestamp may sit anywhere
 * on the line ("00:00 Intro", "Intro - 00:00", "(0:00) Intro"); the title is
 * whichever side of the timestamp holds most of the text. Same rules as PHP
 * `Chapters::extract_line()` so the editor hints agree with what is served.
 *
 * @param {string} line Line of text.
 * @return {{start:number,title:string}|null} Chapter or null.
 */
export function parseChapterLine( line ) {
	const text = String( line || '' );
	const match = CHAPTER_TIME_REGEX.exec( text );
	if ( ! match ) {
		return null;
	}
	const block = match[ 1 ];
	const blockIndex = match.index;
	const parts = match[ 2 ].split( ':' ).map( ( n ) => parseInt( n, 10 ) );
	if ( parts.length === 2 ) {
		parts.unshift( 0 );
	}
	const [ hours, minutes, seconds ] = parts;
	if ( seconds > 59 || ( hours > 0 && minutes > 59 ) ) {
		return null;
	}
	const remaining = text.length - block.length;
	const rawTitle =
		blockIndex < remaining / 2
			? text.slice( blockIndex + block.length )
			: text.slice( 0, blockIndex );
	const title = normalizeLineTitle( rawTitle );
	if ( ! title ) {
		return null;
	}
	return { start: hours * 3600 + minutes * 60 + seconds, title };
}

/**
 * All chapter-looking lines in document order (no validation).
 *
 * @param {string} description Description.
 * @return {Array<{start: number, title: string, line: number}>} Rows with their line index.
 */
export function extractChapterRows( description ) {
	if ( ! description ) {
		return [];
	}
	const rows = [];
	String( description )
		.replace( /\r\n?/g, '\n' )
		.split( '\n' )
		.forEach( ( text, line ) => {
			const chapter = parseChapterLine( text );
			if ( chapter ) {
				rows.push( { ...chapter, line } );
			}
		} );
	return rows;
}

/**
 * Validate chapters found in a description.
 *
 * @param {string} description Description.
 * @param {number} [duration]  Video duration in seconds (optional).
 * @return {{valid: boolean, errors: string[], issues: Array<{code: string, message: string, rowIndex?: number}>, chapters: Array<{start: number, title: string}>}} Result.
 */
export function validateChapters( description, duration = 0 ) {
	const rows = extractChapterRows( description );
	const issues = [];

	if ( rows.length === 0 ) {
		issues.push( {
			code: 'no-chapters',
			message: __(
				'No chapters found. Add lines such as “00:00 Intro” to the description.',
				'video-block-for-cloudflare'
			),
		} );
	} else {
		if ( rows[ 0 ].start !== 0 ) {
			issues.push( {
				code: 'first-not-zero',
				rowIndex: 0,
				message: __(
					'The first chapter must start at 00:00.',
					'video-block-for-cloudflare'
				),
			} );
		}
		if ( rows.length < MIN_CHAPTERS ) {
			issues.push( {
				code: 'too-few-chapters',
				message: sprintf(
					/* translators: %d: minimum number of chapters. */
					__(
						'At least %d chapters are required.',
						'video-block-for-cloudflare'
					),
					MIN_CHAPTERS
				),
			} );
		}
		for ( let i = 1; i < rows.length; i++ ) {
			if ( rows[ i ].start <= rows[ i - 1 ].start ) {
				issues.push( {
					code: 'not-ascending',
					rowIndex: i,
					message: sprintf(
						/* translators: %s: chapter timestamp. */
						__(
							'Chapter at %s must start after the previous chapter.',
							'video-block-for-cloudflare'
						),
						formatTimestamp( rows[ i ].start )
					),
				} );
			}
		}
		const max = Number( duration ) || 0;
		if ( max > 0 ) {
			rows.forEach( ( row, rowIndex ) => {
				if ( row.start >= max ) {
					issues.push( {
						code: 'exceeds-duration',
						rowIndex,
						message: sprintf(
							/* translators: %s: chapter timestamp. */
							__(
								'Chapter at %s starts after the video ends.',
								'video-block-for-cloudflare'
							),
							formatTimestamp( row.start )
						),
					} );
				}
			} );
		}
	}

	const valid = issues.length === 0;
	return {
		valid,
		errors: issues.map( ( issue ) => issue.message ),
		issues,
		chapters: valid
			? rows.map( ( { start, title } ) => ( { start, title } ) )
			: [],
	};
}

/**
 * Parse chapters from a description.
 *
 * @param {string} description Description.
 * @return {Array<{start: number, title: string}>} Chapters, or [] when invalid.
 */
export function parseChapters( description ) {
	const rows = extractChapterRows( description );
	if ( rows.length < MIN_CHAPTERS || rows[ 0 ].start !== 0 ) {
		return [];
	}
	for ( let i = 1; i < rows.length; i++ ) {
		if ( rows[ i ].start <= rows[ i - 1 ].start ) {
			return [];
		}
	}
	return rows.map( ( { start, title } ) => ( { start, title } ) );
}

/**
 * Format seconds as a chapter timestamp: `MM:SS`, or `H:MM:SS` from one hour.
 *
 * @param {number} seconds Seconds.
 * @return {string} Timestamp.
 */
export function formatTimestamp( seconds ) {
	const safe = Math.max( 0, Math.floor( Number( seconds ) || 0 ) );
	const h = Math.floor( safe / 3600 );
	const m = Math.floor( ( safe % 3600 ) / 60 );
	const s = safe % 60;
	const pad = ( n ) => String( n ).padStart( 2, '0' );
	return h > 0
		? `${ h }:${ pad( m ) }:${ pad( s ) }`
		: `${ pad( m ) }:${ pad( s ) }`;
}

/**
 * Parse a user-typed timestamp (`SS`, `MM:SS` or `H:MM:SS`) to seconds.
 *
 * @param {string} value Timestamp.
 * @return {number|null} Seconds or null when invalid.
 */
export function parseTimestamp( value ) {
	const text = String( value ?? '' ).trim();
	if ( ! /^\d+(?::\d{1,2}){0,2}(?:\.\d+)?$/.test( text ) ) {
		return null;
	}
	const parts = text.split( ':' ).map( Number );
	if ( parts.some( ( n ) => Number.isNaN( n ) ) ) {
		return null;
	}
	return parts.reduce( ( total, part ) => total * 60 + part, 0 );
}

/**
 * WebVTT cue time `HH:MM:SS.mmm`.
 *
 * @param {number} seconds Seconds.
 * @return {string} Cue time.
 */
function vttTime( seconds ) {
	const totalMs = Math.max(
		0,
		Math.round( ( Number( seconds ) || 0 ) * 1000 )
	);
	const h = Math.floor( totalMs / 3600000 );
	const m = Math.floor( ( totalMs % 3600000 ) / 60000 );
	const s = Math.floor( ( totalMs % 60000 ) / 1000 );
	const ms = totalMs % 1000;
	const pad = ( n, l = 2 ) => String( n ).padStart( l, '0' );
	return `${ pad( h ) }:${ pad( m ) }:${ pad( s ) }.${ pad( ms, 3 ) }`;
}

/**
 * Generate a chapters WebVTT file (same format as PHP).
 *
 * @param {Array<{start: number, title: string}>} chapters   Chapters.
 * @param {number}                                [duration] Duration in seconds; the last cue ends there
 *                                                           (or one hour after its start when unknown).
 * @return {string} WebVTT text, or '' when there are no chapters.
 */
export function generateChaptersVtt( chapters, duration = 0 ) {
	if ( ! Array.isArray( chapters ) || chapters.length === 0 ) {
		return '';
	}
	const total = Number( duration ) || 0;
	let vtt = 'WEBVTT\n';
	chapters.forEach( ( chapter, index ) => {
		const start = Number( chapter.start ) || 0;
		const next = chapters[ index + 1 ];
		let end;
		if ( next ) {
			end = Number( next.start ) || 0;
		} else if ( total > start ) {
			end = total;
		} else {
			end = start + 3600;
		}
		const title = String( chapter.title || '' )
			.replace( /\r?\n/g, ' ' )
			.replace( /-->/g, '→' )
			.trim();
		vtt += `\n${ index + 1 }\n${ vttTime( start ) } --> ${ vttTime(
			end
		) }\n${ title }\n`;
	} );
	return vtt;
}

/**
 * Normalise a chapter title so serialization round-trips.
 *
 * @param {string} raw Title.
 * @return {string} Title.
 */
function normalizeTitle( raw ) {
	let title = String( raw || '' )
		.replace( /\s+/g, ' ' )
		.trim();
	for (;;) {
		const stripped = title.replace( /^[-–—:]\s*/, '' ).trim();
		if ( stripped === title ) {
			return title;
		}
		title = stripped;
	}
}

/**
 * Render a chapter row as a description line.
 *
 * @param {{start: number, title: string}} row Row.
 * @return {string} Line.
 */
export function formatChapterLine( row ) {
	const title = normalizeTitle( row.title );
	const stamp = formatTimestamp( row.start );
	return title ? `${ stamp } ${ title }` : stamp;
}

/**
 * Rewrite the chapter lines of a description to match `rows`, preserving
 * every non-chapter line (port of VideoPress `serializeDescription`).
 *
 * - Same number of rows as chapter lines: replaced in place.
 * - Count changed: chapter lines removed and the new block inserted where the
 *   first one was.
 * - No chapter lines yet: the block is appended after a blank line.
 *
 * @param {string}                                description Description.
 * @param {Array<{start: number, title: string}>} rows        Rows in order.
 * @return {string} New description.
 */
export function serializeChapters( description, rows ) {
	const text = String( description || '' ).replace( /\r\n?/g, '\n' );
	const list = Array.isArray( rows ) ? rows : [];
	const lines = text === '' ? [] : text.split( '\n' );
	const isChapter = lines.map(
		( line ) => parseChapterLine( line ) !== null
	);
	const count = isChapter.filter( Boolean ).length;

	if ( count === list.length && count > 0 ) {
		let i = 0;
		return lines
			.map( ( line, index ) =>
				isChapter[ index ] ? formatChapterLine( list[ i++ ] ) : line
			)
			.join( '\n' );
	}

	const block = list.map( formatChapterLine );

	if ( count === 0 ) {
		if ( ! block.length ) {
			return text;
		}
		if ( text === '' ) {
			return block.join( '\n' );
		}
		let separator = '\n\n';
		if ( text.endsWith( '\n\n' ) ) {
			separator = '';
		} else if ( text.endsWith( '\n' ) ) {
			separator = '\n';
		}
		return text + separator + block.join( '\n' );
	}

	const out = [];
	let insertAt = -1;
	lines.forEach( ( line, index ) => {
		if ( isChapter[ index ] ) {
			if ( insertAt === -1 ) {
				insertAt = out.length;
			}
		} else {
			out.push( line );
		}
	} );
	out.splice( insertAt, 0, ...block );
	return out.join( '\n' );
}

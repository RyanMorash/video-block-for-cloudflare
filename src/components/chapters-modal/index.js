/**
 * ChaptersModal: edit video chapters as rows (time + title). Chapters are
 * stored as `MM:SS Title` lines in the video description, the same convention
 * VideoPress uses; everything else in the description is preserved.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later) — chapter
 * manager modal and chapter validation rules.
 */
import { Button, Modal, Notice, TextControl } from '@wordpress/components';
import { useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { arrowDown, arrowUp, plus, trash } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import { formatTimestamp, validateChapters } from '../../shared/chapters';

import './editor.scss';

// Same pattern as the shared/PHP parser: `[H:]MM:SS[ -–—:] Title`.
const CHAPTER_LINE = /^\s*(?:(\d{1,2}):)?(\d{1,2}):(\d{2})\s*[-–—:]?\s*(.+)$/;

let rowKey = 0;
const nextKey = () => {
	rowKey += 1;
	return `chapter-${ rowKey }`;
};

/**
 * Parse a "[H:]MM:SS" string into seconds.
 *
 * @param {string} value Time string.
 * @return {number|null} Seconds or null when invalid.
 */
export function parseTimeString( value ) {
	const match = String( value || '' )
		.trim()
		.match( /^(?:(\d{1,2}):)?(\d{1,2}):(\d{2})$/ );
	if ( ! match ) {
		return null;
	}
	const [ , h, m, s ] = match;
	const seconds = Number( s );
	const minutes = Number( m );
	if ( seconds > 59 || ( h !== undefined && minutes > 59 ) ) {
		return null;
	}
	return ( Number( h ) || 0 ) * 3600 + minutes * 60 + seconds;
}

/**
 * Format seconds as a chapter timestamp.
 *
 * @param {number} seconds  Seconds.
 * @param {number} duration Video duration (adds hours when ≥ 1h).
 * @return {string} Timestamp.
 */
function formatTime( seconds, duration = 0 ) {
	if ( typeof formatTimestamp === 'function' ) {
		const formatted = formatTimestamp( seconds );
		if ( formatted ) {
			// Ensure at least MM:SS (e.g. "0:05" → "00:05") for stable parsing.
			return /^\d:\d{2}$/.test( formatted )
				? `0${ formatted }`
				: formatted;
		}
	}
	const total = Math.max( 0, Math.floor( seconds ) );
	const h = Math.floor( total / 3600 );
	const m = Math.floor( ( total % 3600 ) / 60 );
	const s = total % 60;
	const mmss = `${ String( m ).padStart( 2, '0' ) }:${ String( s ).padStart( 2, '0' ) }`;
	return h || duration >= 3600 ? `${ h }:${ mmss }` : mmss;
}

/**
 * Split a description into chapter rows and the remaining text.
 *
 * @param {string} description Description.
 * @return {{rows: Array, text: string}} Parsed.
 */
export function splitDescription( description ) {
	const rows = [];
	const textLines = [];
	String( description || '' )
		.split( /\r?\n/ )
		.forEach( ( line ) => {
			const match = line.match( CHAPTER_LINE );
			if ( match ) {
				const [ , h, m, s, title ] = match;
				rows.push( {
					key: nextKey(),
					time:
						h !== undefined
							? `${ h }:${ m.padStart( 2, '0' ) }:${ s }`
							: `${ m.padStart( 2, '0' ) }:${ s }`,
					title: title.trim(),
				} );
			} else {
				textLines.push( line );
			}
		} );
	return { rows, text: textLines.join( '\n' ).trim() };
}

/**
 * Join description text and chapter rows.
 *
 * @param {string} text Text.
 * @param {Array}  rows Rows.
 * @return {string} Description.
 */
export function joinDescription( text, rows ) {
	const lines = rows
		.filter( ( row ) => row.time.trim() || row.title.trim() )
		.map( ( row ) => `${ row.time.trim() } ${ row.title.trim() }`.trim() );
	return [ text.trim(), lines.join( '\n' ) ].filter( Boolean ).join( '\n\n' );
}

/**
 * Local validation, used in addition to the shared validator to point at
 * specific rows.
 *
 * @param {Array}  rows     Rows.
 * @param {number} duration Duration (seconds).
 * @return {Object} Map of row key => error message.
 */
function rowErrors( rows, duration ) {
	const errors = {};
	let previous = -1;
	rows.forEach( ( row, index ) => {
		const seconds = parseTimeString( row.time );
		if ( seconds === null ) {
			errors[ row.key ] = __(
				'Use the format MM:SS or H:MM:SS.',
				'video-block-for-cloudflare'
			);
			return;
		}
		if ( index === 0 && seconds !== 0 ) {
			errors[ row.key ] = __(
				'The first chapter must start at 00:00.',
				'video-block-for-cloudflare'
			);
		} else if ( seconds <= previous ) {
			errors[ row.key ] = __(
				'Each chapter must start after the previous one.',
				'video-block-for-cloudflare'
			);
		} else if ( duration > 0 && seconds >= duration ) {
			errors[ row.key ] = __(
				'This chapter starts after the end of the video.',
				'video-block-for-cloudflare'
			);
		} else if ( ! row.title.trim() ) {
			errors[ row.key ] = __(
				'Every chapter needs a title.',
				'video-block-for-cloudflare'
			);
		}
		previous = seconds;
	} );
	return errors;
}

/**
 * ChaptersModal.
 *
 * @param {Object}   props             Props.
 * @param {string}   props.description Current description.
 * @param {number}   props.duration    Video duration (seconds).
 * @param {Function} props.onSave      Called with the new description.
 * @param {Function} props.onClose     Close handler.
 * @param {number}   props.currentTime Optional current playback position used for "Add chapter".
 * @return {Element} Modal.
 */
export default function ChaptersModal( {
	description = '',
	duration = 0,
	onSave,
	onClose,
	currentTime,
} ) {
	const initial = useMemo(
		() => splitDescription( description ),
		[ description ]
	);
	const [ rows, setRows ] = useState( () =>
		initial.rows.length
			? initial.rows
			: [ { key: nextKey(), time: '00:00', title: '' } ]
	);
	const text = initial.text;

	const errors = rowErrors( rows, duration );
	const nonEmptyRows = rows.filter(
		( row ) => row.time.trim() || row.title.trim()
	);
	const nextDescription = joinDescription( text, rows );

	const shared = useMemo( () => {
		if ( ! nextDescription || typeof validateChapters !== 'function' ) {
			return { valid: true, errors: [] };
		}
		const result = validateChapters( nextDescription, duration ) || {};
		return {
			valid: result.valid !== false,
			errors: Array.isArray( result.errors ) ? result.errors : [],
		};
	}, [ nextDescription, duration ] );

	const hasRowErrors = Object.keys( errors ).length > 0;
	const isValid = ! nonEmptyRows.length || ( ! hasRowErrors && shared.valid );

	const updateRow = ( key, patch ) =>
		setRows( ( current ) =>
			current.map( ( row ) =>
				row.key === key ? { ...row, ...patch } : row
			)
		);

	const moveRow = ( index, delta ) =>
		setRows( ( current ) => {
			const next = [ ...current ];
			const target = index + delta;
			if ( target < 0 || target >= next.length ) {
				return current;
			}
			[ next[ index ], next[ target ] ] = [
				next[ target ],
				next[ index ],
			];
			return next;
		} );

	const addRow = () =>
		setRows( ( current ) => {
			const last = current[ current.length - 1 ];
			const lastSeconds = last ? parseTimeString( last.time ) : null;
			let seconds = 0;
			if (
				typeof currentTime === 'number' &&
				currentTime > ( lastSeconds ?? -1 )
			) {
				seconds = Math.floor( currentTime );
			} else if ( lastSeconds !== null ) {
				seconds = lastSeconds + 10;
			}
			if ( duration > 0 && seconds >= duration ) {
				seconds = Math.max( 0, Math.floor( duration ) - 1 );
			}
			return [
				...current,
				{
					key: nextKey(),
					time: current.length
						? formatTime( seconds, duration )
						: '00:00',
					title: '',
				},
			];
		} );

	const sortRows = () =>
		setRows( ( current ) =>
			[ ...current ].sort(
				( a, b ) =>
					( parseTimeString( a.time ) ?? Infinity ) -
					( parseTimeString( b.time ) ?? Infinity )
			)
		);

	const save = () => {
		onSave?.( nextDescription );
		onClose?.();
	};

	return (
		<Modal
			title={ __( 'Chapters', 'video-block-for-cloudflare' ) }
			onRequestClose={ onClose }
			className="vbfc-chapters-modal"
			size="medium"
		>
			<p className="vbfc-chapters-modal__intro">
				{ __(
					'Chapters split the video into sections viewers can jump to. The first chapter must start at 00:00, chapters must be in order and there must be at least two.',
					'video-block-for-cloudflare'
				) }
			</p>

			<ol className="vbfc-chapters-modal__rows">
				{ rows.map( ( row, index ) => (
					<li
						key={ row.key }
						className={ `vbfc-chapters-modal__row${ errors[ row.key ] ? ' has-error' : '' }` }
					>
						<div className="vbfc-chapters-modal__fields">
							<TextControl
								className="vbfc-chapters-modal__time"
								label={ __(
									'Start',
									'video-block-for-cloudflare'
								) }
								hideLabelFromVision={ index > 0 }
								value={ row.time }
								placeholder="00:00"
								onChange={ ( time ) =>
									updateRow( row.key, { time } )
								}
								__nextHasNoMarginBottom
								__next40pxDefaultSize
							/>
							<TextControl
								className="vbfc-chapters-modal__title"
								label={ __(
									'Title',
									'video-block-for-cloudflare'
								) }
								hideLabelFromVision={ index > 0 }
								value={ row.title }
								placeholder={ sprintf(
									/* translators: %d: chapter number */
									__(
										'Chapter %d',
										'video-block-for-cloudflare'
									),
									index + 1
								) }
								onChange={ ( title ) =>
									updateRow( row.key, { title } )
								}
								__nextHasNoMarginBottom
								__next40pxDefaultSize
							/>
							<div className="vbfc-chapters-modal__row-actions">
								<Button
									icon={ arrowUp }
									size="small"
									label={ __(
										'Move up',
										'video-block-for-cloudflare'
									) }
									disabled={ index === 0 }
									onClick={ () => moveRow( index, -1 ) }
								/>
								<Button
									icon={ arrowDown }
									size="small"
									label={ __(
										'Move down',
										'video-block-for-cloudflare'
									) }
									disabled={ index === rows.length - 1 }
									onClick={ () => moveRow( index, 1 ) }
								/>
								<Button
									icon={ trash }
									size="small"
									isDestructive
									label={ __(
										'Remove chapter',
										'video-block-for-cloudflare'
									) }
									onClick={ () =>
										setRows( ( current ) =>
											current.filter(
												( item ) => item.key !== row.key
											)
										)
									}
								/>
							</div>
						</div>
						{ errors[ row.key ] && (
							<p className="vbfc-chapters-modal__error">
								{ errors[ row.key ] }
							</p>
						) }
					</li>
				) ) }
			</ol>

			<div className="vbfc-chapters-modal__toolbar">
				<Button variant="secondary" icon={ plus } onClick={ addRow }>
					{ __( 'Add chapter', 'video-block-for-cloudflare' ) }
				</Button>
				<Button
					variant="tertiary"
					onClick={ sortRows }
					disabled={ rows.length < 2 }
				>
					{ __( 'Sort by time', 'video-block-for-cloudflare' ) }
				</Button>
				{ rows.length > 0 && (
					<Button
						variant="tertiary"
						isDestructive
						onClick={ () => setRows( [] ) }
					>
						{ __(
							'Remove all chapters',
							'video-block-for-cloudflare'
						) }
					</Button>
				) }
			</div>

			{ ! isValid && (
				<Notice status="warning" isDismissible={ false }>
					<p>
						{ __(
							'These chapters are incomplete and will not be shown to viewers until they are fixed.',
							'video-block-for-cloudflare'
						) }
					</p>
					{ shared.errors.length > 0 && (
						<ul>
							{ shared.errors.map( ( message ) => (
								<li key={ message }>{ message }</li>
							) ) }
						</ul>
					) }
				</Notice>
			) }

			<div className="vbfc-chapters-modal__footer">
				<Button variant="tertiary" onClick={ onClose }>
					{ __( 'Cancel', 'video-block-for-cloudflare' ) }
				</Button>
				<Button
					variant="primary"
					onClick={ save }
					__next40pxDefaultSize
				>
					{ __( 'Save chapters', 'video-block-for-cloudflare' ) }
				</Button>
			</div>
		</Modal>
	);
}

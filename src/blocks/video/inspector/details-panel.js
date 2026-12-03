/**
 * Details panel: title, description (with chapters hint/validation), info.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later) — DetailsPanel,
 * ChaptersLearnMoreHelper and IncompleteChaptersNotice.
 */
import {
	Button,
	ExternalLink,
	Notice,
	PanelBody,
	TextControl,
	TextareaControl,
} from '@wordpress/components';
import { useCopyToClipboard } from '@wordpress/compose';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { parseChapters, validateChapters } from '../../../shared/chapters';
import { formatDuration } from '../../../shared/format';
import { getDashboardVideoUrl } from '../utils';

const MIN_ROWS = 4;
const MAX_ROWS = 12;
const CHARS_PER_LINE = 31;
const TIMESTAMP_LINE = /^\s*(?:\d{1,2}:)?\d{1,2}:\d{2}\b/m;

/**
 * Number of textarea rows for a description (grows with content).
 *
 * @param {string} text Text.
 * @return {number} Rows.
 */
function rowsFor( text ) {
	const lines = String( text || '' )
		.split( '\n' )
		.reduce(
			( total, line ) =>
				total +
				Math.max( 1, Math.ceil( line.length / CHARS_PER_LINE ) ),
			0
		);
	return Math.max( MIN_ROWS, Math.min( MAX_ROWS, lines ) );
}

/**
 * Copy button for the UID.
 *
 * @param {Object} props      Props.
 * @param {string} props.text Text to copy.
 * @return {Element} Button.
 */
function CopyButton( { text } ) {
	const [ copied, setCopied ] = useState( false );
	const ref = useCopyToClipboard( text, () => {
		setCopied( true );
		setTimeout( () => setCopied( false ), 2000 );
	} );
	return (
		<Button variant="link" ref={ ref }>
			{ copied
				? __( 'Copied!', 'video-block-for-cloudflare' )
				: __( 'Copy', 'video-block-for-cloudflare' ) }
		</Button>
	);
}

/**
 * DetailsPanel.
 *
 * @param {Object}   props                Props.
 * @param {Object}   props.attributes     Attributes.
 * @param {Function} props.setAttributes  Setter.
 * @param {Object}   props.video          Video object.
 * @param {boolean}  props.isLoading      Loading video data.
 * @param {*}        props.loadError      Error loading the video.
 * @param {Function} props.onOpenChapters Open the chapters modal.
 * @return {Element} Panel.
 */
export default function DetailsPanel( {
	attributes,
	setAttributes,
	video,
	isLoading,
	loadError,
	onOpenChapters,
} ) {
	const { title, description, uid, id, duration } = attributes;
	const disabled = isLoading || ! id;
	const hasTimestamps = TIMESTAMP_LINE.test( description || '' );

	let chapterState = null;
	if ( hasTimestamps ) {
		const result =
			typeof validateChapters === 'function'
				? validateChapters( description || '', duration )
				: null;
		if ( result && result.valid === false ) {
			chapterState = {
				valid: false,
				errors: Array.isArray( result.errors ) ? result.errors : [],
			};
		} else {
			const parsed =
				typeof parseChapters === 'function'
					? parseChapters( description || '' )
					: [];
			chapterState = {
				valid: true,
				count: Array.isArray( parsed ) ? parsed.length : 0,
			};
		}
	}

	const placeholder = video?.title
		? video.title
		: __( 'Video title', 'video-block-for-cloudflare' );

	return (
		<PanelBody
			title={ __( 'Details', 'video-block-for-cloudflare' ) }
			className="vbfc-details-panel"
		>
			{ loadError && (
				<Notice
					status="warning"
					isDismissible={ false }
					className="vbfc-details-panel__notice"
				>
					{ __(
						'The video details could not be loaded from the server. Changes may not be saved to Cloudflare Stream.',
						'video-block-for-cloudflare'
					) }
				</Notice>
			) }

			<TextControl
				label={ __( 'Title', 'video-block-for-cloudflare' ) }
				value={ title || '' }
				placeholder={ placeholder }
				onChange={ ( value ) => setAttributes( { title: value } ) }
				disabled={ disabled }
				__nextHasNoMarginBottom
				__next40pxDefaultSize
			/>

			<TextareaControl
				label={ __( 'Description', 'video-block-for-cloudflare' ) }
				value={ description || '' }
				rows={ rowsFor( description ) }
				onChange={ ( value ) =>
					setAttributes( { description: value } )
				}
				disabled={ disabled }
				help={ __(
					'Add chapters by listing timestamps with titles on their own lines, starting at 00:00 — for example "00:00 Intro".',
					'video-block-for-cloudflare'
				) }
				__nextHasNoMarginBottom
			/>

			{ chapterState && ! chapterState.valid && (
				<Notice
					status="warning"
					isDismissible={ false }
					className="vbfc-details-panel__notice"
				>
					<p>
						{ __(
							'It seems there are some chapters, but they are incomplete. Check the rules and try again.',
							'video-block-for-cloudflare'
						) }
					</p>
					{ chapterState.errors.length > 0 && (
						<ul>
							{ chapterState.errors.map( ( message ) => (
								<li key={ message }>{ message }</li>
							) ) }
						</ul>
					) }
				</Notice>
			) }
			{ chapterState && chapterState.valid && chapterState.count > 0 && (
				<p className="vbfc-details-panel__chapters-ok">
					{ sprintf(
						/* translators: %d: number of chapters */
						__(
							'%d chapters detected. They are published when you save the post.',
							'video-block-for-cloudflare'
						),
						chapterState.count
					) }
				</p>
			) }

			{ onOpenChapters && (
				<Button
					variant="secondary"
					onClick={ onOpenChapters }
					disabled={ disabled }
				>
					{ __( 'Edit chapters', 'video-block-for-cloudflare' ) }
				</Button>
			) }

			{ uid && (
				<dl className="vbfc-details-panel__info">
					{ duration > 0 && (
						<>
							<dt>
								{ __(
									'Duration',
									'video-block-for-cloudflare'
								) }
							</dt>
							<dd>{ formatDuration( duration ) }</dd>
						</>
					) }
					<dt>
						{ __( 'Stream UID', 'video-block-for-cloudflare' ) }
					</dt>
					<dd>
						<code>{ uid }</code> <CopyButton text={ uid } />
					</dd>
				</dl>
			) }

			{ id && (
				<ExternalLink href={ getDashboardVideoUrl( id ) }>
					{ __(
						'Edit in Cloudflare Stream library',
						'video-block-for-cloudflare'
					) }
				</ExternalLink>
			) }
		</PanelBody>
	);
}

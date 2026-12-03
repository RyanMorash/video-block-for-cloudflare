/**
 * Cards used by the video details screen.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later).
 */

/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Button,
	Card,
	CardBody,
	CardHeader,
	ExternalLink,
	FormTokenField,
	Modal,
	Notice,
	TextControl,
	TextareaControl,
	ToggleControl,
	Flex,
} from '@wordpress/components';
import { useState, useMemo, useEffect } from '@wordpress/element';
import { dateI18n, getSettings as getDateSettings } from '@wordpress/date';

/**
 * Internal dependencies
 */
import {
	PosterPicker,
	ChaptersModal,
	PrivacySelect,
	RatingSelect,
} from '../../../components';
import {
	parseChapters,
	validateChapters,
	formatTimestamp,
} from '../../../shared/chapters';
import { formatDuration, formatBytes } from '../../../shared/format';
import { getPlaybackToken } from '../../../shared/api';
import { thumbnailUrl, watchUrl as buildWatchUrl } from '../../../shared/url';
import CopyButton from '../../components/copy-button';
import StatusBadge from '../../components/status-badge';
import { openMediaFrame } from '../../utils';
import { useAdminConfig } from '../../config';

/* ------------------------------------------------------------------------ */
/* Details: title, description, chapters                                     */
/* ------------------------------------------------------------------------ */

function ChaptersSummary( { description, duration, onEdit } ) {
	const result = useMemo( () => {
		const validation = validateChapters( description || '' );
		const chapters = validation.valid
			? parseChapters( description || '' )
			: [];
		return { validation, chapters };
	}, [ description ] );
	const [ showHelp, setShowHelp ] = useState( false );
	const hasTimestamps = /(^|\n)\s*(\d{1,2}:)?\d{1,2}:\d{2}\s/.test(
		description || ''
	);

	return (
		<div className="vbfc-chapters-summary">
			{ result.chapters.length > 0 && (
				<p className="vbfc-chapters-summary__ok">
					{ sprintf(
						/* translators: %d: number of chapters */
						_n(
							'%d chapter detected. Viewers can jump between chapters in the player.',
							'%d chapters detected. Viewers can jump between chapters in the player.',
							result.chapters.length,
							'video-block-for-cloudflare'
						),
						result.chapters.length
					) }
				</p>
			) }
			{ result.chapters.length > 0 && (
				<ol className="vbfc-chapters-summary__list">
					{ result.chapters.map( ( chapter ) => (
						<li key={ chapter.start }>
							<code>{ formatTimestamp( chapter.start ) }</code>{ ' ' }
							{ chapter.title }
						</li>
					) ) }
				</ol>
			) }
			{ hasTimestamps &&
				! result.validation.valid &&
				result.validation.errors?.length > 0 && (
					<Notice status="warning" isDismissible={ false }>
						<p>
							{ __(
								'Chapters could not be created:',
								'video-block-for-cloudflare'
							) }
						</p>
						<ul>
							{ result.validation.errors.map( ( message, i ) => (
								<li key={ i }>{ message }</li>
							) ) }
						</ul>
					</Notice>
				) }
			<Flex justify="flex-start" gap={ 2 }>
				<Button
					variant="secondary"
					size="compact"
					onClick={ onEdit }
					disabled={ ! ( duration > 0 ) }
				>
					{ result.chapters.length
						? __( 'Edit chapters', 'video-block-for-cloudflare' )
						: __( 'Add chapters', 'video-block-for-cloudflare' ) }
				</Button>
				<Button variant="link" onClick={ () => setShowHelp( true ) }>
					{ __(
						'Learn how chapters work',
						'video-block-for-cloudflare'
					) }
				</Button>
			</Flex>
			{ showHelp && (
				<Modal
					title={ __(
						'Video chapters',
						'video-block-for-cloudflare'
					) }
					onRequestClose={ () => setShowHelp( false ) }
					size="medium"
				>
					<p>
						{ __(
							'Chapters split your video into sections. Add one line per chapter to the description, starting with a timestamp:',
							'video-block-for-cloudflare'
						) }
					</p>
					<pre className="vbfc-code-block">
						{
							'00:00 Intro\n01:15 Getting started\n04:30 Advanced tips'
						}
					</pre>
					<ul>
						<li>
							{ __(
								'The first chapter must start at 00:00.',
								'video-block-for-cloudflare'
							) }
						</li>
						<li>
							{ __(
								'At least two chapters are required, in ascending order.',
								'video-block-for-cloudflare'
							) }
						</li>
						<li>
							{ __(
								'Use MM:SS or H:MM:SS timestamps.',
								'video-block-for-cloudflare'
							) }
						</li>
					</ul>
				</Modal>
			) }
		</div>
	);
}

export function DetailsCard( { values, setField, video } ) {
	const [ editingChapters, setEditingChapters ] = useState( false );
	return (
		<Card className="vbfc-details-card">
			<CardHeader>
				<h2>{ __( 'Details', 'video-block-for-cloudflare' ) }</h2>
			</CardHeader>
			<CardBody>
				<TextControl
					label={ __( 'Title', 'video-block-for-cloudflare' ) }
					value={ values.title }
					onChange={ ( value ) => setField( 'title', value ) }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
				<TextareaControl
					label={ __( 'Description', 'video-block-for-cloudflare' ) }
					value={ values.description }
					onChange={ ( value ) => setField( 'description', value ) }
					rows={ 8 }
					help={ __(
						'Add timestamped lines (e.g. “00:00 Intro”) to create chapters.',
						'video-block-for-cloudflare'
					) }
					__nextHasNoMarginBottom
				/>
				<ChaptersSummary
					description={ values.description }
					duration={ video.duration }
					onEdit={ () => setEditingChapters( true ) }
				/>
				{ editingChapters && (
					<ChaptersModal
						description={ values.description }
						duration={ video.duration }
						onSave={ ( description ) => {
							setField( 'description', description );
							setEditingChapters( false );
						} }
						onClose={ () => setEditingChapters( false ) }
					/>
				) }
			</CardBody>
		</Card>
	);
}

/* ------------------------------------------------------------------------ */
/* Poster                                                                    */
/* ------------------------------------------------------------------------ */

export function PosterCard( { video, onUpdate, busy } ) {
	const [ picking, setPicking ] = useState( false );
	const [ atTime, setAtTime ] = useState( 0 );
	const [ token, setToken ] = useState( '' );
	const [ tokenError, setTokenError ] = useState( '' );
	const duration = Number( video.duration ) || 0;
	const canPickFrame = video.status === 'ready' && duration > 0;

	useEffect( () => {
		if ( ! picking || ! video.is_private ) {
			return;
		}
		let cancelled = false;
		getPlaybackToken( video.uid, 0 )
			.then(
				( result ) => ! cancelled && setToken( result?.token || '' )
			)
			.catch(
				( error ) =>
					! cancelled && setTokenError( error?.message || '' )
			);
		return () => {
			cancelled = true;
		};
	}, [ picking, video.is_private, video.uid ] );

	const openPicker = () => {
		const pct = Number( video.thumbnail_pct ) || 0;
		setAtTime( Math.round( pct * duration * 1000 ) );
		setPicking( true );
	};

	const chooseImage = () => {
		const opened = openMediaFrame( {
			title: __( 'Select poster image', 'video-block-for-cloudflare' ),
			button: __( 'Use as poster', 'video-block-for-cloudflare' ),
			type: 'image',
			onSelect: ( attachment ) =>
				onUpdate( { poster_id: attachment.id } ),
		} );
		if ( ! opened ) {
			// eslint-disable-next-line no-alert
			window.alert(
				__(
					'The media library is not available on this page.',
					'video-block-for-cloudflare'
				)
			);
		}
	};

	const preview =
		video.poster ||
		( video.uid && ! video.is_private && video.status === 'ready'
			? thumbnailUrl( video.uid, { height: 360 } )
			: '' );

	return (
		<Card className="vbfc-poster-card">
			<CardHeader>
				<h2>{ __( 'Poster image', 'video-block-for-cloudflare' ) }</h2>
			</CardHeader>
			<CardBody>
				<div className="vbfc-poster-card__preview">
					{ preview ? (
						<img src={ preview } alt="" />
					) : (
						<span className="vbfc-poster-card__empty">
							{ video.is_private
								? __(
										'Private video — choose an image to show a poster.',
										'video-block-for-cloudflare'
									)
								: __(
										'No poster yet.',
										'video-block-for-cloudflare'
									) }
						</span>
					) }
				</div>
				<p className="vbfc-help">
					{ video.poster_id
						? __(
								'Using a custom image from the Media Library.',
								'video-block-for-cloudflare'
							)
						: __(
								'Using a frame from the video.',
								'video-block-for-cloudflare'
							) }
				</p>
				<Flex justify="flex-start" wrap gap={ 2 }>
					<Button
						variant="secondary"
						size="compact"
						onClick={ openPicker }
						disabled={ ! canPickFrame || busy }
					>
						{ __( 'Select frame', 'video-block-for-cloudflare' ) }
					</Button>
					<Button
						variant="secondary"
						size="compact"
						onClick={ chooseImage }
						disabled={ busy }
					>
						{ __( 'Upload image', 'video-block-for-cloudflare' ) }
					</Button>
					{ !! video.poster_id && (
						<Button
							variant="tertiary"
							size="compact"
							isDestructive
							onClick={ () => onUpdate( { poster_id: 0 } ) }
							disabled={ busy }
						>
							{ __(
								'Remove image',
								'video-block-for-cloudflare'
							) }
						</Button>
					) }
				</Flex>
				{ picking && (
					<Modal
						title={ __(
							'Select poster frame',
							'video-block-for-cloudflare'
						) }
						onRequestClose={ () => setPicking( false ) }
						size="large"
					>
						{ tokenError && (
							<Notice status="error" isDismissible={ false }>
								{ tokenError }
							</Notice>
						) }
						{ ( ! video.is_private || token ) && (
							<PosterPicker
								uid={ video.uid }
								duration={ duration }
								value={ { atTime } }
								onChange={ ( next ) =>
									setAtTime(
										Number( next?.atTime ?? next ) || 0
									)
								}
								token={ token }
							/>
						) }
						<Flex justify="flex-end" className="vbfc-modal-actions">
							<Button
								variant="tertiary"
								onClick={ () => setPicking( false ) }
								__next40pxDefaultSize
							>
								{ __( 'Cancel', 'video-block-for-cloudflare' ) }
							</Button>
							<Button
								variant="primary"
								onClick={ async () => {
									await onUpdate( {
										thumbnail_time: Math.max(
											0,
											atTime / 1000
										),
										poster_id: 0,
									} );
									setPicking( false );
								} }
								isBusy={ busy }
								disabled={ busy }
								__next40pxDefaultSize
							>
								{ __(
									'Use this frame',
									'video-block-for-cloudflare'
								) }
							</Button>
						</Flex>
					</Modal>
				) }
			</CardBody>
		</Card>
	);
}

/* ------------------------------------------------------------------------ */
/* Captions                                                                  */
/* ------------------------------------------------------------------------ */

export function CaptionsCard( { video, onManage } ) {
	const captions = video.captions || [];
	return (
		<Card className="vbfc-captions-card">
			<CardHeader>
				<h2>
					{ __(
						'Captions & subtitles',
						'video-block-for-cloudflare'
					) }
				</h2>
			</CardHeader>
			<CardBody>
				{ captions.length ? (
					<ul className="vbfc-captions-card__list">
						{ captions.map( ( track ) => (
							<li key={ track.language }>
								<strong>
									{ track.label || track.language }
								</strong>{ ' ' }
								<code>{ track.language }</code>
								{ track.generated && (
									<span className="vbfc-pill">
										{ __(
											'Auto-generated',
											'video-block-for-cloudflare'
										) }
									</span>
								) }
								{ track.status && track.status !== 'ready' && (
									<span className="vbfc-pill is-warning">
										{ track.status }
									</span>
								) }
							</li>
						) ) }
					</ul>
				) : (
					<p className="vbfc-help">
						{ __(
							'No captions yet. Upload a WebVTT/SRT file or generate captions automatically.',
							'video-block-for-cloudflare'
						) }
					</p>
				) }
				<Button
					variant="secondary"
					size="compact"
					onClick={ onManage }
					disabled={ video.status !== 'ready' }
				>
					{ __( 'Manage captions', 'video-block-for-cloudflare' ) }
				</Button>
			</CardBody>
		</Card>
	);
}

/* ------------------------------------------------------------------------ */
/* Privacy & sharing                                                         */
/* ------------------------------------------------------------------------ */

function sanitizeOrigin( token ) {
	const value = String( token || '' )
		.trim()
		.toLowerCase()
		.replace( /^[a-z]+:\/\//, '' )
		.replace( /\/.*$/, '' );
	return /^(\*\.)?[a-z0-9-]+(\.[a-z0-9-]+)*(:\d{1,5})?$/.test( value )
		? value
		: '';
}

export function PrivacyCard( {
	values,
	setField,
	video,
	onDownload,
	downloading,
} ) {
	const { settings } = useAdminConfig();
	const downloadDisabled = !! settings?.download_disabled;
	const siteDefaultPrivate = !! settings?.private_for_site;

	return (
		<Card className="vbfc-privacy-card">
			<CardHeader>
				<h2>
					{ __( 'Privacy & sharing', 'video-block-for-cloudflare' ) }
				</h2>
			</CardHeader>
			<CardBody>
				<PrivacySelect
					siteDefaultPrivate={ siteDefaultPrivate }
					label={ __( 'Privacy', 'video-block-for-cloudflare' ) }
					value={ values.privacy }
					onChange={ ( value ) =>
						setField( 'privacy', Number( value ) )
					}
				/>
				{ values.privacy === 2 && (
					<p className="vbfc-help">
						{ siteDefaultPrivate
							? __(
									'The site default is currently private.',
									'video-block-for-cloudflare'
								)
							: __(
									'The site default is currently public.',
									'video-block-for-cloudflare'
								) }
					</p>
				) }
				<ToggleControl
					label={ __(
						'Allow downloads',
						'video-block-for-cloudflare'
					) }
					checked={ values.allow_download && ! downloadDisabled }
					onChange={ ( value ) =>
						setField( 'allow_download', value )
					}
					disabled={ downloadDisabled }
					help={
						downloadDisabled
							? __(
									'Downloads are disabled site-wide in Settings.',
									'video-block-for-cloudflare'
								)
							: __(
									'Shows a download button in the player.',
									'video-block-for-cloudflare'
								)
					}
					__nextHasNoMarginBottom
				/>
				{ video.allow_download &&
					! downloadDisabled &&
					video.status === 'ready' && (
						<Button
							variant="link"
							onClick={ onDownload }
							isBusy={ downloading }
							disabled={ downloading }
						>
							{ __(
								'Download MP4',
								'video-block-for-cloudflare'
							) }
						</Button>
					) }
				<ToggleControl
					label={ __(
						'Display embed code / share',
						'video-block-for-cloudflare'
					) }
					checked={ values.display_embed }
					onChange={ ( value ) => setField( 'display_embed', value ) }
					__nextHasNoMarginBottom
				/>
				<RatingSelect
					label={ __( 'Rating', 'video-block-for-cloudflare' ) }
					value={ values.rating }
					onChange={ ( value ) => setField( 'rating', value ) }
				/>
				<FormTokenField
					label={ __(
						'Allowed origins',
						'video-block-for-cloudflare'
					) }
					value={ values.allowed_origins }
					onChange={ ( tokens ) =>
						setField( 'allowed_origins', [
							...new Set(
								tokens
									.map( ( t ) =>
										sanitizeOrigin( t?.value ?? t )
									)
									.filter( Boolean )
							),
						] )
					}
					placeholder={ __(
						'example.com, *.example.org',
						'video-block-for-cloudflare'
					) }
					__experimentalShowHowTo={ false }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
				<p className="vbfc-help">
					{ __(
						'Restrict which websites may embed this video. Leave empty to use the site settings.',
						'video-block-for-cloudflare'
					) }
				</p>
			</CardBody>
		</Card>
	);
}

/* ------------------------------------------------------------------------ */
/* Info                                                                      */
/* ------------------------------------------------------------------------ */

function InfoRow( { label, value, copy, href } ) {
	return (
		<div className="vbfc-info-card__row">
			<dt>{ label }</dt>
			<dd>
				{ href ? (
					<ExternalLink href={ href }>{ value }</ExternalLink>
				) : (
					<span className="vbfc-info-card__value">{ value }</span>
				) }
				{ copy && (
					<CopyButton
						text={ copy }
						label={ sprintf(
							/* translators: %s: field label */
							__( 'Copy %s', 'video-block-for-cloudflare' ),
							label
						) }
					/>
				) }
			</dd>
		</div>
	);
}

export function InfoCard( { video } ) {
	const watch =
		video.watch_url || ( video.uid ? buildWatchUrl( video.uid ) : '' );
	const shortcode = video.uid ? `[vbfc ${ video.uid }]` : '';
	const created = video.created
		? dateI18n(
				getDateSettings().formats.datetime || 'F j, Y g:i a',
				video.created
			)
		: '—';
	return (
		<Card className="vbfc-info-card">
			<CardHeader>
				<h2>{ __( 'Video info', 'video-block-for-cloudflare' ) }</h2>
			</CardHeader>
			<CardBody>
				<dl>
					<InfoRow
						label={ __( 'Status', 'video-block-for-cloudflare' ) }
						value={
							<StatusBadge
								status={ video.status }
								pct={ video.pct }
								error={ video.error }
							/>
						}
					/>
					<InfoRow
						label={ __( 'Video ID', 'video-block-for-cloudflare' ) }
						value={ <code>{ video.uid }</code> }
						copy={ video.uid }
					/>
					<InfoRow
						label={ __(
							'Attachment ID',
							'video-block-for-cloudflare'
						) }
						value={ String( video.id ) }
					/>
					<InfoRow
						label={ __( 'Duration', 'video-block-for-cloudflare' ) }
						value={
							video.duration > 0
								? formatDuration( video.duration )
								: '—'
						}
					/>
					<InfoRow
						label={ __(
							'Dimensions',
							'video-block-for-cloudflare'
						) }
						value={
							video.width && video.height
								? `${ video.width } × ${ video.height }`
								: '—'
						}
					/>
					<InfoRow
						label={ __(
							'File size',
							'video-block-for-cloudflare'
						) }
						value={ video.size ? formatBytes( video.size ) : '—' }
					/>
					<InfoRow
						label={ __( 'Uploaded', 'video-block-for-cloudflare' ) }
						value={ created }
					/>
					{ watch && (
						<InfoRow
							label={ __(
								'Watch URL',
								'video-block-for-cloudflare'
							) }
							value={ watch }
							copy={ watch }
							href={ watch }
						/>
					) }
					<InfoRow
						label={ __( 'HLS URL', 'video-block-for-cloudflare' ) }
						value={
							video.hls ||
							__(
								'Requires a signed token (private video)',
								'video-block-for-cloudflare'
							)
						}
						copy={ video.hls || '' }
					/>
					{ shortcode && (
						<InfoRow
							label={ __(
								'Shortcode',
								'video-block-for-cloudflare'
							) }
							value={ <code>{ shortcode }</code> }
							copy={ shortcode }
						/>
					) }
					{ video.original_uid && (
						<InfoRow
							label={ __(
								'Original (before trim)',
								'video-block-for-cloudflare'
							) }
							value={ <code>{ video.original_uid }</code> }
							copy={ video.original_uid }
						/>
					) }
				</dl>
			</CardBody>
		</Card>
	);
}

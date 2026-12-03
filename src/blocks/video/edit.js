/**
 * Edit component of the Cloudflare Stream video block.
 *
 * States: example → not configured → upload/transfer/import job →
 * placeholder → loading → processing (polling) → processing error → ready
 * (live video.js preview, toolbar, inspector).
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later) — videopress/video
 * block edit.tsx.
 */
import { getBlobByURL, isBlobURL, revokeBlobURL } from '@wordpress/blob';
import {
	BlockControls,
	store as blockEditorStore,
	useBlockProps,
} from '@wordpress/block-editor';
import { Notice, ToolbarButton } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { caption as captionIcon } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import {
	CaptionsModal,
	ChaptersModal,
	TrimModal,
	usePlaybackToken,
} from '../../components';
import { importVideo } from '../../shared/api';
import { parseUidFromUrl, watchUrl } from '../../shared/url';
import useLockSaving from './hooks/use-lock-saving';
import useSyncOnSave from './hooks/use-sync-on-save';
import useUploadJob from './hooks/use-upload-job';
import useVideoData from './hooks/use-video-data';
import { VideoBlockIcon, captionsIcon, chaptersIcon, trimIcon } from './icon';
import VideoInspector from './inspector';
import VideoPlaceholder, { NotConfiguredPlaceholder } from './placeholder';
import JobScreen from './placeholder/job-screen';
import {
	LoadingPlaceholder,
	ProcessingError,
	ProcessingPlaceholder,
} from './placeholder/processing';
import EditorPlayer from './player';
import PosterControl from './toolbar/poster-control';
import ReplaceControl from './toolbar/replace-control';
import {
	VIDEO_SPECIFIC_ATTRIBUTES,
	getSettingsUrl,
	isConfigured,
	isPrivacySettingPrivate,
	isVideoFile,
	videoToAttributes,
} from './utils';

import './editor.scss';

// Attributes of the video being replaced, keyed by block clientId. Kept outside
// the component so a replace upload that survives a remount can still restore
// them on cancel (see useUploadJob).
const replacingSnapshots = new Map();

// Attributes refreshed from the server whenever the video object changes.
const ALWAYS_SYNCED = [ 'duration', 'videoRatio', 'isPrivate', 'src' ];
// Attributes refreshed from the server only when a video is first loaded.
const FIRST_LOAD_SYNCED = [
	'title',
	'description',
	'privacySetting',
	'allowDownload',
	'displayEmbed',
	'rating',
];

/**
 * Example shown in the block inserter preview.
 *
 * @return {Element} Example markup.
 */
function BlockExample() {
	return (
		<figure className="vbfc-block-example">
			<div className="vbfc-block-example__frame">
				<span className="vbfc-block-example__play" aria-hidden="true">
					{ VideoBlockIcon }
				</span>
			</div>
			<figcaption className="wp-element-caption">
				{ __(
					'A video hosted on Cloudflare Stream.',
					'video-block-for-cloudflare'
				) }
			</figcaption>
		</figure>
	);
}

/**
 * Edit.
 *
 * @param {Object}   props                   Props.
 * @param {Object}   props.attributes        Attributes.
 * @param {Function} props.setAttributes     Setter.
 * @param {boolean}  props.isSelected        Selected.
 * @param {string}   props.clientId          Client ID.
 * @param {Function} props.insertBlocksAfter Insert blocks after.
 * @return {Element} Element.
 */
export default function VideoEdit( {
	attributes,
	setAttributes,
	isSelected,
	clientId,
	insertBlocksAfter,
} ) {
	const {
		uid,
		id,
		src,
		caption,
		isExample,
		privacySetting,
		duration,
		description,
	} = attributes;
	const configured = isConfigured();

	const { __unstableMarkNextChangeAsNotPersistent: markNotPersistentRaw } =
		useDispatch( blockEditorStore );
	const markNotPersistent = useCallback(
		() => markNotPersistentRaw?.(),
		[ markNotPersistentRaw ]
	);
	const { createSuccessNotice } = useDispatch( 'core/notices' );

	const postId = useSelect( ( select ) => {
		const editor = select( 'core/editor' );
		const value =
			editor && typeof editor.getCurrentPostId === 'function'
				? editor.getCurrentPostId()
				: 0;
		return Number( value ) || 0;
	}, [] );

	const [ showCaption, setShowCaption ] = useState( !! caption );
	const [ errorMessage, setErrorMessage ] = useState( '' );
	const [ modal, setModal ] = useState( null );
	const [ playerRevision, setPlayerRevision ] = useState( 0 );
	const playerRef = useRef( null );
	const autoActionRef = useRef( '' );

	// ------------------------------------------------------------------
	// Server data.
	// ------------------------------------------------------------------
	const {
		video,
		isLoading,
		error: loadError,
		isProcessing,
		refresh,
		setVideo,
	} = useVideoData( uid ? id : 0, uid );

	const isReady = !! video?.ready || ( ! id && !! uid );
	const needsToken = video
		? !! video.is_private
		: isPrivacySettingPrivate( privacySetting );
	const { token, error: tokenError } = usePlaybackToken(
		uid,
		!! uid && needsToken && ( ! video || !! video.ready ),
		postId
	);

	// Keep attributes in sync with the server (non-persistent, like VideoPress).
	const firstLoadKey = useRef( '' );
	useEffect( () => {
		if ( ! video || ! video.uid || video.uid !== uid ) {
			return;
		}
		const fromServer = videoToAttributes( video );
		const key = `${ video.id }:${ video.uid }`;
		const keys = [ ...ALWAYS_SYNCED ];
		if ( firstLoadKey.current !== key ) {
			firstLoadKey.current = key;
			keys.push( ...FIRST_LOAD_SYNCED );
		}
		const changes = {};
		keys.forEach( ( attr ) => {
			// A key present with an `undefined` value (e.g. an unrated video)
			// clears the attribute; a missing key leaves it untouched.
			if (
				Object.prototype.hasOwnProperty.call( fromServer, attr ) &&
				fromServer[ attr ] !== attributes[ attr ]
			) {
				changes[ attr ] = fromServer[ attr ];
			}
		} );
		if ( Object.keys( changes ).length ) {
			markNotPersistent();
			setAttributes( changes );
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ video ] );

	useSyncOnSave( {
		attributes,
		video,
		setVideo,
		setAttributes,
		markNotPersistent,
	} );

	// ------------------------------------------------------------------
	// Upload / transfer / import jobs.
	// ------------------------------------------------------------------
	const applyVideo = useCallback(
		( result ) => {
			const next = videoToAttributes( result );
			if ( ! next.uid ) {
				return;
			}
			if ( replacingSnapshots.has( clientId ) ) {
				replacingSnapshots.delete( clientId );
				setAttributes( { ...VIDEO_SPECIFIC_ATTRIBUTES, ...next } );
			} else {
				setAttributes( next );
			}
			setErrorMessage( '' );
			setPlayerRevision( ( value ) => value + 1 );
		},
		[ clientId, setAttributes ]
	);

	const uploadJob = useUploadJob( {
		clientId,
		postId,
		privacy: privacySetting,
		onComplete: applyVideo,
	} );
	useLockSaving( uploadJob.isBusy, clientId );

	const beginReplace = useCallback( () => {
		if ( uid && ! replacingSnapshots.has( clientId ) ) {
			replacingSnapshots.set( clientId, { ...attributes } );
			setAttributes( VIDEO_SPECIFIC_ATTRIBUTES );
		}
	}, [ uid, clientId, attributes, setAttributes ] );

	const cancelJob = useCallback( () => {
		uploadJob.cancel();
		if ( replacingSnapshots.has( clientId ) ) {
			setAttributes( replacingSnapshots.get( clientId ) );
			replacingSnapshots.delete( clientId );
		}
	}, [ clientId, uploadJob, setAttributes ] );

	const onSelectFile = useCallback(
		( file, replace = false ) => {
			if ( ! configured ) {
				return;
			}
			if ( ! isVideoFile( file ) ) {
				setErrorMessage(
					__(
						'This file type is not supported. Please choose a video file.',
						'video-block-for-cloudflare'
					)
				);
				return;
			}
			setErrorMessage( '' );
			if ( replace ) {
				beginReplace();
			}
			uploadJob.startUpload( file );
		},
		[ configured, beginReplace, uploadJob ]
	);

	const onSelectMedia = useCallback(
		( media, replace = false ) => {
			setErrorMessage( '' );
			const mediaUid = String(
				media?.vbfc?.uid || media?.vbfc_uid || ''
			).toLowerCase();
			if ( mediaUid ) {
				setAttributes( {
					...( replace ? VIDEO_SPECIFIC_ATTRIBUTES : {} ),
					uid: mediaUid,
					id: Number( media.id ),
					src: media.vbfc?.watch_url || watchUrl( mediaUid ),
					title: media.title || undefined,
					description: media.description || undefined,
				} );
				return;
			}
			const isVideo =
				media?.type === 'video' ||
				String( media?.mime || media?.mime_type || '' ).startsWith(
					'video/'
				);
			if ( ! media?.id || ! isVideo ) {
				setErrorMessage(
					__(
						'Please select a video from the library or upload a new one.',
						'video-block-for-cloudflare'
					)
				);
				return;
			}
			if ( ! configured ) {
				return;
			}
			if ( replace ) {
				beginReplace();
			}
			uploadJob.startPromote( media.id, media );
		},
		[ configured, beginReplace, setAttributes, uploadJob ]
	);

	const onSelectURL = useCallback(
		( url, replace = false ) => {
			setErrorMessage( '' );
			const value = String( url || '' ).trim();
			const parsed = parseUidFromUrl( value );
			if ( ! parsed && ! /^https?:\/\//i.test( value ) ) {
				setErrorMessage(
					__(
						'Invalid URL. Paste a Cloudflare Stream URL, a video UID or a link to a video file.',
						'video-block-for-cloudflare'
					)
				);
				return;
			}
			if ( ! configured ) {
				if ( parsed ) {
					// Public Stream videos can still be embedded without credentials.
					setAttributes( {
						...( replace ? VIDEO_SPECIFIC_ATTRIBUTES : {} ),
						uid: parsed,
						src: watchUrl( parsed ),
					} );
				}
				return;
			}
			if ( replace ) {
				beginReplace();
			}
			uploadJob.startImport( parsed ? { uid: parsed } : { url: value } );
		},
		[ configured, beginReplace, setAttributes, uploadJob ]
	);

	// ------------------------------------------------------------------
	// Automatic actions on mount (transforms): blob file, attachment to
	// promote, URL to import, uid without attachment.
	// ------------------------------------------------------------------
	useEffect( () => {
		if ( isExample || uploadJob.job.type ) {
			return;
		}
		// Dropped / pasted file (files transform).
		if ( src && isBlobURL( src ) ) {
			const key = `blob:${ src }`;
			if ( autoActionRef.current === key ) {
				return;
			}
			autoActionRef.current = key;
			const file = getBlobByURL( src );
			markNotPersistent();
			setAttributes( { src: undefined } );
			revokeBlobURL( src );
			if ( file && configured ) {
				onSelectFile( file );
			}
			return;
		}
		if ( ! configured ) {
			return;
		}
		// Local Media Library video (core/video transform) → promote.
		if ( ! uid && id ) {
			const key = `promote:${ id }`;
			if ( autoActionRef.current !== key ) {
				autoActionRef.current = key;
				uploadJob.startPromote( id );
			}
			return;
		}
		// URL without uid → import (Stream URL or remote file copied to Stream).
		if ( ! uid && src ) {
			const key = `url:${ src }`;
			if ( autoActionRef.current !== key ) {
				autoActionRef.current = key;
				onSelectURL( src );
			}
			return;
		}
		// Known uid but no attachment (raw paste / embed transform) → attach.
		if ( uid && ! id ) {
			const key = `attach:${ uid }`;
			if ( autoActionRef.current !== key ) {
				autoActionRef.current = key;
				Promise.resolve( importVideo( { uid } ) )
					.then( ( result ) => {
						if ( result?.id ) {
							markNotPersistent();
							setAttributes( videoToAttributes( result ) );
						}
					} )
					.catch( () => {} );
			}
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ uid, id, src, configured, isExample, uploadJob.job.type ] );

	// ------------------------------------------------------------------
	// Render.
	// ------------------------------------------------------------------
	const blockProps = useBlockProps( { className: 'vbfc-block' } );

	if ( isExample ) {
		return (
			<div { ...blockProps }>
				<BlockExample />
			</div>
		);
	}

	if ( uploadJob.job.type ) {
		return (
			<div { ...blockProps }>
				<JobScreen
					job={ uploadJob.job }
					title={ attributes.title }
					onTitleChange={ ( value ) =>
						setAttributes( { title: value } )
					}
					onPause={ uploadJob.pause }
					onResume={ uploadJob.resume }
					onCancel={ cancelJob }
					onRetry={ uploadJob.retry }
					onFinish={ uploadJob.finishUpload }
				/>
			</div>
		);
	}

	if ( ! uid ) {
		if ( ! configured ) {
			return (
				<div { ...blockProps }>
					<NotConfiguredPlaceholder />
				</div>
			);
		}
		return (
			<div { ...blockProps }>
				<VideoPlaceholder
					onSelectFile={ ( file ) => onSelectFile( file ) }
					onSelectMedia={ ( media ) => onSelectMedia( media ) }
					onSelectURL={ ( url ) => onSelectURL( url ) }
					onError={ ( message ) =>
						setErrorMessage( String( message || '' ) )
					}
					errorMessage={ errorMessage }
				/>
			</div>
		);
	}

	const replaceControls = (
		<BlockControls group="other">
			<ReplaceControl
				attributes={ attributes }
				onUploadFile={ ( file ) => onSelectFile( file, true ) }
				onSelectMedia={ ( media ) => onSelectMedia( media, true ) }
				onSelectURL={ ( url ) => onSelectURL( url, true ) }
			/>
		</BlockControls>
	);

	const chooseAnother = () => {
		setAttributes( VIDEO_SPECIFIC_ATTRIBUTES );
		setErrorMessage( '' );
	};

	if ( id && isLoading && ! video ) {
		return (
			<div { ...blockProps }>
				<LoadingPlaceholder />
			</div>
		);
	}

	const inspector = (
		<VideoInspector
			attributes={ attributes }
			setAttributes={ setAttributes }
			video={ video }
			isLoading={ isLoading && ! video }
			loadError={ loadError }
			token={ token }
			onOpenChapters={ id ? () => setModal( 'chapters' ) : undefined }
		/>
	);

	const chaptersModal = modal === 'chapters' && (
		<ChaptersModal
			description={ description || '' }
			duration={ duration || 0 }
			currentTime={
				playerRef.current &&
				typeof playerRef.current.currentTime === 'function'
					? playerRef.current.currentTime()
					: undefined
			}
			onSave={ ( value ) => setAttributes( { description: value } ) }
			onClose={ () => setModal( null ) }
		/>
	);

	if ( video && video.status === 'error' ) {
		return (
			<div { ...blockProps }>
				{ replaceControls }
				{ inspector }
				<ProcessingError
					uid={ uid }
					message={ video.error }
					onRetry={ refresh }
					onChooseAnother={ chooseAnother }
				/>
			</div>
		);
	}

	if ( isProcessing ) {
		return (
			<div { ...blockProps }>
				{ replaceControls }
				{ inspector }
				{ chaptersModal }
				<ProcessingPlaceholder
					video={ video }
					title={ attributes.title }
				/>
			</div>
		);
	}

	const removeCaptionLabel = __(
		'Remove caption',
		'video-block-for-cloudflare'
	);
	const addCaptionLabel = __( 'Add caption', 'video-block-for-cloudflare' );

	return (
		<div { ...blockProps }>
			<BlockControls group="block">
				<ToolbarButton
					onClick={ () => {
						setShowCaption( ! showCaption );
						if ( showCaption && caption ) {
							setAttributes( { caption: undefined } );
						}
					} }
					icon={ captionIcon }
					isPressed={ showCaption }
					label={ showCaption ? removeCaptionLabel : addCaptionLabel }
				/>
				<PosterControl
					attributes={ attributes }
					setAttributes={ setAttributes }
					token={ token }
					isReady={ isReady }
				/>
				<ToolbarButton
					icon={ captionsIcon }
					label={ __(
						'Manage captions',
						'video-block-for-cloudflare'
					) }
					onClick={ () => setModal( 'captions' ) }
					disabled={ ! id }
				/>
				<ToolbarButton
					icon={ chaptersIcon }
					label={ __( 'Chapters', 'video-block-for-cloudflare' ) }
					onClick={ () => setModal( 'chapters' ) }
					disabled={ ! id }
				/>
				<ToolbarButton
					icon={ trimIcon }
					label={ __( 'Trim', 'video-block-for-cloudflare' ) }
					onClick={ () => setModal( 'trim' ) }
					disabled={ ! id || ! video?.ready || ! ( duration > 1 ) }
				/>
			</BlockControls>
			{ replaceControls }
			{ inspector }

			{ ! configured && isSelected && (
				<Notice
					status="warning"
					isDismissible={ false }
					className="vbfc-block__notice"
				>
					{ __(
						'Cloudflare Stream is not configured, so this video cannot be edited.',
						'video-block-for-cloudflare'
					) }{ ' ' }
					<a href={ getSettingsUrl() } target="_top">
						{ __( 'Open settings', 'video-block-for-cloudflare' ) }
					</a>
				</Notice>
			) }

			<EditorPlayer
				attributes={ attributes }
				setAttributes={ setAttributes }
				isSelected={ isSelected }
				showCaption={ showCaption }
				video={ video }
				postId={ postId }
				isPrivate={ needsToken }
				token={ token }
				tokenError={ tokenError }
				revision={ playerRevision }
				onPlayerReady={ ( player ) => {
					playerRef.current = player;
				} }
				insertBlocksAfter={ insertBlocksAfter }
			/>

			{ modal === 'captions' && (
				<CaptionsModal
					attachmentId={ id }
					uid={ uid }
					postId={ postId }
					canGenerate={ !! video?.ready }
					onClose={ () => setModal( null ) }
					onChange={ ( captions ) => {
						setVideo( ( current ) =>
							current ? { ...current, captions } : current
						);
						setPlayerRevision( ( value ) => value + 1 );
					} }
				/>
			) }
			{ chaptersModal }
			{ modal === 'trim' && (
				<TrimModal
					attachmentId={ id }
					uid={ uid }
					duration={ duration || video?.duration || 0 }
					originalUid={ video?.original_uid || '' }
					isPrivate={ needsToken }
					postId={ postId }
					onClose={ () => setModal( null ) }
					onDone={ ( result ) => {
						if ( result?.uid ) {
							setAttributes( {
								...videoToAttributes( result ),
								startTime: 0,
							} );
							setVideo( result );
							setPlayerRevision( ( value ) => value + 1 );
							createSuccessNotice?.(
								__(
									'The video is being updated. The preview refreshes when Cloudflare Stream has finished processing it.',
									'video-block-for-cloudflare'
								),
								{ type: 'snackbar' }
							);
						}
					} }
				/>
			) }
		</div>
	);
}

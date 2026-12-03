/**
 * CaptionsModal: manage the caption tracks of a Cloudflare Stream video.
 * List, upload (.vtt / .srt), AI-generate (with polling) and delete.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later) — caption
 * manager modal (track list, upload workspace, confirmation overlay).
 */
import {
	Button,
	ExternalLink,
	FormFileUpload,
	Modal,
	Notice,
	SelectControl,
	Spinner,
} from '@wordpress/components';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import {
	deleteCaption,
	generateCaption,
	listCaptions,
	uploadCaption,
} from '../../shared/api';
import { srtToVtt } from '../../shared/srt';
import { errorMessage, normalizeCaptions, restUrl } from '../utils';
import {
	GENERATE_LANGUAGES,
	LANGUAGE_TAGS,
	getDefaultLanguage,
	getLanguageLabel,
	getLanguageOptions,
} from './languages';

import './editor.scss';

const MAX_CAPTION_BYTES = 10 * 1024 * 1024;
const POLL_INTERVAL = 5000;

/**
 * Read a File as text.
 *
 * @param {File} file File.
 * @return {Promise<string>} Text.
 */
function readFileAsText( file ) {
	if ( typeof file.text === 'function' ) {
		return file.text();
	}
	return new Promise( ( resolve, reject ) => {
		const reader = new window.FileReader();
		reader.onload = () => resolve( String( reader.result || '' ) );
		reader.onerror = () => reject( reader.error );
		reader.readAsText( file );
	} );
}

/**
 * Status badge.
 *
 * @param {Object} props        Props.
 * @param {string} props.status Track status.
 * @return {Element} Badge.
 */
function StatusBadge( { status } ) {
	const labels = {
		ready: __( 'Ready', 'video-block-for-cloudflare' ),
		inprogress: __( 'Generating…', 'video-block-for-cloudflare' ),
		error: __( 'Failed', 'video-block-for-cloudflare' ),
	};
	const key = status || 'ready';
	return (
		<span className={ `vbfc-captions-modal__badge is-${ key }` }>
			{ key === 'inprogress' && <Spinner /> }
			{ labels[ key ] || key }
		</span>
	);
}

/**
 * CaptionsModal.
 *
 * @param {Object}   props              Props.
 * @param {number}   props.attachmentId Attachment ID of the video.
 * @param {string}   props.uid          Stream UID.
 * @param {Function} props.onClose      Close handler.
 * @param {Function} props.onChange     Called with the updated caption list
 *                                      (`[{language,label,generated,status,src}]`).
 * @param {boolean}  props.canGenerate  Whether AI generation is available (video ready).
 * @param {number}   props.postId       Post context for the VTT preview links.
 * @return {Element} Modal.
 */
export default function CaptionsModal( {
	attachmentId,
	uid,
	onClose,
	onChange,
	canGenerate = true,
	postId = 0,
} ) {
	const [ captions, setCaptions ] = useState( [] );
	const [ isLoading, setIsLoading ] = useState( true );
	const [ busy, setBusy ] = useState( '' );
	const [ error, setError ] = useState( '' );
	const [ success, setSuccess ] = useState( '' );
	const [ confirmDelete, setConfirmDelete ] = useState( '' );
	const [ uploadLanguage, setUploadLanguage ] = useState( () =>
		getDefaultLanguage()
	);
	const [ generateLanguage, setGenerateLanguage ] = useState( () =>
		getDefaultLanguage( GENERATE_LANGUAGES )
	);
	const [ pendingFile, setPendingFile ] = useState( null );
	const mounted = useRef( true );
	const onChangeRef = useRef( onChange );
	onChangeRef.current = onChange;

	useEffect( () => {
		mounted.current = true;
		return () => {
			mounted.current = false;
		};
	}, [] );

	const withSrc = useCallback(
		( list ) =>
			list.map( ( caption ) => ( {
				...caption,
				label: caption.label || getLanguageLabel( caption.language ),
				src: restUrl( `captions/${ uid }/${ caption.language }.vtt`, {
					post_id: postId,
				} ),
			} ) ),
		[ uid, postId ]
	);

	// Signature of the last list reported through `onChange`, so polling only
	// reports (and makes the editor reload its preview) when a track changes.
	const lastSignature = useRef( null );

	/**
	 * Apply a caption list response.
	 *
	 * @param {*}              response Response of the list endpoint.
	 * @param {boolean|string} notify   `true` to always call onChange,
	 *                                  `'changed'` to call it only when the
	 *                                  tracks changed, `false` never.
	 * @return {Array} Normalized list.
	 */
	const applyList = useCallback(
		( response, notify = true ) => {
			const list = withSrc( normalizeCaptions( response ) );
			if ( ! mounted.current ) {
				return list;
			}
			setCaptions( list );
			const signature = list
				.map(
					( caption ) =>
						`${ caption.language }:${ caption.status || '' }:${
							caption.generated ? 1 : 0
						}`
				)
				.sort()
				.join( '|' );
			const changed = signature !== lastSignature.current;
			lastSignature.current = signature;
			if ( notify === true || ( notify === 'changed' && changed ) ) {
				onChangeRef.current?.( list );
			}
			return list;
		},
		[ withSrc ]
	);

	const refresh = useCallback(
		( notify = false ) =>
			Promise.resolve( listCaptions( attachmentId ) ).then(
				( response ) => applyList( response, notify )
			),
		[ attachmentId, applyList ]
	);

	// Initial load.
	useEffect( () => {
		if ( ! attachmentId ) {
			setIsLoading( false );
			return;
		}
		setIsLoading( true );
		refresh( false )
			.catch( ( err ) =>
				setError(
					errorMessage(
						err,
						__(
							'Could not load the captions.',
							'video-block-for-cloudflare'
						)
					)
				)
			)
			.finally( () => mounted.current && setIsLoading( false ) );
	}, [ attachmentId, refresh ] );

	// Poll while any track is being generated.
	const isGenerating = captions.some(
		( caption ) => caption.status === 'inprogress'
	);
	useEffect( () => {
		if ( ! isGenerating ) {
			return;
		}
		const timer = setInterval( () => {
			refresh( 'changed' ).catch( () => {} );
		}, POLL_INTERVAL );
		return () => clearInterval( timer );
	}, [ isGenerating, refresh ] );

	const existing = ( language ) =>
		captions.find( ( caption ) => caption.language === language );

	const run = async ( key, task, successMessage ) => {
		setBusy( key );
		setError( '' );
		setSuccess( '' );
		try {
			await task();
			await refresh( true );
			if ( mounted.current && successMessage ) {
				setSuccess( successMessage );
			}
		} catch ( err ) {
			if ( mounted.current ) {
				setError(
					errorMessage(
						err,
						__(
							'Something went wrong. Please try again.',
							'video-block-for-cloudflare'
						)
					)
				);
			}
		} finally {
			if ( mounted.current ) {
				setBusy( '' );
			}
		}
	};

	const doUpload = ( file ) => {
		const language = uploadLanguage;
		const current = existing( language );
		return run(
			'upload',
			async () => {
				const name = String( file.name || '' ).toLowerCase();
				let payload = file;
				if ( name.endsWith( '.srt' ) ) {
					const text = await readFileAsText( file );
					payload = { vtt: srtToVtt( text ) };
				} else {
					const text = await readFileAsText( file );
					if ( ! /^\uFEFF?WEBVTT/.test( text.trim() ) ) {
						throw new Error(
							__(
								'This file is not a valid WebVTT file. It must start with "WEBVTT".',
								'video-block-for-cloudflare'
							)
						);
					}
				}
				// A generated track must be deleted before a file can take its place.
				if ( current && current.generated ) {
					await deleteCaption( attachmentId, language );
				}
				await uploadCaption( attachmentId, language, payload );
			},
			sprintf(
				/* translators: %s: language name */
				__( 'Captions uploaded for %s.', 'video-block-for-cloudflare' ),
				getLanguageLabel( language )
			)
		);
	};

	const onSelectFile = ( event ) => {
		const file = event?.target?.files?.[ 0 ];
		if ( event?.target ) {
			event.target.value = '';
		}
		if ( ! file ) {
			return;
		}
		const name = String( file.name || '' ).toLowerCase();
		if ( ! name.endsWith( '.vtt' ) && ! name.endsWith( '.srt' ) ) {
			setError(
				__(
					'Please choose a .vtt or .srt file.',
					'video-block-for-cloudflare'
				)
			);
			return;
		}
		if ( file.size > MAX_CAPTION_BYTES ) {
			setError(
				__(
					'Caption files must be smaller than 10 MB.',
					'video-block-for-cloudflare'
				)
			);
			return;
		}
		if ( existing( uploadLanguage ) ) {
			setPendingFile( file );
			return;
		}
		doUpload( file );
	};

	const onGenerate = () => {
		const language = generateLanguage;
		run(
			'generate',
			async () => {
				const current = existing( language );
				if ( current ) {
					await deleteCaption( attachmentId, language );
				}
				await generateCaption( attachmentId, language );
			},
			__(
				'Caption generation started. This can take a few minutes; you can close this window.',
				'video-block-for-cloudflare'
			)
		);
	};

	const onDelete = ( language ) => {
		setConfirmDelete( '' );
		run(
			`delete-${ language }`,
			() => deleteCaption( attachmentId, language ),
			__( 'Captions deleted.', 'video-block-for-cloudflare' )
		);
	};

	const generatingLanguage = existing( generateLanguage );

	return (
		<Modal
			title={ __(
				'Captions and subtitles',
				'video-block-for-cloudflare'
			) }
			onRequestClose={ onClose }
			className="vbfc-captions-modal"
			size="medium"
		>
			{ error && (
				<Notice status="error" onRemove={ () => setError( '' ) }>
					{ error }
				</Notice>
			) }
			{ success && (
				<Notice status="success" onRemove={ () => setSuccess( '' ) }>
					{ success }
				</Notice>
			) }

			<section className="vbfc-captions-modal__section">
				<h3>{ __( 'Tracks', 'video-block-for-cloudflare' ) }</h3>
				{ isLoading && (
					<div className="vbfc-captions-modal__loading">
						<Spinner />
					</div>
				) }
				{ ! isLoading && ! captions.length && (
					<p className="vbfc-captions-modal__empty">
						{ __(
							'This video has no captions yet. Upload a caption file or generate captions automatically.',
							'video-block-for-cloudflare'
						) }
					</p>
				) }
				{ ! isLoading && captions.length > 0 && (
					<ul className="vbfc-captions-modal__list">
						{ captions.map( ( caption ) => (
							<li
								key={ caption.language }
								className="vbfc-captions-modal__track"
							>
								<div className="vbfc-captions-modal__track-info">
									<strong>
										{ caption.label ||
											getLanguageLabel(
												caption.language
											) }
									</strong>
									<span className="vbfc-captions-modal__track-lang">
										{ caption.language }
									</span>
									{ caption.generated && (
										<span className="vbfc-captions-modal__badge is-generated">
											{ __(
												'Auto-generated',
												'video-block-for-cloudflare'
											) }
										</span>
									) }
									<StatusBadge status={ caption.status } />
								</div>
								{ confirmDelete === caption.language ? (
									<div className="vbfc-captions-modal__confirm">
										<span>
											{ __(
												'Delete this track?',
												'video-block-for-cloudflare'
											) }
										</span>
										<Button
											variant="primary"
											isDestructive
											size="compact"
											onClick={ () =>
												onDelete( caption.language )
											}
										>
											{ __(
												'Delete',
												'video-block-for-cloudflare'
											) }
										</Button>
										<Button
											variant="tertiary"
											size="compact"
											onClick={ () =>
												setConfirmDelete( '' )
											}
										>
											{ __(
												'Cancel',
												'video-block-for-cloudflare'
											) }
										</Button>
									</div>
								) : (
									<div className="vbfc-captions-modal__track-actions">
										{ caption.status === 'ready' && (
											<ExternalLink href={ caption.src }>
												{ __(
													'View',
													'video-block-for-cloudflare'
												) }
											</ExternalLink>
										) }
										<Button
											variant="tertiary"
											isDestructive
											size="compact"
											disabled={ !! busy }
											isBusy={
												busy ===
												`delete-${ caption.language }`
											}
											onClick={ () =>
												setConfirmDelete(
													caption.language
												)
											}
										>
											{ __(
												'Delete',
												'video-block-for-cloudflare'
											) }
										</Button>
									</div>
								) }
							</li>
						) ) }
					</ul>
				) }
			</section>

			<section className="vbfc-captions-modal__section">
				<h3>
					{ __(
						'Upload a caption file',
						'video-block-for-cloudflare'
					) }
				</h3>
				<p className="vbfc-captions-modal__help">
					{ __(
						'WebVTT (.vtt) and SubRip (.srt) files are supported. Each language can have one track.',
						'video-block-for-cloudflare'
					) }
				</p>
				<div className="vbfc-captions-modal__row">
					<SelectControl
						label={ __( 'Language', 'video-block-for-cloudflare' ) }
						value={ uploadLanguage }
						options={ getLanguageOptions( LANGUAGE_TAGS ) }
						onChange={ setUploadLanguage }
						disabled={ !! busy }
						__nextHasNoMarginBottom
						__next40pxDefaultSize
					/>
					<FormFileUpload
						accept=".vtt,.srt,text/vtt,application/x-subrip"
						onChange={ onSelectFile }
						render={ ( { openFileDialog } ) => (
							<Button
								variant="secondary"
								onClick={ openFileDialog }
								disabled={ !! busy || ! attachmentId }
								isBusy={ busy === 'upload' }
								__next40pxDefaultSize
							>
								{ __(
									'Choose file…',
									'video-block-for-cloudflare'
								) }
							</Button>
						) }
					/>
				</div>
				{ pendingFile && (
					<Notice
						status="warning"
						isDismissible={ false }
						actions={ [
							{
								label: __(
									'Replace',
									'video-block-for-cloudflare'
								),
								variant: 'primary',
								onClick: () => {
									const file = pendingFile;
									setPendingFile( null );
									doUpload( file );
								},
							},
							{
								label: __(
									'Cancel',
									'video-block-for-cloudflare'
								),
								onClick: () => setPendingFile( null ),
							},
						] }
					>
						{ sprintf(
							/* translators: %s: language name */
							__(
								'A %s track already exists. Replace it with the selected file?',
								'video-block-for-cloudflare'
							),
							getLanguageLabel( uploadLanguage )
						) }
					</Notice>
				) }
			</section>

			<section className="vbfc-captions-modal__section">
				<h3>
					{ __(
						'Generate captions automatically',
						'video-block-for-cloudflare'
					) }
				</h3>
				<p className="vbfc-captions-modal__help">
					{ canGenerate
						? __(
								'Cloudflare Stream transcribes the audio with AI. Review generated captions for accuracy.',
								'video-block-for-cloudflare'
							)
						: __(
								'Captions can be generated once the video has finished processing.',
								'video-block-for-cloudflare'
							) }
				</p>
				<div className="vbfc-captions-modal__row">
					<SelectControl
						label={ __(
							'Spoken language',
							'video-block-for-cloudflare'
						) }
						value={ generateLanguage }
						options={ getLanguageOptions( GENERATE_LANGUAGES ) }
						onChange={ setGenerateLanguage }
						disabled={ !! busy || ! canGenerate }
						__nextHasNoMarginBottom
						__next40pxDefaultSize
					/>
					<Button
						variant="secondary"
						onClick={ onGenerate }
						disabled={
							!! busy ||
							! canGenerate ||
							! attachmentId ||
							generatingLanguage?.status === 'inprogress'
						}
						isBusy={ busy === 'generate' }
						__next40pxDefaultSize
					>
						{ generatingLanguage
							? __( 'Regenerate', 'video-block-for-cloudflare' )
							: __( 'Generate', 'video-block-for-cloudflare' ) }
					</Button>
				</div>
				{ generatingLanguage && ! generatingLanguage.generated && (
					<p className="vbfc-captions-modal__help">
						{ __(
							'Generating will replace the uploaded track for this language.',
							'video-block-for-cloudflare'
						) }
					</p>
				) }
			</section>

			<div className="vbfc-captions-modal__footer">
				<Button
					variant="primary"
					onClick={ onClose }
					__next40pxDefaultSize
				>
					{ __( 'Done', 'video-block-for-cloudflare' ) }
				</Button>
			</div>
		</Modal>
	);
}

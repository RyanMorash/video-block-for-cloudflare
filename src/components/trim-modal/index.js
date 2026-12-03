/**
 * TrimModal: trim the start/end of a video with Cloudflare Stream clipping.
 * A clip creates a new Stream video; the original is kept and can be restored.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later) — trim & cut
 * modal (multi-range cut is not supported by Stream and is not offered).
 */
import { Button, Modal, Notice } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { clipVideo, restoreVideo } from '../../shared/api';
import PreviewPlayer from '../preview-player';
import TimestampControl, { formatSeconds } from '../timestamp-control';
import { errorMessage } from '../utils';

import './editor.scss';

const MIN_CLIP_SECONDS = 1;

/**
 * TrimModal.
 *
 * @param {Object}   props              Props.
 * @param {number}   props.attachmentId Attachment ID.
 * @param {string}   props.uid          Stream UID.
 * @param {number}   props.duration     Duration (seconds).
 * @param {string}   props.originalUid  Pre-trim UID ('' when never trimmed).
 * @param {Function} props.onDone       Called with the updated video object.
 * @param {Function} props.onClose      Close handler.
 * @param {boolean}  props.isPrivate    Whether the preview needs a playback token.
 * @param {number}   props.postId       Post context for the token request.
 * @return {Element} Modal.
 */
export default function TrimModal( {
	attachmentId,
	uid,
	duration = 0,
	originalUid = '',
	onDone,
	onClose,
	isPrivate = false,
	postId = 0,
} ) {
	const [ start, setStart ] = useState( 0 );
	const [ end, setEnd ] = useState( duration );
	const [ busy, setBusy ] = useState( '' );
	const [ error, setError ] = useState( '' );
	const [ confirming, setConfirming ] = useState( '' );
	const playerRef = useRef( null );
	const stopAtRef = useRef( null );

	useEffect( () => {
		setEnd( duration );
	}, [ duration ] );

	// Stop "preview selection" playback at the end of the range.
	const onReady = ( player ) => {
		playerRef.current = player;
		player.on( 'timeupdate', () => {
			if (
				stopAtRef.current !== null &&
				player.currentTime() >= stopAtRef.current
			) {
				stopAtRef.current = null;
				player.pause();
			}
		} );
	};

	useEffect(
		() => () => {
			playerRef.current = null;
		},
		[]
	);

	const currentTime = () => {
		const player = playerRef.current;
		return player && typeof player.currentTime === 'function'
			? player.currentTime() || 0
			: 0;
	};

	const seek = ( seconds ) => {
		const player = playerRef.current;
		if ( player && typeof player.currentTime === 'function' ) {
			player.currentTime( seconds );
		}
	};

	const previewSelection = () => {
		const player = playerRef.current;
		if ( ! player ) {
			return;
		}
		stopAtRef.current = end;
		player.currentTime( start );
		const played = player.play();
		if ( played && typeof played.catch === 'function' ) {
			played.catch( () => {} );
		}
	};

	const length = Math.max( 0, end - start );
	const isFullLength = start <= 0.05 && end >= duration - 0.05;
	const isValid =
		duration > 0 && length >= MIN_CLIP_SECONDS && ! isFullLength;

	const doTrim = async () => {
		setConfirming( '' );
		setBusy( 'trim' );
		setError( '' );
		try {
			const video = await clipVideo( attachmentId, {
				start: Math.max( 0, Math.floor( start ) ),
				end: Math.min( Math.ceil( end ), Math.ceil( duration ) ),
			} );
			onDone?.( video );
			onClose?.();
		} catch ( err ) {
			setError(
				errorMessage(
					err,
					__(
						'The video could not be trimmed.',
						'video-block-for-cloudflare'
					)
				)
			);
			setBusy( '' );
		}
	};

	const doRestore = async () => {
		setConfirming( '' );
		setBusy( 'restore' );
		setError( '' );
		try {
			const video = await restoreVideo( attachmentId );
			onDone?.( video );
			onClose?.();
		} catch ( err ) {
			setError(
				errorMessage(
					err,
					__(
						'The original video could not be restored.',
						'video-block-for-cloudflare'
					)
				)
			);
			setBusy( '' );
		}
	};

	return (
		<Modal
			title={ __( 'Trim video', 'video-block-for-cloudflare' ) }
			onRequestClose={ () => ! busy && onClose?.() }
			className="vbfc-trim-modal"
			size="large"
		>
			{ error && (
				<Notice status="error" onRemove={ () => setError( '' ) }>
					{ error }
				</Notice>
			) }

			<div className="vbfc-trim-modal__layout">
				<div className="vbfc-trim-modal__preview">
					<PreviewPlayer
						uid={ uid }
						isPrivate={ isPrivate }
						postId={ postId }
						onReady={ onReady }
					/>
					<div
						className="vbfc-trim-modal__range"
						aria-hidden="true"
						style={ {
							'--vbfc-trim-start': duration
								? `${ ( start / duration ) * 100 }%`
								: '0%',
							'--vbfc-trim-end': duration
								? `${ ( end / duration ) * 100 }%`
								: '100%',
						} }
					>
						<div className="vbfc-trim-modal__range-selected" />
					</div>
				</div>

				<div className="vbfc-trim-modal__controls">
					<TimestampControl
						label={ __( 'Start', 'video-block-for-cloudflare' ) }
						value={ start }
						max={ duration }
						decimalPlaces={ 0 }
						step={ 1 }
						onChange={ ( value ) => {
							setStart(
								Math.min(
									value,
									Math.max( 0, end - MIN_CLIP_SECONDS )
								)
							);
						} }
						onDebounceChange={ seek }
						wait={ 300 }
						disabled={ !! busy || ! duration }
					/>
					<Button
						variant="link"
						onClick={ () =>
							setStart(
								Math.min(
									Math.floor( currentTime() ),
									Math.max( 0, end - MIN_CLIP_SECONDS )
								)
							)
						}
						disabled={ !! busy }
					>
						{ __(
							'Set start to current position',
							'video-block-for-cloudflare'
						) }
					</Button>

					<TimestampControl
						label={ __( 'End', 'video-block-for-cloudflare' ) }
						value={ end }
						max={ duration }
						decimalPlaces={ 0 }
						step={ 1 }
						onChange={ ( value ) => {
							setEnd(
								Math.max(
									value,
									Math.min(
										duration,
										start + MIN_CLIP_SECONDS
									)
								)
							);
						} }
						onDebounceChange={ seek }
						wait={ 300 }
						disabled={ !! busy || ! duration }
					/>
					<Button
						variant="link"
						onClick={ () =>
							setEnd(
								Math.max(
									Math.ceil( currentTime() ),
									Math.min(
										duration,
										start + MIN_CLIP_SECONDS
									)
								)
							)
						}
						disabled={ !! busy }
					>
						{ __(
							'Set end to current position',
							'video-block-for-cloudflare'
						) }
					</Button>

					<p className="vbfc-trim-modal__summary">
						{ sprintf(
							/* translators: 1: start time, 2: end time, 3: resulting length */
							__(
								'Keep %1$s – %2$s (%3$s)',
								'video-block-for-cloudflare'
							),
							formatSeconds( start ),
							formatSeconds( end ),
							formatSeconds( length )
						) }
					</p>

					<Button
						variant="secondary"
						onClick={ previewSelection }
						disabled={ !! busy || ! duration }
					>
						{ __(
							'Preview selection',
							'video-block-for-cloudflare'
						) }
					</Button>
				</div>
			</div>

			{ confirming === 'trim' && (
				<Notice
					status="warning"
					isDismissible={ false }
					actions={ [
						{
							label: __(
								'Trim video',
								'video-block-for-cloudflare'
							),
							variant: 'primary',
							onClick: doTrim,
						},
						{
							label: __( 'Cancel', 'video-block-for-cloudflare' ),
							onClick: () => setConfirming( '' ),
						},
					] }
				>
					{ __(
						'Viewers will see the trimmed video once Cloudflare Stream has processed it. Your original is kept and can be restored. Existing chapters and captions may need to be adjusted.',
						'video-block-for-cloudflare'
					) }
				</Notice>
			) }
			{ confirming === 'restore' && (
				<Notice
					status="warning"
					isDismissible={ false }
					actions={ [
						{
							label: __(
								'Restore original',
								'video-block-for-cloudflare'
							),
							variant: 'primary',
							onClick: doRestore,
						},
						{
							label: __( 'Cancel', 'video-block-for-cloudflare' ),
							onClick: () => setConfirming( '' ),
						},
					] }
				>
					{ __(
						'The trimmed version will be deleted and viewers will see the original video again.',
						'video-block-for-cloudflare'
					) }
				</Notice>
			) }

			<div className="vbfc-trim-modal__footer">
				{ originalUid && (
					<Button
						variant="tertiary"
						isDestructive
						onClick={ () => setConfirming( 'restore' ) }
						disabled={ !! busy }
						isBusy={ busy === 'restore' }
					>
						{ __(
							'Restore original',
							'video-block-for-cloudflare'
						) }
					</Button>
				) }
				<span className="vbfc-trim-modal__spacer" />
				<Button
					variant="tertiary"
					onClick={ onClose }
					disabled={ !! busy }
				>
					{ __( 'Cancel', 'video-block-for-cloudflare' ) }
				</Button>
				<Button
					variant="primary"
					onClick={ () => setConfirming( 'trim' ) }
					disabled={ ! isValid || !! busy }
					isBusy={ busy === 'trim' }
					__next40pxDefaultSize
				>
					{ __( 'Update video', 'video-block-for-cloudflare' ) }
				</Button>
			</div>
		</Modal>
	);
}

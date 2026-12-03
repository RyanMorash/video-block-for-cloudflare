/**
 * Upload / promote / import job state for the video block.
 *
 * - upload: resumable tus upload of a File (src/shared/upload.js).
 * - promote: server-side transfer of an existing Media Library video.
 * - import: attach an existing Stream video (uid) or copy from a URL.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later) — the
 * VideoPress uploader / useResumableUploader.
 */
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import {
	deleteVideo,
	importVideo,
	promoteVideo,
	updateVideo,
} from '../../../shared/api';
import { uploadVideo } from '../../../shared/upload';
import { getErrorMessage } from '../utils';

const IDLE = { type: null };

/**
 * Hook.
 *
 * @param {Object}   options            Options.
 * @param {number}   options.postId     Current post ID (attached to uploads).
 * @param {number}   options.privacy    Privacy for new uploads.
 * @param {Function} options.onComplete Called with the canonical video object
 *                                      (or `{uid, id}`) when a job finishes.
 * @return {Object} Job state and actions.
 */
export default function useUploadJob( { postId, privacy, onComplete } ) {
	const [ job, setJob ] = useState( IDLE );
	const handleRef = useRef( null );
	const controllerRef = useRef( null );
	const onCompleteRef = useRef( onComplete );
	const mounted = useRef( true );
	onCompleteRef.current = onComplete;

	useEffect( () => {
		mounted.current = true;
		return () => {
			mounted.current = false;
			// Abort an in-flight tus upload if the block is removed.
			if ( handleRef.current ) {
				try {
					handleRef.current.abort();
				} catch {
					// Ignore.
				}
			}
		};
	}, [] );

	const update = useCallback( ( patch ) => {
		if ( mounted.current ) {
			setJob( ( current ) => ( { ...current, ...patch } ) );
		}
	}, [] );

	const startUpload = useCallback(
		( file ) => {
			if ( ! file ) {
				return;
			}
			const controller =
				typeof window.AbortController === 'function'
					? new window.AbortController()
					: null;
			controllerRef.current = controller;
			setJob( {
				type: 'upload',
				file,
				progress: 0,
				bytesUploaded: 0,
				bytesTotal: file.size || 0,
				paused: false,
				error: null,
				uid: '',
				attachmentId: 0,
				isComplete: false,
				result: null,
			} );

			let handle;
			try {
				handle = uploadVideo( file, {
					privacy,
					postId,
					signal: controller?.signal,
					onProgress: ( pct, bytesUploaded, bytesTotal ) => {
						update( {
							progress: Number( pct ) || 0,
							bytesUploaded: bytesUploaded ?? 0,
							bytesTotal: bytesTotal || file.size || 0,
						} );
					},
					onCreated: ( { uid, attachmentId } ) => {
						update( {
							uid: uid || '',
							attachmentId: Number( attachmentId ) || 0,
						} );
					},
				} );
			} catch ( err ) {
				update( {
					error: getErrorMessage(
						err,
						__(
							'Failed to upload your video. Please try again.',
							'video-block-for-cloudflare'
						)
					),
				} );
				return;
			}
			handleRef.current = handle;

			Promise.resolve( handle?.promise )
				.then( ( result ) => {
					handleRef.current = null;
					const uid = result?.uid || handle?.uid || '';
					const attachmentId =
						Number(
							result?.attachmentId || handle?.attachmentId
						) || 0;
					update( {
						progress: 100,
						isComplete: true,
						uid,
						attachmentId,
						result: { uid, attachmentId },
					} );
				} )
				.catch( ( err ) => {
					handleRef.current = null;
					if ( controller?.signal?.aborted ) {
						return;
					}
					update( {
						error: getErrorMessage(
							err,
							__(
								'Failed to upload your video. Please try again.',
								'video-block-for-cloudflare'
							)
						),
					} );
				} );
		},
		[ postId, privacy, update ]
	);

	const pause = useCallback( () => {
		handleRef.current?.pause?.();
		update( { paused: true } );
	}, [ update ] );

	const resume = useCallback( () => {
		handleRef.current?.resume?.();
		update( { paused: false } );
	}, [ update ] );

	const cancel = useCallback( () => {
		const current = job;
		// An active handle deletes its pending attachment itself on abort.
		const hadActiveHandle = !! handleRef.current;
		if ( controllerRef.current ) {
			// The upload handle listens to the signal and aborts itself.
			controllerRef.current.abort();
			controllerRef.current = null;
		} else if ( handleRef.current ) {
			try {
				handleRef.current.abort();
			} catch {
				// Ignore.
			}
		}
		handleRef.current = null;
		// Remove the placeholder attachment left by a failed upload.
		if (
			! hadActiveHandle &&
			current.type === 'upload' &&
			! current.isComplete &&
			current.attachmentId
		) {
			Promise.resolve( deleteVideo( current.attachmentId ) ).catch(
				() => {}
			);
		}
		setJob( IDLE );
	}, [ job ] );

	/**
	 * Finish an upload: save the title (if edited) and hand over to the block.
	 *
	 * @param {string} title Title typed during the upload.
	 */
	const finishUpload = useCallback(
		async ( title ) => {
			const { uid, attachmentId } = job.result || {};
			if ( ! uid || ! attachmentId ) {
				return;
			}
			update( { isFinishing: true } );
			let video = { uid, id: attachmentId };
			if ( title ) {
				try {
					video =
						( await updateVideo( attachmentId, { title } ) ) ||
						video;
				} catch {
					// Title can still be saved on post save.
				}
			}
			if ( mounted.current ) {
				setJob( IDLE );
			}
			onCompleteRef.current?.( video );
		},
		[ job, update ]
	);

	const runServerJob = useCallback(
		( type, task, extra = {} ) => {
			setJob( { type, error: null, ...extra } );
			Promise.resolve()
				.then( task )
				.then( ( video ) => {
					if ( ! video || ! video.uid ) {
						throw new Error(
							__(
								'The server did not return a Cloudflare Stream video.',
								'video-block-for-cloudflare'
							)
						);
					}
					if ( mounted.current ) {
						setJob( IDLE );
					}
					onCompleteRef.current?.( video );
				} )
				.catch( ( err ) => {
					update( {
						error: getErrorMessage(
							err,
							type === 'promote'
								? __(
										'This video could not be transferred to Cloudflare Stream.',
										'video-block-for-cloudflare'
									)
								: __(
										'This video could not be imported.',
										'video-block-for-cloudflare'
									)
						),
					} );
				} );
		},
		[ update ]
	);

	const startPromote = useCallback(
		( attachmentId, media = null ) =>
			runServerJob( 'promote', () => promoteVideo( attachmentId ), {
				attachmentId,
				media,
			} ),
		[ runServerJob ]
	);

	const startImport = useCallback(
		( source ) =>
			runServerJob( 'import', () => importVideo( source ), { source } ),
		[ runServerJob ]
	);

	const retry = useCallback( () => {
		if ( job.type === 'upload' && job.file ) {
			startUpload( job.file );
		} else if ( job.type === 'promote' && job.attachmentId ) {
			startPromote( job.attachmentId, job.media );
		} else if ( job.type === 'import' && job.source ) {
			startImport( job.source );
		}
	}, [ job, startUpload, startPromote, startImport ] );

	const isBusy = !! job.type && ! job.error;

	return {
		job,
		isBusy,
		startUpload,
		startPromote,
		startImport,
		finishUpload,
		pause,
		resume,
		cancel,
		retry,
		reset: () => setJob( IDLE ),
	};
}

/**
 * Upload / promote / import job state for the video block.
 *
 * - upload: resumable tus upload of a File (src/shared/upload.js).
 * - promote: server-side transfer of an existing Media Library video.
 * - import: attach an existing Stream video (uid) or copy from a URL.
 *
 * Jobs live in a module-level store keyed by the block's clientId rather than
 * in component state, so they survive the block being unmounted and mounted
 * again (switching to the Code editor and back, moving the block, undo…).
 * Only an explicit Cancel aborts an upload. When a job settles after its
 * block has gone for good, an uploaded video is kept in the library (and the
 * user told so) while a failed upload's pending attachment is removed.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later) — the
 * VideoPress uploader / useResumableUploader.
 */
import { store as blockEditorStore } from '@wordpress/block-editor';
import { useRegistry } from '@wordpress/data';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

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
 * Job sessions keyed by block clientId.
 *
 * @type {Map<string|symbol, Object>}
 */
const sessions = new Map();

/**
 * Get (or create) the session of a block.
 *
 * @param {string|symbol} key Session key (block clientId).
 * @return {Object} Session.
 */
function getSession( key ) {
	let session = sessions.get( key );
	if ( ! session ) {
		session = {
			key,
			job: IDLE,
			// Bumped on every new job so callbacks of a superseded job are ignored.
			generation: 0,
			handle: null,
			controller: null,
			// Mounted instances: setState → { onComplete } (insertion ordered).
			subscribers: new Map(),
			// Last onComplete of a mounted instance; used when the job settles
			// while the block is unmounted but still in the editor.
			lastOnComplete: null,
			registry: null,
		};
		sessions.set( key, session );
	}
	return session;
}

/**
 * Update a session's job and notify mounted instances.
 *
 * @param {Object}          session Session.
 * @param {Object|Function} next    New job, or updater.
 */
function setSessionJob( session, next ) {
	session.job = typeof next === 'function' ? next( session.job ) : next;
	session.subscribers.forEach( ( _, setState ) => setState( session.job ) );
}

/**
 * Drop an idle session nobody is watching.
 *
 * @param {Object} session Session.
 */
function releaseSession( session ) {
	if (
		! session.subscribers.size &&
		! session.job.type &&
		! session.handle &&
		sessions.get( session.key ) === session
	) {
		sessions.delete( session.key );
	}
}

/**
 * Whether the block owning a session is still part of the editor content.
 *
 * @param {Object} session Session.
 * @return {boolean} Block exists.
 */
function blockExists( session ) {
	if ( typeof session.key !== 'string' || ! session.registry ) {
		return false;
	}
	try {
		return !! session.registry
			.select( blockEditorStore )
			?.getBlock?.( session.key );
	} catch {
		return false;
	}
}

/**
 * onComplete callback to use for a finished job, or null when the block is
 * gone.
 *
 * @param {Object} session Session.
 * @return {Function|null} Callback.
 */
function completionTarget( session ) {
	const first = session.subscribers.values().next();
	if ( ! first.done ) {
		return first.value.onComplete || null;
	}
	return blockExists( session ) ? session.lastOnComplete : null;
}

/**
 * Tell the user that an upload finished after its block was removed.
 *
 * @param {Object} session Session.
 * @param {string} name    File name.
 */
function noticeOrphanedUpload( session, name ) {
	try {
		session.registry?.dispatch( 'core/notices' )?.createInfoNotice?.(
			sprintf(
				/* translators: %s: file name. */
				__(
					'The upload of “%s” finished after its block was removed. The video is available in the Cloudflare Stream library.',
					'video-block-for-cloudflare'
				),
				name || ''
			),
			{ type: 'snackbar' }
		);
	} catch {
		// Notices are best effort.
	}
}

/**
 * Hook.
 *
 * @param {Object}   options            Options.
 * @param {string}   options.clientId   Block client ID (keys the job session).
 * @param {number}   options.postId     Current post ID (attached to uploads).
 * @param {number}   options.privacy    Privacy for new uploads.
 * @param {Function} options.onComplete Called with the canonical video object
 *                                      (or `{uid, id}`) when a job finishes.
 * @return {Object} Job state and actions.
 */
export default function useUploadJob( {
	clientId,
	postId,
	privacy,
	onComplete,
} ) {
	const registry = useRegistry();
	const fallbackKey = useRef( null );
	if ( ! clientId && ! fallbackKey.current ) {
		fallbackKey.current = Symbol( 'vbfc-upload-job' );
	}
	const key = clientId || fallbackKey.current;

	const [ job, setJob ] = useState( () => getSession( key ).job );
	const onCompleteRef = useRef( onComplete );
	onCompleteRef.current = onComplete;

	useEffect( () => {
		const current = getSession( key );
		const subscriber = {
			onComplete: ( ...args ) => onCompleteRef.current?.( ...args ),
		};
		// The first mounted instance owns the job (another instance with the
		// same clientId would be a read-only preview).
		if ( ! current.subscribers.size ) {
			current.registry = registry;
			current.lastOnComplete = subscriber.onComplete;
		}
		current.subscribers.set( setJob, subscriber );
		// Pick up whatever happened while this block was unmounted.
		setJob( current.job );
		return () => {
			current.subscribers.delete( setJob );
			// Running jobs are deliberately not aborted here: the block may only
			// be re-mounting. See the file header.
			releaseSession( current );
		};
	}, [ key, registry ] );

	const update = useCallback(
		( patch, generation ) => {
			const current = getSession( key );
			if (
				generation !== undefined &&
				generation !== current.generation
			) {
				return;
			}
			setSessionJob( current, ( value ) => ( { ...value, ...patch } ) );
		},
		[ key ]
	);

	const startUpload = useCallback(
		( file ) => {
			if ( ! file ) {
				return;
			}
			const current = getSession( key );
			const generation = ++current.generation;
			const controller =
				typeof window.AbortController === 'function'
					? new window.AbortController()
					: null;
			current.controller = controller;
			setSessionJob( current, {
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
						update(
							{
								progress: Number( pct ) || 0,
								bytesUploaded: bytesUploaded ?? 0,
								bytesTotal: bytesTotal || file.size || 0,
							},
							generation
						);
					},
					onCreated: ( { uid, attachmentId } ) => {
						update(
							{
								uid: uid || '',
								attachmentId: Number( attachmentId ) || 0,
							},
							generation
						);
					},
				} );
			} catch ( err ) {
				update(
					{
						error: getErrorMessage(
							err,
							__(
								'Failed to upload your video. Please try again.',
								'video-block-for-cloudflare'
							)
						),
					},
					generation
				);
				return;
			}
			current.handle = handle;

			const settle = () => {
				if ( current.handle === handle ) {
					current.handle = null;
				}
				if ( current.controller === controller ) {
					current.controller = null;
				}
			};

			Promise.resolve( handle?.promise )
				.then( ( result ) => {
					settle();
					if ( generation !== current.generation ) {
						return;
					}
					const uid = result?.uid || handle?.uid || '';
					const attachmentId =
						Number(
							result?.attachmentId || handle?.attachmentId
						) || 0;
					if (
						! current.subscribers.size &&
						! blockExists( current )
					) {
						// The block is gone: the video stays in the library.
						current.job = IDLE;
						releaseSession( current );
						noticeOrphanedUpload( current, file.name );
						return;
					}
					update(
						{
							progress: 100,
							isComplete: true,
							uid,
							attachmentId,
							result: { uid, attachmentId },
						},
						generation
					);
				} )
				.catch( ( err ) => {
					settle();
					if (
						controller?.signal?.aborted ||
						generation !== current.generation
					) {
						return;
					}
					if (
						! current.subscribers.size &&
						! blockExists( current )
					) {
						// Nobody can retry any more: drop the pending attachment.
						const pendingId =
							Number( handle?.attachmentId ) ||
							Number( current.job.attachmentId ) ||
							0;
						if ( pendingId ) {
							Promise.resolve( deleteVideo( pendingId ) ).catch(
								() => {}
							);
						}
						current.job = IDLE;
						releaseSession( current );
						return;
					}
					update(
						{
							error: getErrorMessage(
								err,
								__(
									'Failed to upload your video. Please try again.',
									'video-block-for-cloudflare'
								)
							),
						},
						generation
					);
				} );
		},
		[ key, postId, privacy, update ]
	);

	const pause = useCallback( () => {
		getSession( key ).handle?.pause?.();
		update( { paused: true } );
	}, [ key, update ] );

	const resume = useCallback( () => {
		getSession( key ).handle?.resume?.();
		update( { paused: false } );
	}, [ key, update ] );

	const cancel = useCallback( () => {
		const current = getSession( key );
		const currentJob = current.job;
		// An active handle deletes its pending attachment itself on abort.
		const hadActiveHandle = !! current.handle;
		current.generation++;
		if ( current.controller ) {
			// The upload handle listens to the signal and aborts itself.
			current.controller.abort();
			current.controller = null;
		} else if ( current.handle ) {
			try {
				current.handle.abort();
			} catch {
				// Ignore.
			}
		}
		current.handle = null;
		// Remove the placeholder attachment left by a failed upload.
		if (
			! hadActiveHandle &&
			currentJob.type === 'upload' &&
			! currentJob.isComplete &&
			currentJob.attachmentId
		) {
			Promise.resolve( deleteVideo( currentJob.attachmentId ) ).catch(
				() => {}
			);
		}
		setSessionJob( current, IDLE );
	}, [ key ] );

	/**
	 * Finish an upload: save the title (if edited) and hand over to the block.
	 *
	 * @param {string} title Title typed during the upload.
	 */
	const finishUpload = useCallback(
		async ( title ) => {
			const current = getSession( key );
			const { uid, attachmentId } = current.job.result || {};
			if ( ! uid || ! attachmentId ) {
				return;
			}
			const generation = current.generation;
			update( { isFinishing: true }, generation );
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
			if ( generation !== current.generation ) {
				return;
			}
			const target = completionTarget( current );
			setSessionJob( current, IDLE );
			target?.( video );
		},
		[ key, update ]
	);

	const runServerJob = useCallback(
		( type, task, extra = {} ) => {
			const current = getSession( key );
			const generation = ++current.generation;
			setSessionJob( current, { type, error: null, ...extra } );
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
					if ( generation !== current.generation ) {
						return;
					}
					const target = completionTarget( current );
					setSessionJob( current, IDLE );
					releaseSession( current );
					target?.( video );
				} )
				.catch( ( err ) => {
					update(
						{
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
						},
						generation
					);
				} );
		},
		[ key, update ]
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
		const currentJob = getSession( key ).job;
		if ( currentJob.type === 'upload' && currentJob.file ) {
			// A retry is a brand new upload (and attachment): remove the pending
			// attachment of the failed attempt so it is not orphaned.
			if ( ! currentJob.isComplete && currentJob.attachmentId ) {
				Promise.resolve( deleteVideo( currentJob.attachmentId ) ).catch(
					() => {}
				);
			}
			startUpload( currentJob.file );
		} else if ( currentJob.type === 'promote' && currentJob.attachmentId ) {
			startPromote( currentJob.attachmentId, currentJob.media );
		} else if ( currentJob.type === 'import' && currentJob.source ) {
			startImport( currentJob.source );
		}
	}, [ key, startUpload, startPromote, startImport ] );

	const reset = useCallback( () => {
		const current = getSession( key );
		current.generation++;
		setSessionJob( current, IDLE );
	}, [ key ] );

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
		reset,
	};
}

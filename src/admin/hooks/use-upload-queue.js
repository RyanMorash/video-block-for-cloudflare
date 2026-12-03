/**
 * Window-global upload queue (serial FIFO), ported from VideoPress
 * `useUpload`: pending → uploading/paused → done | error | cancelled.
 * Lives outside React so uploads survive route changes.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later).
 */

/**
 * WordPress dependencies
 */
import { useSyncExternalStore } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { uploadVideo } from '../../shared/upload';
import { updateVideo, deleteVideo } from '../../shared/api';
import { validateVideoFile } from '../utils';

const MAX_CONCURRENT = 1;
const listeners = new Set();
let jobs = [];
let counter = 0;
let queryClient = null;
const handles = new Map();
const titleTimers = new Map();

function emit() {
	jobs = [ ...jobs ];
	listeners.forEach( ( listener ) => listener() );
}

function update( key, patch ) {
	let changed = false;
	jobs = jobs.map( ( job ) => {
		if ( job.key !== key ) {
			return job;
		}
		changed = true;
		return { ...job, ...patch };
	} );
	if ( changed ) {
		emit();
	}
}

function getJob( key ) {
	return jobs.find( ( job ) => job.key === key );
}

function invalidateLibrary() {
	if ( queryClient ) {
		queryClient.invalidateQueries( { queryKey: [ 'vbfc', 'library' ] } );
		queryClient.invalidateQueries( { queryKey: [ 'vbfc', 'storage' ] } );
	}
}

function stripExtension( name ) {
	return name.replace( /\.[^.]+$/, '' );
}

async function persistTitle( key ) {
	const job = getJob( key );
	if ( ! job || ! job.attachmentId || ! job.titleDirty ) {
		return;
	}
	update( key, { titleDirty: false } );
	try {
		await updateVideo( job.attachmentId, { title: job.title } );
		invalidateLibrary();
	} catch {
		update( key, { titleDirty: true } );
	}
}

function start( job ) {
	update( job.key, { status: 'uploading', error: '' } );
	let handle;
	try {
		handle = uploadVideo( job.file, {
			privacy: job.privacy,
			postId: job.postId,
			onProgress: ( pct, bytesUploaded, bytesTotal ) => {
				update( job.key, {
					progress: Number( pct ) || 0,
					bytesUploaded: bytesUploaded || 0,
					bytesTotal: bytesTotal || job.file.size,
				} );
			},
			onCreated: ( { uid, attachmentId } ) => {
				update( job.key, { uid, attachmentId } );
				invalidateLibrary();
				persistTitle( job.key );
			},
		} );
	} catch ( error ) {
		update( job.key, {
			status: 'error',
			error: error?.message || String( error ),
		} );
		processQueue();
		return;
	}
	handles.set( job.key, handle );

	Promise.resolve( handle.promise )
		.then( ( result ) => {
			const current = getJob( job.key );
			if ( ! current || current.status === 'cancelled' ) {
				return;
			}
			const attachmentId =
				current.attachmentId ||
				handle.attachmentId ||
				result?.attachmentId ||
				result?.attachment_id ||
				result?.id ||
				0;
			const uid = current.uid || handle.uid || result?.uid || '';
			update( job.key, {
				status: 'done',
				progress: 100,
				attachmentId,
				uid,
			} );
			persistTitle( job.key );
			invalidateLibrary();
		} )
		.catch( ( error ) => {
			const current = getJob( job.key );
			if ( ! current || current.status === 'cancelled' ) {
				return;
			}
			update( job.key, {
				status: 'error',
				error: error?.message || String( error ),
			} );
		} )
		.finally( () => {
			handles.delete( job.key );
			processQueue();
		} );
}

function processQueue() {
	const active = jobs.filter(
		( job ) => job.status === 'uploading' || job.status === 'paused'
	).length;
	if ( active >= MAX_CONCURRENT ) {
		return;
	}
	const next = jobs.find( ( job ) => job.status === 'pending' );
	if ( next ) {
		start( next );
	}
}

/**
 * Lets the queue invalidate React Query caches.
 *
 * @param {Object} client QueryClient.
 */
export function setUploadQueryClient( client ) {
	queryClient = client;
}

/**
 * Adds files to the queue.
 *
 * @param {FileList|File[]} files   Files.
 * @param {Object}          options { privacy, postId }.
 * @return {{added: Array, rejected: Array<{file: File, error: string}>}} Outcome.
 */
export function addFiles( files, options = {} ) {
	const added = [];
	const rejected = [];
	Array.from( files || [] ).forEach( ( file ) => {
		const error = validateVideoFile( file );
		if ( error ) {
			rejected.push( { file, error } );
			return;
		}
		const job = {
			key: `upload-${ Date.now() }-${ ++counter }`,
			file,
			name: file.name,
			title: stripExtension( file.name ),
			titleDirty: false,
			status: 'pending',
			progress: 0,
			bytesUploaded: 0,
			bytesTotal: file.size,
			uid: '',
			attachmentId: 0,
			error: '',
			privacy: options.privacy ?? 2,
			postId: options.postId || 0,
		};
		jobs.push( job );
		added.push( job );
	} );
	emit();
	processQueue();
	return { added, rejected };
}

export function pauseUpload( key ) {
	const handle = handles.get( key );
	if ( handle && typeof handle.pause === 'function' ) {
		handle.pause();
		update( key, { status: 'paused' } );
	}
}

export function resumeUpload( key ) {
	const handle = handles.get( key );
	if ( handle && typeof handle.resume === 'function' ) {
		handle.resume();
		update( key, { status: 'uploading' } );
	}
}

export async function cancelUpload( key ) {
	const job = getJob( key );
	if ( ! job ) {
		return;
	}
	const handle = handles.get( key );
	update( key, { status: 'cancelled' } );
	if ( handle && typeof handle.abort === 'function' ) {
		try {
			await handle.abort();
		} catch {
			// Ignore abort errors.
		}
	}
	handles.delete( key );
	// uploadVideo() deletes the pending attachment on abort (deleteOnAbort).
	if ( job.attachmentId ) {
		invalidateLibrary();
	}
	removeUpload( key );
	processQueue();
}

export function retryUpload( key ) {
	const job = getJob( key );
	if ( job && job.status === 'error' ) {
		// The failed attempt never completed: drop its pending attachment so
		// the retry doesn't leave an orphan behind.
		if ( job.attachmentId ) {
			deleteVideo( job.attachmentId ).catch( () => {} );
		}
		update( key, {
			status: 'pending',
			progress: 0,
			bytesUploaded: 0,
			error: '',
			uid: '',
			attachmentId: 0,
		} );
		processQueue();
	}
}

export function removeUpload( key ) {
	jobs = jobs.filter( ( job ) => job.key !== key );
	emit();
}

export function clearFinished() {
	jobs = jobs.filter( ( job ) => job.status !== 'done' );
	emit();
}

export function setUploadTitle( key, title ) {
	update( key, { title, titleDirty: true } );
	clearTimeout( titleTimers.get( key ) );
	titleTimers.set(
		key,
		setTimeout( () => {
			titleTimers.delete( key );
			persistTitle( key );
		}, 800 )
	);
}

function subscribe( listener ) {
	listeners.add( listener );
	return () => listeners.delete( listener );
}

function getSnapshot() {
	return jobs;
}

/**
 * Subscribes to the queue.
 *
 * @return {Array} Jobs.
 */
export default function useUploadQueue() {
	return useSyncExternalStore( subscribe, getSnapshot, getSnapshot );
}

/**
 * Whether any upload is in flight.
 *
 * @param {Array} list Jobs.
 * @return {boolean} Active.
 */
export function hasActiveUploads( list ) {
	return list.some( ( job ) =>
		[ 'pending', 'uploading', 'paused' ].includes( job.status )
	);
}

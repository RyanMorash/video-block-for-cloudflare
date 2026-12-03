/**
 * Resumable browser uploads to Cloudflare Stream.
 *
 * Flow (port of the VideoPress tus uploader, re-targeted at Cloudflare):
 *
 * 1. tus-js-client sends the tus *creation* request (POST, `Upload-Length`,
 *    `Upload-Metadata`) to our same-origin proxy `vbfc/v1/uploads/tus`. That
 *    request goes through `@wordpress/api-fetch`, so the REST root, cookie
 *    authentication and the `X-WP-Nonce` header (with automatic nonce
 *    refresh) are handled exactly as for every other REST call.
 * 2. The proxy asks Cloudflare for a one-time direct-creator tus URL, creates
 *    a pending attachment and answers 201 with `Location: <cloudflare url>`,
 *    `Stream-Media-Id` and `X-VBFC-Attachment-Id`.
 * 3. tus-js-client PATCHes the file in 50 MiB chunks straight to Cloudflare
 *    using a plain XHR — the WordPress nonce and cookies are never sent to the
 *    Cloudflare upload host (the nonce is never part of `options.headers`,
 *    and `onBeforeRequest` guards against it reaching any other origin).
 * 4. On success we notify `vbfc/v1/uploads/{id}/complete`.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later).
 */

import apiFetch from '@wordpress/api-fetch';
import { __, sprintf } from '@wordpress/i18n';
import {
	Upload,
	DefaultHttpStack,
	isSupported as tusIsSupported,
} from 'tus-js-client';

import { completeUpload, deleteVideo, requestDirectUpload } from './api';
import {
	MAX_BASIC_UPLOAD_BYTES,
	PRIVACY,
	REST_NAMESPACE,
	TUS_CHUNK_SIZE,
	isAcceptedVideoFile,
} from './constants';

const TUS_PATH = `${ REST_NAMESPACE }/uploads/tus`;

/**
 * Best-effort REST root (only used to give tus-js-client an absolute
 * endpoint; the creation request itself is routed through apiFetch).
 *
 * @return {string} REST root ending with `/` (or a `?rest_route=/` form).
 */
export function getRestRoot() {
	const w = typeof window !== 'undefined' ? window : {};
	let root =
		w.wpApiSettings?.root ||
		w.vbfcAdmin?.restRoot ||
		w.vbfcEditorState?.restRoot ||
		'/wp-json/';
	if ( ! /[/=]$/.test( root ) ) {
		root += '/';
	}
	try {
		return new URL( root, w.location?.href ).toString();
	} catch {
		return root;
	}
}

/**
 * Best-effort REST nonce from localized globals.
 *
 * @return {string} Nonce or ''.
 */
export function getRestNonce() {
	const w = typeof window !== 'undefined' ? window : {};
	return (
		apiFetch.nonceMiddleware?.nonce ||
		w.wpApiSettings?.nonce ||
		w.vbfcAdmin?.nonce ||
		w.vbfcEditorState?.nonce ||
		''
	);
}

/**
 * Join a REST root with a route and query string, supporting both pretty
 * (`/wp-json/`) and plain (`?rest_route=/`) permalink roots.
 *
 * @param {string} root  REST root.
 * @param {string} route Route without leading slash.
 * @param {string} query Query string without `?`.
 * @return {string} URL.
 */
function joinRestUrl( root, route, query ) {
	const url = `${ root }${ route }`;
	if ( ! query ) {
		return url;
	}
	return `${ url }${ url.includes( '?' ) ? '&' : '?' }${ query }`;
}

/**
 * Whether a URL is on the current origin.
 *
 * @param {string} url URL.
 * @return {boolean} True when same-origin.
 */
function isSameOrigin( url ) {
	try {
		const target = new URL( url, window.location.href );
		return target.origin === window.location.origin;
	} catch {
		return false;
	}
}

/**
 * tus HttpResponse backed by a fetch Response (body read eagerly because the
 * tus interface is synchronous).
 */
class FetchResponse {
	/**
	 * @param {Response} response Fetch response.
	 * @param {string}   body     Response text.
	 */
	constructor( response, body ) {
		this._response = response;
		this._body = body;
	}

	getStatus() {
		return this._response.status;
	}

	getHeader( header ) {
		const value = this._response.headers.get( header );
		return value === null ? undefined : value;
	}

	getBody() {
		return this._body;
	}

	getUnderlyingObject() {
		return this._response;
	}
}

/**
 * tus HttpRequest that sends the creation request through apiFetch.
 */
class ApiFetchRequest {
	/**
	 * @param {string} method HTTP method.
	 * @param {string} url    Absolute URL tus thinks it is calling.
	 * @param {string} path   REST path for apiFetch.
	 */
	constructor( method, url, path ) {
		this._method = method;
		this._url = url;
		this._path = path;
		this._headers = {};
		this._controller =
			typeof AbortController !== 'undefined'
				? new AbortController()
				: null;
	}

	getMethod() {
		return this._method;
	}

	getURL() {
		return this._url;
	}

	setHeader( header, value ) {
		this._headers[ header ] = value;
	}

	getHeader( header ) {
		return this._headers[ header ];
	}

	removeHeader( header ) {
		delete this._headers[ header ];
	}

	setProgressHandler() {
		// The creation request has no body; nothing to report.
	}

	async send( body = null ) {
		const headers = { ...this._headers };
		// apiFetch's nonce middleware adds X-WP-Nonce when registered (wp-admin,
		// editor). Elsewhere fall back to a localized nonce.
		if ( ! apiFetch.nonceMiddleware ) {
			const nonce = getRestNonce();
			if ( nonce && ! headers[ 'X-WP-Nonce' ] ) {
				headers[ 'X-WP-Nonce' ] = nonce;
			}
		}

		let response;
		try {
			response = await apiFetch( {
				path: this._path,
				method: this._method,
				headers,
				body: body === null ? undefined : body,
				parse: false,
				signal: this._controller ? this._controller.signal : undefined,
			} );
		} catch ( error ) {
			// With parse:false apiFetch rejects with the raw Response on HTTP errors.
			if (
				error &&
				typeof error.status === 'number' &&
				error.headers &&
				typeof error.headers.get === 'function'
			) {
				response = error;
			} else {
				throw error instanceof Error
					? error
					: new Error(
							( error && error.message ) ||
								__(
									'Could not reach the upload endpoint.',
									'video-block-for-cloudflare'
								)
						);
			}
		}

		let text = '';
		try {
			text = await response.text();
		} catch {
			text = '';
		}
		return new FetchResponse( response, text );
	}

	abort() {
		if ( this._controller ) {
			this._controller.abort();
		}
		return Promise.resolve();
	}

	getUnderlyingObject() {
		return this._controller;
	}
}

/**
 * HttpStack routing the creation POST to apiFetch and everything else
 * (PATCH/HEAD/DELETE against Cloudflare) to the default XHR stack.
 */
class ProxyHttpStack {
	/**
	 * @param {string} endpoint Creation endpoint URL.
	 * @param {string} path     REST path for apiFetch.
	 */
	constructor( endpoint, path ) {
		this._endpoint = endpoint;
		this._path = path;
		this._fallback = new DefaultHttpStack();
	}

	createRequest( method, url ) {
		if ( url === this._endpoint && method === 'POST' ) {
			return new ApiFetchRequest( method, url, this._path );
		}
		return this._fallback.createRequest( method, url );
	}

	getName() {
		return 'VbfcProxyHttpStack';
	}
}

/**
 * Error used when an upload is aborted by the caller.
 *
 * @return {Error} Error with name AbortError.
 */
function abortError() {
	const error = new Error(
		__( 'The upload was cancelled.', 'video-block-for-cloudflare' )
	);
	error.name = 'AbortError';
	return error;
}

/**
 * Normalise a tus error into a readable Error.
 *
 * @param {Error} error tus error (possibly a DetailedError).
 * @return {Error} Error with a user-facing message.
 */
function normalizeTusError( error ) {
	const res = error && error.originalResponse;
	if ( res && typeof res.getBody === 'function' ) {
		try {
			const data = JSON.parse( res.getBody() || '{}' );
			if ( data && data.message ) {
				const wrapped = new Error( data.message );
				wrapped.code = data.code;
				wrapped.status = res.getStatus();
				wrapped.cause = error;
				return wrapped;
			}
		} catch {
			// Not JSON; fall through.
		}
		const status = res.getStatus();
		if ( status === 413 ) {
			return new Error(
				__(
					'The file is too large for Cloudflare Stream.',
					'video-block-for-cloudflare'
				)
			);
		}
		if ( status === 401 || status === 403 ) {
			return new Error(
				__(
					'You are not allowed to upload videos.',
					'video-block-for-cloudflare'
				)
			);
		}
	}
	return error instanceof Error
		? error
		: new Error( __( 'The upload failed.', 'video-block-for-cloudflare' ) );
}

/**
 * Upload a video file to Cloudflare Stream.
 *
 * @param {File}        file                    The video file.
 * @param {Object}      [options]               Options.
 * @param {number}      [options.privacy]       PRIVACY value (default site default).
 * @param {number}      [options.postId]        Post the upload belongs to.
 * @param {Function}    [options.onProgress]    ( pct, bytesUploaded, bytesTotal ).
 * @param {Function}    [options.onCreated]     ( { uid, attachmentId } ) once the server created the video.
 * @param {Function}    [options.onPause]       Called when paused.
 * @param {Function}    [options.onResume]      Called when resumed.
 * @param {AbortSignal} [options.signal]        Abort signal.
 * @param {boolean}     [options.deleteOnAbort] Delete the pending attachment on abort (default true).
 * @return {{uid: string, attachmentId: number, paused: boolean, pause: Function, resume: Function, abort: Function, promise: Promise<{uid: string, attachmentId: number, video: Object|null}>}} Upload handle.
 */
export function uploadVideo( file, options = {} ) {
	const {
		privacy = PRIVACY.SITE_DEFAULT,
		postId = 0,
		onProgress,
		onCreated,
		onPause,
		onResume,
		signal,
		deleteOnAbort = true,
	} = options;

	const state = {
		uid: '',
		attachmentId: 0,
		paused: false,
		aborted: false,
		finished: false,
		created: false,
	};

	let resolvePromise;
	let rejectPromise;
	const promise = new Promise( ( resolve, reject ) => {
		resolvePromise = resolve;
		rejectPromise = reject;
	} );

	const handle = {
		file,
		get uid() {
			return state.uid;
		},
		get attachmentId() {
			return state.attachmentId;
		},
		get paused() {
			return state.paused;
		},
		pause: () => {},
		resume: () => {},
		abort: () => Promise.resolve(),
		promise,
		upload: null,
	};

	const fail = ( error ) => {
		if ( state.finished ) {
			return;
		}
		state.finished = true;
		rejectPromise( error );
	};

	if ( ! file ) {
		fail(
			new Error( __( 'No file selected.', 'video-block-for-cloudflare' ) )
		);
		return handle;
	}

	if ( ! isAcceptedVideoFile( file ) ) {
		fail(
			new Error(
				sprintf(
					/* translators: %s: file name. */
					__(
						'“%s” is not a supported video file.',
						'video-block-for-cloudflare'
					),
					file.name || ''
				)
			)
		);
		return handle;
	}

	if ( signal && signal.aborted ) {
		state.aborted = true;
		fail( abortError() );
		return handle;
	}

	const setCreated = ( uid, attachmentId ) => {
		if ( uid ) {
			state.uid = String( uid ).toLowerCase();
		}
		if ( attachmentId ) {
			state.attachmentId = parseInt( attachmentId, 10 ) || 0;
		}
		if ( ! state.created && ( state.uid || state.attachmentId ) ) {
			state.created = true;
			if ( typeof onCreated === 'function' ) {
				onCreated( {
					uid: state.uid,
					attachmentId: state.attachmentId,
				} );
			}
		}
	};

	const reportProgress = ( bytesUploaded, bytesTotal ) => {
		if ( typeof onProgress !== 'function' ) {
			return;
		}
		const total = bytesTotal || file.size || 0;
		const pct = total
			? Math.min( 100, Math.round( ( bytesUploaded / total ) * 100 ) )
			: 0;
		onProgress( pct, bytesUploaded, total );
	};

	const finish = async () => {
		if ( state.finished ) {
			return;
		}
		let video = null;
		let completeError = null;
		if ( state.attachmentId ) {
			try {
				video = await completeUpload( state.attachmentId );
			} catch ( error ) {
				// The upload itself succeeded; the server will pick the video up
				// through webhooks / polling.
				completeError = error;
			}
		}
		state.finished = true;
		resolvePromise( {
			uid: state.uid,
			attachmentId: state.attachmentId,
			video,
			completeError,
		} );
	};

	const cleanupAbortedAttachment = () => {
		if ( deleteOnAbort && state.attachmentId ) {
			deleteVideo( state.attachmentId ).catch( () => {} );
		}
	};

	/* -------------------------------------------------------------------- */
	/* Fallback: basic POST upload when tus is not supported.               */
	/* -------------------------------------------------------------------- */
	if ( ! tusIsSupported ) {
		if ( file.size > MAX_BASIC_UPLOAD_BYTES ) {
			fail(
				new Error(
					__(
						'This browser does not support resumable uploads, which are required for files larger than 200 MB.',
						'video-block-for-cloudflare'
					)
				)
			);
			return handle;
		}
		let xhr = null;
		handle.abort = () => {
			state.aborted = true;
			if ( xhr ) {
				xhr.abort();
			}
			cleanupAbortedAttachment();
			fail( abortError() );
			return Promise.resolve();
		};
		requestDirectUpload( {
			name: file.name,
			size: file.size,
			privacy,
			postId,
		} )
			.then( ( target ) => {
				if ( state.aborted ) {
					return;
				}
				setCreated( target.uid, target.attachment_id );
				xhr = new window.XMLHttpRequest();
				xhr.open( 'POST', target.upload_url, true );
				xhr.upload.onprogress = ( event ) => {
					if ( event.lengthComputable ) {
						reportProgress( event.loaded, event.total );
					}
				};
				xhr.onload = () => {
					if ( xhr.status >= 200 && xhr.status < 300 ) {
						reportProgress( file.size, file.size );
						finish();
					} else {
						fail(
							new Error(
								__(
									'The upload failed.',
									'video-block-for-cloudflare'
								)
							)
						);
					}
				};
				xhr.onerror = () =>
					fail(
						new Error(
							__(
								'The upload failed because of a network error.',
								'video-block-for-cloudflare'
							)
						)
					);
				const body = new window.FormData();
				body.append( 'file', file, file.name );
				xhr.send( body );
			} )
			.catch( fail );
		if ( signal ) {
			signal.addEventListener( 'abort', () => handle.abort(), {
				once: true,
			} );
		}
		return handle;
	}

	/* -------------------------------------------------------------------- */
	/* tus upload through the proxy.                                         */
	/* -------------------------------------------------------------------- */
	const queryParams = new URLSearchParams();
	if ( privacy !== undefined && privacy !== null ) {
		queryParams.set( 'privacy', String( privacy ) );
	}
	if ( postId ) {
		queryParams.set( 'post_id', String( postId ) );
	}
	const query = queryParams.toString();
	const endpoint = joinRestUrl( getRestRoot(), TUS_PATH, query );
	const apiPath = `/${ TUS_PATH }${ query ? `?${ query }` : '' }`;

	const upload = new Upload( file, {
		endpoint,
		httpStack: new ProxyHttpStack( endpoint, apiPath ),
		chunkSize: TUS_CHUNK_SIZE,
		metadata: {
			name: file.name,
			filename: file.name,
			filetype: file.type || 'application/octet-stream',
		},
		removeFingerprintOnSuccess: true,
		retryDelays: [ 0, 1000, 3000, 5000, 10000 ],
		onBeforeRequest( req ) {
			// Never leak the WordPress nonce to the Cloudflare upload host.
			if (
				! isSameOrigin( req.getURL() ) &&
				req.getHeader( 'X-WP-Nonce' ) !== undefined
			) {
				if ( typeof req.removeHeader === 'function' ) {
					req.removeHeader( 'X-WP-Nonce' );
				} else {
					throw new Error(
						__(
							'Refusing to send WordPress credentials to a third-party upload host.',
							'video-block-for-cloudflare'
						)
					);
				}
			}
		},
		onAfterResponse( req, res ) {
			if (
				req.getMethod() !== 'POST' ||
				req.getURL() !== endpoint ||
				res.getStatus() < 200 ||
				res.getStatus() >= 300
			) {
				return;
			}
			let uid = res.getHeader( 'Stream-Media-Id' );
			let attachmentId = res.getHeader( 'X-VBFC-Attachment-Id' );
			if ( ! uid || ! attachmentId ) {
				try {
					const data = JSON.parse( res.getBody() || '{}' );
					uid = uid || data.uid;
					attachmentId = attachmentId || data.attachment_id;
				} catch {
					// Ignore malformed bodies; headers are authoritative.
				}
			}
			setCreated( uid, attachmentId );
		},
		onProgress( bytesUploaded, bytesTotal ) {
			reportProgress( bytesUploaded, bytesTotal );
		},
		onSuccess() {
			reportProgress( file.size, file.size );
			finish();
		},
		onError( error ) {
			if ( state.aborted ) {
				return;
			}
			fail( normalizeTusError( error ) );
		},
	} );

	handle.upload = upload;

	handle.pause = () => {
		if ( state.paused || state.finished ) {
			return;
		}
		state.paused = true;
		upload.abort( false ).catch( () => {} );
		if ( typeof onPause === 'function' ) {
			onPause();
		}
	};

	handle.resume = () => {
		if ( ! state.paused || state.finished ) {
			return;
		}
		state.paused = false;
		upload.start();
		if ( typeof onResume === 'function' ) {
			onResume();
		}
	};

	handle.abort = async () => {
		if ( state.finished ) {
			return;
		}
		state.aborted = true;
		try {
			await upload.abort( !! upload.url );
		} catch {
			// Cloudflare may not support termination; ignore.
		}
		cleanupAbortedAttachment();
		fail( abortError() );
	};

	if ( signal ) {
		signal.addEventListener( 'abort', () => handle.abort(), {
			once: true,
		} );
	}

	upload.start();

	return handle;
}

export default uploadVideo;

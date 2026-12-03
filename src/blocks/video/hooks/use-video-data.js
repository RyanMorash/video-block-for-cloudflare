/**
 * Load the canonical video object for the block's attachment and poll its
 * processing status until Cloudflare Stream reports it ready.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later) — useVideoData /
 * preview generation polling.
 */
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { getVideo, getVideoStatus } from '../../../shared/api';

const POLL_START = 3000;
const POLL_MAX = 10000;
const FINAL_ERROR = 'error';

/**
 * Hook.
 *
 * @param {number} id  Attachment ID.
 * @param {string} uid Stream UID (used to refetch after a trim swaps it).
 * @return {Object} `{ video, isLoading, error, isProcessing, refresh, setVideo }`.
 */
export default function useVideoData( id, uid ) {
	const [ video, setVideo ] = useState( null );
	const [ isLoading, setIsLoading ] = useState( !! id );
	const [ error, setError ] = useState( null );
	const [ revision, setRevision ] = useState( 0 );
	const mounted = useRef( true );

	useEffect( () => {
		mounted.current = true;
		return () => {
			mounted.current = false;
		};
	}, [] );

	// Full fetch when the attachment / uid changes or on demand.
	useEffect( () => {
		if ( ! id ) {
			setVideo( null );
			setIsLoading( false );
			setError( null );
			return;
		}
		let cancelled = false;
		setIsLoading( true );
		setError( null );
		Promise.resolve( getVideo( id ) )
			.then( ( result ) => {
				if ( ! cancelled ) {
					setVideo( result || null );
				}
			} )
			.catch( ( err ) => {
				if ( ! cancelled ) {
					setError( err );
				}
			} )
			.finally( () => {
				if ( ! cancelled ) {
					setIsLoading( false );
				}
			} );
		return () => {
			cancelled = true;
		};
	}, [ id, uid, revision ] );

	const isProcessing =
		!! video &&
		! video.ready &&
		video.status !== FINAL_ERROR &&
		( ! uid || video.uid === uid );

	// Poll status with a growing interval while processing.
	useEffect( () => {
		if ( ! id || ! isProcessing ) {
			return;
		}
		let cancelled = false;
		let timer;
		let delay = POLL_START;

		const poll = () => {
			Promise.resolve( getVideoStatus( id ) )
				.then( ( status ) => {
					if ( cancelled || ! status ) {
						return;
					}
					if ( status.ready ) {
						// Refetch the whole object (captions, dimensions, hls…).
						setRevision( ( value ) => value + 1 );
						return;
					}
					setVideo( ( current ) =>
						current ? { ...current, ...status } : current
					);
					if ( status.status === FINAL_ERROR ) {
						return;
					}
					delay = Math.min( POLL_MAX, Math.round( delay * 1.5 ) );
					timer = setTimeout( poll, delay );
				} )
				.catch( () => {
					if ( cancelled ) {
						return;
					}
					delay = POLL_MAX;
					timer = setTimeout( poll, delay );
				} );
		};

		timer = setTimeout( poll, delay );
		return () => {
			cancelled = true;
			clearTimeout( timer );
		};
	}, [ id, isProcessing ] );

	const refresh = useCallback(
		() => setRevision( ( value ) => value + 1 ),
		[]
	);

	return { video, isLoading, error, isProcessing, refresh, setVideo };
}

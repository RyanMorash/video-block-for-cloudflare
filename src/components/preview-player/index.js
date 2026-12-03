/**
 * PreviewPlayer: mounts the shared video.js player (src/player/create-player)
 * inside an editor / admin container. Works inside the iframed block editor
 * canvas because the player is created against the container's ownerDocument.
 *
 * Private videos get a short-lived playback token from the REST API.
 */
import { Spinner } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { createPlayer, disposePlayer } from '../../player/create-player';
import { getPlaybackToken } from '../../shared/api';
import { hlsUrl, thumbnailUrl } from '../../shared/url';

import './editor.scss';

/**
 * Build a minimal player config from props.
 *
 * @param {string} uid   Stream UID.
 * @param {Object} token Token response.
 * @param {Object} extra Extra config.
 * @return {Object} Config.
 */
function buildConfig( uid, token, extra ) {
	const hls =
		token?.hls || ( token?.token ? hlsUrl( token.token ) : hlsUrl( uid ) );
	const poster =
		extra.poster !== undefined
			? extra.poster
			: token?.poster ||
				thumbnailUrl( token?.token || uid, { height: 720 } );
	return {
		uid,
		postId: 0,
		needsToken: false,
		sources: [ { src: hls, type: 'application/x-mpegURL' } ],
		title: '',
		description: '',
		autoplay: false,
		controls: true,
		loop: false,
		muted: false,
		playsinline: true,
		preload: 'metadata',
		startTime: 0,
		tracks: [],
		chapters: null,
		showCaptions: false,
		playbackRates: [ 0.5, 0.75, 1, 1.25, 1.5, 2 ],
		download: null,
		qualityMenu: true,
		showTitle: false,
		previewOnHover: null,
		rating: '',
		i18n: {
			privateError: __(
				'This video is private and could not be loaded.',
				'video-block-for-cloudflare'
			),
		},
		...extra,
		poster,
	};
}

/**
 * Hook returning a playback token for private videos.
 *
 * @param {string}  uid       Stream UID.
 * @param {boolean} isPrivate Whether a token is needed.
 * @param {number}  postId    Post context.
 * @return {{token: Object|null, isLoading: boolean, error: *}} State.
 */
export function usePlaybackToken( uid, isPrivate, postId = 0 ) {
	const [ state, setState ] = useState( {
		token: null,
		isLoading: false,
		error: null,
	} );

	useEffect( () => {
		if ( ! uid || ! isPrivate ) {
			setState( { token: null, isLoading: false, error: null } );
			return;
		}
		let cancelled = false;
		let refreshTimer;
		const fetchToken = () => {
			setState( ( prev ) => ( { ...prev, isLoading: ! prev.token } ) );
			Promise.resolve( getPlaybackToken( uid, postId ) )
				.then( ( response ) => {
					if ( cancelled ) {
						return;
					}
					setState( {
						token: response || null,
						isLoading: false,
						error: null,
					} );
					// Refresh a minute before the token expires.
					const expires = Number( response?.expires ) || 0;
					if ( expires ) {
						const delay = Math.max(
							30,
							expires - Math.floor( Date.now() / 1000 ) - 60
						);
						refreshTimer = setTimeout( fetchToken, delay * 1000 );
					}
				} )
				.catch( ( error ) => {
					if ( ! cancelled ) {
						setState( { token: null, isLoading: false, error } );
					}
				} );
		};
		fetchToken();
		return () => {
			cancelled = true;
			clearTimeout( refreshTimer );
		};
	}, [ uid, isPrivate, postId ] );

	return state;
}

/**
 * PreviewPlayer component.
 *
 * @param {Object}   props            Props.
 * @param {string}   props.uid        Stream UID.
 * @param {boolean}  props.isPrivate  Whether the video requires a signed token.
 * @param {number}   props.postId     Post ID used for the token request.
 * @param {Object}   props.token      Token response managed by the parent. When this
 *                                    prop is defined (even null) the component does not fetch.
 * @param {*}        props.tokenError Token error managed by the parent.
 * @param {Object}   props.config     Player config overrides / full config.
 * @param {Function} props.onReady    Called with the video.js player.
 * @param {number}   props.ratio      Aspect ratio as height/width*100.
 * @param {string}   props.className  Extra class.
 * @return {Element} Player container.
 */
export default function PreviewPlayer( {
	uid,
	isPrivate = false,
	postId = 0,
	token: providedToken,
	tokenError: providedTokenError = null,
	config = {},
	onReady,
	ratio,
	className = '',
} ) {
	const containerRef = useRef();
	const playerRef = useRef( null );
	const onReadyRef = useRef( onReady );
	const [ status, setStatus ] = useState( 'loading' );
	// When the parent manages the token (prop defined, even null) do not fetch.
	const managed = providedToken !== undefined;
	const fetched = usePlaybackToken( uid, isPrivate && ! managed, postId );
	const token = managed ? providedToken : fetched.token;
	const tokenError = managed ? providedTokenError : fetched.error;
	const waitingForToken = isPrivate && ! token;

	onReadyRef.current = onReady;

	const configKey = JSON.stringify( config );

	useEffect( () => {
		const container = containerRef.current;
		if ( ! container || ! uid || waitingForToken ) {
			return;
		}
		const doc = container.ownerDocument || document;
		const holder = doc.createElement( 'div' );
		holder.className = 'vbfc-preview-player__holder';
		container.appendChild( holder );

		let disposed = false;
		setStatus( 'loading' );

		const playerConfig = buildConfig( uid, token, JSON.parse( configKey ) );

		Promise.resolve()
			.then( () => createPlayer( holder, playerConfig, { doc } ) )
			.then( ( player ) => {
				if ( disposed ) {
					disposePlayer( player );
					return;
				}
				playerRef.current = player;
				setStatus( 'ready' );
				if ( player && typeof player.ready === 'function' ) {
					player.ready( () => onReadyRef.current?.( player ) );
				} else {
					onReadyRef.current?.( player );
				}
			} )
			.catch( () => {
				if ( ! disposed ) {
					setStatus( 'error' );
				}
			} );

		return () => {
			disposed = true;
			if ( playerRef.current ) {
				try {
					disposePlayer( playerRef.current );
				} catch {
					// The player may already be gone with its element.
				}
				playerRef.current = null;
			}
			if ( holder.parentNode ) {
				holder.parentNode.removeChild( holder );
			}
		};
	}, [ uid, token, waitingForToken, configKey ] );

	const style = ratio > 0 ? { aspectRatio: `100 / ${ ratio }` } : undefined;

	return (
		<div
			className={ `vbfc-preview-player ${ className }`.trim() }
			style={ style }
		>
			<div
				ref={ containerRef }
				className="vbfc-preview-player__container"
			/>
			{ status === 'loading' && ! ( waitingForToken && tokenError ) && (
				<div className="vbfc-preview-player__loading">
					<Spinner />
				</div>
			) }
			{ ( status === 'error' || ( waitingForToken && tokenError ) ) && (
				<div className="vbfc-preview-player__error" role="alert">
					{ __(
						'The video preview could not be loaded.',
						'video-block-for-cloudflare'
					) }
				</div>
			) }
		</div>
	);
}

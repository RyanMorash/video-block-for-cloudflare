/**
 * Video preview for the details screen, using the shared video.js player
 * (U4 `createPlayer`). Private videos fetch a short-lived playback token.
 */

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { useEffect, useRef, useState } from '@wordpress/element';
import { Spinner } from '@wordpress/components';

/**
 * Internal dependencies
 */
import { createPlayer, disposePlayer } from '../../player/create-player';
import { getPlaybackToken } from '../../shared/api';
import { restUrl } from '../config';
import { errorMessage } from '../utils';

function buildTracks( video ) {
	return ( video.captions || [] )
		.filter( ( track ) => ! track.status || track.status === 'ready' )
		.map( ( track ) => ( {
			src: restUrl(
				`captions/${ video.uid }/${ encodeURIComponent( track.language ) }.vtt`
			),
			kind: 'captions',
			srclang: track.language,
			label: track.label || track.language,
			default: false,
		} ) );
}

/**
 * @param {Object} props       Props.
 * @param {Object} props.video Canonical video object.
 * @return {Element} Player container.
 */
export default function PreviewPlayer( { video } ) {
	const containerRef = useRef();
	const [ state, setState ] = useState( { loading: true, error: '' } );
	const tracksKey = JSON.stringify(
		( video.captions || [] ).map( ( t ) => [ t.language, t.status ] )
	);
	const chaptersKey = JSON.stringify( video.chapters || [] );

	useEffect( () => {
		const container = containerRef.current;
		if ( ! container || ! video.uid ) {
			return;
		}
		let cancelled = false;
		let player = null;
		const mount = document.createElement( 'div' );
		mount.className = 'vbfc-preview-player__mount';
		container.appendChild( mount );
		setState( { loading: true, error: '' } );

		( async () => {
			try {
				const hls = video.hls;
				let poster = video.poster;
				const tokenized = !! ( video.is_private || ! hls );
				let prefetched = null;
				if ( tokenized ) {
					// Fetch the first token here so failures surface in the
					// preview overlay and the poster is known up front.
					prefetched = await getPlaybackToken( video.uid, 0 );
					poster =
						prefetched.poster || prefetched.thumbnail || poster;
				}
				if ( cancelled ) {
					return;
				}
				// Signed tokens expire (token_ttl). Let createPlayer own the
				// token so its refresh-on-error path re-signs the stream when
				// a long-open details page hits an expired manifest/segment.
				// The first request reuses the prefetched token; later ones
				// (refreshes) fetch a fresh token.
				const fetchToken = ( uid ) => {
					if ( prefetched ) {
						const data = prefetched;
						prefetched = null;
						return Promise.resolve( data );
					}
					return getPlaybackToken( uid, 0 );
				};
				const config = {
					uid: video.uid,
					postId: 0,
					needsToken: tokenized,
					sources:
						! tokenized && hls
							? [ { src: hls, type: 'application/x-mpegURL' } ]
							: [],
					poster: poster || '',
					title: video.title || '',
					description: video.description || '',
					autoplay: false,
					controls: true,
					loop: false,
					muted: false,
					playsinline: true,
					preload: 'metadata',
					startTime: 0,
					tracks: buildTracks( video ),
					chapters:
						video.chapters && video.chapters.length
							? restUrl( `chapters/${ video.uid }.vtt` )
							: null,
					showCaptions: false,
					playbackRates: [ 0.5, 0.75, 1, 1.25, 1.5, 2 ],
					download: null,
					qualityMenu: true,
					showTitle: false,
					previewOnHover: null,
					rating: video.rating || '',
					i18n: {},
				};
				player = await Promise.resolve(
					createPlayer(
						mount,
						config,
						tokenized
							? { doc: document, fetchToken }
							: { doc: document }
					)
				);
				if ( cancelled ) {
					disposePlayer( player );
					player = null;
					return;
				}
				setState( { loading: false, error: '' } );
			} catch ( error ) {
				if ( ! cancelled ) {
					setState( {
						loading: false,
						error: errorMessage(
							error,
							__(
								'The preview could not be loaded.',
								'video-block-for-cloudflare'
							)
						),
					} );
				}
			}
		} )();

		return () => {
			cancelled = true;
			if ( player ) {
				try {
					disposePlayer( player );
				} catch {
					// Ignore dispose errors.
				}
			}
			if ( mount.parentNode ) {
				mount.parentNode.removeChild( mount );
			}
		};
		// Re-create the player only when playback-relevant fields change.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [
		video.uid,
		video.hls,
		video.poster,
		video.is_private,
		video.title,
		video.description,
		video.rating,
		tracksKey,
		chaptersKey,
	] );

	const ratio =
		video.width && video.height
			? `${ video.width } / ${ video.height }`
			: '16 / 9';

	return (
		<div className="vbfc-preview-player" style={ { aspectRatio: ratio } }>
			<div
				ref={ containerRef }
				className="vbfc-preview-player__container"
			/>
			{ state.loading && (
				<div className="vbfc-preview-player__overlay">
					<Spinner />
				</div>
			) }
			{ state.error && (
				<div className="vbfc-preview-player__overlay is-error">
					{ state.error }
				</div>
			) }
		</div>
	);
}

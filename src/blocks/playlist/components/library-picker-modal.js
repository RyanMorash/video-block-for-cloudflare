/**
 * Modal for picking Cloudflare Stream videos from the media library
 * (`/wp/v2/media?vbfc_only=1`), with search, multi-select and paging.
 */

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	CheckboxControl,
	Modal,
	Notice,
	SearchControl,
	Spinner,
} from '@wordpress/components';
import { useDebounce } from '@wordpress/compose';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { addQueryArgs } from '@wordpress/url';

/**
 * Internal dependencies
 */
import { formatDuration } from '../../../shared/format';
import { thumbnailUrl } from '../../../shared/url';
import { cacheVideos } from '../hooks/use-video-metadata';
import { entryFromVideo, videoFromMediaItem } from '../utils';

const PER_PAGE = 30;

/**
 * Status line for a library row.
 *
 * @param {Object} video Canonical video object.
 * @return {string} Status text ('' when ready).
 */
function statusLabel( video ) {
	if ( video.ready || video.status === 'ready' ) {
		return '';
	}
	if ( video.status === 'error' ) {
		return __( 'Processing failed', 'video-block-for-cloudflare' );
	}
	if ( video.status === 'pendingupload' ) {
		return __( 'Waiting for upload', 'video-block-for-cloudflare' );
	}
	const pct = Math.round( Number( video.pct ) || 0 );
	return pct > 0
		? sprintf(
				/* translators: %d: processing percentage. */
				__( 'Processing %d%%', 'video-block-for-cloudflare' ),
				pct
			)
		: __( 'Processing…', 'video-block-for-cloudflare' );
}

/**
 * @param {Object}        props
 * @param {Array<string>} props.existingUids Uids already in the playlist.
 * @param {Function}      props.onSelect     Called with entries to append.
 * @param {Function}      props.onClose      Close callback.
 * @return {Element} Modal.
 */
export default function LibraryPickerModal( {
	existingUids = [],
	onSelect,
	onClose,
} ) {
	const [ search, setSearch ] = useState( '' );
	const [ query, setQuery ] = useState( '' );
	const [ items, setItems ] = useState( [] );
	const [ page, setPage ] = useState( 1 );
	const [ totalPages, setTotalPages ] = useState( 1 );
	const [ total, setTotal ] = useState( 0 );
	const [ isLoading, setIsLoading ] = useState( true );
	const [ error, setError ] = useState( '' );
	const [ selected, setSelected ] = useState( [] );
	const requestId = useRef( 0 );

	const debouncedSetQuery = useDebounce( setQuery, 350 );

	const load = useCallback( ( nextQuery, nextPage ) => {
		const id = ++requestId.current;
		setIsLoading( true );
		setError( '' );
		apiFetch( {
			path: addQueryArgs( '/wp/v2/media', {
				vbfc_only: 1,
				per_page: PER_PAGE,
				page: nextPage,
				orderby: nextQuery ? 'relevance' : 'date',
				order: 'desc',
				search: nextQuery || undefined,
				_fields: 'id,title,date,vbfc',
			} ),
			parse: false,
		} )
			.then( async ( response ) => {
				const data = await response.json();
				if ( id !== requestId.current ) {
					return;
				}
				const videos = ( Array.isArray( data ) ? data : [] )
					.map( videoFromMediaItem )
					.filter( Boolean );
				cacheVideos( videos );
				setItems( ( current ) =>
					nextPage === 1 ? videos : [ ...current, ...videos ]
				);
				setPage( nextPage );
				setTotalPages(
					Number( response.headers?.get( 'X-WP-TotalPages' ) ) || 1
				);
				setTotal(
					Number( response.headers?.get( 'X-WP-Total' ) ) ||
						videos.length
				);
			} )
			.catch( ( err ) => {
				if ( id !== requestId.current ) {
					return;
				}
				// An out-of-range page answers 400; treat as the end of the list.
				if ( err?.code === 'rest_post_invalid_page_number' ) {
					setTotalPages( nextPage - 1 );
					return;
				}
				setError(
					err?.message ||
						__(
							'The media library could not be loaded.',
							'video-block-for-cloudflare'
						)
				);
			} )
			.finally( () => {
				if ( id === requestId.current ) {
					setIsLoading( false );
				}
			} );
	}, [] );

	useEffect( () => {
		load( query, 1 );
	}, [ query, load ] );

	const toggle = ( video, checked ) => {
		setSelected( ( current ) =>
			checked
				? [ ...current.filter( ( v ) => v.uid !== video.uid ), video ]
				: current.filter( ( v ) => v.uid !== video.uid )
		);
	};

	const confirm = () => {
		const entries = selected.map( entryFromVideo ).filter( Boolean );
		if ( entries.length ) {
			onSelect( entries );
		}
		onClose();
	};

	const isSelected = ( uid ) => selected.some( ( v ) => v.uid === uid );

	return (
		<Modal
			title={ __(
				'Add videos from your library',
				'video-block-for-cloudflare'
			) }
			onRequestClose={ onClose }
			className="vbfc-playlist-picker"
			size="medium"
		>
			<SearchControl
				__nextHasNoMarginBottom
				label={ __( 'Search videos', 'video-block-for-cloudflare' ) }
				value={ search }
				onChange={ ( next ) => {
					setSearch( next );
					debouncedSetQuery( next.trim() );
				} }
			/>

			{ error && (
				<Notice
					status="error"
					isDismissible={ false }
					className="vbfc-playlist-editor__notice"
				>
					{ error }
				</Notice>
			) }

			<div
				className="vbfc-playlist-picker__results"
				aria-busy={ isLoading }
			>
				{ ! isLoading && ! error && items.length === 0 && (
					<p className="vbfc-playlist-picker__empty">
						{ query
							? __(
									'No videos match your search.',
									'video-block-for-cloudflare'
								)
							: __(
									'Your Cloudflare Stream library is empty. Upload a video with the Cloudflare Stream Video block or from Media → Cloudflare Stream.',
									'video-block-for-cloudflare'
								) }
					</p>
				) }

				{ items.length > 0 && (
					<ul className="vbfc-playlist-picker__list">
						{ items.map( ( video ) => {
							const poster =
								video.poster ||
								( video.is_private
									? ''
									: thumbnailUrl( video.uid, {
											height: 90,
										} ) );
							const status = statusLabel( video );
							const inPlaylist = existingUids.includes(
								video.uid
							);
							const duration =
								Number( video.duration ) > 0
									? formatDuration( Number( video.duration ) )
									: '';
							return (
								<li
									key={ `${ video.id }-${ video.uid }` }
									className={
										isSelected( video.uid )
											? 'vbfc-playlist-picker__item is-selected'
											: 'vbfc-playlist-picker__item'
									}
								>
									<CheckboxControl
										__nextHasNoMarginBottom
										className="vbfc-playlist-picker__check"
										label={
											<span className="vbfc-playlist-picker__label">
												<span className="vbfc-playlist-editor__row-thumb">
													{ poster && (
														<img
															src={ poster }
															alt=""
															loading="lazy"
														/>
													) }
												</span>
												<span className="vbfc-playlist-editor__row-body">
													<span className="vbfc-playlist-editor__row-title">
														{ video.title ||
															video.uid }
													</span>
													<span className="vbfc-playlist-editor__row-meta">
														{ [
															duration,
															video.is_private
																? __(
																		'Private',
																		'video-block-for-cloudflare'
																	)
																: '',
															status,
															inPlaylist
																? __(
																		'In playlist',
																		'video-block-for-cloudflare'
																	)
																: '',
														]
															.filter( Boolean )
															.join( ' · ' ) }
													</span>
												</span>
											</span>
										}
										checked={ isSelected( video.uid ) }
										onChange={ ( checked ) =>
											toggle( video, checked )
										}
									/>
								</li>
							);
						} ) }
					</ul>
				) }

				{ isLoading && (
					<div className="vbfc-playlist-picker__loading">
						<Spinner />
					</div>
				) }

				{ ! isLoading && page < totalPages && (
					<div className="vbfc-playlist-picker__more">
						<Button
							variant="secondary"
							onClick={ () => load( query, page + 1 ) }
						>
							{ sprintf(
								/* translators: 1: number of videos shown. 2: total number of videos. */
								__(
									'Load more (%1$d of %2$d)',
									'video-block-for-cloudflare'
								),
								items.length,
								total
							) }
						</Button>
					</div>
				) }
			</div>

			<div className="vbfc-playlist-picker__footer">
				<Button variant="tertiary" onClick={ onClose }>
					{ __( 'Cancel', 'video-block-for-cloudflare' ) }
				</Button>
				<Button
					variant="primary"
					disabled={ selected.length === 0 }
					accessibleWhenDisabled
					onClick={ confirm }
				>
					{ selected.length
						? sprintf(
								/* translators: %d: number of selected videos. */
								_n(
									'Add %d video',
									'Add %d videos',
									selected.length,
									'video-block-for-cloudflare'
								),
								selected.length
							)
						: __( 'Add videos', 'video-block-for-cloudflare' ) }
				</Button>
			</div>
		</Modal>
	);
}

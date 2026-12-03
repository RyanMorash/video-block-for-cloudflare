/**
 * Sidebar playlist manager: ordered rows with thumbnail, title and meta;
 * reorder by drag and drop or keyboard (↑/↓ on the handle), remove with ×,
 * filter box for long playlists.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later):
 * projects/packages/videopress/src/client/block-editor/blocks/playlist/edit.tsx
 */

/**
 * WordPress dependencies
 */
import { Button, TextControl } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	chevronDown,
	chevronUp,
	closeSmall,
	dragHandle,
	Icon,
	lock,
} from '@wordpress/icons';

/**
 * Internal dependencies
 */
import {
	formatRuntime,
	formatTimecode,
	LONG_PLAYLIST_THRESHOLD,
	resolutionLabel,
} from '../utils';

/**
 * Meta line of a row: "1080p · 12:04 · Processing".
 *
 * @param {Object} data Display data.
 * @return {string} Meta line.
 */
function metaLine( data ) {
	return [
		resolutionLabel( data.height ),
		formatTimecode( data.duration ),
		data.known && ! data.ready && data.status !== 'error'
			? __( 'Processing', 'video-block-for-cloudflare' )
			: '',
		data.status === 'error'
			? __( 'Processing failed', 'video-block-for-cloudflare' )
			: '',
		data.isPrivate ? __( 'Private', 'video-block-for-cloudflare' ) : '',
	]
		.filter( Boolean )
		.join( ' · ' );
}

/**
 * @param {Object}   props
 * @param {Array}    props.entries     Entries `[{uid,title}]`.
 * @param {Object}   props.metadata    Map uid → display data.
 * @param {Function} props.onMove      ( from, to ) reorder callback; omit for read-only.
 * @param {Function} props.onRemove    ( index ) remove callback; omit for read-only.
 * @param {boolean}  props.isResolving Whether metadata is still loading.
 * @return {Element} List.
 */
export default function EntriesList( {
	entries,
	metadata,
	onMove,
	onRemove,
	isResolving = false,
} ) {
	const [ filter, setFilter ] = useState( '' );
	const [ dragIndex, setDragIndex ] = useState( null );
	const [ dropIndex, setDropIndex ] = useState( null );

	const editable =
		typeof onMove === 'function' && typeof onRemove === 'function';
	const isLong = entries.length > LONG_PLAYLIST_THRESHOLD;
	const isFiltering = isLong && filter.trim() !== '';
	const runtimeSeconds = entries.reduce(
		( sum, entry ) => sum + ( metadata[ entry.uid ]?.duration || 0 ),
		0
	);
	const allDurationsKnown = entries.every(
		( entry ) => metadata[ entry.uid ]?.duration > 0
	);
	const runtime = formatRuntime( runtimeSeconds );

	const titleOf = ( entry ) =>
		metadata[ entry.uid ]?.title || entry.title || entry.uid;

	const rows = entries
		.map( ( entry, index ) => ( { entry, index } ) )
		.filter( ( { entry } ) => {
			if ( ! isFiltering ) {
				return true;
			}
			return `${ titleOf( entry ) } ${ entry.uid }`
				.toLowerCase()
				.includes( filter.trim().toLowerCase() );
		} );

	const resetDrag = () => {
		setDragIndex( null );
		setDropIndex( null );
	};

	return (
		<div className="vbfc-playlist-editor__list">
			<div className="vbfc-playlist-editor__list-summary">
				<span>
					{ sprintf(
						/* translators: %d: number of videos in the playlist. */
						_n(
							'%d video',
							'%d videos',
							entries.length,
							'video-block-for-cloudflare'
						),
						entries.length
					) }
				</span>
				{ runtime && (
					<span className="vbfc-playlist-editor__list-runtime">
						{ allDurationsKnown
							? runtime
							: sprintf(
									/* translators: %s: total runtime of the videos with a known duration. */
									__(
										'at least %s',
										'video-block-for-cloudflare'
									),
									runtime
								) }
					</span>
				) }
			</div>

			{ isLong && (
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __(
						'Filter videos',
						'video-block-for-cloudflare'
					) }
					hideLabelFromVision
					placeholder={ sprintf(
						/* translators: %d: number of videos in the playlist. */
						__( 'Filter %d videos', 'video-block-for-cloudflare' ),
						entries.length
					) }
					value={ filter }
					onChange={ setFilter }
				/>
			) }

			<ol
				className="vbfc-playlist-editor__rows"
				aria-label={ __(
					'Playlist videos',
					'video-block-for-cloudflare'
				) }
				aria-busy={ isResolving }
			>
				{ rows.map( ( { entry, index } ) => {
					const data = metadata[ entry.uid ] || {};
					const title = titleOf( entry );
					const meta = metaLine( data );
					const classes = [ 'vbfc-playlist-editor__row' ];
					if ( dragIndex === index ) {
						classes.push( 'is-dragging' );
					}
					if (
						dropIndex === index &&
						dragIndex !== null &&
						dragIndex !== index
					) {
						classes.push( 'is-drop-target' );
					}
					const canDrag =
						editable && ! isFiltering && entries.length > 1;

					return (
						<li
							key={ `${ entry.uid }-${ index }` }
							className={ classes.join( ' ' ) }
							draggable={ canDrag }
							onDragStart={
								canDrag
									? ( event ) => {
											setDragIndex( index );
											event.dataTransfer.effectAllowed =
												'move';
											event.dataTransfer.setData(
												'text/plain',
												String( index )
											);
										}
									: undefined
							}
							onDragOver={
								canDrag
									? ( event ) => {
											event.preventDefault();
											event.dataTransfer.dropEffect =
												'move';
											if (
												dragIndex !== null &&
												dragIndex !== index
											) {
												setDropIndex( index );
											}
										}
									: undefined
							}
							onDragLeave={
								canDrag
									? () =>
											setDropIndex( ( current ) =>
												current === index
													? null
													: current
											)
									: undefined
							}
							onDrop={
								canDrag
									? ( event ) => {
											event.preventDefault();
											if ( dragIndex !== null ) {
												onMove( dragIndex, index );
											}
											resetDrag();
										}
									: undefined
							}
							onDragEnd={ canDrag ? resetDrag : undefined }
						>
							{ canDrag && (
								<Button
									className="vbfc-playlist-editor__row-handle"
									icon={
										<Icon icon={ dragHandle } size={ 16 } />
									}
									label={ sprintf(
										/* translators: %s: title (or ID) of the video. */
										__(
											'Reorder “%s”. Press up or down to move it.',
											'video-block-for-cloudflare'
										),
										title
									) }
									onKeyDown={ ( event ) => {
										if ( event.key === 'ArrowUp' ) {
											event.preventDefault();
											onMove( index, index - 1 );
										} else if (
											event.key === 'ArrowDown'
										) {
											event.preventDefault();
											onMove( index, index + 1 );
										}
									} }
								/>
							) }
							{ ( isLong || ! editable ) && (
								<span className="vbfc-playlist-editor__row-number">
									{ String( index + 1 ).padStart( 2, '0' ) }
								</span>
							) }
							<span className="vbfc-playlist-editor__row-thumb">
								{ data.poster && (
									<img
										src={ data.poster }
										alt=""
										loading="lazy"
										onError={ ( event ) => {
											event.currentTarget.style.visibility =
												'hidden';
										} }
									/>
								) }
								{ data.isPrivate && ! data.poster && (
									<Icon
										className="vbfc-playlist-editor__row-lock"
										icon={ lock }
										size={ 16 }
									/>
								) }
							</span>
							<span className="vbfc-playlist-editor__row-body">
								<span
									className="vbfc-playlist-editor__row-title"
									title={ title }
								>
									{ title }
								</span>
								{ meta && (
									<span className="vbfc-playlist-editor__row-meta">
										{ meta }
									</span>
								) }
							</span>
							{ editable && (
								<span className="vbfc-playlist-editor__row-actions">
									{ canDrag && (
										<>
											<Button
												className="vbfc-playlist-editor__row-move"
												size="small"
												icon={ chevronUp }
												label={ __(
													'Move up',
													'video-block-for-cloudflare'
												) }
												disabled={ index === 0 }
												accessibleWhenDisabled
												onClick={ () =>
													onMove( index, index - 1 )
												}
											/>
											<Button
												className="vbfc-playlist-editor__row-move"
												size="small"
												icon={ chevronDown }
												label={ __(
													'Move down',
													'video-block-for-cloudflare'
												) }
												disabled={
													index === entries.length - 1
												}
												accessibleWhenDisabled
												onClick={ () =>
													onMove( index, index + 1 )
												}
											/>
										</>
									) }
									<Button
										className="vbfc-playlist-editor__row-remove"
										size="small"
										icon={ closeSmall }
										label={ sprintf(
											/* translators: %s: title (or ID) of the video. */
											__(
												'Remove “%s” from the playlist',
												'video-block-for-cloudflare'
											),
											title
										) }
										onClick={ () => onRemove( index ) }
									/>
								</span>
							) }
						</li>
					);
				} ) }
			</ol>

			{ editable && entries.length > 1 && (
				<p className="vbfc-playlist-editor__help">
					{ __(
						'Drag to reorder, or focus a handle and press ↑ / ↓. × removes the video.',
						'video-block-for-cloudflare'
					) }
				</p>
			) }
		</div>
	);
}

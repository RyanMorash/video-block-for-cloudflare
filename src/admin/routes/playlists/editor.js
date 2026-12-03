/**
 * Playlist editor (#/playlists/:id, #/playlists/new): title, description,
 * ordered entries (add from library / by URL or ID, reorder, remove),
 * save and delete.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later).
 */

/**
 * External dependencies
 */
import { useQuery, useQueryClient } from '@tanstack/react-query';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	Card,
	CardBody,
	CardHeader,
	Flex,
	FlexBlock,
	FlexItem,
	Notice,
	Spinner,
	TextControl,
	TextareaControl,
} from '@wordpress/components';
import { useEffect, useMemo, useState } from '@wordpress/element';
import {
	chevronUp,
	chevronDown,
	close,
	plus,
	video as videoIcon,
	Icon,
} from '@wordpress/icons';

/**
 * Internal dependencies
 */
import { getPlaylist, savePlaylist, deletePlaylist } from '../../../shared/api';
import { parseUidFromUrl, thumbnailUrl } from '../../../shared/url';
import { formatDuration } from '../../../shared/format';
import { Link, navigate, useNavigationGuard } from '../../router';
import useNotices from '../../hooks/use-notices';
import useBeforeUnload from '../../hooks/use-before-unload';
import LibraryPickerModal from '../../components/library-picker-modal';
import ConfirmModal from '../../components/confirm-modal';
import FetchError from '../../components/fetch-error';
import CopyButton from '../../components/copy-button';
import { PLAYLISTS_KEY, formatUpdated } from './index';

const EMPTY = { title: '', description: '', entries: [] };

function toForm( playlist ) {
	return {
		title: playlist?.title || '',
		description: playlist?.description || '',
		entries: ( playlist?.entries || [] )
			.filter( ( entry ) => entry && entry.uid )
			.map( ( entry ) => ( {
				uid: entry.uid,
				title: entry.title || '',
			} ) ),
	};
}

function EntryThumb( { entry, meta } ) {
	const src =
		meta?.thumbnail ||
		entry.poster ||
		( meta?.isPrivate || entry.is_private
			? ''
			: thumbnailUrl( entry.uid, { height: 90 } ) );
	const [ failed, setFailed ] = useState( false );
	return (
		<span className="vbfc-playlist-entry__thumb">
			{ src && ! failed ? (
				<img
					src={ src }
					alt=""
					loading="lazy"
					onError={ () => setFailed( true ) }
				/>
			) : (
				<Icon icon={ videoIcon } />
			) }
		</span>
	);
}

/**
 * @param {Object} props    Props.
 * @param {string} props.id Playlist ID ('' for new).
 * @return {Element} Editor.
 */
export default function PlaylistEditorScreen( { id } ) {
	const isNew = ! id;
	const queryClient = useQueryClient();
	const notices = useNotices();
	const [ form, setForm ] = useState( EMPTY );
	const [ saved, setSaved ] = useState( EMPTY );
	const [ meta, setMeta ] = useState( {} );
	const [ picking, setPicking ] = useState( false );
	const [ confirmDelete, setConfirmDelete ] = useState( false );
	const [ saving, setSaving ] = useState( false );
	const [ urlInput, setUrlInput ] = useState( '' );

	const { data, isLoading, isError, error, refetch } = useQuery( {
		queryKey: [ ...PLAYLISTS_KEY, id ],
		queryFn: () => getPlaylist( id ),
		enabled: ! isNew,
	} );

	useEffect( () => {
		if ( data ) {
			const next = toForm( data );
			setForm( next );
			setSaved( next );
			const enriched = {};
			( data.entries || [] ).forEach( ( entry ) => {
				if ( entry?.uid ) {
					enriched[ entry.uid ] = {
						title: entry.title,
						duration: entry.duration,
						thumbnail: entry.poster || '',
						isPrivate: !! entry.is_private,
					};
				}
			} );
			setMeta( ( prev ) => ( { ...prev, ...enriched } ) );
		}
	}, [ data ] );

	const isDirty = useMemo(
		() => JSON.stringify( form ) !== JSON.stringify( saved ),
		[ form, saved ]
	);
	useBeforeUnload( isDirty );
	useNavigationGuard(
		isDirty,
		__(
			'You have unsaved changes to this playlist. Leave without saving?',
			'video-block-for-cloudflare'
		)
	);

	const setField = ( key, value ) =>
		setForm( ( prev ) => ( { ...prev, [ key ]: value } ) );

	const move = ( index, delta ) => {
		setForm( ( prev ) => {
			const entries = [ ...prev.entries ];
			const target = index + delta;
			if ( target < 0 || target >= entries.length ) {
				return prev;
			}
			[ entries[ index ], entries[ target ] ] = [
				entries[ target ],
				entries[ index ],
			];
			return { ...prev, entries };
		} );
	};

	const remove = ( index ) =>
		setForm( ( prev ) => ( {
			...prev,
			entries: prev.entries.filter( ( _, i ) => i !== index ),
		} ) );

	const addRows = ( rows ) => {
		const existing = new Set( form.entries.map( ( e ) => e.uid ) );
		const additions = rows.filter(
			( row ) => row.uid && ! existing.has( row.uid )
		);
		setMeta( ( prev ) => {
			const next = { ...prev };
			additions.forEach( ( row ) => {
				next[ row.uid ] = {
					title: row.title,
					duration: row.duration,
					thumbnail: row.thumbnail,
					isPrivate: row.isPrivate,
				};
			} );
			return next;
		} );
		setForm( ( prev ) => ( {
			...prev,
			entries: [
				...prev.entries,
				...additions.map( ( row ) => ( {
					uid: row.uid,
					title: row.title || '',
				} ) ),
			],
		} ) );
	};

	const addByUrl = ( event ) => {
		event.preventDefault();
		const uid = parseUidFromUrl( urlInput.trim() );
		if ( ! uid ) {
			notices.error(
				__(
					'Enter a Cloudflare Stream URL or a 32-character video ID.',
					'video-block-for-cloudflare'
				)
			);
			return;
		}
		if ( form.entries.some( ( e ) => e.uid === uid ) ) {
			notices.info(
				__(
					'That video is already in the playlist.',
					'video-block-for-cloudflare'
				)
			);
			return;
		}
		addRows( [ { uid, title: '' } ] );
		setUrlInput( '' );
	};

	const onSave = async () => {
		setSaving( true );
		try {
			const payload = { ...form, title: form.title.trim() };
			if ( ! isNew ) {
				payload.id = id;
			}
			const result = await savePlaylist( payload );
			const next = toForm( result || payload );
			setForm( next );
			setSaved( next );
			queryClient.invalidateQueries( { queryKey: PLAYLISTS_KEY } );
			notices.success(
				__( 'Playlist saved.', 'video-block-for-cloudflare' )
			);
			if ( isNew && result?.id ) {
				navigate( `/playlists/${ result.id }`, {
					replace: true,
					force: true,
				} );
			}
		} catch ( e ) {
			notices.error( e );
		} finally {
			setSaving( false );
		}
	};

	const onDelete = async () => {
		try {
			await deletePlaylist( id );
			queryClient.invalidateQueries( { queryKey: PLAYLISTS_KEY } );
			notices.success(
				__( 'Playlist deleted.', 'video-block-for-cloudflare' )
			);
			navigate( '/playlists', { force: true } );
		} catch ( e ) {
			notices.error( e );
			setConfirmDelete( false );
		}
	};

	if ( ! isNew && isLoading ) {
		return (
			<div className="vbfc-screen vbfc-screen--loading">
				<Spinner />
			</div>
		);
	}

	if ( ! isNew && isError ) {
		return (
			<div className="vbfc-screen">
				<p className="vbfc-breadcrumb">
					<Link to="/playlists">
						{ __(
							'← Back to playlists',
							'video-block-for-cloudflare'
						) }
					</Link>
				</p>
				<FetchError error={ error } onRetry={ refetch } />
			</div>
		);
	}

	return (
		<div className="vbfc-screen vbfc-screen--playlist-editor">
			<div className="vbfc-details-header">
				<div className="vbfc-details-header__title">
					<p className="vbfc-breadcrumb">
						<Link to="/playlists">
							{ __( 'Playlists', 'video-block-for-cloudflare' ) }
						</Link>
						{ ' / ' }
					</p>
					<h2>
						{ form.title ||
							( isNew
								? __(
										'New playlist',
										'video-block-for-cloudflare'
									)
								: __(
										'(untitled)',
										'video-block-for-cloudflare'
									) ) }
					</h2>
				</div>
				<div className="vbfc-details-header__actions">
					{ ! isNew && (
						<Button
							variant="tertiary"
							isDestructive
							onClick={ () => setConfirmDelete( true ) }
							__next40pxDefaultSize
						>
							{ __( 'Delete', 'video-block-for-cloudflare' ) }
						</Button>
					) }
					<Button
						variant="primary"
						onClick={ onSave }
						isBusy={ saving }
						disabled={
							saving ||
							( ! isDirty && ! isNew ) ||
							! form.title.trim()
						}
						__next40pxDefaultSize
					>
						{ isNew
							? __(
									'Create playlist',
									'video-block-for-cloudflare'
								)
							: __( 'Save', 'video-block-for-cloudflare' ) }
					</Button>
				</div>
			</div>

			{ isDirty && ! isNew && (
				<Notice
					status="warning"
					isDismissible={ false }
					className="vbfc-unsaved"
				>
					{ __(
						'You have unsaved changes.',
						'video-block-for-cloudflare'
					) }
				</Notice>
			) }

			<div className="vbfc-details-layout">
				<div className="vbfc-details-layout__main">
					<Card>
						<CardHeader>
							<h2>
								{ sprintf(
									/* translators: %d: number of videos */
									__(
										'Videos (%d)',
										'video-block-for-cloudflare'
									),
									form.entries.length
								) }
							</h2>
							<Button
								variant="secondary"
								icon={ plus }
								onClick={ () => setPicking( true ) }
								size="compact"
							>
								{ __(
									'Add from library',
									'video-block-for-cloudflare'
								) }
							</Button>
						</CardHeader>
						<CardBody>
							{ form.entries.length ? (
								<ol className="vbfc-playlist-entries">
									{ form.entries.map( ( entry, index ) => {
										const info = meta[ entry.uid ] || {};
										return (
											<li
												key={ entry.uid }
												className="vbfc-playlist-entry"
											>
												<span className="vbfc-playlist-entry__index">
													{ index + 1 }
												</span>
												<EntryThumb
													entry={ entry }
													meta={ info }
												/>
												<span className="vbfc-playlist-entry__text">
													<strong>
														{ entry.title ||
															info.title ||
															entry.uid }
													</strong>
													<small>
														{ info.duration > 0
															? formatDuration(
																	info.duration
																) + ' · '
															: '' }
														<code>
															{ entry.uid }
														</code>
													</small>
												</span>
												<span className="vbfc-playlist-entry__actions">
													<Button
														icon={ chevronUp }
														label={ __(
															'Move up',
															'video-block-for-cloudflare'
														) }
														size="small"
														disabled={ index === 0 }
														onClick={ () =>
															move( index, -1 )
														}
													/>
													<Button
														icon={ chevronDown }
														label={ __(
															'Move down',
															'video-block-for-cloudflare'
														) }
														size="small"
														disabled={
															index ===
															form.entries
																.length -
																1
														}
														onClick={ () =>
															move( index, 1 )
														}
													/>
													<Button
														icon={ close }
														label={ __(
															'Remove from playlist',
															'video-block-for-cloudflare'
														) }
														size="small"
														isDestructive
														onClick={ () =>
															remove( index )
														}
													/>
												</span>
											</li>
										);
									} ) }
								</ol>
							) : (
								<p className="vbfc-help">
									{ __(
										'This playlist is empty. Add videos from your library.',
										'video-block-for-cloudflare'
									) }
								</p>
							) }
							<form
								onSubmit={ addByUrl }
								className="vbfc-playlist-add-url"
							>
								<Flex align="flex-end">
									<FlexBlock>
										<TextControl
											label={ __(
												'Add by Stream URL or video ID',
												'video-block-for-cloudflare'
											) }
											value={ urlInput }
											onChange={ setUrlInput }
											__next40pxDefaultSize
											__nextHasNoMarginBottom
										/>
									</FlexBlock>
									<FlexItem>
										<Button
											type="submit"
											variant="secondary"
											disabled={ ! urlInput.trim() }
											__next40pxDefaultSize
										>
											{ __(
												'Add',
												'video-block-for-cloudflare'
											) }
										</Button>
									</FlexItem>
								</Flex>
							</form>
						</CardBody>
					</Card>
				</div>
				<aside className="vbfc-details-layout__side">
					<Card>
						<CardHeader>
							<h2>
								{ __(
									'Details',
									'video-block-for-cloudflare'
								) }
							</h2>
						</CardHeader>
						<CardBody>
							<TextControl
								label={ __(
									'Title',
									'video-block-for-cloudflare'
								) }
								value={ form.title }
								onChange={ ( value ) =>
									setField( 'title', value )
								}
								required
								__next40pxDefaultSize
								__nextHasNoMarginBottom
							/>
							<TextareaControl
								label={ __(
									'Description',
									'video-block-for-cloudflare'
								) }
								value={ form.description }
								onChange={ ( value ) =>
									setField( 'description', value )
								}
								rows={ 4 }
								__nextHasNoMarginBottom
							/>
							{ ! isNew && (
								<div className="vbfc-info-card__row">
									<dt>
										{ __(
											'Playlist ID',
											'video-block-for-cloudflare'
										) }
									</dt>
									<dd>
										<code>{ id }</code>{ ' ' }
										<CopyButton text={ id } />
									</dd>
								</div>
							) }
							{ ! isNew && data?.updated && (
								<p className="vbfc-help">
									{ sprintf(
										/* translators: %s: date */
										__(
											'Last updated %s',
											'video-block-for-cloudflare'
										),
										formatUpdated( data.updated )
									) }
								</p>
							) }
							<p className="vbfc-help">
								{ __(
									'Insert the “Cloudflare Stream Playlist” block in a post and choose this playlist to display it.',
									'video-block-for-cloudflare'
								) }
							</p>
						</CardBody>
					</Card>
				</aside>
			</div>

			{ picking && (
				<LibraryPickerModal
					exclude={ form.entries.map( ( e ) => e.uid ) }
					onClose={ () => setPicking( false ) }
					onSelect={ ( rows ) => {
						addRows( rows );
						setPicking( false );
					} }
				/>
			) }
			{ confirmDelete && (
				<ConfirmModal
					title={ __(
						'Delete playlist',
						'video-block-for-cloudflare'
					) }
					confirmLabel={ __(
						'Delete',
						'video-block-for-cloudflare'
					) }
					onConfirm={ onDelete }
					onClose={ () => setConfirmDelete( false ) }
				>
					<p>
						{ __(
							'Delete this playlist? Blocks using it will no longer show any videos. The videos themselves are not deleted.',
							'video-block-for-cloudflare'
						) }
					</p>
				</ConfirmModal>
			) }
		</div>
	);
}

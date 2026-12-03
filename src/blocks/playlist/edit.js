/**
 * Cloudflare Stream Playlist block — editor.
 *
 * The canvas is a live, read-only preview rendered by the same PHP callback
 * as the front end; every playlist operation (source, add, reorder, remove,
 * display options) lives in the block sidebar, as in VideoPress.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later):
 * projects/packages/videopress/src/client/block-editor/blocks/playlist/edit.tsx
 * and source-controls.tsx.
 */

/**
 * WordPress dependencies
 */
import {
	BlockControls,
	InspectorControls,
	useBlockProps,
} from '@wordpress/block-editor';
import {
	Button,
	ExternalLink,
	PanelBody,
	Placeholder,
	Spinner,
	TextControl,
	ToolbarButton,
	ToolbarGroup,
} from '@wordpress/components';
import { useDispatch } from '@wordpress/data';
import { useCallback, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { plus } from '@wordpress/icons';
import { store as noticesStore } from '@wordpress/notices';

/**
 * Internal dependencies
 */
import { savePlaylist } from '../../shared/api';
import AddVideoForm from './components/add-video-form';
import {
	PlaylistSettingsPanels,
	PlaylistStylesControls,
} from './components/display-settings';
import EntriesList from './components/entries-list';
import LibraryPickerModal from './components/library-picker-modal';
import NotConfiguredNotice from './components/not-configured-notice';
import ServerPreview from './components/server-preview';
import {
	PlaylistSourcePanel,
	SavedPlaylistSelect,
} from './components/source-controls';
import {
	rememberPlaylist,
	useSavedPlaylist,
} from './hooks/use-saved-playlists';
import useVideoMetadata from './hooks/use-video-metadata';
import { playlistIcon } from './icon';
import {
	dashboardUrl,
	isConfigured,
	moveEntry,
	sanitizeEntries,
} from './utils';
import './editor.scss';

const NO_ENTRIES = [];

/**
 * Playlist block edit component.
 *
 * @param {Object}   props               Block edit props.
 * @param {Object}   props.attributes    Block attributes.
 * @param {Function} props.setAttributes Attribute setter.
 * @return {Element} Edit UI.
 */
export default function PlaylistEdit( { attributes, setAttributes } ) {
	const source = attributes.source === 'index' ? 'index' : 'own';
	const configured = isConfigured();

	const entries = useMemo(
		() => sanitizeEntries( attributes.entries ),
		[ attributes.entries ]
	);

	const [ isPickerOpen, setIsPickerOpen ] = useState( false );
	const [ isSaving, setIsSaving ] = useState( false );

	const saved = useSavedPlaylist(
		source === 'index' ? attributes.playlistId || '' : ''
	);
	const savedEntries = saved.playlist?.entries || NO_ENTRIES;
	const listEntries = source === 'own' ? entries : savedEntries;
	const { metadata, isResolving } = useVideoMetadata( listEntries );

	const { createSuccessNotice, createErrorNotice } =
		useDispatch( noticesStore );

	const blockProps = useBlockProps( {
		className: 'vbfc-playlist-editor-block',
	} );

	/**
	 * Keep stored titles in step with the library whenever the list changes,
	 * so the server render has a sensible fallback title for each entry.
	 */
	const withFreshTitles = useCallback(
		( list ) =>
			list.map( ( entry ) => {
				const title = metadata[ entry.uid ]?.title || entry.title;
				return title ? { uid: entry.uid, title } : { uid: entry.uid };
			} ),
		[ metadata ]
	);

	const setEntries = ( list ) =>
		setAttributes( { entries: withFreshTitles( list ) } );

	const addEntries = ( newEntries ) => {
		if ( ! newEntries.length ) {
			return;
		}
		setAttributes( {
			entries: [ ...withFreshTitles( entries ), ...newEntries ],
		} );
	};

	const moveVideo = ( from, to ) => {
		const next = moveEntry( entries, from, to );
		if ( next !== entries ) {
			setEntries( next );
		}
	};

	const removeVideo = ( index ) => {
		setEntries( entries.filter( ( _, i ) => i !== index ) );
	};

	const copySavedEntries = () => {
		if ( ! saved.playlist ) {
			return;
		}
		setAttributes( {
			source: 'own',
			entries: withFreshTitles( saved.playlist.entries ),
			title: attributes.title || saved.playlist.title || '',
		} );
		createSuccessNotice(
			__(
				'The videos were copied into this block. Changes to the saved playlist no longer affect it.',
				'video-block-for-cloudflare'
			),
			{ type: 'snackbar' }
		);
	};

	const saveAsPlaylist = async () => {
		if ( isSaving || ! entries.length ) {
			return;
		}
		setIsSaving( true );
		try {
			const playlist = await savePlaylist( {
				title:
					attributes.title ||
					__( 'Untitled playlist', 'video-block-for-cloudflare' ),
				description: '',
				entries: withFreshTitles( entries ),
			} );
			if ( ! playlist?.id ) {
				throw new Error(
					__(
						'The playlist could not be saved.',
						'video-block-for-cloudflare'
					)
				);
			}
			rememberPlaylist( playlist );
			createSuccessNotice(
				sprintf(
					/* translators: %s: playlist title. */
					__(
						'Saved “%s” to your playlists.',
						'video-block-for-cloudflare'
					),
					playlist.title || attributes.title
				),
				{
					type: 'snackbar',
					actions: [
						{
							label: __(
								'Use saved playlist',
								'video-block-for-cloudflare'
							),
							onClick: () =>
								setAttributes( {
									source: 'index',
									playlistId: String( playlist.id ),
								} ),
						},
					],
				}
			);
		} catch ( err ) {
			createErrorNotice(
				err?.message ||
					__(
						'The playlist could not be saved.',
						'video-block-for-cloudflare'
					),
				{ type: 'snackbar' }
			);
		} finally {
			setIsSaving( false );
		}
	};

	const openPicker = () => setIsPickerOpen( true );

	const libraryButton = (
		<Button
			__next40pxDefaultSize
			variant="secondary"
			onClick={ openPicker }
		>
			{ __( 'Choose from library', 'video-block-for-cloudflare' ) }
		</Button>
	);

	const picker = isPickerOpen && (
		<LibraryPickerModal
			existingUids={ entries.map( ( entry ) => entry.uid ) }
			onSelect={ addEntries }
			onClose={ () => setIsPickerOpen( false ) }
		/>
	);

	const inspector = (
		<InspectorControls>
			<PlaylistSourcePanel
				attributes={ { ...attributes, entries } }
				setAttributes={ setAttributes }
				savedPlaylist={ saved.playlist }
				onCopyEntries={ copySavedEntries }
				onSaveAsPlaylist={ saveAsPlaylist }
				isSaving={ isSaving }
			/>

			<PanelBody
				title={ __( 'Playlist details', 'video-block-for-cloudflare' ) }
			>
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Title', 'video-block-for-cloudflare' ) }
					help={ __(
						'Shown as a heading above the playlist. Leave empty to hide it.',
						'video-block-for-cloudflare'
					) }
					value={ attributes.title || '' }
					onChange={ ( title ) => setAttributes( { title } ) }
				/>
			</PanelBody>

			{ source === 'own' && (
				<PanelBody
					title={ __( 'Add videos', 'video-block-for-cloudflare' ) }
				>
					{ ! configured && <NotConfiguredNotice /> }
					<AddVideoForm
						entries={ entries }
						onAdd={ addEntries }
						disabled={ ! configured }
					/>
					<p className="vbfc-playlist-editor__help">
						{ __(
							'Paste a Cloudflare Stream link or video ID. Title, thumbnail and duration are read from your library.',
							'video-block-for-cloudflare'
						) }
					</p>
					<div className="vbfc-playlist-editor__library">
						{ libraryButton }
					</div>
				</PanelBody>
			) }

			{ listEntries.length > 0 && (
				<PanelBody
					title={ __( 'Playlist', 'video-block-for-cloudflare' ) }
				>
					{ source === 'own' ? (
						<EntriesList
							entries={ entries }
							metadata={ metadata }
							isResolving={ isResolving }
							onMove={ moveVideo }
							onRemove={ removeVideo }
						/>
					) : (
						<>
							<EntriesList
								entries={ savedEntries }
								metadata={ metadata }
								isResolving={ isResolving }
							/>
							<p className="vbfc-playlist-editor__help">
								{ __(
									'These videos come from the saved playlist. Edit it in the dashboard, or copy the videos into this block to change them here.',
									'video-block-for-cloudflare'
								) }
							</p>
						</>
					) }
				</PanelBody>
			) }

			<PlaylistSettingsPanels
				attributes={ attributes }
				setAttributes={ setAttributes }
			/>
		</InspectorControls>
	);

	const controls = (
		<>
			{ inspector }
			<PlaylistStylesControls
				attributes={ attributes }
				setAttributes={ setAttributes }
			/>
			{ source === 'own' && (
				<BlockControls group="other">
					<ToolbarGroup>
						<ToolbarButton icon={ plus } onClick={ openPicker }>
							{ __( 'Add videos', 'video-block-for-cloudflare' ) }
						</ToolbarButton>
					</ToolbarGroup>
				</BlockControls>
			) }
			{ picker }
		</>
	);

	// Own videos, none picked yet: the "Build a playlist" placeholder.
	if ( source === 'own' && ! entries.length ) {
		return (
			<div { ...blockProps }>
				{ controls }
				<Placeholder
					className="vbfc-playlist-editor__placeholder-wrap"
					icon={ playlistIcon }
					label={ __(
						'Build a video playlist',
						'video-block-for-cloudflare'
					) }
					instructions={ __(
						'Paste a link, or pick videos already in your Cloudflare Stream library. Title, thumbnail and duration are read for you.',
						'video-block-for-cloudflare'
					) }
				>
					<div className="vbfc-playlist-editor__placeholder">
						{ ! configured && <NotConfiguredNotice /> }
						<AddVideoForm
							entries={ entries }
							onAdd={ addEntries }
							disabled={ ! configured }
						/>
						<div className="vbfc-playlist-editor__placeholder-divider">
							<span>
								{ __( 'or', 'video-block-for-cloudflare' ) }
							</span>
						</div>
						{ libraryButton }
						<Button
							variant="link"
							className="vbfc-playlist-editor__switch-source"
							onClick={ () =>
								setAttributes( { source: 'index' } )
							}
						>
							{ __(
								'Show a saved playlist instead',
								'video-block-for-cloudflare'
							) }
						</Button>
					</div>
				</Placeholder>
			</div>
		);
	}

	if ( source === 'index' ) {
		const playlistId = attributes.playlistId || '';
		let instructions = '';
		let showPicker = false;
		let isBusy = false;

		if ( ! playlistId ) {
			instructions = __(
				'Choose a playlist saved on this site. The block stays in sync with it.',
				'video-block-for-cloudflare'
			);
			showPicker = true;
		} else if ( saved.isLoading && ! saved.playlist ) {
			isBusy = true;
		} else if ( saved.notFound ) {
			instructions = __(
				'This playlist no longer exists. Pick another one.',
				'video-block-for-cloudflare'
			);
			showPicker = true;
		} else if ( saved.error && ! saved.playlist ) {
			instructions = saved.error;
			showPicker = true;
		} else if ( saved.playlist && ! saved.playlist.entries.length ) {
			instructions = __(
				'This playlist has no videos yet.',
				'video-block-for-cloudflare'
			);
		}

		if ( isBusy || instructions ) {
			const editUrl =
				playlistId && ! saved.notFound
					? dashboardUrl( `/playlists/${ playlistId }` )
					: '';
			return (
				<div { ...blockProps }>
					{ controls }
					<Placeholder
						icon={ playlistIcon }
						label={
							saved.playlist?.title ||
							__(
								'Saved video playlist',
								'video-block-for-cloudflare'
							)
						}
						instructions={ instructions }
					>
						{ isBusy && <Spinner /> }
						{ ! isBusy && (
							<div className="vbfc-playlist-editor__placeholder">
								{ showPicker && (
									<SavedPlaylistSelect
										value={ playlistId }
										onChange={ ( id ) =>
											setAttributes( { playlistId: id } )
										}
									/>
								) }
								{ editUrl && ! showPicker && (
									<ExternalLink href={ editUrl }>
										{ __(
											'Add videos in the dashboard',
											'video-block-for-cloudflare'
										) }
									</ExternalLink>
								) }
								<Button
									variant="link"
									className="vbfc-playlist-editor__switch-source"
									onClick={ () =>
										setAttributes( { source: 'own' } )
									}
								>
									{ __(
										'Pick videos instead',
										'video-block-for-cloudflare'
									) }
								</Button>
							</div>
						) }
					</Placeholder>
				</div>
			);
		}
	}

	return (
		<div { ...blockProps }>
			{ controls }
			<ServerPreview
				block="vbfc/playlist"
				attributes={ { ...attributes, source, entries } }
				icon={ playlistIcon }
				label={ __(
					'Cloudflare Stream Playlist',
					'video-block-for-cloudflare'
				) }
				emptyInstructions={ __(
					'None of the videos in this playlist can be shown. They may have been deleted or are still processing.',
					'video-block-for-cloudflare'
				) }
			/>
		</div>
	);
}

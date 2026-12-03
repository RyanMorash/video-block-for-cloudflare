/**
 * Playlist source controls: videos picked in this block ('own') or a saved
 * playlist from the site's playlist index ('index').
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later):
 * projects/packages/videopress/src/client/block-editor/blocks/playlist/source-controls.tsx
 */

/**
 * WordPress dependencies
 */
import {
	Button,
	ExternalLink,
	Notice,
	PanelBody,
	SelectControl,
	Spinner,
} from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { useSavedPlaylists } from '../hooks/use-saved-playlists';
import { dashboardUrl } from '../utils';

/**
 * Select control listing saved playlists.
 *
 * @param {Object}   props
 * @param {string}   props.value    Selected playlist id.
 * @param {Function} props.onChange Called with the new id.
 * @return {Element} Control.
 */
export function SavedPlaylistSelect( { value, onChange } ) {
	const { playlists, isLoading, error, reload } = useSavedPlaylists( true );
	const manageUrl = dashboardUrl( '/playlists' );

	if ( isLoading && ! playlists.length ) {
		return (
			<div className="vbfc-playlist-editor__loading">
				<Spinner />
				{ __( 'Loading playlists…', 'video-block-for-cloudflare' ) }
			</div>
		);
	}

	const hasCurrent = ! value || playlists.some( ( p ) => p.id === value );
	const options = [
		{
			value: '',
			label: __( 'Select a playlist', 'video-block-for-cloudflare' ),
			disabled: true,
		},
		...playlists.map( ( playlist ) => ( {
			value: playlist.id,
			label: sprintf(
				/* translators: 1: playlist title. 2: number of videos. */
				_n(
					'%1$s (%2$d video)',
					'%1$s (%2$d videos)',
					playlist.entries.length,
					'video-block-for-cloudflare'
				),
				playlist.title ||
					__( '(Untitled playlist)', 'video-block-for-cloudflare' ),
				playlist.entries.length
			),
		} ) ),
	];
	if ( ! hasCurrent ) {
		options.push( {
			value,
			label: __( '(Deleted playlist)', 'video-block-for-cloudflare' ),
			disabled: true,
		} );
	}

	return (
		<div className="vbfc-playlist-editor__saved">
			{ error && (
				<Notice
					status="error"
					isDismissible={ false }
					className="vbfc-playlist-editor__notice"
				>
					{ error }
				</Notice>
			) }
			{ playlists.length > 0 ? (
				<SelectControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __(
						'Saved playlist',
						'video-block-for-cloudflare'
					) }
					value={ value }
					options={ options }
					onChange={ onChange }
				/>
			) : (
				! error && (
					<p className="vbfc-playlist-editor__help">
						{ __(
							'No saved playlists yet. Create one in the Cloudflare Stream dashboard, or save the videos of a playlist block as a playlist.',
							'video-block-for-cloudflare'
						) }
					</p>
				)
			) }
			<div className="vbfc-playlist-editor__saved-actions">
				<Button
					variant="link"
					onClick={ () => reload( true ) }
					disabled={ isLoading }
					accessibleWhenDisabled
				>
					{ __( 'Refresh list', 'video-block-for-cloudflare' ) }
				</Button>
				{ manageUrl && (
					<ExternalLink href={ manageUrl }>
						{ __(
							'Manage playlists',
							'video-block-for-cloudflare'
						) }
					</ExternalLink>
				) }
			</div>
		</div>
	);
}

/**
 * Sidebar "Source" panel.
 *
 * @param {Object}   props
 * @param {Object}   props.attributes       Block attributes.
 * @param {Function} props.setAttributes    Attribute setter.
 * @param {Object}   props.savedPlaylist    Loaded saved playlist (index source).
 * @param {Function} props.onCopyEntries    Copy the saved playlist's videos into this block.
 * @param {Function} props.onSaveAsPlaylist Save this block's videos as a saved playlist.
 * @param {boolean}  props.isSaving         Whether a save is running.
 * @return {Element} Panel.
 */
export function PlaylistSourcePanel( {
	attributes,
	setAttributes,
	savedPlaylist,
	onCopyEntries,
	onSaveAsPlaylist,
	isSaving = false,
} ) {
	const source = attributes.source === 'index' ? 'index' : 'own';
	const editUrl =
		source === 'index' && attributes.playlistId
			? dashboardUrl( `/playlists/${ attributes.playlistId }` )
			: '';

	return (
		<PanelBody
			title={ __( 'Source', 'video-block-for-cloudflare' ) }
			initialOpen={ source !== 'own' || ! attributes.entries?.length }
		>
			<SelectControl
				__next40pxDefaultSize
				__nextHasNoMarginBottom
				label={ __( 'Videos', 'video-block-for-cloudflare' ) }
				value={ source }
				options={ [
					{
						value: 'own',
						label: __(
							'Videos I pick',
							'video-block-for-cloudflare'
						),
					},
					{
						value: 'index',
						label: __(
							'A saved playlist',
							'video-block-for-cloudflare'
						),
					},
				] }
				help={
					source === 'index'
						? __(
								'The block follows the saved playlist: changes made to it in the dashboard show up here automatically.',
								'video-block-for-cloudflare'
							)
						: __(
								'Add, order and remove the videos in this block.',
								'video-block-for-cloudflare'
							)
				}
				onChange={ ( value ) => setAttributes( { source: value } ) }
			/>

			{ source === 'index' && (
				<>
					<SavedPlaylistSelect
						value={ attributes.playlistId || '' }
						onChange={ ( playlistId ) =>
							setAttributes( { playlistId } )
						}
					/>
					{ ( editUrl ||
						( savedPlaylist &&
							savedPlaylist.entries?.length > 0 ) ) && (
						<div className="vbfc-playlist-editor__saved-actions">
							{ editUrl && (
								<ExternalLink href={ editUrl }>
									{ __(
										'Edit this playlist',
										'video-block-for-cloudflare'
									) }
								</ExternalLink>
							) }
							{ savedPlaylist &&
								savedPlaylist.entries?.length > 0 && (
									<Button
										variant="secondary"
										size="compact"
										onClick={ onCopyEntries }
									>
										{ __(
											'Copy videos into this block',
											'video-block-for-cloudflare'
										) }
									</Button>
								) }
						</div>
					) }
				</>
			) }

			{ source === 'own' &&
				attributes.entries?.length > 0 &&
				onSaveAsPlaylist && (
					<div className="vbfc-playlist-editor__saved-actions">
						<Button
							variant="secondary"
							size="compact"
							isBusy={ isSaving }
							disabled={ isSaving }
							accessibleWhenDisabled
							onClick={ onSaveAsPlaylist }
						>
							{ __(
								'Save as a reusable playlist',
								'video-block-for-cloudflare'
							) }
						</Button>
					</div>
				) }
		</PanelBody>
	);
}

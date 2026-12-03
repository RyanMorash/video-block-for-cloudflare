/**
 * Latest Cloudflare Stream Videos block — editor.
 *
 * The block owns the settings (how many videos, plus the same playback and
 * display options as the playlist block); nothing about the videos is stored
 * in the post. The canvas previews the PHP render.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later):
 * projects/packages/videopress/src/client/block-editor/blocks/latest-videos-playlist/edit.tsx
 */

/**
 * WordPress dependencies
 */
import {
	InspectorControls,
	store as blockEditorStore,
	useBlockProps,
} from '@wordpress/block-editor';
import { createBlock } from '@wordpress/blocks';
import {
	Button,
	ExternalLink,
	PanelBody,
	RangeControl,
	Spinner,
} from '@wordpress/components';
import { useDispatch } from '@wordpress/data';
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { store as noticesStore } from '@wordpress/notices';

/**
 * Internal dependencies
 */
import {
	PlaylistSettingsPanels,
	PlaylistStylesControls,
} from '../playlist/components/display-settings';
import EntriesList from '../playlist/components/entries-list';
import NotConfiguredNotice from '../playlist/components/not-configured-notice';
import ServerPreview from '../playlist/components/server-preview';
import useVideoMetadata from '../playlist/hooks/use-video-metadata';
import { latestVideosIcon } from '../playlist/icon';
import { dashboardUrl, isConfigured } from '../playlist/utils';
import {
	clampVideoCount,
	fetchLatestVideos,
	MAX_VIDEO_COUNT,
	MIN_VIDEO_COUNT,
} from './fetch-latest-videos';
import '../playlist/editor.scss';

/**
 * @param {Object}   props               Block edit props.
 * @param {Object}   props.attributes    Block attributes.
 * @param {Function} props.setAttributes Attribute setter.
 * @param {string}   props.clientId      Block client id.
 * @return {Element} Edit UI.
 */
export default function LatestVideosEdit( {
	attributes,
	setAttributes,
	clientId,
} ) {
	const count = clampVideoCount( attributes.count );
	const configured = isConfigured();

	const [ entries, setEntries ] = useState( [] );
	const [ status, setStatus ] = useState( 'loading' );
	const [ reloadKey, setReloadKey ] = useState( 0 );

	const { metadata, isResolving } = useVideoMetadata( entries );
	const { replaceBlock } = useDispatch( blockEditorStore );
	const { createSuccessNotice } = useDispatch( noticesStore );

	useEffect( () => {
		let cancelled = false;
		setStatus( 'loading' );
		fetchLatestVideos( count )
			.then( ( list ) => {
				if ( ! cancelled ) {
					setEntries( list );
					setStatus( 'ready' );
				}
			} )
			.catch( () => {
				if ( ! cancelled ) {
					setStatus( 'error' );
				}
			} );
		return () => {
			cancelled = true;
		};
	}, [ count, reloadKey ] );

	const blockProps = useBlockProps( {
		className: 'vbfc-playlist-editor-block',
	} );

	const convertToPlaylist = () => {
		if ( ! entries.length ) {
			return;
		}
		const {
			layout,
			showTitles,
			showDurations,
			autoplayNext,
			align,
			className,
		} = attributes;
		replaceBlock(
			clientId,
			createBlock( 'vbfc/playlist', {
				source: 'own',
				entries,
				layout,
				showTitles,
				showDurations,
				autoplayNext,
				...( align ? { align } : {} ),
				...( className ? { className } : {} ),
			} )
		);
		createSuccessNotice(
			__(
				'Converted to a playlist. New uploads will no longer be added automatically.',
				'video-block-for-cloudflare'
			),
			{ type: 'snackbar' }
		);
	};

	const libraryUrl = dashboardUrl( '/library' );

	return (
		<div { ...blockProps }>
			<InspectorControls>
				<PanelBody
					title={ __( 'Videos', 'video-block-for-cloudflare' ) }
				>
					{ ! configured && <NotConfiguredNotice /> }
					<RangeControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						label={ __(
							'Number of videos',
							'video-block-for-cloudflare'
						) }
						min={ MIN_VIDEO_COUNT }
						max={ MAX_VIDEO_COUNT }
						value={ count }
						onChange={ ( value ) =>
							setAttributes( { count: clampVideoCount( value ) } )
						}
					/>
					<p className="vbfc-playlist-editor__help">
						{ __(
							'Shows the newest videos in your Cloudflare Stream library, newest first. New uploads appear here automatically once they finish processing; private videos are only listed for visitors allowed to watch them.',
							'video-block-for-cloudflare'
						) }
					</p>
					{ libraryUrl && (
						<p className="vbfc-playlist-editor__help">
							<ExternalLink href={ libraryUrl }>
								{ __(
									'Open the video library',
									'video-block-for-cloudflare'
								) }
							</ExternalLink>
						</p>
					) }
				</PanelBody>

				<PanelBody
					title={ __(
						'Currently showing',
						'video-block-for-cloudflare'
					) }
					initialOpen={ false }
				>
					{ status === 'loading' && (
						<div className="vbfc-playlist-editor__loading">
							<Spinner />
							{ __(
								'Loading videos…',
								'video-block-for-cloudflare'
							) }
						</div>
					) }
					{ status === 'error' && (
						<p className="vbfc-playlist-editor__count-note">
							{ __(
								'The video list could not be loaded.',
								'video-block-for-cloudflare'
							) }{ ' ' }
							<Button
								variant="link"
								onClick={ () => setReloadKey( ( k ) => k + 1 ) }
							>
								{ __(
									'Try again',
									'video-block-for-cloudflare'
								) }
							</Button>
						</p>
					) }
					{ status === 'ready' && ! entries.length && (
						<p className="vbfc-playlist-editor__count-note">
							{ __(
								'No videos have finished processing yet.',
								'video-block-for-cloudflare'
							) }
						</p>
					) }
					{ status === 'ready' && entries.length > 0 && (
						<>
							<EntriesList
								entries={ entries }
								metadata={ metadata }
								isResolving={ isResolving }
							/>
							<div className="vbfc-playlist-editor__saved-actions">
								<Button
									variant="secondary"
									size="compact"
									onClick={ convertToPlaylist }
								>
									{ __(
										'Convert to an editable playlist',
										'video-block-for-cloudflare'
									) }
								</Button>
							</div>
							<p className="vbfc-playlist-editor__help">
								{ __(
									'Turns this block into a playlist with these videos, so you can reorder or remove them. It will stop updating automatically.',
									'video-block-for-cloudflare'
								) }
							</p>
						</>
					) }
				</PanelBody>

				<PlaylistSettingsPanels
					attributes={ attributes }
					setAttributes={ setAttributes }
					supportsLoop={ false }
				/>
			</InspectorControls>
			<PlaylistStylesControls
				attributes={ attributes }
				setAttributes={ setAttributes }
			/>

			<ServerPreview
				block="vbfc/latest-videos"
				attributes={ { ...attributes, count } }
				icon={ latestVideosIcon }
				label={ __(
					'Latest Cloudflare Stream Videos',
					'video-block-for-cloudflare'
				) }
				emptyInstructions={ __(
					'Upload a video to Cloudflare Stream to see it here. Videos appear once they finish processing.',
					'video-block-for-cloudflare'
				) }
			/>
		</div>
	);
}

/**
 * Inspector controls of the video block.
 */
import { InspectorControls } from '@wordpress/block-editor';

/**
 * Internal dependencies
 */
import ColorPanel from './color-panel';
import DetailsPanel from './details-panel';
import DimensionsPanel from './dimensions-panel';
import PlaybackPanel from './playback-panel';
import PosterPanel from './poster-panel';
import PrivacyPanel from './privacy-panel';

export { getPosterActions, VideoPosterCard } from './poster-panel';

/**
 * VideoInspector.
 *
 * @param {Object}   props                Props.
 * @param {Object}   props.attributes     Attributes.
 * @param {Function} props.setAttributes  Setter.
 * @param {Object}   props.video          Video object.
 * @param {boolean}  props.isLoading      Loading video data.
 * @param {*}        props.loadError      Load error.
 * @param {Object}   props.token          Playback token (private).
 * @param {Function} props.onOpenChapters Open chapters modal.
 * @return {Element} Inspector controls.
 */
export default function VideoInspector( {
	attributes,
	setAttributes,
	video,
	isLoading,
	loadError,
	token,
	onOpenChapters,
} ) {
	const disabled = isLoading || ! attributes.id;
	return (
		<>
			<InspectorControls>
				<DetailsPanel
					attributes={ attributes }
					setAttributes={ setAttributes }
					video={ video }
					isLoading={ isLoading }
					loadError={ loadError }
					onOpenChapters={ onOpenChapters }
				/>
				<PlaybackPanel
					attributes={ attributes }
					setAttributes={ setAttributes }
				/>
				<PosterPanel
					attributes={ attributes }
					setAttributes={ setAttributes }
					token={ token }
					disabled={ ! attributes.uid }
				/>
				<PrivacyPanel
					attributes={ attributes }
					setAttributes={ setAttributes }
					disabled={ disabled }
				/>
				<DimensionsPanel
					attributes={ attributes }
					setAttributes={ setAttributes }
				/>
				<ColorPanel
					attributes={ attributes }
					setAttributes={ setAttributes }
				/>
			</InspectorControls>
		</>
	);
}

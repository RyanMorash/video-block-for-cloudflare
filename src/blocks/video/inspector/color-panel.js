/**
 * Playback bar colours (seekbar, loaded, played) applied as CSS variables on
 * the video.js skin.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later) — ColorPanel.
 */
import { PanelColorSettings } from '@wordpress/block-editor';
import { __ } from '@wordpress/i18n';

/**
 * ColorPanel.
 *
 * @param {Object}   props               Props.
 * @param {Object}   props.attributes    Attributes.
 * @param {Function} props.setAttributes Setter.
 * @return {Element} Panel.
 */
export default function ColorPanel( { attributes, setAttributes } ) {
	const { seekbarColor, seekbarLoadingColor, seekbarPlayedColor } =
		attributes;

	return (
		<PanelColorSettings
			title={ __( 'Playback bar colors', 'video-block-for-cloudflare' ) }
			initialOpen={ false }
			enableAlpha
			colorSettings={ [
				{
					label: __( 'Main', 'video-block-for-cloudflare' ),
					value: seekbarColor,
					onChange: ( value ) =>
						setAttributes( { seekbarColor: value || undefined } ),
				},
				{
					label: __( 'Loaded', 'video-block-for-cloudflare' ),
					value: seekbarLoadingColor,
					onChange: ( value ) =>
						setAttributes( {
							seekbarLoadingColor: value || undefined,
						} ),
				},
				{
					label: __( 'Progress', 'video-block-for-cloudflare' ),
					value: seekbarPlayedColor,
					onChange: ( value ) =>
						setAttributes( {
							seekbarPlayedColor: value || undefined,
						} ),
				},
			] }
		>
			<p className="vbfc-color-panel__help">
				{ __(
					'Customize the seek bar: the track, the buffered part and the played part. Leave empty to use the theme defaults.',
					'video-block-for-cloudflare'
				) }
			</p>
		</PanelColorSettings>
	);
}

/**
 * Playback panel.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later) — PlaybackPanel.
 */
import { PanelBody, SelectControl, ToggleControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { TimestampControl } from '../../../components';
import { getEditorState } from '../utils';

/**
 * PlaybackPanel.
 *
 * @param {Object}   props               Props.
 * @param {Object}   props.attributes    Attributes.
 * @param {Function} props.setAttributes Setter.
 * @return {Element} Panel.
 */
export default function PlaybackPanel( { attributes, setAttributes } ) {
	const {
		autoplay,
		loop,
		muted,
		controls,
		playsinline,
		preload,
		startTime,
		duration,
		playbackRates,
		qualityMenu,
		showTitle,
		showCaptions,
		chapters,
		posterData = {},
	} = attributes;
	const { preloadDisabled } = getEditorState();
	const previewOnHover = !! posterData.previewOnHover;

	const toggle = ( key ) => ( value ) => setAttributes( { [ key ]: value } );

	const autoplayHelp = previewOnHover
		? __(
				'Autoplay is turned off as the preview on hover is active.',
				'video-block-for-cloudflare'
			)
		: [
				__(
					'Start playing the video as soon as the page loads.',
					'video-block-for-cloudflare'
				),
				autoplay
					? ' ' +
						__(
							'Autoplaying videos start muted. Autoplay may cause usability issues for some visitors.',
							'video-block-for-cloudflare'
						)
					: '',
			].join( '' );

	return (
		<PanelBody
			title={ __( 'Playback', 'video-block-for-cloudflare' ) }
			className="vbfc-playback-panel"
		>
			<ToggleControl
				label={ __( 'Autoplay', 'video-block-for-cloudflare' ) }
				checked={ !! autoplay && ! previewOnHover }
				disabled={ previewOnHover }
				onChange={ toggle( 'autoplay' ) }
				help={ autoplayHelp }
				__nextHasNoMarginBottom
			/>
			<ToggleControl
				label={ __( 'Loop', 'video-block-for-cloudflare' ) }
				checked={ !! loop }
				onChange={ toggle( 'loop' ) }
				help={ __(
					'Restarts the video when it reaches the end.',
					'video-block-for-cloudflare'
				) }
				__nextHasNoMarginBottom
			/>
			<ToggleControl
				label={ __( 'Muted', 'video-block-for-cloudflare' ) }
				checked={ !! muted || !! autoplay }
				disabled={ !! autoplay }
				onChange={ toggle( 'muted' ) }
				help={
					autoplay
						? __(
								'Autoplaying videos are always muted.',
								'video-block-for-cloudflare'
							)
						: undefined
				}
				__nextHasNoMarginBottom
			/>
			<ToggleControl
				label={ __( 'Show controls', 'video-block-for-cloudflare' ) }
				checked={ controls !== false }
				onChange={ toggle( 'controls' ) }
				help={ __(
					'Display the play, volume and seek controls.',
					'video-block-for-cloudflare'
				) }
				__nextHasNoMarginBottom
			/>
			<ToggleControl
				label={ __( 'Play inline', 'video-block-for-cloudflare' ) }
				checked={ playsinline !== false }
				onChange={ toggle( 'playsinline' ) }
				help={ __(
					'Play the video inline instead of full-screen on mobile devices.',
					'video-block-for-cloudflare'
				) }
				__nextHasNoMarginBottom
			/>
			<SelectControl
				label={ __( 'Preload', 'video-block-for-cloudflare' ) }
				value={ preloadDisabled ? 'none' : preload || 'metadata' }
				disabled={ !! preloadDisabled }
				options={ [
					{
						value: 'auto',
						label: __( 'Auto', 'video-block-for-cloudflare' ),
					},
					{
						value: 'metadata',
						label: __( 'Metadata', 'video-block-for-cloudflare' ),
					},
					{
						value: 'none',
						label: __( 'None', 'video-block-for-cloudflare' ),
					},
				] }
				onChange={ ( value ) => setAttributes( { preload: value } ) }
				help={
					preloadDisabled
						? __(
								'Preloading is turned off for all videos in the plugin settings.',
								'video-block-for-cloudflare'
							)
						: __(
								'What the browser loads before the visitor presses play. "None" saves bandwidth.',
								'video-block-for-cloudflare'
							)
				}
				__nextHasNoMarginBottom
				__next40pxDefaultSize
			/>
			<TimestampControl
				label={ __( 'Start time', 'video-block-for-cloudflare' ) }
				help={ __(
					'Begin playback from this point.',
					'video-block-for-cloudflare'
				) }
				value={ Number( startTime ) || 0 }
				max={ duration > 0 ? duration : undefined }
				decimalPlaces={ 0 }
				step={ 1 }
				onDebounceChange={ ( value ) =>
					setAttributes( { startTime: Math.max( 0, value ) } )
				}
				wait={ 400 }
			/>
			<ToggleControl
				label={ __(
					'Playback speed menu',
					'video-block-for-cloudflare'
				) }
				checked={ playbackRates !== false }
				onChange={ toggle( 'playbackRates' ) }
				__nextHasNoMarginBottom
			/>
			<ToggleControl
				label={ __( 'Quality menu', 'video-block-for-cloudflare' ) }
				checked={ qualityMenu !== false }
				onChange={ toggle( 'qualityMenu' ) }
				help={ __(
					'Let viewers choose the video resolution.',
					'video-block-for-cloudflare'
				) }
				__nextHasNoMarginBottom
			/>
			<ToggleControl
				label={ __( 'Show title', 'video-block-for-cloudflare' ) }
				checked={ !! showTitle }
				onChange={ toggle( 'showTitle' ) }
				help={ __(
					'Display the video title over the player.',
					'video-block-for-cloudflare'
				) }
				__nextHasNoMarginBottom
			/>
			<ToggleControl
				label={ __(
					'Captions on by default',
					'video-block-for-cloudflare'
				) }
				checked={ !! showCaptions }
				onChange={ toggle( 'showCaptions' ) }
				help={ __(
					'Turn on the first caption track when playback starts.',
					'video-block-for-cloudflare'
				) }
				__nextHasNoMarginBottom
			/>
			<ToggleControl
				label={ __( 'Chapters', 'video-block-for-cloudflare' ) }
				checked={ chapters !== false }
				onChange={ toggle( 'chapters' ) }
				help={ __(
					'Show the chapters menu when the description contains chapters.',
					'video-block-for-cloudflare'
				) }
				__nextHasNoMarginBottom
			/>
		</PanelBody>
	);
}

/**
 * Playback, per-entry display and layout controls shared by the playlist and
 * latest-videos blocks.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later):
 * projects/packages/videopress/src/client/block-editor/blocks/playlist/inspector-controls.tsx
 */

/**
 * WordPress dependencies
 */
import { InspectorControls } from '@wordpress/block-editor';
import { PanelBody, ToggleControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { getLayoutOptions } from '../utils';

/**
 * Playback + "Show on each entry" panels, rendered inside the caller's
 * settings InspectorControls.
 *
 * @param {Object}   props
 * @param {Object}   props.attributes    Block attributes.
 * @param {Function} props.setAttributes Attribute setter.
 * @param {boolean}  props.supportsLoop  Whether the block has a `loop` attribute.
 * @return {Element} Panels.
 */
export function PlaylistSettingsPanels( {
	attributes,
	setAttributes,
	supportsLoop = true,
} ) {
	const { autoplayNext, loop, showTitles, showDurations } = attributes;
	const looping = supportsLoop && !! loop;

	// Separate statements so string extraction sees both literals.
	const autoplayHelp = __(
		'Play the next video automatically when one ends.',
		'video-block-for-cloudflare'
	);
	const autoplayImpliedHelp = __(
		'Looping the playlist keeps autoplay on.',
		'video-block-for-cloudflare'
	);

	return (
		<>
			<PanelBody title={ __( 'Playback', 'video-block-for-cloudflare' ) }>
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __(
						'Autoplay next',
						'video-block-for-cloudflare'
					) }
					help={ looping ? autoplayImpliedHelp : autoplayHelp }
					checked={ !! autoplayNext || looping }
					disabled={ looping }
					onChange={ ( value ) =>
						setAttributes( { autoplayNext: value } )
					}
				/>
				{ supportsLoop && (
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __(
							'Loop playlist',
							'video-block-for-cloudflare'
						) }
						help={ __(
							'Restart from the first video after the last one ends.',
							'video-block-for-cloudflare'
						) }
						checked={ looping }
						onChange={ ( value ) =>
							// Looping only works when playback advances, so it turns autoplay on.
							setAttributes(
								value
									? { loop: true, autoplayNext: true }
									: { loop: false }
							)
						}
					/>
				) }
			</PanelBody>

			<PanelBody
				title={ __(
					'Show on each entry',
					'video-block-for-cloudflare'
				) }
			>
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __( 'Title', 'video-block-for-cloudflare' ) }
					checked={ !! showTitles }
					onChange={ ( value ) =>
						setAttributes( { showTitles: value } )
					}
				/>
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __( 'Duration', 'video-block-for-cloudflare' ) }
					checked={ !! showDurations }
					onChange={ ( value ) =>
						setAttributes( { showDurations: value } )
					}
				/>
			</PanelBody>
		</>
	);
}

/**
 * Layout picker with wireframe sketches, in the Styles inspector tab.
 *
 * @param {Object}   props
 * @param {Object}   props.attributes    Block attributes.
 * @param {Function} props.setAttributes Attribute setter.
 * @return {Element} Controls.
 */
export function PlaylistStylesControls( { attributes, setAttributes } ) {
	const { layout } = attributes;
	return (
		<InspectorControls group="styles">
			<PanelBody title={ __( 'Layout', 'video-block-for-cloudflare' ) }>
				<div
					className="vbfc-playlist-editor__layouts"
					role="group"
					aria-label={ __( 'Layout', 'video-block-for-cloudflare' ) }
				>
					{ getLayoutOptions().map( ( option ) => (
						<button
							key={ option.value }
							type="button"
							className={
								layout === option.value
									? 'vbfc-playlist-editor__layout is-selected'
									: 'vbfc-playlist-editor__layout'
							}
							aria-pressed={ layout === option.value }
							onClick={ () =>
								setAttributes( { layout: option.value } )
							}
						>
							<span
								className={ `vbfc-playlist-editor__layout-sketch is-${ option.value }` }
								aria-hidden="true"
							>
								<i />
								<i />
								<i />
								<i />
							</span>
							{ option.label }
						</button>
					) ) }
				</div>
				<p className="vbfc-playlist-editor__help">
					{ __(
						'List shows the player beside the videos on wide screens; Grid shows the videos as tiles below the player.',
						'video-block-for-cloudflare'
					) }
				</p>
			</PanelBody>
		</InspectorControls>
	);
}

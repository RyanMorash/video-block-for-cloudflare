/**
 * Privacy and rating panel.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later) —
 * PrivacyAndRatingPanel.
 */
import { PanelBody, ToggleControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { PrivacySelect, RatingSelect } from '../../../components';
import { getEditorState, isPrivacySettingPrivate } from '../utils';

/**
 * PrivacyPanel.
 *
 * @param {Object}   props               Props.
 * @param {Object}   props.attributes    Attributes.
 * @param {Function} props.setAttributes Setter.
 * @param {boolean}  props.disabled      Disable controls.
 * @return {Element} Panel.
 */
export default function PrivacyPanel( {
	attributes,
	setAttributes,
	disabled = false,
} ) {
	const { privacySetting, allowDownload, displayEmbed, rating } = attributes;
	const { defaultPrivacy, downloadDisabled, canSign } = getEditorState();
	const isPrivate = isPrivacySettingPrivate( privacySetting );

	return (
		<PanelBody
			title={ __( 'Privacy and rating', 'video-block-for-cloudflare' ) }
			initialOpen={ false }
			className="vbfc-privacy-panel"
		>
			<RatingSelect
				value={ rating }
				disabled={ disabled }
				onChange={ ( value ) => setAttributes( { rating: value } ) }
			/>

			<PrivacySelect
				value={
					Number.isFinite( Number( privacySetting ) )
						? Number( privacySetting )
						: 2
				}
				siteDefaultPrivate={ !! defaultPrivacy }
				disabled={ disabled }
				onChange={ ( value ) =>
					setAttributes( {
						privacySetting: value,
						isPrivate: isPrivacySettingPrivate( value ),
					} )
				}
			/>
			{ isPrivate && canSign === false && (
				<p className="vbfc-privacy-panel__warning">
					{ __(
						'Private playback needs a signing key. Create one in the plugin settings, otherwise visitors will not be able to watch this video.',
						'video-block-for-cloudflare'
					) }
				</p>
			) }

			{ ! downloadDisabled && (
				<ToggleControl
					label={ __(
						'Allow download',
						'video-block-for-cloudflare'
					) }
					checked={ !! allowDownload }
					disabled={ disabled }
					onChange={ ( value ) =>
						setAttributes( { allowDownload: value } )
					}
					help={ __(
						'Show a download button in the player. Cloudflare Stream prepares an MP4 file for this.',
						'video-block-for-cloudflare'
					) }
					__nextHasNoMarginBottom
				/>
			) }

			<ToggleControl
				label={ __(
					'Show sharing and embed options',
					'video-block-for-cloudflare'
				) }
				checked={ displayEmbed !== false }
				disabled={ disabled }
				onChange={ ( value ) =>
					setAttributes( { displayEmbed: value } )
				}
				help={ __(
					'Gives viewers the option to share the video link and embed code.',
					'video-block-for-cloudflare'
				) }
				__nextHasNoMarginBottom
			/>

			<p className="vbfc-privacy-panel__note">
				{ __(
					'Privacy, rating and download settings apply to the video everywhere it is used and are saved when you save the post.',
					'video-block-for-cloudflare'
				) }
			</p>
		</PanelBody>
	);
}

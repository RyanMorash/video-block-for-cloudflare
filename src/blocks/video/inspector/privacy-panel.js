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
 * Help text of the sharing toggle.
 *
 * @param {boolean} siteDisabled Sharing is turned off site-wide.
 * @param {boolean} isPrivate    The video is private.
 * @return {string} Help text.
 */
function getShareHelp( siteDisabled, isPrivate ) {
	if ( siteDisabled ) {
		return __(
			'Sharing is turned off for the whole site in the plugin settings.',
			'video-block-for-cloudflare'
		);
	}
	if ( isPrivate ) {
		return __(
			'Private videos cannot be shared; the share button appears once the video is public.',
			'video-block-for-cloudflare'
		);
	}
	return __(
		'Gives viewers the option to share the video link and embed code.',
		'video-block-for-cloudflare'
	);
}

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
	const { defaultPrivacy, downloadDisabled, canSign, shareMenuDisabled } =
		getEditorState();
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
				checked={ ! shareMenuDisabled && displayEmbed !== false }
				disabled={ disabled || !! shareMenuDisabled }
				onChange={ ( value ) =>
					setAttributes( { displayEmbed: value } )
				}
				help={ getShareHelp( !! shareMenuDisabled, isPrivate ) }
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

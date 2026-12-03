/**
 * PrivacySelect: Site default / Public / Private.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later).
 */
import { SelectControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { PRIVACY } from '../../shared/constants';

/**
 * PrivacySelect.
 *
 * @param {Object}   props                    Props.
 * @param {number}   props.value              PRIVACY value (0|1|2).
 * @param {Function} props.onChange           Called with the numeric value.
 * @param {boolean}  props.siteDefaultPrivate Whether the site default is private.
 * @param {boolean}  props.disabled           Disabled.
 * @param {string}   props.label              Label.
 * @param {string}   props.help               Help text (defaults to an explanation).
 * @return {Element} Control.
 */
export default function PrivacySelect( {
	value = PRIVACY.SITE_DEFAULT,
	onChange,
	siteDefaultPrivate = false,
	disabled = false,
	label,
	help,
} ) {
	const siteDefaultLabel = siteDefaultPrivate
		? __( 'Private', 'video-block-for-cloudflare' )
		: __( 'Public', 'video-block-for-cloudflare' );

	const options = [
		{
			value: String( PRIVACY.SITE_DEFAULT ),
			label: sprintf(
				/* translators: %s: Private or Public */
				__( 'Site default (%s)', 'video-block-for-cloudflare' ),
				siteDefaultLabel
			),
		},
		{
			value: String( PRIVACY.PUBLIC ),
			label: __( 'Public', 'video-block-for-cloudflare' ),
		},
		{
			value: String( PRIVACY.PRIVATE ),
			label: __( 'Private', 'video-block-for-cloudflare' ),
		},
	];

	const current = Number( value );
	const isPrivate =
		current === PRIVACY.PRIVATE ||
		( current === PRIVACY.SITE_DEFAULT && siteDefaultPrivate );

	const defaultHelp = isPrivate
		? __(
				'Private videos use signed URLs. Only visitors who can view the post that embeds the video can watch it.',
				'video-block-for-cloudflare'
			)
		: __(
				'Anyone with the link can watch this video.',
				'video-block-for-cloudflare'
			);

	return (
		<SelectControl
			label={ label || __( 'Privacy', 'video-block-for-cloudflare' ) }
			value={ String(
				Number.isNaN( current ) ? PRIVACY.SITE_DEFAULT : current
			) }
			options={ options }
			disabled={ disabled }
			help={ help === undefined ? defaultHelp : help }
			onChange={ ( next ) => onChange?.( Number( next ) ) }
			__nextHasNoMarginBottom
			__next40pxDefaultSize
		/>
	);
}

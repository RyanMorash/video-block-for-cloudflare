/**
 * RatingSelect: audience rating (VideoPress values G, PG-13, R-17, X-18).
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later).
 */
import { SelectControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { RATINGS } from '../../shared/constants';

/**
 * Translated labels for the rating values.
 *
 * @return {Object} Map of value => label.
 */
export function getRatingLabels() {
	return {
		G: __( 'G', 'video-block-for-cloudflare' ),
		'PG-13': __( 'PG-13', 'video-block-for-cloudflare' ),
		'R-17': __( 'R', 'video-block-for-cloudflare' ),
		'X-18': __( 'X', 'video-block-for-cloudflare' ),
	};
}

/**
 * RatingSelect.
 *
 * @param {Object}   props          Props.
 * @param {string}   props.value    Rating value.
 * @param {Function} props.onChange Change handler.
 * @param {boolean}  props.disabled Disabled.
 * @param {string}   props.label    Label.
 * @param {string}   props.help     Help.
 * @return {Element} Control.
 */
export default function RatingSelect( {
	value,
	onChange,
	disabled = false,
	label,
	help,
} ) {
	const labels = getRatingLabels();
	const ratings =
		Array.isArray( RATINGS ) && RATINGS.length
			? RATINGS
			: Object.keys( labels );
	const options = ratings.map( ( rating ) => ( {
		value: rating,
		label: labels[ rating ] || rating,
	} ) );

	return (
		<SelectControl
			label={ label || __( 'Rating', 'video-block-for-cloudflare' ) }
			value={ value && ratings.includes( value ) ? value : ratings[ 0 ] }
			options={ options }
			disabled={ disabled }
			help={
				help === undefined
					? __(
							'Videos rated R or X show a confirmation screen before playback.',
							'video-block-for-cloudflare'
						)
					: help
			}
			onChange={ onChange }
			__nextHasNoMarginBottom
			__next40pxDefaultSize
		/>
	);
}

/**
 * Dimensions panel: maximum width of the player.
 */
import {
	Button,
	PanelBody,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalUnitControl as ExperimentalUnitControl,
	TextControl,
} from '@wordpress/components';
import { __ } from '@wordpress/i18n';

const UNITS = [
	{ value: 'px', label: 'px', default: 640 },
	{ value: '%', label: '%', default: 100 },
	{ value: 'em', label: 'em', default: 40 },
	{ value: 'rem', label: 'rem', default: 40 },
	{ value: 'vw', label: 'vw', default: 100 },
];

/**
 * Sanitize a CSS length.
 *
 * @param {string} value Value.
 * @return {string} Length or '100%'.
 */
export function sanitizeMaxWidth( value ) {
	const trimmed = String( value || '' ).trim();
	if ( /^\d+(\.\d+)?(px|%|em|rem|vw)$/.test( trimmed ) ) {
		return trimmed;
	}
	if ( /^\d+(\.\d+)?$/.test( trimmed ) ) {
		return `${ trimmed }px`;
	}
	return '100%';
}

/**
 * DimensionsPanel.
 *
 * @param {Object}   props               Props.
 * @param {Object}   props.attributes    Attributes.
 * @param {Function} props.setAttributes Setter.
 * @return {Element} Panel.
 */
export default function DimensionsPanel( { attributes, setAttributes } ) {
	const { maxWidth = '100%', align } = attributes;
	const isFullBleed = align === 'wide' || align === 'full';
	const onChange = ( value ) =>
		setAttributes( {
			maxWidth: value ? sanitizeMaxWidth( value ) : '100%',
		} );

	const control = ExperimentalUnitControl ? (
		<ExperimentalUnitControl
			label={ __( 'Maximum width', 'video-block-for-cloudflare' ) }
			value={ maxWidth }
			units={ UNITS }
			min={ 0 }
			onChange={ onChange }
			disabled={ isFullBleed }
			__next40pxDefaultSize
		/>
	) : (
		<TextControl
			label={ __( 'Maximum width', 'video-block-for-cloudflare' ) }
			value={ maxWidth }
			onChange={ onChange }
			disabled={ isFullBleed }
			__nextHasNoMarginBottom
			__next40pxDefaultSize
		/>
	);

	return (
		<PanelBody
			title={ __( 'Dimensions', 'video-block-for-cloudflare' ) }
			initialOpen={ false }
			className="vbfc-dimensions-panel"
		>
			{ control }
			<p className="vbfc-dimensions-panel__help">
				{ isFullBleed
					? __(
							'Wide and full width videos fill the available space.',
							'video-block-for-cloudflare'
						)
					: __(
							'You can also drag the handle on the right side of the video to resize it.',
							'video-block-for-cloudflare'
						) }
			</p>
			{ maxWidth !== '100%' && (
				<Button
					variant="secondary"
					size="small"
					onClick={ () => setAttributes( { maxWidth: '100%' } ) }
				>
					{ __( 'Reset', 'video-block-for-cloudflare' ) }
				</Button>
			) }
		</PanelBody>
	);
}

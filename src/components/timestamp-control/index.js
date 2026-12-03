/**
 * TimestampControl: HH:MM:SS(.d) inputs paired with a range slider.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later). Unlike the
 * VideoPress original, values are expressed in **seconds** (floats).
 */
import {
	BaseControl,
	RangeControl,
	TextControl,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalNumberControl as ExperimentalNumberControl,
} from '@wordpress/components';
import { useInstanceId } from '@wordpress/compose';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

import './editor.scss';

const NumberControl = ( props ) => {
	if ( ExperimentalNumberControl ) {
		return <ExperimentalNumberControl { ...props } />;
	}
	const textProps = { ...props, type: 'number' };
	[
		'spinControls',
		'isPressEnterToChange',
		'isDragEnabled',
		'isShiftStepEnabled',
	].forEach( ( key ) => delete textProps[ key ] );
	return <TextControl { ...textProps } />;
};

/**
 * Split seconds into parts.
 *
 * @param {number} seconds       Value in seconds.
 * @param {number} decimalPlaces Decimal places (0-3).
 * @return {{hh:number, mm:number, ss:number, decimal:number}} Parts.
 */
export function splitSeconds( seconds, decimalPlaces = 0 ) {
	const value = Number.isFinite( seconds ) && seconds > 0 ? seconds : 0;
	const factor = Math.pow( 10, decimalPlaces );
	const scaled = Math.round( value * factor );
	const whole = Math.floor( scaled / factor );
	return {
		hh: Math.floor( whole / 3600 ),
		mm: Math.floor( ( whole % 3600 ) / 60 ),
		ss: whole % 60,
		decimal: decimalPlaces ? scaled % factor : 0,
	};
}

/**
 * Format seconds as [H:]MM:SS[.d].
 *
 * @param {number} seconds       Seconds.
 * @param {number} decimalPlaces Decimal places.
 * @return {string} Formatted value.
 */
export function formatSeconds( seconds, decimalPlaces = 0 ) {
	const { hh, mm, ss, decimal } = splitSeconds( seconds, decimalPlaces );
	const base = hh
		? `${ hh }:${ String( mm ).padStart( 2, '0' ) }:${ String( ss ).padStart( 2, '0' ) }`
		: `${ mm }:${ String( ss ).padStart( 2, '0' ) }`;
	return decimalPlaces
		? `${ base }.${ String( decimal ).padStart( decimalPlaces, '0' ) }`
		: base;
}

const TimeDivider = ( { char = ':' } ) => (
	<span className="vbfc-timestamp-control__divider" aria-hidden="true">
		{ char }
	</span>
);

/**
 * The HH:MM:SS inputs.
 *
 * @param {Object}   props               Props.
 * @param {number}   props.value         Seconds.
 * @param {number}   props.max           Max seconds.
 * @param {Function} props.onChange      Change handler (seconds).
 * @param {boolean}  props.disabled      Disabled.
 * @param {number}   props.decimalPlaces Decimal places.
 * @param {boolean}  props.autoHide      Hide hours/minutes when max is small.
 * @return {Element} Inputs.
 */
export function TimestampInput( {
	value,
	max,
	onChange,
	disabled,
	decimalPlaces = 0,
	autoHide = true,
} ) {
	const parts = splitSeconds( Math.min( value, max ), decimalPlaces );
	const showHours = ! autoHide || max >= 3600;
	const showMinutes = ! autoHide || max >= 60;
	const factor = Math.pow( 10, decimalPlaces );

	const update = ( unit ) => ( raw ) => {
		const parsed = parseInt( raw, 10 );
		const next = Number.isNaN( parsed ) ? 0 : parsed;
		if (
			next < 0 ||
			( unit === 'hh' && next > 99 ) ||
			( ( unit === 'mm' || unit === 'ss' ) && next > 59 ) ||
			( unit === 'decimal' && next >= factor )
		) {
			return;
		}
		const nextParts = { ...parts, [ unit ]: next };
		let seconds =
			nextParts.hh * 3600 +
			nextParts.mm * 60 +
			nextParts.ss +
			( decimalPlaces ? nextParts.decimal / factor : 0 );
		if ( Number.isFinite( max ) && seconds > max ) {
			seconds = max;
		}
		onChange( seconds );
	};

	const inputProps = {
		className: 'vbfc-timestamp-control__input',
		disabled,
		min: 0,
		step: 1,
		hideLabelFromVision: true,
		spinControls: 'none',
		isPressEnterToChange: true,
		isDragEnabled: false,
		isShiftStepEnabled: false,
		__next40pxDefaultSize: true,
		__nextHasNoMarginBottom: true,
	};

	return (
		<div
			className={ `vbfc-timestamp-control__inputs${ disabled ? ' is-disabled' : '' }` }
		>
			{ showHours && (
				<>
					<NumberControl
						{ ...inputProps }
						label={ __( 'Hours', 'video-block-for-cloudflare' ) }
						max={ 99 }
						placeholder="00"
						value={ String( parts.hh ).padStart( 2, '0' ) }
						onChange={ update( 'hh' ) }
					/>
					<TimeDivider />
				</>
			) }
			{ showMinutes && (
				<>
					<NumberControl
						{ ...inputProps }
						label={ __( 'Minutes', 'video-block-for-cloudflare' ) }
						max={ 59 }
						placeholder="00"
						value={ String( parts.mm ).padStart( 2, '0' ) }
						onChange={ update( 'mm' ) }
					/>
					<TimeDivider />
				</>
			) }
			<NumberControl
				{ ...inputProps }
				label={ __( 'Seconds', 'video-block-for-cloudflare' ) }
				max={ 59 }
				placeholder="00"
				value={ String( parts.ss ).padStart( 2, '0' ) }
				onChange={ update( 'ss' ) }
			/>
			{ decimalPlaces > 0 && (
				<>
					<TimeDivider char="." />
					<NumberControl
						{ ...inputProps }
						label={ __(
							'Fraction of a second',
							'video-block-for-cloudflare'
						) }
						max={ factor - 1 }
						placeholder={ '0'.repeat( decimalPlaces ) }
						value={ String( parts.decimal ).padStart(
							decimalPlaces,
							'0'
						) }
						onChange={ update( 'decimal' ) }
					/>
				</>
			) }
		</div>
	);
}

/**
 * TimestampControl.
 *
 * @param {Object}   props                  Props.
 * @param {number}   props.value            Value in seconds.
 * @param {number}   props.max              Maximum in seconds (video duration).
 * @param {number}   props.min              Minimum in seconds.
 * @param {Function} props.onChange         Called on every change (seconds).
 * @param {Function} props.onDebounceChange Called after `wait` ms without changes.
 * @param {number}   props.wait             Debounce in ms.
 * @param {string}   props.label            Label.
 * @param {string}   props.help             Help text.
 * @param {boolean}  props.disabled         Disabled.
 * @param {number}   props.step             Slider step in seconds.
 * @param {number}   props.decimalPlaces    Decimal places for the inputs.
 * @param {boolean}  props.showSlider       Whether to render the slider.
 * @param {boolean}  props.autoHide         Hide hour/minute inputs when not needed.
 * @param {string}   props.className        Extra class.
 * @return {Element} Control.
 */
export default function TimestampControl( {
	value = 0,
	max,
	min = 0,
	onChange,
	onDebounceChange,
	wait = 500,
	label,
	help,
	disabled = false,
	step = 0.1,
	decimalPlaces = 1,
	showSlider = true,
	autoHide = true,
	className = '',
} ) {
	const id = useInstanceId( TimestampControl, 'vbfc-timestamp-control' );
	const hasMax = Number.isFinite( max ) && max > 0;
	const effectiveMax = hasMax ? max : 99 * 3600;
	const [ local, setLocal ] = useState( Number( value ) || 0 );
	const timer = useRef();

	useEffect( () => {
		setLocal( Number( value ) || 0 );
	}, [ value ] );

	useEffect( () => () => clearTimeout( timer.current ), [] );

	const handleChange = useCallback(
		( next ) => {
			let seconds = Number( next );
			if ( ! Number.isFinite( seconds ) ) {
				seconds = 0;
			}
			seconds = Math.max( min, Math.min( effectiveMax, seconds ) );
			setLocal( seconds );
			onChange?.( seconds );
			if ( onDebounceChange ) {
				clearTimeout( timer.current );
				timer.current = setTimeout(
					() => onDebounceChange( seconds ),
					wait
				);
			}
		},
		[ min, effectiveMax, onChange, onDebounceChange, wait ]
	);

	return (
		<BaseControl
			id={ id }
			label={ label }
			help={ help }
			className={ `vbfc-timestamp-control ${ className }`.trim() }
			__nextHasNoMarginBottom
		>
			<div
				className="vbfc-timestamp-control__row"
				role="group"
				aria-labelledby={ `${ id }-label` }
			>
				<span id={ `${ id }-label` } className="screen-reader-text">
					{ label || __( 'Time', 'video-block-for-cloudflare' ) }
				</span>
				<TimestampInput
					value={ local }
					max={ effectiveMax }
					onChange={ handleChange }
					disabled={ disabled }
					decimalPlaces={ decimalPlaces }
					autoHide={ autoHide && hasMax }
				/>
				{ showSlider && hasMax && (
					<RangeControl
						className="vbfc-timestamp-control__slider"
						label={
							label || __( 'Time', 'video-block-for-cloudflare' )
						}
						hideLabelFromVision
						disabled={ disabled }
						min={ min }
						max={ effectiveMax }
						step={ step }
						value={ local }
						withInputField={ false }
						renderTooltipContent={ ( v ) =>
							formatSeconds( v, decimalPlaces )
						}
						onChange={ handleChange }
						__nextHasNoMarginBottom
						__next40pxDefaultSize
					/>
				) }
			</div>
		</BaseControl>
	);
}

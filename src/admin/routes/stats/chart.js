/**
 * Minimal, dependency-free SVG bar chart of a single daily series.
 * Thin bars with 2px gaps and rounded data-ends anchored to the baseline,
 * recessive gridlines, per-bar hover/focus tooltip, plus a table view.
 */

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { useState, useMemo, useRef, useLayoutEffect } from '@wordpress/element';
import { dateI18n } from '@wordpress/date';

const HEIGHT = 240;
const MARGIN = { top: 12, right: 12, bottom: 28, left: 48 };

function niceMax( value ) {
	if ( value <= 0 ) {
		return 1;
	}
	const exponent = Math.floor( Math.log10( value ) );
	const base = Math.pow( 10, exponent );
	const fraction = value / base;
	let nice = 10;
	if ( fraction <= 1 ) {
		nice = 1;
	} else if ( fraction <= 2 ) {
		nice = 2;
	} else if ( fraction <= 5 ) {
		nice = 5;
	}
	return nice * base;
}

function formatNumber( value ) {
	return Number( value ).toLocaleString( undefined, {
		maximumFractionDigits: 1,
	} );
}

function formatDay( date, format = 'M j' ) {
	return dateI18n( format, date + 'T00:00:00' );
}

function roundedTopBar( x, y, w, h, r ) {
	if ( h <= 0 ) {
		return '';
	}
	const radius = Math.min( r, w / 2, h );
	return [
		`M${ x },${ y + h }`,
		`V${ y + radius }`,
		`Q${ x },${ y } ${ x + radius },${ y }`,
		`H${ x + w - radius }`,
		`Q${ x + w },${ y } ${ x + w },${ y + radius }`,
		`V${ y + h }`,
		'Z',
	].join( ' ' );
}

/**
 * @param {Object}   props        Props.
 * @param {Array}    props.data   [{date: 'YYYY-MM-DD', value: number}].
 * @param {string}   props.label  Series name (e.g. "Minutes viewed").
 * @param {Function} props.format Value formatter.
 * @return {Element} Chart.
 */
export default function BarChart( { data, label, format = formatNumber } ) {
	const wrapperRef = useRef();
	const [ width, setWidth ] = useState( 640 );
	const [ active, setActive ] = useState( null );
	const [ showTable, setShowTable ] = useState( false );

	useLayoutEffect( () => {
		const element = wrapperRef.current;
		if ( ! element ) {
			return;
		}
		const measure = () => setWidth( Math.max( 280, element.clientWidth ) );
		measure();
		if ( typeof window.ResizeObserver === 'undefined' ) {
			window.addEventListener( 'resize', measure );
			return () => window.removeEventListener( 'resize', measure );
		}
		const observer = new window.ResizeObserver( measure );
		observer.observe( element );
		return () => observer.disconnect();
	}, [] );

	const geometry = useMemo( () => {
		const innerW = width - MARGIN.left - MARGIN.right;
		const innerH = HEIGHT - MARGIN.top - MARGIN.bottom;
		const max = niceMax( Math.max( 0, ...data.map( ( d ) => d.value ) ) );
		const slot = data.length ? innerW / data.length : innerW;
		const gap = 2;
		const barW = Math.max( 1, Math.min( 24, slot - gap ) );
		const ticks = [ 0, 0.25, 0.5, 0.75, 1 ].map( ( t ) => t * max );
		const labelEvery = Math.max(
			1,
			Math.ceil( data.length / Math.max( 1, Math.floor( innerW / 64 ) ) )
		);
		return { innerW, innerH, max, slot, barW, ticks, labelEvery };
	}, [ data, width ] );

	const total = data.reduce( ( sum, d ) => sum + d.value, 0 );
	const { innerW, innerH, max, slot, barW, ticks, labelEvery } = geometry;
	const y = ( v ) => MARGIN.top + innerH - ( v / max ) * innerH;
	const activeItem = active !== null ? data[ active ] : null;

	return (
		<div className="vbfc-chart" ref={ wrapperRef }>
			<svg
				width={ width }
				height={ HEIGHT }
				role="img"
				aria-label={ `${ label }: ${ format( total ) } ${ __( 'total', 'video-block-for-cloudflare' ) }` }
				onMouseLeave={ () => setActive( null ) }
			>
				{ ticks.map( ( tick ) => (
					<g key={ tick } className="vbfc-chart__grid">
						<line
							x1={ MARGIN.left }
							x2={ MARGIN.left + innerW }
							y1={ y( tick ) }
							y2={ y( tick ) }
						/>
						<text
							x={ MARGIN.left - 8 }
							y={ y( tick ) }
							dy="0.32em"
							textAnchor="end"
						>
							{ format( tick ) }
						</text>
					</g>
				) ) }
				{ data.map( ( d, i ) => {
					const x = MARGIN.left + i * slot + ( slot - barW ) / 2;
					const h = Math.max( 0, MARGIN.top + innerH - y( d.value ) );
					return (
						<g key={ d.date }>
							{ /* Hit target spans the full slot height, larger than the mark. */ }
							<rect
								className="vbfc-chart__hit"
								x={ MARGIN.left + i * slot }
								y={ MARGIN.top }
								width={ slot }
								height={ innerH }
								tabIndex={ 0 }
								aria-label={ `${ formatDay( d.date, 'F j, Y' ) }: ${ format( d.value ) }` }
								onMouseEnter={ () => setActive( i ) }
								onFocus={ () => setActive( i ) }
								onBlur={ () => setActive( null ) }
							/>
							<path
								className={ `vbfc-chart__bar ${ active === i ? 'is-active' : '' }` }
								d={ roundedTopBar(
									x,
									y( d.value ),
									barW,
									h,
									4
								) }
								pointerEvents="none"
							/>
							{ i % labelEvery === 0 && (
								<text
									className="vbfc-chart__x-label"
									x={ MARGIN.left + i * slot + slot / 2 }
									y={ HEIGHT - 8 }
									textAnchor="middle"
								>
									{ formatDay( d.date ) }
								</text>
							) }
						</g>
					);
				} ) }
				<line
					className="vbfc-chart__baseline"
					x1={ MARGIN.left }
					x2={ MARGIN.left + innerW }
					y1={ MARGIN.top + innerH }
					y2={ MARGIN.top + innerH }
				/>
			</svg>
			{ activeItem && (
				<div
					className="vbfc-chart__tooltip"
					style={ {
						left: Math.min(
							width - 150,
							Math.max(
								0,
								MARGIN.left + active * slot + slot / 2 - 70
							)
						),
						top: Math.max( 0, y( activeItem.value ) - 56 ),
					} }
					role="status"
				>
					<span className="vbfc-chart__tooltip-date">
						{ formatDay( activeItem.date, 'F j, Y' ) }
					</span>
					<strong>{ format( activeItem.value ) }</strong>{ ' ' }
					<span>{ label }</span>
				</div>
			) }
			<button
				type="button"
				className="vbfc-chart__table-toggle button-link"
				onClick={ () => setShowTable( ( v ) => ! v ) }
				aria-expanded={ showTable }
			>
				{ showTable
					? __( 'Hide data table', 'video-block-for-cloudflare' )
					: __( 'Show data table', 'video-block-for-cloudflare' ) }
			</button>
			{ showTable && (
				<table className="widefat striped vbfc-chart__table">
					<thead>
						<tr>
							<th scope="col">
								{ __( 'Date', 'video-block-for-cloudflare' ) }
							</th>
							<th scope="col">{ label }</th>
						</tr>
					</thead>
					<tbody>
						{ data.map( ( d ) => (
							<tr key={ d.date }>
								<td>{ formatDay( d.date, 'F j, Y' ) }</td>
								<td>{ format( d.value ) }</td>
							</tr>
						) ) }
					</tbody>
				</table>
			) }
		</div>
	);
}

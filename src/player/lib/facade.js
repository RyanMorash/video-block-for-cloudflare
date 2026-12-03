/**
 * Client-side facade markup (same structure as PHP `Player_Renderer`), used
 * when playlists swap the stage video.
 */

import { sprintf } from '@wordpress/i18n';

import { t } from './settings';

const SVG_NS = 'http://www.w3.org/2000/svg';

/**
 * Create the play icon SVG.
 *
 * @param {Document} doc Document.
 * @return {SVGElement} Icon.
 */
export function createPlayIcon( doc ) {
	const svg = doc.createElementNS( SVG_NS, 'svg' );
	svg.setAttribute( 'viewBox', '0 0 64 64' );
	svg.setAttribute( 'width', '64' );
	svg.setAttribute( 'height', '64' );
	svg.setAttribute( 'aria-hidden', 'true' );
	svg.setAttribute( 'focusable', 'false' );
	const circle = doc.createElementNS( SVG_NS, 'circle' );
	circle.setAttribute( 'cx', '32' );
	circle.setAttribute( 'cy', '32' );
	circle.setAttribute( 'r', '32' );
	circle.setAttribute( 'class', 'vbfc-player__play-bg' );
	const path = doc.createElementNS( SVG_NS, 'path' );
	path.setAttribute(
		'd',
		'M26 20.5v23a1 1 0 0 0 1.5.86l19-11.5a1 1 0 0 0 0-1.72l-19-11.5A1 1 0 0 0 26 20.5z'
	);
	path.setAttribute( 'class', 'vbfc-player__play-icon' );
	svg.append( circle, path );
	return svg;
}

/**
 * Build a facade element.
 *
 * @param {Document} doc       Document.
 * @param {Object}   rawConfig Raw player config (serialised as-is into the data attribute).
 * @return {HTMLDivElement} Facade.
 */
export function renderFacade( doc, rawConfig ) {
	const config = rawConfig || {};
	const facade = doc.createElement( 'div' );
	facade.className = 'vbfc-player__facade';
	facade.setAttribute( 'data-vbfc-player', JSON.stringify( config ) );

	if ( config.poster ) {
		const img = doc.createElement( 'img' );
		img.className = 'vbfc-player__poster';
		img.src = config.poster;
		img.alt = '';
		img.decoding = 'async';
		facade.appendChild( img );
	}

	const button = doc.createElement( 'button' );
	button.type = 'button';
	button.className = 'vbfc-player__play';
	button.setAttribute(
		'aria-label',
		config.title
			? sprintf( t( 'playVideo', config ), config.title )
			: t( 'playVideoUntitled', config )
	);
	button.appendChild( createPlayIcon( doc ) );
	facade.appendChild( button );

	return facade;
}

/**
 * Render an error message in place of a facade's content.
 *
 * @param {Element} facade  Facade.
 * @param {string}  message Message.
 */
export function renderFacadeError( facade, message ) {
	const doc = facade.ownerDocument;
	const box = doc.createElement( 'div' );
	box.className = 'vbfc-player__error';
	box.setAttribute( 'role', 'alert' );
	box.textContent = message;
	const poster = facade.querySelector( '.vbfc-player__poster' );
	facade.replaceChildren( ...( poster ? [ poster ] : [] ), box );
	facade.classList.add( 'has-error' );
}

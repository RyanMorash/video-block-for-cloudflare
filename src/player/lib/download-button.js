/**
 * Control-bar "Download" button (`vjs-vbfc-download`).
 */

import videojs from 'video.js';

import { t } from './settings';

const Button = videojs.getComponent( 'Button' );

export const DOWNLOAD_COMPONENT = 'VbfcDownloadButton';

class VbfcDownloadButton extends Button {
	/**
	 * @param {Object} player  Player.
	 * @param {Object} options Options: `url`, `title`, `config`.
	 */
	constructor( player, options = {} ) {
		super( player, options );
		this.controlText( t( 'download', options.config ) );
		const placeholder = this.el().querySelector( '.vjs-icon-placeholder' );
		if ( placeholder ) {
			placeholder.classList.add( 'vjs-icon-file-download' );
		}
	}

	buildCSSClass() {
		return `vjs-vbfc-download vjs-control vjs-button ${ super.buildCSSClass() }`;
	}

	/**
	 * Update the URL (e.g. after a token refresh).
	 *
	 * @param {string} url Download URL.
	 */
	setUrl( url ) {
		this.options_.url = url;
		if ( url ) {
			this.show();
		} else {
			this.hide();
		}
	}

	handleClick( event ) {
		if ( event ) {
			event.preventDefault();
		}
		const url = this.options_.url;
		if ( ! url ) {
			return;
		}
		const doc = this.el().ownerDocument;
		const link = doc.createElement( 'a' );
		link.href = url;
		link.target = '_blank';
		link.rel = 'noopener noreferrer';
		const name = String( this.options_.title || 'video' )
			.replace( /[^\p{L}\p{N}_ -]+/gu, '' )
			.trim();
		link.setAttribute( 'download', `${ name || 'video' }.mp4` );
		link.style.display = 'none';
		doc.body.appendChild( link );
		link.click();
		link.remove();
		this.player().pause();
	}
}

if ( ! videojs.getComponent( DOWNLOAD_COMPONENT ) ) {
	videojs.registerComponent( DOWNLOAD_COMPONENT, VbfcDownloadButton );
}

/**
 * Add the download button to a player's control bar (before fullscreen), or
 * update the URL of the existing one.
 *
 * @param {Object} player Player.
 * @param {Object} config Normalised config.
 * @return {Object|null} The button component or null.
 */
export function addDownloadButton( player, config ) {
	const controlBar = player.getChild( 'ControlBar' );
	if ( ! controlBar ) {
		return null;
	}
	const existing = controlBar.getChild( DOWNLOAD_COMPONENT );
	if ( existing ) {
		// Hides the button when the URL went away (e.g. token refresh).
		existing.setUrl( config.download || null );
		return existing;
	}
	if ( ! config.download ) {
		return null;
	}
	const fullscreen = controlBar.getChild( 'FullscreenToggle' );
	const children = controlBar.children();
	const index = fullscreen ? children.indexOf( fullscreen ) : children.length;
	return controlBar.addChild(
		DOWNLOAD_COMPONENT,
		{ url: config.download, title: config.title, config },
		index
	);
}

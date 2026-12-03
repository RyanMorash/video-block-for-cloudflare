/**
 * Admin dashboard entry (Media → Cloudflare Stream). Renders into #vbfc-admin.
 */

/**
 * WordPress dependencies
 */
import { createRoot } from '@wordpress/element';
import domReady from '@wordpress/dom-ready';
import '@wordpress/notices';

/**
 * Styles (the DataViews stylesheet is pulled in by style.scss so that it is
 * bundled by css-loader instead of being treated as a script external).
 */
import './style.scss';

/**
 * Internal dependencies
 */
import App from './App';

domReady( () => {
	const container = document.getElementById( 'vbfc-admin' );
	if ( ! container ) {
		return;
	}
	createRoot( container ).render( <App /> );
} );

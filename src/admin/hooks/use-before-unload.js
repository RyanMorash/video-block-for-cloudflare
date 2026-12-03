/**
 * WordPress dependencies
 */
import { useEffect } from '@wordpress/element';

/**
 * Asks the browser to confirm leaving the page while `when` is true.
 *
 * @param {boolean} when Whether to guard.
 */
export default function useBeforeUnload( when ) {
	useEffect( () => {
		if ( ! when ) {
			return;
		}
		const handler = ( event ) => {
			event.preventDefault();
			// Legacy browsers require returnValue to be set.
			event.returnValue = '';
			return '';
		};
		window.addEventListener( 'beforeunload', handler );
		return () => window.removeEventListener( 'beforeunload', handler );
	}, [ when ] );
}

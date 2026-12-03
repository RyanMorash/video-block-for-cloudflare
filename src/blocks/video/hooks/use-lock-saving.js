/**
 * Lock post saving/autosaving while a video upload or import is running.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later).
 */
import { useRegistry } from '@wordpress/data';
import { useEffect } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

export const UPLOAD_IN_PROGRESS_NOTICE_ID = 'vbfc-upload-in-progress';

// Locks held by block instances; the notice stays until the last is released.
const activeLocks = new Set();

/**
 * Get the actions of a store if it is registered.
 *
 * @param {Object} registry  Data registry.
 * @param {string} storeName Store name.
 * @return {Object|null} Actions.
 */
function getActions( registry, storeName ) {
	try {
		const selectors = registry.select( storeName );
		if ( ! selectors ) {
			return null;
		}
		return registry.dispatch( storeName ) || null;
	} catch {
		return null;
	}
}

/**
 * Hook.
 *
 * @param {boolean} isBusy   Whether an upload/import is in progress.
 * @param {string}  clientId Block client ID (lock name `vbfc-upload-{clientId}`).
 */
export default function useLockSaving( isBusy, clientId ) {
	const registry = useRegistry();

	useEffect( () => {
		if ( ! isBusy ) {
			return;
		}
		const lockName = `vbfc-upload-${ clientId }`;
		// The editor store is missing outside the post editor (e.g. widgets).
		const editor = getActions( registry, 'core/editor' );
		const notices = getActions( registry, 'core/notices' );

		editor?.lockPostSaving?.( lockName );
		editor?.lockPostAutosaving?.( lockName );
		activeLocks.add( lockName );
		notices?.createWarningNotice?.(
			__(
				'Finish your video upload to save or publish this post.',
				'video-block-for-cloudflare'
			),
			{ id: UPLOAD_IN_PROGRESS_NOTICE_ID, isDismissible: false }
		);

		const onBeforeUnload = ( event ) => {
			event.preventDefault();
			event.returnValue = '';
		};
		window.addEventListener( 'beforeunload', onBeforeUnload );

		return () => {
			window.removeEventListener( 'beforeunload', onBeforeUnload );
			editor?.unlockPostSaving?.( lockName );
			editor?.unlockPostAutosaving?.( lockName );
			activeLocks.delete( lockName );
			if ( activeLocks.size === 0 ) {
				notices?.removeNotice?.( UPLOAD_IN_PROGRESS_NOTICE_ID );
			}
		};
	}, [ isBusy, clientId, registry ] );
}

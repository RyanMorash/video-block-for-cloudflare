/**
 * WordPress dependencies
 */
import { useDispatch } from '@wordpress/data';
import { store as noticesStore } from '@wordpress/notices';
import { useMemo } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { errorMessage } from '../utils';

/**
 * Snackbar helpers backed by the `core/notices` store.
 *
 * @return {{success: Function, error: Function, info: Function}} Helpers.
 */
export default function useNotices() {
	const { createSuccessNotice, createErrorNotice, createInfoNotice } =
		useDispatch( noticesStore );

	return useMemo(
		() => ( {
			success: ( message, options = {} ) =>
				createSuccessNotice( message, {
					type: 'snackbar',
					...options,
				} ),
			info: ( message, options = {} ) =>
				createInfoNotice( message, { type: 'snackbar', ...options } ),
			error: ( error, fallback, options = {} ) =>
				createErrorNotice( errorMessage( error, fallback ), {
					type: 'snackbar',
					explicitDismiss: true,
					...options,
				} ),
		} ),
		[ createSuccessNotice, createErrorNotice, createInfoNotice ]
	);
}

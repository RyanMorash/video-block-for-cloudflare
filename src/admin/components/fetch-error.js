/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { Notice } from '@wordpress/components';

/**
 * Internal dependencies
 */
import { errorMessage } from '../utils';

/**
 * Error notice with a Retry action.
 *
 * @param {Object}   props         Props.
 * @param {*}        props.error   Error.
 * @param {Function} props.onRetry Retry callback.
 * @return {Element} Notice.
 */
export default function FetchError( { error, onRetry } ) {
	return (
		<Notice
			status="error"
			isDismissible={ false }
			className="vbfc-fetch-error"
			actions={
				onRetry
					? [
							{
								label: __(
									'Retry',
									'video-block-for-cloudflare'
								),
								onClick: onRetry,
							},
						]
					: []
			}
		>
			{ errorMessage(
				error,
				__( 'Could not load data.', 'video-block-for-cloudflare' )
			) }
		</Notice>
	);
}

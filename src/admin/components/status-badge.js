/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

const LABELS = {
	pendingupload: () =>
		__( 'Waiting for upload', 'video-block-for-cloudflare' ),
	downloading: () => __( 'Downloading', 'video-block-for-cloudflare' ),
	queued: () => __( 'Queued', 'video-block-for-cloudflare' ),
	inprogress: () => __( 'Processing', 'video-block-for-cloudflare' ),
	ready: () => __( 'Ready', 'video-block-for-cloudflare' ),
	error: () => __( 'Failed', 'video-block-for-cloudflare' ),
	local: () => __( 'Local only', 'video-block-for-cloudflare' ),
};

/**
 * Human readable status label.
 *
 * @param {string} status Status.
 * @param {number} pct    Progress percent.
 * @return {string} Label.
 */
export function statusLabel( status, pct ) {
	if ( status === 'inprogress' && pct > 0 && pct < 100 ) {
		return sprintf(
			/* translators: %d: processing percentage */
			__( 'Processing %d%%', 'video-block-for-cloudflare' ),
			Math.round( pct )
		);
	}
	const label = LABELS[ status ];
	return label
		? label()
		: status || __( 'Unknown', 'video-block-for-cloudflare' );
}

function intent( status ) {
	switch ( status ) {
		case 'ready':
			return 'success';
		case 'error':
			return 'error';
		case 'local':
			return 'default';
		default:
			return 'warning';
	}
}

/**
 * Status pill used in the library and details screens.
 *
 * @param {Object} props        Props.
 * @param {string} props.status Status.
 * @param {number} props.pct    Percent.
 * @param {string} props.error  Error message for failures.
 * @return {Element} Badge.
 */
export default function StatusBadge( { status, pct = 0, error = '' } ) {
	return (
		<span
			className={ `vbfc-status-badge is-${ intent( status ) }` }
			title={ status === 'error' && error ? error : undefined }
		>
			{ statusLabel( status, pct ) }
		</span>
	);
}

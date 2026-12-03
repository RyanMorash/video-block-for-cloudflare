/**
 * Notice shown when the plugin has no verified Cloudflare connection.
 */

/**
 * WordPress dependencies
 */
import { ExternalLink, Notice } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { settingsUrl } from '../utils';

export default function NotConfiguredNotice() {
	const url = settingsUrl();
	return (
		<Notice
			className="vbfc-playlist-editor__notice"
			status="warning"
			isDismissible={ false }
		>
			{ __(
				'Cloudflare Stream is not connected yet. Add your account ID and API token to add videos.',
				'video-block-for-cloudflare'
			) }
			{ url && (
				<>
					{ ' ' }
					<ExternalLink href={ url }>
						{ __( 'Open settings', 'video-block-for-cloudflare' ) }
					</ExternalLink>
				</>
			) }
		</Notice>
	);
}

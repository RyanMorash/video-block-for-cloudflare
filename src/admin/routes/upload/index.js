/**
 * Upload screen: dropzone + file picker, privacy for new uploads, upload
 * queue with pause/resume/cancel and the storage meter.
 */

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { Card, CardBody } from '@wordpress/components';
import { useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { PrivacySelect } from '../../../components';
import UploadDropzone from '../../components/upload-dropzone';
import UploadQueue from '../../components/upload-queue';
import StorageMeter from '../../components/storage-meter';
import { Link } from '../../router';
import { useAdminConfig } from '../../config';

export default function UploadScreen() {
	const { settings } = useAdminConfig();
	const [ privacy, setPrivacy ] = useState( 2 );
	return (
		<div className="vbfc-screen vbfc-screen--upload">
			<p className="vbfc-breadcrumb">
				<Link to="/library">
					{ __( '← Back to library', 'video-block-for-cloudflare' ) }
				</Link>
			</p>
			<div className="vbfc-upload-layout">
				<div className="vbfc-upload-layout__main">
					<UploadDropzone privacy={ privacy } />
					<UploadQueue />
				</div>
				<aside className="vbfc-upload-layout__side">
					<Card>
						<CardBody>
							<PrivacySelect
								siteDefaultPrivate={
									!! settings?.private_for_site
								}
								label={ __(
									'Privacy for new uploads',
									'video-block-for-cloudflare'
								) }
								value={ privacy }
								onChange={ ( value ) =>
									setPrivacy( Number( value ) )
								}
							/>
							<p className="vbfc-help">
								{ __(
									'Private videos require signed URLs; only visitors allowed to view the post they are embedded in can play them.',
									'video-block-for-cloudflare'
								) }
							</p>
						</CardBody>
					</Card>
					<Card>
						<CardBody>
							<StorageMeter />
						</CardBody>
					</Card>
				</aside>
			</div>
		</div>
	);
}

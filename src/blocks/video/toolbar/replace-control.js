/**
 * Replace control: upload a new file, pick from the library or paste a URL.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later) — ReplaceControl.
 */
import { MediaReplaceFlow } from '@wordpress/block-editor';

/**
 * Internal dependencies
 */
import { getAcceptAttribute } from '../utils';

/**
 * ReplaceControl.
 *
 * @param {Object}   props               Props.
 * @param {Object}   props.attributes    Attributes.
 * @param {Function} props.onUploadFile  Called with a File.
 * @param {Function} props.onSelectMedia Called with a media library item.
 * @param {Function} props.onSelectURL   Called with a URL.
 * @return {Element} Control.
 */
export default function ReplaceControl( {
	attributes,
	onUploadFile,
	onSelectMedia,
	onSelectURL,
} ) {
	const onSelect = ( media ) => {
		const first = media?.[ 0 ];
		if (
			first &&
			typeof first === 'object' &&
			'size' in first &&
			'name' in first &&
			! first.id
		) {
			onUploadFile( first );
			return;
		}
		if ( media?.id ) {
			onSelectMedia( media );
		}
	};

	return (
		<MediaReplaceFlow
			mediaId={ attributes.id }
			mediaURL={ attributes.src || '' }
			handleUpload={ false }
			accept={ getAcceptAttribute() }
			allowedTypes={ [ 'video' ] }
			onSelect={ onSelect }
			onSelectURL={ onSelectURL }
		/>
	);
}

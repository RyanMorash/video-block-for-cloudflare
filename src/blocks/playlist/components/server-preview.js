/**
 * Canvas preview of a playlist block, rendered by the same PHP callback as
 * the front end (`Playlists::render_block` / `render_latest_block`) through
 * the block renderer endpoint. The `vbfc-player` stylesheet is a block style,
 * so the markup looks exactly like the site; it is inert in the editor.
 */

/**
 * WordPress dependencies
 */
import { Disabled, Placeholder, Spinner } from '@wordpress/components';
import { useMemo } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import ServerSideRender from '@wordpress/server-side-render';

/**
 * @param {Object}  props
 * @param {string}  props.block             Block name.
 * @param {Object}  props.attributes        Block attributes.
 * @param {Element} props.icon              Placeholder icon.
 * @param {string}  props.label             Placeholder label.
 * @param {string}  props.emptyInstructions Text when the render is empty.
 * @return {Element} Preview.
 */
export default function ServerPreview( {
	block,
	attributes,
	icon,
	label,
	emptyInstructions,
} ) {
	// Alignment and custom classes are applied by the editor wrapper already.
	const previewAttributes = useMemo( () => {
		const { align, className, ...rest } = attributes;
		return rest;
	}, [ attributes ] );

	const EmptyResponsePlaceholder = useMemo(
		() =>
			function Empty() {
				return (
					<Placeholder
						icon={ icon }
						label={ label }
						instructions={ emptyInstructions }
					/>
				);
			},
		[ icon, label, emptyInstructions ]
	);

	const ErrorResponsePlaceholder = useMemo(
		() =>
			function ErrorPlaceholder( { response } ) {
				const message = response?.errorMsg;
				return (
					<Placeholder
						icon={ icon }
						label={ label }
						instructions={
							message
								? message
								: __(
										'The preview could not be loaded.',
										'video-block-for-cloudflare'
									)
						}
					/>
				);
			},
		[ icon, label ]
	);

	const LoadingResponsePlaceholder = useMemo(
		() =>
			function Loading( { children } ) {
				return (
					<div className="vbfc-playlist-editor__preview-loading">
						{ children }
						<span className="vbfc-playlist-editor__preview-spinner">
							<Spinner />
						</span>
					</div>
				);
			},
		[]
	);

	return (
		<Disabled className="vbfc-playlist-editor__preview">
			<ServerSideRender
				block={ block }
				attributes={ previewAttributes }
				httpMethod="POST"
				EmptyResponsePlaceholder={ EmptyResponsePlaceholder }
				ErrorResponsePlaceholder={ ErrorResponsePlaceholder }
				LoadingResponsePlaceholder={ LoadingResponsePlaceholder }
			/>
		</Disabled>
	);
}

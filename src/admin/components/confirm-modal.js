/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { Button, Modal, Flex } from '@wordpress/components';
import { useState } from '@wordpress/element';

/**
 * Generic confirmation modal (destructive by default).
 *
 * @param {Object}   props              Props.
 * @param {string}   props.title        Title.
 * @param {*}        props.children     Body.
 * @param {string}   props.confirmLabel Confirm label.
 * @param {Function} props.onConfirm    Async confirm handler.
 * @param {Function} props.onClose      Close handler.
 * @param {boolean}  props.destructive  Style confirm as destructive.
 * @return {Element} Modal.
 */
export default function ConfirmModal( {
	title,
	children,
	confirmLabel,
	onConfirm,
	onClose,
	destructive = true,
} ) {
	const [ busy, setBusy ] = useState( false );
	const handleConfirm = async () => {
		setBusy( true );
		try {
			await onConfirm();
		} finally {
			setBusy( false );
		}
	};
	return (
		<Modal
			title={ title }
			onRequestClose={ busy ? () => {} : onClose }
			size="small"
		>
			<div className="vbfc-confirm-modal__body">{ children }</div>
			<Flex justify="flex-end" className="vbfc-confirm-modal__actions">
				<Button
					variant="tertiary"
					onClick={ onClose }
					disabled={ busy }
					__next40pxDefaultSize
				>
					{ __( 'Cancel', 'video-block-for-cloudflare' ) }
				</Button>
				<Button
					variant="primary"
					isDestructive={ destructive }
					onClick={ handleConfirm }
					isBusy={ busy }
					disabled={ busy }
					__next40pxDefaultSize
				>
					{ confirmLabel ||
						__( 'Confirm', 'video-block-for-cloudflare' ) }
				</Button>
			</Flex>
		</Modal>
	);
}

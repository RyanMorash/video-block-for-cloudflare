/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { Button } from '@wordpress/components';
import { useCopyToClipboard } from '@wordpress/compose';
import { useState, useEffect } from '@wordpress/element';
import { copy as copyIcon, check } from '@wordpress/icons';

/**
 * Button that copies `text` to the clipboard and briefly confirms.
 *
 * @param {Object}  props           Props.
 * @param {string}  props.text      Text to copy.
 * @param {string}  props.label     Accessible label.
 * @param {boolean} props.showLabel Show the label text instead of an icon-only button.
 * @return {Element} Button.
 */
export default function CopyButton( { text, label, showLabel = false } ) {
	const [ copied, setCopied ] = useState( false );
	const ref = useCopyToClipboard( text, () => setCopied( true ) );

	useEffect( () => {
		if ( ! copied ) {
			return;
		}
		const timer = setTimeout( () => setCopied( false ), 2000 );
		return () => clearTimeout( timer );
	}, [ copied ] );

	const resolvedLabel = copied
		? __( 'Copied!', 'video-block-for-cloudflare' )
		: label || __( 'Copy', 'video-block-for-cloudflare' );

	return (
		<Button
			ref={ ref }
			size="small"
			variant={ showLabel ? 'secondary' : 'tertiary' }
			icon={ copied ? check : copyIcon }
			label={ resolvedLabel }
			showTooltip={ ! showLabel }
			disabled={ ! text }
		>
			{ showLabel ? resolvedLabel : null }
		</Button>
	);
}

/**
 * Copies text programmatically (for DataViews actions).
 *
 * @param {string} text Text.
 * @return {Promise<void>} Resolves when copied.
 */
export async function copyText( text ) {
	if ( window.navigator?.clipboard?.writeText && window.isSecureContext ) {
		await window.navigator.clipboard.writeText( text );
		return;
	}
	const textarea = document.createElement( 'textarea' );
	textarea.value = text;
	textarea.setAttribute( 'readonly', '' );
	textarea.style.position = 'fixed';
	textarea.style.opacity = '0';
	document.body.appendChild( textarea );
	textarea.select();
	try {
		document.execCommand( 'copy' );
	} finally {
		document.body.removeChild( textarea );
	}
}

/**
 * DOM CustomEvents mirroring player events (`vbfc:ready`, `vbfc:play`,
 * `vbfc:pause`, `vbfc:ended`), dispatched on the player's figure so themes and
 * other plugins can listen without touching video.js.
 */

/**
 * Dispatch a bubbling CustomEvent using the element's own window (editor iframe safe).
 *
 * @param {Element} target Event target.
 * @param {string}  type   Event type.
 * @param {Object}  detail Detail.
 * @return {boolean} dispatchEvent result.
 */
export function dispatch( target, type, detail ) {
	if ( ! target ) {
		return true;
	}
	const view =
		( target.ownerDocument && target.ownerDocument.defaultView ) || window;
	const EventCtor = view.CustomEvent || window.CustomEvent;
	return target.dispatchEvent(
		new EventCtor( type, { bubbles: true, cancelable: false, detail } )
	);
}

/**
 * Wire player events to DOM events.
 *
 * @param {Object}   player    Player.
 * @param {Element}  target    Element receiving the events.
 * @param {Object}   config    Normalised config.
 * @param {Function} isPreview Returns true while preview-on-hover is active.
 * @return {Function} Cleanup.
 */
export function setupDomEvents( player, target, config, isPreview ) {
	const detail = ( extra = {} ) => ( {
		player,
		uid: config.uid,
		preview: !! ( isPreview && isPreview() ),
		...extra,
	} );
	const onPlay = () => dispatch( target, 'vbfc:play', detail() );
	const onPause = () => dispatch( target, 'vbfc:pause', detail() );
	const onEnded = () => {
		if ( isPreview && isPreview() ) {
			return;
		}
		dispatch( target, 'vbfc:ended', detail() );
	};

	player.on( 'play', onPlay );
	player.on( 'pause', onPause );
	player.on( 'ended', onEnded );
	player.ready( () => dispatch( target, 'vbfc:ready', detail() ) );

	return () => {
		if ( player.isDisposed() ) {
			return;
		}
		player.off( 'play', onPlay );
		player.off( 'pause', onPause );
		player.off( 'ended', onEnded );
	};
}

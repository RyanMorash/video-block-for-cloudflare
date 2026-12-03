/**
 * PosterPicker: choose a poster frame from the video timeline. The preview is
 * the Cloudflare Stream thumbnail for the selected time, so it is instant and
 * needs no server-side generation (VideoPress "Pick from video frame").
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later).
 */
import { Spinner } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { thumbnailUrl } from '../../shared/url';
import TimestampControl, { formatSeconds } from '../timestamp-control';

import './editor.scss';

/**
 * PosterPicker.
 *
 * @param {Object}   props          Props.
 * @param {string}   props.uid      Stream UID.
 * @param {number}   props.duration Video duration (seconds).
 * @param {Object}   props.value    `{ atTime }` in milliseconds (posterData shape).
 * @param {Function} props.onChange Called with `{ atTime }` (milliseconds).
 * @param {string}   props.token    Signed playback token (private videos).
 * @param {boolean}  props.disabled Disable the control.
 * @param {string}   props.label    Label for the time control.
 * @return {Element} Component.
 */
export default function PosterPicker( {
	uid,
	duration = 0,
	value = {},
	onChange,
	token = '',
	disabled = false,
	label,
} ) {
	const initialSeconds = Math.max(
		0,
		( Number( value?.atTime ) || 0 ) / 1000
	);
	const [ seconds, setSeconds ] = useState( initialSeconds );
	const [ previewSeconds, setPreviewSeconds ] = useState( initialSeconds );
	const [ isLoading, setIsLoading ] = useState( true );
	const [ hasError, setHasError ] = useState( false );
	const imgRef = useRef();

	useEffect( () => {
		const next = Math.max( 0, ( Number( value?.atTime ) || 0 ) / 1000 );
		setSeconds( next );
		setPreviewSeconds( next );
	}, [ value?.atTime ] );

	const subject = token || uid;
	const src = subject
		? thumbnailUrl( subject, {
				time: Math.round( previewSeconds * 10 ) / 10,
				height: 360,
			} )
		: '';

	useEffect( () => {
		setIsLoading( true );
		setHasError( false );
		// Cached images may already be complete before React attaches handlers.
		if ( imgRef.current?.complete && imgRef.current?.naturalWidth ) {
			setIsLoading( false );
		}
	}, [ src ] );

	const max = duration > 0 ? Math.max( 0, duration - 0.1 ) : 0;

	return (
		<div
			className={ `vbfc-poster-picker${ disabled ? ' is-disabled' : '' }` }
		>
			<div className="vbfc-poster-picker__preview">
				{ src && (
					<img
						ref={ imgRef }
						src={ src }
						alt={ sprintf(
							/* translators: %s: timestamp, e.g. 1:05 */
							__(
								'Video frame at %s',
								'video-block-for-cloudflare'
							),
							formatSeconds( previewSeconds )
						) }
						onLoad={ () => setIsLoading( false ) }
						onError={ () => {
							setIsLoading( false );
							setHasError( true );
						} }
					/>
				) }
				{ isLoading && src && (
					<div className="vbfc-poster-picker__loading">
						<Spinner />
					</div>
				) }
				{ hasError && (
					<div className="vbfc-poster-picker__error">
						{ __(
							'The frame preview is not available yet. It will be once the video has finished processing.',
							'video-block-for-cloudflare'
						) }
					</div>
				) }
			</div>
			<TimestampControl
				label={
					label || __( 'Video frame', 'video-block-for-cloudflare' )
				}
				help={ __(
					'Use the slider or the time fields to choose the frame shown before the video plays.',
					'video-block-for-cloudflare'
				) }
				value={ seconds }
				max={ max || undefined }
				disabled={ disabled || ! duration }
				decimalPlaces={ 1 }
				step={ 0.1 }
				wait={ 250 }
				onChange={ setSeconds }
				onDebounceChange={ ( next ) => {
					setPreviewSeconds( next );
					onChange?.( { atTime: Math.round( next * 1000 ) } );
				} }
			/>
		</div>
	);
}

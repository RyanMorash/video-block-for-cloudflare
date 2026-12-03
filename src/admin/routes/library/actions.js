/**
 * DataViews actions for the library (single + bulk).
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later).
 */

/**
 * External dependencies
 */
import { useQueryClient } from '@tanstack/react-query';

/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { Button, Flex } from '@wordpress/components';
import { useMemo, useState } from '@wordpress/element';
import {
	pencil,
	link as linkIcon,
	trash,
	post as postAdd,
	unlock,
	lock,
	globe,
	upload as uploadIcon,
	download as downloadIcon,
	captureVideo,
} from '@wordpress/icons';

/**
 * Internal dependencies
 */
import {
	updateVideo,
	deleteVideo,
	promoteVideo,
	importVideo,
} from '../../../shared/api';
import { watchUrl } from '../../../shared/url';
import { navigate } from '../../router';
import { newPostUrlForUid } from '../../config';
import { copyText } from '../../components/copy-button';
import useNotices from '../../hooks/use-notices';
import { LIBRARY_KEY } from '../../hooks/use-library';
import { runLimited, errorMessage } from '../../utils';

function reportBulk( notices, { fulfilled, rejected }, messages ) {
	if ( fulfilled.length ) {
		notices.success( messages.success( fulfilled.length ) );
	}
	if ( rejected.length ) {
		notices.error(
			sprintf(
				/* translators: 1: number of failed items, 2: first error */
				_n(
					'%1$d item failed: %2$s',
					'%1$d items failed: %2$s',
					rejected.length,
					'video-block-for-cloudflare'
				),
				rejected.length,
				errorMessage( rejected[ 0 ].error )
			)
		);
	}
}

function DeleteModal( { items, closeModal, onActionPerformed } ) {
	const queryClient = useQueryClient();
	const notices = useNotices();
	const [ busy, setBusy ] = useState( false );

	const onDelete = async () => {
		setBusy( true );
		const result = await runLimited( items, ( item ) =>
			deleteVideo( item.attachmentId )
		);
		setBusy( false );
		reportBulk( notices, result, {
			success: ( count ) =>
				sprintf(
					/* translators: %d: number of videos */
					_n(
						'%d video deleted.',
						'%d videos deleted.',
						count,
						'video-block-for-cloudflare'
					),
					count
				),
		} );
		queryClient.invalidateQueries( { queryKey: LIBRARY_KEY } );
		queryClient.invalidateQueries( { queryKey: [ 'vbfc', 'storage' ] } );
		queryClient.invalidateQueries( { queryKey: [ 'vbfc', 'remote' ] } );
		if ( onActionPerformed ) {
			onActionPerformed( items );
		}
		if ( closeModal ) {
			closeModal();
		}
	};

	return (
		<div className="vbfc-delete-modal">
			<p>
				{ items.length === 1
					? sprintf(
							/* translators: %s: video title */
							__(
								'Are you sure you want to permanently delete “%s”? It will be removed from the Media Library and, depending on your settings, from Cloudflare Stream. Posts embedding it will stop playing it.',
								'video-block-for-cloudflare'
							),
							items[ 0 ].title || items[ 0 ].uid
						)
					: sprintf(
							/* translators: %d: number of videos */
							__(
								'Are you sure you want to permanently delete %d videos? They will be removed from the Media Library and, depending on your settings, from Cloudflare Stream.',
								'video-block-for-cloudflare'
							),
							items.length
						) }
			</p>
			<Flex justify="flex-end">
				<Button
					variant="tertiary"
					onClick={ closeModal }
					disabled={ busy }
					__next40pxDefaultSize
				>
					{ __( 'Cancel', 'video-block-for-cloudflare' ) }
				</Button>
				<Button
					variant="primary"
					isDestructive
					onClick={ onDelete }
					isBusy={ busy }
					disabled={ busy }
					__next40pxDefaultSize
				>
					{ __( 'Delete', 'video-block-for-cloudflare' ) }
				</Button>
			</Flex>
		</div>
	);
}

/**
 * Actions for Stream videos.
 *
 * @param {Object}   options                  Options.
 * @param {Function} options.onManageCaptions Opens the captions modal for an item.
 * @return {Array} Actions.
 */
export function useLibraryActions( { onManageCaptions } ) {
	const queryClient = useQueryClient();
	const notices = useNotices();

	return useMemo( () => {
		const setPrivacy = ( privacy, message ) => async ( items ) => {
			const result = await runLimited( items, ( item ) =>
				updateVideo( item.attachmentId, { privacy } )
			);
			reportBulk( notices, result, { success: message } );
			queryClient.invalidateQueries( { queryKey: LIBRARY_KEY } );
			result.fulfilled.forEach( ( { item, value } ) => {
				if ( value && value.id ) {
					queryClient.setQueryData(
						[ 'vbfc', 'video', item.attachmentId ],
						value
					);
				}
			} );
		};

		return [
			{
				id: 'edit',
				label: __( 'Edit details', 'video-block-for-cloudflare' ),
				icon: pencil,
				isPrimary: true,
				callback: ( [ item ] ) =>
					navigate( `/video/${ item.attachmentId }` ),
			},
			{
				id: 'copy-url',
				label: __( 'Copy watch URL', 'video-block-for-cloudflare' ),
				icon: linkIcon,
				isEligible: ( item ) => !! item.uid,
				callback: async ( [ item ] ) => {
					try {
						await copyText( item.watchUrl || watchUrl( item.uid ) );
						notices.success(
							__(
								'Watch URL copied.',
								'video-block-for-cloudflare'
							)
						);
					} catch ( e ) {
						notices.error( e );
					}
				},
			},
			{
				id: 'add-to-post',
				label: __( 'Add to new post', 'video-block-for-cloudflare' ),
				icon: postAdd,
				isEligible: ( item ) => !! item.uid,
				callback: ( [ item ] ) => {
					window.location.href = newPostUrlForUid( item.uid );
				},
			},
			{
				id: 'captions',
				label: __( 'Manage captions', 'video-block-for-cloudflare' ),
				icon: captureVideo,
				isEligible: ( item ) => !! item.uid && item.status === 'ready',
				callback: ( [ item ] ) => onManageCaptions( item ),
			},
			{
				id: 'make-public',
				label: __( 'Make public', 'video-block-for-cloudflare' ),
				icon: unlock,
				supportsBulk: true,
				isEligible: ( item ) => item.privacy !== 0,
				callback: setPrivacy( 0, ( count ) =>
					sprintf(
						/* translators: %d: number of videos */
						_n(
							'%d video is now public.',
							'%d videos are now public.',
							count,
							'video-block-for-cloudflare'
						),
						count
					)
				),
			},
			{
				id: 'make-private',
				label: __( 'Make private', 'video-block-for-cloudflare' ),
				icon: lock,
				supportsBulk: true,
				isEligible: ( item ) => item.privacy !== 1,
				callback: setPrivacy( 1, ( count ) =>
					sprintf(
						/* translators: %d: number of videos */
						_n(
							'%d video is now private.',
							'%d videos are now private.',
							count,
							'video-block-for-cloudflare'
						),
						count
					)
				),
			},
			{
				id: 'site-default',
				label: __(
					'Use site default privacy',
					'video-block-for-cloudflare'
				),
				icon: globe,
				supportsBulk: true,
				isEligible: ( item ) => item.privacy !== 2,
				callback: setPrivacy( 2, ( count ) =>
					sprintf(
						/* translators: %d: number of videos */
						_n(
							'%d video now follows the site default privacy.',
							'%d videos now follow the site default privacy.',
							count,
							'video-block-for-cloudflare'
						),
						count
					)
				),
			},
			{
				id: 'delete',
				label: __( 'Delete', 'video-block-for-cloudflare' ),
				icon: trash,
				supportsBulk: true,
				hideModalHeader: false,
				modalHeader: ( items ) =>
					items.length === 1
						? __( 'Delete video', 'video-block-for-cloudflare' )
						: __( 'Delete videos', 'video-block-for-cloudflare' ),
				RenderModal: DeleteModal,
			},
		];
	}, [ queryClient, notices, onManageCaptions ] );
}

/**
 * Actions for local (not yet uploaded) videos.
 *
 * @return {Array} Actions.
 */
export function useLocalActions() {
	const queryClient = useQueryClient();
	const notices = useNotices();

	return useMemo(
		() => [
			{
				id: 'promote',
				label: __(
					'Upload to Cloudflare Stream',
					'video-block-for-cloudflare'
				),
				icon: uploadIcon,
				isPrimary: true,
				supportsBulk: true,
				callback: async ( items ) => {
					notices.info(
						sprintf(
							/* translators: %d: number of videos */
							_n(
								'Uploading %d video to Cloudflare Stream…',
								'Uploading %d videos to Cloudflare Stream…',
								items.length,
								'video-block-for-cloudflare'
							),
							items.length
						)
					);
					const result = await runLimited(
						items,
						( item ) => promoteVideo( item.attachmentId ),
						2
					);
					reportBulk( notices, result, {
						success: ( count ) =>
							sprintf(
								/* translators: %d: number of videos */
								_n(
									'%d video sent to Cloudflare Stream. Processing has started.',
									'%d videos sent to Cloudflare Stream. Processing has started.',
									count,
									'video-block-for-cloudflare'
								),
								count
							),
					} );
					queryClient.invalidateQueries( { queryKey: LIBRARY_KEY } );
					queryClient.invalidateQueries( {
						queryKey: [ 'vbfc', 'storage' ],
					} );
				},
			},
			{
				id: 'open-file',
				label: __( 'Open file', 'video-block-for-cloudflare' ),
				icon: downloadIcon,
				isEligible: ( item ) => !! item.sourceUrl,
				callback: ( [ item ] ) => {
					window.open(
						item.sourceUrl,
						'_blank',
						'noopener,noreferrer'
					);
				},
			},
		],
		[ queryClient, notices ]
	);
}

/**
 * Actions for remote (Cloudflare-only) videos in the import panel.
 *
 * @return {Array} Actions.
 */
export function useRemoteActions() {
	const queryClient = useQueryClient();
	const notices = useNotices();

	return useMemo(
		() => [
			{
				id: 'import',
				label: __( 'Import', 'video-block-for-cloudflare' ),
				icon: uploadIcon,
				isPrimary: true,
				supportsBulk: true,
				isEligible: ( item ) => ! item.attachmentId,
				callback: async ( items ) => {
					const result = await runLimited( items, ( item ) =>
						importVideo( { uid: item.uid } )
					);
					reportBulk( notices, result, {
						success: ( count ) =>
							sprintf(
								/* translators: %d: number of videos */
								_n(
									'%d video imported into the Media Library.',
									'%d videos imported into the Media Library.',
									count,
									'video-block-for-cloudflare'
								),
								count
							),
					} );
					queryClient.invalidateQueries( {
						queryKey: [ 'vbfc', 'remote' ],
					} );
					queryClient.invalidateQueries( { queryKey: LIBRARY_KEY } );
				},
			},
			{
				id: 'open-imported',
				label: __( 'Edit details', 'video-block-for-cloudflare' ),
				icon: pencil,
				isEligible: ( item ) => !! item.attachmentId,
				callback: ( [ item ] ) =>
					navigate( `/video/${ item.attachmentId }` ),
			},
			{
				id: 'copy-uid',
				label: __( 'Copy video ID', 'video-block-for-cloudflare' ),
				icon: linkIcon,
				callback: async ( [ item ] ) => {
					try {
						await copyText( item.uid );
						notices.success(
							__(
								'Video ID copied.',
								'video-block-for-cloudflare'
							)
						);
					} catch ( e ) {
						notices.error( e );
					}
				},
			},
		],
		[ queryClient, notices ]
	);
}

/**
 * Video details editor (#/video/:id): preview, title/description with
 * dirty-state Save, chapters, poster, captions, trim, privacy/download/
 * rating/display embed/allowed origins, info card, delete, add to post.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later).
 */

/**
 * External dependencies
 */
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	DropdownMenu,
	MenuGroup,
	MenuItem,
	Notice,
	Spinner,
} from '@wordpress/components';
import { useState } from '@wordpress/element';
import {
	moreVertical,
	trash,
	download as downloadIcon,
	captureVideo,
	external,
	crop as scissors,
	post as postAdd,
} from '@wordpress/icons';

/**
 * Internal dependencies
 */
import {
	getVideo,
	updateVideo,
	deleteVideo,
	getDownload,
} from '../../../shared/api';
import { CaptionsModal, TrimModal } from '../../../components';
import { Link, navigate, useNavigationGuard } from '../../router';
import { newPostUrlForUid, mediaLibraryUrl } from '../../config';
import useNotices from '../../hooks/use-notices';
import useBeforeUnload from '../../hooks/use-before-unload';
import { LIBRARY_KEY } from '../../hooks/use-library';
import PreviewPlayer from '../../components/preview-player';
import ConfirmModal from '../../components/confirm-modal';
import FetchError from '../../components/fetch-error';
import StatusBadge from '../../components/status-badge';
import { isProcessingStatus } from '../../utils';
import useVideoForm from './use-video-form';
import {
	DetailsCard,
	PosterCard,
	CaptionsCard,
	PrivacyCard,
	InfoCard,
} from './cards';

function ProcessingPlaceholder( { video } ) {
	if ( video.status === 'error' ) {
		return (
			<div className="vbfc-preview-player is-placeholder is-error">
				<p>
					<strong>
						{ __(
							'Cloudflare could not process this video.',
							'video-block-for-cloudflare'
						) }
					</strong>
				</p>
				{ video.error && <p>{ video.error }</p> }
				<p>
					{ __(
						'Delete it and upload the file again, or try a different format.',
						'video-block-for-cloudflare'
					) }
				</p>
			</div>
		);
	}
	return (
		<div className="vbfc-preview-player is-placeholder">
			<Spinner />
			<p>
				<StatusBadge status={ video.status } pct={ video.pct } />
			</p>
			<p className="vbfc-help">
				{ __(
					'Cloudflare is preparing your video for streaming. This page updates automatically.',
					'video-block-for-cloudflare'
				) }
			</p>
			{ video.pct > 0 && (
				<div
					className="vbfc-progress"
					role="progressbar"
					aria-valuenow={ Math.round( video.pct ) }
					aria-valuemin={ 0 }
					aria-valuemax={ 100 }
				>
					<span style={ { width: `${ video.pct }%` } } />
				</div>
			) }
		</div>
	);
}

/**
 * @param {Object} props    Props.
 * @param {number} props.id Attachment ID.
 * @return {Element} Screen.
 */
export default function VideoDetailsScreen( { id } ) {
	const queryClient = useQueryClient();
	const notices = useNotices();
	const queryKey = [ 'vbfc', 'video', id ];
	const [ modal, setModal ] = useState( null );
	const [ downloading, setDownloading ] = useState( false );

	const {
		data: video,
		isLoading,
		isError,
		error,
		refetch,
	} = useQuery( {
		queryKey,
		queryFn: () => getVideo( id ),
		refetchInterval: ( query ) => {
			const status = query.state.data?.status;
			return status && isProcessingStatus( status ) ? 5000 : false;
		},
	} );

	const form = useVideoForm( video );
	useBeforeUnload( form.isDirty );
	useNavigationGuard(
		form.isDirty,
		__(
			'You have unsaved changes. Leave without saving?',
			'video-block-for-cloudflare'
		)
	);

	const applyVideo = ( next ) => {
		if ( next && next.id ) {
			queryClient.setQueryData( queryKey, next );
		} else {
			queryClient.invalidateQueries( { queryKey } );
		}
		queryClient.invalidateQueries( { queryKey: LIBRARY_KEY } );
	};

	const saveMutation = useMutation( {
		mutationFn: ( changes ) => updateVideo( id, changes ),
		onSuccess: ( next ) => {
			applyVideo( next );
			form.reset();
			notices.success(
				__( 'Video details saved.', 'video-block-for-cloudflare' )
			);
		},
		onError: ( e ) => notices.error( e ),
	} );

	// Poster changes apply immediately, outside the Save flow (VideoPress parity).
	const posterMutation = useMutation( {
		mutationFn: ( changes ) => updateVideo( id, changes ),
		onSuccess: ( next ) => {
			applyVideo( next );
			notices.success(
				__( 'Poster updated.', 'video-block-for-cloudflare' )
			);
		},
		onError: ( e ) => notices.error( e ),
	} );

	const onDownload = async () => {
		setDownloading( true );
		try {
			const result = await getDownload( id );
			if (
				result?.url &&
				( ! result.status || result.status === 'ready' )
			) {
				window.open( result.url, '_blank', 'noopener,noreferrer' );
			} else {
				notices.info(
					__(
						'Cloudflare is preparing the download. Please try again in a minute.',
						'video-block-for-cloudflare'
					)
				);
			}
		} catch ( e ) {
			notices.error( e );
		} finally {
			setDownloading( false );
		}
	};

	const onDelete = async () => {
		try {
			await deleteVideo( id );
			queryClient.removeQueries( { queryKey } );
			queryClient.invalidateQueries( { queryKey: LIBRARY_KEY } );
			queryClient.invalidateQueries( {
				queryKey: [ 'vbfc', 'storage' ],
			} );
			notices.success(
				__( 'Video deleted.', 'video-block-for-cloudflare' )
			);
			navigate( '/library', { force: true } );
		} catch ( e ) {
			notices.error( e );
			setModal( null );
		}
	};

	if ( isLoading ) {
		return (
			<div className="vbfc-screen vbfc-screen--loading">
				<Spinner />
			</div>
		);
	}

	if ( isError || ! video ) {
		return (
			<div className="vbfc-screen">
				<p className="vbfc-breadcrumb">
					<Link to="/library">
						{ __(
							'← Back to library',
							'video-block-for-cloudflare'
						) }
					</Link>
				</p>
				<FetchError error={ error } onRetry={ refetch } />
			</div>
		);
	}

	const isReady = video.status === 'ready';

	return (
		<div className="vbfc-screen vbfc-screen--video">
			<div className="vbfc-details-header">
				<div className="vbfc-details-header__title">
					<p className="vbfc-breadcrumb">
						<Link to="/library">
							{ __( 'Library', 'video-block-for-cloudflare' ) }
						</Link>
						{ ' / ' }
					</p>
					<h2>
						{ form.values.title ||
							video.title ||
							__( '(no title)', 'video-block-for-cloudflare' ) }
					</h2>
					<StatusBadge
						status={ video.status }
						pct={ video.pct }
						error={ video.error }
					/>
				</div>
				<div className="vbfc-details-header__actions">
					<Button
						variant="secondary"
						icon={ postAdd }
						href={ newPostUrlForUid( video.uid ) }
						disabled={ ! video.uid }
						__next40pxDefaultSize
					>
						{ __(
							'Add to new post',
							'video-block-for-cloudflare'
						) }
					</Button>
					<Button
						variant="primary"
						onClick={ () => saveMutation.mutate( form.changes ) }
						disabled={ ! form.isDirty || saveMutation.isPending }
						isBusy={ saveMutation.isPending }
						__next40pxDefaultSize
					>
						{ __( 'Save', 'video-block-for-cloudflare' ) }
					</Button>
					<DropdownMenu
						icon={ moreVertical }
						label={ __(
							'More actions',
							'video-block-for-cloudflare'
						) }
						toggleProps={ { size: 'compact' } }
					>
						{ ( { onClose } ) => (
							<>
								<MenuGroup>
									<MenuItem
										icon={ captureVideo }
										disabled={ ! isReady }
										onClick={ () => {
											setModal( 'captions' );
											onClose();
										} }
									>
										{ __(
											'Manage captions',
											'video-block-for-cloudflare'
										) }
									</MenuItem>
									<MenuItem
										icon={ scissors }
										disabled={
											! isReady ||
											! ( video.duration > 0 )
										}
										onClick={ () => {
											setModal( 'trim' );
											onClose();
										} }
									>
										{ video.original_uid
											? __(
													'Trim or restore',
													'video-block-for-cloudflare'
												)
											: __(
													'Trim video',
													'video-block-for-cloudflare'
												) }
									</MenuItem>
									<MenuItem
										icon={ downloadIcon }
										disabled={ ! isReady || downloading }
										onClick={ () => {
											onClose();
											onDownload();
										} }
									>
										{ __(
											'Download file',
											'video-block-for-cloudflare'
										) }
									</MenuItem>
									<MenuItem
										icon={ external }
										href={ mediaLibraryUrl( video.id ) }
										onClick={ onClose }
									>
										{ __(
											'Open in Media Library',
											'video-block-for-cloudflare'
										) }
									</MenuItem>
								</MenuGroup>
								<MenuGroup>
									<MenuItem
										icon={ trash }
										isDestructive
										onClick={ () => {
											setModal( 'delete' );
											onClose();
										} }
									>
										{ __(
											'Delete video',
											'video-block-for-cloudflare'
										) }
									</MenuItem>
								</MenuGroup>
							</>
						) }
					</DropdownMenu>
				</div>
			</div>

			{ form.isDirty && (
				<Notice
					status="warning"
					isDismissible={ false }
					className="vbfc-unsaved"
				>
					{ __(
						'You have unsaved changes.',
						'video-block-for-cloudflare'
					) }
				</Notice>
			) }

			<div className="vbfc-details-layout">
				<div className="vbfc-details-layout__main">
					{ isReady ? (
						<PreviewPlayer video={ video } />
					) : (
						<ProcessingPlaceholder video={ video } />
					) }
					<DetailsCard
						values={ form.values }
						setField={ form.setField }
						video={ video }
					/>
					<CaptionsCard
						video={ video }
						onManage={ () => setModal( 'captions' ) }
					/>
				</div>
				<aside className="vbfc-details-layout__side">
					<PosterCard
						video={ video }
						onUpdate={ ( changes ) =>
							posterMutation
								.mutateAsync( changes )
								.catch( () => {} )
						}
						busy={ posterMutation.isPending }
					/>
					<PrivacyCard
						values={ form.values }
						setField={ form.setField }
						video={ video }
						onDownload={ onDownload }
						downloading={ downloading }
					/>
					<InfoCard video={ video } />
				</aside>
			</div>

			{ modal === 'captions' && (
				<CaptionsModal
					attachmentId={ video.id }
					uid={ video.uid }
					onClose={ () => setModal( null ) }
					onChange={ () =>
						queryClient.invalidateQueries( { queryKey } )
					}
				/>
			) }
			{ modal === 'trim' && (
				<TrimModal
					attachmentId={ video.id }
					uid={ video.uid }
					duration={ video.duration }
					originalUid={ video.original_uid }
					onDone={ ( next ) => {
						applyVideo( next );
						setModal( null );
						notices.success(
							__(
								'Cloudflare is processing the trimmed video.',
								'video-block-for-cloudflare'
							)
						);
					} }
					onClose={ () => setModal( null ) }
				/>
			) }
			{ modal === 'delete' && (
				<ConfirmModal
					title={ __( 'Delete video', 'video-block-for-cloudflare' ) }
					confirmLabel={ __(
						'Delete',
						'video-block-for-cloudflare'
					) }
					onConfirm={ onDelete }
					onClose={ () => setModal( null ) }
				>
					<p>
						{ sprintf(
							/* translators: %s: video title */
							__(
								'Are you sure you want to permanently delete “%s”? Posts embedding it will stop playing it. This cannot be undone.',
								'video-block-for-cloudflare'
							),
							video.title || video.uid
						) }
					</p>
				</ConfirmModal>
			) }
		</div>
	);
}

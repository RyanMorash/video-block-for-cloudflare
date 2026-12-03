/**
 * Admin dashboard shell: providers, header, routing, snackbars and the
 * page-wide upload drop zone.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later).
 */

/**
 * External dependencies
 */
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { DropZone, SnackbarList } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { store as noticesStore } from '@wordpress/notices';
import { useEffect } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { ConfigProvider, useAdminConfig } from './config';
import { useRoute, navigate, Link } from './router';
import Header from './components/header';
import CredentialsGate from './components/credentials-gate';
import { useAddFiles } from './components/upload-dropzone';
import useUploadQueue, {
	hasActiveUploads,
	setUploadQueryClient,
} from './hooks/use-upload-queue';
import useBeforeUnload from './hooks/use-before-unload';
import LibraryScreen from './routes/library';
import UploadScreen from './routes/upload';
import VideoDetailsScreen from './routes/video';
import PlaylistsScreen from './routes/playlists';
import PlaylistEditorScreen from './routes/playlists/editor';
import StatsScreen from './routes/stats';
import SettingsScreen from './routes/settings';

export const queryClient = new QueryClient( {
	defaultOptions: {
		queries: {
			staleTime: 30 * 1000,
			retry: 1,
			refetchOnWindowFocus: false,
		},
	},
} );

setUploadQueryClient( queryClient );

function Snackbars() {
	const notices = useSelect(
		( select ) =>
			select( noticesStore )
				.getNotices()
				.filter( ( notice ) => notice.type === 'snackbar' ),
		[]
	);
	const { removeNotice } = useDispatch( noticesStore );
	return (
		<SnackbarList
			className="vbfc-admin__snackbars"
			notices={ notices }
			onRemove={ removeNotice }
		/>
	);
}

function NotFound() {
	return (
		<div className="vbfc-admin__not-found">
			<p>
				{ __(
					'This page does not exist.',
					'video-block-for-cloudflare'
				) }
			</p>
			<Link to="/library">
				{ __( 'Back to the library', 'video-block-for-cloudflare' ) }
			</Link>
		</div>
	);
}

function Screen( { route } ) {
	switch ( route.name ) {
		case 'library':
			return <LibraryScreen tab="videos" />;
		case 'library-local':
			return <LibraryScreen tab="local" />;
		case 'library-import':
			return <LibraryScreen tab="import" />;
		case 'upload':
			return <UploadScreen />;
		case 'video':
			return (
				<VideoDetailsScreen
					key={ route.params.id }
					id={ parseInt( route.params.id, 10 ) }
				/>
			);
		case 'playlists':
			return <PlaylistsScreen />;
		case 'playlist':
			return (
				<PlaylistEditorScreen
					key={ route.params.id }
					id={ route.params.id === 'new' ? '' : route.params.id }
				/>
			);
		case 'stats':
			return <StatsScreen />;
		case 'settings':
			return <SettingsScreen />;
		default:
			return <NotFound />;
	}
}

function PageDropZone() {
	const onFiles = useAddFiles();
	return (
		<DropZone
			className="vbfc-admin__page-dropzone"
			label={ __(
				'Drop videos to upload to Cloudflare Stream',
				'video-block-for-cloudflare'
			) }
			onFilesDrop={ ( files ) => {
				if ( onFiles( files ).length ) {
					navigate( '/upload' );
				}
			} }
		/>
	);
}

function Layout() {
	const route = useRoute();
	const { isConfigured } = useAdminConfig();
	const uploads = useUploadQueue();
	useBeforeUnload( hasActiveUploads( uploads ) );

	useEffect( () => {
		// Normalise an empty hash to the library route.
		if ( ! window.location.hash ) {
			navigate( '/library', { replace: true, force: true } );
		}
	}, [] );

	useEffect( () => {
		window.scrollTo( 0, 0 );
	}, [ route.path ] );

	return (
		<div className="vbfc-admin__layout">
			<Header route={ route } />
			<main className="vbfc-admin__main">
				<CredentialsGate route={ route }>
					<Screen route={ route } />
				</CredentialsGate>
			</main>
			{ isConfigured && route.name !== 'settings' && <PageDropZone /> }
			<Snackbars />
		</div>
	);
}

export default function App() {
	return (
		<QueryClientProvider client={ queryClient }>
			<ConfigProvider>
				<Layout />
			</ConfigProvider>
		</QueryClientProvider>
	);
}

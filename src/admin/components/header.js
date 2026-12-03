/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { Button } from '@wordpress/components';
import { plus } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import { Link, navigate } from '../router';
import { useAdminConfig } from '../config';

function sectionFor( routeName ) {
	if (
		routeName.startsWith( 'library' ) ||
		routeName === 'video' ||
		routeName === 'upload'
	) {
		return 'library';
	}
	if ( routeName.startsWith( 'playlist' ) ) {
		return 'playlists';
	}
	return routeName;
}

/**
 * App header with section tabs and the "Add video" button.
 *
 * @param {Object} props       Props.
 * @param {Object} props.route Current route.
 * @return {Element} Header.
 */
export default function Header( { route } ) {
	const { config, isConfigured } = useAdminConfig();
	const active = sectionFor( route.name );
	const tabs = [
		{
			id: 'library',
			path: '/library',
			label: __( 'Library', 'video-block-for-cloudflare' ),
		},
		{
			id: 'playlists',
			path: '/playlists',
			label: __( 'Playlists', 'video-block-for-cloudflare' ),
		},
		{
			id: 'stats',
			path: '/stats',
			label: __( 'Stats', 'video-block-for-cloudflare' ),
		},
	];
	if ( config.canManageOptions ) {
		tabs.push( {
			id: 'settings',
			path: '/settings',
			label: __( 'Settings', 'video-block-for-cloudflare' ),
		} );
	}

	return (
		<header className="vbfc-admin__header">
			<div className="vbfc-admin__header-top">
				<h1 className="vbfc-admin__title">
					{ __( 'Cloudflare Stream', 'video-block-for-cloudflare' ) }
				</h1>
				{ isConfigured && (
					<Button
						variant="primary"
						icon={ plus }
						onClick={ () => navigate( '/upload' ) }
						__next40pxDefaultSize
					>
						{ __( 'Add video', 'video-block-for-cloudflare' ) }
					</Button>
				) }
			</div>
			<nav
				className="vbfc-admin__tabs"
				aria-label={ __(
					'Cloudflare Stream sections',
					'video-block-for-cloudflare'
				) }
			>
				{ tabs.map( ( tab ) => (
					<Link
						key={ tab.id }
						to={ tab.path }
						className={ `vbfc-admin__tab ${ active === tab.id ? 'is-active' : '' }` }
						aria-current={ active === tab.id ? 'page' : undefined }
					>
						{ tab.label }
					</Link>
				) ) }
			</nav>
		</header>
	);
}

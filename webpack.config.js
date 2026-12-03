/**
 * Extends `@wordpress/scripts`. Block entries (src/blocks/<name>/block.json) are
 * discovered automatically by wp-scripts; we add the admin app and the
 * standalone player bundle used by shortcodes/embeds/playlists.
 */
const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );
// Ships with (and is versioned by) @wordpress/scripts.
// eslint-disable-next-line import/no-extraneous-dependencies
const DependencyExtractionWebpackPlugin = require( '@wordpress/dependency-extraction-webpack-plugin' );
const path = require( 'path' );

const baseEntry =
	typeof defaultConfig.entry === 'function'
		? defaultConfig.entry()
		: defaultConfig.entry;

/*
 * @wordpress/dataviews (admin library tables) bundles @wordpress/ui, which in
 * turn imports @wordpress/theme and @wordpress/private-apis. Core only ships a
 * `wp-theme` script handle in very recent releases, and older cores' private
 * API allow-lists do not contain '@wordpress/ui'. Externalising them would make
 * WordPress silently refuse to enqueue the admin app (missing dependency) or
 * make it throw at load time, so these are bundled instead. Nothing in this
 * plugin unlocks core private APIs, so a bundled private-apis copy is safe.
 */
const BUNDLED_WP_PACKAGES = [ '@wordpress/theme', '@wordpress/private-apis' ];

const plugins = defaultConfig.plugins.map( ( plugin ) =>
	plugin instanceof DependencyExtractionWebpackPlugin
		? new DependencyExtractionWebpackPlugin( {
				requestToExternal( request ) {
					if ( BUNDLED_WP_PACKAGES.includes( request ) ) {
						return false;
					}
					return undefined;
				},
				requestToHandle( request ) {
					if ( BUNDLED_WP_PACKAGES.includes( request ) ) {
						return false;
					}
					return undefined;
				},
			} )
		: plugin
);

module.exports = {
	...defaultConfig,
	entry: {
		...baseEntry,
		'admin/index': path.resolve( __dirname, 'src/admin/index.js' ),
		'player/index': path.resolve( __dirname, 'src/player/index.js' ),
		'editor/index': path.resolve( __dirname, 'src/editor/index.js' ),
	},
	plugins,
};

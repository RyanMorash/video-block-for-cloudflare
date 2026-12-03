<?php
/**
 * Plugin Name:       Video Block for Cloudflare Stream
 * Description:       Host, manage and play videos with Cloudflare Stream: a VideoPress-style video block, playlists, media library integration, resumable uploads, captions, chapters, privacy and a video.js player.
 * Version:           1.0.0
 * Requires at least: 6.6
 * Requires PHP:      7.4
 * Author:            Ryan Morash
 * License:           GPL-3.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain:       video-block-for-cloudflare
 * Domain Path:       /languages
 *
 * @package VideoBlockForCloudflare
 */

defined( 'ABSPATH' ) || exit;

if ( defined( 'VBFC_VERSION' ) ) {
	// Another copy of the plugin is already loaded.
	return;
}

define( 'VBFC_VERSION', '1.0.0' );
define( 'VBFC_PLUGIN_FILE', __FILE__ );
define( 'VBFC_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'VBFC_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'VBFC_MIME_TYPE', 'video/cloudflare-stream' );

require_once VBFC_PLUGIN_DIR . 'includes/class-autoloader.php';

\VideoBlockForCloudflare\Autoloader::register();

register_activation_hook( __FILE__, array( \VideoBlockForCloudflare\Activator::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \VideoBlockForCloudflare\Activator::class, 'deactivate' ) );

add_action(
	'plugins_loaded',
	static function () {
		\VideoBlockForCloudflare\Plugin::instance()->init();
	}
);

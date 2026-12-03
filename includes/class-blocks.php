<?php
/**
 * Block registration (build/blocks/{video,playlist,latest-videos}).
 *
 * @package VideoBlockForCloudflare
 */

namespace VideoBlockForCloudflare;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the plugin's dynamic blocks with PHP render callbacks.
 */
final class Blocks {

	/**
	 * Hook up.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'register_blocks' ) );
	}

	/**
	 * Block directory => render callback.
	 *
	 * @return array<string, callable>
	 */
	public static function blocks(): array {
		return array(
			'video'         => array( Player_Renderer::class, 'render_block' ),
			'playlist'      => array( Playlists::class, 'render_block' ),
			'latest-videos' => array( Playlists::class, 'render_latest_block' ),
		);
	}

	/**
	 * Register every built block. Missing builds are skipped silently so a
	 * source checkout without `npm run build` does not fatal.
	 *
	 * @return void
	 */
	public function register_blocks(): void {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}

		// The block.json files reference the vbfc-player style handle.
		Assets::ensure_registered();

		$registry = \WP_Block_Type_Registry::get_instance();

		foreach ( self::blocks() as $dir => $callback ) {
			$path = VBFC_PLUGIN_DIR . 'build/blocks/' . $dir;
			if ( ! file_exists( $path . '/block.json' ) ) {
				continue;
			}

			if ( $registry->is_registered( 'vbfc/' . $dir ) ) {
				continue;
			}

			$block_type = register_block_type(
				$path,
				array(
					'render_callback' => $callback,
					'uses_context'    => array( 'postId', 'postType' ),
				)
			);

			if ( $block_type instanceof \WP_Block_Type ) {
				self::depend_on_editor_state( $block_type );
			}
		}
	}

	/**
	 * Make each editor script of a block depend on the editor-state handle so
	 * window.vbfcEditorState is printed before the block's code runs.
	 *
	 * @param \WP_Block_Type $block_type Block type.
	 * @return void
	 */
	private static function depend_on_editor_state( \WP_Block_Type $block_type ): void {
		$handles = array();
		if ( isset( $block_type->editor_script_handles ) && is_array( $block_type->editor_script_handles ) ) {
			$handles = $block_type->editor_script_handles;
		} elseif ( ! empty( $block_type->editor_script ) && is_string( $block_type->editor_script ) ) {
			$handles = array( $block_type->editor_script );
		}

		$scripts = wp_scripts();
		foreach ( $handles as $handle ) {
			if ( isset( $scripts->registered[ $handle ] ) && ! in_array( Assets::EDITOR_STATE_HANDLE, $scripts->registered[ $handle ]->deps, true ) ) {
				$scripts->registered[ $handle ]->deps[] = Assets::EDITOR_STATE_HANDLE;
			}
		}
	}
}

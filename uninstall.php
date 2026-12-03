<?php
/**
 * Uninstall: remove plugin options, transients, cron events and user meta.
 *
 * Attachments and remote Cloudflare Stream videos are intentionally kept.
 *
 * @package VideoBlockForCloudflare
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Remove all plugin data for the current site.
 *
 * @return void
 */
function vbfc_uninstall_site() {
	global $wpdb;

	$options = array(
		'vbfc_settings',
		'vbfc_api_token',
		'vbfc_signing_key',
		'vbfc_webhook_secret',
		'vbfc_playlist_index',
		'vbfc_rendered_uids',
		'vbfc_privacy_reconcile',
		'vbfc_poll_backoff',
	);
	foreach ( $options as $option ) {
		delete_option( $option );
	}

	// Transients (and their timeouts) with the vbfc_ prefix.
	$like_transient = $wpdb->esc_like( '_transient_vbfc_' ) . '%';
	$like_timeout   = $wpdb->esc_like( '_transient_timeout_vbfc_' ) . '%';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$names = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$like_transient,
			$like_timeout
		)
	);
	foreach ( (array) $names as $name ) {
		if ( 0 === strpos( $name, '_transient_timeout_' ) ) {
			continue;
		}
		delete_transient( substr( $name, strlen( '_transient_' ) ) );
	}
	// Remove any orphaned timeout rows left behind.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $like_timeout ) );

	// Promote mutexes.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'vbfc_lock_' ) . '%' ) );

	$hooks = array( 'vbfc_daily', 'vbfc_poll_processing', 'vbfc_promote_attachment', 'vbfc_retry_ready', 'vbfc_reconcile_privacy', 'vbfc_push_attachment_meta', 'vbfc_warm_playlist_cache', 'vbfc_protect_original' );
	foreach ( $hooks as $hook ) {
		wp_clear_scheduled_hook( $hook );
		if ( function_exists( 'wp_unschedule_hook' ) ) {
			wp_unschedule_hook( $hook );
		}
	}

	// Render-time playback grants.
	delete_post_meta_by_key( '_vbfc_rendered_uids' );

	if ( function_exists( 'wp_cache_flush_group' ) && ( ! function_exists( 'wp_cache_supports' ) || wp_cache_supports( 'flush_group' ) ) ) {
		wp_cache_flush_group( 'vbfc' );
	}
}

/**
 * Remove network-wide data (site transients, user meta).
 *
 * @return void
 */
function vbfc_uninstall_network() {
	global $wpdb;

	$like_transient = $wpdb->esc_like( '_site_transient_vbfc_' ) . '%';
	if ( is_multisite() ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $like_transient ) );
	} else {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $like_transient ) );
	}
	foreach ( (array) $names as $name ) {
		delete_site_transient( substr( $name, strlen( '_site_transient_' ) ) );
	}

	delete_metadata( 'user', 0, 'vbfc_notice_dismissed', '', true );
}

if ( is_multisite() ) {
	$vbfc_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $vbfc_site_ids as $vbfc_site_id ) {
		switch_to_blog( (int) $vbfc_site_id );
		vbfc_uninstall_site();
		restore_current_blog();
	}
} else {
	vbfc_uninstall_site();
}

vbfc_uninstall_network();

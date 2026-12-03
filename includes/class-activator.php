<?php
/**
 * Activation / deactivation routines.
 *
 * @package VideoBlockForCloudflare
 */

namespace VideoBlockForCloudflare;

defined( 'ABSPATH' ) || exit;

/**
 * Plugin activation handler.
 */
final class Activator {

	/**
	 * Daily maintenance cron hook.
	 */
	const DAILY_HOOK = 'vbfc_daily';

	/**
	 * Processing poll cron hook.
	 */
	const POLL_HOOK = 'vbfc_poll_processing';

	/**
	 * Activation callback.
	 *
	 * @param bool $network_wide Network activation on multisite.
	 * @return void
	 */
	public static function activate( $network_wide = false ): void {
		if ( $network_wide && is_multisite() ) {
			$site_ids = get_sites(
				array(
					'fields'   => 'ids',
					'number'   => 500,
					'archived' => 0,
					'deleted'  => 0,
				)
			);
			foreach ( $site_ids as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::activate_site();
				restore_current_blog();
			}
			return;
		}

		self::activate_site();
	}

	/**
	 * Set up a single site: default options and cron.
	 *
	 * @return void
	 */
	public static function activate_site(): void {
		$stored = get_option( Options::OPTION, null );
		if ( ! is_array( $stored ) ) {
			add_option( Options::OPTION, Options::defaults(), '', true );
		} else {
			// Add any keys introduced since the stored settings were written; never overwrite.
			$missing = array_diff_key( Options::defaults(), $stored );
			if ( ! empty( $missing ) ) {
				update_option( Options::OPTION, array_merge( $stored, $missing ), true );
			}
		}

		// Secrets are created non-autoloaded so later update_option() calls keep autoload off.
		foreach ( array( Options::API_TOKEN_OPTION, Options::WEBHOOK_SECRET_OPTION ) as $name ) {
			if ( false === get_option( $name, false ) ) {
				add_option( $name, '', '', false );
			}
		}
		if ( false === get_option( Options::SIGNING_KEY_OPTION, false ) ) {
			add_option( Options::SIGNING_KEY_OPTION, array(), '', false );
		}

		self::schedule_events();
	}

	/**
	 * Schedule recurring events if missing.
	 *
	 * @return void
	 */
	public static function schedule_events(): void {
		if ( ! wp_next_scheduled( self::DAILY_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::DAILY_HOOK );
		}
	}

	/**
	 * Deactivation callback.
	 *
	 * @param bool $network_wide Network deactivation on multisite.
	 * @return void
	 */
	public static function deactivate( $network_wide = false ): void {
		if ( $network_wide && is_multisite() ) {
			$site_ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => 500,
				)
			);
			foreach ( $site_ids as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::deactivate_site();
				restore_current_blog();
			}
			return;
		}

		self::deactivate_site();
	}

	/**
	 * Remove scheduled events for a single site.
	 *
	 * @return void
	 */
	public static function deactivate_site(): void {
		wp_clear_scheduled_hook( self::DAILY_HOOK );
		wp_clear_scheduled_hook( self::POLL_HOOK );
		if ( function_exists( 'wp_unschedule_hook' ) ) {
			foreach ( array( 'vbfc_retry_ready', 'vbfc_reconcile_privacy', 'vbfc_push_attachment_meta', 'vbfc_warm_playlist_cache', 'vbfc_protect_original' ) as $hook ) {
				wp_unschedule_hook( $hook );
			}
		}
	}
}

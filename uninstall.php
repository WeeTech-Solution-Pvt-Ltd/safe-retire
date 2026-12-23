<?php
/**
 * Remove Safe Retire's persistent decision log on uninstall.
 *
 * @package Safe_Retire
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( is_multisite() ) {
	$safe_retire_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $safe_retire_site_ids as $safe_retire_site_id ) {
		switch_to_blog( (int) $safe_retire_site_id );
		delete_option( 'safe_retire_log' );
		restore_current_blog();
	}
} else {
	delete_option( 'safe_retire_log' );
}

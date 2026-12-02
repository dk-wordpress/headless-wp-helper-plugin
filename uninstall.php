<?php
/**
 * Deleting the plugin removes its settings and the webhook log (deactivating keeps them).
 *
 * Удаление плагина стирает его настройки и лог вебхука (деактивация их сохраняет).
 * WordPress сам вызывает этот файл при удалении и определяет WP_UNINSTALL_PLUGIN.
 */
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Remove the plugin's options on one site. / Удалить опции плагина на одном сайте.
 */
function headless_uninstall_site() {
	delete_option( 'headless_settings' );
	delete_option( 'headless_revalidate_log' );
	delete_option( 'headless_version' );
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids' ) ) as $headless_site_id ) {
		switch_to_blog( $headless_site_id );
		headless_uninstall_site();
		restore_current_blog();
	}
} else {
	headless_uninstall_site();
}

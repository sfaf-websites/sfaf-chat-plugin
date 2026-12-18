<?php
/**
 * Runs only when an administrator DELETES the plugin from the Plugins screen. It
 * does not run on deactivate or on update.
 *
 * Deleting means gone: the API key must not outlive the plugin in the database,
 * and neither must question logs, which could otherwise sit past the 60-day limit
 * with no job left to prune them.
 */
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

global $wpdb;

$sfaf_chat_table = $wpdb->prefix . 'sfaf_chat_log';
$wpdb->query( "DROP TABLE IF EXISTS `$sfaf_chat_table`" );
$sfaf_chat_table = $wpdb->prefix . 'sfaf_chat_stats';
$wpdb->query( "DROP TABLE IF EXISTS `$sfaf_chat_table`" );

foreach ( array(
    'sfaf_chat_credentials',
    'sfaf_chat_settings',
    'sfaf_chat_pinned',
    'sfaf_chat_appearance',
    'sfaf_chat_starters',
    'sfaf_chat_models',
    'sfaf_chat_index_state',
    'sfaf_chat_alerts',
    'sfaf_chat_extra_urls',
    'sfaf_chat_link_domains',
    'sfaf_chat_contact',
    'sfaf_chat_installed_version',
    'sfaf_chat_stats_since',
    'sfaf_chat_voice',
    'sfaf_chat_voices',
    'sfaf_chat_key_status',
    'sfaf_chat_prompt_cache',   // 1.37.4: the explicit cache's name; Google drops it within the hour
    'sfaf_chat_profiles',       // 1.37.6
) as $sfaf_chat_option ) {
    delete_option( $sfaf_chat_option );
}

// Each chat profile's own copies (1.37.6): option name, two underscores, the profile.
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'sfaf\\_chat\\_appearance\\_\\_%' OR option_name LIKE 'sfaf\\_chat\\_starters\\_\\_%' OR option_name LIKE 'sfaf\\_chat\\_alerts\\_\\_%' OR option_name LIKE 'sfaf\\_chat\\_prompt\\_cache\\_\\_%'" );
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_%sfaf\\_chat\\_prompt\\_cache\\_%\\_\\_%'" );

// Read aloud's ten-minute counts, which would expire by themselves anyway.
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_sfaf\\_chat\\_voice\\_r%' OR option_name LIKE '\\_transient\\_timeout\\_sfaf\\_chat\\_voice\\_r%'" );

delete_site_transient( 'sfaf_chat_updater_release' );
delete_transient( 'sfaf_chat_events_upcoming' );   // the events cache (1.37.3)
delete_transient( 'sfaf_chat_prompt_cache_lock' );       // 1.37.4
delete_transient( 'sfaf_chat_prompt_cache_cooldown' );   // 1.37.4
wp_clear_scheduled_hook( 'sfaf_chat_prune_logs' );

$sfaf_chat_uploads = wp_upload_dir( null, false );
$sfaf_chat_dir     = trailingslashit( $sfaf_chat_uploads['basedir'] ) . 'sfaf-chat';
if ( is_dir( $sfaf_chat_dir ) ) {
    foreach ( array( 'page-index.json', 'page-index.json.tmp', 'indexer.lock', '.htaccess', 'index.html' ) as $sfaf_chat_file ) {
        @unlink( $sfaf_chat_dir . '/' . $sfaf_chat_file );
    }
    @rmdir( $sfaf_chat_dir );
}

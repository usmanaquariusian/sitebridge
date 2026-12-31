<?php
/**
 * Plugin Name: SiteBridge Deployment Manager
 * Description: Review signed content changes between WordPress sites. Includes Elementor support, private diagnostics and restore points.
 * Version: 6.0.0
 * Update URI: false
 * Requires at least: 6.5
 * Requires PHP: 8.1
 * License: GPL-2.0-or-later
 */
defined('ABSPATH') || exit;
if (defined('SiteBridge\Deploy\VER')) {
    add_action('admin_notices',static function(){
        if (current_user_can('activate_plugins')) echo '<div class="notice notice-warning"><p>'.esc_html__('SiteBridge is already loaded. Deactivate the duplicate copy.', 'sitebridge-deployment-manager').'</p></div>';
    });
    return;
}
if (is_multisite()) {
    add_action('all_admin_notices',static function(){
        if (current_user_can('activate_plugins')) echo '<div class="notice notice-error"><p>'.esc_html__('SiteBridge requires single-site WordPress. Deployment is disabled on multisite.', 'sitebridge-deployment-manager').'</p></div>';
    });
    return;
}
require_once __DIR__.'/manager.php';

add_action('admin_init',static function(){
    if (function_exists('wp_add_privacy_policy_content')) {
        wp_add_privacy_policy_content('SiteBridge Deployment Manager', '<p>'.esc_html__('Administrators can transfer selected content and media to paired sites. Encrypted full backups may include personal data such as users, orders and form submissions. Scheduled restore points may retain this data. Administrators control storage, offsite copies and retention. A local deployment audit stores pseudonymous operator codes, times, operation names, environments and results for 30 days by default. Recovery data and diagnostics can remain on the site after deactivation. Optional GitHub connections send site URLs, repository requests and approved code to GitHub.', 'sitebridge-deployment-manager').'</p>');
    }
});

register_deactivation_hook(__FILE__,static function(){
    wp_clear_scheduled_hook('sbd_audit_trim');
    wp_clear_scheduled_hook(\SiteBridge\Deploy\BACKUP_HOOK);
});
register_activation_hook(__FILE__,static function(){
    if(\SiteBridge\Deploy\opt('audit') && !wp_next_scheduled('sbd_audit_trim'))wp_schedule_single_event(time()+DAY_IN_SECONDS,'sbd_audit_trim');
    $schedule=\SiteBridge\Deploy\backup_policy()['interval'];
    if(in_array($schedule,['daily','weekly'],true) && !wp_next_scheduled(\SiteBridge\Deploy\BACKUP_HOOK))
        wp_schedule_event(time()+300,$schedule,\SiteBridge\Deploy\BACKUP_HOOK);
    if(!is_multisite() && get_current_user_id())set_transient('sbd_welcome_'.get_current_user_id(),true,600);
});
add_filter('plugin_action_links_'.plugin_basename(__FILE__),static function($links){
    if(\SiteBridge\Deploy\admin_ok()){
        $links[]='<a href="'.esc_url(\SiteBridge\Deploy\admin_url_for('guide')).'">'.esc_html__('Setup guide','sitebridge-deployment-manager').'</a>';
    }
    return $links;
});
add_action('admin_notices',static function(){
    global $pagenow;
    $key='sbd_welcome_'.get_current_user_id();
    if($pagenow==='plugins.php' && \SiteBridge\Deploy\admin_ok() && get_transient($key) && \SiteBridge\Deploy\guide_new()){
        delete_transient($key);
        echo '<div class="notice notice-info is-dismissible"><p><a href="'.esc_url(\SiteBridge\Deploy\admin_url_for('guide')).'">'.esc_html__('Start SiteBridge setup','sitebridge-deployment-manager').'</a></p></div>';
    }
});

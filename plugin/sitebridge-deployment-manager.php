<?php
/**
 * Plugin Name: SiteBridge Deployment Manager
 * Description: Review signed content changes between WordPress sites. Includes Elementor support, private diagnostics and restore points.
 * Version: 5.1.5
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
require_once __DIR__.'/manager.php';

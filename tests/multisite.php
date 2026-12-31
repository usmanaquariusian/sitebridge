<?php
// Standalone loader test. No WordPress installation required.
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__.'/');
$hooks = [];
function is_multisite(){return true;}
function add_action($name, $callback){global $hooks; $hooks[]=$name;}
require dirname(__DIR__).'/plugin/sitebridge-deployment-manager.php';
if (defined('SiteBridge\Deploy\VER') || $hooks !== ['all_admin_notices']) {
    throw new RuntimeException('Deployment hooks loaded on multisite');
}
echo "Multisite guard passed\n";

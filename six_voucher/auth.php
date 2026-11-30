<?php
$controller = 'addon\\six_voucher\\controller\\AdminController::';
return [['title' => 'nav_plugin_addon_six_voucher', 'url' => 'index', 'description' => '查看与发放代金券',
    'parent' => 'auth_plugin', 'auth_rule' => [$controller.'programs', $controller.'create', $controller.'issue']]];

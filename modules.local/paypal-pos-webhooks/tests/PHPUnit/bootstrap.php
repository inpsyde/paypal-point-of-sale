<?php # -*- coding: utf-8 -*-
$root = dirname(dirname(__DIR__));
$vendor = $root.'/vendor/';
if (!file_exists($vendor.'autoload.php')) {
    die("Please install via Composer before running tests.");
}
//$dotenv = Dotenv\Dotenv::createImmutable($root, '.env.phpunit');
//$dotenv->load();
require_once $vendor.'brain/monkey/inc/patchwork-loader.php';
require_once $vendor.'autoload.php';
require_once __DIR__.'/Stubs/WP_Error.php';
unset($root);
unset($vendor);

if (!defined('ABSPATH')) {
    define('ABSPATH', sys_get_temp_dir() . '/wordpress/');
}

putenv('TESTS_PATH='.__DIR__);

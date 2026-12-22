<?php
/**
 * Plugin Name: ADCT Parish Intake
 * Description: Offline-first parish email parsing with optional AI enrichment.
 * Version: 0.1.0
 * Author: Archdiocese of Cape Town
 */

if (! defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/vendor-prefixed/autoload.php';
require_once __DIR__ . '/src/Autoloader.php';

ADCT\ParishIntake\Autoloader::register();

register_activation_hook(__FILE__, ['ADCT\\ParishIntake\\Plugin', 'activate']);
register_deactivation_hook(__FILE__, ['ADCT\\ParishIntake\\Plugin', 'deactivate']);

ADCT\ParishIntake\Plugin::boot(__FILE__);

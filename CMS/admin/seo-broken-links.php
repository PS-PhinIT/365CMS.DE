<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

$seoPageConfig = [
    'section' => 'broken_links',
    'route_path' => '/admin/seo-broken-links',
    'view_file' => __DIR__ . '/views/seo/broken-links.php',
    'page_title' => 'Broken Link Checker',
    'active_page' => 'seo-broken-links',
];

require __DIR__ . '/seo-page.php';

<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';

$seoPath = '/map';
seoRedirectToClean($seoPath);

$offices = getAllOffices();
$pageTitle = __('map_title');
$currentPage = 'map';
$needsMap = true;
$metaDescription = __('seo_map_desc', count($offices), count(array_unique(array_column($offices, 'country_code'))));
$jsonLd = [sdBreadcrumb([[__('site_name'), seoUrl('/')], [__('map_title'), seoUrl('/map')]])];

require __DIR__ . '/includes/v2/pages/map.php';

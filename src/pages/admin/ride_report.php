<?php

include APP_ROOT . '/src/pages/menu-path.php';

require_once APP_ROOT . '/src/security/guard.php';
guardMember();

/**
 * COBC Ride Statistics Report authorization.
 *
 * Uber Admin: unrestricted website access.
 * Admin: must belong to Website 44.
 * All other roles: access denied.
 */
$role = (string) ($session->role ?? 'guest');

if (!is_admin($role)) {
    http_response_code(403);
    exit('Access denied.');
}

$member = $cms->getMember()->get((int) ($_SESSION['id'] ?? 0));

if (!$member) {
    http_response_code(403);
    exit('Access denied.');
}

$isUber = $role === 'uber' || ($role === 'admin' && (int) $member['id'] === 1);

$isCobcMember = (int) ($member['website'] ?? 0) === 44;

if (!$isUber && !$isCobcMember) {
    http_response_code(403);
    exit('Access denied.');
}

/**
 * Report always uses COBC website context.
 */
$website = $cms->getWebsite()->getByID(44);

if (!$website || (int) ($website['id'] ?? 0) !== 44) {
    http_response_code(403);
    exit('Access denied.');
}

$filters = [
    'from_date' => $_GET['from_date'] ?? '',
    'to_date' => $_GET['to_date'] ?? '',
    'member_id' => $_GET['member_id'] ?? '',
    'ride_type' => $_GET['ride_type'] ?? '',
    'status' => $_GET['status'] ?? '',
    'gpx_uploaded' => $_GET['gpx_uploaded'] ?? '',
];

$data = [];
$data['website'] = $website;
$data['filters'] = $filters;
$data['members'] = $cms->getRide()->getMembersByWebsiteId(44);
$data['summary'] = $cms->getRide()->getSummaryByWebsiteId(44, $filters);
$data['rides'] = $cms->getRide()->getReportRowsByWebsiteId(44, $filters);
$data['ride_type_options'] = [
    'Road',
    'Gravel',
    'Mountain',
    'Virtual',
    'Hybrid',
    'Casual',
    'Commute',
    'Event',
];
$data['query_string'] = $_SERVER['QUERY_STRING'] ?? '';
echo $twig->render('admin/ride_report.html', $data);

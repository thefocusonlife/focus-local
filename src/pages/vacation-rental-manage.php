<?php
declare(strict_types=1);

$viewerId = (int) ($_SESSION['id'] ?? 0);
$role = strtolower((string) ($_SESSION['role'] ?? 'guest'));
require_once APP_ROOT . '/src/security/vacation-rental-access.php';
$rentalAccess = vacationRentalAccess($cms);
if (!$rentalAccess['logged_in']) {
    $_SESSION['member_required'] = true;
    $_SESSION['return_website'] = 21;
    $_SESSION['return_to'] = DOC_ROOT . 'vacation-rental-manage?website=21';
    $_SESSION['member_required_reason'] = 'Please log in to manage your vacation rentals.';

    header('Location: ' . DOC_ROOT . 'login/21');
    exit();
}

if (!$rentalAccess['can_manage']) {
    $_SESSION['flash_failure'] =
        'Your account is not currently authorized to manage vacation rentals.';

    header('Location: ' . DOC_ROOT . 'index/21');
    exit();
}

$_SESSION['website'] = 21;
$_SESSION['websiteid'] = 21;
$_SESSION['menu_website'] = 21;

$isRentalAdmin = $rentalAccess['is_admin'];

$sql = '
    SELECT
        id,
        member_id,
        title,
        city,
        state_region,
        country,
        bedrooms,
        bathrooms,
        sleeps_max,
        photo_file,
        photo_alt,
        status,
        updated
    FROM vacation_rental
    WHERE website_id = :website_id
';

$parameters = ['website_id' => 21];

if (!$isRentalAdmin) {
    $sql .= ' AND member_id = :member_id';
    $parameters['member_id'] = $viewerId;
}

$sql .= ' ORDER BY updated DESC, id DESC';

$rentals = $cms->getDb()->runSql($sql, $parameters)->fetchAll(PDO::FETCH_ASSOC);

$data = [
    'websiteId' => 21,
    'website' => $cms->getWebsite()->getById(21),
    'navigation' => $cms->getMenu()->getAll2(21, 1),
    'rentals' => $rentals,
    'isRentalAdmin' => $isRentalAdmin,
    'success' => '',
    'failure' => '',
];

if (!empty($_SESSION['flash_success'])) {
    $data['success'] = (string) $_SESSION['flash_success'];
    unset($_SESSION['flash_success']);
}

if (!empty($_SESSION['flash_failure'])) {
    $data['failure'] = (string) $_SESSION['flash_failure'];
    unset($_SESSION['flash_failure']);
}

echo $twig->render('vacation-rental-manage.html', $data);
return;

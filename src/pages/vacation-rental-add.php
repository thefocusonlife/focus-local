<?php
declare(strict_types=1);

$viewerId = (int) ($_SESSION['id'] ?? 0);
$role = strtolower((string) ($_SESSION['role'] ?? 'guest'));
require_once APP_ROOT . '/src/security/vacation-rental-access.php';
$rentalAccess = vacationRentalAccess($cms);
if (!$rentalAccess['logged_in']) {
    $_SESSION['member_required'] = true;
    $_SESSION['return_website'] = 21;
    $_SESSION['return_to'] = DOC_ROOT . 'vacation-rental-add';
    $_SESSION['member_required_reason'] = 'Please log in to add a vacation rental.';

    header('Location: ' . DOC_ROOT . 'login/21');
    exit();
}

if (!$rentalAccess['can_manage']) {
    $_SESSION['flash_failure'] =
        'Your account is not currently authorized to add vacation rentals.';

    header('Location: ' . DOC_ROOT . 'index/21');
    exit();
}

$_SESSION['website'] = 21;
$_SESSION['websiteid'] = 21;
$_SESSION['menu_website'] = 21;

if (empty($_SESSION['vacation_csrf'])) {
    $_SESSION['vacation_csrf'] = bin2hex(random_bytes(32));
}

$amenities = [
    'kitchen' => 'Kitchen',
    'wifi' => 'Wi-Fi',
    'air_conditioning' => 'Air conditioning',
    'heating' => 'Heating',
    'laundry' => 'Washer/dryer',
    'parking' => 'Parking',
    'pets' => 'Pets allowed',
    'pool' => 'Pool access',
    'hot_tub' => 'Hot tub access',
    'outdoor_space' => 'Patio, deck, or yard',
];

$rentalEditId = (int) ($rentalEditId ?? 0);
$existingRental = [];
$existingBeds = [];
$existingRates = [];

if ($rentalEditId > 0) {
    $stmt = $cms->getDb()->runSql(
        'SELECT *
         FROM vacation_rental
         WHERE id = :id AND website_id = 21',
        ['id' => $rentalEditId],
    );

    $existingRental = $stmt->fetch(PDO::FETCH_ASSOC);

    if (
        !$existingRental ||
        (!$rentalAccess['is_admin'] && (int) $existingRental['member_id'] !== $viewerId)
    ) {
        $_SESSION['flash_failure'] = 'Rental not found or you do not have permission to edit it.';

        header('Location: ' . DOC_ROOT . 'index/21');
        exit();
    }

    $existingBeds = $cms
        ->getDb()
        ->runSql(
            'SELECT space_name, bed_type, quantity
         FROM vacation_rental_bed
         WHERE rental_id = :id
         ORDER BY sort_order, id',
            ['id' => $rentalEditId],
        )
        ->fetchAll(PDO::FETCH_ASSOC);

    $existingRates = $cms
        ->getDb()
        ->runSql(
            'SELECT season_name, start_date, end_date,
                nightly_rate, weekly_rate, monthly_rate,
                monthly_basis, minimum_nights, notes
         FROM vacation_rental_rate
         WHERE rental_id = :id
         ORDER BY start_date, id',
            ['id' => $rentalEditId],
        )
        ->fetchAll(PDO::FETCH_ASSOC);
}

$old = $_SESSION['vacation_rental_old'] ?? [];
unset($_SESSION['vacation_rental_old']);

// Restore validation input only for the rental being edited.
if ((int) ($old['id'] ?? 0) !== $rentalEditId) {
    $old = [];
}

$data = [
    'websiteId' => 21,
    'website' => $cms->getWebsite()->getById(21),
    'navigation' => $cms->getMenu()->getAll2(21, 1),
    'csrf' => $_SESSION['vacation_csrf'],
    'amenities' => $amenities,
    'mode' => $rentalEditId > 0 ? 'edit' : 'add',
    'rentalId' => $rentalEditId,
    'existingPhoto' => $existingRental['photo_file'] ?? '',
    'rental' => array_replace(
        [
            'title' => '',
            'property_type' => 'House',
            'description' => '',
            'city' => '',
            'state_region' => '',
            'country' => 'United States',
            'neighborhood' => '',
            'management_company' => $rentalAccess['company_name'],
            'property_url' => '',
            'bedrooms' => 1,
            'bathrooms' => '1.0',
            'sleeps_max' => 2,
            'photo_alt' => '',
            'currency' => 'USD',
            'rate_notes' => '',
            'status' => 'draft',
        ],
        $existingRental,
        $old,
    ),
    'beds' =>
        $old['beds'] ??
        ($rentalEditId > 0
            ? $existingBeds
            : [['space_name' => 'Bedroom 1', 'bed_type' => 'King', 'quantity' => 1]]),
    'rates' => $old['rates'] ?? $existingRates,
    'failure' => $_SESSION['vacation_rental_failure'] ?? '',
];

unset($_SESSION['vacation_rental_failure']);

echo $twig->render('vacation-rental-form.html', $data);
return;

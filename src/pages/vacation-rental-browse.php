<?php
declare(strict_types=1);

$_SESSION['website'] = 21;
$_SESSION['websiteid'] = 21;
$_SESSION['menu_website'] = 21;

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

$getText = static function (string $key): string {
    $value = $_GET[$key] ?? '';
    return is_string($value) ? trim($value) : '';
};

$location = $getText('location');
$location = function_exists('mb_substr') ? mb_substr($location, 0, 100) : substr($location, 0, 100);

$guests = filter_var($_GET['guests'] ?? '', FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1, 'max_range' => 200],
]);

$bedrooms = filter_var($_GET['bedrooms'] ?? '', FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 0, 'max_range' => 100],
]);

$selectedAmenity = $getText('amenity');

if (!array_key_exists($selectedAmenity, $amenities)) {
    $selectedAmenity = '';
}

$sql = "
    SELECT *
    FROM vacation_rental
    WHERE website_id = :website_id
      AND status = 'published'
";

$parameters = ['website_id' => 21];

if ($location !== '') {
    // LOCATE treats the location as literal text, not a LIKE pattern.
    $sql .= "
        AND LOCATE(
            :location,
            CONCAT_WS(' ', city, state_region, country, neighborhood)
        ) > 0
    ";
    $parameters['location'] = $location;
}

if ($guests !== false) {
    $sql .= ' AND sleeps_max >= :guests';
    $parameters['guests'] = $guests;
}

if ($bedrooms !== false) {
    $sql .= ' AND bedrooms >= :bedrooms';
    $parameters['bedrooms'] = $bedrooms;
}

if ($selectedAmenity !== '') {
    // Column suffix comes only from the server-defined allowlist.
    $sql .= ' AND amenity_' . $selectedAmenity . ' = 1';
}

$sql .= ' ORDER BY title, id LIMIT 101';

$rentals = $cms->getDb()->runSql($sql, $parameters)->fetchAll(PDO::FETCH_ASSOC);

$hasMore = count($rentals) > 100;
$rentals = array_slice($rentals, 0, 100);

/*
 * Load beds and rates in two queries for the displayed rentals.
 */
$bedsByRental = [];
$ratesByRental = [];

if ($rentals !== []) {
    $placeholders = [];
    $childParameters = [];

    foreach ($rentals as $index => $rental) {
        $key = 'rental_' . $index;
        $placeholders[] = ':' . $key;
        $childParameters[$key] = (int) $rental['id'];
    }

    $inList = implode(', ', $placeholders);

    $beds = $cms
        ->getDb()
        ->runSql(
            'SELECT rental_id, space_name, bed_type, quantity
         FROM vacation_rental_bed
         WHERE rental_id IN (' .
                $inList .
                ')
         ORDER BY rental_id, sort_order, id',
            $childParameters,
        )
        ->fetchAll(PDO::FETCH_ASSOC);

    foreach ($beds as $bed) {
        $bedsByRental[(int) $bed['rental_id']][] = $bed;
    }

    $rates = $cms
        ->getDb()
        ->runSql(
            'SELECT rental_id, season_name, start_date, end_date,
                nightly_rate, weekly_rate, monthly_rate,
                monthly_basis, minimum_nights, notes
         FROM vacation_rental_rate
         WHERE rental_id IN (' .
                $inList .
                ')
           AND end_date >= CURRENT_DATE
         ORDER BY rental_id, start_date, id',
            $childParameters,
        )
        ->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rates as $rate) {
        $ratesByRental[(int) $rate['rental_id']][] = $rate;
    }
}

foreach ($rentals as &$rental) {
    $rentalId = (int) $rental['id'];

    $rental['beds'] = $bedsByRental[$rentalId] ?? [];
    $rental['rates'] = $ratesByRental[$rentalId] ?? [];
    $rental['amenity_labels'] = [];

    foreach ($amenities as $key => $label) {
        if (!empty($rental['amenity_' . $key])) {
            $rental['amenity_labels'][] = $label;
        }
    }

    // Validate stored outbound links before displaying them.
    $url = (string) ($rental['property_url'] ?? '');
    $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

    $rental['manager_url'] =
        filter_var($url, FILTER_VALIDATE_URL) &&
        in_array($scheme, ['http', 'https'], true) &&
        parse_url($url, PHP_URL_USER) === null &&
        parse_url($url, PHP_URL_PASS) === null
            ? $url
            : '';
}
unset($rental);

$data = [
    'websiteId' => 21,
    'website' => $cms->getWebsite()->getById(21),
    'navigation' => $cms->getMenu()->getAll2(21, 1),
    'rentals' => $rentals,
    'hasMore' => $hasMore,
    'amenities' => $amenities,
    'filters' => [
        'location' => $location,
        'guests' => $guests === false ? '' : $guests,
        'bedrooms' => $bedrooms === false ? '' : $bedrooms,
        'amenity' => $selectedAmenity,
    ],
];

echo $twig->render('vacation-rental-browse.html', $data);
return;

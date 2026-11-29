<?php
declare(strict_types=1);

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Location: ' . DOC_ROOT . 'index/21');
    exit();
}

$viewerId = (int) ($_SESSION['id'] ?? 0);
$role = strtolower((string) ($_SESSION['role'] ?? 'guest'));

require_once APP_ROOT . '/src/security/vacation-rental-access.php';
$rentalAccess = vacationRentalAccess($cms);

if (!$rentalAccess['can_manage']) {
    $_SESSION['flash_failure'] = 'Please log in with an authorized rental management account.';

    header('Location: ' . DOC_ROOT . 'index/21');
    exit();
}

$postedToken = $_POST['csrf'] ?? '';

if (
    !is_string($postedToken) ||
    empty($_SESSION['vacation_csrf']) ||
    !hash_equals($_SESSION['vacation_csrf'], $postedToken)
) {
    $_SESSION['vacation_rental_failure'] = 'The form session expired. Please try again.';

    header('Location: ' . DOC_ROOT . 'vacation-rental-add');
    exit();
}

$rentalId = filter_var($_POST['id'] ?? '0', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

if ($rentalId === false) {
    $_SESSION['flash_failure'] = 'Invalid rental ID.';
    header('Location: ' . DOC_ROOT . 'index/21');
    exit();
}

$existingRental = null;

if ($rentalId > 0) {
    $existingRental = $cms
        ->getDb()
        ->runSql(
            'SELECT *
         FROM vacation_rental
         WHERE id = :id AND website_id = 21',
            ['id' => $rentalId],
        )
        ->fetch(PDO::FETCH_ASSOC);

    if (
        !$existingRental ||
        (!$rentalAccess['is_admin'] && (int) $existingRental['member_id'] !== $viewerId)
    ) {
        $_SESSION['flash_failure'] = 'Rental not found or you do not have permission to edit it.';

        header('Location: ' . DOC_ROOT . 'index/21');
        exit();
    }
}

/*
 * Accept scalar form fields and bounded repeatable rows.
 */
$input = [];

foreach ($_POST as $key => $value) {
    if (is_string($value) && $key !== 'csrf') {
        $input[$key] = trim($value);
    }
}

foreach (['beds' => 50, 'rates' => 40] as $group => $limit) {
    $input[$group] = [];

    if (isset($_POST[$group]) && !is_array($_POST[$group])) {
        $_SESSION['vacation_rental_failure'] = 'Invalid form data.';
        header('Location: ' . DOC_ROOT . 'vacation-rental-add');
        exit();
    }

    $rows = $_POST[$group] ?? [];

    if (count($rows) > $limit) {
        $_SESSION['vacation_rental_failure'] = 'Too many form rows.';
        header('Location: ' . DOC_ROOT . 'vacation-rental-add');
        exit();
    }

    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }

        $clean = [];

        foreach ($row as $key => $value) {
            if (is_string($value)) {
                $clean[$key] = trim($value);
            }
        }

        $input[$group][] = $clean;
    }
}

$errors = [];

$length = static function (string $text): int {
    return function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
};

$text = static function (
    array $source,
    string $key,
    string $label,
    int $maximum,
    bool $required = false,
) use (&$errors, $length): string {
    $value = (string) ($source[$key] ?? '');

    if ($required && $value === '') {
        $errors[] = $label . ' is required.';
    }

    if ($length($value) > $maximum) {
        $errors[] = $label . ' is too long.';
    }

    return $value;
};

$integer = static function (
    array $source,
    string $key,
    string $label,
    int $minimum,
    int $maximum,
) use (&$errors): int {
    $value = filter_var($source[$key] ?? '', FILTER_VALIDATE_INT, [
        'options' => ['min_range' => $minimum, 'max_range' => $maximum],
    ]);

    if ($value === false) {
        $errors[] = $label . " must be between $minimum and $maximum.";
        return $minimum;
    }

    return $value;
};

$rental = [
    'website_id' => 21,
    'member_id' => $viewerId,
    'title' => $text($input, 'title', 'Property name', 150, true),
    'property_type' => $text($input, 'property_type', 'Property type', 40, true),
    'description' => $text($input, 'description', 'Description', 10000, true),
    'city' => $text($input, 'city', 'City', 100, true),
    'state_region' => $text($input, 'state_region', 'State / region', 100, true),
    'country' => $text($input, 'country', 'Country', 100, true),
    'neighborhood' => $text($input, 'neighborhood', 'Neighborhood', 150),
    'management_company' => $text($input, 'management_company', 'Management company', 150, true),
    'property_url' => $text($input, 'property_url', 'Property website link', 2048, true),
    'bedrooms' => $integer($input, 'bedrooms', 'Bedrooms', 0, 100),
    'sleeps_max' => $integer($input, 'sleeps_max', 'Maximum guests', 1, 200),
    'photo_alt' => $text($input, 'photo_alt', 'Photo description', 255),
    'currency' => strtoupper((string) ($input['currency'] ?? 'USD')),
    'rate_notes' => $text($input, 'rate_notes', 'Rate notes', 5000),
    'status' => (string) ($input['status'] ?? 'draft'),
];

if (
    !in_array(
        $rental['property_type'],
        ['House', 'Condo', 'Apartment', 'Cabin', 'Cottage', 'Townhouse', 'Studio', 'Other'],
        true,
    )
) {
    $errors[] = 'Choose a valid property type.';
}

$urlScheme = strtolower((string) parse_url($rental['property_url'], PHP_URL_SCHEME));

if (
    !filter_var($rental['property_url'], FILTER_VALIDATE_URL) ||
    !in_array($urlScheme, ['http', 'https'], true) ||
    parse_url($rental['property_url'], PHP_URL_USER) !== null ||
    parse_url($rental['property_url'], PHP_URL_PASS) !== null
) {
    $errors[] = 'Enter a valid http or https link to the unit page.';
}

$bathrooms = (string) ($input['bathrooms'] ?? '');

if (!preg_match('/^\d{1,3}(?:\.[05])?$/D', $bathrooms) || (float) $bathrooms > 100) {
    $errors[] = 'Bathrooms must be between 0 and 100, in half-bath increments.';
}

$rental['bathrooms'] = number_format((float) $bathrooms, 1, '.', '');

if (!in_array($rental['currency'], ['USD', 'CAD', 'EUR', 'GBP', 'AUD', 'NZD', 'MXN'], true)) {
    $errors[] = 'Choose a valid currency.';
}

if (!in_array($rental['status'], ['draft', 'published'], true)) {
    $errors[] = 'Choose a valid listing status.';
}

foreach (
    [
        'kitchen',
        'wifi',
        'air_conditioning',
        'heating',
        'laundry',
        'parking',
        'pets',
        'pool',
        'hot_tub',
        'outdoor_space',
    ]
    as $amenity
) {
    $key = 'amenity_' . $amenity;
    $rental[$key] = ($input[$key] ?? '') === '1' ? 1 : 0;
}

/*
 * Sleeping arrangements.
 */
$beds = [];

foreach ($input['beds'] as $index => $row) {
    $label = 'Sleeping arrangement ' . ($index + 1);

    $bed = [
        'space_name' => $text($row, 'space_name', "$label: space", 100, true),
        'bed_type' => $text($row, 'bed_type', "$label: bed type", 40, true),
        'quantity' => $integer($row, 'quantity', "$label: quantity", 1, 100),
        'sort_order' => $index,
    ];

    if (
        !in_array(
            $bed['bed_type'],
            ['King', 'Queen', 'Double', 'Twin', 'Bunk bed', 'Sofa bed', 'Futon', 'Other'],
            true,
        )
    ) {
        $errors[] = "$label: choose a valid bed type.";
    }

    $beds[] = $bed;
}

if ($beds === []) {
    $errors[] = 'Add at least one sleeping arrangement.';
}

/*
 * Seasonal rate periods.
 */
$validDate = static function (string $value): bool {
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

    return $date !== false &&
        $date->format('Y-m-d') === $value &&
        $value >= '1000-01-01' &&
        $value <= '9999-12-31';
};

$rates = [];

foreach ($input['rates'] as $index => $row) {
    $label = 'Rate period ' . ($index + 1);

    $rate = [
        'season_name' => $text($row, 'season_name', "$label: name", 100, true),
        'start_date' => (string) ($row['start_date'] ?? ''),
        'end_date' => (string) ($row['end_date'] ?? ''),
        'monthly_basis' => (string) ($row['monthly_basis'] ?? '28_nights'),
        'minimum_nights' => $integer($row, 'minimum_nights', "$label: minimum nights", 1, 365),
        'notes' => $text($row, 'notes', "$label: notes", 500),
    ];

    if (
        !$validDate($rate['start_date']) ||
        !$validDate($rate['end_date']) ||
        $rate['end_date'] < $rate['start_date']
    ) {
        $errors[] = "$label: enter a valid first and last night.";
    }

    if (!in_array($rate['monthly_basis'], ['28_nights', '30_nights', 'calendar_month'], true)) {
        $errors[] = "$label: choose a valid monthly basis.";
    }

    foreach (['nightly_rate', 'weekly_rate', 'monthly_rate'] as $key) {
        $amount = (string) ($row[$key] ?? '');

        if ($amount === '') {
            $rate[$key] = null;
        } elseif (!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', $amount) || (float) $amount <= 0) {
            $errors[] = "$label: rates must be positive amounts without commas.";
            $rate[$key] = null;
        } else {
            $rate[$key] = number_format((float) $amount, 2, '.', '');
        }
    }

    $rates[] = $rate;
}

usort($rates, static function (array $a, array $b): int {
    return strcmp($a['start_date'], $b['start_date']);
});

$previousEnd = null;

foreach ($rates as $rate) {
    if (
        $validDate($rate['start_date']) &&
        $validDate($rate['end_date']) &&
        $rate['end_date'] >= $rate['start_date']
    ) {
        if ($previousEnd !== null && $rate['start_date'] <= $previousEnd) {
            $errors[] = 'Rate periods must not overlap.';
            break;
        }

        $previousEnd = $rate['end_date'];
    }
}

/*
 * Validate the photo before moving it.
 */
$photo = $_FILES['photo'] ?? null;
$photoExtension = null;
$photoError = is_array($photo) ? $photo['error'] ?? UPLOAD_ERR_NO_FILE : UPLOAD_ERR_NO_FILE;

if (!is_int($photoError)) {
    $errors[] = 'Invalid photo upload.';
} elseif ($photoError !== UPLOAD_ERR_NO_FILE) {
    if ($photoError !== UPLOAD_ERR_OK) {
        $errors[] = 'The photo could not be uploaded. Maximum size is 5 MB.';
    } elseif (
        !isset($photo['tmp_name']) ||
        !is_string($photo['tmp_name']) ||
        !is_uploaded_file($photo['tmp_name'])
    ) {
        $errors[] = 'Invalid photo upload.';
    } else {
        $size = filesize($photo['tmp_name']);
        $imageInfo = @getimagesize($photo['tmp_name']);
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($photo['tmp_name']);

        $extensions = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
        ];

        if ($size === false || $size <= 0 || $size > 5 * 1024 * 1024) {
            $errors[] = 'The photo must be no larger than 5 MB.';
        } elseif (
            !$imageInfo ||
            !isset($extensions[$mime]) ||
            ($imageInfo['mime'] ?? '') !== $mime
        ) {
            $errors[] = 'Select a valid JPEG, PNG, or WebP photo.';
        } elseif (
            $imageInfo[0] > 12000 ||
            $imageInfo[1] > 12000 ||
            $imageInfo[0] * $imageInfo[1] > 40000000
        ) {
            $errors[] = 'The photo is too large. Please resize it before uploading.';
        } else {
            $photoExtension = $extensions[$mime];
        }
    }
}

if (
    $rental['status'] === 'published' &&
    $photoError === UPLOAD_ERR_NO_FILE &&
    empty($existingRental['photo_file'])
) {
    $errors[] = 'Please select a property photo before publishing.';
}

$fail = static function (string $message) use ($input, $rentalId): void {
    $_SESSION['vacation_rental_old'] = $input;
    $_SESSION['vacation_rental_failure'] = $message;

    $destination = $rentalId > 0 ? 'vacation-rental-edit/' . $rentalId : 'vacation-rental-add';

    header('Location: ' . DOC_ROOT . $destination);
    exit();
};

if ($errors !== []) {
    $fail(implode("\n", array_unique($errors)));
}

/*
 * Save parent and child records together.
 * runSql() must use the same database connection for these statements.
 */
$db = $cms->getDb();
$movedPhoto = null;
$transactionStarted = false;

try {
    $rental['photo_file'] = $existingRental['photo_file'] ?? null;

    // Editing must preserve the assigned manager.
    $rental['member_id'] = $existingRental ? (int) $existingRental['member_id'] : $viewerId;

    if ($photoExtension !== null) {
        $directory = APP_ROOT . '/public/uploads/vacation-rentals';

        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new RuntimeException('Could not create the rental photo directory.');
        }

        $filename = bin2hex(random_bytes(20)) . '.' . $photoExtension;
        $destination = $directory . '/' . $filename;

        if (!move_uploaded_file($photo['tmp_name'], $destination)) {
            throw new RuntimeException('Could not save the uploaded photo.');
        }

        $movedPhoto = $destination;
        $rental['photo_file'] = 'uploads/vacation-rentals/' . $filename;
    }

    $rental['rates_updated_at'] =
        $rates !== [] || $rental['rate_notes'] !== '' ? date('Y-m-d H:i:s') : null;

    $db->runSql('START TRANSACTION');
    $transactionStarted = true;

    /*
     * Column names come only from the fixed server-built rental array.
     */
    $columns = array_keys($rental);

    if ($rentalId > 0) {
        // Lock and recheck ownership before updating.
        $lockedRental = $db
            ->runSql(
                'SELECT member_id
         FROM vacation_rental
         WHERE id = :id AND website_id = 21
         FOR UPDATE',
                ['id' => $rentalId],
            )
            ->fetch(PDO::FETCH_ASSOC);

        if (
            !$lockedRental ||
            (!$rentalAccess['is_admin'] && (int) $lockedRental['member_id'] !== $viewerId)
        ) {
            throw new RuntimeException('Rental authorization changed.');
        }

        $rental['member_id'] = (int) $lockedRental['member_id'];

        $assignments = array_map(
            static fn(string $column): string => "$column = :$column",
            $columns,
        );

        $parameters = $rental;
        $parameters['rental_id'] = $rentalId;

        $db->runSql(
            'UPDATE vacation_rental
         SET ' .
                implode(', ', $assignments) .
                '
         WHERE id = :rental_id AND website_id = 21',
            $parameters,
        );

        // Replace child rows within the same transaction.
        $db->runSql('DELETE FROM vacation_rental_bed WHERE rental_id = :id', ['id' => $rentalId]);

        $db->runSql('DELETE FROM vacation_rental_rate WHERE rental_id = :id', ['id' => $rentalId]);
    } else {
        $placeholders = array_map(static fn(string $column): string => ':' . $column, $columns);

        $db->runSql(
            'INSERT INTO vacation_rental (' .
                implode(', ', $columns) .
                ')
         VALUES (' .
                implode(', ', $placeholders) .
                ')',
            $rental,
        );

        $rentalId = (int) $db->runSql('SELECT LAST_INSERT_ID() AS id')->fetchColumn();

        if ($rentalId <= 0) {
            throw new RuntimeException('Could not identify the new rental.');
        }
    }

    foreach ($beds as $bed) {
        $bed['rental_id'] = $rentalId;

        $db->runSql(
            'INSERT INTO vacation_rental_bed
                (rental_id, space_name, bed_type, quantity, sort_order)
             VALUES
                (:rental_id, :space_name, :bed_type, :quantity, :sort_order)',
            $bed,
        );
    }

    foreach ($rates as $rate) {
        $rate['rental_id'] = $rentalId;

        $db->runSql(
            'INSERT INTO vacation_rental_rate (
                rental_id, season_name, start_date, end_date,
                nightly_rate, weekly_rate, monthly_rate,
                monthly_basis, minimum_nights, notes
             ) VALUES (
                :rental_id, :season_name, :start_date, :end_date,
                :nightly_rate, :weekly_rate, :monthly_rate,
                :monthly_basis, :minimum_nights, :notes
             )',
            $rate,
        );
    }

    $db->runSql('COMMIT');
    $transactionStarted = false;
} catch (Throwable $exception) {
    if ($transactionStarted) {
        try {
            $db->runSql('ROLLBACK');
        } catch (Throwable $rollbackException) {
            error_log('Vacation rental rollback: ' . $rollbackException->getMessage());
        }
    }

    if ($movedPhoto !== null && is_file($movedPhoto)) {
        unlink($movedPhoto);
    }

    error_log('Vacation rental save: ' . $exception->getMessage());

    $fail(
        'The rental could not be saved. Your entered information has been retained. ' .
            'Please select the photo again and retry.',
    );
}

unset($_SESSION['vacation_rental_old']);

$_SESSION['flash_success'] = 'Vacation rental saved: ' . $rental['title'] . '.';

header('Location: ' . DOC_ROOT . 'vacation-rental-manage?website=21');
exit();

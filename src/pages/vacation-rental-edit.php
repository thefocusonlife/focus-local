<?php
declare(strict_types=1);

$rentalEditId = (int) ($id ?? ($_GET['id'] ?? 0));

if ($rentalEditId <= 0) {
    $_SESSION['flash_failure'] = 'Choose a rental to edit.';
    header('Location: ' . DOC_ROOT . 'index/21');
    exit();
}

require APP_ROOT . '/src/pages/vacation-rental-add.php';
return;

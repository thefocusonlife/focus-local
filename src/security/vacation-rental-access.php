<?php
declare(strict_types=1);

/**
 * Rental permissions for the current signed-in member.
 *
 * Returns:
 * - logged_in
 * - is_admin
 * - can_manage
 * - company_name
 */
function vacationRentalAccess($cms): array
{
    $viewerId = (int) ($_SESSION['id'] ?? 0);
    $role = strtolower((string) ($_SESSION['role'] ?? 'guest'));

    $access = [
        'logged_in' => false,
        'is_admin' => false,
        'can_manage' => false,
        'company_name' => '',
    ];

    if ($viewerId <= 0 || $viewerId === 2 || $role === 'guest') {
        return $access;
    }

    $member = $cms->getMember()->get($viewerId);

    if (!$member) {
        return $access;
    }

    $access['logged_in'] = true;
    $access['is_admin'] = !empty($member['isUberAdmin']);

    if ($access['is_admin']) {
        $access['can_manage'] = true;
        return $access;
    }

    $manager = $cms
        ->getDb()
        ->runSql(
            "SELECT company_name
         FROM vacation_rental_manager
         WHERE website_id = :website_id
           AND member_id = :member_id
           AND status = 'active'
         LIMIT 1",
            [
                'website_id' => 21,
                'member_id' => $viewerId,
            ],
        )
        ->fetch(PDO::FETCH_ASSOC);

    if ($manager) {
        $access['can_manage'] = true;
        $access['company_name'] = (string) $manager['company_name'];
    }

    return $access;
}

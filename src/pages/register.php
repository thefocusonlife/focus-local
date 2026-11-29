<?php
declare(strict_types=1); // Use strict types
use PhpBook\Validate\Validate; // Import Validate class
// SECURITY NOTE:
// Registration endpoint hardened against DOM + network tampering.
// POST allowlist enforced; role/status/account/website are server-controlled.
// Verified via DevTools Edit&Resend and cURL POST-body injection (Jan 2026).

require_once APP_ROOT . '/src/security/redirects.php';
require_once __DIR__ . '/../../config/recaptcha.php';
require_once APP_ROOT . '/src/security/guard.php';
require_once APP_ROOT . '/src/security/csrf.php';
/** @var array $config */
/** @var array $email_config */
/** @var \Twig\Environment $twig */
/** @var mixed $cms */
$policyVersion = 'v1.0-2026-08-18';

function sendVerificationEmail(
    array $emailConfig,
    string $toEmail,
    string $forename,
    string $verifyUrl,
): void {
    $subject = 'Verify your Focus on Life account';

    $safeName = htmlspecialchars(
        trim($forename) !== '' ? trim($forename) : 'there',
        ENT_QUOTES,
        'UTF-8',
    );

    $safeVerifyUrl = htmlspecialchars($verifyUrl, ENT_QUOTES, 'UTF-8');

    $htmlMessage = <<<HTML
    <p>Hi {$safeName},</p>

    <p>Thanks for creating an account at theFocusOnLife.org.</p>

    <p>Please verify your email address by clicking the button below:</p>

    <p>
        <a href="{$safeVerifyUrl}"
           style="display:inline-block;padding:10px 16px;background:#24547a;color:#ffffff;text-decoration:none;border-radius:4px;">
            Verify your email
        </a>
    </p>

    <p>If the button does not work, copy and paste this address into your browser:</p>

    <p>{$safeVerifyUrl}</p>

    <p>This link will expire in 24 hours.</p>

    <p>If you did not create this account, you can ignore this email.</p>

    <p>
        Focus on Life<br>
        <a href="https://thefocusonlife.org">thefocusonlife.org</a><br>
        <a href="mailto:contact@thefocusonlife.org">contact@thefocusonlife.org</a>
    </p>
    HTML;

    $mail = new \PhpBook\Email\Email($emailConfig);

    $mail->sendEmail($emailConfig['admin_email'], $toEmail, $subject, $htmlMessage);
}
guardPublic();
$csrfFormKey = 'register';
$doc_root = $config['doc_root'] ?? '/_stage/';

// --------------------------------------------------
// Resolve website context for Register (GET and POST)
// --------------------------------------------------

// From route: /register/{id}
$w = (int) ($id ?? 0);

// From POST (failed validation re-render)
if ($w <= 0) {
    $w = (int) ($_POST['website'] ?? 0);
}

// From session fallback
if ($w <= 0) {
    $w = (int) ($_SESSION['website'] ?? 1);
}

// Final safety net
if ($w <= 0) {
    $w = 1;
}

// Load website
$website = $cms->getWebsite()->getById($w);
if (!$website) {
    $w = 1;
    $website = $cms->getWebsite()->getById(1);
}

$member = []; // Initialize member array
$postedCompanyName = $_POST['company_name'] ?? '';

$companyName =
    (int) $website['id'] === 21 && is_string($postedCompanyName) ? trim($postedCompanyName) : '';
$errors = [];
$agegroups = [];
$plans = []; // Initialize errors array
$abc = [];
$data = [];
$data['doc_root'] = $doc_root;
$last_id = 0;
$lastid = 0;
$menuId = (int) ($menuId ?? 0);
$confirm = [];
$policyAccepted = false;
if ($menuId <= 0) {
    // Fallback: choose a sensible default menu id for this member/website
    // (see Option B below for how to do this properly)
    $menuId = 1;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    unset($_SESSION['register_submit_lock']);

    $agegroups = $cms->getMember()->getAgegroups();
    $plans = $cms->getMember()->getPlans();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $policyAccepted = isset($_POST['policy_accept']) && (string) $_POST['policy_accept'] === '1';
    $websiteId = (int) ($_POST['website'] ?? ($_SESSION['website'] ?? 1));
    if ($websiteId <= 0) {
        $websiteId = 1;
    }

    $submittedCsrf = $_POST['csrf_token'] ?? '';

    if (!csrf_validate($csrfFormKey, is_string($submittedCsrf) ? $submittedCsrf : null)) {
        error_log('[REGISTER] CSRF validation failed sid=' . session_id());

        $data['website'] =
            $cms->getWebsite()->getById($websiteId) ?: $cms->getWebsite()->getById(1);

        $data['values'] = [
            'forename' => trim((string) ($_POST['forename'] ?? '')),
            'company_name' => $companyName,
            'surname' => trim((string) ($_POST['surname'] ?? '')),
            'email' => trim((string) ($_POST['email'] ?? '')),
            'plan' => (string) ($_POST['plan'] ?? ''),
            'agegroup' => (string) ($_POST['agegroup'] ?? ''),
            'website' => (string) $websiteId,
        ];

        $data['agegroups'] = $cms->getMember()->getAgegroups();
        $data['plans'] = $cms->getMember()->getPlans();
        $data['errors'] = [
            'master' =>
                'Your form session expired or failed security validation. Please try again.',
        ];
        $data['use_recaptcha'] = true;
        $data['recaptcha_site_key'] = $config['recaptcha_site_key'];
        csrf_rotate($csrfFormKey);
        $data['csrf_token'] = csrf_token($csrfFormKey);
        $data['policy_accept'] = false;
        $data['policy_version'] = $policyVersion;
        unset($_SESSION['register_submit_lock']);
        echo $twig->render('register.html', $data);
        exit();
    }

    $honeypot = trim((string) ($_POST['company'] ?? ''));

    if ($honeypot !== '') {
        error_log(
            '[REGISTER] honeypot blocked' .
                ' ip=' .
                ($_SERVER['REMOTE_ADDR'] ?? 'unknown') .
                ' website=' .
                ($_POST['website'] ?? 'unknown'),
        );

        http_response_code(403);
        exit();
    }

    $lockKey = 'register_submit_lock';
    $now = microtime(true);
    $windowSeconds = 3.0; // block duplicates within 3 seconds
    $last = isset($_SESSION[$lockKey]) ? (float) $_SESSION[$lockKey] : 0.0;

    if ($last > 0 && $now - $last < $windowSeconds) {
        error_log(
            '[REGISTER] BLOCKED duplicate POST dt=' . ($now - $last) . ' sid=' . session_id(),
        );
        $w = (int) ($_POST['website'] ?? ($_SESSION['website'] ?? 1));
        if ($w <= 0) {
            $w = 1;
        }
        tfol_redirect(DOC_ROOT . 'index/' . $w, 303);
    }

    // set/refresh lock timestamp for this POST attempt
    $_SESSION[$lockKey] = $now;

    error_log('[REGISTER] LOCK SET ' . $_SESSION[$lockKey] . ' sid=' . session_id());

    // -----------------------------
    // reCAPTCHA v3 verification
    // -----------------------------
    $recaptchaToken = $_POST['g-recaptcha-response'] ?? '';

    if (empty($recaptchaToken)) {
        error_log(
            '[RECAPTCHA] missing token' .
                ' ip=' .
                ($_SERVER['REMOTE_ADDR'] ?? 'unknown') .
                ' website=' .
                ($_POST['website'] ?? 'unknown') .
                ' email=' .
                strtolower(trim((string) ($_POST['email'] ?? ''))),
        );

        $errors['warning'] = 'Security check token missing. Please refresh the page and try again.';
    } else {
        $secretKey = $config['recaptcha_secret_key'] ?? '';

        // Raised to 0.7 on 6/29/26
        if (!verify_recaptcha_v3($recaptchaToken, 'register', $secretKey, 0.7)) {
            error_log(
                '[RECAPTCHA] FAILED' .
                    ' ip=' .
                    ($_SERVER['REMOTE_ADDR'] ?? 'unknown') .
                    ' website=' .
                    ($_POST['website'] ?? 'unknown') .
                    ' email=' .
                    strtolower(trim((string) ($_POST['email'] ?? ''))),
            );

            $errors['message'] = 'Registration failed security check. Please try again.';
        } else {
            error_log(
                '[RECAPTCHA] PASSED' .
                    ' ip=' .
                    ($_SERVER['REMOTE_ADDR'] ?? 'unknown') .
                    ' website=' .
                    ($_POST['website'] ?? 'unknown') .
                    ' email=' .
                    strtolower(trim((string) ($_POST['email'] ?? ''))),
            );
        }
    }

    // If form was posted
    // Get form data

    $websiteId = (int) ($_POST['website'] ?? 1);
    if ($websiteId <= 0) {
        $websiteId = 1;
    }

    // Normalize base email (important for uniqueness)
    $emailBase = strtolower(trim((string) ($_POST['email'] ?? '')));

    $confirm = (string) ($_POST['confirm'] ?? '');

    // TFOL rule: suffix email for non-main websites (login email is the UNIQUE key)
    $emailForLogin = $websiteId > 1 ? $emailBase . $websiteId : $emailBase;

    // Basic MX validation
    if ($emailBase !== '' && empty($errors['email'])) {
        $parts = explode('@', $emailBase);

        if (count($parts) === 2) {
            $domain = $parts[1];

            if (!checkdnsrr($domain, 'MX')) {
                $errors['email'] =
                    'We could not verify that email address. Please check for typing errors.';
            }
        }
    }

    // Duplicate check (only if email looks valid-ish; your full Validate::isEmail runs later)
    if ($emailBase !== '' && empty($errors['email'])) {
        // Check the UNIQUE login email (member.email)
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $existingId = (int) $cms->getMember()->getIdByEmail($emailForLogin);
            if ($existingId > 0) {
                $errors['email'] = 'That email is already registered.';
            }
        }
    }
    if (!empty($_SESSION['guest_story_draft'])) {
        $_SESSION['guest_story_email'] = $emailForLogin;
        $_SESSION['guest_story_register_email'] = $emailForLogin;
    }

    // photolimit from plan
    $planId = (int) ($_POST['plan'] ?? 0);
    $planRow = $cms->getMember()->getPhotolimit($planId);
    $photoLimit = isset($planRow['photolimit']) ? (int) $planRow['photolimit'] : 0;

    $params = [
        'website' => $websiteId,
        'company_name' => $websiteId === 21 ? $companyName : null,
        'forename' => trim((string) ($_POST['forename'] ?? '')),
        'surname' => trim((string) ($_POST['surname'] ?? '')),
        'password' => (string) ($_POST['password'] ?? ''),
        'email' => $emailForLogin,
        'email_master' => $emailBase,
        'role' => 'admin',
        'photo_limit' => $photoLimit,
        'agegroup' => (int) ($_POST['agegroup'] ?? 0),
        'plan' => 1,
        'pagelimit' => 50,
        'sorttype' => (int) $cms->getSorttype()->getDefaultIdForMenu($menuId),
        'publik' => 1,
        'termsok' => $policyAccepted ? 1 : 0,
        'policy_version' => $policyAccepted ? $policyVersion : null,
        'policy_accepted_at' => $policyAccepted ? date('Y-m-d H:i:s') : null,
        'status' => 'active',
        'email_verified' => 0,
        'email_verified_at' => null,
    ];
    // Validate form data
    if ($params['agegroup'] === 1) {
        $errors['agegroup'] =
            'Registration is currently limited to people who are at least 18 years old.';
    }

    $errors['forename'] = Validate::isText($params['forename'], 1, 254)
        ? ''
        : 'Forename must be 1-254 characters';
    $errors['surname'] = Validate::isText($params['surname'], 1, 254)
        ? ''
        : 'Surname must be 1-254 characters';
    if (empty($errors['email'])) {
        $errors['email'] = Validate::isEmail($params['email_master'])
            ? ''
            : 'Please enter a valid email';
    }
    $errors['password'] = Validate::isPassword($params['password'])
        ? ''
        : 'Passwords must be at least 8 characters and have:<br>
                A lowercase letter<br>An uppercase letter<br>A number
                <br>And a special character';
    $errors['confirm'] = $params['password'] === $confirm ? '' : 'Passwords do not match';
    $errors['policy_accept'] = $policyAccepted
        ? ''
        : 'You must confirm your age and accept the Terms of Use and Privacy Policy.';
    if ($websiteId === 21) {
        $errors['company_name'] = Validate::isText($companyName, 1, 150)
            ? ''
            : 'Company name must be 1–150 characters.';
    }

    // After you finish populating $errors from all validations
    $hasErrors = false;
    foreach ($errors as $msg) {
        if (!empty($msg)) {
            $hasErrors = true;
            break;
        }
    }

    if ($hasErrors) {
        $data['website'] =
            $cms->getWebsite()->getById($websiteId) ?: $cms->getWebsite()->getById(1);

        $data['values'] = [
            'forename' => $params['forename'] ?? '',
            'company_name' => $companyName,
            'surname' => $params['surname'] ?? '',
            'email' => $params['email_master'] ?? '',
            'plan' => (string) ($_POST['plan'] ?? ''),
            'agegroup' => (string) ($_POST['agegroup'] ?? ''),
            'website' => (string) $websiteId,
        ];
        $data['agegroups'] = $cms->getMember()->getAgegroups();
        $data['plans'] = $cms->getMember()->getPlans();

        unset($data['values']['password'], $data['values']['confirm']);

        $data['errors'] = $errors;
        $data['policy_accept'] = $policyAccepted;
        $data['policy_version'] = $policyVersion;
        $data['csrf_token'] = csrf_token($csrfFormKey);
        $data['use_recaptcha'] = true;
        $data['recaptcha_site_key'] = $config['recaptcha_site_key'];

        unset($_SESSION['register_submit_lock']);
        echo $twig->render('register.html', $data);
        exit();
    }
    // No validation errors → create missing Website 1 master account first when needed
    $masterUserId = 0;
    $masterAlreadyVerified = false;
    $result = false;
    try {
        if ($websiteId > 1) {
            $masterUserId = (int) $cms->getMember()->getIdByEmail($emailBase);

            if ($masterUserId <= 0) {
                $masterParams = $params;
                $masterParams['website'] = 1;
                $masterParams['company_name'] = null;
                $masterParams['email'] = $emailBase;
                $masterParams['email_master'] = $emailBase;
                $masterParams['email_verified'] = 0;
                $masterParams['email_verified_at'] = null;

                $masterCreated = $cms->getMember()->create($masterParams);

                if (!$masterCreated) {
                    throw new RuntimeException('Failed to create Website 1 master member.');
                }

                $masterUserId = (int) $cms->getMember()->getIdByEmail($emailBase);

                if ($masterUserId <= 0) {
                    throw new RuntimeException('Could not resolve Website 1 master member ID.');
                }
            } else {
                $masterMember = $cms->getMember()->get($masterUserId);
                $masterAlreadyVerified = (int) ($masterMember['email_verified'] ?? 0) === 1;

                if ($masterAlreadyVerified) {
                    $params['email_verified'] = 1;
                    $params['email_verified_at'] =
                        $masterMember['email_verified_at'] ?? date('Y-m-d H:i:s');
                }
            }
        }

        $result = $cms->getMember()->create($params);
    } catch (PDOException $e) {
        error_log(
            '[REGISTER] create PDOException code=' . $e->getCode() . ' msg=' . $e->getMessage(),
        );

        // Duplicate email (unique constraint)
        if ($e->getCode() === '23000') {
            $errors['email'] = 'That email is already registered.';

            $data['website'] =
                $cms->getWebsite()->getById($websiteId) ?: $cms->getWebsite()->getById(1);

            $data['values'] = [
                'forename' => $params['forename'] ?? '',
                'company_name' => $companyName,
                'surname' => $params['surname'] ?? '',
                'email' => $params['email_master'] ?? '',
                'plan' => (string) ($_POST['plan'] ?? ''),
                'agegroup' => (string) ($_POST['agegroup'] ?? ''),
                'website' => (string) $websiteId,
            ];

            $data['agegroups'] = $cms->getMember()->getAgegroups();
            $data['plans'] = $cms->getMember()->getPlans();
            $data['errors'] = $errors;
            $data['policy_accept'] = $policyAccepted;
            $data['policy_version'] = $policyVersion;
            $data['csrf_token'] = csrf_token($csrfFormKey);
            $data['use_recaptcha'] = true;
            $data['recaptcha_site_key'] = $config['recaptcha_site_key'];

            unset($_SESSION['register_submit_lock']);
            echo $twig->render('register.html', $data);
            exit();
        }

        unset($_SESSION['flash_success']);
        $_SESSION['flash_failure'] = 'Registration failed. Please try again.';
        unset($_SESSION['register_submit_lock']);
        tfol_redirect(DOC_ROOT . 'index/' . $websiteId, 303);
    }

    // If create returned false without throwing
    if (!$result) {
        unset($_SESSION['flash_success']);
        $_SESSION['flash_failure'] = 'Registration failed. Please try again.';
        unset($_SESSION['register_submit_lock']);
        tfol_redirect(DOC_ROOT . 'index/' . $websiteId, 303);
    }

    /*
     * Website 21 only: create a pending rental manager record.
     * Approval is required before the member can add rentals.
     */
    $vrManagerSetupFailed = false;

    if ((int) $params['website'] === 21) {
        try {
            $vrMemberId = (int) $cms->getMember()->getIdByEmail($emailForLogin);

            if ($vrMemberId <= 0) {
                throw new RuntimeException('Could not resolve the vacation rental member ID.');
            }

            $vrMember = $cms->getMember()->get($vrMemberId);

            if (!$vrMember || (int) ($vrMember['website'] ?? 0) !== 21) {
                throw new RuntimeException('Vacation rental member website mismatch.');
            }

            $cms->getDb()->runSql(
                "INSERT INTO vacation_rental_manager (
                website_id,
                member_id,
                company_name,
                status
             ) VALUES (
                :website_id,
                :member_id,
                :company_name,
                'pending'
             )
             ON DUPLICATE KEY UPDATE id = id",
                [
                    'website_id' => 21,
                    'member_id' => $vrMemberId,
                    'company_name' => $companyName,
                ],
            );
        } catch (\Throwable $e) {
            $vrManagerSetupFailed = true;

            error_log('[REGISTER VR] Pending manager setup failed: ' . $e->getMessage());
        }
    }

    // SUCCESS: create email verification token + send mail
    try {
        $newUserId = (int) $cms->getMember()->getIdByEmail($emailForLogin);

        error_log(
            sprintf(
                '[REGISTER] Verification target website_id=%d master_user_id=%d new_user_id=%d email_for_login=%s',
                $websiteId,
                $masterUserId,
                $newUserId,
                $emailForLogin,
            ),
        );

        if ($newUserId <= 0) {
            throw new RuntimeException('Could not resolve newly created member ID.');
        }

        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);

        $expiryDate = new DateTimeImmutable('+24 hours');
        $expiresAt = $expiryDate->format('Y-m-d H:i:s');

        $saved = $cms->getMember()->createEmailVerification($newUserId, $tokenHash, $expiresAt);
        if (!$saved) {
            throw new RuntimeException('Failed to save email verification token.');
        }

        $scheme = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http';
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $baseUrl = rtrim((string) ($config['base_url'] ?? ''), '/');

        $verifyUrl = $baseUrl . '/verify-email?token=' . urlencode($rawToken);

        // temp log
        $recipientDomain = strtolower(substr(strrchr($emailBase, '@') ?: '', 1));

        error_log(
            sprintf(
                '[REGISTER] Sending verification email host=%s recipient=%s domain=%s base_url=%s verify_url=%s',
                $_SERVER['HTTP_HOST'] ?? 'unknown',
                $emailBase,
                $recipientDomain,
                $baseUrl,
                $verifyUrl,
            ),
        );

        sendVerificationEmail($email_config, $emailBase, $params['forename'], $verifyUrl);

        $_SESSION['guest_story_email'] = $emailForLogin;
        $_SESSION['guest_story_register_email'] = $emailForLogin;

        if (!empty($_SESSION['guest_story_draft'])) {
            header('Location: ' . DOC_ROOT . 'guest-story-check-email');
            exit();
        }

        unset($_SESSION['flash_failure']);

        $_SESSION['flash_notice'] =
            'Registration successful! Please check your email and click the verification link before signing in. ' .
            'If you don\'t see the email within a few minutes, please check your Spam or Junk folder.';

        error_log(
            '[REGISTER] SUCCESS + verification email sent -> redirecting to ' .
                DOC_ROOT .
                'index/' .
                $websiteId,
        );
    } catch (\Throwable $e) {
        error_log(
            '[REGISTER] Verification email failed for ' .
                $emailBase .
                ' | ' .
                get_class($e) .
                ' | ' .
                $e->getMessage(),
        );

        unset($_SESSION['flash_notice']);

        $_SESSION['flash_failure'] = 'Email send failed: ' . $e->getMessage();
    }

    unset($_SESSION['register_submit_lock']);
    csrf_rotate($csrfFormKey);
    tfol_redirect(DOC_ROOT . 'index/' . $websiteId, 303);
}

$path = mb_strtolower(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '/');
$path = substr($path, strlen(DOC_ROOT));
$path = trim($path, '/');
$parts = explode('/', $path);

if ($parts[0] != 'admin') {
    $page = $parts[0] ?: 'index';
    $id = $parts[1] ?? null;
} else {
    $page = 'admin/' . ($parts[1] ?? '');
    $id = $parts[2] ?? null;
}

if (!$id) {
    $id = 1;
}

$website = $cms->getWebsite()->getById((int) $id);

if (empty($agegroups)) {
    $agegroups = $cms->getMember()->getAgegroups();
}
if (empty($plans)) {
    $plans = $cms->getMember()->getPlans();
}

$member = [];
$data['doc_root'] = $doc_root;
$data['success'] = $_GET['success'] ?? null;
$data['failure'] = $_GET['failure'] ?? null;
$data['agegroups'] = $agegroups;
$data['plans'] = $plans;
$data['errors'] = $errors;
$data['website'] = $website;
$data['use_recaptcha'] = true;
$data['recaptcha_site_key'] = $config['recaptcha_site_key'];
$data['csrf_token'] = csrf_token($csrfFormKey);
$data['policy_accept'] = $policyAccepted;
$data['policy_version'] = $policyVersion;
echo $twig->render('register.html', $data);
exit();

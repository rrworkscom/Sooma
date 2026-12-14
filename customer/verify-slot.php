<?php

declare(strict_types=1);

ini_set('display_errors', '0');
register_shutdown_function(function () {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode([
            'status'  => 'error',
            'message' => 'PHP Fatal Error: ' . $err['message'] . ' in ' . basename($err['file']) . ' line ' . $err['line']
        ]);
    }
});

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json; charset=utf-8');

require __DIR__ . '/../includes/booking-service.php';

/**
 * Normalisasi kategori program kelas (Reformer Pilates / Regular Yoga / All).
 */
function vs_normalize_program(string $raw): string
{
    $v = strtolower(trim($raw));
    if ($v === '' || $v === 'all' || $v === 'all classes' || str_contains($v, 'all class')) {
        return 'all';
    }
    if (str_contains($v, 'pilates') || str_contains($v, 'reformer') || str_contains($v, 'mat')) {
        return 'reformer_pilates';
    }
    if (str_contains($v, 'yoga')) {
        return 'regular_yoga';
    }
    return $v;
}

/**
 * Normalisasi tipe kelas paket atau sesi (group / private / private_group / all).
 */
function vs_normalize_class_type(string $raw): string
{
    $v = strtolower(trim($raw));
    if ($v === '') {
        return '';
    }
    if (
        str_contains($v, 'private group') ||
        str_contains($v, 'private_group') ||
        str_contains($v, 'private-group') ||
        str_contains($v, 'semi private') ||
        str_contains($v, 'semi-private')
    ) {
        return 'private_group';
    }
    if (str_contains($v, 'private')) {
        return 'private';
    }
    if (str_contains($v, 'group')) {
        return 'group';
    }
    if ($v === 'all' || $v === 'all types' || str_contains($v, 'all type')) {
        return 'all';
    }
    return '';
}

/**
 * Validasi kompatibilitas paket terhadap program kelas, tipe kelas, dan jumlah peserta.
 */
function vs_is_package_compatible(
    array $pkg,
    string $targetCategory,
    string $targetClassName,
    string $targetClassType,
    int $attendeeCount
): bool {
    $pkgProg = 'all';
    foreach (['category', 'name'] as $field) {
        if (!empty($pkg[$field])) {
            $norm = vs_normalize_program((string) $pkg[$field]);
            if (in_array($norm, ['all', 'reformer_pilates', 'regular_yoga'], true)) {
                $pkgProg = $norm;
                break;
            }
        }
    }

    $targetProg = vs_normalize_program($targetCategory);
    if (!in_array($targetProg, ['reformer_pilates', 'regular_yoga'], true)) {
        $targetProg = vs_normalize_program($targetClassName);
    }

    if (
        $pkgProg !== 'all' &&
        in_array($targetProg, ['reformer_pilates', 'regular_yoga'], true) &&
        $pkgProg !== $targetProg
    ) {
        return false;
    }

    $nameCombined = trim(implode(' ', array_filter([
        (string) ($pkg['name'] ?? ''),
        (string) ($pkg['type'] ?? ''),
    ])));
    $pkgType = vs_normalize_class_type($nameCombined);

    if (!in_array($pkgType, ['private_group', 'private', 'group'], true) && !empty($pkg['pkg_class_type'])) {
        $pkgType = vs_normalize_class_type((string) $pkg['pkg_class_type']);
    }

    if ($pkgType === '') {
        $pkgType = 'group';
    }

    if ($pkgType === 'all') {
        return true;
    }

    $isPrivate = str_contains(strtolower($targetClassType . ' ' . $targetClassName), 'private');
    if ($isPrivate) {
        if ($attendeeCount > 1 || str_contains(strtolower($targetClassType), 'group')) {
            return in_array($pkgType, ['private_group', 'group'], true);
        }
        return $pkgType === 'private';
    }

    return $pkgType === 'group';
}

/**
 * Validasi aturan voucher di sisi server dan hitung total akhir setelah diskon.
 */
function vs_apply_voucher(
    string $voucherCode,
    int $attendeeCount,
    int $baseSubtotal,
    string $startTime,
    string $birthdate,
    bool $hasAcceptedPrivate
): array {
    $code = strtoupper(trim($voucherCode));
    if ($code === '') {
        return [
            'error'    => null,
            'total'    => $baseSubtotal,
            'discount' => 0,
        ];
    }

    $unitPrice = $attendeeCount > 0 ? intdiv($baseSubtotal, $attendeeCount) : 0;

    if ($code === 'SUMMER400') {
        if (!$hasAcceptedPrivate) {
            return ['error' => 'Voucher Summer Day Out hanya dapat digunakan jika Anda sudah melakukan Request Private dan telah di-accept oleh admin.'];
        }
        if ($attendeeCount < 4 || ($attendeeCount % 4) !== 0) {
            return ['error' => 'Voucher Summer Day Out hanya berlaku untuk total peserta (termasuk attendee) berjumlah 4 atau kelipatan 4.'];
        }
        $finalTotal = (int) (($attendeeCount / 4) * 400000);
        return [
            'error'    => null,
            'total'    => $finalTotal,
            'discount' => max(0, $baseSubtotal - $finalTotal),
        ];
    }

    if ($code === 'GENZ100') {
        $birthYear = 0;
        if (preg_match('/(19\d{2}|20\d{2})/', trim($birthdate), $m)) {
            $birthYear = (int) $m[1];
        }
        if ($birthYear < 1997 || $birthYear > 2012) {
            return ['error' => 'Voucher Calling All Gen Z hanya berlaku untuk customer dengan tahun lahir 1997 - 2012.'];
        }
        if ($unitPrice < 100000) {
            return ['error' => 'Voucher Calling All Gen Z hanya berlaku untuk sesi kelas dengan harga Rp100.000 ke atas.'];
        }
        $finalTotal = 100000 * $attendeeCount;
        return [
            'error'    => null,
            'total'    => $finalTotal,
            'discount' => max(0, $baseSubtotal - $finalTotal),
        ];
    }

    if ($code === 'HAPPYHOUR135') {
        if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $startTime, $tm)) {
            return ['error' => 'Waktu mulai sesi kelas tidak valid untuk pengecekan Happy Hour.'];
        }
        $startMinutes    = ((int) $tm[1]) * 60 + ((int) $tm[2]);
        $inMorningSlot   = ($startMinutes >= 11 * 60 && $startMinutes <= 14 * 60);
        $inAfternoonSlot = ($startMinutes >= 15 * 60 && $startMinutes <= 17 * 60);
        if (!$inMorningSlot && !$inAfternoonSlot) {
            return ['error' => 'Voucher Happy Hour hanya dapat digunakan untuk reservasi kelas pada pukul 11.00 - 14.00 atau 15.00 - 17.00.'];
        }
        $finalTotal = 135000 * $attendeeCount;
        return [
            'error'    => null,
            'total'    => $finalTotal,
            'discount' => max(0, $baseSubtotal - $finalTotal),
        ];
    }

    return ['error' => 'Kode voucher tidak valid atau tidak berlaku.'];
}

$sessionUser = $_SESSION['user'] ?? [];
$userId = (int) ($sessionUser['id'] ?? $sessionUser['user_id'] ?? 0);

if ($userId <= 0) {
    http_response_code(401);
    echo json_encode([
        'status'   => 'unauthenticated',
        'redirect' => '/login-regist/index.php?page=login'
    ]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => 'Method not allowed.']);
    exit;
}

if (!hash_equals($_SESSION['csrf'] ?? '', (string) ($_POST['csrf'] ?? ''))) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Invalid security token. Please refresh the page.']);
    exit;
}

$scheduleId  = (int) ($_POST['schedule_id'] ?? 0);
$classQuery  = bd_sanitize_class_query((string) ($_POST['class_query'] ?? ''));
$data        = bd_parse_submission($_POST);
$packages    = bd_get_packages($userId);
$voucherCode = strtoupper(trim((string) ($_POST['voucher_code'] ?? '')));

// Aturan 1 & 2: Normalisasi payment_method dan ambil user_package_id (atau package_id)
$paymentMethod = strtolower(trim((string) ($_POST['payment_method'] ?? $data['payment_method'] ?? 'dropin')));
if (!in_array($paymentMethod, ['dropin', 'package'], true)) {
    $paymentMethod = 'dropin';
}
$data['payment_method'] = $paymentMethod;

$rawUserPkgStr = trim((string) ($_POST['user_package_id'] ?? ''));
if ($rawUserPkgStr === '' || (int) $rawUserPkgStr <= 0) {
    $rawUserPkgStr = trim((string) ($_POST['package_id'] ?? ''));
}
$requestedUserPackageId = ($paymentMethod === 'package') ? max(0, (int) $rawUserPkgStr) : 0;

if ($paymentMethod !== 'package') {
    $data['user_package_id'] = null;
    $data['package_id']      = null;
} else {
    $data['user_package_id'] = $requestedUserPackageId > 0 ? $requestedUserPackageId : null;
    $data['package_id']      = $requestedUserPackageId > 0 ? $requestedUserPackageId : null;
}

try {
    $pdo = bd_pdo();
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $pdo->exec('SET search_path TO sooma_wellness, public');

    // Jika schedule_id dari form kosong/0, cari ulang dari class_query
    if ($scheduleId <= 0 && !empty($classQuery)) {
        $foundSched = bd_find_or_create_schedule($pdo, $classQuery);
        if (!empty($foundSched['id'])) {
            $scheduleId = (int) $foundSched['id'];
        }
    }

    $customerId = bd_get_or_create_customer_id($pdo, $userId);

    // Ambil detail kelas dari jadwal untuk validasi kompatibilitas paket & batas peserta
    $targetClassName = (string) ($classQuery['className'] ?? '');
    $targetCategory  = (string) ($classQuery['category'] ?? '');
    $targetClassType = (string) ($classQuery['type'] ?? '');
    $slotCap         = 0;

    if ($scheduleId > 0) {
        $stSched = $pdo->prepare("
            SELECT cs.member_slot,
                   COALESCE(mc.class_name, '') AS class_name,
                   COALESCE(NULLIF(TRIM(to_jsonb(mc)->>'category'), ''), mc.class_name, '') AS category,
                   COALESCE(NULLIF(TRIM(to_jsonb(cs)->>'class_type'), ''), NULLIF(TRIM(to_jsonb(mc)->>'class_type'), ''), '') AS class_type
              FROM sooma_wellness.class_schedules cs
              LEFT JOIN sooma_wellness.master_classes mc ON mc.class_id = cs.class_id
             WHERE cs.schedule_id = :sid
             LIMIT 1
        ");
        $stSched->execute([':sid' => $scheduleId]);
        $schedRow = $stSched->fetch(PDO::FETCH_ASSOC);
        if ($schedRow) {
            $slotCap = (int) ($schedRow['member_slot'] ?? 0);
            if (trim((string) $schedRow['class_name']) !== '') {
                $targetClassName = (string) $schedRow['class_name'];
            }
            if (trim((string) $schedRow['category']) !== '') {
                $targetCategory = (string) $schedRow['category'];
            }
            if (trim((string) $schedRow['class_type']) !== '') {
                $targetClassType = (string) $schedRow['class_type'];
            }
        }
    }

    // Tentukan batas maksimal attendee (2 untuk reguler, atau kapasitas kelas untuk private)
    $maxBookingLimit  = 2;
    $isPrivateSession = stripos($targetClassType, 'private') !== false
        || stripos($targetClassName, 'private') !== false;

    if ($isPrivateSession) {
        $maxBookingLimit = $slotCap > 0 ? $slotCap : max(4, (int) ($classQuery['capacity'] ?? 4));
    }

    $attendeeCount = count($data['attendees'] ?? []);
    if ($attendeeCount < 1 || $attendeeCount > $maxBookingLimit) {
        echo json_encode(['status' => 'invalid']);
        exit;
    }

    // Aturan 2 & 3: Validasi paket jika payment_method === 'package'
    $validatedUserPackageId    = null;
    $validatedMasterPackageId  = null;

    if ($paymentMethod === 'package') {
        $pkgBaseSql = "
            SELECT up.user_package_id,
                   up.package_id,
                   up.remaining_sessions,
                   COALESCE(pkg.package_name, 'Class Package') AS name,
                   COALESCE(
                       NULLIF(TRIM(to_jsonb(pkg)->>'variant_label'), ''),
                       COALESCE(pkg.total_sessions, 1)::text || ' Sessions'
                   ) AS type,
                   COALESCE(
                       NULLIF(TRIM(to_jsonb(pkg)->>'class_type'), ''),
                       NULLIF(TRIM(to_jsonb(pkg)->>'package_type'), ''),
                       ''
                   ) AS pkg_class_type,
                   COALESCE(mc.class_name, 'All Classes') AS category
              FROM sooma_wellness.user_packages up
              JOIN sooma_wellness.packages pkg ON pkg.package_id = up.package_id
              LEFT JOIN sooma_wellness.master_classes mc ON mc.class_id = pkg.class_id
             WHERE up.customer_id = :cid
               AND LOWER(COALESCE(NULLIF(TRIM(to_jsonb(up)->>'status'), ''), 'active')) = 'active'
               AND (up.expired_at IS NULL OR up.expired_at > clock_timestamp())
        ";

        if ($requestedUserPackageId > 0) {
            // Gunakan user_package_id yang dipilih user, jangan diganti ke paket paling awal dibeli
            $stPkg = $pdo->prepare($pkgBaseSql . " AND up.user_package_id = :upid LIMIT 1");
            $stPkg->execute([
                ':cid'  => $customerId,
                ':upid' => $requestedUserPackageId,
            ]);
            $pkgRow = $stPkg->fetch(PDO::FETCH_ASSOC);

            if (!$pkgRow) {
                echo json_encode([
                    'status'  => 'error',
                    'message' => 'Paket yang dipilih tidak ditemukan, tidak aktif, atau sudah kedaluwarsa.'
                ]);
                exit;
            }

            if (!vs_is_package_compatible($pkgRow, $targetCategory, $targetClassName, $targetClassType, $attendeeCount)) {
                echo json_encode([
                    'status'  => 'error',
                    'message' => 'Paket yang dipilih tidak berlaku untuk kelas ini.'
                ]);
                exit;
            }

            if ((int) $pkgRow['remaining_sessions'] < $attendeeCount) {
                echo json_encode([
                    'status'  => 'error',
                    'message' => 'Sisa sesi pada paket yang dipilih tidak mencukupi (' . $attendeeCount . ' sesi dibutuhkan).'
                ]);
                exit;
            }

            $validatedUserPackageId   = (int) $pkgRow['user_package_id'];
            $validatedMasterPackageId = (int) $pkgRow['package_id'];
        } else {
            // Hanya jika input user_package_id kosong, cari paket aktif paling awal dibeli yang kompatibel & cukup sesi
            $stAllPkgs = $pdo->prepare($pkgBaseSql . " ORDER BY up.purchased_at ASC NULLS LAST, up.user_package_id ASC");
            $stAllPkgs->execute([':cid' => $customerId]);
            $candidateRows = $stAllPkgs->fetchAll(PDO::FETCH_ASSOC);

            foreach ($candidateRows as $cand) {
                if (
                    vs_is_package_compatible($cand, $targetCategory, $targetClassName, $targetClassType, $attendeeCount) &&
                    (int) $cand['remaining_sessions'] >= $attendeeCount
                ) {
                    $validatedUserPackageId   = (int) $cand['user_package_id'];
                    $validatedMasterPackageId = (int) $cand['package_id'];
                    break;
                }
            }

            if ($validatedUserPackageId === null) {
                echo json_encode([
                    'status'  => 'error',
                    'message' => 'Silakan pilih paket aktif yang sesuai dan memiliki sisa sesi mencukupi.'
                ]);
                exit;
            }
        }

        $data['user_package_id'] = $validatedUserPackageId;
        $data['package_id']      = $validatedUserPackageId;
    }

    $errors = bd_validate_submission($data, $packages);
    if ($errors) {
        echo json_encode(['status' => 'invalid']);
        exit;
    }

    // Ambil birthdate customer untuk validasi GENZ100
    $customerBirthdate = (string) (
        $sessionUser['birthdate']
        ?? $sessionUser['birth_date']
        ?? $sessionUser['date_of_birth']
        ?? $sessionUser['dob']
        ?? $sessionUser['tanggal_lahir']
        ?? ''
    );
    $userEmail = (string) ($sessionUser['email'] ?? '');

    if ($customerBirthdate === '') {
        try {
            $stBirth = $pdo->prepare("
                SELECT COALESCE(
                    NULLIF(to_jsonb(c)->>'birthdate', ''),
                    NULLIF(to_jsonb(c)->>'birth_date', ''),
                    NULLIF(to_jsonb(c)->>'date_of_birth', ''),
                    NULLIF(to_jsonb(c)->>'dob', ''),
                    NULLIF(to_jsonb(c)->>'tanggal_lahir', ''),
                    NULLIF(to_jsonb(u)->>'birthdate', ''),
                    NULLIF(to_jsonb(u)->>'birth_date', ''),
                    NULLIF(to_jsonb(u)->>'date_of_birth', ''),
                    NULLIF(to_jsonb(u)->>'dob', ''),
                    NULLIF(to_jsonb(u)->>'tanggal_lahir', '')
                ) AS dob
                  FROM sooma_wellness.users u
                  LEFT JOIN sooma_wellness.customers c ON c.user_id = u.user_id
                 WHERE u.user_id = :uid
                    OR c.customer_id = :cid
                    OR (:email <> '' AND LOWER(u.email) = LOWER(:email))
                 LIMIT 1
            ");
            $stBirth->execute([
                ':uid'   => $userId,
                ':cid'   => $customerId,
                ':email' => $userEmail,
            ]);
            $dbBirth = $stBirth->fetchColumn();
            if ($dbBirth) {
                $customerBirthdate = (string) $dbBirth;
            }
        } catch (Throwable $ignore) {
        }
    }

    // Cek apakah customer sudah melakukan request private dan di-accept oleh admin
    $hasAcceptedPrivate = false;
    try {
        $stPriv = $pdo->prepare("
            SELECT 1
              FROM sooma_wellness.private_requests pr
             WHERE (
                    (to_jsonb(pr)->>'customer_id') = :cid_txt
                 OR (to_jsonb(pr)->>'user_id') = :uid_txt
             )
               AND LOWER(COALESCE(
                    NULLIF(to_jsonb(pr)->>'status', ''),
                    NULLIF(to_jsonb(pr)->>'request_status', ''),
                    NULLIF(to_jsonb(pr)->>'approval_status', ''),
                    ''
               )) IN ('accepted', 'approved')
             LIMIT 1
        ");
        $stPriv->execute([
            ':cid_txt' => (string) $customerId,
            ':uid_txt' => (string) $userId,
        ]);
        $hasAcceptedPrivate = (bool) $stPriv->fetchColumn();
    } catch (Throwable $ignore) {
        $hasAcceptedPrivate = false;
    }

    // Validasi awal voucher sebelum menahan/membuat booking
    if ($paymentMethod === 'dropin' && $voucherCode !== '') {
        $preCheck = vs_apply_voucher(
            $voucherCode,
            $attendeeCount,
            100000 * $attendeeCount,
            (string) ($classQuery['start'] ?? ''),
            $customerBirthdate,
            $hasAcceptedPrivate
        );
        if ($preCheck['error'] !== null) {
            echo json_encode([
                'status'  => 'error',
                'message' => $preCheck['error']
            ]);
            exit;
        }
    }

    $sessionBookingId = (int) ($_SESSION['booking_draft']['db_id'] ?? 0);

    $result = bd_reserve_slot($pdo, $scheduleId, $userId, $data, $classQuery, $sessionBookingId);

    if ($result['status'] === 'available' || $result['status'] === 'existing') {
        $clientExpectedTotal = (int) ($_POST['expected_total'] ?? -1);
        $baseSubtotal        = (int) ($result['booking']['total'] ?? 0);
        $serverTotal         = $baseSubtotal;
        $discountAmount      = 0;

        if ($paymentMethod === 'dropin') {
            $voucherCalc = vs_apply_voucher(
                $voucherCode,
                $attendeeCount,
                $baseSubtotal,
                (string) ($classQuery['start'] ?? ''),
                $customerBirthdate,
                $hasAcceptedPrivate
            );

            if ($voucherCalc['error'] !== null) {
                echo json_encode([
                    'status'  => 'error',
                    'message' => $voucherCalc['error']
                ]);
                exit;
            }

            $serverTotal    = (int) $voucherCalc['total'];
            $discountAmount = (int) $voucherCalc['discount'];

            if ($result['status'] === 'available' && $clientExpectedTotal >= 0 && $clientExpectedTotal !== $serverTotal) {
                echo json_encode([
                    'status'  => 'error',
                    'message' => 'Class price has changed. Please refresh the page to verify the latest price.'
                ]);
                exit;
            }

            $result['booking']['total'] = $serverTotal;
        }

        // Pastikan payload booking sebelum disimpan ke session bersih sesuai payment_method
        $result['booking']['payment_method'] = $paymentMethod;
        if ($paymentMethod !== 'package') {
            unset($result['booking']['user_package_id'], $result['booking']['package_id']);
        } else {
            $result['booking']['user_package_id'] = $validatedUserPackageId;
            $result['booking']['package_id']      = $validatedUserPackageId;
        }

        bd_store_booking_session($result['booking'], $classQuery);

        $bookingDbId = (int) (
            $result['booking']['db_id']
            ?? $result['booking']['id']
            ?? $_SESSION['booking_draft']['db_id']
            ?? 0
        );

        if ($bookingDbId > 0) {
            // Pastikan kolom user_package_id tersedia di sooma_wellness.bookings
            try {
                $pdo->exec("ALTER TABLE sooma_wellness.bookings ADD COLUMN IF NOT EXISTS user_package_id INT");
            } catch (Throwable $ignore) {
            }

            $stBookCols = $pdo->prepare("
                SELECT column_name
                  FROM information_schema.columns
                 WHERE table_schema = 'sooma_wellness'
                   AND table_name = 'bookings'
            ");
            $stBookCols->execute();
            $bookingCols = array_flip($stBookCols->fetchAll(PDO::FETCH_COLUMN));

            // Cek jika bookings.package_id memiliki FK ke packages(package_id) atau user_packages(user_package_id)
            $packageIdRefTable = null;
            if (isset($bookingCols['package_id'])) {
                try {
                    $stFk = $pdo->prepare("
                        SELECT ccu.table_name
                          FROM information_schema.table_constraints tc
                          JOIN information_schema.key_column_usage kcu
                            ON tc.constraint_name = kcu.constraint_name
                           AND tc.table_schema = kcu.table_schema
                          JOIN information_schema.constraint_column_usage ccu
                            ON ccu.constraint_name = tc.constraint_name
                           AND ccu.table_schema = tc.table_schema
                         WHERE tc.constraint_type = 'FOREIGN KEY'
                           AND tc.table_schema = 'sooma_wellness'
                           AND tc.table_name = 'bookings'
                           AND kcu.column_name = 'package_id'
                         LIMIT 1
                    ");
                    $stFk->execute();
                    $packageIdRefTable = $stFk->fetchColumn() ?: null;
                } catch (Throwable $ignore) {
                }
            }

            // Aturan 1 & 3: Sinkronisasi kolom user_package_id / package_id di tabel bookings & session
            $updSet    = [];
            $updParams = [':bid' => $bookingDbId];

            if (isset($bookingCols['payment_method'])) {
                $updSet[]                    = 'payment_method = :pm';
                $updParams[':pm']            = $paymentMethod;
            }

            if ($paymentMethod !== 'package') {
                if (isset($bookingCols['user_package_id'])) {
                    $updSet[] = 'user_package_id = NULL';
                }
                if (isset($bookingCols['package_id'])) {
                    $updSet[] = 'package_id = NULL';
                }
                if (isset($bookingCols['customer_package_id'])) {
                    $updSet[] = 'customer_package_id = NULL';
                }

                if (isset($_SESSION['booking_selected_package']) && is_array($_SESSION['booking_selected_package'])) {
                    unset($_SESSION['booking_selected_package'][$bookingDbId]);
                    if ($sessionBookingId > 0 && $sessionBookingId !== $bookingDbId) {
                        unset($_SESSION['booking_selected_package'][$sessionBookingId]);
                    }
                    if (empty($_SESSION['booking_selected_package'])) {
                        unset($_SESSION['booking_selected_package']);
                    }
                }

                if (isset($_SESSION['booking_draft']) && is_array($_SESSION['booking_draft'])) {
                    $_SESSION['booking_draft']['payment_method'] = $paymentMethod;
                    unset(
                        $_SESSION['booking_draft']['user_package_id'],
                        $_SESSION['booking_draft']['package_id']
                    );
                }
            } else {
                if (isset($bookingCols['user_package_id'])) {
                    $updSet[]               = 'user_package_id = :upid';
                    $updParams[':upid']     = $validatedUserPackageId;
                }
                if (isset($bookingCols['customer_package_id'])) {
                    $updSet[]               = 'customer_package_id = :cupid';
                    $updParams[':cupid']    = $validatedUserPackageId;
                }
                if (isset($bookingCols['package_id'])) {
                    $updSet[]               = 'package_id = :pkgid';
                    $updParams[':pkgid']    = ($packageIdRefTable === 'packages' && $validatedMasterPackageId !== null)
                        ? $validatedMasterPackageId
                        : $validatedUserPackageId;
                }

                if (!isset($_SESSION['booking_selected_package']) || !is_array($_SESSION['booking_selected_package'])) {
                    $_SESSION['booking_selected_package'] = [];
                }
                $_SESSION['booking_selected_package'][$bookingDbId] = $validatedUserPackageId;

                if (isset($_SESSION['booking_draft']) && is_array($_SESSION['booking_draft'])) {
                    $_SESSION['booking_draft']['payment_method']  = 'package';
                    $_SESSION['booking_draft']['user_package_id'] = $validatedUserPackageId;
                    $_SESSION['booking_draft']['package_id']      = $validatedUserPackageId;
                }
            }

            if (!empty($updSet)) {
                $sqlUpdBooking = sprintf(
                    'UPDATE sooma_wellness.bookings SET %s WHERE booking_id = :bid',
                    implode(', ', $updSet)
                );
                $pdo->prepare($sqlUpdBooking)->execute($updParams);
            }

            // Simpan / perbarui data voucher untuk dibaca oleh payment.php
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS sooma_wellness.booking_vouchers (
                    booking_id      INT PRIMARY KEY,
                    voucher_code    VARCHAR(32) NOT NULL,
                    discount_amount INT NOT NULL DEFAULT 0,
                    final_total     INT NOT NULL,
                    created_at      TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp()
                )
            ");

            if ($paymentMethod === 'dropin' && $voucherCode !== '') {
                $pdo->prepare("
                    INSERT INTO sooma_wellness.booking_vouchers (booking_id, voucher_code, discount_amount, final_total)
                    VALUES (:bid, :code, :disc, :total)
                    ON CONFLICT (booking_id)
                    DO UPDATE SET
                        voucher_code    = EXCLUDED.voucher_code,
                        discount_amount = EXCLUDED.discount_amount,
                        final_total     = EXCLUDED.final_total,
                        created_at      = clock_timestamp()
                ")->execute([
                    ':bid'   => $bookingDbId,
                    ':code'  => $voucherCode,
                    ':disc'  => $discountAmount,
                    ':total' => $serverTotal,
                ]);

                $_SESSION['booking_vouchers'][$bookingDbId] = [
                    'voucher_code'    => $voucherCode,
                    'discount_amount' => $discountAmount,
                    'final_total'     => $serverTotal,
                ];
            } else {
                $pdo->prepare("DELETE FROM sooma_wellness.booking_vouchers WHERE booking_id = :bid")
                    ->execute([':bid' => $bookingDbId]);
                unset($_SESSION['booking_vouchers'][$bookingDbId]);
            }

            // Lepas slot_holds sementara karena slot sudah masuk ke tabel bookings
            try {
                $pdo->prepare("DELETE FROM sooma_wellness.slot_holds WHERE schedule_id = :sid AND user_id = :uid")
                    ->execute([':sid' => $scheduleId, ':uid' => $userId]);
            } catch (Throwable $ignore) {
            }
        }

        echo json_encode([
            'status'   => 'available',
            'redirect' => 'payment.php'
        ]);
        exit;
    }

    if ($result['status'] === 'full') {
        echo json_encode([
            'status'  => 'full',
            'message' => 'Oops, sorry! The last spot in your selected class has just been booked. Kindly choose another available class.'
        ]);
        exit;
    }

    echo json_encode([
        'status'  => 'error',
        'message' => $result['message'] ?? 'Unable to verify slot availability.'
    ]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('[verify-slot] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'status'  => 'error',
        'message' => 'Verify Error: ' . $e->getMessage()
    ]);
}
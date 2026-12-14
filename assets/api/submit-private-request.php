<?php

declare(strict_types=1);

ob_start();

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json; charset=utf-8');

function sendJsonResponse(int $statusCode, array $payload): never
{
    if (ob_get_length()) {
        ob_clean();
    }
    http_response_code($statusCode);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function getTableColumns(PDO $pdo, string $schema, string $table): array
{
    $stmt = $pdo->prepare("
        select column_name
          from information_schema.columns
         where table_schema = :schema
           and table_name = :table
    ");
    $stmt->execute([
        ':schema' => $schema,
        ':table'  => $table,
    ]);

    return array_flip($stmt->fetchAll(PDO::FETCH_COLUMN));
}

function sprNormalizeProgram(string $raw): string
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

function sprNormalizeClassType(string $raw): string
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

function sprIsPackageCompatible(array $pkg, string $targetCategory, string $targetClassName, int $attendeeCount): bool
{
    $pkgProg = 'all';
    foreach (['category', 'name'] as $field) {
        if (!empty($pkg[$field])) {
            $norm = sprNormalizeProgram((string) $pkg[$field]);
            if (in_array($norm, ['all', 'reformer_pilates', 'regular_yoga'], true)) {
                $pkgProg = $norm;
                break;
            }
        }
    }

    $targetProg = sprNormalizeProgram($targetCategory);
    if (!in_array($targetProg, ['reformer_pilates', 'regular_yoga'], true)) {
        $targetProg = sprNormalizeProgram($targetClassName);
    }

    if ($pkgProg !== 'all' && in_array($targetProg, ['reformer_pilates', 'regular_yoga'], true) && $pkgProg !== $targetProg) {
        return false;
    }

    $nameCombined = trim(implode(' ', array_filter([
        (string) ($pkg['name'] ?? ''),
        (string) ($pkg['type'] ?? ''),
    ])));
    $pkgType = sprNormalizeClassType($nameCombined);

    if (!in_array($pkgType, ['private_group', 'private', 'group'], true) && !empty($pkg['pkg_class_type'])) {
        $pkgType = sprNormalizeClassType((string) $pkg['pkg_class_type']);
    }

    if ($pkgType === '') {
        $pkgType = 'group';
    }

    if ($pkgType === 'all') {
        return true;
    }

    if ($attendeeCount > 1) {
        return in_array($pkgType, ['private_group', 'group'], true);
    }

    return $pkgType === 'private';
}

function sprIsCoachAllowedForProgram(PDO $pdo, string $coachName, string $targetProgram): bool
{
    $clean = strtolower(trim((string) preg_replace('/^coach\s+/i', '', $coachName)));
    if ($clean === '' || str_contains($clean, 'any available')) {
        return true;
    }

    try {
        $st = $pdo->prepare("
            select coalesce(
                       nullif(trim(i.specialization), ''),
                       nullif(trim(i.title), ''),
                       ''
                   ) as spec
              from sooma_wellness.instructors i
              join sooma_wellness.users u on u.user_id = i.user_id
             where u.role_id = 2
               and lower(trim(u.name)) like '%' || :cname || '%'
             limit 1
        ");
        $st->execute([':cname' => $clean]);
        $spec = sprNormalizeProgram((string) ($st->fetchColumn() ?: ''));
        if (
            in_array($spec, ['reformer_pilates', 'regular_yoga'], true) &&
            in_array($targetProgram, ['reformer_pilates', 'regular_yoga'], true)
        ) {
            return $spec === $targetProgram;
        }
    } catch (Throwable $ignore) {
    }

    return true;
}

function sprValidateCoachAndAvailability(
    PDO $pdo,
    string $coachInput,
    string $targetProgram,
    string $dateStr,
    string $startTimeStr,
    string $endTimeStr
): array {
    $clean = trim((string) preg_replace('/^coach\s+/i', '', $coachInput));
    if ($clean === '' || str_contains(strtolower($clean), 'any available')) {
        return [
            'ok'            => true,
            'coach_label'   => 'Any Available Coach',
            'instructor_id' => null,
        ];
    }

    if (!sprIsCoachAllowedForProgram($pdo, $clean, $targetProgram)) {
        $programLabel = $targetProgram === 'regular_yoga' ? 'Regular Yoga' : 'Reformer Pilates';
        return [
            'ok'      => false,
            'status'  => 422,
            'message' => 'Coach ' . $clean . ' is not available for ' . $programLabel . ' classes.',
        ];
    }

    $st = $pdo->prepare("
        select i.instructor_id,
               u.name as coach_name
          from sooma_wellness.instructors i
          join sooma_wellness.users u on u.user_id = i.user_id
         where u.role_id = 2
           and (
               lower(trim(u.name)) = lower(:exact_name)
               or lower(trim(u.name)) like '%' || lower(:like_name) || '%'
           )
         order by
           case when lower(trim(u.name)) = lower(:exact_order) then 0 else 1 end,
           i.instructor_id asc
         limit 1
    ");
    $st->execute([
        ':exact_name'  => $clean,
        ':like_name'   => $clean,
        ':exact_order' => $clean,
    ]);
    $inst = $st->fetch(PDO::FETCH_ASSOC);

    if (!$inst) {
        return [
            'ok'      => false,
            'status'  => 422,
            'message' => 'Selected coach (' . $clean . ') was not found in our instructor roster.',
        ];
    }

    $dbCoachName = trim((string) $inst['coach_name']);

    if (!sprIsCoachAllowedForProgram($pdo, $dbCoachName, $targetProgram)) {
        $programLabel = $targetProgram === 'regular_yoga' ? 'Regular Yoga' : 'Reformer Pilates';
        return [
            'ok'      => false,
            'status'  => 422,
            'message' => 'Coach ' . $dbCoachName . ' is not available for ' . $programLabel . ' classes.',
        ];
    }

    // Cek bentrok jadwal di class_schedules
    $stConflict = $pdo->prepare("
        select count(*)
          from sooma_wellness.class_schedules cs
         where cs.instructor_id = :iid
           and cs.schedule_date = cast(:sdate as date)
           and (cast(:stime as time) < cs.end_time and cast(:etime as time) > cs.start_time)
    ");
    $stConflict->execute([
        ':iid'   => (int) $inst['instructor_id'],
        ':sdate' => $dateStr,
        ':stime' => $startTimeStr,
        ':etime' => $endTimeStr,
    ]);

    if ((int) $stConflict->fetchColumn() > 0) {
        return [
            'ok'      => false,
            'status'  => 409,
            'message' => 'Coach ' . $dbCoachName . ' already has another class scheduled at this date and time.',
        ];
    }

    return [
        'ok'            => true,
        'coach_label'   => $dbCoachName,
        'instructor_id' => (int) $inst['instructor_id'],
    ];
}

function sprValidateSelectedUserPackage(
    PDO $pdo,
    int $userPackageId,
    int $customerId,
    string $targetCategory,
    string $targetClassName,
    string $targetClassType,
    int $attendeeCount
): array {
    $stPkg = $pdo->prepare("
        select up.user_package_id,
               up.package_id,
               up.remaining_sessions as rem,
               coalesce(pkg.package_name, 'Class Package') as name,
               coalesce(
                   nullif(trim(to_jsonb(pkg)->>'variant_label'), ''),
                   coalesce(pkg.total_sessions, 1)::text || ' Sessions'
               ) as type,
               coalesce(
                   nullif(trim(to_jsonb(pkg)->>'class_type'), ''),
                   nullif(trim(to_jsonb(pkg)->>'package_type'), ''),
                   ''
               ) as pkg_class_type,
               coalesce(mc.class_name, 'All Classes') as category
          from sooma_wellness.user_packages up
          join sooma_wellness.packages pkg on pkg.package_id = up.package_id
          left join sooma_wellness.master_classes mc on mc.class_id = pkg.class_id
         where up.user_package_id = :upid
           and up.customer_id = :cid
           and lower(coalesce(nullif(trim(to_jsonb(up)->>'status'), ''), 'active')) = 'active'
           and (up.expired_at is null or up.expired_at > clock_timestamp())
         limit 1
    ");
    $stPkg->execute([
        ':upid' => $userPackageId,
        ':cid'  => $customerId,
    ]);
    $pkgRow = $stPkg->fetch(PDO::FETCH_ASSOC);

    if (!$pkgRow) {
        return [
            'ok'      => false,
            'status'  => 404,
            'message' => 'Selected active package was not found on your account or has expired.',
        ];
    }

    if (!sprIsPackageCompatible($pkgRow, $targetCategory, $targetClassName, $attendeeCount)) {
        return [
            'ok'      => false,
            'status'  => 422,
            'message' => 'Selected package is not applicable for ' . $targetClassType . ' ' . $targetCategory . '.',
        ];
    }

    if ((int) $pkgRow['rem'] < $attendeeCount) {
        return [
            'ok'      => false,
            'status'  => 422,
            'message' => 'Your package does not have enough remaining sessions (' . $attendeeCount . ' required).',
        ];
    }

    return [
        'ok'  => true,
        'row' => $pkgRow,
    ];
}

function sprSyncSelectedPackageSession(int $requestId, ?int $bookingId, string $paymentMethod, int $userPackageId): void
{
    if ($paymentMethod === 'package' && $userPackageId > 0) {
        if (!isset($_SESSION['booking_selected_package']) || !is_array($_SESSION['booking_selected_package'])) {
            $_SESSION['booking_selected_package'] = [];
        }
        if ($requestId > 0) {
            $_SESSION['booking_selected_package'][$requestId] = $userPackageId;
        }
        if ($bookingId !== null && $bookingId > 0) {
            $_SESSION['booking_selected_package'][$bookingId] = $userPackageId;
        }
        return;
    }

    if (isset($_SESSION['booking_selected_package']) && is_array($_SESSION['booking_selected_package'])) {
        if ($requestId > 0) {
            unset($_SESSION['booking_selected_package'][$requestId]);
        }
        if ($bookingId !== null && $bookingId > 0) {
            unset($_SESSION['booking_selected_package'][$bookingId]);
        }
        if (empty($_SESSION['booking_selected_package'])) {
            unset($_SESSION['booking_selected_package']);
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendJsonResponse(405, ['success' => false, 'message' => 'Method not allowed.']);
}

$connPath = __DIR__ . '/../../login-regist/connection.php';
if (!file_exists($connPath)) {
    sendJsonResponse(500, ['success' => false, 'message' => 'Database connection file not found.']);
}

require_once __DIR__ . '/../../login-regist/connection.php';

/** @var PDO $pdo */
if (!isset($pdo) || !$pdo instanceof PDO) {
    sendJsonResponse(500, ['success' => false, 'message' => 'Database connection not available.']);
}

$userId = (int) ($_SESSION['user_id'] ?? $_SESSION['user']['user_id'] ?? $_SESSION['user']['id'] ?? $_SESSION['id'] ?? 0);
if ($userId <= 0) {
    sendJsonResponse(401, ['success' => false, 'message' => 'Please log in before submitting a private class request.']);
}

$renewRequestId = (int) ($_POST['renew_request_id'] ?? 0);
$classIndexRaw  = trim((string) ($_POST['class_index'] ?? ''));
$classIdRaw     = trim((string) ($_POST['class_id'] ?? ''));
$className      = trim((string) ($_POST['class_name'] ?? ''));
$category       = trim((string) ($_POST['category'] ?? ''));

$allowedLevels = ['Beginner', 'Intermediate', 'Advanced'];
$rawLevel      = trim((string) ($_POST['level'] ?? $_POST['class_level'] ?? ''));
$normLevel     = ucfirst(strtolower($rawLevel));
$level         = in_array($normLevel, $allowedLevels, true) ? $normLevel : 'Beginner';

$date          = trim((string) ($_POST['date'] ?? $_POST['preferred_date'] ?? ''));
$time          = trim((string) ($_POST['time'] ?? $_POST['start_time'] ?? ''));
$coach         = trim((string) ($_POST['coach'] ?? $_POST['preferred_coach'] ?? ''));
$specialNotes  = trim((string) ($_POST['special_notes'] ?? $_POST['notes'] ?? $_POST['session_notes'] ?? ''));
$paymentMethod = strtolower(trim((string) ($_POST['payment_method'] ?? 'dropin')));

if (!in_array($paymentMethod, ['dropin', 'package'], true)) {
    $paymentMethod = 'dropin';
}

// Aturan 1 & 2: Ambil user_package_id (atau package_id) hanya jika payment_method === 'package'
$rawUserPkgStr = trim((string) ($_POST['user_package_id'] ?? ''));
if ($rawUserPkgStr === '' || (int) $rawUserPkgStr <= 0) {
    $rawUserPkgStr = trim((string) ($_POST['package_id'] ?? ''));
}
$packageId = ($paymentMethod === 'package') ? max(0, (int) $rawUserPkgStr) : 0;

if ($renewRequestId > 0) {
    if ($date === '' || $time === '') {
        sendJsonResponse(422, ['success' => false, 'message' => 'Please select your preferred date and time.']);
    }
} elseif (($classIdRaw === '' && $className === '') || $date === '' || $time === '') {
    sendJsonResponse(422, ['success' => false, 'message' => 'Please complete class, date, and time fields.']);
}

$studioTz = new DateTimeZone('Asia/Jakarta');
$todayWib = new DateTimeImmutable('today', $studioTz);
$minWib   = $todayWib->modify('+1 day');
$maxWib   = $todayWib->modify('+7 days');

try {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        sendJsonResponse(422, ['success' => false, 'message' => 'Invalid preferred date format.']);
    }

    $cleanTime = substr($time, 0, 5);
    $startDt   = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $date . ' ' . $cleanTime, $studioTz);
    if (!$startDt || $startDt->format('Y-m-d') !== $date) {
        sendJsonResponse(422, ['success' => false, 'message' => 'Invalid preferred date or time format.']);
    }
} catch (Throwable $dtErr) {
    sendJsonResponse(422, ['success' => false, 'message' => 'Invalid preferred date or time format.']);
}

$allowedSlots = [
    '07:00', '08:00', '09:00', '10:00', '11:00', '12:00',
    '13:00', '14:00', '15:00', '16:00', '17:00', '18:00', '19:00',
];

if (!in_array($startDt->format('H:i'), $allowedSlots, true)) {
    sendJsonResponse(422, [
        'success' => false,
        'message' => 'Preferred time must be an exact hour between 07:00 and 19:00 WIB.',
    ]);
}

$reqDay = new DateTimeImmutable($startDt->format('Y-m-d'), $studioTz);
if ($reqDay < $minWib || $reqDay > $maxWib) {
    sendJsonResponse(422, [
        'success' => false,
        'message' => 'Private sessions must be requested from tomorrow (H+1) up to 7 days ahead (H+7), WIB. Please choose a date between '
            . $minWib->format('Y-m-d') . ' and ' . $maxWib->format('Y-m-d') . '.',
    ]);
}

$endDt = $startDt->modify('+1 hour');

$attendees = [];
$medicalSummaryParts = [];
$pregnancyUnconfirmed = [];

if ($renewRequestId <= 0) {
    foreach ((array) ($_POST['attendees'] ?? []) as $row) {
        if (!is_array($row)) {
            continue;
        }
        $name  = trim((string) ($row['name'] ?? ''));
        $phone = (string) preg_replace('/[^\d+]/', '', (string) ($row['phone'] ?? ''));
        $email = trim((string) ($row['email'] ?? ''));
        $med   = trim((string) ($row['medical'] ?? ''));
        $np    = !empty($row['not_pregnant']) && $row['not_pregnant'] !== '0';

        if ($name === '' || $phone === '' || $email === '') {
            continue;
        }

        $attendees[] = [
            'name'         => $name,
            'phone'        => $phone,
            'email'        => $email,
            'medical'      => $med,
            'not_pregnant' => $np,
        ];

        if (!$np) {
            $pregnancyUnconfirmed[] = $name;
        }

        if ($med !== '') {
            $medicalSummaryParts[] = $med;
        }
    }

    if (empty($attendees)) {
        sendJsonResponse(422, ['success' => false, 'message' => 'Please fill in at least one valid participant.']);
    }

    if (count($attendees) > 4) {
        sendJsonResponse(422, ['success' => false, 'message' => 'Maximum 4 participants per private request.']);
    }

    if (!empty($pregnancyUnconfirmed)) {
        sendJsonResponse(422, [
            'success' => false,
            'message' => 'Please confirm that every participant is not currently pregnant (' . implode(', ', $pregnancyUnconfirmed) . ').',
        ]);
    }

    if ($paymentMethod === 'package' && $packageId <= 0) {
        sendJsonResponse(422, ['success' => false, 'message' => 'Please select an active package before submitting.']);
    }
}

try {
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('set search_path to sooma_wellness, public');

    $availableCols = getTableColumns($pdo, 'sooma_wellness', 'request_classes');
    $neededCols = [
        'level'           => 'varchar(50)',
        'class_type'      => 'varchar(50)',
        'payment_method'  => 'varchar(32)',
        'user_package_id' => 'int',
    ];
    $addedAnyCol = false;
    foreach ($neededCols as $colName => $colDef) {
        if (!isset($availableCols[$colName])) {
            try {
                $pdo->exec("alter table sooma_wellness.request_classes add column if not exists {$colName} {$colDef}");
                $addedAnyCol = true;
            } catch (Throwable $ignore) {
            }
        }
    }
    if ($addedAnyCol) {
        $availableCols = getTableColumns($pdo, 'sooma_wellness', 'request_classes');
    }

    $pdo->beginTransaction();

    $stCust = $pdo->prepare('select customer_id from sooma_wellness.customers where user_id = :uid limit 1');
    $stCust->execute([':uid' => $userId]);
    $customerId = $stCust->fetchColumn();

    if ($customerId === false) {
        if ($renewRequestId > 0) {
            $pdo->rollBack();
            sendJsonResponse(404, ['success' => false, 'message' => 'Customer profile not found.']);
        }
        $insCust = $pdo->prepare('insert into sooma_wellness.customers (user_id) values (:uid) returning customer_id');
        $insCust->execute([':uid' => $userId]);
        $customerId = (int) $insCust->fetchColumn();
    } else {
        $customerId = (int) $customerId;
    }

    if ($renewRequestId > 0) {
        $stExisting = $pdo->prepare("
            select rc.*,
                   to_jsonb(rc) as rc_json,
                   mc.class_name as master_class_name
              from sooma_wellness.request_classes rc
              join sooma_wellness.master_classes mc on mc.class_id = rc.class_id
             where rc.request_id = :rid
               and rc.customer_id = :cid
             for update of rc
        ");
        $stExisting->execute([
            ':rid' => $renewRequestId,
            ':cid' => $customerId,
        ]);
        $existingReq = $stExisting->fetch(PDO::FETCH_ASSOC);

        if (!$existingReq) {
            $pdo->rollBack();
            sendJsonResponse(404, ['success' => false, 'message' => 'Rejected private request not found.']);
        }

        if (strtolower(trim((string) ($existingReq['status'] ?? ''))) !== 'rejected') {
            $pdo->rollBack();
            sendJsonResponse(409, ['success' => false, 'message' => 'Only rejected requests can be renewed.']);
        }

        $exMeta            = json_decode((string) ($existingReq['rc_json'] ?? '{}'), true) ?: [];
        $resolvedClassName = (string) $existingReq['master_class_name'];
        if (!str_starts_with(strtolower($resolvedClassName), 'private')) {
            $resolvedClassName = 'Private ' . $resolvedClassName;
        }
        $resolvedCategory  = trim((string) preg_replace('/^private\s+/i', '', $resolvedClassName));
        $qty               = max(1, (int) ($exMeta['attendee_count'] ?? 1));
        $resolvedClassType = $qty > 1 ? 'Private Group' : 'Private';
        $resolvedLevel     = trim((string) ($exMeta['level'] ?? 'Beginner')) ?: 'Beginner';
        $lockedCoach       = trim((string) ($exMeta['preferred_coach'] ?? 'Any Available Coach'));
        $existingBookingId = isset($exMeta['booking_id']) && (int) $exMeta['booking_id'] > 0
            ? (int) $exMeta['booking_id']
            : null;

        $postedPayMethod   = strtolower(trim((string) ($_POST['payment_method'] ?? '')));
        $lockedPayMethod   = in_array($postedPayMethod, ['dropin', 'package'], true)
            ? $postedPayMethod
            : strtolower(trim((string) ($exMeta['payment_method'] ?? 'dropin')));
        if (!in_array($lockedPayMethod, ['dropin', 'package'], true)) {
            $lockedPayMethod = 'dropin';
        }

        if ($lockedPayMethod !== 'package') {
            $lockedPkgId = 0;
        } else {
            $lockedPkgId = $packageId > 0
                ? $packageId
                : (int) ($exMeta['user_package_id'] ?? $exMeta['package_id'] ?? $exMeta['customer_package_id'] ?? 0);
        }

        $targetProgram = sprNormalizeProgram($resolvedCategory);
        if (!in_array($targetProgram, ['reformer_pilates', 'regular_yoga'], true)) {
            $targetProgram = sprNormalizeProgram($resolvedClassName);
        }

        $coachValidation = sprValidateCoachAndAvailability(
            $pdo,
            $lockedCoach,
            $targetProgram,
            $startDt->format('Y-m-d'),
            $startDt->format('H:i:s'),
            $endDt->format('H:i:s')
        );

        if (!$coachValidation['ok']) {
            $pdo->rollBack();
            sendJsonResponse((int) ($coachValidation['status'] ?? 422), [
                'success' => false,
                'message' => (string) $coachValidation['message'],
            ]);
        }

        if ($lockedPayMethod === 'package') {
            if ($lockedPkgId <= 0) {
                $pdo->rollBack();
                sendJsonResponse(422, [
                    'success' => false,
                    'message' => 'Please select an active package before renewing.',
                ]);
            }

            $pkgCheck = sprValidateSelectedUserPackage(
                $pdo,
                $lockedPkgId,
                $customerId,
                $resolvedCategory,
                $resolvedClassName,
                $resolvedClassType,
                $qty
            );

            if (!$pkgCheck['ok']) {
                $pdo->rollBack();
                sendJsonResponse((int) ($pkgCheck['status'] ?? 422), [
                    'success' => false,
                    'message' => (string) $pkgCheck['message'],
                ]);
            }
        }

        $updParts = [
            'preferred_date = cast(:preferred_date as date)',
            'preferred_time = cast(:preferred_time as time)',
            "status = 'pending'",
        ];
        $updParams = [
            ':preferred_date' => $startDt->format('Y-m-d'),
            ':preferred_time' => $startDt->format('H:i:s'),
            ':rid'            => $renewRequestId,
            ':cid'            => $customerId,
        ];

        $savedPkgOrNull = ($lockedPayMethod === 'package' && $lockedPkgId > 0) ? $lockedPkgId : null;

        if (isset($availableCols['payment_method'])) {
            $updParts[]                  = 'payment_method = :payment_method';
            $updParams[':payment_method'] = $lockedPayMethod;
        }
        if (isset($availableCols['user_package_id'])) {
            $updParts[]                   = 'user_package_id = :user_package_id';
            $updParams[':user_package_id'] = $savedPkgOrNull;
        }
        if (isset($availableCols['package_id'])) {
            $updParts[]              = 'package_id = :package_id';
            $updParams[':package_id'] = $savedPkgOrNull;
        }
        if (isset($availableCols['customer_package_id'])) {
            $updParts[]                       = 'customer_package_id = :customer_package_id';
            $updParams[':customer_package_id'] = $savedPkgOrNull;
        }
        if (isset($availableCols['admin_note'])) {
            $updParts[] = 'admin_note = null';
        }
        if (isset($availableCols['schedule_id'])) {
            $updParts[] = 'schedule_id = null';
        }
        if (isset($availableCols['booking_id'])) {
            $updParts[] = 'booking_id = null';
        }
        if (isset($availableCols['updated_at'])) {
            $updParts[] = 'updated_at = clock_timestamp()';
        }

        $stUpd = $pdo->prepare(sprintf(
            'update sooma_wellness.request_classes set %s where request_id = :rid and customer_id = :cid',
            implode(', ', $updParts)
        ));
        $stUpd->execute($updParams);

        $pdo->commit();

        sprSyncSelectedPackageSession($renewRequestId, $existingBookingId, $lockedPayMethod, $lockedPkgId);

        $requestCode  = sprintf('REQ-%04d', $renewRequestId);
        $defaultImage = stripos($resolvedCategory . ' ' . $resolvedClassName, 'yoga') !== false
            ? '../assets/images/class-yoga.jpg'
            : '../assets/images/class-pilates.jpg';

        $savedAttList = json_decode((string) ($exMeta['attendees_data'] ?? '[]'), true);
        if (!is_array($savedAttList) || empty($savedAttList)) {
            $savedAttList = [['name' => 'Participant', 'phone' => '-']];
        }

        $summarySessionData = [
            'request_id'      => $renewRequestId,
            'booking_code'    => $requestCode,
            'class_name'      => $resolvedClassName,
            'category'        => $resolvedCategory,
            'class_type'      => $resolvedClassType,
            'image'           => $defaultImage,
            'date_readable'   => $startDt->format('l, j F Y'),
            'time_readable'   => $startDt->format('H.i') . ' - ' . $endDt->format('H.i') . ' WIB',
            'coach'           => (string) $coachValidation['coach_label'],
            'level'           => $resolvedLevel,
            'payment_method'  => $lockedPayMethod,
            'user_package_id' => $savedPkgOrNull,
            'package_id'      => $savedPkgOrNull,
            'people_text'     => $qty . ($qty === 1 ? ' Person' : ' People'),
            'participants'    => implode(', ', array_map(static fn(array $a): string => (string) ($a['name'] ?? '-'), $savedAttList)),
            'lead_phone'      => (string) ($savedAttList[0]['phone'] ?? '-'),
        ];

        $_SESSION['rp_last_submitted']    = $summarySessionData;
        $_SESSION['last_private_request'] = $summarySessionData;

        sendJsonResponse(200, [
            'success'         => true,
            'request_id'      => $renewRequestId,
            'booking_code'    => $requestCode,
            'class_type'      => $resolvedClassType,
            'level'           => $resolvedLevel,
            'payment_method'  => $lockedPayMethod,
            'user_package_id' => $savedPkgOrNull,
            'package_id'      => $savedPkgOrNull,
        ]);
    }

    $masterClass = null;
    $hasExplicitClassId = ($classIdRaw !== '' && ctype_digit($classIdRaw) && $classIdRaw !== $classIndexRaw);

    if ($hasExplicitClassId) {
        $st = $pdo->prepare('select class_id, class_name from sooma_wellness.master_classes where class_id = :cid limit 1');
        $st->execute([':cid' => (int) $classIdRaw]);
        $masterClass = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    if (!$masterClass && $className !== '') {
        $normalizedName = trim((string) preg_replace('/^private\s+/i', '', $className));

        $st = $pdo->prepare("
            select class_id, class_name
              from sooma_wellness.master_classes
             where lower(trim(class_name)) in (lower(:exact_name_1), lower(:norm_name))
             order by
               case when lower(trim(class_name)) = lower(:exact_name_2) then 0 else 1 end,
               class_id asc
             limit 1
        ");
        $st->execute([
            ':exact_name_1' => $className,
            ':exact_name_2' => $className,
            ':norm_name'    => $normalizedName,
        ]);
        $masterClass = $st->fetch(PDO::FETCH_ASSOC) ?: null;

        if (!$masterClass && $normalizedName !== '') {
            $stLike = $pdo->prepare("
                select class_id, class_name
                  from sooma_wellness.master_classes
                 where lower(class_name) like '%' || lower(:norm_name) || '%'
                    or (:cat_1 <> '' and lower(class_name) like '%' || lower(:cat_2) || '%')
                 order by class_id asc
                 limit 1
            ");
            $stLike->execute([
                ':norm_name' => $normalizedName,
                ':cat_1'     => $category,
                ':cat_2'     => $category,
            ]);
            $masterClass = $stLike->fetch(PDO::FETCH_ASSOC) ?: null;
        }
    }

    if (!$masterClass) {
        $pdo->rollBack();
        sendJsonResponse(404, [
            'success' => false,
            'message' => 'Selected class (' . ($className !== '' ? $className : $classIdRaw) . ') was not found in master classes.',
        ]);
    }

    $qty = count($attendees);
    $resolvedClassName = $className !== '' ? $className : (string) $masterClass['class_name'];
    $resolvedCategory  = $category !== '' ? $category : trim((string) preg_replace('/^private\s+/i', '', $resolvedClassName));
    $resolvedClassType = $qty > 1 ? 'Private Group' : 'Private';

    $targetProgram = sprNormalizeProgram($resolvedCategory);
    if (!in_array($targetProgram, ['reformer_pilates', 'regular_yoga'], true)) {
        $targetProgram = sprNormalizeProgram($resolvedClassName);
    }

    if (!sprIsCoachAllowedForProgram($pdo, $coach, $targetProgram)) {
        $pdo->rollBack();
        sendJsonResponse(422, [
            'success' => false,
            'message' => 'Selected coach is not available for ' . $resolvedCategory . '.',
        ]);
    }

    // Validasi coach ke database (keaktifan & ketersediaan jadwal)
    $coachValidation = sprValidateCoachAndAvailability(
        $pdo,
        $coach,
        $targetProgram,
        $startDt->format('Y-m-d'),
        $startDt->format('H:i:s'),
        $endDt->format('H:i:s')
    );

    if (!$coachValidation['ok']) {
        $pdo->rollBack();
        sendJsonResponse((int) ($coachValidation['status'] ?? 422), [
            'success' => false,
            'message' => (string) $coachValidation['message'],
        ]);
    }

    // Aturan 2: Validasi paket aktif di sooma_wellness.user_packages
    if ($paymentMethod === 'package') {
        $pkgCheck = sprValidateSelectedUserPackage(
            $pdo,
            $packageId,
            $customerId,
            $resolvedCategory,
            $resolvedClassName,
            $resolvedClassType,
            $qty
        );

        if (!$pkgCheck['ok']) {
            $pdo->rollBack();
            sendJsonResponse((int) ($pkgCheck['status'] ?? 422), [
                'success' => false,
                'message' => (string) $pkgCheck['message'],
            ]);
        }
    }

    $medicalNotes   = !empty($medicalSummaryParts) ? implode('; ', $medicalSummaryParts) : null;
    $coachText      = (string) $coachValidation['coach_label'];
    $instructorId   = $coachValidation['instructor_id'];
    $resolvedLevel  = $level;
    $savedPkgOrNull = ($paymentMethod === 'package' && $packageId > 0) ? $packageId : null;

    $columns = ['customer_id', 'class_id', 'preferred_date', 'preferred_time', 'medical_notes', 'status'];
    $holders = [':customer_id', ':class_id', 'cast(:preferred_date as date)', 'cast(:preferred_time as time)', ':medical_notes', ':status'];
    $params  = [
        ':customer_id'    => $customerId,
        ':class_id'       => (int) $masterClass['class_id'],
        ':preferred_date' => $startDt->format('Y-m-d'),
        ':preferred_time' => $startDt->format('H:i:s'),
        ':medical_notes'  => $medicalNotes,
        ':status'         => 'pending',
    ];

    if (isset($availableCols['preferred_coach'])) {
        $columns[] = 'preferred_coach';
        $holders[] = ':preferred_coach';
        $params[':preferred_coach'] = $coachText;
    }
    if (isset($availableCols['instructor_id']) && $instructorId !== null) {
        $columns[] = 'instructor_id';
        $holders[] = ':instructor_id';
        $params[':instructor_id'] = $instructorId;
    }
    if (isset($availableCols['level'])) {
        $columns[] = 'level';
        $holders[] = ':level';
        $params[':level'] = $resolvedLevel;
    }
    if (isset($availableCols['class_type'])) {
        $columns[] = 'class_type';
        $holders[] = ':class_type';
        $params[':class_type'] = $resolvedClassType;
    }
    if (isset($availableCols['attendee_count'])) {
        $columns[] = 'attendee_count';
        $holders[] = ':attendee_count';
        $params[':attendee_count'] = $qty;
    }
    if (isset($availableCols['attendees_data'])) {
        $columns[] = 'attendees_data';
        $holders[] = 'cast(:attendees_data as jsonb)';
        $params[':attendees_data'] = json_encode($attendees, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
    if (isset($availableCols['special_notes'])) {
        $columns[] = 'special_notes';
        $holders[] = ':special_notes';
        $params[':special_notes'] = $specialNotes !== '' ? $specialNotes : null;
    }
    if (isset($availableCols['payment_method'])) {
        $columns[] = 'payment_method';
        $holders[] = ':payment_method';
        $params[':payment_method'] = $paymentMethod;
    }
    if (isset($availableCols['user_package_id'])) {
        $columns[] = 'user_package_id';
        $holders[] = ':user_package_id';
        $params[':user_package_id'] = $savedPkgOrNull;
    }
    if (isset($availableCols['package_id'])) {
        $columns[] = 'package_id';
        $holders[] = ':package_id';
        $params[':package_id'] = $savedPkgOrNull;
    }
    if (isset($availableCols['customer_package_id'])) {
        $columns[] = 'customer_package_id';
        $holders[] = ':customer_package_id';
        $params[':customer_package_id'] = $savedPkgOrNull;
    }

    $sql = sprintf(
        'insert into sooma_wellness.request_classes (%s) values (%s) returning request_id',
        implode(', ', $columns),
        implode(', ', $holders)
    );

    $insReq = $pdo->prepare($sql);
    $insReq->execute($params);
    $requestId   = (int) $insReq->fetchColumn();
    $requestCode = sprintf('REQ-%04d', $requestId);

    $pdo->commit();

    // Aturan 1 & 3: Sinkronisasi $_SESSION['booking_selected_package']
    sprSyncSelectedPackageSession($requestId, null, $paymentMethod, $packageId);

    $defaultImage = stripos($resolvedCategory . ' ' . $resolvedClassName, 'yoga') !== false
        ? '../assets/images/class-yoga.jpg'
        : '../assets/images/class-pilates.jpg';

    $summarySessionData = [
        'request_id'      => $requestId,
        'booking_code'    => $requestCode,
        'class_name'      => $resolvedClassName,
        'category'        => $resolvedCategory,
        'class_type'      => $resolvedClassType,
        'image'           => $defaultImage,
        'date_readable'   => $startDt->format('l, j F Y'),
        'time_readable'   => $startDt->format('H.i') . ' - ' . $endDt->format('H.i') . ' WIB',
        'coach'           => $coachText,
        'level'           => $resolvedLevel,
        'payment_method'  => $paymentMethod,
        'user_package_id' => $savedPkgOrNull,
        'package_id'      => $savedPkgOrNull,
        'people_text'     => $qty . ($qty === 1 ? ' Person' : ' People'),
        'participants'    => implode(', ', array_map(static fn(array $a): string => $a['name'], $attendees)),
        'lead_phone'      => $attendees[0]['phone'] ?? '-',
    ];

    $_SESSION['rp_last_submitted']    = $summarySessionData;
    $_SESSION['last_private_request'] = $summarySessionData;

    sendJsonResponse(200, [
        'success'         => true,
        'request_id'      => $requestId,
        'booking_code'    => $requestCode,
        'class_type'      => $resolvedClassType,
        'level'           => $resolvedLevel,
        'payment_method'  => $paymentMethod,
        'user_package_id' => $savedPkgOrNull,
        'package_id'      => $savedPkgOrNull,
    ]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('submit-private-request error: ' . $e->getMessage());
    sendJsonResponse(500, [
        'success' => false,
        'message' => 'Failed to save private request: ' . $e->getMessage(),
    ]);
}
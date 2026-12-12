<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once dirname(__DIR__, 2) . '/login-regist/connection.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'success' => false, 'message' => 'Method not allowed']);
    exit;
}

if (
    !isset($_SESSION['user_id'])
    || strtolower(trim((string) ($_SESSION['role'] ?? ''))) !== 'admin'
) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'success' => false, 'message' => 'Forbidden. Admin access required.']);
    exit;
}

$csrfSession = (string) ($_SESSION['csrf_token'] ?? '');
$csrfHeader  = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
$rawBody     = file_get_contents('php://input');
$decoded     = json_decode($rawBody ?: '[]', true);
$input       = is_array($decoded) && !empty($decoded) ? $decoded : $_POST;
$csrfInput   = (string) ($input['csrf_token'] ?? '');

if ($csrfSession !== '' && !hash_equals($csrfSession, $csrfHeader ?: $csrfInput)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'success' => false, 'message' => 'Invalid CSRF token']);
    exit;
}

$idRaw     = trim((string) ($input['id'] ?? $input['booking_id'] ?? ''));
$bookingId = (int) preg_replace('/\D+/', '', $idRaw);
$attended  = filter_var($input['is_attended'] ?? $input['attended'] ?? false, FILTER_VALIDATE_BOOLEAN);

if ($bookingId <= 0) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'success' => false, 'message' => 'Invalid booking ID']);
    exit;
}

if (!isset($pdo) || !($pdo instanceof PDO)) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'success' => false, 'message' => 'Database connection unavailable']);
    exit;
}

try {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $pdo->exec('set search_path to sooma_wellness, public');

    $schedStmt = $pdo->prepare("
        select b.booking_id,
               b.booking_status,
               to_char(coalesce(cs_resched.schedule_date, cs.schedule_date), 'YYYY-MM-DD') as schedule_date,
               to_char(coalesce(cs_resched.start_time, cs.start_time), 'HH24:MI') as start_time
          from sooma_wellness.bookings b
          join sooma_wellness.class_schedules cs on cs.schedule_id = b.schedule_id
          left join sooma_wellness.class_schedules cs_resched on cs_resched.schedule_id = b.reschedule_schedule_id
         where b.booking_id = :booking_id
         limit 1
    ");
    $schedStmt->execute([':booking_id' => $bookingId]);
    $schedRow = $schedStmt->fetch(PDO::FETCH_ASSOC);

    if (!$schedRow) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'success' => false, 'message' => 'Booking not found']);
        exit;
    }

    $tzWib   = new DateTimeZone('Asia/Jakarta');
    $nowTs   = (new DateTimeImmutable('now', $tzWib))->getTimestamp();
    $startDt = DateTimeImmutable::createFromFormat(
        'Y-m-d H:i',
        $schedRow['schedule_date'] . ' ' . $schedRow['start_time'],
        $tzWib
    );

    if ($startDt) {
        $startTs      = $startDt->getTimestamp();
        $windowOpenTs = $startTs - 3600; 
        $windowCloseTs = $startTs + 1800; 

        if ($nowTs < $windowOpenTs || $nowTs > $windowCloseTs) {
            http_response_code(403);
            echo json_encode([
                'ok'      => false,
                'success' => false,
                'message' => 'Check-in hanya dapat dilakukan mulai 1 jam sebelum kelas dimulai hingga 30 menit setelah kelas dimulai.',
            ]);
            exit;
        }
    }

    $sql = $attended
        ? "update sooma_wellness.bookings
              set is_attended = true,
                  checked_in_at = coalesce(checked_in_at, clock_timestamp())
            where booking_id = :booking_id
            returning booking_id, is_attended, checked_in_at"
        : "update sooma_wellness.bookings
              set is_attended = false,
                  checked_in_at = null
            where booking_id = :booking_id
            returning booking_id, is_attended, checked_in_at";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([':booking_id' => $bookingId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    $isNowAttended = in_array($row['is_attended'], [true, 't', 'true', 1, '1'], true);

    echo json_encode([
        'ok'            => true,
        'success'       => true,
        'id'            => (string) $row['booking_id'],
        'booking_id'    => (int) $row['booking_id'],
        'is_attended'   => $isNowAttended,
        'checked_in_at' => $row['checked_in_at'],
    ]);
} catch (Throwable $e) {
    error_log('[update-attendance] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'success' => false, 'message' => 'Database error while updating attendance']);
}
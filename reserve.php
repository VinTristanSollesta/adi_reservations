<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}

startAppSession();
$user = currentUser();
if ($user === null) {
    header('Location: auth/google.php');
    exit;
}
if (!validCsrfToken($_POST['csrf_token'] ?? null)) {
    http_response_code(400);
    exit('Invalid reservation request.');
}

if (!isBookingWindowOpen()) {
    header('Location: index.php?error=' . rawurlencode(
        'Bookings can only be submitted from 7:00 AM to 5:00 PM PHT.'
    ));
    exit;
}

$departmentInput = $_POST['department'] ?? '';
$startDateInput = $_POST['start_date'] ?? '';
$endDateInput = $_POST['end_date'] ?? '';
$startInput = $_POST['start_time'] ?? '';
$endInput = $_POST['end_time'] ?? '';
$projectorId = filter_var($_POST['projector_id'] ?? null, FILTER_VALIDATE_INT);
$department = is_string($departmentInput) ? trim($departmentInput) : '';
$startDate = is_string($startDateInput) ? $startDateInput : '';
$endDate = is_string($endDateInput) ? $endDateInput : '';
$start = is_string($startInput) ? $startInput : '';
$end = is_string($endInput) ? $endInput : '';

$error = null;
if (mb_strlen($department) < 1 || mb_strlen($department) > 120) {
    $error = 'Enter a department or organization name (up to 120 characters).';
} elseif (!validReservationRange($startDate, $endDate, $start, $end)) {
    $error = 'Choose a valid date range at least one day ahead and a valid daily time range.';
} elseif ($projectorId === false || $projectorId < 1) {
    $error = 'Choose a projector from the available inventory.';
}

if ($error !== null) {
    header('Location: index.php?error=' . rawurlencode($error));
    exit;
}

try {
    $pdo = db();
    $pdo->beginTransaction();
    $availableProjectors = availableProjectorOptions(
        $pdo,
        $startDate,
        $endDate,
        $start,
        $end,
        true
    );
    $selectedProjector = array_filter(
        $availableProjectors,
        static fn(array $projector): bool => (int) $projector['id'] === $projectorId
    );

    if ($selectedProjector === []) {
        $pdo->rollBack();
        header('Location: index.php?error=' . rawurlencode(
            'That projector is not available for the selected dates and times. Choose another projector or time.'
        ));
        exit;
    }

    $insert = $pdo->prepare(
        'INSERT INTO reservations
            (user_id, borrower_name, department, reservation_date, reservation_end_date,
             start_time, end_time, quantity, projector_id)
         VALUES (:user_id, :name, :department, :start_date, :end_date,
                 :start_time, :end_time, 1, :projector_id)'
    );
    $insert->execute([
        'user_id' => $user['id'],
        'name' => $user['full_name'],
        'department' => $department,
        'start_date' => $startDate,
        'end_date' => $endDate,
        'start_time' => $start,
        'end_time' => $end,
        'projector_id' => $projectorId,
    ]);
    $pdo->commit();
    header('Location: index.php?success=1');
    exit;
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($exception->getMessage());
    http_response_code(500);
    echo 'Unable to save the reservation. Please try again later.';
}

<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

function redirectReservationAction(string $message, bool $isError = false): never
{
    $key = $isError ? 'error' : 'reservation';
    header('Location: index.php?' . $key . '=' . rawurlencode($message));
    exit;
}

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

$actionInput = $_POST['action'] ?? '';
$action = is_string($actionInput) ? $actionInput : '';
$id = filter_var($_POST['reservation_id'] ?? null, FILTER_VALIDATE_INT);
if ($id === false || $id < 1 || !in_array($action, ['edit', 'cancel'], true)) {
    redirectReservationAction('Choose a valid reservation action.', true);
}

if ($action === 'edit' && !isBookingWindowOpen()) {
    redirectReservationAction('Reservations can only be edited from 7:00 AM to 5:00 PM PHT.', true);
}

$department = '';
$startDate = '';
$endDate = '';
$start = '';
$end = '';
$projectorId = false;
if ($action === 'edit') {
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

    if ($department === '' || mb_strlen($department) > 120) {
        redirectReservationAction('Enter a department or organization name (up to 120 characters).', true);
    }
    if (!validReservationRange($startDate, $endDate, $start, $end)) {
        redirectReservationAction('Choose a valid date range at least one day ahead and a valid daily time range.', true);
    }
    if ($projectorId === false || $projectorId < 1) {
        redirectReservationAction('Choose a projector from the available inventory.', true);
    }
}

try {
    $pdo = db();
    $isAdmin = currentUserIsAdmin();
    $pdo->beginTransaction();
    $find = $pdo->prepare(
        'SELECT user_id, status, reservation_date FROM reservations WHERE id = :id FOR UPDATE'
    );
    $find->execute(['id' => $id]);
    $reservation = $find->fetch();
    if (!$reservation) {
        $pdo->rollBack();
        redirectReservationAction('That reservation could not be found.', true);
    }
    if ((int) $reservation['user_id'] !== (int) $user['id'] && !$isAdmin) {
        $pdo->rollBack();
        http_response_code(403);
        exit('You do not have permission to change this reservation.');
    }
    if ($reservation['status'] !== 'confirmed') {
        $pdo->rollBack();
        redirectReservationAction('Only confirmed reservations can be changed.', true);
    }
    if ($reservation['reservation_date'] < (new DateTimeImmutable('today'))->format('Y-m-d')) {
        $pdo->rollBack();
        redirectReservationAction('Past reservations can no longer be changed.', true);
    }

    if ($action === 'cancel') {
        $cancel = $pdo->prepare(
            "UPDATE reservations SET status = 'cancelled' WHERE id = :id"
        );
        $cancel->execute(['id' => $id]);
        $pdo->commit();
        redirectReservationAction('Reservation cancelled.');
    }

    $availableProjectors = availableProjectorOptions(
        $pdo,
        $startDate,
        $endDate,
        $start,
        $end,
        true,
        $id
    );
    $selectedProjector = array_filter(
        $availableProjectors,
        static fn(array $projector): bool => (int) $projector['id'] === $projectorId
    );
    if ($selectedProjector === []) {
        $pdo->rollBack();
        redirectReservationAction(
            'That projector is not available for the selected dates and times. Choose another projector or time.',
            true
        );
    }

    $update = $pdo->prepare(
        'UPDATE reservations
         SET department = :department,
             reservation_date = :start_date,
             reservation_end_date = :end_date,
             start_time = :start_time,
             end_time = :end_time,
             quantity = 1,
             projector_id = :projector_id
         WHERE id = :id'
    );
    $update->execute([
        'department' => $department,
        'start_date' => $startDate,
        'end_date' => $endDate,
        'start_time' => $start,
        'end_time' => $end,
        'projector_id' => $projectorId,
        'id' => $id,
    ]);
    $pdo->commit();
    redirectReservationAction('Reservation updated.');
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($exception->getMessage());
    http_response_code(500);
    echo 'Unable to update the reservation. Please try again later.';
}

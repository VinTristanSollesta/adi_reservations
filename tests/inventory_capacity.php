<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';

$today = (new DateTimeImmutable('today'))->format('Y-m-d');
$tomorrow = (new DateTimeImmutable('tomorrow'))->format('Y-m-d');
$rangeEnd = (new DateTimeImmutable($tomorrow))->modify('+3 days')->format('Y-m-d');
if (minimumReservationDate() !== $tomorrow
    || validReservationWindow($today, '07:00', '08:00')
    || !validReservationWindow($tomorrow, '07:00', '08:00')
    || !validReservationRange($tomorrow, $rangeEnd, '07:00', '08:00')
    || validReservationRange($rangeEnd, $tomorrow, '07:00', '08:00')) {
    throw new RuntimeException('Reservation date notice is not one calendar day.');
}

$pdo = db();
$pdo->beginTransaction();
try {
    $before = (int) $pdo->query("SELECT COUNT(*) FROM projectors WHERE status = 'available'")->fetchColumn();
    $label = '__availability_test_' . bin2hex(random_bytes(8));
    $insert = $pdo->prepare('INSERT INTO projectors (label, status) VALUES (:label, :status)');
    $insert->execute(['label' => $label, 'status' => 'on_repair']);
    $date = minimumReservationDate();
    $repairCapacity = availableProjectors($pdo, $date, '07:00', '08:00');
    $update = $pdo->prepare('UPDATE projectors SET status = :status WHERE label = :label');
    $update->execute(['status' => 'unavailable', 'label' => $label]);
    $unavailableCapacity = availableProjectors($pdo, $date, '07:00', '08:00');
    $update->execute(['status' => 'available', 'label' => $label]);
    $availableCapacity = availableProjectors($pdo, $date, '07:00', '08:00');

    if ($repairCapacity !== $before || $unavailableCapacity !== $before
        || $availableCapacity !== $before + 1) {
        throw new RuntimeException('Inventory status did not change bookable projector capacity.');
    }

    $reservationDate = (new DateTimeImmutable('today'))->modify('+5 years')->format('Y-m-d');
    $baseline = availableProjectors($pdo, $reservationDate, '07:00', '08:00');
    $reservation = $pdo->prepare(
        'INSERT INTO reservations
            (borrower_name, department, reservation_date, reservation_end_date,
             start_time, end_time, quantity, status)
         VALUES (:name, :department, :date, :end_date, :start_time, :end_time, :quantity, :status)'
    );
    $reservation->execute([
        'name' => 'Capacity test',
        'department' => 'Automated test',
        'date' => $reservationDate,
        'end_date' => $reservationDate,
        'start_time' => '07:00',
        'end_time' => '08:00',
        'quantity' => 1,
        'status' => 'confirmed',
    ]);
    $reservationId = (int) $pdo->lastInsertId();
    $confirmedCapacity = availableProjectors($pdo, $reservationDate, '07:00', '08:00');
    $editCapacity = availableProjectors($pdo, $reservationDate, '07:00', '08:00', false, $reservationId);

    $cancel = $pdo->prepare("UPDATE reservations SET status = 'cancelled' WHERE id = :id");
    $cancel->execute(['id' => $reservationId]);
    $cancelledCapacity = availableProjectors($pdo, $reservationDate, '07:00', '08:00');

    if ($confirmedCapacity !== max(0, $baseline - 1)
        || $editCapacity !== $baseline
        || $cancelledCapacity !== $baseline) {
        throw new RuntimeException('Reservation status did not update bookable projector capacity.');
    }

    $rangeStart = (new DateTimeImmutable('today'))->modify('+6 years')->format('Y-m-d');
    $rangeEndDate = (new DateTimeImmutable($rangeStart))->modify('+2 days')->format('Y-m-d');
    $rangeBookingDate = (new DateTimeImmutable($rangeStart))->modify('+1 day')->format('Y-m-d');
    $rangeProjectorLabel = '__range_test_' . bin2hex(random_bytes(8));
    $pdo->prepare(
        'INSERT INTO projectors (label, status) VALUES (:label, :status)'
    )->execute(['label' => $rangeProjectorLabel, 'status' => 'available']);
    $rangeProjectorId = (int) $pdo->lastInsertId();
    $availableBeforeRangeBooking = availableProjectorOptions(
        $pdo,
        $rangeStart,
        $rangeEndDate,
        '07:00',
        '08:00'
    );
    if (!in_array($rangeProjectorId, array_map(
        static fn(array $projector): int => (int) $projector['id'],
        $availableBeforeRangeBooking
    ), true)) {
        throw new RuntimeException('Available projector was omitted for an open date range.');
    }

    $rangeReservation = $pdo->prepare(
        'INSERT INTO reservations
            (borrower_name, department, reservation_date, reservation_end_date,
             start_time, end_time, quantity, projector_id, status)
         VALUES (:name, :department, :date, :end_date, :start_time, :end_time, 1, :projector_id, :status)'
    );
    $rangeReservation->execute([
        'name' => 'Range capacity test',
        'department' => 'Automated test',
        'date' => $rangeBookingDate,
        'end_date' => $rangeBookingDate,
        'start_time' => '07:00',
        'end_time' => '08:00',
        'projector_id' => $rangeProjectorId,
        'status' => 'confirmed',
    ]);
    $rangeReservationId = (int) $pdo->lastInsertId();
    $blockedAcrossRange = availableProjectorOptions(
        $pdo,
        $rangeStart,
        $rangeEndDate,
        '07:00',
        '08:00'
    );
    $freeOutsideTime = availableProjectorOptions(
        $pdo,
        $rangeStart,
        $rangeEndDate,
        '08:00',
        '09:00'
    );
    $freeWhenEditing = availableProjectorOptions(
        $pdo,
        $rangeStart,
        $rangeEndDate,
        '07:00',
        '08:00',
        false,
        $rangeReservationId
    );
    $containsRangeProjector = static fn(array $items): bool => in_array(
        $rangeProjectorId,
        array_map(static fn(array $projector): int => (int) $projector['id'], $items),
        true
    );
    if ($containsRangeProjector($blockedAcrossRange)
        || !$containsRangeProjector($freeOutsideTime)
        || !$containsRangeProjector($freeWhenEditing)) {
        throw new RuntimeException('Date-range projector availability did not account for overlaps.');
    }

    $assetLabel = '__inventory_crud_' . bin2hex(random_bytes(8));
    $insert->closeCursor();
    $pdo->prepare(
        'INSERT INTO projectors (label, status) VALUES (:label, :status)'
    )->execute(['label' => $assetLabel, 'status' => 'available']);
    $renamedLabel = $assetLabel . '_edited';
    $pdo->prepare(
        'UPDATE projectors SET label = :label, status = :status WHERE label = :original_label'
    )->execute([
        'label' => $renamedLabel,
        'status' => 'unavailable',
        'original_label' => $assetLabel,
    ]);
    $assetQuery = $pdo->prepare('SELECT status FROM projectors WHERE label = :label');
    $assetQuery->execute(['label' => $renamedLabel]);
    if ($assetQuery->fetchColumn() !== 'unavailable') {
        throw new RuntimeException('Projector asset edit did not persist.');
    }

    $pdo->prepare('DELETE FROM projectors WHERE label = :label')->execute(['label' => $renamedLabel]);
    $assetQuery->execute(['label' => $renamedLabel]);
    if ($assetQuery->fetchColumn() !== false) {
        throw new RuntimeException('Projector asset delete did not persist.');
    }

    echo "Reservation date-range, projector availability, edit/cancel, and inventory CRUD checks passed.\n";
} finally {
    $pdo->rollBack();
}

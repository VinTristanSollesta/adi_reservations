<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';

$month = $_GET['month'] ?? '';
if (!is_string($month) || preg_match('/^\d{4}-\d{2}$/', $month) !== 1) {
    jsonResponse(['message' => 'Choose a valid calendar month.'], 422);
}

$monthStart = DateTimeImmutable::createFromFormat('!Y-m-d', $month . '-01');
if (!$monthStart || $monthStart->format('Y-m') !== $month) {
    jsonResponse(['message' => 'Choose a valid calendar month.'], 422);
}

try {
    $query = db()->prepare(
        'SELECT r.reservation_date, r.reservation_end_date, r.start_time, r.end_time,
                r.quantity, p.label AS projector_label
         FROM reservations AS r
         LEFT JOIN projectors AS p ON p.id = r.projector_id
         WHERE r.status = \'confirmed\'
           AND r.reservation_date < :month_end
           AND r.reservation_end_date >= :month_start
         ORDER BY r.reservation_date, r.start_time'
    );
    $query->execute([
        'month_start' => $monthStart->format('Y-m-d'),
        'month_end' => $monthStart->modify('first day of next month')->format('Y-m-d'),
    ]);

    $days = [];
    $lastMonthDay = $monthStart->modify('last day of this month')->format('Y-m-d');
    foreach ($query->fetchAll() as $row) {
        $day = max($monthStart->format('Y-m-d'), $row['reservation_date']);
        $lastDay = min($lastMonthDay, $row['reservation_end_date']);
        for ($currentDay = new DateTimeImmutable($day);
             $currentDay->format('Y-m-d') <= $lastDay;
             $currentDay = $currentDay->modify('+1 day')) {
            $days[$currentDay->format('Y-m-d')][] = [
                'start' => substr((string) $row['start_time'], 0, 5),
                'end' => substr((string) $row['end_time'], 0, 5),
                'quantity' => (int) $row['quantity'],
                'projector' => $row['projector_label'],
            ];
        }
    }

    jsonResponse(['days' => $days]);
} catch (Throwable $exception) {
    error_log($exception->getMessage());
    jsonResponse(['message' => 'Unable to load the reservation calendar right now.'], 500);
}

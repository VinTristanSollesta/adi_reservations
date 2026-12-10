<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';

$startDate = $_GET['start_date'] ?? '';
$endDate = $_GET['end_date'] ?? '';
$start = $_GET['start'] ?? '07:00';
$end = $_GET['end'] ?? '08:00';

if (!is_string($startDate) || !is_string($endDate) || !is_string($start) || !is_string($end)
    || !validReservationRange($startDate, $endDate, $start, $end)) {
    jsonResponse(['projectors' => [], 'message' => 'Choose a valid date range at least one day ahead and a valid daily time range.'], 422);
}

try {
    $projectors = availableProjectorOptions(db(), $startDate, $endDate, $start, $end);
    jsonResponse(['projectors' => $projectors]);
} catch (Throwable $exception) {
    error_log($exception->getMessage());
    jsonResponse(['message' => 'Unable to check projector availability right now.'], 500);
}

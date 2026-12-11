<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Manila');

function loadEnvironmentFile(): void
{
    $path = __DIR__ . DIRECTORY_SEPARATOR . '.env';
    if (!is_file($path)) {
        return;
    }

    $lines = file($path, FILE_IGNORE_NEW_LINES);
    if ($lines === false) {
        throw new RuntimeException('Unable to read the application .env file.');
    }

    foreach ($lines as $index => $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') {
            continue;
        }

        $separator = strpos($line, '=');
        if ($separator === false) {
            throw new RuntimeException('Invalid .env entry on line ' . ($index + 1) . '.');
        }

        $name = trim(substr($line, 0, $separator));
        $value = trim(substr($line, $separator + 1));
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name) !== 1) {
            throw new RuntimeException('Invalid .env variable name on line ' . ($index + 1) . '.');
        }

        if ($value !== '' && ($value[0] === '"' || $value[0] === "'")) {
            $quote = $value[0];
            if (substr($value, -1) !== $quote) {
                throw new RuntimeException('Unclosed quote in .env entry on line ' . ($index + 1) . '.');
            }
            $value = substr($value, 1, -1);
        }

        if (getenv($name) !== false) {
            continue;
        }

        putenv($name . '=' . $value);
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }
}

loadEnvironmentFile();

function startAppSession(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    session_name('adi_reservation_session');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $host = getenv('DB_HOST') ?: '127.0.0.1';
    $name = getenv('DB_DATABASE') ?: 'adi_reservation';
    $user = getenv('DB_USERNAME') ?: 'root';
    $password = getenv('DB_PASSWORD') ?: '';

    $pdo = new PDO(
        "mysql:host={$host};dbname={$name};charset=utf8mb4",
        $user,
        $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );

    return $pdo;
}

function jsonResponse(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_THROW_ON_ERROR);
    exit;
}

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function currentUser(): ?array
{
    startAppSession();
    $user = $_SESSION['user'] ?? null;
    return is_array($user) ? $user : null;
}

function csrfToken(): string
{
    startAppSession();
    if (!isset($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function validCsrfToken(mixed $token): bool
{
    return is_string($token)
        && isset($_SESSION['csrf_token'])
        && is_string($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $token);
}

function adminEmails(): array
{
    $emails = explode(',', getenv('RESERVATION_ADMIN_EMAILS') ?: '');
    return array_values(array_filter(array_map(
        static fn(string $email): string => strtolower(trim($email)),
        $emails
    )));
}

function googleWorkspaceClaimsAreValid(array $claims, string $clientId, string $expectedNonce): bool
{
    $expiry = filter_var($claims['exp'] ?? null, FILTER_VALIDATE_INT);
    $issuedAt = filter_var($claims['iat'] ?? null, FILTER_VALIDATE_INT);
    $email = strtolower((string) ($claims['email'] ?? ''));
    $emailDomain = substr(strrchr($email, '@') ?: '', 1);
    $emailVerified = ($claims['email_verified'] ?? null) === true
        || ($claims['email_verified'] ?? null) === 'true';
    $issuer = $claims['iss'] ?? '';
    $nonce = $claims['nonce'] ?? null;

    return ($claims['aud'] ?? '') === $clientId
        && $expiry !== false && $expiry > time()
        && $issuedAt !== false && $issuedAt <= time() + 60
        && $emailVerified
        && in_array($issuer, ['https://accounts.google.com', 'accounts.google.com'], true)
        && ($claims['hd'] ?? '') === 'adi.edu.ph'
        && $emailDomain === 'adi.edu.ph'
        && isset($claims['sub'], $claims['name'])
        && is_string($claims['sub']) && $claims['sub'] !== ''
        && is_string($claims['name']) && trim($claims['name']) !== ''
        && is_string($nonce)
        && hash_equals($expectedNonce, $nonce);
}

function currentUserIsAdmin(): bool
{
    $user = currentUser();
    if ($user === null) {
        return false;
    }

    $query = db()->prepare('SELECT role FROM users WHERE id = :id');
    $query->execute(['id' => $user['id']]);
    return $query->fetchColumn() === 'admin';
}

function minimumReservationDate(): string
{
    return (new DateTimeImmutable('today'))->modify('+1 day')->format('Y-m-d');
}

function isBookingWindowOpen(?DateTimeImmutable $now = null): bool
{
    $currentTime = ($now ?? new DateTimeImmutable('now'))->format('H:i');
    return $currentTime >= '07:00' && $currentTime < '17:00';
}

function validReservationWindow(string $date, string $start, string $end): bool
{
    return validReservationRange($date, $date, $start, $end);
}

function validReservationRange(string $startDate, string $endDate, string $start, string $end): bool
{
    $parsedStart = DateTimeImmutable::createFromFormat('!Y-m-d', $startDate);
    $parsedEnd = DateTimeImmutable::createFromFormat('!Y-m-d', $endDate);
    $datesAreValid = $parsedStart !== false
        && $parsedStart->format('Y-m-d') === $startDate
        && $parsedEnd !== false
        && $parsedEnd->format('Y-m-d') === $endDate;

    return $datesAreValid
        && $startDate >= minimumReservationDate()
        && $endDate >= $startDate
        && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $start) === 1
        && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $end) === 1
        && $end > $start;
}

function maximumConcurrentQuantity(array $reservations, string $windowStart, string $windowEnd): int
{
    $events = [];
    foreach ($reservations as $reservation) {
        $start = max(substr((string) $reservation['start_time'], 0, 5), $windowStart);
        $end = min(substr((string) $reservation['end_time'], 0, 5), $windowEnd);
        if ($start >= $end) {
            continue;
        }

        $quantity = (int) $reservation['quantity'];
        $events[] = ['time' => $start, 'delta' => $quantity];
        $events[] = ['time' => $end, 'delta' => -$quantity];
    }

    usort($events, static function (array $first, array $second): int {
        $timeOrder = strcmp($first['time'], $second['time']);
        return $timeOrder !== 0 ? $timeOrder : $first['delta'] <=> $second['delta'];
    });

    $inUse = 0;
    $maximum = 0;
    foreach ($events as $event) {
        $inUse += $event['delta'];
        $maximum = max($maximum, $inUse);
    }

    return $maximum;
}

function maximumConcurrentQuantityForRange(
    array $reservations,
    string $rangeStart,
    string $rangeEnd,
    string $windowStart,
    string $windowEnd
): int {
    $dateEvents = [];
    foreach ($reservations as $index => $reservation) {
        $startDate = max($rangeStart, (string) $reservation['reservation_date']);
        $endDate = min($rangeEnd, (string) $reservation['reservation_end_date']);
        if ($startDate > $endDate) {
            continue;
        }

        $key = isset($reservation['id']) ? (string) $reservation['id'] : (string) $index;
        $dateEvents[$startDate]['add'][$key] = $reservation;
        $afterEnd = (new DateTimeImmutable($endDate))->modify('+1 day')->format('Y-m-d');
        $dateEvents[$afterEnd]['remove'][] = $key;
    }

    ksort($dateEvents, SORT_STRING);
    $active = [];
    $maximum = 0;
    foreach ($dateEvents as $date => $events) {
        foreach ($events['remove'] ?? [] as $key) {
            unset($active[$key]);
        }
        foreach ($events['add'] ?? [] as $key => $reservation) {
            $active[$key] = $reservation;
        }
        if ($date <= $rangeEnd) {
            $maximum = max(
                $maximum,
                maximumConcurrentQuantity(array_values($active), $windowStart, $windowEnd)
            );
        }
    }

    return $maximum;
}

function availableProjectorOptions(
    PDO $pdo,
    string $startDate,
    string $endDate,
    string $start,
    string $end,
    bool $lockInventory = false,
    ?int $excludeReservationId = null
): array {
    $inventorySql = "SELECT id, label FROM projectors WHERE status = 'available' ORDER BY label, id";
    if ($lockInventory) {
        $inventorySql .= ' FOR UPDATE';
    }
    $inventoryQuery = $pdo->query($inventorySql);
    $projectors = $inventoryQuery->fetchAll();
    $totalAvailable = count($projectors);
    if ($totalAvailable === 0) {
        return [];
    }

    $reservationSql =
        'SELECT id, reservation_date, reservation_end_date, start_time, end_time, quantity, projector_id
         FROM reservations
         WHERE reservation_date <= :end_date
           AND reservation_end_date >= :start_date
           AND start_time < :end_time
           AND end_time > :start_time
           AND status = \'confirmed\'';
    if ($excludeReservationId !== null) {
        $reservationSql .= ' AND id <> :exclude_id';
    }
    $reservedQuery = $pdo->prepare($reservationSql);
    $parameters = [
        'start_date' => $startDate,
        'end_date' => $endDate,
        'start_time' => $start,
        'end_time' => $end,
    ];
    if ($excludeReservationId !== null) {
        $parameters['exclude_id'] = $excludeReservationId;
    }
    $reservedQuery->execute($parameters);
    $reservations = $reservedQuery->fetchAll();

    if (maximumConcurrentQuantityForRange($reservations, $startDate, $endDate, $start, $end) >= $totalAvailable) {
        return [];
    }

    $reservedProjectors = [];
    foreach ($reservations as $reservation) {
        if ($reservation['projector_id'] !== null) {
            $reservedProjectors[(int) $reservation['projector_id']] = true;
        }
    }

    return array_values(array_filter(
        $projectors,
        static fn(array $projector): bool => !isset($reservedProjectors[(int) $projector['id']])
    ));
}

function availableProjectors(
    PDO $pdo,
    string $date,
    string $start,
    string $end,
    bool $lockInventory = false,
    ?int $excludeReservationId = null
): int
{
    $inventorySql = "SELECT id FROM projectors WHERE status = 'available'";
    if ($lockInventory) {
        $inventorySql .= ' FOR UPDATE';
    }
    $inventoryQuery = $pdo->query($inventorySql);
    $totalAvailable = count($inventoryQuery->fetchAll());

    $reservationSql =
        'SELECT id, reservation_date, reservation_end_date, start_time, end_time, quantity
         FROM reservations
         WHERE reservation_date <= :date_end
           AND reservation_end_date >= :date_start
           AND start_time < :end_time
           AND end_time > :start_time
           AND status = \'confirmed\'';
    if ($excludeReservationId !== null) {
        $reservationSql .= ' AND id <> :exclude_id';
    }

    $reservedQuery = $pdo->prepare($reservationSql);
    $parameters = [
        'date_start' => $date,
        'date_end' => $date,
        'start_time' => $start,
        'end_time' => $end,
    ];
    if ($excludeReservationId !== null) {
        $parameters['exclude_id'] = $excludeReservationId;
    }
    $reservedQuery->execute($parameters);

    $maximumInUse = maximumConcurrentQuantity($reservedQuery->fetchAll(), $start, $end);
    return max(0, $totalAvailable - $maximumInUse);
}

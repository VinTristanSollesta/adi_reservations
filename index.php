<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
startAppSession();

$inventory = [
    'available' => 0,
    'unavailable' => 0,
    'on_repair' => 0,
];
$loadError = null;
$currentUser = currentUser();
$isAdmin = false;
$myReservations = [];
$projectorInventory = [];
try {
    $inventoryQuery = db()->query('SELECT status, COUNT(*) AS quantity FROM projectors GROUP BY status');
    foreach ($inventoryQuery->fetchAll() as $row) {
        $inventory[$row['status']] = (int) $row['quantity'];
    }
    $projectorInventory = db()->query(
        'SELECT id, label, status FROM projectors ORDER BY label, id'
    )->fetchAll();
    if ($currentUser !== null) {
        $isAdmin = currentUserIsAdmin();
        $reservationsQuery = db()->prepare(
            'SELECT r.id, r.department, r.reservation_date, r.reservation_end_date,
                    r.start_time, r.end_time, r.quantity, r.projector_id, r.status,
                    p.label AS projector_label
             FROM reservations AS r
             LEFT JOIN projectors AS p ON p.id = r.projector_id
             WHERE r.user_id = :user_id
             ORDER BY CASE WHEN r.reservation_end_date >= CURDATE() AND r.status = \'confirmed\'
                           THEN 0 ELSE 1 END,
                      r.reservation_date, r.start_time
             LIMIT 50'
        );
        $reservationsQuery->execute(['user_id' => $currentUser['id']]);
        $myReservations = $reservationsQuery->fetchAll();
    }
} catch (Throwable $exception) {
    error_log($exception->getMessage());
    $loadError = 'The reservation database is not ready. Apply all migrations, then refresh this page.';
}
$csrf = csrfToken();
$today = (new DateTimeImmutable('today'))->format('Y-m-d');
$minDate = minimumReservationDate();
$bookingOpen = isBookingWindowOpen();
$displayMonth = (new DateTimeImmutable('first day of this month'))->format('Y-m');
$errorInput = $_GET['error'] ?? '';
$error = is_string($errorInput) ? trim($errorInput) : '';
$reservationInput = $_GET['reservation'] ?? '';
$reservationNotice = is_string($reservationInput) ? trim($reservationInput) : '';
$success = ($_GET['success'] ?? '') === '1';
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#102b4e">
    <title>Projector Reservations | Ateneo de Iloilo</title>
    <link rel="stylesheet" href="assets/style.css">
</head>
<body>
<header class="topbar">
    <a class="brand" href="index.php" aria-label="Ateneo de Iloilo projector reservations home">
        <img class="brand-mark" src="assets/adi-seal.svg" alt="">
        <span><strong>Ateneo de Iloilo</strong><small>Projector reservations</small></span>
    </a>
    <div class="topbar-actions">
        <?php if ($currentUser !== null): ?>
            <span class="account-email"><?= h((string) $currentUser['email']) ?></span>
            <?php if ($isAdmin): ?><a class="header-link" href="admin/inventory.php">Manage inventory</a><?php endif; ?>
            <form action="auth/logout.php" method="post">
                <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                <button class="header-link header-button" type="submit">Sign out</button>
            </form>
        <?php else: ?>
            <a class="signin-link" href="auth/google.php">Sign in with Google</a>
        <?php endif; ?>
    </div>
</header>

<main class="page-shell">
    <section class="intro">
        <div>
            <p class="eyebrow">AV EQUIPMENT · ROOM SERVICES</p>
            <h1>Plan your next<br class="mobile-break"> presentation.</h1>
            <p class="intro-copy">Reserve projectors for your class, meeting, or campus event.</p>
        </div>
        <div class="intro-note"><span class="note-icon">i</span><span>Reservations are available<br>1 or more days in advance.</span></div>
    </section>

    <?php if ($loadError !== null): ?>
        <div class="notice notice-error" role="alert"><?= h($loadError) ?></div>
    <?php elseif ($error !== ''): ?>
        <div class="notice notice-error" role="alert"><?= h($error) ?></div>
    <?php elseif ($success): ?>
        <div class="notice notice-success" role="status">Your projector reservation is confirmed.</div>
    <?php elseif ($reservationNotice !== ''): ?>
        <div class="notice notice-success" role="status"><?= h($reservationNotice) ?></div>
    <?php endif; ?>

    <section class="inventory-status" aria-label="Projector status summary">
        <div class="status-card"><span class="status-label">Available</span><strong><?= $inventory['available'] ?></strong></div>
        <div class="status-card"><span class="status-label">Unavailable</span><strong><?= $inventory['unavailable'] ?></strong></div>
        <div class="status-card"><span class="status-label">On repair</span><strong><?= $inventory['on_repair'] ?></strong></div>
    </section>

    <div class="dashboard">
        <section class="panel booking-panel" aria-labelledby="booking-title">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">NEW REQUEST</p>
                    <h2 id="booking-title">Book a projector</h2>
                </div>
                <span class="step-badge">01</span>
            </div>

            <?php if ($currentUser === null): ?>
                <div class="signin-panel">
                    <p>Sign in with your Ateneo de Iloilo Google Workspace account to book a projector.</p>
                    <a class="primary-button signin-button" href="auth/google.php">Continue with Google <span aria-hidden="true">→</span></a>
                    <p class="signin-domain">Only verified <strong>@adi.edu.ph</strong> accounts can sign in.</p>
                </div>
            <?php else: ?>
            <div class="account-callout">Booking as <strong><?= h((string) $currentUser['full_name']) ?></strong></div>
            <form action="reserve.php" method="post" id="reservation-form">
                <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">

                <label class="field-label" for="department">Department or organization</label>
                <input id="department" name="department" type="text" maxlength="120" placeholder="e.g., Early Education Unit" required>

                <div class="field-row">
                    <div class="field">
                        <label class="field-label" for="start_date">From date</label>
                        <input id="start_date" name="start_date" type="date" min="<?= h($minDate) ?>" required>
                    </div>
                    <div class="field">
                        <label class="field-label" for="end_date">Through date</label>
                        <input id="end_date" name="end_date" type="date" min="<?= h($minDate) ?>" required>
                    </div>
                </div>

                <div class="field">
                    <label class="field-label" for="projector_id">Projector</label>
                    <select id="projector_id" name="projector_id" required disabled>
                        <option value="">Select Projector or Interactive TV</option>
                    </select>
                </div>

                <div class="field-row">
                    <div class="field">
                        <label class="field-label" for="start_time">From</label>
                        <input id="start_time" name="start_time" type="time" value="07:00" required>
                    </div>
                    <div class="field">
                        <label class="field-label" for="end_time">Until</label>
                        <input id="end_time" name="end_time" type="time" value="08:00" required>
                    </div>
                </div>
                <p class="field-hint">The selected projector is reserved for these dates, daily from pick-up until return time. Bookings can be submitted from 7:00 AM to 5:00 PM PHT.</p>
                <p class="availability-message" id="availability-message" aria-live="polite">Select a start and end date to check projector availability.</p>

                <?php if (!$bookingOpen): ?>
                    <p class="booking-closed" role="status">Booking submissions are closed. They open daily at 7:00 AM PHT.</p>
                <?php endif; ?>
                <button class="primary-button" type="submit" <?= $loadError !== null || !$bookingOpen ? 'disabled' : '' ?>>
                    Confirm reservation <span aria-hidden="true">→</span>
                </button>
            </form>
            <?php endif; ?>
        </section>

        <section class="panel calendar-panel" aria-labelledby="calendar-title">
            <div class="calendar-header">
                <div>
                    <p class="eyebrow">CAMPUS SCHEDULE</p>
                    <h2 id="calendar-title">Reservations</h2>
                </div>
                <div class="month-controls">
                    <button class="icon-button" id="previous-month" type="button" aria-label="Previous month">‹</button>
                    <span id="month-label" aria-live="polite"></span>
                    <button class="icon-button" id="next-month" type="button" aria-label="Next month">›</button>
                </div>
            </div>
            <div class="calendar-grid calendar-weekdays" aria-hidden="true">
                <span>MON</span><span>TUE</span><span>WED</span><span>THU</span><span>FRI</span><span>SAT</span><span>SUN</span>
            </div>
            <div class="calendar-grid" id="calendar-days" aria-live="polite"></div>
            <div class="calendar-legend"><span class="legend-dot"></span> Scheduled reservation <span class="legend-open"></span> Available to book</div>
            <div class="calendar-tip"><?= $currentUser !== null
                ? 'Select a start and end date at least one day ahead to reserve a projector.'
                : 'Sign in with your school account to start a reservation.' ?></div>
        </section>
    </div>

    <?php if ($currentUser !== null): ?>
        <section class="panel my-reservations" aria-labelledby="my-reservations-title">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">YOUR BOOKINGS</p>
                    <h2 id="my-reservations-title">My reservations</h2>
                </div>
            </div>
            <?php if ($myReservations === []): ?>
                <p class="inventory-empty">You do not have any reservations yet.</p>
            <?php else: ?>
                <div class="reservation-list">
                    <?php foreach ($myReservations as $reservation): ?>
                        <?php
                        $isUpcoming = $reservation['reservation_date'] >= $today;
                        $isConfirmed = $reservation['status'] === 'confirmed';
                        $canEdit = $isBookingWindowOpen() && $isUpcoming && $isConfirmed;
                        $reservationStartDate = new DateTimeImmutable($reservation['reservation_date']);
                        $reservationEndDate = new DateTimeImmutable($reservation['reservation_end_date']);
                        $reservationDateLabel = $reservationStartDate->format('D, M j, Y');
                        if ($reservation['reservation_end_date'] !== $reservation['reservation_date']) {
                            $reservationDateLabel .= ' – ' . $reservationEndDate->format('D, M j, Y');
                        }
                        ?>
                        <article class="reservation-card">
                            <div class="reservation-card-heading">
                                <div>
                                    <strong><?= h($reservation['department']) ?></strong>
                                    <span><?= h($reservationDateLabel) ?>
                                        · <?= h(substr((string) $reservation['start_time'], 0, 5)) ?>–<?= h(substr((string) $reservation['end_time'], 0, 5)) ?>
                                        · <?= h($reservation['projector_label'] ?? 'Projector assignment not recorded') ?></span>
                                </div>
                                <span class="reservation-state state-<?= h($reservation['status']) ?>"><?= $isConfirmed ? 'Confirmed' : 'Cancelled' ?></span>
                            </div>
                            <?php if ($isConfirmed && $isUpcoming): ?>
                                <form action="reservation_action.php" method="post" class="reservation-edit-form">
                                    <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                                    <input type="hidden" name="action" value="edit">
                                    <input type="hidden" name="reservation_id" value="<?= (int) $reservation['id'] ?>">
                                    <label>
                                        <span>Department / organization</span>
                                        <input name="department" type="text" maxlength="120" value="<?= h($reservation['department']) ?>" required>
                                    </label>
                                    <label>
                                        <span>From date</span>
                                        <input name="start_date" type="date" min="<?= h($minDate) ?>" value="<?= h($reservation['reservation_date']) ?>" required>
                                    </label>
                                    <label>
                                        <span>Through date</span>
                                        <input name="end_date" type="date" min="<?= h($minDate) ?>" value="<?= h($reservation['reservation_end_date']) ?>" required>
                                    </label>
                                    <label>
                                        <span>From</span>
                                        <input name="start_time" type="time" value="<?= h(substr((string) $reservation['start_time'], 0, 5)) ?>" required>
                                    </label>
                                    <label>
                                        <span>Until</span>
                                        <input name="end_time" type="time" value="<?= h(substr((string) $reservation['end_time'], 0, 5)) ?>" required>
                                    </label>
                                    <label>
                                        <span>Projector</span>
                                        <select name="projector_id" required>
                                            <option value="">Choose a projector</option>
                                            <?php foreach ($projectorInventory as $projector): ?>
                                                <?php if ($projector['status'] === 'available' || (int) $projector['id'] === (int) $reservation['projector_id']): ?>
                                                    <option value="<?= (int) $projector['id'] ?>" <?= (int) $projector['id'] === (int) $reservation['projector_id'] ? 'selected' : '' ?>>
                                                        <?= h($projector['label']) ?><?= $projector['status'] === 'available' ? '' : ' (' . h($statuses[$projector['status']]) . ')' ?>
                                                    </option>
                                                <?php endif; ?>
                                            <?php endforeach; ?>
                                        </select>
                                    </label>
                                    <button class="secondary-button" type="submit" <?= $canEdit ? '' : 'disabled' ?>>Save changes</button>
                                    <?php if (!$canEdit): ?>
                                        <p class="field-hint edit-hint">Edits are available 7:00 AM–5:00 PM PHT for reservations at least one day ahead.</p>
                                    <?php endif; ?>
                                </form>
                                <form action="reservation_action.php" method="post" class="cancel-form" onsubmit="return confirm('Cancel this reservation?');">
                                    <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                                    <input type="hidden" name="action" value="cancel">
                                    <input type="hidden" name="reservation_id" value="<?= (int) $reservation['id'] ?>">
                                    <button class="cancel-button" type="submit">Cancel reservation</button>
                                </form>
                            <?php endif; ?>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    <?php endif; ?>
    <footer>Need help? Contact the Ateneo de Iloilo AV or room services team.</footer>
</main>
<script>
window.reservationConfig = {
    today: <?= json_encode($today, JSON_THROW_ON_ERROR) ?>,
    minDate: <?= json_encode($minDate, JSON_THROW_ON_ERROR) ?>,
    month: <?= json_encode($displayMonth, JSON_THROW_ON_ERROR) ?>,
    bookingOpen: <?= json_encode($bookingOpen, JSON_THROW_ON_ERROR) ?>,
    isLoggedIn: <?= json_encode($currentUser !== null, JSON_THROW_ON_ERROR) ?>
};
</script>
<script src="assets/app.js" defer></script>
</body>
</html>

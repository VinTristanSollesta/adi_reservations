<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';
startAppSession();

if (currentUser() === null) {
    header('Location: ../auth/google.php');
    exit;
}
if (!currentUserIsAdmin()) {
    header('Location: ../index.php?error=' . rawurlencode('You do not have permission to manage projector inventory.'));
    exit;
}

$statuses = [
    'available' => 'Available',
    'unavailable' => 'Unavailable',
    'on_repair' => 'On repair',
];
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validCsrfToken($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        exit('Invalid inventory request.');
    }

    $action = $_POST['action'] ?? '';
    try {
        if ($action === 'add') {
            $labelInput = $_POST['label'] ?? '';
            $label = is_string($labelInput) ? trim($labelInput) : '';
            if ($label === '' || mb_strlen($label) > 120) {
                throw new InvalidArgumentException('Enter an asset label up to 120 characters.');
            }
            $insert = db()->prepare(
                'INSERT INTO projectors (label, status) VALUES (:label, :status)'
            );
            $insert->execute(['label' => $label, 'status' => 'available']);
        } elseif ($action === 'edit') {
            $id = filter_var($_POST['projector_id'] ?? null, FILTER_VALIDATE_INT);
            $labelInput = $_POST['label'] ?? '';
            $label = is_string($labelInput) ? trim($labelInput) : '';
            $status = $_POST['status'] ?? '';
            if ($id === false || $id < 1 || $label === '' || mb_strlen($label) > 120
                || !is_string($status) || !isset($statuses[$status])) {
                throw new InvalidArgumentException('Enter a valid asset label and choose a projector status.');
            }
            $update = db()->prepare(
                'UPDATE projectors SET label = :label, status = :status WHERE id = :id'
            );
            $update->execute(['label' => $label, 'status' => $status, 'id' => $id]);
            if ($update->rowCount() === 0) {
                $exists = db()->prepare('SELECT 1 FROM projectors WHERE id = :id');
                $exists->execute(['id' => $id]);
                if ($exists->fetchColumn() === false) {
                    throw new InvalidArgumentException('That projector could not be found.');
                }
            }
        } elseif ($action === 'delete') {
            $id = filter_var($_POST['projector_id'] ?? null, FILTER_VALIDATE_INT);
            if ($id === false || $id < 1) {
                throw new InvalidArgumentException('Choose a valid projector to delete.');
            }
            $delete = db()->prepare('DELETE FROM projectors WHERE id = :id');
            $delete->execute(['id' => $id]);
            if ($delete->rowCount() === 0) {
                throw new InvalidArgumentException('That projector could not be found.');
            }
        } else {
            throw new InvalidArgumentException('Choose a valid inventory action.');
        }

        header('Location: inventory.php?updated=1');
        exit;
    } catch (InvalidArgumentException $exception) {
        $error = $exception->getMessage();
    } catch (PDOException $exception) {
        if ($exception->getCode() === '23000') {
            $error = 'That asset label is already in use.';
        } else {
            error_log($exception->getMessage());
            http_response_code(500);
            $error = 'Unable to update inventory right now.';
        }
    } catch (Throwable $exception) {
        error_log($exception->getMessage());
        http_response_code(500);
        $error = 'Unable to update inventory right now.';
    }
}

$summary = array_fill_keys(array_keys($statuses), 0);
$summaryQuery = db()->query('SELECT status, COUNT(*) AS quantity FROM projectors GROUP BY status');
foreach ($summaryQuery->fetchAll() as $row) {
    $summary[$row['status']] = (int) $row['quantity'];
}
$projectors = db()->query('SELECT id, label, status FROM projectors ORDER BY label, id')->fetchAll();
$user = currentUser();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#102b4e">
    <title>Projector inventory | Ateneo de Iloilo</title>
    <link rel="stylesheet" href="../assets/style.css">
</head>
<body>
<header class="topbar">
    <a class="brand" href="../index.php">
        <img class="brand-mark" src="../assets/adi-seal.svg" alt="">
        <span><strong>Ateneo de Iloilo</strong><small>Projector inventory</small></span>
    </a>
    <div class="topbar-actions">
        <span class="account-email"><?= h((string) $user['email']) ?></span>
        <a class="header-link" href="../index.php">Reservations</a>
    </div>
</header>
<main class="page-shell">
    <section class="intro">
        <div>
            <p class="eyebrow">STAFF TOOLS</p>
            <h1>Projector inventory</h1>
            <p class="intro-copy">Add equipment and keep its condition up to date.</p>
        </div>
    </section>

    <?php if ($error !== ''): ?>
        <div class="notice notice-error" role="alert"><?= h($error) ?></div>
    <?php elseif (isset($_GET['updated'])): ?>
        <div class="notice notice-success" role="status">Inventory updated.</div>
    <?php endif; ?>

    <section class="inventory-status" aria-label="Projector status summary">
        <?php foreach ($statuses as $key => $label): ?>
            <div class="status-card">
                <span class="status-label"><?= h($label) ?></span>
                <strong><?= $summary[$key] ?></strong>
            </div>
        <?php endforeach; ?>
    </section>

    <div class="inventory-layout">
        <section class="panel">
            <div class="panel-heading">
                <div><p class="eyebrow">NEW EQUIPMENT</p><h2>Add a projector</h2></div>
            </div>
            <form method="post" class="inventory-add-form">
                <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
                <input type="hidden" name="action" value="add">
                <label class="field-label" for="label">Asset label</label>
                <input id="label" name="label" type="text" maxlength="120" placeholder="e.g. Projector 011" required>
                <button class="primary-button" type="submit">Add as available</button>
            </form>
        </section>

        <section class="panel">
            <div class="panel-heading">
                <div><p class="eyebrow">EQUIPMENT LIST</p><h2>Edit or delete equipment</h2></div>
            </div>
            <?php if ($projectors === []): ?>
                <p class="inventory-empty">No projectors have been added to inventory.</p>
            <?php else: ?>
                <div class="inventory-list">
                    <?php foreach ($projectors as $projector): ?>
                        <div class="inventory-row">
                            <div class="inventory-details">
                                <strong><?= h($projector['label']) ?></strong>
                                <span class="inventory-status"><?= h($statuses[$projector['status']]) ?></span>
                            </div>
                            <div class="inventory-actions">
                                <button class="secondary-button" type="button" data-inventory-edit aria-expanded="false" aria-controls="inventory-edit-<?= (int) $projector['id'] ?>">Edit</button>
                                <form method="post" class="inventory-delete-form" onsubmit="return confirm('Permanently delete this projector?');">
                                    <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="projector_id" value="<?= (int) $projector['id'] ?>">
                                    <button class="delete-button" type="submit">Delete</button>
                                </form>
                            </div>
                            <form id="inventory-edit-<?= (int) $projector['id'] ?>" method="post" class="inventory-edit-form" hidden>
                                <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
                                <input type="hidden" name="action" value="edit">
                                <input type="hidden" name="projector_id" value="<?= (int) $projector['id'] ?>">
                                <input name="label" type="text" maxlength="120" value="<?= h($projector['label']) ?>" aria-label="Asset label for <?= h($projector['label']) ?>" required>
                                <select name="status" aria-label="Status for <?= h($projector['label']) ?>">
                                    <?php foreach ($statuses as $key => $label): ?>
                                        <option value="<?= h($key) ?>" <?= $projector['status'] === $key ? 'selected' : '' ?>><?= h($label) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <button class="secondary-button" type="submit">Save</button>
                                <button class="inventory-cancel-button" type="button" data-inventory-cancel>Cancel</button>
                            </form>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    </div>
</main>
<script src="../assets/inventory.js" defer></script>
</body>
</html>

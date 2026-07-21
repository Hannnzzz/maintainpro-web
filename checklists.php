<?php
session_start();
require 'vendor/autoload.php';
use Google\Auth\Credentials\ServiceAccountCredentials;

if (!isset($_SESSION['uid']) || $_SESSION['role'] !== 'admin') {
    header('Location: dashboard.php');
    exit;
}

$projectId = 'arlegacy-maintenance';

function getAccessToken() {
    $scopes = ['https://www.googleapis.com/auth/datastore'];
    $creds = new ServiceAccountCredentials($scopes, __DIR__ . '/firebase-credentials.json');
    $token = $creds->fetchAuthToken();
    return $token['access_token'];
}

function firestoreGetCollection($collection, $projectId) {
    $token = getAccessToken();
    $url = "https://firestore.googleapis.com/v1/projects/$projectId/databases/(default)/documents/$collection";
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ["Authorization: Bearer $token"]);
    $response = curl_exec($ch);
    curl_close($ch);
    return json_decode($response, true);
}

function firestoreGetDoc($collection, $docId, $projectId) {
    $token = getAccessToken();
    $url = "https://firestore.googleapis.com/v1/projects/$projectId/databases/(default)/documents/$collection/$docId";
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ["Authorization: Bearer $token"]);
    $response = curl_exec($ch);
    curl_close($ch);
    return json_decode($response, true);
}

function firestoreCreate($collection, $fields, $projectId) {
    $token = getAccessToken();
    $url = "https://firestore.googleapis.com/v1/projects/$projectId/databases/(default)/documents/$collection";
    $firestoreFields = [];
    foreach ($fields as $key => $value) {
        if (is_array($value)) {
            $values = array_map(fn($v) => ['stringValue' => $v], $value);
            $firestoreFields[$key] = ['arrayValue' => ['values' => $values]];
        } else {
            $firestoreFields[$key] = ['stringValue' => $value];
        }
    }
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ["Authorization: Bearer $token", "Content-Type: application/json"]);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode(['fields' => $firestoreFields]));
    $response = curl_exec($ch);
    curl_close($ch);
    return json_decode($response, true);
}

function firestorePatch($collection, $docId, $fields, $projectId) {
    $token = getAccessToken();
    $updateMask = implode('&', array_map(fn($f) => "updateMask.fieldPaths=$f", array_keys($fields)));
    $url = "https://firestore.googleapis.com/v1/projects/$projectId/databases/(default)/documents/$collection/$docId?$updateMask";
    $firestoreFields = [];
    foreach ($fields as $key => $value) {
        if (is_array($value)) {
            $values = array_map(fn($v) => ['stringValue' => $v], $value);
            $firestoreFields[$key] = ['arrayValue' => ['values' => $values]];
        } else {
            $firestoreFields[$key] = ['stringValue' => $value];
        }
    }
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PATCH');
    curl_setopt($ch, CURLOPT_HTTPHEADER, ["Authorization: Bearer $token", "Content-Type: application/json"]);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode(['fields' => $firestoreFields]));
    $response = curl_exec($ch);
    curl_close($ch);
    return json_decode($response, true);
}

function firestoreDelete($collection, $docId, $projectId) {
    $token = getAccessToken();
    $url = "https://firestore.googleapis.com/v1/projects/$projectId/databases/(default)/documents/$collection/$docId";
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'DELETE');
    curl_setopt($ch, CURLOPT_HTTPHEADER, ["Authorization: Bearer $token"]);
    curl_exec($ch);
    curl_close($ch);
}

$successMessage = '';
$errorMessage   = '';
$editItem       = null;

if (isset($_GET['success'])) {
    $successMessage = $_GET['success'];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_item') {
    $itemLabel      = trim($_POST['item_label']  ?? '');
    $recommendedFor = $_POST['recommended_for']  ?? [];
    if ($itemLabel) {
        $result = firestoreCreate('checklists_template', [
            'item_label'      => $itemLabel,
            'recommended_for' => $recommendedFor,
        ], $projectId);
        if (isset($result['name'])) {
            $successMessage = "Item \"$itemLabel\" added successfully!";
        } else {
            $errorMessage = 'Failed to add item.';
        }
    } else {
        $errorMessage = 'Please enter an item name.';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'edit_item') {
    $docId          = $_POST['doc_id']          ?? '';
    $itemLabel      = trim($_POST['item_label'] ?? '');
    $recommendedFor = $_POST['recommended_for'] ?? [];
    if ($docId && $itemLabel) {
        $result = firestorePatch('checklists_template', $docId, [
            'item_label'      => $itemLabel,
            'recommended_for' => $recommendedFor,
        ], $projectId);
        if (isset($result['fields'])) {
            header('Location: checklists.php?success=Item+updated+successfully!');
            exit;
        } else {
            $errorMessage = 'Failed to update item.';
        }
    } else {
        $errorMessage = 'Item name is required.';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_item') {
    $docId = $_POST['doc_id'] ?? '';
    if ($docId) {
        firestoreDelete('checklists_template', $docId, $projectId);
        $successMessage = 'Item deleted.';
    }
}

if (isset($_GET['edit'])) {
    $editDocId = $_GET['edit'];
    $editDoc   = firestoreGetDoc('checklists_template', $editDocId, $projectId);
    if (isset($editDoc['fields'])) {
        $recRaw    = $editDoc['fields']['recommended_for'] ?? [];
        $recValues = [];
        if (isset($recRaw['arrayValue']['values'])) {
            $recValues = array_map(fn($v) => $v['stringValue'] ?? '', $recRaw['arrayValue']['values']);
        } elseif (isset($recRaw['stringValue']) && $recRaw['stringValue'] !== '') {
            $recValues = [$recRaw['stringValue']];
        }
        $editItem = [
            'doc_id'          => $editDocId,
            'item_label'      => $editDoc['fields']['item_label']['stringValue'] ?? '',
            'recommended_for' => $recValues,
        ];
    }
}

$data  = firestoreGetCollection('checklists_template', $projectId);
$items = $data['documents'] ?? [];
usort($items, fn($a, $b) => strcmp(
    $a['fields']['item_label']['stringValue'] ?? '',
    $b['fields']['item_label']['stringValue'] ?? ''
));

$machinesData = firestoreGetCollection('machines', $projectId);
$machineNames = [];
foreach ($machinesData['documents'] ?? [] as $m) {
    $name   = $m['fields']['machine_name']['stringValue'] ?? '';
    $status = $m['fields']['status']['stringValue']       ?? 'active';
    if ($name && $status === 'active') {
        $machineNames[] = $name;
    }
}
sort($machineNames);

$fullName = $_SESSION['full_name'] ?? 'Admin';
$role     = $_SESSION['role']      ?? 'admin';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>MaintainPro - Checklists</title>
    <link rel="stylesheet" href="style.css">
</head>
<body>

<div class="sidebar">
    <div class="sidebar-logo">
        <img src="logo.jpeg" alt="Logo" class="logo-img" onerror="this.style.display='none'">
        <div class="logo-text">
            <h2>MaintainPro</h2>
            <p>AR Legacy Sdn. Bhd.</p>
        </div>
    </div>
    <nav>
        <a href="dashboard.php"  class="nav-item">📊 Dashboard</a>
        <a href="tasks.php"      class="nav-item">✅ Tasks</a>
        <a href="reports.php"    class="nav-item">📋 Reports</a>
        <a href="users.php"      class="nav-item">👥 Employees</a>
        <a href="machines.php"   class="nav-item">🔧 Machines</a>
        <a href="checklists.php" class="nav-item active">📝 Checklists</a>
    </nav>
    <div class="sidebar-footer">
        <div class="footer-name"><?= htmlspecialchars($fullName) ?></div>
        <div class="footer-role"><?= htmlspecialchars($role) ?></div>
        <a href="logout.php" class="logout-btn">Log out</a>
    </div>
</div>

<div class="main">
    <div class="topbar">
        <div>
            <h1>Checklist Items <span class="count-badge"><?= count($items) ?> items</span></h1>
            <p>Admin manages the pool of checklist items. Managers pick from these when creating tasks.</p>
        </div>
    </div>

    <?php if ($successMessage): ?>
        <div class="success"><?= htmlspecialchars($successMessage) ?></div>
    <?php endif; ?>
    <?php if ($errorMessage): ?>
        <div class="error"><?= htmlspecialchars($errorMessage) ?></div>
    <?php endif; ?>

    <div class="content-grid">
        <!-- Items table -->
        <div class="card">
            <?php if (empty($items)): ?>
                <div class="empty-state">
                    <p style="font-size:32px;margin-bottom:10px;">📝</p>
                    <p>No checklist items yet.</p>
                    <p style="margin-top:6px;font-size:12px;">Add items using the form on the right.</p>
                </div>
            <?php else: ?>
                <table>
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Checklist Item</th>
                            <th>Recommended For</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($items as $i => $item): ?>
                            <?php
                            $docId     = basename($item['name']);
                            $itemLabel = $item['fields']['item_label']['stringValue'] ?? '-';
                            $recRaw    = $item['fields']['recommended_for'] ?? [];
                            $recValues = [];
                            if (isset($recRaw['arrayValue']['values'])) {
                                $recValues = array_map(fn($v) => $v['stringValue'] ?? '', $recRaw['arrayValue']['values']);
                            } elseif (isset($recRaw['stringValue']) && $recRaw['stringValue'] !== '') {
                                $recValues = [$recRaw['stringValue']];
                            }
                            $recValues = array_filter($recValues);
                            ?>
                            <tr>
                                <td style="color:#6B7A99;font-size:12px;"><?= $i + 1 ?></td>
                                <td><strong><?= htmlspecialchars($itemLabel) ?></strong></td>
                                <td>
                                    <?php if (!empty($recValues)): ?>
                                        <?php foreach ($recValues as $rec): ?>
                                            <span class="rec-badge">📍 <?= htmlspecialchars($rec) ?></span>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <span style="color:#ccc;font-size:12px;">—</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <a href="?edit=<?= urlencode($docId) ?>" class="action-btn edit-btn">Edit</a>
                                    <form method="POST" style="display:inline;"
                                        onsubmit="return confirm('Delete this item?');">
                                        <input type="hidden" name="action" value="delete_item">
                                        <input type="hidden" name="doc_id" value="<?= htmlspecialchars($docId) ?>">
                                        <button type="submit" class="action-btn delete-btn">Delete</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>

        <!-- Add / Edit form -->
        <div class="form-card <?= $editItem ? 'editing' : '' ?>">
            <h3><?= $editItem ? '✏️ Edit checklist item' : '➕ Add checklist item' ?></h3>
            <p>
                <?= $editItem
                    ? 'Update the item name or its machine recommendations.'
                    : 'Add items to the pool that managers can choose from when creating tasks.' ?>
            </p>

            <form method="POST">
                <input type="hidden" name="action" value="<?= $editItem ? 'edit_item' : 'add_item' ?>">
                <?php if ($editItem): ?>
                    <input type="hidden" name="doc_id" value="<?= htmlspecialchars($editItem['doc_id']) ?>">
                <?php endif; ?>

                <div class="form-group">
                    <label class="field-label">Item Name *</label>
                    <input type="text" name="item_label"
                        placeholder="e.g. Clean needle & presser foot"
                        value="<?= htmlspecialchars($editItem['item_label'] ?? '') ?>"
                        required autofocus>
                </div>

                <div class="form-group">
                    <label class="field-label">
                        Recommended For
                        <span style="font-weight:400;text-transform:none;">(optional)</span>
                    </label>
                    <?php if (empty($machineNames)): ?>
                        <p style="font-size:12px;color:#6B7A99;padding:6px 0;">
                            No active machines found. Add machines first.
                        </p>
                    <?php else: ?>
                        <div class="machine-picker">
                            <?php
                            $currentRec = $editItem['recommended_for'] ?? [];
                            foreach ($machineNames as $mName):
                            ?>
                                <label>
                                    <input type="checkbox"
                                        name="recommended_for[]"
                                        value="<?= htmlspecialchars($mName) ?>"
                                        <?= in_array($mName, $currentRec) ? 'checked' : '' ?>>
                                    <?= htmlspecialchars($mName) ?>
                                </label>
                            <?php endforeach; ?>
                        </div>
                        <div class="form-hint">Tick all machines this item applies to.</div>
                    <?php endif; ?>
                </div>

                <button type="submit" class="submit-btn">
                    <?= $editItem ? 'Save changes' : 'Add item' ?>
                </button>

                <?php if ($editItem): ?>
                    <a href="checklists.php" class="cancel-btn">Cancel</a>
                <?php endif; ?>
            </form>
        </div>
    </div>
</div>

</body>
</html>
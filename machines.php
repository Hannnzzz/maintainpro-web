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
        if ($value === '__TIMESTAMP__') {
            $firestoreFields[$key] = ['timestampValue' => gmdate('Y-m-d\TH:i:s\Z')];
        } elseif (is_bool($value)) {
            $firestoreFields[$key] = ['booleanValue' => $value];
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
        $firestoreFields[$key] = ['stringValue' => $value];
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

$successMessage = '';
$errorMessage   = '';
$editMachine    = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create') {
    $name     = trim($_POST['machine_name'] ?? '');
    $location = trim($_POST['location']     ?? '');
    $notes    = trim($_POST['notes']        ?? '');
    if ($name && $location) {
        $result = firestoreCreate('machines', [
            'machine_name' => $name,
            'location'     => $location,
            'status'       => 'active',
            'notes'        => $notes,
            'created_at'   => '__TIMESTAMP__',
        ], $projectId);
        if (isset($result['name'])) {
            $successMessage = "Machine \"$name\" added successfully!";
        } else {
            $errorMessage = 'Failed to add machine. Please try again.';
        }
    } else {
        $errorMessage = 'Machine name and location are required.';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'edit') {
    $docId    = $_POST['doc_id']      ?? '';
    $name     = trim($_POST['machine_name'] ?? '');
    $location = trim($_POST['location']     ?? '');
    $notes    = trim($_POST['notes']        ?? '');
    $status   = trim($_POST['status']       ?? 'active');
    if ($docId && $name && $location) {
        $result = firestorePatch('machines', $docId, [
            'machine_name' => $name,
            'location'     => $location,
            'notes'        => $notes,
            'status'       => $status,
        ], $projectId);
        if (isset($result['fields'])) {
            $successMessage = "Machine \"$name\" updated successfully!";
        } else {
            $errorMessage = 'Failed to update machine.';
        }
    } else {
        $errorMessage = 'Machine name and location are required.';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'toggle_status') {
    $docId     = $_POST['doc_id']     ?? '';
    $newStatus = $_POST['new_status'] ?? 'active';
    if ($docId) {
        firestorePatch('machines', $docId, ['status' => $newStatus], $projectId);
        $successMessage = 'Machine status updated.';
    }
}

if (isset($_GET['edit'])) {
    $editDocId = $_GET['edit'];
    $editDoc   = firestoreGetDoc('machines', $editDocId, $projectId);
    if (isset($editDoc['fields'])) {
        $editMachine = [
            'doc_id'       => $editDocId,
            'machine_name' => $editDoc['fields']['machine_name']['stringValue'] ?? '',
            'location'     => $editDoc['fields']['location']['stringValue']     ?? '',
            'notes'        => $editDoc['fields']['notes']['stringValue']        ?? '',
            'status'       => $editDoc['fields']['status']['stringValue']       ?? 'active',
        ];
    }
}

$machinesData = firestoreGetCollection('machines', $projectId);
$machines     = $machinesData['documents'] ?? [];
usort($machines, fn($a, $b) => strcmp(
    $a['fields']['machine_name']['stringValue'] ?? '',
    $b['fields']['machine_name']['stringValue'] ?? ''
));

$fullName = $_SESSION['full_name'] ?? 'Admin';
$role     = $_SESSION['role']      ?? 'admin';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>MaintainPro - Machines</title>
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
        <a href="machines.php"   class="nav-item active">🔧 Machines</a>
        <a href="checklists.php" class="nav-item">📝 Checklists</a>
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
            <h1>Machines <span class="count-badge"><?= count($machines) ?> total</span></h1>
            <p>Manage all factory machines</p>
        </div>
    </div>

    <?php if ($successMessage): ?>
        <div class="success"><?= htmlspecialchars($successMessage) ?></div>
    <?php endif; ?>
    <?php if ($errorMessage): ?>
        <div class="error"><?= htmlspecialchars($errorMessage) ?></div>
    <?php endif; ?>

    <div class="content-grid">
        <!-- Machine table -->
        <div class="card">
            <table>
                <thead>
                    <tr>
                        <th>Machine</th>
                        <th>Location</th>
                        <th>Notes</th>
                        <th>Added</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($machines)): ?>
                        <tr>
                            <td colspan="6" class="empty">No machines found. Add one using the form.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($machines as $machine): ?>
                            <?php
                            $f             = $machine['fields'];
                            $docId         = basename($machine['name']);
                            $machineName   = $f['machine_name']['stringValue'] ?? '-';
                            $location      = $f['location']['stringValue']     ?? '-';
                            $machineStatus = $f['status']['stringValue']       ?? 'active';
                            $notes         = $f['notes']['stringValue']        ?? '';
                            $createdAt     = $f['created_at']['timestampValue'] ?? '';
                            $createdFormatted = $createdAt
                                ? date('j M Y', strtotime($createdAt))
                                : '—';
                            ?>
                            <tr>
                                <td>
                                    <span class="machine-icon">🔧</span>
                                    <strong><?= htmlspecialchars($machineName) ?></strong>
                                </td>
                                <td style="color:#6B7A99;font-size:13px;"><?= htmlspecialchars($location) ?></td>
                                <td>
                                    <span class="notes-text">
                                        <?= $notes
                                            ? htmlspecialchars($notes)
                                            : '<span style="color:#ccc;">—</span>' ?>
                                    </span>
                                </td>
                                <td class="timestamp-text"><?= htmlspecialchars($createdFormatted) ?></td>
                                <td>
                                    <span class="pill pill-<?= htmlspecialchars($machineStatus) ?>">
                                        <?= ucfirst($machineStatus) ?>
                                    </span>
                                </td>
                                <td>
                                    <a href="?edit=<?= urlencode($docId) ?>" class="action-btn edit-btn">Edit</a>
                                    <form method="POST" style="display:inline;">
                                        <input type="hidden" name="action" value="toggle_status">
                                        <input type="hidden" name="doc_id" value="<?= htmlspecialchars($docId) ?>">
                                        <input type="hidden" name="new_status" value="<?= $machineStatus === 'active' ? 'inactive' : 'active' ?>">
                                        <button type="submit" class="toggle-btn <?= $machineStatus === 'active' ? 'toggle-active' : 'toggle-inactive' ?>">
                                            <?= $machineStatus === 'active' ? 'Deactivate' : 'Activate' ?>
                                        </button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <!-- Add / Edit form -->
        <div class="form-card <?= $editMachine ? 'editing' : '' ?>">
            <h3><?= $editMachine ? '✏️ Edit machine' : '➕ Add new machine' ?></h3>
            <p>
                <?= $editMachine
                    ? 'Update the machine details below.'
                    : 'Fill in the details to add a new machine to the system.' ?>
            </p>

            <form method="POST">
                <input type="hidden" name="action" value="<?= $editMachine ? 'edit' : 'create' ?>">
                <?php if ($editMachine): ?>
                    <input type="hidden" name="doc_id" value="<?= htmlspecialchars($editMachine['doc_id']) ?>">
                <?php endif; ?>

                <div class="form-group">
                    <label>Machine Name *</label>
                    <input type="text" name="machine_name"
                        placeholder="e.g. Mesin Gembur Fiber"
                        value="<?= htmlspecialchars($editMachine['machine_name'] ?? '') ?>"
                        required>
                </div>

                <div class="form-group">
                    <label>Location *</label>
                    <input type="text" name="location"
                        placeholder="e.g. Warehouse, Line A"
                        value="<?= htmlspecialchars($editMachine['location'] ?? '') ?>"
                        required>
                    <div class="form-hint">Type the exact location name as it appears in your factory.</div>
                </div>

                <?php if ($editMachine): ?>
                <div class="form-group">
                    <label>Status</label>
                    <select name="status">
                        <option value="active"   <?= ($editMachine['status'] ?? '') === 'active'   ? 'selected' : '' ?>>Active</option>
                        <option value="inactive" <?= ($editMachine['status'] ?? '') === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                    </select>
                </div>
                <?php endif; ?>

                <div class="form-group">
                    <label>Notes <span style="font-weight:400;text-transform:none;">(optional)</span></label>
                    <textarea name="notes" rows="3"
                        placeholder="Any special handling notes..."><?= htmlspecialchars($editMachine['notes'] ?? '') ?></textarea>
                </div>

                <button type="submit" class="submit-btn">
                    <?= $editMachine ? 'Save changes' : 'Add machine' ?>
                </button>

                <?php if ($editMachine): ?>
                    <a href="machines.php" class="cancel-btn">Cancel</a>
                <?php endif; ?>
            </form>
        </div>
    </div>
</div>

</body>
</html>
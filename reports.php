<?php
session_start();
require 'vendor/autoload.php';
use Google\Auth\Credentials\ServiceAccountCredentials;

if (!isset($_SESSION['uid']) || !in_array($_SESSION['role'], ['manager', 'admin'])) {
    header('Location: login.php');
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

function firestorePatch($collection, $docId, $fields, $projectId) {
    $token = getAccessToken();
    $updateMask = implode('&', array_map(fn($f) => "updateMask.fieldPaths=$f", array_keys($fields)));
    $url = "https://firestore.googleapis.com/v1/projects/$projectId/databases/(default)/documents/$collection/$docId?$updateMask";
    $firestoreFields = [];
    foreach ($fields as $key => $value) {
        if (is_bool($value)) {
            $firestoreFields[$key] = ['booleanValue' => $value];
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

$successMessage = '';
$errorMessage   = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'disable') {
    $docId = $_POST['doc_id'] ?? '';
    if ($docId) {
        firestorePatch('maintenance_reports', $docId, ['is_active' => false], $projectId);
        $successMessage = 'Report disabled and hidden from active view.';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'enable') {
    $docId = $_POST['doc_id'] ?? '';
    if ($docId) {
        firestorePatch('maintenance_reports', $docId, ['is_active' => true], $projectId);
        $successMessage = 'Report re-enabled.';
    }
}

$reportsData = firestoreGetCollection('maintenance_reports', $projectId);
$reports     = $reportsData['documents'] ?? [];

usort($reports, function($a, $b) {
    $aTime = $a['fields']['submitted_at']['timestampValue'] ?? '';
    $bTime = $b['fields']['submitted_at']['timestampValue'] ?? '';
    return strcmp($bTime, $aTime);
});

$usersData   = firestoreGetCollection('users', $projectId);
$workerCache = [];
foreach ($usersData['documents'] ?? [] as $user) {
    $uid  = basename($user['name']);
    $name = $user['fields']['full_name']['stringValue'] ?? $uid;
    $workerCache[$uid] = $name;
}

$filterStatus = $_GET['status'] ?? 'all';
$fullName     = $_SESSION['full_name'] ?? 'Manager';
$role         = $_SESSION['role']      ?? 'manager';

$statusLabels = [
    'all'            => 'All',
    'pending_review' => 'Pending Review',
    'approved'       => 'Approved',
    'rejected'       => 'Rejected',
    'disabled'       => 'Disabled',
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>MaintainPro - Reports</title>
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
        <a href="reports.php"    class="nav-item active">📋 Reports</a>
        <?php if ($role === 'admin'): ?>
        <a href="users.php"      class="nav-item">👥 Employees</a>
        <a href="machines.php"   class="nav-item">🔧 Machines</a>
        <a href="checklists.php" class="nav-item">📝 Checklists</a>
        <?php endif; ?>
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
            <h1>Maintenance Reports <span class="count-badge"><?= count($reports) ?> total</span></h1>
            <p>All submitted maintenance reports</p>
        </div>
    </div>

    <?php if ($successMessage): ?>
        <div class="success"><?= htmlspecialchars($successMessage) ?></div>
    <?php endif; ?>
    <?php if ($errorMessage): ?>
        <div class="error"><?= htmlspecialchars($errorMessage) ?></div>
    <?php endif; ?>

    <div class="filter-pills">
        <?php foreach ($statusLabels as $key => $label):
            if ($key === 'all') {
                $count = count($reports);
            } elseif ($key === 'disabled') {
                $count = count(array_filter($reports, fn($r) =>
                    ($r['fields']['is_active']['booleanValue'] ?? true) === false));
            } else {
                $count = count(array_filter($reports, fn($r) =>
                    ($r['fields']['status']['stringValue'] ?? '') === $key &&
                    ($r['fields']['is_active']['booleanValue'] ?? true) !== false));
            }
        ?>
            <a href="?status=<?= $key ?>"
               class="filter-pill <?= $key === 'disabled' ? 'disabled-pill' : '' ?> <?= $filterStatus === $key ? 'active' : '' ?>">
                <?= $label ?> (<?= $count ?>)
            </a>
        <?php endforeach; ?>
    </div>

    <div class="card">
        <table>
            <thead>
                <tr>
                    <th>Machine</th>
                    <th>Submitted by</th>
                    <th>Date & Time</th>
                    <th>Notes</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php
                if ($filterStatus === 'all') {
                    $filtered = array_filter($reports, fn($r) =>
                        ($r['fields']['is_active']['booleanValue'] ?? true) !== false);
                } elseif ($filterStatus === 'disabled') {
                    $filtered = array_filter($reports, fn($r) =>
                        ($r['fields']['is_active']['booleanValue'] ?? true) === false);
                } else {
                    $filtered = array_filter($reports, fn($r) =>
                        ($r['fields']['status']['stringValue'] ?? '') === $filterStatus &&
                        ($r['fields']['is_active']['booleanValue'] ?? true) !== false);
                }
                ?>
                <?php if (empty($filtered)): ?>
                    <tr><td colspan="6" class="empty">No reports found for this filter.</td></tr>
                <?php else: ?>
                    <?php foreach ($filtered as $report): ?>
                        <?php
                        $f           = $report['fields'];
                        $reportId    = basename($report['name'] ?? '');
                        $machineName = $f['machine_name']['stringValue'] ?? '-';
                        $notes       = $f['notes']['stringValue']        ?? '';
                        $status      = $f['status']['stringValue']       ?? 'pending_review';
                        $submittedBy = $f['submitted_by']['stringValue'] ?? '';
                        $submittedAt = $f['submitted_at']['timestampValue'] ?? '';
                        $isActive    = $f['is_active']['booleanValue']   ?? true;
                        $dateFormatted = $submittedAt ? date('j M Y, g:i A', strtotime($submittedAt)) : '-';
                        $workerName  = $submittedBy ? ($workerCache[$submittedBy] ?? $submittedBy) : '-';
                        ?>
                        <tr class="<?= !$isActive ? 'disabled-row' : '' ?>">
                            <td><strong><?= htmlspecialchars($machineName) ?></strong></td>
                            <td><?= htmlspecialchars($workerName) ?></td>
                            <td style="font-size:12px;color:#6B7A99;"><?= htmlspecialchars($dateFormatted) ?></td>
                            <td style="max-width:160px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;color:#6B7A99;font-size:12px;">
                                <?= $notes ? htmlspecialchars($notes) : '<span style="color:#ccc;">—</span>' ?>
                            </td>
                            <td>
                                <?php if (!$isActive): ?>
                                    <span class="pill pill-disabled">Disabled</span>
                                <?php else: ?>
                                    <span class="pill pill-<?= htmlspecialchars($status) ?>">
                                        <?= ucfirst(str_replace('_', ' ', $status)) ?>
                                    </span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($isActive): ?>
                                    <a href="report_detail.php?id=<?= urlencode($reportId) ?>"
                                       class="action-btn review-btn">
                                        <?= $status === 'pending_review' ? 'Review' : 'View' ?>
                                    </a>
                                    <form method="POST" style="display:inline;"
                                        onsubmit="return confirm('Disable this report?');">
                                        <input type="hidden" name="action" value="disable">
                                        <input type="hidden" name="doc_id" value="<?= htmlspecialchars($reportId) ?>">
                                        <button type="submit" class="action-btn disable-btn">Disable</button>
                                    </form>
                                <?php else: ?>
                                    <form method="POST" style="display:inline;">
                                        <input type="hidden" name="action" value="enable">
                                        <input type="hidden" name="doc_id" value="<?= htmlspecialchars($reportId) ?>">
                                        <button type="submit" class="action-btn enable-btn">Enable</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

</body>
</html>
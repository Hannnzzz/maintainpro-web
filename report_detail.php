<?php
session_start();
require 'vendor/autoload.php';
use Google\Auth\Credentials\ServiceAccountCredentials;

if (!isset($_SESSION['uid']) || !in_array($_SESSION['role'], ['manager', 'admin'])) {
    header('Location: login.php');
    exit;
}

$projectId = 'arlegacy-maintenance';
$apiKey    = 'AIzaSyDA1UK9JxxRzrhMqCMzuubdWIByi3SK2i0'; // Your Web API Key

function getAccessToken() {
    $scopes = ['https://www.googleapis.com/auth/datastore'];
    $creds = new ServiceAccountCredentials($scopes, __DIR__ . '/firebase-credentials.json');
    $token = $creds->fetchAuthToken();
    return $token['access_token'];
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

$reportId = $_GET['id'] ?? '';
if (empty($reportId)) {
    header('Location: reports.php');
    exit;
}

$successMessage = '';
$errorMessage   = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'review') {
    $reviewAction = $_POST['review_action'] ?? '';
    $managerNotes = trim($_POST['manager_notes'] ?? '');
    if ($reviewAction === 'approve' || $reviewAction === 'reject') {
        $newStatus    = $reviewAction === 'approve' ? 'approved' : 'rejected';
        $updateFields = [
            'status'        => $newStatus,
            'reviewed_by'   => $_SESSION['uid'],
            'manager_notes' => $managerNotes,
        ];
        $result = firestorePatch('maintenance_reports', $reportId, $updateFields, $projectId);
        if (isset($result['fields'])) {
            $successMessage = $reviewAction === 'approve' ? 'Report approved successfully!' : 'Report rejected.';
        } else {
            $errorMessage = 'Something went wrong. Please try again.';
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_notes') {
    $managerNotes = trim($_POST['manager_notes'] ?? '');
    $result = firestorePatch('maintenance_reports', $reportId, [
        'manager_notes' => $managerNotes,
        'notes_by'      => $_SESSION['uid'],
    ], $projectId);
    if (isset($result['fields'])) {
        $successMessage = 'Manager notes saved.';
    } else {
        $errorMessage = 'Failed to save notes.';
    }
}

$report = firestoreGetDoc('maintenance_reports', $reportId, $projectId);
$rf     = $report['fields'] ?? [];

$machineName  = $rf['machine_name']['stringValue']   ?? '-';
$lineInfo     = $rf['line_info']['stringValue']      ?? '-';
$notes        = $rf['notes']['stringValue']          ?? '';
$helpers      = $rf['helpers']['stringValue']        ?? '';
$managerNotes = $rf['manager_notes']['stringValue']  ?? '';
$status       = $rf['status']['stringValue']         ?? 'pending_review';
$submittedBy  = $rf['submitted_by']['stringValue']   ?? '';
$reviewedBy   = $rf['reviewed_by']['stringValue']    ?? '';
$submittedAt  = $rf['submitted_at']['timestampValue'] ?? '';
$dateFormatted = $submittedAt ? date('j M Y, g:i A', strtotime($submittedAt)) : '-';

$workerName = '-';
if ($submittedBy) {
    $workerDoc  = firestoreGetDoc('users', $submittedBy, $projectId);
    $workerName = $workerDoc['fields']['full_name']['stringValue'] ?? $submittedBy;
}

$reviewerName = '-';
if ($reviewedBy) {
    $reviewerDoc  = firestoreGetDoc('users', $reviewedBy, $projectId);
    $reviewerName = $reviewerDoc['fields']['full_name']['stringValue'] ?? $reviewedBy;
}

$imagesData = firestoreGetCollection('evidence_images', $projectId);
$images     = [];
foreach ($imagesData['documents'] ?? [] as $img) {
    $imgFields   = $img['fields'];
    $imgReportId = $imgFields['report_id']['stringValue'] ?? '';
    if ($imgReportId === $reportId) {
        $images[] = $imgFields['image_url']['stringValue'] ?? '';
    }
}

$fullName = $_SESSION['full_name'] ?? 'Manager';
$role     = $_SESSION['role']      ?? 'manager';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>MaintainPro - Report Detail</title>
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
    <a href="reports.php" class="back-link">← Back to reports</a>
    <div class="page-title"><?= htmlspecialchars($machineName) ?></div>
    <div class="page-sub">Submitted <?= htmlspecialchars($dateFormatted) ?> by <?= htmlspecialchars($workerName) ?></div>

    <?php if ($successMessage): ?>
        <div class="success"><?= htmlspecialchars($successMessage) ?></div>
    <?php endif; ?>
    <?php if ($errorMessage): ?>
        <div class="error"><?= htmlspecialchars($errorMessage) ?></div>
    <?php endif; ?>

    <div class="content-grid-2col">
        <!-- Left column -->
        <div>
            <div class="detail-card">
                <h3>📋 Report details</h3>
                <div class="info-row">
                    <span class="info-label">Machine</span>
                    <span class="info-value"><?= htmlspecialchars($machineName) ?></span>
                </div>
                <div class="info-row">
                    <span class="info-label">Submitted by</span>
                    <span class="info-value"><?= htmlspecialchars($workerName) ?></span>
                </div>
                <?php if ($helpers): ?>
                <div class="info-row">
                    <span class="info-label">Helpers</span>
                    <span class="info-value"><?= htmlspecialchars($helpers) ?></span>
                </div>
                <?php endif; ?>
                <div class="info-row">
                    <span class="info-label">Submitted at</span>
                    <span class="info-value"><?= htmlspecialchars($dateFormatted) ?></span>
                </div>
                <div class="info-row">
                    <span class="info-label">Status</span>
                    <span class="pill pill-<?= htmlspecialchars($status) ?>">
                        <?= ucfirst(str_replace('_', ' ', $status)) ?>
                    </span>
                </div>
                <?php if ($reviewedBy && $reviewerName !== '-'): ?>
                <div class="info-row">
                    <span class="info-label">Reviewed by</span>
                    <span class="info-value"><?= htmlspecialchars($reviewerName) ?></span>
                </div>
                <?php endif; ?>
            </div>

            <div class="detail-card">
                <h3>📝 Worker notes</h3>
                <?php if ($notes): ?>
                    <div class="notes-box"><?= nl2br(htmlspecialchars($notes)) ?></div>
                <?php else: ?>
                    <div class="notes-box empty">No notes provided by worker.</div>
                <?php endif; ?>
            </div>

            <div class="detail-card">
                <h3>💬 Manager notes <span style="font-size:11px;font-weight:400;color:#6B7A99;">(editable anytime)</span></h3>
                <form method="POST">
                    <input type="hidden" name="action" value="save_notes">
                    <textarea name="manager_notes" class="notes-editor"
                        placeholder="Add feedback, follow-up actions, or observations here..."><?= htmlspecialchars($managerNotes) ?></textarea>
                    <button type="submit" class="save-notes-btn">💾 Save notes</button>
                </form>
            </div>

            <div class="detail-card">
                <h3>📷 Evidence photos (<?= count($images) ?>)</h3>
                <?php if (empty($images)): ?>
                    <div class="no-images">No photos uploaded for this report.</div>
                <?php else: ?>
                    <div class="img-grid">
                        <?php foreach ($images as $url): ?>
                            <a href="#" onclick="openLightbox('<?= htmlspecialchars($url) ?>'); return false;">
                                <img src="<?= htmlspecialchars($url) ?>" alt="Evidence photo" loading="lazy">
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Right column -->
        <div>
            <div class="action-card">
                <h3>Manager action</h3>
                <?php if ($status === 'pending_review'): ?>
                    <p>Review the report and evidence photos, then approve or reject this submission.</p>
                    <form method="POST">
                        <input type="hidden" name="action" value="review">
                        <textarea name="manager_notes" class="notes-editor" style="margin-bottom:12px;"
                            placeholder="Optional — add notes before approving or rejecting..."><?= htmlspecialchars($managerNotes) ?></textarea>
                        <div class="action-buttons">
                            <button type="submit" name="review_action" value="approve" class="btn-approve">✓ Approve</button>
                            <button type="submit" name="review_action" value="reject"  class="btn-reject">✗ Reject</button>
                        </div>
                    </form>
                <?php else: ?>
                    <div class="already-reviewed">
                        This report has been
                        <strong style="color:<?= $status === 'approved' ? '#0F6E56' : '#A32D2D' ?>;">
                            <?= htmlspecialchars($status) ?>
                        </strong>.
                        <br><br>You can still edit the manager notes on the left.
                    </div>
                    <?php if ($reviewerName !== '-'): ?>
                        <div class="reviewed-by">Reviewed by <?= htmlspecialchars($reviewerName) ?></div>
                    <?php endif; ?>
                <?php endif; ?>

                <hr class="divider">
                <div style="font-size:12px;color:#6B7A99;margin-bottom:8px;font-weight:600;">Quick links</div>
                <a href="reports.php" style="display:block;font-size:12px;color:#4A90D9;text-decoration:none;padding:4px 0;">← All reports</a>
                <a href="reports.php?status=pending_review" style="display:block;font-size:12px;color:#4A90D9;text-decoration:none;padding:4px 0;">→ Pending reports</a>
            </div>
        </div>
    </div>
</div>

<div class="lightbox" id="lightbox" onclick="closeLightbox()">
    <button class="lightbox-close" onclick="closeLightbox()">✕</button>
    <img id="lightbox-img" src="" alt="Evidence photo">
</div>

<script>
function openLightbox(url) {
    document.getElementById('lightbox-img').src = url;
    document.getElementById('lightbox').classList.add('open');
}
function closeLightbox() {
    document.getElementById('lightbox').classList.remove('open');
    document.getElementById('lightbox-img').src = '';
}
document.addEventListener('keydown', e => { if (e.key === 'Escape') closeLightbox(); });
</script>
</body>
</html>
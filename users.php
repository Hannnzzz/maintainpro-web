<?php
session_start();
require 'vendor/autoload.php';
use Google\Auth\Credentials\ServiceAccountCredentials;

if (!isset($_SESSION['uid']) || $_SESSION['role'] !== 'admin') {
    header('Location: dashboard.php');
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

function firestoreCreateDoc($collection, $docId, $fields, $projectId) {
    $token = getAccessToken();
    $url = "https://firestore.googleapis.com/v1/projects/$projectId/databases/(default)/documents/$collection/$docId";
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

function createFirebaseUser($email, $password, $apiKey) {
    $url = "https://identitytoolkit.googleapis.com/v1/accounts:signUp?key=$apiKey";
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([
        'email'             => $email,
        'password'          => $password,
        'returnSecureToken' => true,
    ]));
    $response = curl_exec($ch);
    curl_close($ch);
    return json_decode($response, true);
}

$successMessage = '';
$errorMessage   = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create') {
    $newEmail    = trim($_POST['email']     ?? '');
    $newPassword = trim($_POST['password']  ?? '');
    $newFullName = trim($_POST['full_name'] ?? '');
    $newRole     = $_POST['role']           ?? 'worker';
    if ($newEmail && $newPassword && $newFullName) {
        $authResult = createFirebaseUser($newEmail, $newPassword, $apiKey);
        if (isset($authResult['localId'])) {
            $newUid = $authResult['localId'];
            firestoreCreateDoc('users', $newUid, [
                'full_name' => $newFullName,
                'email'     => $newEmail,
                'role'      => $newRole,
                'status'    => 'active',
            ], $projectId);
            $successMessage = "Account for \"$newFullName\" created successfully!";
        } else {
            $errorMessage = 'Failed to create account: ' . ($authResult['error']['message'] ?? 'Unknown error');
        }
    } else {
        $errorMessage = 'Please fill in all required fields.';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'edit') {
    $uid         = $_POST['uid']       ?? '';
    $newFullName = trim($_POST['full_name'] ?? '');
    $newRole     = $_POST['role']      ?? 'worker';
    if ($uid && $newFullName) {
        firestorePatch('users', $uid, ['full_name' => $newFullName, 'role' => $newRole], $projectId);
        $successMessage = "User updated successfully.";
    } else {
        $errorMessage = 'Name is required.';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'toggle_status') {
    $targetUid = $_POST['uid']        ?? '';
    $newStatus = $_POST['new_status'] ?? 'active';
    if ($targetUid) {
        firestorePatch('users', $targetUid, ['status' => $newStatus], $projectId);
        $successMessage = 'User status updated.';
    }
}

$usersData = firestoreGetCollection('users', $projectId);
$users     = $usersData['documents'] ?? [];

$roleOrder = ['admin' => 0, 'manager' => 1, 'worker' => 2];
usort($users, function($a, $b) use ($roleOrder) {
    $aRole = $a['fields']['role']['stringValue'] ?? 'worker';
    $bRole = $b['fields']['role']['stringValue'] ?? 'worker';
    $roleCmp = ($roleOrder[$aRole] ?? 3) <=> ($roleOrder[$bRole] ?? 3);
    if ($roleCmp !== 0) return $roleCmp;
    return strcmp(
        $a['fields']['full_name']['stringValue'] ?? '',
        $b['fields']['full_name']['stringValue'] ?? ''
    );
});

function roleLabel($role) {
    return match($role) {
        'worker'  => 'Employee',
        'manager' => 'Manager',
        'admin'   => 'Admin',
        default   => ucfirst($role),
    };
}

$fullName = $_SESSION['full_name'] ?? 'Admin';
$role     = $_SESSION['role']      ?? 'admin';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>MaintainPro - Employees</title>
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
        <a href="users.php"      class="nav-item active">👥 Employees</a>
        <a href="machines.php"   class="nav-item">🔧 Machines</a>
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
            <h1>Employees <span class="count-badge"><?= count($users) ?> users</span></h1>
            <p>Manage all system accounts</p>
        </div>
        <button class="create-btn" onclick="openCreateModal()">＋ Add employee</button>
    </div>

    <?php if ($successMessage): ?>
        <div class="success"><?= htmlspecialchars($successMessage) ?></div>
    <?php endif; ?>
    <?php if ($errorMessage): ?>
        <div class="error"><?= htmlspecialchars($errorMessage) ?></div>
    <?php endif; ?>

    <div class="card">
        <table>
            <thead>
                <tr>
                    <th>Name</th>
                    <th>Email</th>
                    <th>Role</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($users)): ?>
                    <tr><td colspan="5" class="empty">No users found.</td></tr>
                <?php else: ?>
                    <?php foreach ($users as $user): ?>
                        <?php
                        $f             = $user['fields'];
                        $uid           = basename($user['name']);
                        $name          = $f['full_name']['stringValue'] ?? '-';
                        $email         = $f['email']['stringValue']     ?? '-';
                        $userRole      = $f['role']['stringValue']       ?? 'worker';
                        $userStatus    = $f['status']['stringValue']    ?? 'active';
                        $initial       = strtoupper(substr($name, 0, 1));
                        $isCurrentUser = $uid === $_SESSION['uid'];
                        ?>
                        <tr>
                            <td>
                                <div style="display:flex;align-items:center;">
                                    <div class="avatar"><?= htmlspecialchars($initial) ?></div>
                                    <div>
                                        <div style="font-weight:600;"><?= htmlspecialchars($name) ?></div>
                                        <?php if ($isCurrentUser): ?>
                                            <div class="you-badge">(you)</div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </td>
                            <td style="color:#6B7A99;font-size:12px;"><?= htmlspecialchars($email) ?></td>
                            <td>
                                <span class="pill pill-<?= htmlspecialchars($userRole) ?>">
                                    <?= roleLabel($userRole) ?>
                                </span>
                            </td>
                            <td>
                                <span class="pill pill-<?= htmlspecialchars($userStatus) ?>">
                                    <?= ucfirst($userStatus) ?>
                                </span>
                            </td>
                            <td>
                                <?php if (!$isCurrentUser): ?>
                                    <button class="action-btn edit-btn"
                                        data-uid="<?= htmlspecialchars($uid) ?>"
                                        data-name="<?= htmlspecialchars($name) ?>"
                                        data-role="<?= htmlspecialchars($userRole) ?>"
                                        data-email="<?= htmlspecialchars($email) ?>"
                                        onclick="openEditModal(this)">Edit</button>
                                    <form method="POST" style="display:inline;">
                                        <input type="hidden" name="action" value="toggle_status">
                                        <input type="hidden" name="uid" value="<?= htmlspecialchars($uid) ?>">
                                        <input type="hidden" name="new_status" value="<?= $userStatus === 'active' ? 'inactive' : 'active' ?>">
                                        <button type="submit" class="action-btn <?= $userStatus === 'active' ? 'toggle-active' : 'toggle-inactive' ?>">
                                            <?= $userStatus === 'active' ? 'Deactivate' : 'Activate' ?>
                                        </button>
                                    </form>
                                <?php else: ?>
                                    <span style="font-size:11px;color:#ccc;">—</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Create Modal -->
<div class="modal-overlay" id="createModal" onclick="handleOverlay(event,'createModal')">
    <div class="modal" style="width:420px;">
        <div class="modal-header">
            <h2>Add new employee</h2>
            <button class="modal-close" onclick="closeModal('createModal')">✕</button>
        </div>
        <form method="POST">
            <input type="hidden" name="action" value="create">
            <div class="form-group">
                <label>Full Name *</label>
                <input type="text" name="full_name" placeholder="e.g. Abu bin Ali" required>
            </div>
            <div class="form-group">
                <label>Email *</label>
                <input type="email" name="email" placeholder="abu@arlegacy.com" required>
            </div>
            <div class="form-group">
                <label>Password *</label>
                <input type="password" name="password" placeholder="Min. 6 characters" required>
                <div class="form-hint">Employee will use this to log in to the mobile app.</div>
            </div>
            <div class="form-group">
                <label>Role *</label>
                <select name="role">
                    <option value="worker">Employee</option>
                    <option value="manager">Manager</option>
                    <option value="admin">Admin</option>
                </select>
            </div>
            <div class="modal-footer">
                <button type="button" class="modal-cancel" onclick="closeModal('createModal')">Cancel</button>
                <button type="submit" class="modal-submit">Create account</button>
            </div>
        </form>
    </div>
</div>

<!-- Edit Modal -->
<div class="modal-overlay" id="editModal" onclick="handleOverlay(event,'editModal')">
    <div class="modal" style="width:420px;">
        <div class="modal-header">
            <h2>Edit employee</h2>
            <button class="modal-close" onclick="closeModal('editModal')">✕</button>
        </div>
        <form method="POST">
            <input type="hidden" name="action" value="edit">
            <input type="hidden" name="uid" id="edit_uid">
            <div class="form-group">
                <label>Full Name *</label>
                <input type="text" name="full_name" id="edit_name" required>
            </div>
            <div class="form-group">
                <label>Email</label>
                <input type="email" id="edit_email" disabled style="background:#F5F8FC;color:#6B7A99;cursor:not-allowed;">
                <div class="form-hint">Email cannot be changed here. Use Firebase Console to update it.</div>
            </div>
            <div class="form-group">
                <label>Role *</label>
                <select name="role" id="edit_role">
                    <option value="worker">Employee</option>
                    <option value="manager">Manager</option>
                    <option value="admin">Admin</option>
                </select>
            </div>
            <div class="modal-footer">
                <button type="button" class="modal-cancel" onclick="closeModal('editModal')">Cancel</button>
                <button type="submit" class="modal-submit">Save changes</button>
            </div>
        </form>
    </div>
</div>

<script>
function openModal(id)  { document.getElementById(id).classList.add('open'); }
function closeModal(id) { document.getElementById(id).classList.remove('open'); }
function handleOverlay(e, id) { if (e.target === document.getElementById(id)) closeModal(id); }
function openCreateModal() { openModal('createModal'); }
function openEditModal(btn) {
    document.getElementById('edit_uid').value   = btn.dataset.uid;
    document.getElementById('edit_name').value  = btn.dataset.name;
    document.getElementById('edit_email').value = btn.dataset.email;
    const roleSelect = document.getElementById('edit_role');
    for (let i = 0; i < roleSelect.options.length; i++) {
        if (roleSelect.options[i].value === btn.dataset.role) { roleSelect.selectedIndex = i; break; }
    }
    openModal('editModal');
}
<?php if ($errorMessage): ?>openCreateModal();<?php endif; ?>
</script>
</body>
</html>
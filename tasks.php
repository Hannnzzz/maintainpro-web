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

function firestoreCreate($collection, $fields, $projectId) {
    $token = getAccessToken();
    $url = "https://firestore.googleapis.com/v1/projects/$projectId/databases/(default)/documents/$collection";
    $firestoreFields = [];
    foreach ($fields as $key => $value) {
        if ($value === '__TIMESTAMP__') {
            $firestoreFields[$key] = ['timestampValue' => gmdate('Y-m-d\TH:i:s\Z')];
        } elseif (is_bool($value)) {
            $firestoreFields[$key] = ['booleanValue' => $value];
        } elseif (is_int($value)) {
            $firestoreFields[$key] = ['integerValue' => $value];
        } elseif (is_array($value)) {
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
        if (is_bool($value)) {
            $firestoreFields[$key] = ['booleanValue' => $value];
        } elseif (is_int($value)) {
            $firestoreFields[$key] = ['integerValue' => $value];
        } elseif (is_array($value)) {
            $values = array_map(fn($v) => ['stringValue' => $v], $value);
            $firestoreFields[$key] = ['arrayValue' => ['values' => $values]];
        } else {
            $firestoreFields[$key] = ['stringValue' => (string)$value];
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

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create') {
    $taskName      = trim($_POST['task_name']    ?? '');
    $machineName   = trim($_POST['machine_name'] ?? '');
    $lineInfo      = trim($_POST['line_info']     ?? '');
    $repeatType    = trim($_POST['repeat_type']  ?? 'once');
    $repeatDays    = $_POST['repeat_days']       ?? [];
    $selectedItems = $_POST['checklist_items']   ?? [];
    if ($taskName && $machineName) {
        $repeatLabel = match($repeatType) {
            'daily'   => 'Every day',
            'weekly'  => 'Every week — ' . implode(', ', $repeatDays),
            'monthly' => 'Every month',
            default   => 'Only once',
        };
        $totalItems = count($selectedItems) > 0 ? count($selectedItems) : 6;
        $result = firestoreCreate('tasks', [
            'task_name'           => $taskName,
            'machine_name'        => $machineName,
            'line_info'           => $lineInfo,
            'repeat_type'         => $repeatType,
            'repeat_days'         => $repeatDays,
            'repeat_label'        => $repeatLabel,
            'time_label'          => $repeatLabel,
            'checklist_items'     => $selectedItems,
            'checklist_completed' => 0,
            'checklist_total'     => $totalItems,
            'status'              => 'pending',
            'is_active'           => true,
            'created_by'          => $_SESSION['uid'],
            'created_at'          => '__TIMESTAMP__',
        ], $projectId);
        if (isset($result['name'])) {
            $successMessage = "Task \"$taskName\" created successfully!";
            firestoreCreate('notification', [
                'type'        => 'new_task',
                'title'       => 'New maintenance task available',
                'message'     => "A new task \"$taskName\" has been created for $machineName.",
                'target_role' => 'worker',
                'related_id'  => basename($result['name']),
                'is_read'     => false,
            ], $projectId);
        } else {
            $errorMessage = 'Failed to create task. Please try again.';
        }
    } else {
        $errorMessage = 'Task name and machine are required.';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'edit') {
    $docId         = $_POST['doc_id']        ?? '';
    $taskName      = trim($_POST['task_name']    ?? '');
    $machineName   = trim($_POST['machine_name'] ?? '');
    $lineInfo      = trim($_POST['line_info']     ?? '');
    $repeatType    = trim($_POST['repeat_type']  ?? 'once');
    $repeatDays    = $_POST['repeat_days']       ?? [];
    $selectedItems = $_POST['checklist_items']   ?? [];
    $isActive      = isset($_POST['is_active']) && $_POST['is_active'] === '1';
    if ($docId) {
        $repeatLabel = match($repeatType) {
            'daily'   => 'Every day',
            'weekly'  => 'Every week — ' . implode(', ', $repeatDays),
            'monthly' => 'Every month',
            default   => 'Only once',
        };
        $totalItems = count($selectedItems) > 0 ? count($selectedItems) : 6;
        $newStatus = trim($_POST['new_status'] ?? 'pending');
        $updateFields = [
            'repeat_type'     => $repeatType,
            'repeat_days'     => $repeatDays,
            'repeat_label'    => $repeatLabel,
            'time_label'      => $repeatLabel,
            'checklist_items' => $selectedItems,
            'checklist_total' => (int)$totalItems,
            'is_active'       => (bool)$isActive,
            'status'          => $newStatus,
        ];
        if ($newStatus === 'pending' || $newStatus === 'in_progress') {
            $updateFields['checklist_completed'] = 0;
        }
        if ($taskName)    $updateFields['task_name']    = $taskName;
        if ($machineName) $updateFields['machine_name'] = $machineName;
        if ($lineInfo)    $updateFields['line_info']    = $lineInfo;
        $result = firestorePatch('tasks', $docId, $updateFields, $projectId);
        if (isset($result['fields'])) {
            $successMessage = "Task updated successfully!";
        } else {
            $errorMessage = 'Failed to update task. ' . (isset($result['error']['message']) ? $result['error']['message'] : 'Unknown error.');
        }
    } else {
        $errorMessage = 'Missing task ID.';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete') {
    $docId = $_POST['doc_id'] ?? '';
    if ($docId) {
        firestoreDelete('tasks', $docId, $projectId);
        $successMessage = 'Task permanently deleted.';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_status') {
    $docId     = $_POST['doc_id']     ?? '';
    $newStatus = $_POST['new_status'] ?? '';
    if ($docId && $newStatus) {
        $updateFields = ['status' => $newStatus];
        if ($newStatus === 'pending' || $newStatus === 'in_progress') {
            $updateFields['checklist_completed'] = 0;
        }
        firestorePatch('tasks', $docId, $updateFields, $projectId);
        $successMessage = 'Task status updated to "' . ucfirst(str_replace('_', ' ', $newStatus)) . '".';
    }
}

$tasksData = firestoreGetCollection('tasks', $projectId);
$tasks     = $tasksData['documents'] ?? [];

$usersData   = firestoreGetCollection('users', $projectId);
$workerCache = [];
foreach ($usersData['documents'] ?? [] as $user) {
    $uid  = basename($user['name']);
    $name = $user['fields']['full_name']['stringValue'] ?? $uid;
    $workerCache[$uid] = $name;
}

$machinesData = firestoreGetCollection('machines', $projectId);
$machines     = [];
foreach ($machinesData['documents'] ?? [] as $machine) {
    $f      = $machine['fields'];
    $status = $f['status']['stringValue'] ?? 'active';
    if ($status === 'active') {
        $machines[] = [
            'name'     => $f['machine_name']['stringValue'] ?? '',
            'location' => $f['location']['stringValue']     ?? '',
        ];
    }
}
usort($machines, fn($a, $b) => strcmp($a['name'], $b['name']));

$checklistData  = firestoreGetCollection('checklists_template', $projectId);
$checklistItems = [];
foreach ($checklistData['documents'] ?? [] as $item) {
    $label     = $item['fields']['item_label']['stringValue']      ?? '';
    $recRaw    = $item['fields']['recommended_for']                ?? [];
    $recValues = [];
    if (isset($recRaw['arrayValue']['values'])) {
        $recValues = array_map(fn($v) => $v['stringValue'] ?? '', $recRaw['arrayValue']['values']);
    } elseif (isset($recRaw['stringValue']) && $recRaw['stringValue'] !== '') {
        $recValues = [$recRaw['stringValue']];
    }
    if ($label) {
        $checklistItems[] = ['label' => $label, 'recommended' => array_filter($recValues)];
    }
}
usort($checklistItems, fn($a, $b) => strcmp($a['label'], $b['label']));

$filterStatus = $_GET['status'] ?? 'all';
$fullName     = $_SESSION['full_name'] ?? 'Manager';
$role         = $_SESSION['role']      ?? 'manager';

$statusColors = [
    'overdue'     => ['bg' => '#FCEBEB', 'color' => '#A32D2D'],
    'in_progress' => ['bg' => '#E3EBF8', 'color' => '#1E3A5F'],
    'pending'     => ['bg' => '#FFF3DC', 'color' => '#854F0B'],
    'done'        => ['bg' => '#E1F5EE', 'color' => '#0F6E56'],
];

$daysOfWeek = ['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>MaintainPro - Tasks</title>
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
        <a href="tasks.php"      class="nav-item active">✅ Tasks</a>
        <a href="reports.php"    class="nav-item">📋 Reports</a>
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
            <h1>Tasks <span class="count-badge"><?= count($tasks) ?> total</span></h1>
            <p>Create and monitor maintenance tasks</p>
        </div>
        <button class="create-btn" onclick="openCreateModal()">＋ Create task</button>
    </div>

    <?php if ($successMessage): ?>
        <div class="success"><?= htmlspecialchars($successMessage) ?></div>
    <?php endif; ?>
    <?php if ($errorMessage): ?>
        <div class="error"><?= htmlspecialchars($errorMessage) ?></div>
    <?php endif; ?>

    <!-- Filter pills -->
    <div class="filter-pills">
        <?php
        $statusLabels = [
            'all'         => 'All',
            'overdue'     => 'Overdue',
            'in_progress' => 'In Progress',
            'pending'     => 'Pending',
            'done'        => 'Done',
        ];
        foreach ($statusLabels as $key => $label):
            $count = $key === 'all'
                ? count($tasks)
                : count(array_filter($tasks, fn($t) => ($t['fields']['status']['stringValue'] ?? '') === $key));
        ?>
            <a href="?status=<?= $key ?>" class="filter-pill <?= $filterStatus === $key ? 'active' : '' ?>">
                <?= $label ?> (<?= $count ?>)
            </a>
        <?php endforeach; ?>
    </div>

    <?php
    $filtered = $filterStatus === 'all'
        ? $tasks
        : array_filter($tasks, fn($t) => ($t['fields']['status']['stringValue'] ?? '') === $filterStatus);
    ?>

    <div class="card">
        <table>
            <thead>
                <tr>
                    <th>Task</th>
                    <th>Machine</th>
                    <th>Repeat</th>
                    <th>Created by · Date</th>
                    <th>Progress · Status</th>
                    <th>Active</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($filtered)): ?>
                    <tr><td colspan="7" class="empty">No tasks found for this filter.</td></tr>
                <?php else: ?>
                    <?php foreach ($filtered as $task): ?>
                        <?php
                        $f           = $task['fields'];
                        $docId       = basename($task['name']);
                        $taskName    = $f['task_name']['stringValue']     ?? ($f['machine_name']['stringValue'] ?? '-');
                        $machineName = $f['machine_name']['stringValue']  ?? '-';
                        $lineInfo    = $f['line_info']['stringValue']     ?? '';
                        $status      = $f['status']['stringValue']        ?? 'pending';
                        $repeatLabel = $f['repeat_label']['stringValue']  ?? ($f['time_label']['stringValue'] ?? '-');
                        $completed   = (int)($f['checklist_completed']['integerValue'] ?? 0);
                        $total       = (int)($f['checklist_total']['integerValue']     ?? 1);
                        $pct         = $total > 0 ? round(($completed / $total) * 100) : 0;
                        $createdBy   = $f['created_by']['stringValue']    ?? '';
                        $creatorName = $workerCache[$createdBy]           ?? 'Manager';
                        $createdAt   = $f['created_at']['timestampValue'] ?? '';
                        $createdDate = $createdAt ? date('j M Y', strtotime($createdAt)) : '—';
                        $isActive    = $f['is_active']['booleanValue']    ?? true;
                        $styleColors = $statusColors[$status]             ?? ['bg' => '#EEF2F8', 'color' => '#6B7A99'];
                        $repeatType  = $f['repeat_type']['stringValue']   ?? 'once';
                        $taskChecklistRaw    = $f['checklist_items']['arrayValue']['values'] ?? [];
                        $taskChecklistLabels = array_map(fn($v) => $v['stringValue'] ?? '', $taskChecklistRaw);
                        $taskChecklistJson   = json_encode($taskChecklistLabels);
                        $taskDaysRaw  = $f['repeat_days']['arrayValue']['values'] ?? [];
                        $taskDays     = array_map(fn($v) => $v['stringValue'] ?? '', $taskDaysRaw);
                        $taskDaysJson = json_encode($taskDays);
                        ?>
                        <tr>
                            <td><strong><?= htmlspecialchars($taskName) ?></strong></td>
                            <td>
                                <?= htmlspecialchars($machineName) ?>
                                <?php if ($lineInfo): ?>
                                    <div style="font-size:11px;color:#6B7A99;"><?= htmlspecialchars($lineInfo) ?></div>
                                <?php endif; ?>
                            </td>
                            <td><span class="repeat-badge"><?= htmlspecialchars($repeatLabel) ?></span></td>
                            <td>
                                <div style="font-size:12px;font-weight:500;"><?= htmlspecialchars($creatorName) ?></div>
                                <div style="font-size:11px;color:#6B7A99;"><?= htmlspecialchars($createdDate) ?></div>
                            </td>
                            <td>
                                <div class="progress-wrap">
                                    <div class="progress-fill" style="width:<?= $pct ?>%;background:<?= $styleColors['color'] ?>;"></div>
                                </div>
                                <div style="display:flex;align-items:center;gap:6px;margin-top:3px;">
                                    <span style="font-size:11px;color:#6B7A99;"><?= $completed ?>/<?= $total ?></span>
                                    <span class="pill" style="background:<?= $styleColors['bg'] ?>;color:<?= $styleColors['color'] ?>;">
                                        <?= ucfirst(str_replace('_', ' ', $status)) ?>
                                    </span>
                                </div>
                            </td>
                            <td>
                                <?php if ($isActive): ?>
                                    <span class="active-pill">Active</span>
                                <?php else: ?>
                                    <span class="inactive-pill">Inactive</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <button class="action-btn edit-btn"
                                    data-doc="<?= htmlspecialchars($docId) ?>"
                                    data-name="<?= htmlspecialchars($taskName) ?>"
                                    data-machine="<?= htmlspecialchars($machineName) ?>"
                                    data-line="<?= htmlspecialchars($lineInfo) ?>"
                                    data-repeat="<?= htmlspecialchars($repeatType) ?>"
                                    data-days="<?= htmlspecialchars($taskDaysJson) ?>"
                                    data-checklist="<?= htmlspecialchars($taskChecklistJson) ?>"
                                    data-active="<?= $isActive ? '1' : '0' ?>"
                                    data-status="<?= htmlspecialchars($status) ?>"
                                    onclick="openEditModalFromBtn(this)">Edit</button>
                                <button class="action-btn del-btn" onclick="openConfirmModal(
                                    '<?= htmlspecialchars($docId) ?>',
                                    '<?= htmlspecialchars(addslashes($taskName)) ?>'
                                )">Delete</button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- CREATE MODAL -->
<div class="modal-overlay" id="createModal" onclick="handleOverlay(event,'createModal')">
    <div class="modal">
        <div class="modal-header">
            <h2>Create new task</h2>
            <button class="modal-close" onclick="closeModal('createModal')">✕</button>
        </div>
        <form method="POST" id="createForm">
            <input type="hidden" name="action" value="create">
            <input type="hidden" name="line_info" id="c_line_info">
            <div class="form-group">
                <label class="fl">Task Name *</label>
                <input type="text" name="task_name" placeholder="e.g. Weekly Sewing Machine Cleaning" required>
            </div>
            <div class="form-group">
                <label class="fl">Machine *</label>
                <select name="machine_name" id="c_machine" required onchange="updateLine(this,'c_line_info')">
                    <option value="">Select a machine</option>
                    <?php foreach ($machines as $m): ?>
                        <option value="<?= htmlspecialchars($m['name']) ?>" data-location="<?= htmlspecialchars($m['location']) ?>">
                            <?= htmlspecialchars($m['name']) ?><?= $m['location'] ? ' (' . $m['location'] . ')' : '' ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label class="fl">Checklist for Task <span style="font-weight:400;text-transform:none;">(optional)</span></label>
                <?php if (!empty($checklistItems)): ?>
                    <div class="select-row">
                        <button type="button" class="select-btn" onclick="selectAllIn('c_picker')">Select all</button>
                        <button type="button" class="select-btn" onclick="clearAllIn('c_picker')">Clear all</button>
                    </div>
                    <div class="checklist-picker" id="c_picker">
                        <?php foreach ($checklistItems as $item): ?>
                            <label>
                                <input type="checkbox" name="checklist_items[]" value="<?= htmlspecialchars($item['label']) ?>">
                                <span style="flex:1;"><?= htmlspecialchars($item['label']) ?></span>
                                <?php if (!empty($item['recommended'])): ?>
                                    <span class="rec-tag">📍 <?= htmlspecialchars(implode(', ', array_slice($item['recommended'],0,1))) ?><?= count($item['recommended'])>1?'+'.( count($item['recommended'])-1):'' ?></span>
                                <?php endif; ?>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <div class="form-hint">Leave blank to use default fallback items.</div>
                <?php else: ?>
                    <p style="font-size:12px;color:#6B7A99;">No items yet. Ask Admin to add checklist items first.</p>
                <?php endif; ?>
            </div>
            <div class="form-group">
                <label class="fl">Repeat</label>
                <?php echo repeatOptionsHTML('c', $daysOfWeek); ?>
            </div>
            <div class="modal-footer">
                <button type="button" class="modal-cancel" onclick="closeModal('createModal')">Cancel</button>
                <button type="submit" class="modal-submit">Create task</button>
            </div>
        </form>
    </div>
</div>

<!-- EDIT MODAL -->
<div class="modal-overlay" id="editModal" onclick="handleOverlay(event,'editModal')">
    <div class="modal">
        <div class="modal-header">
            <h2>Edit task</h2>
            <button class="modal-close" onclick="closeModal('editModal')">✕</button>
        </div>
        <form method="POST" id="editForm">
            <input type="hidden" name="action" value="edit">
            <input type="hidden" name="doc_id" id="e_doc_id">
            <input type="hidden" name="line_info" id="e_line_info">
            <div class="form-group">
                <label class="fl">Task Name</label>
                <input type="text" name="task_name" id="e_task_name">
            </div>
            <div class="form-group">
                <label class="fl">Machine</label>
                <select name="machine_name" id="e_machine" onchange="updateLine(this,'e_line_info')">
                    <option value="">Select a machine</option>
                    <?php foreach ($machines as $m): ?>
                        <option value="<?= htmlspecialchars($m['name']) ?>" data-location="<?= htmlspecialchars($m['location']) ?>">
                            <?= htmlspecialchars($m['name']) ?><?= $m['location'] ? ' (' . $m['location'] . ')' : '' ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label class="fl">Checklist for Task <span style="font-weight:400;text-transform:none;">(optional)</span></label>
                <?php if (!empty($checklistItems)): ?>
                    <div class="select-row">
                        <button type="button" class="select-btn" onclick="selectAllIn('e_picker')">Select all</button>
                        <button type="button" class="select-btn" onclick="clearAllIn('e_picker')">Clear all</button>
                    </div>
                    <div class="checklist-picker" id="e_picker">
                        <?php foreach ($checklistItems as $item): ?>
                            <label>
                                <input type="checkbox" class="e_checklist_cb" name="checklist_items[]" value="<?= htmlspecialchars($item['label']) ?>">
                                <span style="flex:1;"><?= htmlspecialchars($item['label']) ?></span>
                                <?php if (!empty($item['recommended'])): ?>
                                    <span class="rec-tag">📍 <?= htmlspecialchars(implode(', ', array_slice($item['recommended'],0,1))) ?><?= count($item['recommended'])>1?'+'.(count($item['recommended'])-1):'' ?></span>
                                <?php endif; ?>
                            </label>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <p style="font-size:12px;color:#6B7A99;">No items yet.</p>
                <?php endif; ?>
            </div>
            <div class="form-group">
                <label class="fl">Repeat</label>
                <?php echo repeatOptionsHTML('e', $daysOfWeek); ?>
            </div>
            <div class="form-group">
                <label class="fl">Progress Status</label>
                <select name="new_status" id="e_status">
                    <option value="pending">Pending</option>
                    <option value="in_progress">In Progress</option>
                    <option value="overdue">Overdue</option>
                    <option value="done">Done</option>
                </select>
                <div class="form-hint">Changing back to Pending or In Progress will reset the checklist progress to 0.</div>
            </div>
            <div class="form-group">
                <label class="fl">Visibility</label>
                <div style="background:#F5F8FC;border:1.5px solid #D0D8E8;border-radius:8px;padding:12px;">
                    <div class="toggle-row">
                        <div class="toggle-label">
                            Active
                            <small>When active, workers can see and complete this task.</small>
                        </div>
                        <label class="toggle">
                            <input type="checkbox" name="is_active" id="e_is_active" value="1">
                            <span class="toggle-slider"></span>
                        </label>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="modal-cancel" onclick="closeModal('editModal')">Cancel</button>
                <button type="submit" class="modal-submit">Save changes</button>
            </div>
        </form>
    </div>
</div>

<!-- CONFIRM MODAL -->
<div class="modal-overlay" id="confirmModal" onclick="handleOverlay(event,'confirmModal')">
    <div class="modal modal-sm">
        <div class="confirm-body">
            <div class="confirm-icon">⚠️</div>
            <div class="confirm-title" id="confirm_title"></div>
            <div class="confirm-sub" id="confirm_sub"></div>
        </div>
        <div class="confirm-actions">
            <form method="POST" id="confirmDeleteForm">
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="doc_id" id="confirm_delete_id">
                <button type="submit" class="confirm-delete">🗑️ Delete permanently</button>
            </form>
            <button type="button" class="confirm-cancel" onclick="closeModal('confirmModal')">Cancel</button>
        </div>
    </div>
</div>

<?php
function repeatOptionsHTML($prefix, $days) {
    ob_start(); ?>
    <div class="repeat-options">
        <label class="repeat-option selected" onclick="selectRepeat(this,'<?= $prefix ?>','once')">
            <input type="radio" name="repeat_type" value="once" checked>
            <span class="repeat-option-label">Only once</span>
            <span class="repeat-option-sub">Single task</span>
        </label>
        <label class="repeat-option" onclick="selectRepeat(this,'<?= $prefix ?>','daily')">
            <input type="radio" name="repeat_type" value="daily">
            <span class="repeat-option-label">Every day</span>
            <span class="repeat-option-sub">Repeats daily</span>
        </label>
        <label class="repeat-option" onclick="selectRepeat(this,'<?= $prefix ?>','weekly')">
            <input type="radio" name="repeat_type" value="weekly">
            <span class="repeat-option-label">Every week</span>
            <span class="repeat-option-sub">Choose days</span>
        </label>
        <label class="repeat-option" onclick="selectRepeat(this,'<?= $prefix ?>','monthly')">
            <input type="radio" name="repeat_type" value="monthly">
            <span class="repeat-option-label">Every month</span>
            <span class="repeat-option-sub">Once per month</span>
        </label>
    </div>
    <div class="days-container" id="<?= $prefix ?>_days_container">
        <div style="font-size:11px;color:#6B7A99;margin:10px 0 6px;">Choose days of the week:</div>
        <div class="days-picker" id="<?= $prefix ?>_days_picker">
            <?php foreach ($days as $day): ?>
                <button type="button" class="day-btn" onclick="toggleDay(this,'<?= $prefix ?>')" data-day="<?= $day ?>"><?= substr($day,0,3) ?></button>
            <?php endforeach; ?>
        </div>
        <div id="<?= $prefix ?>_days_inputs"></div>
    </div>
    <?php
    return ob_get_clean();
}
?>

<script>
function openModal(id)  { document.getElementById(id).classList.add('open'); }
function closeModal(id) { document.getElementById(id).classList.remove('open'); }
function handleOverlay(e, id) { if (e.target === document.getElementById(id)) closeModal(id); }
function openCreateModal() { openModal('createModal'); }

function openEditModal(docId, taskName, machineName, lineInfo, repeatType, repeatDays, checklistLabels, isActive, status) {
    document.getElementById('e_doc_id').value      = docId;
    document.getElementById('e_task_name').value   = taskName;
    document.getElementById('e_line_info').value   = lineInfo;
    document.getElementById('e_is_active').checked = isActive;
    document.getElementById('e_status').value      = status;
    const mSel = document.getElementById('e_machine');
    for (let i = 0; i < mSel.options.length; i++) {
        if (mSel.options[i].value === machineName) { mSel.selectedIndex = i; break; }
    }
    document.querySelectorAll('.e_checklist_cb').forEach(cb => {
        cb.checked = checklistLabels.includes(cb.value);
    });
    const container = document.querySelector('#editModal');
    container.querySelectorAll('.repeat-option').forEach(o => o.classList.remove('selected'));
    const matchingOption = Array.from(container.querySelectorAll('.repeat-option input[type="radio"]')).find(r => r.value === repeatType);
    if (matchingOption) { matchingOption.parentElement.classList.add('selected'); matchingOption.checked = true; }
    const daysContainer = document.getElementById('e_days_container');
    if (repeatType === 'weekly') {
        daysContainer.classList.add('visible');
        document.querySelectorAll('#e_days_picker .day-btn').forEach(btn => {
            btn.classList.toggle('active', repeatDays.includes(btn.dataset.day));
        });
        updateDayInputs('e');
    } else {
        daysContainer.classList.remove('visible');
    }
    openModal('editModal');
}

function openConfirmModal(docId, taskName) {
    document.getElementById('confirm_delete_id').value   = docId;
    document.getElementById('confirm_title').textContent = taskName;
    document.getElementById('confirm_sub').textContent   = 'This will permanently delete the task and cannot be undone.';
    openModal('confirmModal');
}

function openEditModalFromBtn(btn) {
    const docId         = btn.dataset.doc;
    const taskName      = btn.dataset.name;
    const machineName   = btn.dataset.machine;
    const lineInfo      = btn.dataset.line;
    const repeatType    = btn.dataset.repeat;
    const isActive      = btn.dataset.active === '1';
    const status        = btn.dataset.status || 'pending';
    let repeatDays = [], checklistLabels = [];
    try { repeatDays      = JSON.parse(btn.dataset.days);      } catch(e) {}
    try { checklistLabels = JSON.parse(btn.dataset.checklist); } catch(e) {}
    openEditModal(docId, taskName, machineName, lineInfo, repeatType, repeatDays, checklistLabels, isActive, status);
}

function updateLine(select, targetId) {
    const option   = select.options[select.selectedIndex];
    const location = option.dataset.location || '';
    document.getElementById(targetId).value = location ? location + ' · Full cleaning' : '';
}

function selectAllIn(pickerId) { document.querySelectorAll('#' + pickerId + ' input[type="checkbox"]').forEach(cb => cb.checked = true); }
function clearAllIn(pickerId)  { document.querySelectorAll('#' + pickerId + ' input[type="checkbox"]').forEach(cb => cb.checked = false); }

function selectRepeat(el, prefix, type) {
    const container = el.closest('.form-group');
    container.querySelectorAll('.repeat-option').forEach(o => o.classList.remove('selected'));
    el.classList.add('selected');
    el.querySelector('input[type="radio"]').checked = true;
    const daysContainer = document.getElementById(prefix + '_days_container');
    if (type === 'weekly') {
        daysContainer.classList.add('visible');
    } else {
        daysContainer.classList.remove('visible');
        document.querySelectorAll('#' + prefix + '_days_picker .day-btn').forEach(b => b.classList.remove('active'));
        document.getElementById(prefix + '_days_inputs').innerHTML = '';
    }
}

function toggleDay(btn, prefix) { btn.classList.toggle('active'); updateDayInputs(prefix); }

function updateDayInputs(prefix) {
    const container = document.getElementById(prefix + '_days_inputs');
    container.innerHTML = '';
    document.querySelectorAll('#' + prefix + '_days_picker .day-btn.active').forEach(btn => {
        const input = document.createElement('input');
        input.type = 'hidden'; input.name = 'repeat_days[]'; input.value = btn.dataset.day;
        container.appendChild(input);
    });
}

<?php if ($errorMessage): ?>openCreateModal();<?php endif; ?>
</script>
</body>
</html>
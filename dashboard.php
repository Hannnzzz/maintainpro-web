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

$month = isset($_GET['month']) ? (int)$_GET['month'] : (int)date('n');
$year  = isset($_GET['year'])  ? (int)$_GET['year']  : (int)date('Y');
if ($month < 1)  { $month = 12; $year--; }
if ($month > 12) { $month = 1;  $year++; }

$monthName       = date('F', mktime(0,0,0,$month,1,$year));
$daysInMonth     = cal_days_in_month(CAL_GREGORIAN, $month, $year);
$firstDayOfMonth = (int)date('N', mktime(0,0,0,$month,1,$year));
$today           = date('Y-m-d');
$currentMonth    = date('n') == $month && date('Y') == $year;

$prevMonth = $month - 1; $prevYear = $year;
if ($prevMonth < 1)  { $prevMonth = 12; $prevYear--; }
$nextMonth = $month + 1; $nextYear = $year;
if ($nextMonth > 12) { $nextMonth = 1;  $nextYear++; }

$tasksData = firestoreGetCollection('tasks', $projectId);
$tasks     = $tasksData['documents'] ?? [];

$weeklyTaskDays = [];
$hasDailyTask   = false;
$reportDates    = [];

$reportsData = firestoreGetCollection('maintenance_reports', $projectId);
$reports     = $reportsData['documents'] ?? [];

foreach ($reports as $report) {
    $ts = $report['fields']['submitted_at']['timestampValue'] ?? '';
    if ($ts) {
        $date = date('Y-m-d', strtotime($ts));
        $reportDates[$date] = ($reportDates[$date] ?? 0) + 1;
    }
}

foreach ($tasks as $task) {
    $f          = $task['fields'];
    $repeatType = $f['repeat_type']['stringValue'] ?? 'once';
    $isActive   = $f['is_active']['booleanValue']  ?? true;
    if ($repeatType === 'weekly' && $isActive) {
        $daysRaw = $f['repeat_days']['arrayValue']['values'] ?? [];
        foreach ($daysRaw as $d) {
            $day = $d['stringValue'] ?? '';
            if ($day) $weeklyTaskDays[$day] = true;
        }
    }
}

foreach ($tasks as $task) {
    $f          = $task['fields'];
    $repeatType = $f['repeat_type']['stringValue'] ?? 'once';
    $isActive   = $f['is_active']['booleanValue']  ?? true;
    if ($repeatType === 'daily' && $isActive) {
        $hasDailyTask = true;
        break;
    }
}

$totalTasks   = count($tasks);
$overdueTasks = 0;
$pendingTasks = 0;
$doneTasks    = 0;
foreach ($tasks as $task) {
    $status = $task['fields']['status']['stringValue'] ?? '';
    if ($status === 'overdue')                              $overdueTasks++;
    if ($status === 'pending' || $status === 'in_progress') $pendingTasks++;
    if ($status === 'done')                                 $doneTasks++;
}

$pendingReports = 0;
foreach ($reports as $report) {
    if (($report['fields']['status']['stringValue'] ?? '') === 'pending_review') {
        $pendingReports++;
    }
}

$pendingList = array_filter($reports, fn($r) =>
    ($r['fields']['status']['stringValue'] ?? '') === 'pending_review'
);

$usersData   = firestoreGetCollection('users', $projectId);
$workerCache = [];
foreach ($usersData['documents'] ?? [] as $user) {
    $uid  = basename($user['name']);
    $name = $user['fields']['full_name']['stringValue'] ?? $uid;
    $workerCache[$uid] = $name;
}

$fullName = $_SESSION['full_name'] ?? 'Manager';
$role     = $_SESSION['role']      ?? 'manager';

function getDayName($year, $month, $day) {
    return date('l', mktime(0,0,0,$month,$day,$year));
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>MaintainPro - Dashboard</title>
    <link rel="stylesheet" href="style.css">
</head>
<body>

<div class="sidebar">
    <div class="sidebar-logo">
        <img src="logo.jpeg" alt="Logo" class="logo-img"
            onerror="this.style.display='none'">
        <div class="logo-text">
            <h2>MaintainPro</h2>
            <p>AR Legacy Sdn. Bhd.</p>
        </div>
    </div>
    <nav>
        <a href="dashboard.php" class="nav-item active">📊 Dashboard</a>
        <a href="tasks.php"     class="nav-item">✅ Tasks</a>
        <a href="reports.php"   class="nav-item">📋 Reports</a>
        <?php if ($role === 'admin'): ?>
        <a href="users.php"     class="nav-item">👥 Employees</a>
        <a href="machines.php"  class="nav-item">🔧 Machines</a>
        <a href="checklists.php"class="nav-item">📝 Checklists</a>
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
            <h1>Dashboard Overview</h1>
            <p id="dashboard-date"></p>
            <script>
            const _days   = ['Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'];
            const _months = ['January','February','March','April','May','June','July','August','September','October','November','December'];
            const _now    = new Date();
            document.getElementById('dashboard-date').textContent =
                `${_days[_now.getDay()]}, ${_now.getDate()} ${_months[_now.getMonth()]} ${_now.getFullYear()}`;
            </script>
        </div>
    </div>

    <!-- Metric cards -->
    <div class="metrics">
        <div class="metric-card">
            <div class="label">Total Tasks</div>
            <div class="value"><?= $totalTasks ?></div>
            <div class="sub">All active tasks</div>
        </div>
        <div class="metric-card danger">
            <div class="label">Overdue</div>
            <div class="value"><?= $overdueTasks ?></div>
            <div class="sub">Needs attention</div>
        </div>
        <div class="metric-card warning">
            <div class="label">Pending / In Progress</div>
            <div class="value"><?= $pendingTasks ?></div>
            <div class="sub">Currently active</div>
        </div>
        <div class="metric-card info">
            <div class="label">Reports to Review</div>
            <div class="value"><?= $pendingReports ?></div>
            <div class="sub">Awaiting approval</div>
        </div>
    </div>

    <div class="main-grid">
        <!-- Calendar -->
        <div class="calendar-card">
            <div class="cal-header">
                <div class="cal-title" id="cal-title"></div>
                <div class="cal-nav">
                    <button onclick="changeMonth(-1)">‹</button>
                    <button onclick="goToday()" id="today-btn" style="font-size:11px;width:auto;padding:0 10px;display:none;">Today</button>
                    <button onclick="changeMonth(1)">›</button>
                </div>
            </div>
            <div class="cal-grid" id="cal-grid"></div>
            <div class="legend">
                <div class="legend-item"><div class="legend-dot" style="background:#E1F5EE;border:1px solid #1D9E75;"></div>Report submitted</div>
                <div class="legend-item"><div class="legend-dot" style="background:#FCEBEB;border:1px solid #E24B4A;"></div>No report (missed)</div>
                <div class="legend-item"><div class="legend-dot" style="background:#EEEDFE;border:1px solid #534AB7;"></div>Report (unscheduled day)</div>
                <div class="legend-item"><div class="legend-dot" style="background:#F5F8FC;border:1px solid #D0D8E8;"></div>Upcoming scheduled</div>
                <div class="legend-item"><div class="legend-dot" style="background:#E3EBF8;border:1px solid #4A90D9;"></div>Today</div>
            </div>
        </div>

        <!-- Pending reports panel -->
        <div class="panel-card">
            <h3>
                Reports Pending Review
                <?php if ($pendingReports > 0): ?>
                    <span class="count-badge-red"><?= $pendingReports ?></span>
                <?php else: ?>
                    <span class="count-badge-green">All clear</span>
                <?php endif; ?>
            </h3>
            <?php if (empty($pendingList)): ?>
                <div class="empty-panel">
                    <p style="font-size:24px;margin-bottom:8px;">✅</p>
                    <p>No reports pending review.</p>
                    <p style="margin-top:4px;font-size:12px;">All submitted reports have been reviewed.</p>
                </div>
            <?php else: ?>
                <?php foreach ($pendingList as $report): ?>
                    <?php
                    $f           = $report['fields'];
                    $machineName = $f['machine_name']['stringValue'] ?? '-';
                    $lineInfo    = $f['line_info']['stringValue']    ?? '-';
                    $submittedBy = $f['submitted_by']['stringValue'] ?? '';
                    $submittedAt = $f['submitted_at']['timestampValue'] ?? '';
                    $workerName  = $workerCache[$submittedBy] ?? '-';
                    $dateFormatted = $submittedAt ? date('j M Y, g:i A', strtotime($submittedAt)) : '-';
                    $reportId    = basename($report['name'] ?? '');
                    ?>
                    <div class="report-item">
                        <div class="report-machine"><?= htmlspecialchars($machineName) ?></div>
                        <div class="report-meta">
                            By <?= htmlspecialchars($workerName) ?> · <?= htmlspecialchars($dateFormatted) ?>
                        </div>
                        <a href="report_detail.php?id=<?= urlencode($reportId) ?>" class="review-link">Review →</a>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
const reportDates    = <?= json_encode($reportDates) ?>;
const weeklyTaskDays = <?= json_encode(array_keys($weeklyTaskDays)) ?>;
const hasDailyTask   = <?= json_encode($hasDailyTask) ?>;

const todayDate = new Date();
const todayStr  = `${todayDate.getFullYear()}-${String(todayDate.getMonth()+1).padStart(2,'0')}-${String(todayDate.getDate()).padStart(2,'0')}`;

let curYear  = todayDate.getFullYear();
let curMonth = todayDate.getMonth();

const DAY_NAMES   = ['Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'];
const MONTH_NAMES = ['January','February','March','April','May','June','July','August','September','October','November','December'];

function pad(n) { return String(n).padStart(2, '0'); }
function dateStr(y, m, d) { return `${y}-${pad(m+1)}-${pad(d)}`; }
function getDayName(y, m, d) { return DAY_NAMES[new Date(y, m, d).getDay()]; }
function hasTask(dayName) { return hasDailyTask || weeklyTaskDays.includes(dayName); }

function render() {
    const isCurrentMonth = curYear === todayDate.getFullYear() && curMonth === todayDate.getMonth();
    document.getElementById('cal-title').textContent = `Maintenance Compliance — ${MONTH_NAMES[curMonth]} ${curYear}`;
    document.getElementById('today-btn').style.display = isCurrentMonth ? 'none' : 'flex';

    const grid = document.getElementById('cal-grid');
    grid.innerHTML = '';

    ['Mon','Tue','Wed','Thu','Fri','Sat','Sun'].forEach(dl => {
        const el = document.createElement('div');
        el.className = 'cal-day-label';
        el.textContent = dl;
        grid.appendChild(el);
    });

    const daysInMonth = new Date(curYear, curMonth + 1, 0).getDate();
    let firstDow = new Date(curYear, curMonth, 1).getDay();
    firstDow = firstDow === 0 ? 7 : firstDow;

    for (let e = 1; e < firstDow; e++) {
        const el = document.createElement('div');
        el.className = 'cal-day empty';
        grid.appendChild(el);
    }

    for (let d = 1; d <= daysInMonth; d++) {
        const ds        = dateStr(curYear, curMonth, d);
        const dayName   = getDayName(curYear, curMonth, d);
        const isPast    = ds < todayStr;
        const isToday   = ds === todayStr;
        const isFuture  = ds > todayStr;
        const taskToday = hasTask(dayName);
        const repCount  = reportDates[ds] || 0;

        let cls = 'cal-day ';
        let indicator = '';

        if (isToday) {
            cls += 'today';
            if (repCount > 0) indicator = `✅ ${repCount} report${repCount > 1 ? 's' : ''}`;
            else if (taskToday) indicator = '🔵 Today';
        } else if (isFuture && taskToday) {
            cls += 'future-scheduled';
            indicator = '📅 Scheduled';
        } else if (isFuture) {
            cls += 'normal';
        } else if (isPast && repCount > 0 && taskToday) {
            cls += 'compliant';
            indicator = `✅ ${repCount} report${repCount > 1 ? 's' : ''}`;
        } else if (isPast && repCount > 0 && !taskToday) {
            cls += 'submitted';
            indicator = `📋 ${repCount} report${repCount > 1 ? 's' : ''}`;
        } else if (isPast && taskToday && repCount === 0) {
            cls += 'non-compliant';
            indicator = '⚠️ No report';
        } else {
            cls += 'normal';
        }

        const cell = document.createElement('div');
        cell.className = cls;
        cell.innerHTML = `<div class="cal-date">${d}</div>${indicator ? `<div class="cal-indicator">${indicator}</div>` : ''}`;
        grid.appendChild(cell);
    }
}

function changeMonth(dir) {
    curMonth += dir;
    if (curMonth > 11) { curMonth = 0;  curYear++; }
    if (curMonth < 0)  { curMonth = 11; curYear--; }
    render();
}

function goToday() {
    curYear  = todayDate.getFullYear();
    curMonth = todayDate.getMonth();
    render();
}

render();
</script>
</body>
</html>
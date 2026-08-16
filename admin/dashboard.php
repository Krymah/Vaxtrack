<?php
// admin/dashboard.php - Full-width dashboard with patient requests
require_once '../includes/config.php';
require_once '../includes/functions.php';

// Check authentication
if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    header('Location: index.php');
    exit;
}

// Check session timeout
if (isset($_SESSION['login_time']) && (time() - $_SESSION['login_time'] > SESSION_TIMEOUT)) {
    session_destroy();
    header('Location: index.php?timeout=1');
    exit;
}

$_SESSION['login_time'] = time();

$db = Database::getInstance()->getConnection();

function getRequestStatusLabel($status) {
    $status = strtolower((string) $status);
    switch ($status) {
        case 'approved':
            return 'Accepted';
        case 'completed':
            return 'Completed';
        case 'rejected':
            return 'Rejected';
        case 'pending':
            return 'Pending';
        default:
            return ucfirst($status);
    }
}

// Get dashboard stats
$stats = getDashboardStats();

// Get pending patient requests
$pending_requests = $db->query("SELECT COUNT(*) as count FROM patient_requests WHERE status = 'pending'")->fetch_assoc()['count'] ?? 0;

// Get total appointments
$total_appointments = $db->query("SELECT COUNT(*) as count FROM patient_requests")->fetch_assoc()['count'] ?? 0;

// Get completed this month
$completed_month = $db->query("SELECT COUNT(*) as count FROM patient_requests WHERE status = 'completed' AND MONTH(created_at) = MONTH(CURDATE())")->fetch_assoc()['count'] ?? 0;

// Get total visitors
$total_visitors = $db->query("SELECT COUNT(DISTINCT visitor_id) as count FROM visitors")->fetch_assoc()['count'] ?? 0;

// Get recent patient requests
$recent_requests = $db->query("
    SELECT pr.*, p.name as patient_name, p.phone as patient_phone 
    FROM patient_requests pr
    JOIN patients p ON pr.patient_id = p.id
    ORDER BY pr.created_at DESC 
    LIMIT 6
")->fetch_all(MYSQLI_ASSOC);

// ============================================================
// CHART DATA
// ============================================================

// 1) BAR CHART - current stock level per vaccine
$vaccine_stock_rows = $db->query("SELECT name, stock FROM vaccines ORDER BY stock DESC")->fetch_all(MYSQLI_ASSOC);
$chart_vaccine_names = array_column($vaccine_stock_rows, 'name');
$chart_vaccine_stock = array_map('intval', array_column($vaccine_stock_rows, 'stock'));

// 2) PIE CHART - vaccine demand (most requested vaccines, all-time)
$vaccine_demand_rows = $db->query("
    SELECT vaccine, COUNT(*) as total
    FROM patient_requests
    GROUP BY vaccine
    ORDER BY total DESC
")->fetch_all(MYSQLI_ASSOC);
$chart_demand_labels = array_column($vaccine_demand_rows, 'vaccine');
$chart_demand_totals = array_map('intval', array_column($vaccine_demand_rows, 'total'));
$top_demand_vaccine = $chart_demand_labels[0] ?? null;
$top_demand_count = $chart_demand_totals[0] ?? 0;

// 3) LINE CHART - appointment request trend, last 14 days
$trend_rows = $db->query("
    SELECT DATE(created_at) as d, COUNT(*) as total
    FROM patient_requests
    WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL 13 DAY)
    GROUP BY DATE(created_at)
    ORDER BY d ASC
")->fetch_all(MYSQLI_ASSOC);

$trend_map = [];
foreach ($trend_rows as $row) {
    $trend_map[$row['d']] = (int) $row['total'];
}
$chart_trend_labels = [];
$chart_trend_totals = [];
for ($i = 13; $i >= 0; $i--) {
    $day = date('Y-m-d', strtotime("-$i days"));
    $chart_trend_labels[] = date('M d', strtotime($day));
    $chart_trend_totals[] = $trend_map[$day] ?? 0;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Admin Dashboard · VaxTrack</title>
    <link rel="preconnect" href="https://fonts.googleapis.com" />
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
    <link href="https://fonts.googleapis.com/css2?family=Syne:wght@700;800&family=DM+Sans:wght@400;500;600;700&display=swap" rel="stylesheet" />
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css" rel="stylesheet" />
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js"></script>
    <style>
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
        :root {
            --bg: #0D1117;
            --bg-card: rgba(255,255,255,0.03);
            --border: rgba(255,255,255,0.06);
            --teal: #00C9A7;
            --teal-dim: rgba(0,201,167,0.08);
            --teal-border: rgba(0,201,167,0.12);
            --white: #FFFFFF;
            --muted: rgba(255,255,255,0.4);
            --text: rgba(255,255,255,0.85);
            --red: #FF4D6D;
            --red-dim: rgba(255,77,109,0.08);
            --blue: #4B7BFF;
            --blue-dim: rgba(75,123,255,0.08);
            --amber: #F59E0B;
            --amber-dim: rgba(245,158,11,0.08);
            --green: #10B981;
            --green-dim: rgba(16,185,129,0.08);
            --purple: #8B5CF6;
            --purple-dim: rgba(139,92,246,0.08);
        }
        html, body {
            height: 100%;
            background: var(--bg);
            color: var(--text);
            font-family: 'DM Sans', sans-serif;
            font-weight: 400;
            font-size: 15px;
            line-height: 1.5;
        }
        body {
            min-height: 100vh;
            background: var(--bg);
            padding: 0;
            display: flex;
        }
        .sidebar {
            width: 240px;
            min-height: 100vh;
            background: #0B1016;
            border-right: 1px solid var(--border);
            padding: 18px 12px;
            position: fixed;
            top: 0;
            left: 0;
            bottom: 0;
            display: flex;
            flex-direction: column;
            gap: 8px;
        }
        .sidebar-brand {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 10px 10px 14px;
            border-bottom: 1px solid var(--border);
            margin-bottom: 8px;
        }
        .sidebar-brand .logo {
            font-family: 'Syne', sans-serif;
            font-size: 24px;
            font-weight: 800;
            color: var(--white);
            letter-spacing: -0.02em;
        }
        .sidebar-brand .logo em {
            font-style: normal;
            color: var(--teal);
        }
        .sidebar-brand .badge {
            background: var(--teal-dim);
            color: var(--teal);
            font-size: 11px;
            font-weight: 600;
            padding: 4px 10px;
            border-radius: 20px;
            border: 1px solid var(--teal-border);
        }
        .sidebar-nav {
            display: flex;
            flex-direction: column;
            gap: 6px;
        }
        .sidebar .nav-link {
            color: var(--muted);
            text-decoration: none;
            font-size: 13px;
            font-weight: 500;
            padding: 10px 12px;
            border-radius: 8px;
            transition: all 0.2s;
            display: inline-flex;
            align-items: center;
            gap: 8px;
        }
        .sidebar .nav-link:hover {
            background: var(--bg-card);
            color: var(--white);
        }
        .sidebar .nav-link.active {
            background: var(--teal-dim);
            color: var(--teal);
        }
        .sidebar .monitor-btn {
            background: var(--purple-dim) !important;
            color: var(--purple) !important;
            border: 1px solid rgba(139,92,246,0.15) !important;
        }
        .sidebar .monitor-btn:hover {
            background: rgba(139,92,246,0.15) !important;
            color: #A78BFA !important;
        }
        .sidebar .monitor-btn i {
            color: var(--purple);
        }
        .sidebar-footer {
            margin-top: auto;
            display: flex;
            flex-direction: column;
            gap: 8px;
            padding-top: 8px;
            border-top: 1px solid var(--border);
        }
        .sidebar .user-badge {
            display: flex;
            align-items: center;
            gap: 8px;
            padding: 8px 10px;
            background: var(--bg-card);
            border-radius: 8px;
            border: 1px solid var(--border);
        }
        .sidebar .user-badge i {
            color: var(--teal);
            font-size: 16px;
        }
        .sidebar .user-badge span {
            color: var(--muted);
            font-size: 13px;
            font-weight: 500;
        }
        .sidebar .logout-btn {
            background: var(--red-dim);
            color: var(--red);
            border: 1px solid rgba(255,77,109,0.12);
            padding: 8px 12px;
            border-radius: 8px;
            text-decoration: none;
            font-size: 13px;
            font-weight: 500;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            transition: all 0.2s;
        }
        .sidebar .logout-btn:hover {
            background: rgba(255,77,109,0.15);
        }
        .app {
            max-width: 100%;
            margin: 0;
            margin-left: 240px;
            padding: 20px 24px 40px;
            width: calc(100% - 240px);
        }
        .welcome {
            margin-bottom: 24px;
        }
        .welcome h1 {
            font-family: 'Syne', sans-serif;
            font-size: 28px;
            font-weight: 700;
            color: var(--white);
            letter-spacing: -0.02em;
            margin-bottom: 4px;
        }
        .welcome h1 span { color: var(--teal); }
        .welcome p {
            color: var(--muted);
            font-size: 14px;
        }
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(5, 1fr);
            gap: 14px;
            margin-bottom: 24px;
        }
        .stat-card {
            background: var(--bg-card);
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 18px 20px;
            transition: border-color 0.2s;
        }
        .stat-card:hover {
            border-color: rgba(255,255,255,0.1);
        }
        .stat-card .num {
            font-family: 'Syne', sans-serif;
            font-size: 30px;
            font-weight: 700;
            color: var(--white);
            line-height: 1.2;
        }
        .stat-card .label {
            font-size: 13px;
            color: var(--muted);
            font-weight: 500;
            margin-top: 2px;
        }
        .stat-card .num.purple { color: var(--purple); }
        .stat-card .num.amber { color: var(--amber); }
        .stat-card .num.blue { color: var(--blue); }
        .stat-card .num.green { color: var(--green); }
        .stat-card .num.teal { color: var(--teal); }

        /* ── CHARTS SECTION ── */
        .charts-section {
            margin-bottom: 24px;
        }
        .charts-section-title {
            font-family: 'Syne', sans-serif;
            font-size: 16px;
            font-weight: 700;
            color: var(--white);
            display: flex;
            align-items: center;
            gap: 8px;
            margin-bottom: 12px;
        }
        .charts-section-title i { color: var(--teal); }
        .charts-grid {
            display: grid;
            grid-template-columns: 1.2fr 1fr;
            gap: 14px;
        }
        .charts-grid-bottom {
            display: grid;
            grid-template-columns: 1fr;
            gap: 14px;
            margin-top: 14px;
        }
        .chart-card {
            background: var(--bg-card);
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 16px 18px;
            /* Prevents the canvas from stretching the card */
            display: flex;
            flex-direction: column;
            min-width: 0;
        }
        .chart-card .chart-head {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 10px;
            gap: 8px;
        }
        .chart-card .chart-head h4 {
            font-size: 14px;
            font-weight: 700;
            color: var(--white);
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .chart-card .chart-head h4 i { font-size: 14px; }
        .chart-card .chart-note {
            font-size: 11px;
            color: var(--muted);
            font-weight: 500;
        }
        .chart-highlight {
            background: var(--teal-dim);
            color: var(--teal);
            border: 1px solid var(--teal-border);
            font-size: 11px;
            font-weight: 600;
            padding: 3px 10px;
            border-radius: 20px;
            white-space: nowrap;
        }
        /* Fixed-height chart container: canvas is locked inside this box
           and cannot stretch the card no matter how much data it has */
        .chart-box {
            position: relative;
            width: 100%;
            height: 260px;
            overflow: hidden;
        }
        .chart-box canvas {
            width: 100% !important;
            height: 100% !important;
        }
        .chart-empty {
            height: 260px;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-direction: column;
            color: var(--muted);
            gap: 8px;
            font-size: 13px;
        }
        .chart-empty i { font-size: 26px; opacity: 0.2; }

        .table-card {
            background: var(--bg-card);
            border: 1px solid var(--border);
            border-radius: 12px;
            overflow: hidden;
        }
        .table-card .card-header {
            padding: 14px 20px;
            border-bottom: 1px solid var(--border);
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
        }
        .table-card .card-header h3 {
            font-family: 'Syne', sans-serif;
            font-size: 16px;
            font-weight: 700;
            color: var(--white);
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .table-card .card-header h3 i { color: var(--teal); }
        .table-card .card-header a {
            color: var(--teal);
            text-decoration: none;
            font-size: 13px;
            font-weight: 500;
            transition: color 0.2s;
        }
        .table-card .card-header a:hover { color: #00b89a; }
        .table-responsive { overflow-x: auto; }
        .table-card table {
            width: 100%;
            border-collapse: collapse;
            font-size: 14px;
        }
        .table-card th {
            text-align: left;
            padding: 10px 16px;
            color: var(--muted);
            font-weight: 600;
            font-size: 11px;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            border-bottom: 1px solid var(--border);
        }
        .table-card td {
            padding: 10px 16px;
            border-bottom: 1px solid var(--border);
            color: var(--text);
        }
        .table-card tr:last-child td { border-bottom: none; }
        .table-card tr:hover td {
            background: rgba(255,255,255,0.015);
        }
        .status-badge {
            padding: 3px 12px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 600;
            display: inline-block;
        }
        .status-pending { background: var(--amber-dim); color: var(--amber); }
        .status-approved { background: var(--blue-dim); color: var(--blue); }
        .status-completed { background: var(--green-dim); color: var(--green); }
        .status-rejected { background: var(--red-dim); color: var(--red); }
        .empty-state {
            text-align: center;
            padding: 40px 20px;
            color: var(--muted);
        }
        .empty-state i {
            font-size: 36px;
            opacity: 0.15;
            display: block;
            margin-bottom: 10px;
        }
        @media (max-width: 1200px) {
            .charts-grid { grid-template-columns: 1fr; }
        }
        @media (max-width: 1024px) {
            .stats-grid { grid-template-columns: repeat(3, 1fr); }
            .sidebar { width: 210px; }
            .app { margin-left: 210px; width: calc(100% - 210px); padding: 20px 20px 30px; }
        }
        @media (max-width: 768px) {
            body { display: block; }
            .sidebar {
                position: static;
                width: 100%;
                min-height: auto;
                border-right: none;
                border-bottom: 1px solid var(--border);
            }
            .sidebar-nav { flex-direction: row; flex-wrap: wrap; }
            .sidebar .nav-link { padding: 8px 10px; }
            .stats-grid { grid-template-columns: repeat(2, 1fr); }
            .app { margin-left: 0; width: 100%; padding: 16px 16px 24px; }
            .welcome h1 { font-size: 24px; }
            .sidebar-brand .logo { font-size: 20px; }
            .chart-box { height: 220px; }
            .chart-empty { height: 220px; }
        }
        @media (max-width: 480px) {
            .stats-grid { grid-template-columns: 1fr; }
            .sidebar .nav-link { font-size: 12px; padding: 6px 10px; }
            .app { padding: 12px 12px 20px; }
            .table-card th, .table-card td { padding: 8px 10px; font-size: 12px; }
            .chart-box { height: 200px; }
            .chart-empty { height: 200px; }
        }
        @media (prefers-reduced-motion: reduce) {
            * { animation: none !important; transition: none !important; }
        }
    </style>
</head>
<body>
<aside class="sidebar">
    <div class="sidebar-brand">
        <span class="logo">Vax<em>Track</em></span>
        <span class="badge">Admin</span>
    </div>
    <nav class="sidebar-nav">
        <a href="dashboard.php" class="nav-link active"><i class="bi bi-grid-fill"></i> Dashboard</a>
        <a href="schedule.php" class="nav-link"><i class="bi bi-calendar-check"></i> Schedule</a>
        <a href="patients.php" class="nav-link"><i class="bi bi-people"></i> Patients</a>
        <a href="vaccines.php" class="nav-link"><i class="bi bi-capsule"></i> Vaccines</a>
        <a href="monitor.php" class="nav-link monitor-btn"><i class="bi bi-geo-alt"></i> Monitor</a>
    </nav>
    <div class="sidebar-footer">
        <div class="user-badge">
            <i class="bi bi-person-circle"></i>
            <span><?= htmlspecialchars($_SESSION['admin_username']) ?></span>
        </div>
        <a href="logout.php" class="logout-btn"><i class="bi bi-box-arrow-right"></i> Logout</a>
    </div>
</aside>
<div class="app">

    <!-- Welcome -->
    <div class="welcome">
        <h1>Welcome back, <span><?= htmlspecialchars($_SESSION['admin_username']) ?></span> 👋</h1>
        <p>Manage patients, vaccines, and appointment requests from one place.</p>
    </div>

    <!-- Stats -->
    <div class="stats-grid">
        <div class="stat-card">
            <div class="num teal"><?= $stats['total_patients'] ?? 0 ?></div>
            <div class="label">Total Patients</div>
        </div>
        <div class="stat-card">
            <div class="num amber"><?= $pending_requests ?></div>
            <div class="label">Pending Requests</div>
        </div>
        <div class="stat-card">
            <div class="num blue"><?= $total_appointments ?></div>
            <div class="label">Total Appointments</div>
        </div>
        <div class="stat-card">
            <div class="num green"><?= $completed_month ?></div>
            <div class="label">Completed This Month</div>
        </div>
        <div class="stat-card">
            <div class="num purple"><?= $total_visitors ?></div>
            <div class="label">Total Visitors</div>
        </div>
    </div>

    <!-- Charts -->
    <div class="charts-section">
        <div class="charts-section-title"><i class="bi bi-bar-chart-line"></i> Vaccine Insights</div>

        <div class="charts-grid">
            <!-- Bar Chart: Stock per vaccine -->
            <div class="chart-card">
                <div class="chart-head">
                    <h4><i class="bi bi-bar-chart" style="color:var(--blue);"></i> Current Stock by Vaccine</h4>
                    <span class="chart-note">from Vaccines</span>
                </div>
                <?php if (count($chart_vaccine_names) > 0): ?>
                    <div class="chart-box">
                        <canvas id="stockBarChart"></canvas>
                    </div>
                <?php else: ?>
                    <div class="chart-empty">
                        <i class="bi bi-capsule"></i>
                        <span>No vaccine records yet</span>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Pie Chart: Vaccine demand -->
            <div class="chart-card">
                <div class="chart-head">
                    <h4><i class="bi bi-pie-chart" style="color:var(--purple);"></i> Vaccine Demand</h4>
                    <?php if ($top_demand_vaccine): ?>
                        <span class="chart-highlight"><?= htmlspecialchars($top_demand_vaccine) ?> is most in demand</span>
                    <?php endif; ?>
                </div>
                <?php if (count($chart_demand_labels) > 0): ?>
                    <div class="chart-box">
                        <canvas id="demandPieChart"></canvas>
                    </div>
                <?php else: ?>
                    <div class="chart-empty">
                        <i class="bi bi-pie-chart"></i>
                        <span>No requests yet to determine demand</span>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="charts-grid-bottom">
            <!-- Line Chart: Requests trend -->
            <div class="chart-card">
                <div class="chart-head">
                    <h4><i class="bi bi-graph-up" style="color:var(--teal);"></i> Appointment Requests Trend (Last 14 Days)</h4>
                    <span class="chart-note">from Patient Requests</span>
                </div>
                <div class="chart-box">
                    <canvas id="trendLineChart"></canvas>
                </div>
            </div>
        </div>
    </div>

    <!-- Recent Requests -->
    <div class="table-card">
        <div class="card-header">
            <h3><i class="bi bi-clock-history"></i> Recent Patient Requests</h3>
            <a href="schedule.php">View all →</a>
        </div>
        <div class="table-responsive">
            <?php if (count($recent_requests) > 0): ?>
            <table>
                <thead>
                    <tr>
                        <th>Patient</th>
                        <th>Vaccine</th>
                        <th>Dose</th>
                        <th>Date</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($recent_requests as $req): ?>
                    <tr>
                        <td><strong><?= htmlspecialchars($req['patient_name']) ?></strong></td>
                        <td><?= htmlspecialchars($req['vaccine']) ?></td>
                        <td><?= htmlspecialchars($req['dose']) ?></td>
                        <td><?= date('M d, Y', strtotime($req['request_date'])) ?></td>
                        <td><span class="status-badge status-<?= $req['status'] ?>"><?= htmlspecialchars(getRequestStatusLabel($req['status'])) ?></span></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php else: ?>
            <div class="empty-state">
                <i class="bi bi-inbox"></i>
                <p>No requests yet</p>
            </div>
            <?php endif; ?>
        </div>
    </div>

</div>

<script>
// Data passed from PHP
const vaccineNames   = <?= json_encode($chart_vaccine_names) ?>;
const vaccineStock    = <?= json_encode($chart_vaccine_stock) ?>;
const demandLabels    = <?= json_encode($chart_demand_labels) ?>;
const demandTotals    = <?= json_encode($chart_demand_totals) ?>;
const trendLabels     = <?= json_encode($chart_trend_labels) ?>;
const trendTotals     = <?= json_encode($chart_trend_totals) ?>;

// Shared Chart.js defaults so text is readable on the dark theme
Chart.defaults.color = 'rgba(255,255,255,0.55)';
Chart.defaults.font.family = "'DM Sans', sans-serif";
Chart.defaults.font.size = 11;

const gridColor = 'rgba(255,255,255,0.06)';
const palette = ['#00C9A7', '#4B7BFF', '#F59E0B', '#8B5CF6', '#FF4D6D', '#10B981', '#38BDF8', '#F472B6'];

// ── BAR CHART: Stock by Vaccine ──
if (document.getElementById('stockBarChart')) {
    new Chart(document.getElementById('stockBarChart'), {
        type: 'bar',
        data: {
            labels: vaccineNames,
            datasets: [{
                label: 'Stock',
                data: vaccineStock,
                backgroundColor: 'rgba(75,123,255,0.55)',
                borderColor: '#4B7BFF',
                borderWidth: 1,
                borderRadius: 6,
                maxBarThickness: 42
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            animation: { duration: 400 },
            plugins: {
                legend: { display: false },
                tooltip: {
                    callbacks: {
                        label: (ctx) => ` ${ctx.parsed.y} units in stock`
                    }
                }
            },
            scales: {
                x: { grid: { display: false }, ticks: { autoSkip: false, maxRotation: 30, minRotation: 0 } },
                y: { beginAtZero: true, grid: { color: gridColor }, ticks: { precision: 0 } }
            }
        }
    });
}

// ── PIE CHART: Vaccine Demand ──
if (document.getElementById('demandPieChart')) {
    new Chart(document.getElementById('demandPieChart'), {
        type: 'pie',
        data: {
            labels: demandLabels,
            datasets: [{
                data: demandTotals,
                backgroundColor: palette,
                borderColor: '#0D1117',
                borderWidth: 2
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            animation: { duration: 400 },
            plugins: {
                legend: {
                    position: 'right',
                    labels: { boxWidth: 10, padding: 10 }
                },
                tooltip: {
                    callbacks: {
                        label: (ctx) => {
                            const total = demandTotals.reduce((a, b) => a + b, 0);
                            const pct = total ? Math.round((ctx.parsed / total) * 100) : 0;
                            return ` ${ctx.label}: ${ctx.parsed} requests (${pct}%)`;
                        }
                    }
                }
            }
        }
    });
}

// ── LINE CHART: Requests Trend ──
if (document.getElementById('trendLineChart')) {
    new Chart(document.getElementById('trendLineChart'), {
        type: 'line',
        data: {
            labels: trendLabels,
            datasets: [{
                label: 'Requests',
                data: trendTotals,
                borderColor: '#00C9A7',
                backgroundColor: 'rgba(0,201,167,0.12)',
                pointBackgroundColor: '#00C9A7',
                pointRadius: 3,
                pointHoverRadius: 5,
                tension: 0.35,
                fill: true,
                borderWidth: 2
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            animation: { duration: 400 },
            plugins: {
                legend: { display: false },
                tooltip: {
                    callbacks: {
                        label: (ctx) => ` ${ctx.parsed.y} request(s)`
                    }
                }
            },
            scales: {
                x: { grid: { display: false }, ticks: { maxRotation: 0, autoSkip: true, maxTicksLimit: 10 } },
                y: { beginAtZero: true, grid: { color: gridColor }, ticks: { precision: 0 } }
            }
        }
    });
}
</script>
</body>
</html>
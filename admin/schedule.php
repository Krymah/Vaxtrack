<?php
// admin/schedule.php - Vaccination records
require_once '../includes/config.php';
require_once '../includes/functions.php';

// Check authentication
if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    header('Location: index.php');
    exit;
}

$db = Database::getInstance()->getConnection();
ensurePatientExtraColumns($db);

function getScheduleStatusLabel($status) {
    $status = strtolower((string) $status);
    switch ($status) {
        case 'approved':
            return 'Accepted';
        case 'completed':
            return 'Completed';
        case 'rejected':
            return 'Rejected';
        case 'pending':
        default:
            return 'Pending';
    }
}

// Get filter parameters
$search = $_GET['search'] ?? '';
$vaccine_filter = $_GET['vaccine'] ?? '';

$where_clause = "WHERE 1=1";
$params = [];
$types = "";

if (!empty($search)) {
    $where_clause .= " AND (p.name LIKE ? OR p.phone LIKE ?)";
    $search_param = "%$search%";
    $params[] = $search_param;
    $params[] = $search_param;
    $types .= "ss";
}

if (!empty($vaccine_filter) && $vaccine_filter !== 'all') {
    $where_clause .= " AND v.id = ?";
    $params[] = intval($vaccine_filter);
    $types .= "i";
}

$sql = "
    SELECT pv.id, pv.patient_id, pv.dose_number, pv.administered_date, pv.next_dose_date, pv.status,
           p.name AS patient_name, p.phone AS patient_phone, p.email AS patient_email,
           p.archived_to_schedule, p.archived_at, p.latitude, p.longitude,
           v.name AS vaccine_name, v.id AS vaccine_id,
           s.schedule_date AS upcoming_schedule, s.status AS schedule_status
    FROM patient_vaccines pv
    JOIN patients p ON pv.patient_id = p.id
    JOIN vaccines v ON pv.vaccine_id = v.id
    LEFT JOIN schedules s ON s.patient_id = pv.patient_id AND s.vaccine_id = pv.vaccine_id AND s.dose_number = pv.dose_number + 1 AND s.status = 'scheduled'
    $where_clause
    ORDER BY pv.administered_date DESC, pv.id DESC
";

$stmt = $db->prepare($sql);
if (!empty($params)) {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$records = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

$request_stmt = $db->query("SELECT pr.id AS request_id, pr.patient_id, pr.vaccine, pr.dose, pr.request_date, pr.scheduled_date, pr.status, pr.administered_date, p.name AS patient_name, p.phone AS patient_phone, p.email AS patient_email, p.archived_to_schedule, p.archived_at FROM patient_requests pr JOIN patients p ON pr.patient_id = p.id WHERE pr.status IN ('pending','approved','completed') ORDER BY pr.created_at DESC");
if ($request_stmt) {
    while ($row = $request_stmt->fetch_assoc()) {
        $records[] = [
            'id' => $row['request_id'],
            'patient_id' => (int) $row['patient_id'],
            'dose_number' => 0,
            'administered_date' => $row['administered_date'] ?? $row['request_date'],
            'next_dose_date' => $row['scheduled_date'],
            'status' => $row['status'],
            'patient_name' => $row['patient_name'],
            'patient_phone' => $row['patient_phone'],
            'patient_email' => $row['patient_email'],
            'archived_to_schedule' => $row['archived_to_schedule'],
            'archived_at' => $row['archived_at'],
            'vaccine_name' => $row['vaccine'],
            'vaccine_id' => null,
            'upcoming_schedule' => $row['scheduled_date'],
            'schedule_status' => null,
            'record_type' => 'request',
            'row_kind' => 'pending_request'
        ];
    }
}

$archive_patients = [];
$archive_patient_stmt = $db->query("SELECT id, name, phone, email, archived_at FROM patients WHERE archived_to_schedule = 1 ORDER BY archived_at DESC, id DESC");
if ($archive_patient_stmt) {
    while ($archive_row = $archive_patient_stmt->fetch_assoc()) {
        $archive_patients[] = [
            'patient_id' => (int) $archive_row['id'],
            'patient_name' => $archive_row['name'],
            'patient_phone' => $archive_row['phone'] ?? '',
            'patient_email' => $archive_row['email'] ?? '',
            'archived_at' => $archive_row['archived_at'] ?? null,
        ];
    }
}

if (empty($archive_patients)) {
    foreach ($records as $rec) {
        if (!empty($rec['archived_to_schedule'])) {
            $archive_patients[] = [
                'patient_id' => (int) ($rec['patient_id'] ?? 0),
                'patient_name' => $rec['patient_name'] ?? 'Patient',
                'patient_phone' => $rec['patient_phone'] ?? '',
                'patient_email' => $rec['patient_email'] ?? '',
                'archived_at' => $rec['archived_at'] ?? null,
            ];
        }
    }
}

$vaccines_list = $db->query("SELECT id, name FROM vaccines ORDER BY name")->fetch_all(MYSQLI_ASSOC);

$total_records = count($records);
$total_patients = $db->query("SELECT COUNT(DISTINCT patient_id) as c FROM patient_vaccines")->fetch_assoc()['c'] ?? 0;
$upcoming_count = $db->query("SELECT COUNT(*) as c FROM schedules WHERE schedule_date >= CURDATE() AND status = 'scheduled'")->fetch_assoc()['c'] ?? 0;
$completed_doses = $db->query("SELECT COUNT(*) as c FROM patient_vaccines")->fetch_assoc()['c'] ?? 0;
$archived_count = $db->query("SELECT COUNT(*) as c FROM patients WHERE archived_to_schedule = 1")->fetch_assoc()['c'] ?? 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Vaccination Records · VaxTrack</title>
    <link rel="preconnect" href="https://fonts.googleapis.com" />
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
    <link href="https://fonts.googleapis.com/css2?family=Syne:wght@700;800&family=DM+Sans:wght@400;500;600;700&display=swap" rel="stylesheet" />
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css" rel="stylesheet" />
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
            --purple: #A855F7;
            --purple-dim: rgba(168,85,247,0.08);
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
        .sidebar-brand .logo em { font-style: normal; color: var(--teal); }
        .sidebar-brand .badge {
            background: var(--teal-dim);
            color: var(--teal);
            font-size: 11px;
            font-weight: 600;
            padding: 4px 10px;
            border-radius: 20px;
            border: 1px solid var(--teal-border);
        }
        .sidebar-nav { display: flex; flex-direction: column; gap: 6px; }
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
        .sidebar .nav-link:hover { background: var(--bg-card); color: var(--white); }
        .sidebar .nav-link.active { background: var(--teal-dim); color: var(--teal); }
        .sidebar .monitor-btn {
            background: var(--purple-dim) !important;
            color: var(--purple) !important;
            border: 1px solid rgba(139,92,246,0.15) !important;
        }
        .sidebar .monitor-btn:hover { background: rgba(139,92,246,0.15) !important; color: #A78BFA !important; }
        .sidebar .monitor-btn i { color: var(--purple); }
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
        .sidebar .user-badge i { color: var(--teal); font-size: 16px; }
        .sidebar .user-badge span { color: var(--muted); font-size: 13px; font-weight: 500; }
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
        .sidebar .logout-btn:hover { background: rgba(255,77,109,0.15); }
        .app {
            max-width: 100%;
            margin: 0;
            margin-left: 240px;
            padding: 20px 24px 40px;
        }
        .page-title {
            margin-bottom: 24px;
        }
        .page-title h1 {
            font-family: 'Syne', sans-serif;
            font-size: 28px;
            font-weight: 700;
            color: var(--white);
            letter-spacing: -0.02em;
            margin-bottom: 4px;
        }
        .page-title p {
            color: var(--muted);
            font-size: 14px;
        }
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 14px;
            margin-bottom: 20px;
        }
        .stat-card {
            background: var(--bg-card);
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 16px 18px;
        }
        .stat-card .num {
            font-family: 'Syne', sans-serif;
            font-size: 28px;
            font-weight: 700;
            color: var(--white);
            line-height: 1.2;
        }
        .stat-card .label {
            font-size: 12px;
            color: var(--muted);
            font-weight: 500;
            margin-top: 2px;
        }
        .filter-bar {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
            align-items: center;
            background: var(--bg-card);
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 12px 16px;
            margin-bottom: 20px;
        }
        .filter-bar select, .filter-bar input {
            padding: 8px 14px;
            background: rgba(255,255,255,0.04);
            border: 1px solid var(--border);
            border-radius: 8px;
            color: var(--text);
            font-size: 13px;
            font-family: 'DM Sans', sans-serif;
            outline: none;
            min-height: 36px;
        }
        .filter-bar select:focus, .filter-bar input:focus { border-color: var(--teal); }
        .filter-bar select option { background: #0D1117; }
        .filter-bar .btn-filter {
            padding: 8px 20px;
            background: var(--teal);
            color: #0D1117;
            border: none;
            border-radius: 8px;
            font-weight: 600;
            cursor: pointer;
            font-size: 13px;
            font-family: 'DM Sans', sans-serif;
        }
        .filter-bar .btn-filter:hover { background: #00b89a; }
        .filter-bar .btn-reset {
            padding: 8px 18px;
            background: transparent;
            color: var(--muted);
            border: 1px solid var(--border);
            border-radius: 8px;
            font-weight: 500;
            cursor: pointer;
            font-size: 13px;
            text-decoration: none;
            font-family: 'DM Sans', sans-serif;
            transition: all 0.2s;
        }
        .filter-bar .btn-reset:hover { background: rgba(255,255,255,0.04); }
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
        .table-card .card-header span { color: var(--muted); font-size: 13px; }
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
        .table-card tr:hover td { background: rgba(255,255,255,0.015); }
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
        .action-buttons { display: flex; gap: 5px; flex-wrap: wrap; }
        .btn-action {
            padding: 4px 10px;
            border-radius: 6px;
            font-size: 12px;
            font-weight: 600;
            border: none;
            cursor: pointer;
            transition: all 0.2s;
            font-family: 'DM Sans', sans-serif;
        }
        .btn-action:hover { opacity: 0.8; }
        .btn-edit { background: var(--blue-dim); color: var(--blue); }
        .btn-delete { background: var(--red-dim); color: var(--red); }
        .btn-status { background: var(--amber-dim); color: var(--amber); }
        .btn-history { background: linear-gradient(135deg, var(--purple) 0%, #7C3AED 100%); color: white; padding: 8px 12px; border-radius: 8px; font-size: 12px; font-weight: 700; border: 1px solid rgba(255,255,255,0.12); cursor: pointer; font-family: 'DM Sans', sans-serif; display: inline-flex; align-items: center; justify-content: center; gap: 6px; min-width: 100px; box-shadow: 0 8px 20px rgba(168,85,247,0.22); }
        .btn-history:hover { opacity: 0.96; transform: translateY(-1px); }
        .status-neutral { background: rgba(255,255,255,0.06); color: var(--muted); }
        .archived-tag { font-size: 10px; color: var(--green); background: var(--green-dim); padding: 2px 8px; border-radius: 20px; margin-left: 6px; }
        .pending-account-tag { font-size: 10px; color: var(--amber); background: var(--amber-dim); padding: 2px 8px; border-radius: 20px; margin-left: 6px; display: inline-block; }
        .history-patient-info { background: rgba(255,255,255,0.02); border: 1px solid var(--border); border-radius: 10px; padding: 12px 14px; margin-bottom: 16px; font-size: 13px; }
        .history-vaccine-block { background: rgba(255,255,255,0.02); border: 1px solid var(--border); border-radius: 10px; padding: 12px 14px; margin-bottom: 10px; }
        .history-vaccine-head { display: flex; justify-content: space-between; align-items: center; gap: 8px; margin-bottom: 8px; flex-wrap: wrap; }
        .history-vaccine-head h4 { font-size: 14px; color: var(--white); display: flex; align-items: center; gap: 6px; }
        .history-dose-line { display: flex; justify-content: space-between; align-items: center; padding: 6px 0; border-top: 1px solid var(--border); font-size: 12px; color: var(--muted); flex-wrap: wrap; gap: 6px; }
        .location-tag { font-size: 11px; color: var(--teal); display: inline-flex; align-items: center; gap: 4px; margin-top: 6px; }
        .modal.modal-lg { max-width: 640px; }
        .empty-state {
            text-align: center;
            padding: 40px 20px;
            color: var(--muted);
        }
        .empty-state i { font-size: 36px; opacity: 0.15; display: block; margin-bottom: 10px; }
        .message-box {
            padding: 10px 16px;
            border-radius: 10px;
            font-size: 14px;
            display: flex;
            align-items: center;
            gap: 8px;
            margin-bottom: 16px;
        }
        .message-box.success { background: var(--green-dim); color: var(--green); border: 1px solid rgba(16,185,129,0.12); }
        .message-box.error { background: var(--red-dim); color: var(--red); border: 1px solid rgba(255,77,109,0.12); }
        .modal-overlay {
            display: none;
            position: fixed;
            inset: 0;
            z-index: 300;
            background: rgba(0,0,0,0.6);
            backdrop-filter: blur(4px);
            align-items: center;
            justify-content: center;
            padding: 20px;
        }
        .modal-overlay.open { display: flex; }
        .modal {
            width: 100%;
            max-width: 420px;
            max-height: 90vh;
            background: #161B22;
            border: 1px solid var(--border);
            border-radius: 16px;
            overflow: hidden;
            animation: modalUp 0.2s ease;
        }
        @keyframes modalUp {
            from { opacity: 0; transform: scale(0.96) translateY(8px); }
            to { opacity: 1; transform: scale(1) translateY(0); }
        }
        .modal-head {
            padding: 16px 20px 12px;
            border-bottom: 1px solid var(--border);
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .modal-title {
            font-family: 'Syne', sans-serif;
            font-size: 18px;
            font-weight: 700;
            color: var(--white);
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .modal-close {
            width: 30px;
            height: 30px;
            background: var(--bg-card);
            border-radius: 50%;
            border: 1px solid var(--border);
            color: var(--muted);
            font-size: 18px;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .modal-close:hover { color: var(--white); }
        .modal-body { padding: 20px; overflow-y: auto; max-height: 60vh; }
        .modal-footer { padding: 12px 20px; border-top: 1px solid var(--border); display: flex; gap: 10px; justify-content: flex-end; }
        .field { margin-bottom: 14px; }
        .field label { display: block; font-size: 12px; font-weight: 500; color: var(--muted); margin-bottom: 4px; }
        .field input, .field select {
            width: 100%;
            padding: 10px 14px;
            background: rgba(255,255,255,0.04);
            border: 1px solid var(--border);
            border-radius: 8px;
            color: var(--text);
            font-size: 14px;
            font-family: 'DM Sans', sans-serif;
            outline: none;
        }
        .field input:focus, .field select:focus { border-color: var(--teal); }
        .field select option { background: #161B22; }
        .btn-primary {
            padding: 10px 24px;
            background: var(--teal);
            color: #0D1117;
            border: none;
            border-radius: 8px;
            font-weight: 700;
            font-size: 14px;
            cursor: pointer;
            font-family: 'DM Sans', sans-serif;
        }
        .btn-primary:hover { background: #00b89a; }
        .btn-secondary {
            padding: 10px 24px;
            background: transparent;
            color: var(--muted);
            border: 1px solid var(--border);
            border-radius: 8px;
            font-weight: 500;
            font-size: 14px;
            cursor: pointer;
            font-family: 'DM Sans', sans-serif;
        }
        .btn-secondary:hover { background: rgba(255,255,255,0.04); }
        @media (max-width: 1024px) {
            .stats-grid { grid-template-columns: repeat(2, 1fr); }
            .sidebar { width: 210px; }
            .app { margin-left: 210px; padding: 20px 20px 30px; }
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
            .stats-grid { grid-template-columns: 1fr 1fr; }
            .filter-bar { flex-direction: column; }
            .filter-bar select, .filter-bar input { width: 100%; }
            .app { margin-left: 0; padding: 16px 16px 24px; }
            .page-title h1 { font-size: 24px; }
            .sidebar-brand .logo { font-size: 20px; }
        }
        @media (max-width: 480px) {
            .stats-grid { grid-template-columns: 1fr; }
            .sidebar .nav-link { font-size: 12px; padding: 6px 10px; }
            .app { padding: 12px 12px 20px; }
            .table-card th, .table-card td { padding: 8px 10px; font-size: 12px; }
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
        <a href="dashboard.php" class="nav-link"><i class="bi bi-grid-fill"></i> Dashboard</a>
        <a href="schedule.php" class="nav-link active"><i class="bi bi-calendar-check"></i> Schedule</a>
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

    <!-- Page Title -->
    <div class="page-title">
        <h1>📋 Vaccination Records</h1>
        <p>View vaccination records and pending accounts, with archive details available separately for cleared patients.</p>
    </div>

    <!-- Stats -->
    <div class="stats-grid">
        <div class="stat-card">
            <div class="num" style="color:var(--teal);"><?= $total_records ?></div>
            <div class="label">Records Shown</div>
        </div>
        <div class="stat-card">
            <div class="num" style="color:var(--green);"><?= $completed_doses ?></div>
            <div class="label">Total Doses</div>
        </div>
        <div class="stat-card">
            <div class="num" style="color:var(--blue);"><?= $total_patients ?></div>
            <div class="label">Patients Vaccinated</div>
        </div>
        <div class="stat-card">
            <div class="num" style="color:var(--green);"><?= $archived_count ?></div>
            <div class="label">Completed &amp; Transferred</div>
        </div>
    </div>

    <!-- Filter Bar -->
    <div class="filter-bar">
        <form method="GET" action="" style="display:flex; gap:10px; flex-wrap:wrap; width:100%; align-items:center;">
            <select name="vaccine" style="flex:1; min-width:110px;">
                <option value="all" <?= $vaccine_filter === 'all' || $vaccine_filter === '' ? 'selected' : '' ?>>All Vaccines</option>
                <?php foreach ($vaccines_list as $vac): ?>
                <option value="<?= $vac['id'] ?>" <?= $vaccine_filter == $vac['id'] ? 'selected' : '' ?>><?= htmlspecialchars($vac['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <input type="text" name="search" placeholder="Search patient..." value="<?= htmlspecialchars($search) ?>" style="flex:2; min-width:140px;">
            <button type="submit" class="btn-filter">Filter</button>
            <a href="schedule.php" class="btn-reset">Reset</a>
            <button type="button" class="btn-history" style="min-width:200px; padding:10px 14px; margin-left:auto;" onclick="openArchiveListModal()">
                <i class="bi bi-archive"></i> Archive Records<?= $archived_count > 0 ? ' (' . (int) $archived_count . ')' : '' ?>
            </button>
        </form>
    </div>

    <!-- Table -->
    <div class="table-card">
        <div class="card-header">
            <h3><i class="bi bi-list-ul"></i> Vaccination Records</h3>
            <span><?= count($records) ?> records</span>
        </div>
        <div class="table-responsive">
            <?php if (count($records) > 0): ?>
            <table>
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Patient</th>
                        <th>Vaccine</th>
                        <th>Dose</th>
                        <th>Administered</th>
                        <th>Next Dose</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    foreach ($records as $rec):
                        $dn = (int) ($rec['dose_number'] ?? 0);
                        $dose_label = $dn > 0 ? ($dn === 1 ? '1st Dose' : ($dn === 2 ? '2nd Dose' : ($dn === 3 ? '3rd Dose' : $dn . 'th Dose'))) : htmlspecialchars($rec['dose'] ?? $rec['vaccine_name']);
                        $next_date = $rec['upcoming_schedule'] ?: $rec['next_dose_date'];
                        $pid = (int) $rec['patient_id'];
                        $display_status = strtolower((string) ($rec['status'] ?? 'pending'));
                        $status_class = in_array($display_status, ['pending','approved','completed','rejected'], true) ? 'status-' . $display_status : 'status-neutral';
                        $status_label = getScheduleStatusLabel($display_status);
                        $is_pending_account = (($rec['row_kind'] ?? '') === 'pending_request');
                    ?>
                    <tr>
                        <td><?= $rec['id'] ?></td>
                        <td>
                            <strong><?= htmlspecialchars($rec['patient_name']) ?></strong>
                            <?php if ($is_pending_account): ?>
                                <span class="pending-account-tag"><i class="bi bi-clock-history"></i> Pending account</span>
                            <?php endif; ?>
                            <?php if (!empty($rec['archived_to_schedule'])): ?>
                                <span class="archived-tag"><i class="bi bi-check-circle"></i> Transferred</span>
                            <?php endif; ?>
                            <br><span style="color:var(--muted);font-size:11px;"><?= htmlspecialchars($rec['patient_phone']) ?></span>
                        </td>
                        <td><?= htmlspecialchars($rec['vaccine_name']) ?></td>
                        <td><?= $dose_label ?></td>
                        <td><?= date('M d, Y', strtotime($rec['administered_date'])) ?></td>
                        <td>
                            <?php if ($next_date): ?>
                                <span style="color:var(--blue);"><i class="bi bi-calendar-plus"></i> <?= date('M d, Y', strtotime($next_date)) ?></span>
                            <?php else: ?>
                                <span style="color:var(--muted);">Not scheduled</span>
                            <?php endif; ?>
                        </td>
                        <td><span class="status-badge <?= $status_class ?>"><?= htmlspecialchars($status_label) ?></span></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php else: ?>
            <div class="empty-state">
                <i class="bi bi-inbox"></i>
                <p>No vaccination records found</p>
            </div>
            <?php endif; ?>
        </div>
    </div>

</div>

<div id="archiveModal" class="modal-overlay">
    <div class="modal modal-lg">
        <div class="modal-head">
            <span class="modal-title"><i class="bi bi-archive" style="color:var(--purple);"></i> Archived Record — <span id="archivePatientName" style="color:var(--white);"></span></span>
            <button class="modal-close" onclick="closeArchiveModal()"><i class="bi bi-x"></i></button>
        </div>
        <div class="modal-body" id="archiveModalBody">
            <div class="empty-state" style="padding:20px;"><i class="bi bi-hourglass-split"></i><p>Loading archive details...</p></div>
        </div>
        <div class="modal-footer">
            <button class="btn-secondary" onclick="closeArchiveModal()">Close</button>
        </div>
    </div>
</div>

<script>
function openArchiveModal(){ document.getElementById('archiveModal').classList.add('open'); document.body.style.overflow='hidden'; }
function closeArchiveModal(){ document.getElementById('archiveModal').classList.remove('open'); document.body.style.overflow=''; }
function openArchiveListModal(){
    const list = <?php echo json_encode($archive_patients); ?>;
    const body = document.getElementById('archiveModalBody');
    const title = document.getElementById('archivePatientName');
    title.textContent = 'Archived Accounts';

    if (!list || !list.length) {
        body.innerHTML = '<div class="empty-state" style="padding:20px;"><i class="bi bi-inbox"></i><p>No archived accounts found.</p></div>';
        openArchiveModal();
        return;
    }

    let html = '<div class="history-patient-info"><strong>Archived clear records</strong><br><span style="color:var(--muted);">Select an account below to view its details.</span></div>';
    html += '<div style="display:flex; flex-direction:column; gap:10px;">';
    list.forEach(item => {
        html += `<button type="button" class="btn-history" style="justify-content:flex-start; width:100%;" onclick="viewArchivedRecord(${item.patient_id}, '${item.patient_name.replace(/'/g, "\\'")}')"><i class="bi bi-person-check"></i> ${escapeHtml(item.patient_name || 'Patient')}</button>`;
    });
    html += '</div>';

    body.innerHTML = html;
    openArchiveModal();
}

document.addEventListener('keydown', function(e){
    if(e.key==='Escape'){ closeArchiveModal(); }
});

document.getElementById('archiveModal').addEventListener('click', function(e){
    if (e.target === this) closeArchiveModal();
});

function escapeHtml(text){
    const div = document.createElement('div');
    div.textContent = text || '';
    return div.innerHTML;
}

function doseLabel(num) {
    if (num === 1) return '1st Dose';
    if (num === 2) return '2nd Dose';
    if (num === 3) return '3rd Dose';
    return num + 'th Dose';
}

function renderArchiveHtml(archive) {
    if (!archive || !archive.patient) {
        return '<div class="empty-state" style="padding:20px;"><i class="bi bi-info-circle"></i><p>No archive details found.</p></div>';
    }

    const p = archive.patient;
    const req = archive.request || {};
    const history = archive.history || {};
    const patientName = escapeHtml(p.name || 'Patient');
    const archivedDate = p.archived_at ? escapeHtml(p.archived_at) : '—';
    const requestStatus = req.status ? escapeHtml(req.status) : 'completed';
    const requestNote = req.admin_note ? escapeHtml(req.admin_note) : 'Cleared and archived from Patient Management';

    let html = `<div class="history-patient-info">
        <strong>${patientName}</strong><br>
        <span style="color:var(--muted);">${escapeHtml(p.phone || '')}${p.email ? ' · ' + escapeHtml(p.email) : ''}</span>
        ${p.age ? `<br><span style="color:var(--muted);">Age: ${escapeHtml(p.age)} yrs</span>` : ''}
        <br><span class="archived-tag"><i class="bi bi-check-circle"></i> ${escapeHtml(archive.summary || 'Archived from Patient Management')}</span>
    </div>`;

    html += `<div class="history-vaccine-block">
        <div class="history-vaccine-head">
            <h4><i class="bi bi-box-seam"></i> Clear Records Summary</h4>
            <span class="status-badge status-completed">${requestStatus}</span>
        </div>
        <div class="history-dose-line"><span><strong style="color:var(--white);">Archived on</strong></span><span>${archivedDate}</span></div>
        <div class="history-dose-line"><span><strong style="color:var(--white);">Request note</strong></span><span>${requestNote}</span></div>
        <div class="history-dose-line"><span><strong style="color:var(--white);">Requested dose</strong></span><span>${req.dose ? escapeHtml(req.dose) : '—'}</span></div>
        <div class="history-dose-line"><span><strong style="color:var(--white);">Administered</strong></span><span>${req.administered_date ? escapeHtml(req.administered_date) : '—'}</span></div>
    </div>`;

    if (history.vaccines && history.vaccines.length) {
        history.vaccines.forEach(vac => {
            html += `<div class="history-vaccine-block">
                <div class="history-vaccine-head">
                    <h4><i class="bi bi-capsule"></i> ${escapeHtml(vac.vaccine_name)}</h4>
                    ${vac.is_complete ? '<span class="status-badge status-completed">Complete</span>' : `<span class="status-badge status-approved">${vac.doses.length}/${vac.doses_required}</span>`}
                </div>`;
            vac.doses.forEach(d => {
                html += `<div class="history-dose-line">
                    <span><strong style="color:var(--white);">${doseLabel(d.dose_number)}</strong></span>
                    <span><i class="bi bi-calendar-check"></i> ${d.administered_date || '—'}${d.next_dose_date ? ' · Next: ' + d.next_dose_date : ''}</span>
                </div>`;
            });
            html += '</div>';
        });
    } else {
        html += '<div class="empty-state" style="padding:20px;"><i class="bi bi-inbox"></i><p>No archived vaccination doses found.</p></div>';
    }

    return html;
}

function viewArchivedRecord(patientId, patientName) {
    document.getElementById('archivePatientName').textContent = patientName;
    document.getElementById('archiveModalBody').innerHTML = '<div class="empty-state" style="padding:20px;"><i class="bi bi-hourglass-split"></i><p>Loading archive details...</p></div>';
    openArchiveModal();

    fetch('patients.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest'},
        body: `action=get_archived_record&patient_id=${patientId}`
    }).then(r => r.json()).then(res => {
        document.getElementById('archiveModalBody').innerHTML = res.success
            ? renderArchiveHtml(res.archive)
            : '<div class="empty-state" style="padding:20px;"><i class="bi bi-exclamation-circle"></i><p>' + escapeHtml(res.message || 'Failed to load archive details') + '</p></div>';
    }).catch(() => {
        document.getElementById('archiveModalBody').innerHTML = '<div class="empty-state" style="padding:20px;"><i class="bi bi-exclamation-circle"></i><p>Error loading archive details</p></div>';
    });
}
</script>

</body>
</html>
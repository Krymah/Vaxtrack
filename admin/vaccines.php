<?php
// admin/vaccines.php - COMPLETE WORKING VERSION with Fixed Vaccine Names & Stock Management
require_once '../includes/config.php';
require_once '../includes/functions.php';

// Check authentication
if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    header('Location: index.php');
    exit;
}

$db = Database::getInstance()->getConnection();

function resolveVaccineName($selectedName, $customName) {
    $selectedName = trim((string) $selectedName);
    $customName = trim((string) $customName);

    if ($selectedName === 'custom' && $customName !== '') {
        return $customName;
    }

    if ($selectedName !== '') {
        return $selectedName;
    }

    return $customName;
}

// Define allowed vaccine names
$ALLOWED_VACCINES = ['BCG', 'DPT', 'OPV', 'Hepatitis B', 'Measles'];

// Handle Add Vaccine
$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['add_vaccine'])) {
        $selected_name = trim($_POST['name'] ?? '');
        $custom_name = trim($_POST['custom_name'] ?? '');
        $name = resolveVaccineName($selected_name, $custom_name);
        $doses_required = intval($_POST['doses_required']);
        $stock = intval($_POST['stock']);
        $description = trim($_POST['description']);
        
        if (empty($name)) {
            $error = "Please enter a vaccine name.";
        } else {
            $check = $db->prepare("SELECT id FROM vaccines WHERE name = ?");
            $check->bind_param("s", $name);
            $check->execute();
            if ($check->get_result()->num_rows > 0) {
                $error = "Vaccine '$name' already exists!";
            } else {
                $stmt = $db->prepare("INSERT INTO vaccines (name, doses_required, stock, description) VALUES (?, ?, ?, ?)");
                $stmt->bind_param("siis", $name, $doses_required, $stock, $description);
                if ($stmt->execute()) {
                    $message = "Vaccine '$name' added successfully!";
                } else {
                    $error = "Failed to add vaccine.";
                }
            }
        }
    }
    
    if (isset($_POST['edit_vaccine'])) {
        $id = intval($_POST['id']);
        $selected_name = trim($_POST['name'] ?? '');
        $custom_name = trim($_POST['custom_name'] ?? '');
        $name = resolveVaccineName($selected_name, $custom_name);
        $doses_required = intval($_POST['doses_required']);
        $stock = intval($_POST['stock']);
        $description = trim($_POST['description']);
        
        if (empty($name)) {
            $error = "Please enter a vaccine name.";
        } else {
            $check = $db->prepare("SELECT id FROM vaccines WHERE name = ? AND id != ?");
            $check->bind_param("si", $name, $id);
            $check->execute();
            if ($check->get_result()->num_rows > 0) {
                $error = "Another vaccine with name '$name' already exists!";
            } else {
                $stmt = $db->prepare("UPDATE vaccines SET name=?, doses_required=?, stock=?, description=? WHERE id=?");
                $stmt->bind_param("siisi", $name, $doses_required, $stock, $description, $id);
                if ($stmt->execute()) {
                    $message = "Vaccine updated successfully!";
                } else {
                    $error = "Failed to update vaccine.";
                }
            }
        }
    }
    
    if (isset($_POST['update_stock'])) {
        $id = intval($_POST['id']);
        $stock = intval($_POST['stock']);
        
        $stmt = $db->prepare("UPDATE vaccines SET stock = ? WHERE id = ?");
        $stmt->bind_param("ii", $stock, $id);
        if ($stmt->execute()) {
            $message = "Stock updated successfully!";
        } else {
            $error = "Failed to update stock.";
        }
    }
}

// Handle Delete
if (isset($_GET['delete'])) {
    $id = intval($_GET['delete']);
    $check_schedules = $db->query("SELECT id FROM schedules WHERE vaccine_id = $id LIMIT 1");
    if ($check_schedules->num_rows > 0) {
        $error = "Cannot delete vaccine because it has existing appointments. Please delete or reschedule appointments first.";
    } else {
        $stmt = $db->prepare("DELETE FROM vaccines WHERE id = ?");
        $stmt->bind_param("i", $id);
        if ($stmt->execute()) {
            $message = "Vaccine deleted successfully!";
        } else {
            $error = "Failed to delete vaccine.";
        }
    }
}

// Pagination
$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$per_page = 10;
$offset = ($page - 1) * $per_page;

$total_result = $db->query("SELECT COUNT(*) as total FROM vaccines");
$total_vaccines = $total_result->fetch_assoc()['total'];
$total_pages = ceil($total_vaccines / $per_page);

$vaccines = $db->query("SELECT * FROM vaccines ORDER BY id DESC LIMIT $offset, $per_page")->fetch_all(MYSQLI_ASSOC);

// Calculate stock statistics
$total_stock = 0;
$low_stock_count = 0;
$critical_stock_count = 0;
$out_of_stock_count = 0;

foreach ($vaccines as $v) {
    $total_stock += $v['stock'];
    if ($v['stock'] < 50 && $v['stock'] > 0) $low_stock_count++;
    if ($v['stock'] < 20 && $v['stock'] > 0) $critical_stock_count++;
    if ($v['stock'] == 0) $out_of_stock_count++;
}

// Get global stock stats (across all vaccines)
$global_total_stock = $db->query("SELECT SUM(stock) as total FROM vaccines")->fetch_assoc()['total'] ?? 0;
$global_low_stock = $db->query("SELECT COUNT(*) as count FROM vaccines WHERE stock < 50 AND stock > 0")->fetch_assoc()['count'];
$global_critical_stock = $db->query("SELECT COUNT(*) as count FROM vaccines WHERE stock < 20 AND stock > 0")->fetch_assoc()['count'];
$global_out_of_stock = $db->query("SELECT COUNT(*) as count FROM vaccines WHERE stock = 0")->fetch_assoc()['count'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Vaccine Management · VaxTrack</title>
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
        body { min-height: 100vh; padding: 0; display: flex; }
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
        .app { max-width: 100%; margin: 0; margin-left: 240px; padding: 20px 24px 40px; }

        /* ── PAGE TITLE ── */
        .page-title { margin-bottom: 24px; }
        .page-title h1 {
            font-family: 'Syne', sans-serif;
            font-size: 28px;
            font-weight: 700;
            color: var(--white);
            letter-spacing: -0.02em;
            margin-bottom: 4px;
        }
        .page-title p { color: var(--muted); font-size: 14px; }

        /* ── STATS ── */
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
        .stat-card .label { font-size: 12px; color: var(--muted); font-weight: 500; margin-top: 2px; }

        /* ── MESSAGES ── */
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
        .message-box.warning { background: var(--amber-dim); color: var(--amber); border: 1px solid rgba(245,158,11,0.12); }

        /* ── TOOLBAR ── */
        .toolbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
            background: var(--bg-card);
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 12px 16px;
            margin-bottom: 20px;
        }
        .btn-add-vaccine {
            padding: 8px 18px;
            background: var(--teal);
            color: #0D1117;
            border: none;
            border-radius: 8px;
            font-weight: 700;
            font-size: 13px;
            cursor: pointer;
            font-family: 'DM Sans', sans-serif;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            transition: background 0.2s;
        }
        .btn-add-vaccine:hover { background: #00b89a; }

        /* ── TABLE ── */
        .table-card {
            background: var(--bg-card);
            border: 1px solid var(--border);
            border-radius: 12px;
            overflow: hidden;
            margin-bottom: 20px;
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
        .table-card table { width: 100%; border-collapse: collapse; font-size: 14px; }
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
            padding: 11px 16px;
            border-bottom: 1px solid var(--border);
            color: var(--text);
            vertical-align: middle;
        }
        .table-card tr:last-child td { border-bottom: none; }
        .table-card tr:hover td { background: rgba(255,255,255,0.015); }

        /* ── VACCINE BADGE ── */
        .vaccine-badge {
            display: inline-block;
            padding: 4px 14px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 700;
        }
        .vaccine-bcg   { background: rgba(168,85,247,0.15); color: var(--purple); }
        .vaccine-dpt   { background: rgba(255,77,109,0.12); color: var(--red); }
        .vaccine-opv   { background: var(--blue-dim); color: var(--blue); }
        .vaccine-hepb  { background: var(--green-dim); color: var(--green); }
        .vaccine-measles { background: var(--amber-dim); color: var(--amber); }
        .vaccine-default { background: var(--bg-card); color: var(--text); }

        /* ── STATUS BADGES ── */
        .stock-status {
            padding: 3px 12px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 600;
            display: inline-block;
        }
        .status-adequate  { background: var(--green-dim); color: var(--green); }
        .status-sufficient{ background: var(--blue-dim); color: var(--blue); }
        .status-low       { background: var(--amber-dim); color: var(--amber); }
        .status-critical  { background: rgba(255,77,109,0.12); color: var(--red); }
        .status-out       { background: rgba(255,255,255,0.06); color: var(--muted); }

        .stock-value { font-weight: 700; font-family: 'Syne', sans-serif; font-size: 15px; }
        .stock-warn-icon { color: var(--amber); margin-left: 4px; font-size: 12px; }
        .stock-danger-icon { color: var(--red); margin-left: 4px; font-size: 12px; }

        /* ── ACTIONS ── */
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
            display: inline-flex;
            align-items: center;
            gap: 4px;
            text-decoration: none;
        }
        .btn-action:hover { opacity: 0.8; }
        .btn-stock  { background: rgba(75,123,255,0.1); color: var(--blue); }
        .btn-edit   { background: var(--amber-dim); color: var(--amber); }
        .btn-delete { background: var(--red-dim); color: var(--red); }

        /* ── EMPTY STATE ── */
        .empty-state { text-align: center; padding: 40px 20px; color: var(--muted); }
        .empty-state i { font-size: 36px; opacity: 0.15; display: block; margin-bottom: 10px; }

        /* ── PAGINATION ── */
        .pagination-wrap {
            padding: 14px 20px;
            border-top: 1px solid var(--border);
            display: flex;
            justify-content: center;
            gap: 6px;
            flex-wrap: wrap;
        }
        .page-link {
            padding: 6px 13px;
            border-radius: 8px;
            color: var(--muted);
            font-size: 13px;
            font-weight: 500;
            text-decoration: none;
            background: rgba(255,255,255,0.04);
            border: 1px solid var(--border);
            transition: all 0.2s;
        }
        .page-link:hover { color: var(--white); background: rgba(255,255,255,0.07); }
        .page-link.active { background: var(--teal-dim); color: var(--teal); border-color: var(--teal-border); }
        .page-link.disabled { opacity: 0.3; pointer-events: none; }

        /* ── LEGEND ── */
        .legend-card {
            background: var(--bg-card);
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 14px 20px;
            font-size: 13px;
            color: var(--muted);
            display: flex;
            flex-wrap: wrap;
            gap: 16px;
            align-items: center;
        }
        .legend-card strong { color: var(--text); }
        .legend-group { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }

        /* ── MODALS ── */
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
            max-width: 440px;
            max-height: 90vh;
            background: #161B22;
            border: 1px solid var(--border);
            border-radius: 16px;
            overflow: hidden;
            display: flex;
            flex-direction: column;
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
            flex-shrink: 0;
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
            width: 30px; height: 30px;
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
        .modal-body { padding: 20px; overflow-y: auto; flex: 1; }
        .modal-footer { padding: 12px 20px; border-top: 1px solid var(--border); display: flex; gap: 10px; justify-content: flex-end; flex-shrink: 0; }
        .field { margin-bottom: 14px; }
        .field label { display: block; font-size: 12px; font-weight: 500; color: var(--muted); margin-bottom: 4px; }
        .field small { display: block; font-size: 11px; color: var(--muted); margin-top: 3px; }
        .field input, .field select, .field textarea {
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
        .field input:focus, .field select:focus, .field textarea:focus { border-color: var(--teal); }
        .field select option { background: #161B22; }
        .field textarea { resize: vertical; min-height: 60px; }
        .field input[disabled] { opacity: 0.5; cursor: not-allowed; }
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
        .btn-amber {
            padding: 10px 24px;
            background: var(--amber-dim);
            color: var(--amber);
            border: 1px solid rgba(245,158,11,0.2);
            border-radius: 8px;
            font-weight: 700;
            font-size: 14px;
            cursor: pointer;
            font-family: 'DM Sans', sans-serif;
        }
        .btn-amber:hover { opacity: 0.85; }
        .btn-blue {
            padding: 10px 24px;
            background: var(--blue-dim);
            color: var(--blue);
            border: 1px solid rgba(75,123,255,0.2);
            border-radius: 8px;
            font-weight: 700;
            font-size: 14px;
            cursor: pointer;
            font-family: 'DM Sans', sans-serif;
        }
        .btn-blue:hover { opacity: 0.85; }
        .btn-danger-solid {
            padding: 10px 24px;
            background: var(--red);
            color: white;
            border: none;
            border-radius: 8px;
            font-weight: 700;
            font-size: 14px;
            cursor: pointer;
            font-family: 'DM Sans', sans-serif;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .btn-danger-solid:hover { opacity: 0.85; color: white; }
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

        /* ── RESPONSIVE ── */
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
        <a href="schedule.php" class="nav-link"><i class="bi bi-calendar-check"></i> Schedule</a>
        <a href="patients.php" class="nav-link"><i class="bi bi-people"></i> Patients</a>
        <a href="vaccines.php" class="nav-link active"><i class="bi bi-capsule"></i> Vaccines</a>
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
        <h1>💉 Vaccine Inventory</h1>
        <p>Manage vaccine stock, doses required, and monitor inventory levels. Stock automatically decreases when vaccines are administered.</p>
    </div>

    <!-- Stats -->
    <div class="stats-grid">
        <div class="stat-card">
            <div class="num" style="color:var(--teal);"><?= $total_vaccines ?></div>
            <div class="label">Total Vaccines</div>
        </div>
        <div class="stat-card">
            <div class="num" style="color:var(--blue);"><?= number_format($global_total_stock) ?></div>
            <div class="label">Total Doses in Stock</div>
        </div>
        <div class="stat-card">
            <div class="num" style="color:var(--amber);"><?= $global_low_stock ?></div>
            <div class="label">Low Stock (&lt;50)</div>
        </div>
        <div class="stat-card">
            <div class="num" style="color:var(--red);"><?= $global_out_of_stock ?></div>
            <div class="label">Out of Stock</div>
        </div>
    </div>

    <!-- Messages -->
    <?php if ($global_low_stock > 0): ?>
        <div class="message-box warning">
            <i class="bi bi-exclamation-triangle-fill"></i>
            <span><strong>Low Stock Alert:</strong> <?= $global_low_stock ?> vaccine(s) below 50 doses. Critical: <?= $global_critical_stock ?> below 20 doses. Please restock soon.</span>
        </div>
    <?php endif; ?>
    <?php if ($message): ?>
        <div class="message-box success js-auto-hide"><i class="bi bi-check-circle-fill"></i> <?= $message ?></div>
    <?php endif; ?>
    <?php if ($error): ?>
        <div class="message-box error"><i class="bi bi-exclamation-circle-fill"></i> <?= $error ?></div>
    <?php endif; ?>

    <!-- Toolbar -->
    <div class="toolbar">
        <span style="color:var(--muted);font-size:13px;"><i class="bi bi-capsule" style="color:var(--teal);margin-right:6px;"></i>Allowed: BCG, DPT, OPV, Hepatitis B, Measles</span>
        <button class="btn-add-vaccine" onclick="openModal('addModal')">
            <i class="bi bi-plus-lg"></i> Add New Vaccine
        </button>
    </div>

    <!-- Table -->
    <div class="table-card">
        <div class="card-header">
            <h3><i class="bi bi-list-ul"></i> Vaccine List</h3>
            <span>Showing newest first</span>
        </div>
        <div class="table-responsive">
            <?php if (count($vaccines) > 0): ?>
            <table>
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Vaccine Name</th>
                        <th>Doses Required</th>
                        <th>Stock</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($vaccines as $v): ?>
                    <?php
                        if ($v['stock'] >= 100)      { $sc = 'status-adequate';   $st = 'Adequate'; }
                        elseif ($v['stock'] >= 50)   { $sc = 'status-sufficient'; $st = 'Sufficient'; }
                        elseif ($v['stock'] >= 20)   { $sc = 'status-low';        $st = 'Low'; }
                        elseif ($v['stock'] > 0)     { $sc = 'status-critical';   $st = 'Critical'; }
                        else                         { $sc = 'status-out';        $st = 'Out of Stock'; }

                        switch($v['name']) {
                            case 'BCG':        $vc = 'vaccine-bcg'; break;
                            case 'DPT':        $vc = 'vaccine-dpt'; break;
                            case 'OPV':        $vc = 'vaccine-opv'; break;
                            case 'Hepatitis B':$vc = 'vaccine-hepb'; break;
                            case 'Measles':    $vc = 'vaccine-measles'; break;
                            default:           $vc = 'vaccine-default';
                        }
                    ?>
                    <tr>
                        <td><?= $v['id'] ?></td>
                        <td><span class="vaccine-badge <?= $vc ?>"><?= htmlspecialchars($v['name']) ?></span></td>
                        <td><?= $v['doses_required'] ?> dose(s)</td>
                        <td>
                            <span class="stock-value <?= $v['stock']==0?'':''; ?>"><?= number_format($v['stock']) ?></span>
                            <?php if ($v['stock'] < 50 && $v['stock'] > 0): ?>
                                <i class="bi bi-exclamation-triangle-fill stock-warn-icon"></i>
                            <?php elseif ($v['stock'] == 0): ?>
                                <i class="bi bi-x-circle-fill stock-danger-icon"></i>
                            <?php endif; ?>
                        </td>
                        <td><span class="stock-status <?= $sc ?>"><?= $st ?></span></td>
                        <td>
                            <div class="action-buttons">
                                <button class="btn-action btn-stock" onclick="openStockModal(<?= $v['id'] ?>, <?= $v['stock'] ?>, '<?= addslashes($v['name']) ?>')">
                                    <i class="bi bi-box-seam"></i> Stock
                                </button>
                                <button class="btn-action btn-edit" onclick="openEditModal(<?= $v['id'] ?>, '<?= addslashes($v['name']) ?>', <?= $v['doses_required'] ?>, <?= $v['stock'] ?>, '<?= addslashes($v['description'] ?? '') ?>')">
                                    <i class="bi bi-pencil"></i>
                                </button>
                                <button class="btn-action btn-delete" onclick="openDeleteModal(<?= $v['id'] ?>, '<?= addslashes($v['name']) ?>')">
                                    <i class="bi bi-trash"></i>
                                </button>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php else: ?>
            <div class="empty-state">
                <i class="bi bi-capsule"></i>
                <p>No vaccines found. Click "Add New Vaccine" to get started.</p>
            </div>
            <?php endif; ?>
        </div>

        <!-- Pagination -->
        <?php if ($total_pages > 1): ?>
        <div class="pagination-wrap">
            <a href="?page=<?= $page-1 ?>" class="page-link <?= $page<=1?'disabled':'' ?>">&laquo; Prev</a>
            <?php for ($i=1; $i<=$total_pages; $i++): ?>
                <a href="?page=<?= $i ?>" class="page-link <?= $page==$i?'active':'' ?>"><?= $i ?></a>
            <?php endfor; ?>
            <a href="?page=<?= $page+1 ?>" class="page-link <?= $page>=$total_pages?'disabled':'' ?>">Next &raquo;</a>
        </div>
        <?php endif; ?>
    </div>

    <!-- Legend -->
    <div class="legend-card">
        <strong><i class="bi bi-info-circle" style="color:var(--teal);"></i> Stock Status:</strong>
        <div class="legend-group">
            <span class="stock-status status-adequate">Adequate (100+)</span>
            <span class="stock-status status-sufficient">Sufficient (50–99)</span>
            <span class="stock-status status-low">Low (20–49)</span>
            <span class="stock-status status-critical">Critical (1–19)</span>
            <span class="stock-status status-out">Out of Stock (0)</span>
        </div>
        <strong style="margin-left:8px;">Vaccines:</strong>
        <div class="legend-group">
            <span class="vaccine-badge vaccine-bcg">BCG</span>
            <span class="vaccine-badge vaccine-dpt">DPT</span>
            <span class="vaccine-badge vaccine-opv">OPV</span>
            <span class="vaccine-badge vaccine-hepb">Hepatitis B</span>
            <span class="vaccine-badge vaccine-measles">Measles</span>
        </div>
    </div>

</div>

<!-- ── ADD VACCINE MODAL ── -->
<div id="addModal" class="modal-overlay">
    <div class="modal">
        <div class="modal-head">
            <span class="modal-title"><i class="bi bi-plus-lg" style="color:var(--teal);"></i> Add New Vaccine</span>
            <button class="modal-close" onclick="closeModal('addModal')"><i class="bi bi-x"></i></button>
        </div>
        <form method="POST" action="">
            <div class="modal-body">
                <div class="field">
                    <label>Vaccine Name *</label>
                    <select name="name" id="add_name" required>
                        <option value="">— Select Vaccine —</option>
                        <option value="BCG">BCG (Bacillus Calmette-Guérin)</option>
                        <option value="DPT">DPT (Diphtheria, Pertussis, Tetanus)</option>
                        <option value="OPV">OPV (Oral Polio Vaccine)</option>
                        <option value="Hepatitis B">Hepatitis B</option>
                        <option value="Measles">Measles</option>
                        <option value="custom">Custom / Upcoming Vaccine</option>
                    </select>
                    <small>Select a standard vaccine or use the custom field for upcoming vaccines.</small>
                </div>
                <div class="field" id="customNameField" style="display:none;">
                    <label>Custom Vaccine Name *</label>
                    <input type="text" name="custom_name" id="add_custom_name" placeholder="e.g. COVID-19, RSV, Flu" />
                    <small>Use this for upcoming or non-standard vaccines.</small>
                </div>
                <div class="field">
                    <label>Doses Required *</label>
                    <input type="number" name="doses_required" value="1" min="1" required>
                    <small>Number of doses needed for full immunization.</small>
                </div>
                <div class="field">
                    <label>Stock Quantity *</label>
                    <input type="number" name="stock" value="0" min="0" required>
                    <small>Initial stock. Will decrease automatically when vaccines are administered.</small>
                </div>
                <div class="field">
                    <label>Description</label>
                    <textarea name="description" placeholder="Optional description"></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn-secondary" onclick="closeModal('addModal')">Cancel</button>
                <button type="submit" name="add_vaccine" class="btn-primary">Add Vaccine</button>
            </div>
        </form>
    </div>
</div>

<!-- ── EDIT VACCINE MODAL ── -->
<div id="editModal" class="modal-overlay">
    <div class="modal">
        <div class="modal-head">
            <span class="modal-title"><i class="bi bi-pencil" style="color:var(--amber);"></i> Edit Vaccine</span>
            <button class="modal-close" onclick="closeModal('editModal')"><i class="bi bi-x"></i></button>
        </div>
        <form method="POST" action="">
            <input type="hidden" name="id" id="edit_id">
            <div class="modal-body">
                <div class="field">
                    <label>Vaccine Name *</label>
                    <select name="name" id="edit_name" required>
                        <option value="">— Select Vaccine —</option>
                        <option value="BCG">BCG (Bacillus Calmette-Guérin)</option>
                        <option value="DPT">DPT (Diphtheria, Pertussis, Tetanus)</option>
                        <option value="OPV">OPV (Oral Polio Vaccine)</option>
                        <option value="Hepatitis B">Hepatitis B</option>
                        <option value="Measles">Measles</option>
                        <option value="custom">Custom / Upcoming Vaccine</option>
                    </select>
                    <small>Select a standard vaccine or use the custom field for upcoming vaccines.</small>
                </div>
                <div class="field" id="editCustomNameField" style="display:none;">
                    <label>Custom Vaccine Name *</label>
                    <input type="text" name="custom_name" id="edit_custom_name" placeholder="e.g. COVID-19, RSV, Flu" />
                    <small>Use this for upcoming or non-standard vaccines.</small>
                </div>
                <div class="field">
                    <label>Doses Required *</label>
                    <input type="number" name="doses_required" id="edit_doses" min="1" required>
                </div>
                <div class="field">
                    <label>Stock Quantity *</label>
                    <input type="number" name="stock" id="edit_stock" min="0" required>
                    <small>Current stock. This will be updated automatically when vaccines are administered.</small>
                </div>
                <div class="field">
                    <label>Description</label>
                    <textarea name="description" id="edit_desc"></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn-secondary" onclick="closeModal('editModal')">Cancel</button>
                <button type="submit" name="edit_vaccine" class="btn-amber">Save Changes</button>
            </div>
        </form>
    </div>
</div>

<!-- ── STOCK MODAL ── -->
<div id="stockModal" class="modal-overlay">
    <div class="modal">
        <div class="modal-head">
            <span class="modal-title"><i class="bi bi-box-seam" style="color:var(--blue);"></i> Update Stock</span>
            <button class="modal-close" onclick="closeModal('stockModal')"><i class="bi bi-x"></i></button>
        </div>
        <form method="POST" action="">
            <input type="hidden" name="id" id="stock_id">
            <div class="modal-body">
                <div class="field">
                    <label>Vaccine</label>
                    <input type="text" id="stock_name" disabled>
                </div>
                <div class="field">
                    <label>Current Stock</label>
                    <input type="text" id="current_stock" disabled>
                </div>
                <div class="field">
                    <label>New Stock Quantity *</label>
                    <input type="number" name="stock" id="new_stock" min="0" required>
                    <small>Set the new stock level. This will override the current stock.</small>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn-secondary" onclick="closeModal('stockModal')">Cancel</button>
                <button type="submit" name="update_stock" class="btn-blue">Update Stock</button>
            </div>
        </form>
    </div>
</div>

<!-- ── DELETE CONFIRM MODAL ── -->
<div id="deleteModal" class="modal-overlay">
    <div class="modal">
        <div class="modal-head">
            <span class="modal-title"><i class="bi bi-exclamation-triangle" style="color:var(--red);"></i> Confirm Delete</span>
            <button class="modal-close" onclick="closeModal('deleteModal')"><i class="bi bi-x"></i></button>
        </div>
        <div class="modal-body">
            <p>Are you sure you want to delete <strong id="deleteVaccineName" style="color:var(--white);"></strong>?</p>
            <p style="color:var(--red);font-size:13px;margin-top:8px;">This action cannot be undone!</p>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn-secondary" onclick="closeModal('deleteModal')">Cancel</button>
            <a href="#" id="confirmDeleteBtn" class="btn-danger-solid"><i class="bi bi-trash"></i> Delete</a>
        </div>
    </div>
</div>

<script>
function openModal(id){ document.getElementById(id).classList.add('open'); document.body.style.overflow='hidden'; }
function closeModal(id){ document.getElementById(id).classList.remove('open'); document.body.style.overflow=''; }

document.querySelectorAll('.modal-overlay').forEach(ov=>{
    ov.addEventListener('click', e=>{ if(e.target===ov) closeModal(ov.id); });
});
document.addEventListener('keydown', function(e){
    if(e.key==='Escape'){ const o=document.querySelector('.modal-overlay.open'); if(o) closeModal(o.id); }
});

function toggleCustomName(selectId, inputId, fieldId){
    const select = document.getElementById(selectId);
    const input = document.getElementById(inputId);
    const field = document.getElementById(fieldId);
    const isCustom = select && select.value === 'custom';

    if (field) {
        field.style.display = isCustom ? 'block' : 'none';
    }

    if (input) {
        input.required = isCustom;
        if (!isCustom) {
            input.value = '';
        }
    }
}

function openEditModal(id, name, doses, stock, desc){
    const standardNames = ['BCG', 'DPT', 'OPV', 'Hepatitis B', 'Measles'];
    const editName = document.getElementById('edit_name');
    const editCustomName = document.getElementById('edit_custom_name');

    document.getElementById('edit_id').value = id;
    editName.value = standardNames.includes(name) ? name : 'custom';
    editCustomName.value = standardNames.includes(name) ? '' : name;
    document.getElementById('edit_doses').value = doses;
    document.getElementById('edit_stock').value = stock;
    document.getElementById('edit_desc').value = desc;
    toggleCustomName('edit_name', 'edit_custom_name', 'editCustomNameField');
    openModal('editModal');
}

function openStockModal(id, currentStock, name){
    document.getElementById('stock_id').value = id;
    document.getElementById('stock_name').value = name;
    document.getElementById('current_stock').value = currentStock;
    document.getElementById('new_stock').value = currentStock;
    openModal('stockModal');
}

function openDeleteModal(id, name){
    document.getElementById('deleteVaccineName').textContent = name;
    document.getElementById('confirmDeleteBtn').href = '?delete=' + id;
    openModal('deleteModal');
}

document.getElementById('add_name')?.addEventListener('change', function(){
    toggleCustomName('add_name', 'add_custom_name', 'customNameField');
});

document.getElementById('edit_name')?.addEventListener('change', function(){
    toggleCustomName('edit_name', 'edit_custom_name', 'editCustomNameField');
});

toggleCustomName('add_name', 'add_custom_name', 'customNameField');

toggleCustomName('edit_name', 'edit_custom_name', 'editCustomNameField');

// Auto-hide success messages
setTimeout(function(){
    document.querySelectorAll('.js-auto-hide').forEach(el=>{
        el.style.transition='opacity 0.5s';
        el.style.opacity='0';
        setTimeout(()=>el.style.display='none', 500);
    });
}, 3000);

// Prevent form resubmission on refresh
if(window.history.replaceState){
    window.history.replaceState(null, null, window.location.href);
}
</script>
</body>
</html>
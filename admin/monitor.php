<?php
// admin/monitor.php - Visitor monitoring with login attempts and enhanced map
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

// Get latest visitor record plus aggregated visit stats per visitor_id
$visitors = $db->query("
    SELECT
        latest.visitor_id,
        latest.email,
        latest.page,
        latest.latitude,
        latest.longitude,
        latest.accuracy,
        latest.user_agent,
        latest.ip_address,
        stats.visit_count,
        stats.total_visits,
        stats.first_visit,
        stats.last_visit,
        stats.visit_dates
    FROM visitors latest
    INNER JOIN (
        SELECT
            visitor_id,
            MIN(visited_at) AS first_visit,
            MAX(visited_at) AS last_visit,
            COUNT(DISTINCT DATE(visited_at)) AS visit_count,
            COUNT(*) AS total_visits,
            GROUP_CONCAT(DISTINCT DATE(visited_at) ORDER BY visited_at DESC) AS visit_dates
        FROM visitors
        GROUP BY visitor_id
    ) stats
        ON stats.visitor_id = latest.visitor_id
       AND stats.last_visit = latest.visited_at
    ORDER BY stats.last_visit DESC
")->fetch_all(MYSQLI_ASSOC);

// Get login attempt counts by email
$login_attempts = $db->query("
    SELECT 
        visitor_id,
        email,
        COUNT(*) as attempt_count,
        MAX(attempt_time) as last_attempt,
        MIN(attempt_time) as first_attempt,
        SUM(CASE WHEN success = 1 THEN 1 ELSE 0 END) as successful_attempts
    FROM login_attempts
    GROUP BY visitor_id, email
    ORDER BY last_attempt DESC
")->fetch_all(MYSQLI_ASSOC);

// Create a map of visitor_id -> attempt info
$attempt_map = [];
foreach ($login_attempts as $attempt) {
    $key = $attempt['visitor_id'];
    if (!isset($attempt_map[$key])) {
        $attempt_map[$key] = [
            'rows' => [],
            'total_attempts' => 0,
            'successful_attempts' => 0,
            'failed_attempts' => 0,
            'emails' => [],
            'last_attempt' => null,
        ];
    }

    $attempt_map[$key]['rows'][] = [
        'email' => $attempt['email'],
        'count' => $attempt['attempt_count'],
        'last' => $attempt['last_attempt'],
        'first' => $attempt['first_attempt'],
        'successful' => $attempt['successful_attempts']
    ];

    $attempt_map[$key]['total_attempts'] += (int) ($attempt['attempt_count'] ?? 0);
    $attempt_map[$key]['successful_attempts'] += (int) ($attempt['successful_attempts'] ?? 0);
    $attempt_map[$key]['failed_attempts'] += max(
        0,
        (int) ($attempt['attempt_count'] ?? 0) - (int) ($attempt['successful_attempts'] ?? 0)
    );
    if (!empty($attempt['email'])) {
        $attempt_map[$key]['emails'][] = trim((string) $attempt['email']);
    }
    if (!empty($attempt['last_attempt'])) {
        if ($attempt_map[$key]['last_attempt'] === null || strtotime($attempt['last_attempt']) > strtotime($attempt_map[$key]['last_attempt'])) {
            $attempt_map[$key]['last_attempt'] = $attempt['last_attempt'];
        }
    }
}

// Sort visitors by latest activity (visit or login attempt), newest first.
usort($visitors, function ($a, $b) use ($attempt_map) {
    $aAttempt = $attempt_map[$a['visitor_id']]['last_attempt'] ?? null;
    $bAttempt = $attempt_map[$b['visitor_id']]['last_attempt'] ?? null;

    $aVisitTs = !empty($a['last_visit']) ? strtotime($a['last_visit']) : 0;
    $bVisitTs = !empty($b['last_visit']) ? strtotime($b['last_visit']) : 0;
    $aAttemptTs = !empty($aAttempt) ? strtotime($aAttempt) : 0;
    $bAttemptTs = !empty($bAttempt) ? strtotime($bAttempt) : 0;

    $aLatest = max($aVisitTs, $aAttemptTs);
    $bLatest = max($bVisitTs, $bAttemptTs);

    return $bLatest <=> $aLatest;
});

// Get total stats
$total_visitors = $db->query("SELECT COUNT(DISTINCT visitor_id) as count FROM visitors")->fetch_assoc()['count'] ?? 0;
$total_visits = $db->query("SELECT COUNT(*) as count FROM visitors")->fetch_assoc()['count'] ?? 0;
$today_visits = $db->query("SELECT COUNT(*) as count FROM visitors WHERE DATE(visited_at) = CURDATE()")->fetch_assoc()['count'] ?? 0;
$total_login_attempts = $db->query("SELECT COUNT(*) as count FROM login_attempts")->fetch_assoc()['count'] ?? 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Visitor Monitor · VaxTrack</title>
    <link rel="preconnect" href="https://fonts.googleapis.com" />
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
    <link href="https://fonts.googleapis.com/css2?family=Syne:wght@700;800&family=DM+Sans:wght@400;500;600;700&display=swap" rel="stylesheet" />
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css" rel="stylesheet" />
    <!-- Leaflet CSS -->
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
    <!-- Leaflet Marker Cluster CSS -->
    <link rel="stylesheet" href="https://unpkg.com/leaflet.markercluster@1.4.1/dist/MarkerCluster.css" />
    <link rel="stylesheet" href="https://unpkg.com/leaflet.markercluster@1.4.1/dist/MarkerCluster.Default.css" />
    <style>
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
        :root {
            --bg: #0D1117;
            --bg-card: rgba(255,255,255,0.03);
            --bg-card-hover: rgba(255,255,255,0.05);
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
            --pink: #EC4899;
            --pink-dim: rgba(236,72,153,0.08);
            --cyan: #06B6D4;
            --cyan-dim: rgba(6,182,212,0.08);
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

        /* Stats */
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
            position: relative;
            overflow: hidden;
        }
        .stat-card::after {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 2px;
            border-radius: 12px 12px 0 0;
        }
        .stat-card:nth-child(1)::after { background: var(--purple); }
        .stat-card:nth-child(2)::after { background: var(--teal); }
        .stat-card:nth-child(3)::after { background: var(--amber); }
        .stat-card:nth-child(4)::after { background: var(--blue); }
        .stat-card:nth-child(5)::after { background: var(--red); }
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
        .stat-card .num.purple { color: var(--purple); }
        .stat-card .num.teal { color: var(--teal); }
        .stat-card .num.amber { color: var(--amber); }
        .stat-card .num.blue { color: var(--blue); }
        .stat-card .num.red { color: var(--red); }
        .stat-card .label {
            font-size: 13px;
            color: var(--muted);
            font-weight: 500;
            margin-top: 2px;
        }

        /* Table */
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
        .table-card .card-header h3 i { color: var(--purple); }
        .table-card .card-header .filter-group {
            display: flex;
            gap: 8px;
            align-items: center;
        }
        .table-card .card-header .filter-group input {
            background: var(--bg);
            border: 1px solid var(--border);
            border-radius: 8px;
            padding: 6px 12px;
            color: var(--text);
            font-size: 13px;
            outline: none;
            transition: border-color 0.2s;
            min-width: 200px;
        }
        .table-card .card-header .filter-group input:focus {
            border-color: var(--purple);
        }
        .table-card .card-header .filter-group input::placeholder {
            color: var(--muted);
        }
        .table-responsive {
            overflow-x: auto;
        }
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
            white-space: nowrap;
        }
        .table-card td {
            padding: 10px 16px;
            border-bottom: 1px solid var(--border);
            color: var(--text);
            vertical-align: middle;
        }
        .table-card tr:last-child td { border-bottom: none; }
        .table-card tr:hover td {
            background: var(--bg-card-hover);
        }
        .table-card .empty-state {
            text-align: center;
            padding: 40px 20px;
            color: var(--muted);
        }
        .table-card .empty-state i {
            font-size: 36px;
            opacity: 0.15;
            display: block;
            margin-bottom: 10px;
        }

        .visitor-id {
            font-family: 'DM Sans', monospace;
            font-size: 12px;
            color: var(--muted);
            max-width: 120px;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
            display: inline-block;
        }

        .badge-attempt {
            padding: 2px 10px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 600;
            display: inline-block;
        }
        .badge-attempt.low { background: var(--green-dim); color: var(--green); }
        .badge-attempt.medium { background: var(--amber-dim); color: var(--amber); }
        .badge-attempt.high { background: var(--red-dim); color: var(--red); }

        .btn-map {
            background: var(--purple-dim);
            color: var(--purple);
            border: 1px solid rgba(139,92,246,0.12);
            padding: 6px 14px;
            border-radius: 8px;
            cursor: pointer;
            font-size: 13px;
            font-weight: 500;
            transition: all 0.2s;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .btn-map:hover {
            background: rgba(139,92,246,0.15);
            transform: translateY(-1px);
            box-shadow: 0 4px 12px rgba(139,92,246,0.2);
        }
        .btn-map:disabled {
            opacity: 0.3;
            cursor: not-allowed;
            transform: none;
        }

        .email-cell {
            font-size: 13px;
            color: var(--text);
            max-width: 180px;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
            display: inline-block;
        }
        .email-cell .no-email {
            color: var(--muted);
            font-style: italic;
            font-size: 12px;
        }

        /* =============================================
           ENHANCED MODAL WITH BEAUTIFUL MAP
           ============================================= */
        .modal-overlay {
            position: fixed;
            inset: 0;
            background: rgba(13,17,23,0.94);
            backdrop-filter: blur(24px);
            display: none;
            align-items: center;
            justify-content: center;
            z-index: 9999;
            padding: 24px;
            animation: fadeIn 0.3s ease-out;
        }
        .modal-overlay.active {
            display: flex;
        }
        @keyframes fadeIn {
            from { opacity: 0; }
            to { opacity: 1; }
        }
        .modal {
            background: var(--bg);
            border: 1px solid var(--border);
            border-radius: 20px;
            max-width: 1000px;
            width: 100%;
            max-height: 92vh;
            overflow: hidden;
            display: flex;
            flex-direction: column;
            animation: slideUp 0.4s cubic-bezier(0.34, 1.56, 0.64, 1);
            box-shadow: 0 32px 80px rgba(0,0,0,0.6);
        }
        @keyframes slideUp {
            from { opacity: 0; transform: translateY(30px) scale(0.96); }
            to { opacity: 1; transform: translateY(0) scale(1); }
        }
        .modal-header {
            padding: 18px 24px;
            border-bottom: 1px solid var(--border);
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-shrink: 0;
            background: var(--bg-card);
        }
        .modal-header h3 {
            font-family: 'Syne', sans-serif;
            font-size: 20px;
            font-weight: 700;
            color: var(--white);
            display: flex;
            align-items: center;
            gap: 12px;
        }
        .modal-header h3 i {
            color: var(--purple);
            font-size: 24px;
            background: var(--purple-dim);
            padding: 8px;
            border-radius: 10px;
        }
        .modal-header h3 span {
            color: var(--muted);
            font-weight: 400;
            font-size: 14px;
            font-family: 'DM Sans', sans-serif;
        }
        .modal-header .close-btn {
            background: var(--red-dim);
            color: var(--red);
            border: 1px solid rgba(255,77,109,0.12);
            width: 38px;
            height: 38px;
            border-radius: 50%;
            cursor: pointer;
            font-size: 18px;
            display: flex;
            align-items: center;
            justify-content: center;
            transition: all 0.2s;
        }
        .modal-header .close-btn:hover {
            background: rgba(255,77,109,0.2);
            transform: rotate(90deg);
        }
        .modal-body {
            padding: 20px 24px;
            overflow-y: auto;
            flex: 1;
            background: var(--bg);
        }

        /* Visitor Info Cards */
        .visitor-info {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 12px;
            margin-bottom: 18px;
        }
        .visitor-info .info-card {
            background: var(--bg-card);
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 12px 16px;
            transition: border-color 0.2s;
        }
        .visitor-info .info-card:hover {
            border-color: rgba(255,255,255,0.1);
        }
        .visitor-info .info-card .label {
            font-size: 10px;
            text-transform: uppercase;
            letter-spacing: 0.06em;
            color: var(--muted);
            font-weight: 600;
        }
        .visitor-info .info-card .value {
            font-size: 14px;
            color: var(--white);
            font-weight: 500;
            margin-top: 4px;
            word-break: break-all;
        }
        .visitor-info .info-card .value .highlight {
            color: var(--purple);
        }
        .visitor-info .info-card .value small {
            font-weight: 400;
            color: var(--muted);
            font-size: 12px;
        }

        /* Map Container */
        .map-wrapper {
            position: relative;
            border-radius: 14px;
            overflow: hidden;
            border: 1px solid var(--border);
            background: var(--bg);
        }
        #map {
            width: 100%;
            height: 420px;
            background: var(--bg);
        }

        /* Map Controls Overlay */
        .map-controls {
            position: absolute;
            bottom: 16px;
            left: 16px;
            right: 16px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
            z-index: 1000;
            pointer-events: none;
        }
        .map-controls > * {
            pointer-events: auto;
        }
        .map-coords-box {
            background: rgba(13,17,23,0.85);
            backdrop-filter: blur(12px);
            border: 1px solid var(--border);
            border-radius: 10px;
            padding: 8px 16px;
            font-size: 13px;
            color: var(--muted);
            display: flex;
            align-items: center;
            gap: 16px;
            flex-wrap: wrap;
        }
        .map-coords-box strong {
            color: var(--white);
        }
        .map-coords-box .coord-icon {
            color: var(--purple);
        }
        .map-actions {
            display: flex;
            gap: 8px;
        }
        .map-actions button {
            background: rgba(13,17,23,0.85);
            backdrop-filter: blur(12px);
            border: 1px solid var(--border);
            border-radius: 10px;
            padding: 8px 14px;
            color: var(--text);
            font-size: 13px;
            cursor: pointer;
            transition: all 0.2s;
            display: flex;
            align-items: center;
            gap: 6px;
            font-family: 'DM Sans', sans-serif;
        }
        .map-actions button:hover {
            background: var(--bg-card);
            border-color: var(--purple);
            color: var(--white);
        }
        .map-actions button i {
            color: var(--purple);
        }

        /* Custom Marker Styles */
        .custom-marker {
            width: 16px;
            height: 16px;
            border-radius: 50%;
            border: 3px solid var(--bg);
            box-shadow: 0 0 24px rgba(139,92,246,0.5), 0 0 48px rgba(139,92,246,0.15);
            cursor: pointer;
            transition: all 0.3s cubic-bezier(0.34, 1.56, 0.64, 1);
            background: var(--purple);
            position: relative;
        }
        .custom-marker::after {
            content: '';
            position: absolute;
            inset: -4px;
            border-radius: 50%;
            border: 2px solid rgba(139,92,246,0.2);
            animation: ripple 2s ease-out infinite;
        }
        @keyframes ripple {
            0% { transform: scale(1); opacity: 1; }
            100% { transform: scale(1.6); opacity: 0; }
        }
        .custom-marker:hover {
            transform: scale(1.4);
            box-shadow: 0 0 32px rgba(139,92,246,0.7);
        }

        .custom-marker.pulse {
            animation: pulse-marker 2s ease-in-out infinite;
        }
        @keyframes pulse-marker {
            0%, 100% { transform: scale(1); }
            50% { transform: scale(1.2); }
        }

        /* Leaflet Popup Customization */
        .leaflet-popup-content-wrapper {
            background: var(--bg) !important;
            color: var(--text) !important;
            border: 1px solid var(--border) !important;
            border-radius: 14px !important;
            box-shadow: 0 8px 40px rgba(0,0,0,0.6) !important;
            padding: 4px !important;
        }
        .leaflet-popup-tip {
            background: var(--bg) !important;
        }
        .leaflet-popup-content {
            font-family: 'DM Sans', sans-serif;
            font-size: 13px;
            line-height: 1.7;
            min-width: 220px;
            padding: 8px 4px !important;
        }
        .leaflet-popup-content .popup-title {
            font-weight: 700;
            color: var(--white);
            font-size: 15px;
            border-bottom: 1px solid var(--border);
            padding-bottom: 8px;
            margin-bottom: 8px;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .leaflet-popup-content .popup-title i {
            color: var(--purple);
        }
        .leaflet-popup-content .popup-row {
            display: flex;
            justify-content: space-between;
            padding: 4px 0;
            font-size: 13px;
        }
        .leaflet-popup-content .popup-row .popup-label {
            color: var(--muted);
        }
        .leaflet-popup-content .popup-row .popup-value {
            color: var(--white);
            font-weight: 500;
        }
        .leaflet-popup-close-button {
            color: var(--muted) !important;
            font-size: 18px !important;
            padding: 8px !important;
        }
        .leaflet-popup-close-button:hover {
            color: var(--white) !important;
        }

        /* Leaflet Controls */
        .leaflet-control-zoom {
            border: 1px solid var(--border) !important;
            border-radius: 10px !important;
            overflow: hidden;
            box-shadow: 0 4px 16px rgba(0,0,0,0.3) !important;
        }
        .leaflet-control-zoom a {
            background: var(--bg) !important;
            color: var(--white) !important;
            border-color: var(--border) !important;
            transition: background 0.2s !important;
            width: 36px !important;
            height: 36px !important;
            line-height: 36px !important;
        }
        .leaflet-control-zoom a:hover {
            background: var(--bg-card) !important;
            color: var(--purple) !important;
        }

        /* Leaflet Attribution - Hidden */
        .leaflet-control-attribution {
            display: none !important;
        }

        /* Cluster Styles */
        .marker-cluster {
            background: rgba(139,92,246,0.15) !important;
            border: 2px solid var(--purple) !important;
            border-radius: 50% !important;
            width: 40px !important;
            height: 40px !important;
            display: flex !important;
            align-items: center !important;
            justify-content: center !important;
            font-family: 'Syne', sans-serif !important;
            font-weight: 700 !important;
            color: var(--white) !important;
            font-size: 14px !important;
            box-shadow: 0 4px 20px rgba(139,92,246,0.3) !important;
        }
        .marker-cluster div {
            background: var(--purple) !important;
            border-radius: 50% !important;
            width: 32px !important;
            height: 32px !important;
            display: flex !important;
            align-items: center !important;
            justify-content: center !important;
            font-size: 12px !important;
            font-weight: 700 !important;
            color: var(--white) !important;
        }

        /* Responsive */
        @media (max-width: 1024px) {
            .stats-grid { grid-template-columns: repeat(3, 1fr); }
            .sidebar { width: 210px; }
            .app { margin-left: 210px; padding: 20px 20px 30px; }
            .visitor-info { grid-template-columns: repeat(2, 1fr); }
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
            .sidebar-brand .logo { font-size: 20px; }
            .modal { max-width: 100%; margin: 10px; max-height: 95vh; }
            .visitor-info { grid-template-columns: 1fr 1fr; gap: 8px; }
            .visitor-info .info-card { padding: 10px 12px; }
            #map { height: 300px; }
            .table-card th, .table-card td { padding: 8px 10px; font-size: 12px; }
            .visitor-id { max-width: 80px; }
            .email-cell { max-width: 120px; }
            .table-card .card-header .filter-group input { min-width: 150px; }
            .map-controls { flex-direction: column; align-items: stretch; bottom: 12px; left: 12px; right: 12px; }
            .map-coords-box { justify-content: center; font-size: 12px; }
            .map-actions { justify-content: center; }
        }
        @media (max-width: 480px) {
            .stats-grid { grid-template-columns: 1fr; }
            .sidebar .nav-link { font-size: 12px; padding: 6px 10px; }
            .app { padding: 12px 12px 20px; }
            #map { height: 250px; }
            .modal-header h3 { font-size: 16px; }
            .modal-body { padding: 12px 16px; }
            .modal-header { padding: 12px 16px; }
            .visitor-info { grid-template-columns: 1fr; }
            .table-card .card-header .filter-group input { min-width: 120px; font-size: 12px; }
            .modal-header h3 span { display: none; }
            .map-coords-box { font-size: 11px; gap: 8px; flex-wrap: wrap; }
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
        <a href="vaccines.php" class="nav-link"><i class="bi bi-capsule"></i> Vaccines</a>
        <a href="monitor.php" class="nav-link active monitor-btn"><i class="bi bi-geo-alt"></i> Monitor</a>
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

    <!-- Stats -->
    <div class="stats-grid">
        <div class="stat-card">
            <div class="num purple"><?= $total_visitors ?></div>
            <div class="label">Total Visitors</div>
        </div>
        <div class="stat-card">
            <div class="num teal"><?= $total_visits ?></div>
            <div class="label">Total Visits</div>
        </div>
        <div class="stat-card">
            <div class="num amber"><?= $today_visits ?></div>
            <div class="label">Today's Visits</div>
        </div>
        <div class="stat-card">
            <div class="num blue"><?= count($visitors) ?></div>
            <div class="label">Unique Visitors</div>
        </div>
        <div class="stat-card">
            <div class="num red"><?= $total_login_attempts ?></div>
            <div class="label">Total Login Attempts</div>
        </div>
    </div>

    <!-- Table -->
    <div class="table-card">
        <div class="card-header">
            <h3><i class="bi bi-list-ul"></i> Visitor Activity Log</h3>
            <div class="filter-group">
                <input type="text" id="searchInput" placeholder="Search visitor ID or email..." />
                <span style="color:var(--muted);font-size:13px;"><?= count($visitors) ?> records</span>
            </div>
        </div>
        <div class="table-responsive">
            <?php if (count($visitors) > 0): ?>
            <table id="visitorTable">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Visitor ID</th>
                        <th>Email</th>
                        <th>Page</th>
                        <th>Login Attempts</th>
                        <th>Successful</th>
                        <th>Failed</th>
                        <th>First Visit</th>
                        <th>Last Visit</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php $i = 1; foreach ($visitors as $visitor): 
                        $attempt_info = $attempt_map[$visitor['visitor_id']] ?? null;
                        $total_attempts = (int) ($attempt_info['total_attempts'] ?? 0);
                        $successful_attempts = (int) ($attempt_info['successful_attempts'] ?? 0);
                        $failed_attempts = (int) ($attempt_info['failed_attempts'] ?? 0);

                        $emails = [];
                        if (!empty($attempt_info['emails']) && is_array($attempt_info['emails'])) {
                            $emails = $attempt_info['emails'];
                        }
                        if (!empty($visitor['email'])) {
                            $emails[] = trim((string) $visitor['email']);
                        }
                        $emails = array_values(array_unique(array_filter($emails)));

                        $email_display = !empty($emails) ? implode(', ', $emails) : 'N/A';
                        $attempt_class = $total_attempts <= 2 ? 'low' : ($total_attempts <= 5 ? 'medium' : 'high');
                        $display_email = $email_display !== 'N/A' ? $email_display : '<span class="no-email">No email recorded</span>';

                        $display_page = $visitor['page'] ?? 'index';
                        if ($total_attempts > 0) {
                            $display_page = 'patient/portal.php';
                        }

                        $display_last_visit = !empty($visitor['last_visit']) ? $visitor['last_visit'] : ($attempt_info['last_attempt'] ?? null);
                    ?>
                    <tr>
                        <td><?= $i++ ?></td>
                        <td>
                            <span class="visitor-id" title="<?= htmlspecialchars($visitor['visitor_id']) ?>">
                                <?= substr(htmlspecialchars($visitor['visitor_id']), 0, 12) ?>...
                            </span>
                        </td>
                        <td>
                            <span class="email-cell" title="<?= htmlspecialchars($email_display) ?>">
                                <?= $display_email ?>
                            </span>
                        </td>
                        <td>
                            <span class="badge-attempt low" style="background:var(--purple-dim);color:var(--purple);font-size:10px;">
                                <?= htmlspecialchars($display_page) ?>
                            </span>
                        </td>
                        <td>
                            <span class="badge-attempt <?= $attempt_class ?>">
                                <?= $total_attempts ?> attempt<?= $total_attempts != 1 ? 's' : '' ?>
                            </span>
                        </td>
                        <td>
                            <span class="badge-attempt low">
                                <?= $successful_attempts ?>
                            </span>
                        </td>
                        <td>
                            <span class="badge-attempt <?= $failed_attempts > 0 ? 'high' : 'low' ?>">
                                <?= $failed_attempts ?>
                            </span>
                        </td>
                        <td><?= !empty($visitor['first_visit']) ? date('M d, Y H:i', strtotime($visitor['first_visit'])) : '—' ?></td>
                        <td><?= !empty($display_last_visit) ? date('M d, Y H:i', strtotime($display_last_visit)) : '—' ?></td>
                        <td>
                            <button class="btn-map" onclick="openMap('<?= addslashes($visitor['visitor_id']) ?>', '<?= $visitor['latitude'] ?>', '<?= $visitor['longitude'] ?>', '<?= addslashes($email_display) ?>', '<?= $total_attempts ?>', '<?= !empty($display_last_visit) ? date('M d, Y H:i', strtotime($display_last_visit)) : '' ?>')">
                                <i class="bi bi-map"></i> View Map
                            </button>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php else: ?>
            <div class="empty-state">
                <i class="bi bi-inbox"></i>
                <p>No visitors recorded yet</p>
            </div>
            <?php endif; ?>
        </div>
    </div>

</div>

<!-- Enhanced Map Modal -->
<div class="modal-overlay" id="mapModal">
    <div class="modal">
        <div class="modal-header">
            <h3>
                <i class="bi bi-geo-alt-fill"></i>
                Visitor Location
                <span>— Live tracking</span>
            </h3>
            <button class="close-btn" onclick="closeMap()"><i class="bi bi-x-lg"></i></button>
        </div>
        <div class="modal-body">
            <!-- Visitor Info Cards -->
            <div class="visitor-info" id="visitorInfo">
                <div class="info-card">
                    <div class="label">Visitor ID</div>
                    <div class="value" id="modalVisitorId">-</div>
                </div>
                <div class="info-card">
                    <div class="label">Email Address</div>
                    <div class="value" id="modalEmail">-</div>
                </div>
                <div class="info-card">
                    <div class="label">Login Attempts</div>
                    <div class="value" id="modalAttempts">-</div>
                </div>
                <div class="info-card">
                    <div class="label">Last Visit</div>
                    <div class="value" id="modalLastVisit">-</div>
                </div>
            </div>

            <!-- Map -->
            <div class="map-wrapper">
                <div id="map"></div>
                <div class="map-controls">
                    <div class="map-coords-box">
                        <span><i class="bi bi-crosshair coord-icon"></i> <strong id="modalLat">-</strong>, <strong id="modalLng">-</strong></span>
                        <span id="modalAccuracy" style="font-size:12px;color:var(--muted);">
                            <i class="bi bi-satellite"></i> GPS
                        </span>
                    </div>
                    <div class="map-actions">
                        <button onclick="centerMap()" title="Center map on location">
                            <i class="bi bi-crosshair"></i> Center
                        </button>
                        <button onclick="zoomIn()" title="Zoom in">
                            <i class="bi bi-zoom-in"></i>
                        </button>
                        <button onclick="zoomOut()" title="Zoom out">
                            <i class="bi bi-zoom-out"></i>
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Leaflet JS -->
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<!-- Leaflet Marker Cluster -->
<script src="https://unpkg.com/leaflet.markercluster@1.4.1/dist/leaflet.markercluster.js"></script>
<script>
    let mapInstance = null;
    let markerInstance = null;
    let currentLat = 0;
    let currentLng = 0;

    function openMap(visitorId, lat, lng, email, attempts, lastVisit) {
        // Show modal
        document.getElementById('mapModal').classList.add('active');
        document.body.style.overflow = 'hidden';
        
        // Update visitor info
        document.getElementById('modalVisitorId').textContent = visitorId;
        document.getElementById('modalEmail').textContent = email || 'N/A';
        document.getElementById('modalAttempts').textContent = attempts + ' attempt' + (attempts != 1 ? 's' : '');
        document.getElementById('modalLastVisit').textContent = lastVisit || 'N/A';
        
        currentLat = parseFloat(lat);
        currentLng = parseFloat(lng);
        document.getElementById('modalLat').textContent = currentLat.toFixed(6);
        document.getElementById('modalLng').textContent = currentLng.toFixed(6);
        
        const accuracyEl = document.getElementById('modalAccuracy');
        accuracyEl.innerHTML = '<i class="bi bi-satellite"></i> GPS • Live';
        
        if (isNaN(currentLat) || isNaN(currentLng)) {
            document.getElementById('map').innerHTML = `
                <div style="display:flex;flex-direction:column;align-items:center;justify-content:center;height:100%;color:var(--muted);gap:12px;">
                    <i class="bi bi-exclamation-triangle" style="font-size:48px;color:var(--red);"></i>
                    <span>Invalid coordinates</span>
                    <span style="font-size:13px;">No location data available for this visitor</span>
                </div>
            `;
            return;
        }
        
        setTimeout(function() {
            const mapContainer = document.getElementById('map');
            
            if (mapInstance) {
                mapInstance.remove();
                mapInstance = null;
            }
            
            // Create map with enhanced settings
            mapInstance = L.map(mapContainer, {
                center: [currentLat, currentLng],
                zoom: 16,
                zoomControl: true,
                attributionControl: false,
                fadeAnimation: true,
                zoomAnimation: true,
                markerZoomAnimation: true
            });
            
            // Custom dark tile layer with better styling
            L.tileLayer('https://{s}.basemaps.cartocdn.com/dark_all/{z}/{x}/{y}{r}.png', {
                maxZoom: 19,
                attribution: '',
                subdomains: 'abcd'
            }).addTo(mapInstance);
            
            // Add a subtle grid overlay for better depth
            L.gridLayer({
                opacity: 0.05
            }).addTo(mapInstance);
            
            // Create custom enhanced marker
            const icon = L.divIcon({
                className: 'custom-marker pulse',
                html: '<div style="width:100%;height:100%;border-radius:50%;background:var(--purple);"></div>',
                iconSize: [16, 16],
                iconAnchor: [8, 8],
                popupAnchor: [0, -16]
            });
            
            // Create marker with popup
            const popupContent = `
                <div class="popup-title">
                    <i class="bi bi-geo-alt-fill"></i> Visitor Location
                </div>
                <div class="popup-row">
                    <span class="popup-label">Visitor ID</span>
                    <span class="popup-value">${visitorId.substring(0, 20)}...</span>
                </div>
                <div class="popup-row">
                    <span class="popup-label">Email</span>
                    <span class="popup-value">${email || 'N/A'}</span>
                </div>
                <div class="popup-row">
                    <span class="popup-label">Attempts</span>
                    <span class="popup-value">${attempts}</span>
                </div>
                <div class="popup-row">
                    <span class="popup-label">Last Visit</span>
                    <span class="popup-value">${lastVisit || 'N/A'}</span>
                </div>
                <div class="popup-row" style="border-top:1px solid var(--border);padding-top:6px;margin-top:4px;">
                    <span class="popup-label">Coordinates</span>
                    <span class="popup-value">${currentLat.toFixed(6)}, ${currentLng.toFixed(6)}</span>
                </div>
            `;
            
            markerInstance = L.marker([currentLat, currentLng], {
                icon: icon,
                title: 'Visitor Location'
            }).addTo(mapInstance);
            
            markerInstance.bindPopup(popupContent, {
                maxWidth: 280,
                className: 'custom-popup'
            });
            
            // Open popup after a short delay
            setTimeout(function() {
                if (markerInstance) {
                    markerInstance.openPopup();
                }
            }, 400);
            
            // Add a pulsing circle around the marker
            const circle = L.circle([currentLat, currentLng], {
                radius: 50,
                color: 'var(--purple)',
                fillColor: 'var(--purple)',
                fillOpacity: 0.1,
                weight: 2,
                opacity: 0.4,
                className: 'pulse-circle'
            }).addTo(mapInstance);
            
            // Animate circle radius
            let growing = true;
            setInterval(function() {
                if (!mapInstance) return;
                const currentRadius = circle.getRadius();
                if (growing) {
                    if (currentRadius < 120) {
                        circle.setRadius(currentRadius + 2);
                    } else {
                        growing = false;
                    }
                } else {
                    if (currentRadius > 40) {
                        circle.setRadius(currentRadius - 2);
                    } else {
                        growing = true;
                    }
                }
            }, 50);
            
            // Update map size after render
            setTimeout(function() {
                if (mapInstance) {
                    mapInstance.invalidateSize();
                }
            }, 300);
            
            // Store map instance for center/zoom functions
            window.mapInstance = mapInstance;
            
        }, 200);
    }

    function closeMap() {
        document.getElementById('mapModal').classList.remove('active');
        document.body.style.overflow = '';
        if (mapInstance) {
            mapInstance.remove();
            mapInstance = null;
        }
        markerInstance = null;
        window.mapInstance = null;
    }

    function centerMap() {
        if (mapInstance && !isNaN(currentLat) && !isNaN(currentLng)) {
            mapInstance.setView([currentLat, currentLng], 16, {
                animate: true,
                duration: 0.5
            });
            if (markerInstance) {
                markerInstance.openPopup();
            }
        }
    }

    function zoomIn() {
        if (mapInstance) {
            mapInstance.zoomIn();
        }
    }

    function zoomOut() {
        if (mapInstance) {
            mapInstance.zoomOut();
        }
    }

    // Close modal on background click
    document.getElementById('mapModal').addEventListener('click', function(e) {
        if (e.target === this) {
            closeMap();
        }
    });

    // Close modal on Escape key
    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape') {
            closeMap();
        }
    });

    // Search functionality
    document.getElementById('searchInput').addEventListener('input', function() {
        const searchTerm = this.value.toLowerCase();
        const rows = document.querySelectorAll('#visitorTable tbody tr');
        
        rows.forEach(row => {
            const text = row.textContent.toLowerCase();
            row.style.display = text.includes(searchTerm) ? '' : 'none';
        });
    });
</script>
</body>
</html>
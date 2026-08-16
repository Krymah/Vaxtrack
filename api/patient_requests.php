<?php
// api/patient_requests.php - API endpoint for patient requests
header('Content-Type: application/json');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE');
header('Access-Control-Allow-Headers: Content-Type');

require_once '../includes/config.php';
require_once '../includes/functions.php';

$db = Database::getInstance()->getConnection();
$action = $_GET['action'] ?? '';

ensureRequestColumns($db);

$isAdmin = isset($_SESSION['admin_logged_in']) && $_SESSION['admin_logged_in'] === true;
$isPatient = isset($_SESSION['patient_logged_in']) && $_SESSION['patient_logged_in'] === true;

function jsonResponse(array $payload, int $code = 200): void {
    http_response_code($code);
    echo json_encode($payload);
    exit;
}

function readJsonBody(): array {
    $raw = file_get_contents('php://input');
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function validRequestStatus(string $status): bool {
    return in_array($status, ['pending', 'approved', 'completed', 'rejected'], true);
}

function mapPatientStatus(string $status): string {
    if ($status === 'upcoming') {
        return 'approved';
    }
    if ($status === 'cancelled') {
        return 'rejected';
    }
    return validRequestStatus($status) ? $status : 'pending';
}

function parseDoseNumber(string $dose): int {
    if (preg_match('/(\d+)/', $dose, $m)) {
        return max(1, (int) $m[1]);
    }
    return 1;
}

function getVaccineIdByName(mysqli $db, string $name): ?int {
    $stmt = $db->prepare('SELECT id FROM vaccines WHERE name = ? LIMIT 1');
    $stmt->bind_param('s', $name);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    if ($row) {
        return (int) $row['id'];
    }

    $aliases = ['OPV' => 'Polio', 'Hep B' => 'Hepatitis B'];
    if (isset($aliases[$name])) {
        $alias = $aliases[$name];
        $stmt = $db->prepare('SELECT id FROM vaccines WHERE name = ? LIMIT 1');
        $stmt->bind_param('s', $alias);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        if ($row) {
            return (int) $row['id'];
        }
    }

    $like = '%' . $name . '%';
    $stmt = $db->prepare('SELECT id FROM vaccines WHERE name LIKE ? LIMIT 1');
    $stmt->bind_param('s', $like);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    return $row ? (int) $row['id'] : null;
}

function patientCanRequest(mysqli $db, int $patient_id): bool {
    $stmt = $db->prepare(
        "SELECT id FROM patient_requests WHERE patient_id = ? AND status IN ('pending', 'approved') LIMIT 1"
    );
    $stmt->bind_param('i', $patient_id);
    $stmt->execute();
    return $stmt->get_result()->num_rows === 0;
}

function ensureRequestColumns(mysqli $db): void {
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;
    $cols = [];
    $res = $db->query("SHOW COLUMNS FROM patient_requests");
    while ($row = $res->fetch_assoc()) {
        $cols[$row['Field']] = true;
    }
    if (!isset($cols['scheduled_date'])) {
        $db->query('ALTER TABLE patient_requests ADD COLUMN scheduled_date DATE NULL DEFAULT NULL AFTER request_date');
    }
    if (!isset($cols['linked_vaccine_id'])) {
        $db->query('ALTER TABLE patient_requests ADD COLUMN linked_vaccine_id INT NULL DEFAULT NULL AFTER scheduled_date');
    }
}

function syncPatientRequests(mysqli $db, int $patient_id, array $requests): array {
    $synced = 0;
    $errors = [];

    foreach ($requests as $req) {
        $request_id = intval($req['id'] ?? 0);
        $vaccine = trim($req['vaccine'] ?? '');
        $dose = trim($req['dose'] ?? '');
        $request_date = trim($req['date'] ?? '');
        $status = mapPatientStatus((string) ($req['status'] ?? 'pending'));

        if ($vaccine === '' || $dose === '' || $request_date === '') {
            $errors[] = 'Missing vaccine, dose, or date';
            continue;
        }

        if ($request_id > 0) {
            $update = $db->prepare('
                UPDATE patient_requests
                SET vaccine = ?, dose = ?, request_date = ?, status = ?, updated_at = NOW()
                WHERE id = ? AND patient_id = ?
            ');
            $update->bind_param('ssssii', $vaccine, $dose, $request_date, $status, $request_id, $patient_id);
            if ($update->execute() && $update->affected_rows >= 0) {
                $synced++;
            } else {
                $errors[] = $update->error ?: 'Request not found';
            }
            continue;
        }

        $check = $db->prepare("SELECT id, status FROM patient_requests WHERE patient_id = ? AND vaccine = ? AND dose = ? AND request_date = ? AND status IN ('pending', 'approved')");
        $check->bind_param('isss', $patient_id, $vaccine, $dose, $request_date);
        $check->execute();
        $existing = $check->get_result()->fetch_assoc();

        if ($existing) {
            if ($existing['status'] !== $status) {
                $update = $db->prepare('UPDATE patient_requests SET status = ?, updated_at = NOW() WHERE id = ?');
                $update->bind_param('si', $status, $existing['id']);
                if ($update->execute()) {
                    $synced++;
                } else {
                    $errors[] = $update->error;
                }
            }
            continue;
        }

        $stmt = $db->prepare('
            INSERT INTO patient_requests
            (patient_id, vaccine, dose, request_date, status, created_at)
            VALUES (?, ?, ?, ?, ?, NOW())
        ');
        $stmt->bind_param('issss', $patient_id, $vaccine, $dose, $request_date, $status);
        if ($stmt->execute()) {
            $synced++;
        } else {
            $errors[] = $stmt->error;
        }
    }

    return ['synced' => $synced, 'errors' => $errors];
}

switch ($action) {
    case 'get_requests':
        if (!$isAdmin) {
            jsonResponse(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $stmt = $db->prepare('
            SELECT pr.*, p.name as patient_name, p.phone as patient_phone, p.email as patient_email
            FROM patient_requests pr
            JOIN patients p ON pr.patient_id = p.id
            ORDER BY pr.created_at DESC
        ');
        $stmt->execute();
        $requests = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        jsonResponse(['success' => true, 'data' => $requests]);
        break;

    case 'get_my_requests':
        if (!$isPatient || empty($_SESSION['patient_id'])) {
            jsonResponse(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $patient_id = intval($_SESSION['patient_id']);
        $stmt = $db->prepare('
            SELECT id, patient_id, vaccine, dose, request_date, scheduled_date, status, admin_note, created_at, updated_at
            FROM patient_requests
            WHERE patient_id = ?
            ORDER BY created_at DESC
        ');
        $stmt->bind_param('i', $patient_id);
        $stmt->execute();
        $requests = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        jsonResponse(['success' => true, 'data' => $requests]);
        break;

    case 'submit_request':
        if (!$isPatient || empty($_SESSION['patient_id'])) {
            jsonResponse(['success' => false, 'message' => 'Please sign in again and retry.'], 401);
        }

        $data = readJsonBody();
        $patient_id = intval($_SESSION['patient_id']);

        if (!patientCanRequest($db, $patient_id)) {
            jsonResponse([
                'success' => false,
                'message' => 'You already have an active vaccination request. Please check your schedule for progress.',
            ], 400);
        }

        $db->begin_transaction();
        try {
            reactivatePatientFromArchive($db, $patient_id);
            $result = syncPatientRequests($db, $patient_id, [$data]);

            if ($result['synced'] > 0) {
                $db->commit();
                jsonResponse([
                    'success' => true,
                    'message' => 'Request submitted successfully',
                    'synced' => $result['synced'],
                ]);
            }

            $db->rollback();
        } catch (Exception $e) {
            $db->rollback();
            jsonResponse([
                'success' => false,
                'message' => 'Failed to submit request',
            ], 500);
        }

        jsonResponse([
            'success' => false,
            'message' => $result['errors'][0] ?? 'Failed to submit request',
            'errors' => $result['errors'],
        ], 400);
        break;

    case 'sync_from_local':
        $data = readJsonBody();
        $requests = $data['requests'] ?? [];
        $patient_id = intval($data['patient_id'] ?? 0);

        if ($patient_id <= 0 || empty($requests)) {
            jsonResponse(['success' => false, 'message' => 'Invalid data'], 400);
        }

        if ($isPatient) {
            $patient_id = intval($_SESSION['patient_id']);
        }

        $result = syncPatientRequests($db, $patient_id, $requests);

        if (!empty($result['errors']) && $result['synced'] === 0) {
            jsonResponse([
                'success' => false,
                'message' => $result['errors'][0],
                'errors' => $result['errors'],
            ], 400);
        }

        jsonResponse([
            'success' => true,
            'synced' => $result['synced'],
            'message' => $result['synced'] . ' requests synced',
        ]);
        break;

    case 'update_status':
        if (!$isAdmin) {
            jsonResponse(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $request_id = intval($_POST['request_id'] ?? 0);
        $status = $_POST['status'] ?? '';
        $admin_note = $_POST['admin_note'] ?? '';

        if ($request_id <= 0 || !validRequestStatus($status)) {
            jsonResponse(['success' => false, 'message' => 'Invalid request'], 400);
        }

        $stmt = $db->prepare('UPDATE patient_requests SET status = ?, admin_note = ?, updated_at = NOW() WHERE id = ?');
        $stmt->bind_param('ssi', $status, $admin_note, $request_id);

        if ($stmt->execute()) {
            jsonResponse(['success' => true, 'message' => 'Status updated']);
        }

        jsonResponse(['success' => false, 'message' => 'Failed to update'], 500);
        break;

    case 'get_patient_requests':
        if (!$isAdmin) {
            jsonResponse(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $patient_id = intval($_GET['patient_id'] ?? $_POST['patient_id'] ?? 0);
        if ($patient_id <= 0) {
            jsonResponse(['success' => false, 'message' => 'Invalid patient'], 400);
        }

        $stmt = $db->prepare('
            SELECT id, patient_id, vaccine, dose, request_date, scheduled_date, status, admin_note, created_at, updated_at
            FROM patient_requests
            WHERE patient_id = ?
            ORDER BY created_at DESC
        ');
        $stmt->bind_param('i', $patient_id);
        $stmt->execute();
        $requests = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        jsonResponse(['success' => true, 'data' => $requests]);
        break;

    case 'accept_request':
        if (!$isAdmin) {
            jsonResponse(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $request_id = intval($_POST['request_id'] ?? readJsonBody()['request_id'] ?? 0);
        if ($request_id <= 0) {
            jsonResponse(['success' => false, 'message' => 'Invalid request'], 400);
        }

        $stmt = $db->prepare('SELECT * FROM patient_requests WHERE id = ?');
        $stmt->bind_param('i', $request_id);
        $stmt->execute();
        $request = $stmt->get_result()->fetch_assoc();

        if (!$request) {
            jsonResponse(['success' => false, 'message' => 'Request not found'], 404);
        }
        if ($request['status'] !== 'pending') {
            jsonResponse(['success' => false, 'message' => 'Only pending requests can be accepted'], 400);
        }

        $vaccine_id = getVaccineIdByName($db, $request['vaccine']) ?? 0;
        $status = 'approved';
        $note = 'Request accepted by admin';
        $update = $db->prepare('UPDATE patient_requests SET status = ?, linked_vaccine_id = NULLIF(?, 0), admin_note = ?, updated_at = NOW() WHERE id = ?');
        $update->bind_param('sisi', $status, $vaccine_id, $note, $request_id);

        if ($update->execute()) {
            jsonResponse([
                'success' => true,
                'message' => 'Request accepted successfully',
                'request' => array_merge($request, ['status' => 'approved', 'linked_vaccine_id' => $vaccine_id]),
            ]);
        }

        jsonResponse(['success' => false, 'message' => 'Failed to accept request'], 500);
        break;

    case 'schedule_next_dose':
        if (!$isAdmin) {
            jsonResponse(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $data = array_merge($_POST, readJsonBody());
        $patient_id = intval($data['patient_id'] ?? 0);
        $vaccine_id = intval($data['vaccine_id'] ?? 0);
        $dose_number = intval($data['dose_number'] ?? 2);
        $schedule_date = trim($data['schedule_date'] ?? '');
        $request_id = intval($data['request_id'] ?? 0);

        if ($patient_id <= 0 || $vaccine_id <= 0 || $schedule_date === '') {
            jsonResponse(['success' => false, 'message' => 'Missing required fields'], 400);
        }

        $db->begin_transaction();
        try {
            $upd = $db->prepare('UPDATE patient_vaccines SET next_dose_date = ? WHERE patient_id = ? AND vaccine_id = ? AND dose_number = ?');
            $prev_dose = max(1, $dose_number - 1);
            $upd->bind_param('siii', $schedule_date, $patient_id, $vaccine_id, $prev_dose);
            $upd->execute();

            $sched = $db->prepare("INSERT INTO schedules (patient_id, vaccine_id, dose_number, schedule_date, status) VALUES (?, ?, ?, ?, 'scheduled')");
            $sched->bind_param('iiis', $patient_id, $vaccine_id, $dose_number, $schedule_date);
            $sched->execute();

            if ($request_id <= 0) {
                $find = $db->prepare("SELECT id FROM patient_requests WHERE patient_id = ? AND status IN ('approved', 'completed') ORDER BY created_at DESC LIMIT 1");
                $find->bind_param('i', $patient_id);
                $find->execute();
                $found = $find->get_result()->fetch_assoc();
                if ($found) {
                    $request_id = (int) $found['id'];
                }
            }

            if ($request_id > 0) {
                $reqUpd = $db->prepare('UPDATE patient_requests SET scheduled_date = ?, updated_at = NOW() WHERE id = ?');
                $reqUpd->bind_param('si', $schedule_date, $request_id);
                $reqUpd->execute();
            }

            $db->commit();
            jsonResponse([
                'success' => true,
                'message' => 'Next dose scheduled successfully',
                'schedule_date' => $schedule_date,
            ]);
        } catch (Exception $e) {
            $db->rollback();
            jsonResponse(['success' => false, 'message' => 'Failed to schedule: ' . $e->getMessage()], 500);
        }
        break;

    case 'get_my_schedule':
        if (!$isPatient || empty($_SESSION['patient_id'])) {
            jsonResponse(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $patient_id = intval($_SESSION['patient_id']);

        $reqStmt = $db->prepare('
            SELECT id, vaccine, dose, request_date, scheduled_date, status, admin_note, created_at
            FROM patient_requests
            WHERE patient_id = ?
            ORDER BY created_at DESC
        ');
        $reqStmt->bind_param('i', $patient_id);
        $reqStmt->execute();
        $requests = $reqStmt->get_result()->fetch_all(MYSQLI_ASSOC);

        $vacStmt = $db->prepare('
            SELECT pv.dose_number, pv.administered_date, pv.next_dose_date, pv.status, v.name AS vaccine_name
            FROM patient_vaccines pv
            JOIN vaccines v ON pv.vaccine_id = v.id
            WHERE pv.patient_id = ?
            ORDER BY pv.administered_date ASC, pv.dose_number ASC
        ');
        $vacStmt->bind_param('i', $patient_id);
        $vacStmt->execute();
        $vaccines = $vacStmt->get_result()->fetch_all(MYSQLI_ASSOC);

        $schedStmt = $db->prepare("
            SELECT s.schedule_date, s.dose_number, v.name AS vaccine_name
            FROM schedules s
            JOIN vaccines v ON s.vaccine_id = v.id
            WHERE s.patient_id = ? AND s.status = 'scheduled'
            ORDER BY s.schedule_date ASC
            LIMIT 1
        ");
        $schedStmt->bind_param('i', $patient_id);
        $schedStmt->execute();
        $upcomingSchedule = $schedStmt->get_result()->fetch_assoc();

        $activeRequest = null;
        foreach ($requests as $req) {
            // Active request should only block/drive schedule while pending or approved.
            if (in_array($req['status'], ['pending', 'approved'], true)) {
                $activeRequest = $req;
                break;
            }
        }

        $resolvedScheduledDate = null;
        $nextSchedule = null;

        foreach ($requests as $req) {
            if (!empty($req['scheduled_date']) && $req['status'] === 'approved') {
                $nextDoseNum = parseDoseNumber($req['dose']) + 1;
                $resolvedScheduledDate = $req['scheduled_date'];
                $nextSchedule = [
                    'vaccine' => $req['vaccine'],
                    'dose' => $nextDoseNum === 2 ? '2nd Dose' : ($nextDoseNum === 3 ? '3rd Dose' : $nextDoseNum . 'th Dose'),
                    'date' => $req['scheduled_date'],
                    'request_id' => (int) $req['id'],
                    'first_dose_date' => $req['request_date'],
                ];
                break;
            }
        }

        if (!$nextSchedule && !empty($vaccines)) {
            foreach (array_reverse($vaccines) as $v) {
                if (!empty($v['next_dose_date'])) {
                    $dn = (int) $v['dose_number'] + 1;
                    $resolvedScheduledDate = $v['next_dose_date'];
                    $nextSchedule = [
                        'vaccine' => $v['vaccine_name'],
                        'dose' => $dn === 2 ? '2nd Dose' : ($dn === 3 ? '3rd Dose' : $dn . 'th Dose'),
                        'date' => $v['next_dose_date'],
                        'request_id' => $activeRequest ? (int) $activeRequest['id'] : 0,
                        'first_dose_date' => $v['administered_date'],
                    ];
                    break;
                }
            }
        }

        if (!$nextSchedule && $upcomingSchedule) {
            $dn = (int) $upcomingSchedule['dose_number'];
            $resolvedScheduledDate = $upcomingSchedule['schedule_date'];
            $nextSchedule = [
                'vaccine' => $upcomingSchedule['vaccine_name'],
                'dose' => $dn === 2 ? '2nd Dose' : ($dn === 3 ? '3rd Dose' : $dn . 'th Dose'),
                'date' => $upcomingSchedule['schedule_date'],
                'request_id' => $activeRequest ? (int) $activeRequest['id'] : 0,
                'first_dose_date' => !empty($vaccines) ? $vaccines[0]['administered_date'] : ($activeRequest['request_date'] ?? null),
            ];
        }

        if ($activeRequest && empty($activeRequest['scheduled_date']) && $resolvedScheduledDate) {
            $activeRequest['scheduled_date'] = $resolvedScheduledDate;
        }

        $progress = [];
        if ($activeRequest) {
            $progress[] = [
                'step' => 'request',
                'label' => 'Request Submitted',
                'status' => $activeRequest['status'] === 'pending' ? 'current' : 'done',
                'date' => $activeRequest['created_at'],
            ];
            $progress[] = [
                'step' => 'approved',
                'label' => 'Request Approved',
                'status' => $activeRequest['status'] === 'approved' && empty($activeRequest['scheduled_date']) ? 'current' : ($activeRequest['status'] !== 'pending' ? 'done' : 'pending'),
                'date' => $activeRequest['status'] !== 'pending' ? $activeRequest['request_date'] : null,
            ];
            $hasFirstDose = count($vaccines) > 0;
            $progress[] = [
                'step' => 'first_dose',
                'label' => '1st Dose Administered',
                'status' => $hasFirstDose ? 'done' : ($activeRequest['status'] === 'approved' ? 'current' : 'pending'),
                'date' => $hasFirstDose ? $vaccines[0]['administered_date'] : null,
            ];
            $progress[] = [
                'step' => 'scheduled',
                'label' => '2nd Dose Scheduled',
                'status' => !empty($activeRequest['scheduled_date']) ? 'done' : ($hasFirstDose ? 'current' : 'pending'),
                'date' => $activeRequest['scheduled_date'] ?? null,
                'detail' => !empty($activeRequest['scheduled_date'])
                    ? 'Next appointment: ' . date('M d, Y', strtotime($activeRequest['scheduled_date']))
                    : ($hasFirstDose ? 'Waiting for admin to set your next dose date' : null),
            ];
            $progress[] = [
                'step' => 'completed',
                'label' => 'Vaccination Complete',
                'status' => $activeRequest['status'] === 'completed' ? 'done' : 'pending',
                'date' => null,
            ];
        }

        jsonResponse([
            'success' => true,
            'can_request' => patientCanRequest($db, $patient_id),
            'active_request' => $activeRequest,
            'next_schedule' => $nextSchedule,
            'vaccines' => $vaccines,
            'progress' => $progress,
            'patient_name' => $_SESSION['patient_name'] ?? '',
        ]);
        break;

    default:
        jsonResponse(['success' => false, 'message' => 'Invalid action'], 400);
}

<?php
require_once '../includes/config.php';
require_once '../includes/functions.php';

// Check authentication
if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    header('Location: index.php');
    exit;
}

// Handle AJAX requests
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_SERVER['HTTP_X_REQUESTED_WITH'])) {
    header('Content-Type: application/json');
    
    $action = $_POST['action'] ?? '';
    $response = ['success' => false, 'message' => 'Invalid action'];
    
    try {
        $db = Database::getInstance()->getConnection();
        ensurePatientExtraColumns($db);
        
        if ($action === 'get_vaccination_history') {
            $patient_id = intval($_POST['patient_id'] ?? 0);
            if ($patient_id <= 0) {
                $response = ['success' => false, 'message' => 'Invalid patient ID'];
            } else {
                $history = getPatientVaccinationHistory($db, $patient_id);
                $response = ['success' => true, 'history' => $history];
            }
        } elseif ($action === 'delete_patient') {
            $id = intval($_POST['id'] ?? 0);
            if ($id <= 0) {
                $response = ['success' => false, 'message' => 'Invalid patient ID'];
            } else {
                // Keep patient account, but clear dashboard/request records so they can request again.
                $db->begin_transaction();
                try {
                    $delVaccines = $db->prepare("DELETE FROM patient_vaccines WHERE patient_id = ?");
                    $delVaccines->bind_param("i", $id);
                    $delVaccines->execute();

                    $delSchedules = $db->prepare("DELETE FROM schedules WHERE patient_id = ?");
                    $delSchedules->bind_param("i", $id);
                    $delSchedules->execute();

                    $delRequests = $db->prepare("DELETE FROM patient_requests WHERE patient_id = ?");
                    $delRequests->bind_param("i", $id);
                    $delRequests->execute();

                    $resetArchive = $db->prepare("UPDATE patients SET archived_to_schedule = 0, archived_at = NULL WHERE id = ?");
                    $resetArchive->bind_param("i", $id);
                    $resetArchive->execute();

                    $db->commit();
                    $response = ['success' => true, 'message' => 'Patient dashboard records deleted. Patient can request again.'];
                } catch (Exception $e) {
                    $db->rollback();
                    $response = ['success' => false, 'message' => 'Failed to delete patient dashboard records'];
                }
            }
        } elseif ($action === 'get_patient') {
            $id = $_POST['id'] ?? 0;
            $stmt = $db->prepare("SELECT * FROM patients WHERE id = ?");
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $patient = $stmt->get_result()->fetch_assoc();
            $response = ['success' => true, 'patient' => $patient];
        } elseif ($action === 'save_patient') {
            $id = $_POST['id'] ?? 0;
            $name = $_POST['name'] ?? '';
            $age = $_POST['age'] ?? 0;
            $phone = $_POST['phone'] ?? '';
            $email = $_POST['email'] ?? '';
            $address = $_POST['address'] ?? '';
            
            if (!preg_match('/^[a-zA-Z\s]+$/', $name)) {
                $response = ['success' => false, 'message' => 'Name must contain only letters and spaces'];
                echo json_encode($response);
                exit;
            }
            if ($age < 0 || $age > 99) {
                $response = ['success' => false, 'message' => 'Age must be between 0 and 99 (2 digits only)'];
                echo json_encode($response);
                exit;
            }
            if (!preg_match('/^\d{11}$/', $phone)) {
                $response = ['success' => false, 'message' => 'Phone number must be exactly 11 digits (numbers only, no letters or special characters)'];
                echo json_encode($response);
                exit;
            }
            
            if ($id) {
                $stmt = $db->prepare("UPDATE patients SET name=?, age=?, phone=?, email=?, address=? WHERE id=?");
                $stmt->bind_param("sisssi", $name, $age, $phone, $email, $address, $id);
                $success = $stmt->execute();
                $response = ['success' => $success, 'message' => $success ? 'Patient updated successfully' : 'Update failed'];
            } else {
                $stmt = $db->prepare("INSERT INTO patients (name, age, phone, email, address) VALUES (?, ?, ?, ?, ?)");
                $stmt->bind_param("sisss", $name, $age, $phone, $email, $address);
                $success = $stmt->execute();
                $response = ['success' => $success, 'message' => $success ? 'Patient added successfully' : 'Add failed'];
            }
        } elseif ($action === 'get_patient_vaccines') {
            $patient_id = $_POST['patient_id'] ?? 0;
            
            // Get all vaccines with doses_required
            $all_vaccines = $db->query("SELECT id, name, doses_required FROM vaccines ORDER BY name");
            $vaccines_list = [];
            while ($v = $all_vaccines->fetch_assoc()) {
                $vaccines_list[] = $v;
            }
            
            $assigned = $db->query("SELECT vaccine_id, dose_number, administered_date, next_dose_date FROM patient_vaccines WHERE patient_id = $patient_id ORDER BY vaccine_id, dose_number");
            $assigned_vaccines = [];
            while ($a = $assigned->fetch_assoc()) {
                $assigned_vaccines[] = $a;
            }

            $pending_requests = [];
            $req_cols = [];
            $col_res = $db->query("SHOW COLUMNS FROM patient_requests");
            while ($col_res && ($c = $col_res->fetch_assoc())) {
                $req_cols[$c['Field']] = true;
            }
            $has_scheduled = isset($req_cols['scheduled_date']);
            $req_sql = $has_scheduled
                ? "SELECT id, vaccine, dose, request_date, scheduled_date, status, administered_date FROM patient_requests WHERE patient_id = ? ORDER BY created_at DESC"
                : "SELECT id, vaccine, dose, request_date, status, administered_date FROM patient_requests WHERE patient_id = ? ORDER BY created_at DESC";
            $req_stmt = $db->prepare($req_sql);
            if ($req_stmt) {
                $req_stmt->bind_param("i", $patient_id);
                $req_stmt->execute();
                $pending_requests = $req_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
                if (!$has_scheduled) {
                    foreach ($pending_requests as &$pr) {
                        $pr['scheduled_date'] = null;
                    }
                    unset($pr);
                }
            }
            
            $response = [
                'success' => true,
                'all_vaccines' => $vaccines_list,
                'assigned_vaccines' => $assigned_vaccines,
                'patient_requests' => $pending_requests
            ];
        } elseif ($action === 'accept_request') {
            $request_id = intval($_POST['request_id'] ?? 0);
            if ($request_id <= 0) {
                $response = ['success' => false, 'message' => 'Invalid request'];
            } else {
                $stmt = $db->prepare("SELECT * FROM patient_requests WHERE id = ?");
                $stmt->bind_param("i", $request_id);
                $stmt->execute();
                $request = $stmt->get_result()->fetch_assoc();

                if (!$request) {
                    $response = ['success' => false, 'message' => 'Request not found'];
                } elseif ($request['status'] !== 'pending') {
                    $response = ['success' => false, 'message' => 'Only pending requests can be accepted'];
                } else {
                    $vaccine_id = 0;
                    $vname = $db->real_escape_string($request['vaccine']);
                    $aliases = ['OPV' => 'Polio', 'Hep B' => 'Hepatitis B'];
                    $lookup = $aliases[$request['vaccine']] ?? $request['vaccine'];
                    $vres = $db->query("SELECT id FROM vaccines WHERE name = '$vname' OR name = '" . $db->real_escape_string($lookup) . "' OR name LIKE '%$vname%' LIMIT 1");
                    if ($vres && $row = $vres->fetch_assoc()) {
                        $vaccine_id = (int) $row['id'];
                    }

                    $upd = $db->prepare("UPDATE patient_requests SET status = 'approved', linked_vaccine_id = NULLIF(?, 0), admin_note = 'Request accepted by admin', updated_at = NOW() WHERE id = ?");
                    $upd->bind_param("ii", $vaccine_id, $request_id);
                    if ($upd->execute()) {
                        $response = ['success' => true, 'message' => 'Request accepted successfully', 'vaccine_id' => $vaccine_id];
                    } else {
                        $response = ['success' => false, 'message' => 'Failed to accept request'];
                    }
                }
            }
        } elseif ($action === 'schedule_next_dose') {
            $patient_id = intval($_POST['patient_id'] ?? 0);
            $vaccine_id = intval($_POST['vaccine_id'] ?? 0);
            $dose_number = intval($_POST['dose_number'] ?? 2);
            $schedule_date = $_POST['schedule_date'] ?? '';
            $request_id = intval($_POST['request_id'] ?? 0);

            if ($patient_id <= 0 || $vaccine_id <= 0 || empty($schedule_date)) {
                $response = ['success' => false, 'message' => 'Missing required fields'];
            } else {
                $prev_dose = max(1, $dose_number - 1);
                $upd = $db->prepare("UPDATE patient_vaccines SET next_dose_date = ? WHERE patient_id = ? AND vaccine_id = ? AND dose_number = ?");
                $upd->bind_param("siii", $schedule_date, $patient_id, $vaccine_id, $prev_dose);
                $upd->execute();

                // Check if this is the final dose
                $check_doses = $db->prepare("SELECT doses_required FROM vaccines WHERE id = ?");
                $check_doses->bind_param("i", $vaccine_id);
                $check_doses->execute();
                $dose_result = $check_doses->get_result();
                $dose_data = $dose_result->fetch_assoc();
                $doses_required = $dose_data ? (int)$dose_data['doses_required'] : 1;
                
                $is_final_dose = ($dose_number >= $doses_required);

                $sched = $db->prepare("INSERT INTO schedules (patient_id, vaccine_id, dose_number, schedule_date, status) VALUES (?, ?, ?, ?, 'scheduled')");
                $sched->bind_param("iiis", $patient_id, $vaccine_id, $dose_number, $schedule_date);
                $sched_ok = $sched->execute();

                if ($request_id <= 0) {
                    $find = $db->prepare("SELECT id FROM patient_requests WHERE patient_id = ? AND status IN ('approved', 'completed') ORDER BY created_at DESC LIMIT 1");
                    $find->bind_param("i", $patient_id);
                    $find->execute();
                    $found = $find->get_result()->fetch_assoc();
                    if ($found) {
                        $request_id = (int) $found['id'];
                    }
                }

                if ($request_id > 0) {
                    $reqUpd = $db->prepare("UPDATE patient_requests SET scheduled_date = ?, updated_at = NOW() WHERE id = ?");
                    $reqUpd->bind_param("si", $schedule_date, $request_id);
                    $reqUpd->execute();
                }

                $response = $sched_ok
                    ? ['success' => true, 'message' => 'Next dose scheduled successfully', 'is_final_dose' => $is_final_dose]
                    : ['success' => false, 'message' => 'Failed to schedule next dose'];
            }
        } elseif ($action === 'assign_vaccine') {
            $patient_id = $_POST['patient_id'] ?? 0;
            $vaccine_id = $_POST['vaccine_id'] ?? 0;
            $administered_date = $_POST['administered_date'] ?? date('Y-m-d');
            $request_id = intval($_POST['request_id'] ?? 0);
            $dose_override = intval($_POST['dose_number'] ?? 0);
            
            // 🔥 CHECK STOCK AVAILABILITY
            $stock_check = $db->prepare("SELECT stock, doses_required, name FROM vaccines WHERE id = ?");
            $stock_check->bind_param("i", $vaccine_id);
            $stock_check->execute();
            $stock_result = $stock_check->get_result();
            $vaccine_data = $stock_result->fetch_assoc();
            
            if (!$vaccine_data) {
                $response = ['success' => false, 'message' => 'Vaccine not found'];
                echo json_encode($response);
                exit;
            }
            
            if ($vaccine_data['stock'] <= 0) {
                $response = ['success' => false, 'message' => 'Vaccine is out of stock. Please restock before administering.'];
                echo json_encode($response);
                exit;
            }
            
            $doses_required = (int) $vaccine_data['doses_required'];
            
            // Check current dose count for this patient-vaccine
            $check = $db->query("SELECT MAX(dose_number) as max_dose FROM patient_vaccines WHERE patient_id = $patient_id AND vaccine_id = $vaccine_id");
            $result = $check->fetch_assoc();
            $current_doses = (int) ($result['max_dose'] ?? 0);
            
            // Determine next dose number
            if ($dose_override > 0) {
                $next_dose = $dose_override;
            } else {
                $next_dose = $current_doses + 1;
            }
            
            // Check if patient has completed all required doses
            $is_complete = ($next_dose > $doses_required);
            
            // If complete, allow admin to override or mark as complete
            if ($is_complete && $dose_override <= 0) {
                $response = [
                    'success' => false, 
                    'message' => "Patient has already completed all $doses_required required dose(s) for this vaccine. Use dose override if needed.",
                    'is_complete' => true,
                    'doses_required' => $doses_required,
                    'current_doses' => $current_doses
                ];
                echo json_encode($response);
                exit;
            }
            
            // 🔥 RECORD THE DOSE
            $stmt = $db->prepare("INSERT INTO patient_vaccines (patient_id, vaccine_id, dose_number, administered_date, next_dose_date) VALUES (?, ?, ?, ?, NULL)");
            $stmt->bind_param("iiis", $patient_id, $vaccine_id, $next_dose, $administered_date);
            
            if ($stmt->execute()) {
                // 🔥 DECREMENT STOCK
                $update_stock = $db->prepare("UPDATE vaccines SET stock = stock - 1 WHERE id = ? AND stock > 0");
                $update_stock->bind_param("i", $vaccine_id);
                $stock_updated = $update_stock->execute();
                
                // Check if stock update was successful
                $stock_check_after = $db->prepare("SELECT stock FROM vaccines WHERE id = ?");
                $stock_check_after->bind_param("i", $vaccine_id);
                $stock_check_after->execute();
                $after_stock = $stock_check_after->get_result()->fetch_assoc();
                
                $dose_text = $next_dose == 1 ? '1st' : ($next_dose == 2 ? '2nd' : ($next_dose == 3 ? '3rd' : $next_dose . 'th'));
                
                // Check if this was the last required dose
                $is_complete_now = ($next_dose >= $doses_required);
                
                $transferred_to_schedule = false;
                if ($is_complete_now) {
                    $transferred_to_schedule = archivePatientToSchedule($db, (int) $patient_id, (int) $vaccine_id);
                }
                
                // Check if stock is now low
                $low_stock_warning = '';
                if ($after_stock && $after_stock['stock'] < 50) {
                    $low_stock_warning = " Warning: Stock is now low (" . $after_stock['stock'] . " remaining).";
                }
                
                // 🔥 UPDATE REQUEST STATUS BASED ON COMPLETION
                $vaccineName = (string)($vaccine_data['name'] ?? '');
                $altVaccineName = '';
                if ($vaccineName === 'Polio') {
                    $altVaccineName = 'OPV';
                } elseif ($vaccineName === 'Hepatitis B') {
                    $altVaccineName = 'Hep B';
                }

                if ($request_id > 0) {
                    $new_status = $is_complete_now ? 'completed' : 'approved';
                    $reqComplete = $db->prepare("UPDATE patient_requests SET status = ?, administered_date = ?, updated_at = NOW() WHERE id = ?");
                    $reqComplete->bind_param("ssi", $new_status, $administered_date, $request_id);
                    $reqComplete->execute();
                } else {
                    // Try to find the latest matching active request for this vaccine.
                    $find_req = $db->prepare("
                        SELECT id
                        FROM patient_requests
                        WHERE patient_id = ?
                          AND status IN ('pending', 'approved')
                          AND (
                            linked_vaccine_id = ?
                            OR vaccine = ?
                            OR vaccine = ?
                            OR vaccine LIKE ?
                            OR vaccine LIKE ?
                          )
                        ORDER BY created_at DESC
                        LIMIT 1
                    ");
                    $vaccine_name_like = '%' . $vaccineName . '%';
                    $alt_vaccine_name_like = '%' . $altVaccineName . '%';
                    $find_req->bind_param("iissss", $patient_id, $vaccine_id, $vaccineName, $altVaccineName, $vaccine_name_like, $alt_vaccine_name_like);
                    $find_req->execute();
                    $found_req = $find_req->get_result()->fetch_assoc();
                    if ($found_req) {
                        $found_id = (int)$found_req['id'];
                        $new_status = $is_complete_now ? 'completed' : 'approved';
                        $reqComplete = $db->prepare("UPDATE patient_requests SET status = ?, administered_date = ?, updated_at = NOW() WHERE id = ?");
                        $reqComplete->bind_param("ssi", $new_status, $administered_date, $found_id);
                        $reqComplete->execute();
                        $request_id = $found_id;
                    }
                }

                // Ensure completion closes any remaining active requests for the same vaccine.
                if ($is_complete_now) {
                    $closeActive = $db->prepare("
                        UPDATE patient_requests
                        SET status = 'completed', administered_date = ?, updated_at = NOW()
                        WHERE patient_id = ?
                          AND status IN ('pending', 'approved')
                          AND (
                            linked_vaccine_id = ?
                            OR vaccine = ?
                            OR vaccine = ?
                            OR vaccine LIKE ?
                            OR vaccine LIKE ?
                          )
                    ");
                    $vaccine_name_like = '%' . $vaccineName . '%';
                    $alt_vaccine_name_like = '%' . $altVaccineName . '%';
                    $closeActive->bind_param("siissss", $administered_date, $patient_id, $vaccine_id, $vaccineName, $altVaccineName, $vaccine_name_like, $alt_vaccine_name_like);
                    $closeActive->execute();
                }
                
                $response = [
                    'success' => true,
                    'message' => "$dose_text dose recorded successfully. Stock decreased to " . ($after_stock ? $after_stock['stock'] : 0) . "." . $low_stock_warning,
                    'dose_number' => $next_dose,
                    'request_id' => $request_id,
                    'needs_schedule' => !$is_complete_now,
                    'remaining_stock' => $after_stock ? $after_stock['stock'] : 0,
                    'is_complete' => $is_complete_now,
                    'transferred_to_schedule' => $transferred_to_schedule,
                    'doses_required' => $doses_required,
                    'current_doses' => $next_dose,
                    'administered_date' => $administered_date
                ];
                if ($transferred_to_schedule) {
                    $response['history'] = getPatientVaccinationHistory($db, (int) $patient_id);
                    $response['message'] .= ' Patient transferred to Schedule records.';
                }
            } else {
                $response = ['success' => false, 'message' => 'Failed to record dose'];
            }
        } elseif ($action === 'remove_vaccine') {
            $patient_id = $_POST['patient_id'] ?? 0;
            $vaccine_id = $_POST['vaccine_id'] ?? 0;
            $dose_number = $_POST['dose_number'] ?? 0;
            
            // First, delete from patient_vaccines
            $stmt = $db->prepare("DELETE FROM patient_vaccines WHERE patient_id = ? AND vaccine_id = ? AND dose_number = ?");
            $stmt->bind_param("iii", $patient_id, $vaccine_id, $dose_number);
            $success = $stmt->execute();
            
            if ($success) {
                // 🔥 RESTORE STOCK when removing a dose
                $restore_stock = $db->prepare("UPDATE vaccines SET stock = stock + 1 WHERE id = ?");
                $restore_stock->bind_param("i", $vaccine_id);
                $restore_stock->execute();
                
                // Reorder dose numbers
                $db->query("SET @count = 0");
                $db->query("UPDATE patient_vaccines SET dose_number = (@count := @count + 1) WHERE patient_id = $patient_id AND vaccine_id = $vaccine_id ORDER BY dose_number");
                
                // If removing a dose, check if we need to update request status back to approved
                $check_doses = $db->prepare("SELECT COUNT(*) as count FROM patient_vaccines WHERE patient_id = ? AND vaccine_id = ?");
                $check_doses->bind_param("ii", $patient_id, $vaccine_id);
                $check_doses->execute();
                $dose_count = $check_doses->get_result()->fetch_assoc()['count'] ?? 0;
                
                // Get vaccine doses required
                $vax_check = $db->prepare("SELECT doses_required FROM vaccines WHERE id = ?");
                $vax_check->bind_param("i", $vaccine_id);
                $vax_check->execute();
                $doses_req = (int)($vax_check->get_result()->fetch_assoc()['doses_required'] ?? 1);
                
                // Update request status if no longer complete
                if ($dose_count < $doses_req) {
                    $find_req = $db->prepare("SELECT id FROM patient_requests WHERE patient_id = ? AND status = 'completed' AND vaccine LIKE ? ORDER BY created_at DESC LIMIT 1");
                    $vaccine_name_like = '%' . $vaccine_id . '%';
                    $find_req->bind_param("is", $patient_id, $vaccine_name_like);
                    $find_req->execute();
                    $found = $find_req->get_result()->fetch_assoc();
                    if ($found) {
                        $reqUpd = $db->prepare("UPDATE patient_requests SET status = 'approved', updated_at = NOW() WHERE id = ?");
                        $reqUpd->bind_param("i", $found['id']);
                        $reqUpd->execute();
                    }
                }
                
                $response = ['success' => true, 'message' => 'Dose removed and stock restored successfully'];
            } else {
                $response = ['success' => false, 'message' => 'Removal failed'];
            }
        }
    } catch (Exception $e) {
        $response = ['success' => false, 'message' => 'Error: ' . $e->getMessage()];
    }
    
    echo json_encode($response);
    exit;
}

// Get active patients (exclude those transferred to schedule records)
$db = Database::getInstance()->getConnection();
ensurePatientExtraColumns($db);
$sql = "SELECT 
            p.id, p.name, p.age, p.phone, p.email, p.address, p.created_at,
            GROUP_CONCAT(DISTINCT CONCAT(v.name, ' (', 
                CASE 
                    WHEN pv.dose_number = 1 THEN '1st Dose'
                    WHEN pv.dose_number = 2 THEN '2nd Dose'
                    WHEN pv.dose_number = 3 THEN '3rd Dose'
                    ELSE CONCAT(pv.dose_number, 'th Dose')
                END,
                CASE 
                    WHEN pv.dose_number >= v.doses_required THEN ' ✓ Complete'
                    ELSE ''
                END
            ) ORDER BY v.name, pv.dose_number SEPARATOR ' | ') as vaccine_doses,
            COUNT(pv.id) as total_doses,
            MAX(CASE WHEN pv.next_dose_date >= CURDATE() THEN pv.next_dose_date END) as next_due_date,
            GROUP_CONCAT(DISTINCT v.id) as vaccine_ids
        FROM patients p
        LEFT JOIN patient_vaccines pv ON p.id = pv.patient_id
        LEFT JOIN vaccines v ON pv.vaccine_id = v.id
        WHERE (p.archived_to_schedule IS NULL OR p.archived_to_schedule = 0)
        GROUP BY p.id
        ORDER BY p.created_at DESC";
$result = $db->query($sql);
$patients = [];
while ($row = $result->fetch_assoc()) {
    $patients[] = $row;
}

$total_patients = count($patients);
$patients_with_vaccines = count(array_filter($patients, fn($p) => $p['total_doses'] > 0));
$patients_without_vaccines = $total_patients - $patients_with_vaccines;
$patients_with_due = count(array_filter($patients, fn($p) => !empty($p['next_due_date'])));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Patient Management · VaxTrack</title>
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
        .btn-add-patient {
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
        .btn-add-patient:hover { background: #00b89a; }

        /* ── TABLE ── */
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
            padding: 10px 16px;
            border-bottom: 1px solid var(--border);
            color: var(--text);
            vertical-align: middle;
        }
        .table-card tr:last-child td { border-bottom: none; }
        .table-card tr:hover td { background: rgba(255,255,255,0.015); }

        /* ── DOSE BADGES ── */
        .dose-badge {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            padding: 2px 10px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 600;
            margin: 2px 2px 2px 0;
            white-space: nowrap;
        }
        .dose-badge-1 { background: rgba(16,185,129,0.12); color: var(--green); }
        .dose-badge-2 { background: var(--blue-dim); color: var(--blue); }
        .dose-badge-3 { background: var(--amber-dim); color: var(--amber); }
        .dose-badge-more { background: var(--red-dim); color: var(--red); }
        .dose-badge-complete { background: rgba(16,185,129,0.2); color: var(--green); border: 1px solid rgba(16,185,129,0.3); }
        .no-vaccine { color: var(--muted); font-size: 12px; font-style: italic; }

        .total-doses-badge {
            padding: 3px 12px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 600;
            display: inline-block;
            background: var(--teal-dim);
            color: var(--teal);
        }
        .zero-doses-badge {
            padding: 3px 12px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 600;
            display: inline-block;
            background: var(--bg-card);
            color: var(--muted);
        }
        .next-due-badge {
            padding: 3px 10px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 600;
            background: var(--amber-dim);
            color: var(--amber);
            display: inline-flex;
            align-items: center;
            gap: 4px;
        }

        /* ── ACTION BUTTONS ── */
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
        }
        .btn-action:hover { opacity: 0.8; }
        .btn-edit { background: var(--amber-dim); color: var(--amber); }
        .btn-delete { background: var(--red-dim); color: var(--red); }
        .btn-vaccine { background: var(--teal-dim); color: var(--teal); }
        .btn-history { background: var(--purple-dim); color: var(--purple); }

        /* ── HISTORY MODAL ── */
        .history-patient-info {
            background: rgba(255,255,255,0.02);
            border: 1px solid var(--border);
            border-radius: 10px;
            padding: 12px 14px;
            margin-bottom: 16px;
            font-size: 13px;
        }
        .history-patient-info strong { color: var(--white); }
        .history-vaccine-block {
            background: rgba(255,255,255,0.02);
            border: 1px solid var(--border);
            border-radius: 10px;
            padding: 12px 14px;
            margin-bottom: 10px;
        }
        .history-vaccine-head {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 8px;
            margin-bottom: 8px;
            flex-wrap: wrap;
        }
        .history-vaccine-head h4 {
            font-size: 14px;
            color: var(--white);
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .history-dose-line {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 6px 0;
            border-top: 1px solid var(--border);
            font-size: 12px;
            color: var(--muted);
            flex-wrap: wrap;
            gap: 6px;
        }
        .transfer-banner {
            background: var(--green-dim);
            border: 1px solid rgba(16,185,129,0.2);
            border-radius: 10px;
            padding: 12px 14px;
            font-size: 13px;
            color: var(--green);
            margin-bottom: 16px;
            display: flex;
            align-items: flex-start;
            gap: 8px;
        }

        /* ── EMPTY STATE ── */
        .empty-state { text-align: center; padding: 40px 20px; color: var(--muted); }
        .empty-state i { font-size: 36px; opacity: 0.15; display: block; margin-bottom: 10px; }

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
            max-width: 480px;
            max-height: 90vh;
            background: #161B22;
            border: 1px solid var(--border);
            border-radius: 16px;
            overflow: hidden;
            display: flex;
            flex-direction: column;
            animation: modalUp 0.2s ease;
        }
        .modal.modal-lg { max-width: 640px; }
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
        .field textarea { resize: vertical; min-height: 70px; }
        .field-error { font-size: 11px; color: var(--red); margin-top: 4px; display: none; }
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
        }
        .btn-danger-solid:hover { opacity: 0.85; }

        /* ── VACCINE MODAL SPECIFICS ── */
        .info-banner {
            background: rgba(75,123,255,0.08);
            border: 1px solid rgba(75,123,255,0.15);
            border-radius: 10px;
            padding: 12px 14px;
            font-size: 13px;
            color: var(--blue);
            margin-bottom: 16px;
            display: flex;
            gap: 8px;
        }
        .vaccine-record-grid { display: grid; grid-template-columns: 1fr auto auto; gap: 10px; align-items: end; margin-bottom: 16px; }
        .section-divider {
            border: none;
            border-top: 1px solid var(--border);
            margin: 16px 0;
        }
        .section-label {
            font-size: 12px;
            font-weight: 600;
            color: var(--muted);
            text-transform: uppercase;
            letter-spacing: 0.04em;
            margin-bottom: 10px;
        }
        .vaccine-item {
            background: rgba(255,255,255,0.02);
            border: 1px solid var(--border);
            border-radius: 10px;
            padding: 12px 14px;
            margin-bottom: 10px;
        }
        .vaccine-item-name {
            font-weight: 600;
            color: var(--white);
            font-size: 13px;
            display: flex;
            align-items: center;
            gap: 6px;
            margin-bottom: 8px;
        }
        .vaccine-item-name i { color: var(--teal); }
        .vaccine-progress {
            font-size: 11px;
            color: var(--muted);
            margin-left: 8px;
        }
        .dose-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 8px 10px;
            background: rgba(255,255,255,0.02);
            border-radius: 8px;
            margin-top: 6px;
        }
        .dose-row-left { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
        .dose-date-info { font-size: 11px; color: var(--muted); display: flex; gap: 12px; flex-wrap: wrap; }
        .btn-remove-dose {
            padding: 3px 10px;
            background: var(--red-dim);
            color: var(--red);
            border: none;
            border-radius: 6px;
            font-size: 11px;
            font-weight: 600;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 4px;
            font-family: 'DM Sans', sans-serif;
        }
        .btn-remove-dose:hover { opacity: 0.8; }
        .no-vaccine-msg {
            text-align: center;
            padding: 20px;
            color: var(--muted);
            font-size: 13px;
        }
        .btn-record-small {
            padding: 8px 14px;
            background: var(--teal);
            color: #0D1117;
            border: none;
            border-radius: 8px;
            font-weight: 700;
            font-size: 13px;
            cursor: pointer;
            font-family: 'DM Sans', sans-serif;
            white-space: nowrap;
        }
        .btn-record-small:hover { background: #00b89a; }
        .btn-accept-request {
            padding: 6px 12px;
            background: var(--green-dim);
            color: var(--green);
            border: 1px solid rgba(16,185,129,0.2);
            border-radius: 8px;
            font-weight: 600;
            font-size: 12px;
            cursor: pointer;
            font-family: 'DM Sans', sans-serif;
            display: inline-flex;
            align-items: center;
            gap: 5px;
        }
        .btn-accept-request:hover { background: rgba(16,185,129,0.15); }
        .request-card {
            background: rgba(245,158,11,0.06);
            border: 1px solid rgba(245,158,11,0.15);
            border-radius: 10px;
            padding: 12px 14px;
            margin-bottom: 10px;
        }
        .request-card.approved {
            background: rgba(16,185,129,0.06);
            border-color: rgba(16,185,129,0.15);
        }
        .request-card.completed {
            background: rgba(16,185,129,0.08);
            border-color: rgba(16,185,129,0.2);
        }
        .request-card-head {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
            margin-bottom: 6px;
        }
        .request-card-title { font-weight: 600; color: var(--white); font-size: 13px; }
        .request-card-meta { font-size: 12px; color: var(--muted); }
        .dose-complete-badge {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            padding: 2px 10px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 700;
            background: rgba(16,185,129,0.2);
            color: var(--green);
            border: 1px solid rgba(16,185,129,0.3);
        }

        /* ── TOAST ── */
        .toast-container {
            position: fixed;
            bottom: 20px;
            right: 20px;
            z-index: 500;
            display: flex;
            flex-direction: column;
            gap: 8px;
        }
        .toast-msg {
            padding: 12px 16px;
            border-radius: 10px;
            font-size: 13px;
            font-weight: 500;
            display: flex;
            align-items: center;
            gap: 8px;
            animation: toastIn 0.25s ease;
            min-width: 240px;
            max-width: 400px;
        }
        .toast-success { background: rgba(16,185,129,0.15); color: var(--green); border: 1px solid rgba(16,185,129,0.2); }
        .toast-error { background: var(--red-dim); color: var(--red); border: 1px solid rgba(255,77,109,0.2); }
        .toast-warning { background: var(--amber-dim); color: var(--amber); border: 1px solid rgba(245,158,11,0.2); }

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
            .vaccine-record-grid { grid-template-columns: 1fr; }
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
        <a href="patients.php" class="nav-link active"><i class="bi bi-people"></i> Patients</a>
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
        <h1>👥 Patient Management</h1>
        <p>View, add, and manage patient records and their vaccination history. Vaccine dose tracking based on required doses.</p>
    </div>

    <!-- Stats -->
    <div class="stats-grid">
        <div class="stat-card">
            <div class="num" style="color:var(--teal);"><?= $total_patients ?></div>
            <div class="label">Total Patients</div>
        </div>
        <div class="stat-card">
            <div class="num" style="color:var(--green);"><?= $patients_with_vaccines ?></div>
            <div class="label">Vaccinated</div>
        </div>
        <div class="stat-card">
            <div class="num" style="color:var(--amber);"><?= $patients_without_vaccines ?></div>
            <div class="label">Not Yet Vaccinated</div>
        </div>
        <div class="stat-card">
            <div class="num" style="color:var(--blue);"><?= $patients_with_due ?></div>
            <div class="label">Next Dose Due</div>
        </div>
    </div>

    <!-- Toolbar -->
    <div class="toolbar">
        <span style="color:var(--muted);font-size:13px;"><i class="bi bi-people" style="color:var(--teal);margin-right:6px;"></i><?= $total_patients ?> patient(s) on record</span>
        <button class="btn-add-patient" onclick="openAddModal()">
            <i class="bi bi-person-plus"></i> Add New Patient
        </button>
    </div>

    <!-- Table -->
    <div class="table-card">
        <div class="card-header">
            <h3><i class="bi bi-list-ul"></i> Patient Records</h3>
            <span>with dose completion tracking</span>
        </div>
        <div class="table-responsive">
            <?php if (count($patients) > 0): ?>
            <table>
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Patient</th>
                        <th>Age</th>
                        <th>Phone</th>
                        <th>Vaccines &amp; Doses</th>
                        <th>Total Doses</th>
                        <th>Next Due</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($patients as $p): ?>
                    <tr>
                        <td><?= $p['id'] ?></td>
                        <td>
                            <strong><?= htmlspecialchars($p['name']) ?></strong>
                            <?php if (!empty($p['email'])): ?>
                            <br><span style="color:var(--muted);font-size:11px;"><?= htmlspecialchars($p['email']) ?></span>
                            <?php endif; ?>
                        </td>
                        <td><?= $p['age'] ?> yrs</td>
                        <td><i class="bi bi-telephone-fill" style="color:var(--teal);font-size:11px;"></i> <?= htmlspecialchars($p['phone']) ?></td>
                        <td>
                            <?php if (!empty($p['vaccine_doses'])): ?>
                                <?php
                                $vaccine_dose_array = explode(' | ', $p['vaccine_doses']);
                                foreach ($vaccine_dose_array as $vd):
                                    $is_complete = strpos($vd, '✓ Complete') !== false;
                                    $clean_vd = str_replace(' ✓ Complete', '', $vd);
                                    if (strpos($clean_vd, '1st') !== false) $dose_class = 'dose-badge-1';
                                    elseif (strpos($clean_vd, '2nd') !== false) $dose_class = 'dose-badge-2';
                                    elseif (strpos($clean_vd, '3rd') !== false) $dose_class = 'dose-badge-3';
                                    else $dose_class = 'dose-badge-more';
                                    if ($is_complete) $dose_class .= ' dose-badge-complete';
                                ?>
                                    <span class="dose-badge <?= $dose_class ?>">
                                        <i class="bi <?= $is_complete ? 'bi-check-circle-fill' : 'bi-shield-check' ?>"></i> <?= htmlspecialchars($clean_vd) ?>
                                        <?php if ($is_complete): ?><span style="font-size:9px;">✓</span><?php endif; ?>
                                    </span>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <span class="no-vaccine"><i class="bi bi-info-circle"></i> No vaccines recorded</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($p['total_doses'] > 0): ?>
                                <span class="total-doses-badge"><?= $p['total_doses'] ?> dose(s)</span>
                            <?php else: ?>
                                <span class="zero-doses-badge">0</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if (!empty($p['next_due_date'])): ?>
                                <span class="next-due-badge"><i class="bi bi-calendar"></i> <?= date('M d, Y', strtotime($p['next_due_date'])) ?></span>
                            <?php else: ?>
                                <span style="color:var(--muted);">—</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div class="action-buttons">
                                <button class="btn-action btn-history" onclick="viewVaccinationHistory(<?= $p['id'] ?>, '<?= htmlspecialchars(addslashes($p['name'])) ?>')" title="Vaccination History">
                                    <i class="bi bi-file-medical"></i> History
                                </button>
                                <button class="btn-action btn-vaccine" onclick="manageVaccines(<?= $p['id'] ?>, '<?= htmlspecialchars(addslashes($p['name'])) ?>')">
                                    <i class="bi bi-shield-plus"></i> Doses
                                </button>
                                <button class="btn-action btn-edit" onclick="editPatient(<?= $p['id'] ?>)">
                                    <i class="bi bi-pencil"></i>
                                </button>
                                <button class="btn-action btn-delete" onclick="openDeleteModal(<?= $p['id'] ?>, '<?= htmlspecialchars(addslashes($p['name'])) ?>')">
                                    <i class="bi bi-trash"></i> Clear Records
                                </button>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php else: ?>
            <div class="empty-state">
                <i class="bi bi-people"></i>
                <p>No patients found. Click "Add New Patient" to get started.</p>
            </div>
            <?php endif; ?>
        </div>
    </div>

</div>

<!-- Toast container -->
<div class="toast-container" id="toastContainer"></div>

<!-- ── PATIENT MODAL (Add / Edit) ── -->
<div id="patientModal" class="modal-overlay">
    <div class="modal">
        <div class="modal-head">
            <span class="modal-title" id="patientModalTitle"><i class="bi bi-person-badge" style="color:var(--teal);"></i> Patient Information</span>
            <button class="modal-close" onclick="closeModal('patientModal')"><i class="bi bi-x"></i></button>
        </div>
        <div class="modal-body">
            <input type="hidden" id="patient_id">
            <div class="field">
                <label>Full Name *</label>
                <input type="text" id="name" placeholder="Letters only">
                <div class="field-error" id="nameError">Name must contain only letters and spaces</div>
            </div>
            <div class="field">
                <label>Age * (2 digits max)</label>
                <input type="number" id="age" min="0" max="99" placeholder="0 – 99">
                <div class="field-error" id="ageError">Age must be between 0 and 99</div>
            </div>
            <div class="field">
                <label>Phone Number *</label>
                <input type="text" id="phone" maxlength="11" placeholder="Exactly 11 digits">
                <div class="field-error" id="phoneError">Phone must be exactly 11 digits (numbers only)</div>
            </div>
            <div class="field">
                <label>Email Address</label>
                <input type="email" id="email" placeholder="Optional">
            </div>
            <div class="field">
                <label>Address</label>
                <textarea id="address" placeholder="Optional"></textarea>
            </div>
        </div>
        <div class="modal-footer">
            <button class="btn-secondary" onclick="closeModal('patientModal')">Cancel</button>
            <button class="btn-primary" onclick="savePatient()">Save Patient</button>
        </div>
    </div>
</div>

<!-- ── VACCINES MODAL ── -->
<div id="vaccinesModal" class="modal-overlay">
    <div class="modal modal-lg">
        <div class="modal-head">
            <span class="modal-title"><i class="bi bi-shield-check" style="color:var(--teal);"></i> Vaccination Record — <span id="patientName" style="color:var(--teal);"></span></span>
            <button class="modal-close" onclick="closeModal('vaccinesModal')"><i class="bi bi-x"></i></button>
        </div>
        <div class="modal-body">
            <input type="hidden" id="current_patient_id">
            <input type="hidden" id="active_request_id" value="">
            <input type="hidden" id="active_vaccine_id" value="">

            <div class="info-banner">
                <i class="bi bi-info-circle"></i>
                <span><strong>Dose Tracking:</strong> Each vaccine has a required number of doses. A <span class="dose-complete-badge" style="font-size:10px;">✓ Complete</span> badge appears when all doses are administered.</span>
            </div>

            <div class="section-label">Patient Appointment Requests</div>
            <div id="patientRequestsList">
                <div class="no-vaccine-msg"><i class="bi bi-inbox"></i> No pending requests</div>
            </div>

            <hr class="section-divider">

            <div class="section-label">Record New Dose</div>
            <div class="vaccine-record-grid">
                <div class="field" style="margin-bottom:0;">
                    <label>Vaccine</label>
                    <select id="vaccine_id">
                        <option value="">Select Vaccine</option>
                    </select>
                </div>
                <div class="field" style="margin-bottom:0;">
                    <label>Date Administered</label>
                    <input type="date" id="administered_date" value="<?= date('Y-m-d') ?>">
                </div>
                <div style="padding-top:18px;">
                    <button class="btn-record-small" onclick="assignVaccineWithDose()"><i class="bi bi-check-circle"></i> Record</button>
                </div>
            </div>

            <hr class="section-divider">

            <div class="section-label">Vaccination History</div>
            <div id="vaccineList">
                <div class="no-vaccine-msg"><i class="bi bi-hourglass-split"></i> Loading...</div>
            </div>
        </div>
        <div class="modal-footer">
            <button class="btn-secondary" onclick="closeModal('vaccinesModal')">Close</button>
        </div>
    </div>
</div>

<!-- ── SCHEDULE NEXT DOSE MODAL ── -->
<div id="scheduleDoseModal" class="modal-overlay">
    <div class="modal">
        <div class="modal-head">
            <span class="modal-title"><i class="bi bi-calendar-plus" style="color:var(--blue);"></i> Schedule Next Dose</span>
            <button class="modal-close" onclick="closeModal('scheduleDoseModal')"><i class="bi bi-x"></i></button>
        </div>
        <div class="modal-body">
            <p style="font-size:13px;color:var(--muted);margin-bottom:14px;">Set the date for the patient's next dose. This will be sent to their dashboard.</p>
            <div class="field">
                <label>Next Dose</label>
                <input type="text" id="scheduleDoseLabel" readonly style="opacity:0.8;">
            </div>
            <div class="field">
                <label>Schedule Date *</label>
                <input type="date" id="scheduleDoseDate" min="<?= date('Y-m-d') ?>">
            </div>
        </div>
        <div class="modal-footer">
            <button class="btn-secondary" onclick="closeModal('scheduleDoseModal')">Cancel</button>
            <button class="btn-primary" onclick="saveNextDoseSchedule()"><i class="bi bi-send"></i> Send to Patient</button>
        </div>
    </div>
</div>

<!-- ── VACCINATION HISTORY MODAL ── -->
<div id="historyModal" class="modal-overlay">
    <div class="modal modal-lg">
        <div class="modal-head">
            <span class="modal-title"><i class="bi bi-file-medical" style="color:var(--purple);"></i> Vaccination History — <span id="historyPatientName" style="color:var(--teal);"></span></span>
            <button class="modal-close" onclick="closeModal('historyModal')"><i class="bi bi-x"></i></button>
        </div>
        <div class="modal-body" id="historyModalBody">
            <div class="no-vaccine-msg"><i class="bi bi-hourglass-split"></i> Loading history...</div>
        </div>
        <div class="modal-footer">
            <button class="btn-secondary" onclick="closeModal('historyModal')">Close</button>
            <a href="schedule.php" class="btn-primary" style="text-decoration:none;display:inline-flex;align-items:center;gap:6px;"><i class="bi bi-calendar-check"></i> View in Schedule</a>
        </div>
    </div>
</div>

<!-- ── TRANSFER COMPLETE MODAL ── -->
<div id="transferModal" class="modal-overlay">
    <div class="modal modal-lg">
        <div class="modal-head">
            <span class="modal-title"><i class="bi bi-check-circle-fill" style="color:var(--green);"></i> Vaccination Complete</span>
            <button class="modal-close" onclick="closeTransferModal()"><i class="bi bi-x"></i></button>
        </div>
        <div class="modal-body">
            <div class="transfer-banner">
                <i class="bi bi-arrow-right-circle-fill"></i>
                <span><strong id="transferPatientName"></strong> has completed all required doses and has been moved to <strong>Schedule → Vaccination Records</strong>. They will no longer appear in the active patient list.</span>
            </div>
            <div id="transferHistoryBody"></div>
        </div>
        <div class="modal-footer">
            <button class="btn-secondary" onclick="closeTransferModal()">Close</button>
            <a href="schedule.php" class="btn-primary" style="text-decoration:none;display:inline-flex;align-items:center;gap:6px;"><i class="bi bi-calendar-check"></i> Open Schedule Records</a>
        </div>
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
            <p>Are you sure you want to delete dashboard records for <strong id="deletePatientName" style="color:var(--white);"></strong>?</p>
            <p style="color:var(--red);font-size:13px;margin-top:8px;">This will clear their vaccine records, schedules, and requests from patient dashboard. The patient account stays, and they can request again.</p>
        </div>
        <div class="modal-footer">
            <button class="btn-secondary" onclick="closeModal('deleteModal')">Cancel</button>
            <button class="btn-danger-solid" id="confirmDeleteBtn">Yes, Clear Records</button>
        </div>
    </div>
</div>

<script>
let deleteId = null;
let currentPatientId = null;
let vaccineDosesRequired = {};

// ── Modal helpers ──
function openModal(id){ document.getElementById(id).classList.add('open'); document.body.style.overflow='hidden'; }
function closeModal(id){ document.getElementById(id).classList.remove('open'); document.body.style.overflow=''; }

document.querySelectorAll('.modal-overlay').forEach(ov=>{
    ov.addEventListener('click', e=>{ if(e.target===ov) closeModal(ov.id); });
});
document.addEventListener('keydown', function(e){
    if(e.key==='Escape'){ const o=document.querySelector('.modal-overlay.open'); if(o) closeModal(o.id); }
});

// ── Toast ──
function showToast(message, type='success'){
    const c = document.getElementById('toastContainer');
    const el = document.createElement('div');
    el.className = 'toast-msg toast-' + type;
    el.innerHTML = `<i class="bi bi-${type==='success'?'check-circle-fill':type==='warning'?'exclamation-triangle-fill':'exclamation-circle-fill'}"></i> ${message}`;
    c.appendChild(el);
    setTimeout(()=>{ el.style.transition='opacity 0.4s'; el.style.opacity='0'; setTimeout(()=>el.remove(),400); }, 4000);
}

function escapeHtml(text){
    const div = document.createElement('div');
    div.textContent = text;
    return div.innerHTML;
}

function doseLabel(num) {
    if (num === 1) return '1st Dose';
    if (num === 2) return '2nd Dose';
    if (num === 3) return '3rd Dose';
    return num + 'th Dose';
}

function renderHistoryHtml(history) {
    if (!history || !history.patient) {
        return '<div class="no-vaccine-msg"><i class="bi bi-info-circle"></i> No vaccination history found.</div>';
    }

    const p = history.patient;
    let html = `<div class="history-patient-info">
        <strong>${escapeHtml(p.name)}</strong><br>
        <span style="color:var(--muted);">${escapeHtml(p.phone || '')}${p.email ? ' · ' + escapeHtml(p.email) : ''}</span>
        ${p.age ? `<br><span style="color:var(--muted);">Age: ${p.age} yrs</span>` : ''}
    </div>`;

    if (!history.vaccines || !history.vaccines.length) {
        html += '<div class="no-vaccine-msg"><i class="bi bi-inbox"></i> No doses recorded yet.</div>';
        return html;
    }

    history.vaccines.forEach(vac => {
        html += `<div class="history-vaccine-block">
            <div class="history-vaccine-head">
                <h4><i class="bi bi-capsule"></i> ${escapeHtml(vac.vaccine_name)}</h4>
                ${vac.is_complete
                    ? '<span class="dose-complete-badge"><i class="bi bi-check-circle-fill"></i> Complete</span>'
                    : `<span class="dose-badge dose-badge-2">${vac.doses.length}/${vac.doses_required} doses</span>`}
            </div>`;
        vac.doses.forEach(d => {
            html += `<div class="history-dose-line">
                <span><strong style="color:var(--white);">${doseLabel(d.dose_number)}</strong></span>
                <span><i class="bi bi-calendar-check"></i> ${d.administered_date || '—'}${d.next_dose_date ? ' · Next: ' + d.next_dose_date : ''}</span>
            </div>`;
        });
        html += '</div>';
    });

    return html;
}

function viewVaccinationHistory(patientId, patientName) {
    document.getElementById('historyPatientName').textContent = patientName;
    document.getElementById('historyModalBody').innerHTML = '<div class="no-vaccine-msg"><i class="bi bi-hourglass-split"></i> Loading history...</div>';
    openModal('historyModal');

    fetch(window.location.href, {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest'},
        body: `action=get_vaccination_history&patient_id=${patientId}`
    }).then(r => r.json()).then(res => {
        if (res.success) {
            document.getElementById('historyModalBody').innerHTML = renderHistoryHtml(res.history);
        } else {
            document.getElementById('historyModalBody').innerHTML = '<div class="no-vaccine-msg"><i class="bi bi-exclamation-circle"></i> ' + escapeHtml(res.message || 'Failed to load history') + '</div>';
        }
    }).catch(() => {
        document.getElementById('historyModalBody').innerHTML = '<div class="no-vaccine-msg"><i class="bi bi-exclamation-circle"></i> Error loading history</div>';
    });
}

function showTransferCompleteModal(res) {
    const name = res.history && res.history.patient ? res.history.patient.name : document.getElementById('patientName').textContent;
    document.getElementById('transferPatientName').textContent = name;
    document.getElementById('transferHistoryBody').innerHTML = renderHistoryHtml(res.history);
    closeModal('vaccinesModal');
    closeModal('scheduleDoseModal');
    openModal('transferModal');
}

function closeTransferModal() {
    closeModal('transferModal');
    location.reload();
}

// ── Add / Edit Patient ──
function openAddModal(){
    document.getElementById('patient_id').value = '';
    document.getElementById('name').value = '';
    document.getElementById('age').value = '';
    document.getElementById('phone').value = '';
    document.getElementById('email').value = '';
    document.getElementById('address').value = '';
    document.querySelectorAll('.field-error').forEach(e=>e.style.display='none');
    document.getElementById('patientModalTitle').innerHTML = '<i class="bi bi-person-plus" style="color:var(--teal);"></i> Add New Patient';
    openModal('patientModal');
}

function editPatient(id){
    fetch(window.location.href, {
        method:'POST',
        headers:{'Content-Type':'application/x-www-form-urlencoded','X-Requested-With':'XMLHttpRequest'},
        body:`action=get_patient&id=${id}`
    }).then(r=>r.json()).then(res=>{
        if(res.success && res.patient){
            const p = res.patient;
            document.getElementById('patient_id').value = p.id;
            document.getElementById('name').value = p.name;
            document.getElementById('age').value = p.age;
            document.getElementById('phone').value = p.phone;
            document.getElementById('email').value = p.email || '';
            document.getElementById('address').value = p.address || '';
            document.querySelectorAll('.field-error').forEach(e=>e.style.display='none');
            document.getElementById('patientModalTitle').innerHTML = '<i class="bi bi-pencil" style="color:var(--amber);"></i> Edit Patient';
            openModal('patientModal');
        } else { showToast('Error loading patient data','error'); }
    }).catch(()=>showToast('Error loading patient data','error'));
}

function savePatient(){
    const name = document.getElementById('name').value.trim();
    const age = parseInt(document.getElementById('age').value);
    const phone = document.getElementById('phone').value.trim();
    let valid = true;

    if (!name || !/^[a-zA-Z\s]+$/.test(name)){ document.getElementById('nameError').style.display='block'; valid=false; } 
    else { document.getElementById('nameError').style.display='none'; }
    if (isNaN(age) || age < 0 || age > 99){ document.getElementById('ageError').style.display='block'; valid=false; } 
    else { document.getElementById('ageError').style.display='none'; }
    if (!phone || !/^\d{11}$/.test(phone)){ document.getElementById('phoneError').style.display='block'; valid=false; } 
    else { document.getElementById('phoneError').style.display='none'; }
    if (!valid) return;

    const data = new URLSearchParams({
        action:'save_patient',
        id: document.getElementById('patient_id').value,
        name, age, phone,
        email: document.getElementById('email').value,
        address: document.getElementById('address').value
    });

    fetch(window.location.href, {
        method:'POST',
        headers:{'Content-Type':'application/x-www-form-urlencoded','X-Requested-With':'XMLHttpRequest'},
        body: data
    }).then(r=>r.json()).then(res=>{
        if(res.success){ showToast(res.message,'success'); closeModal('patientModal'); setTimeout(()=>location.reload(),1500); }
        else { showToast(res.message,'error'); }
    }).catch(()=>showToast('Error saving patient','error'));
}

// Inline validation
document.getElementById('name').addEventListener('input', function(){
    let v = this.value.replace(/[^a-zA-Z\s]/g,'');
    if(this.value!==v) this.value=v;
});
document.getElementById('age').addEventListener('input', function(){
    if(this.value.length>2) this.value=this.value.slice(0,2);
});
document.getElementById('phone').addEventListener('input', function(){
    let v = this.value.replace(/\D/g,'');
    if(v.length>11) v=v.substring(0,11);
    this.value=v;
});

// ── Delete Patient Dashboard Records ──
function openDeleteModal(id, name){
    deleteId = id;
    document.getElementById('deletePatientName').textContent = name;
    openModal('deleteModal');
}
document.getElementById('confirmDeleteBtn').addEventListener('click', function(){
    if(!deleteId) return;
    fetch(window.location.href, {
        method:'POST',
        headers:{'Content-Type':'application/x-www-form-urlencoded','X-Requested-With':'XMLHttpRequest'},
        body:`action=delete_patient&id=${deleteId}`
    }).then(r=>r.json()).then(res=>{
        if(res.success){ showToast(res.message,'success'); closeModal('deleteModal'); setTimeout(()=>location.reload(),1500); }
        else { showToast(res.message,'error'); }
    }).catch(()=>showToast('Error clearing patient records','error'));
});

// ── Manage Vaccines ──
let pendingScheduleContext = null;

function renderPatientRequests(requests, allVaccines) {
    const container = document.getElementById('patientRequestsList');
    const relevant = (requests || []).filter(r => r.status === 'pending' || r.status === 'approved' || r.status === 'completed');
    if (!relevant.length) {
        container.innerHTML = '<div class="no-vaccine-msg"><i class="bi bi-inbox"></i> No active requests</div>';
        return;
    }

    let html = '';
    relevant.forEach(req => {
        const isPending = req.status === 'pending';
        const isCompleted = req.status === 'completed';
        let cardClass = isPending ? '' : (isCompleted ? 'completed' : 'approved');
        let statusLabel = isPending ? 'Pending' : (isCompleted ? '✓ Completed' : 'Approved');
        
        html += `<div class="request-card ${cardClass}">
            <div class="request-card-head">
                <div class="request-card-title">${escapeHtml(req.vaccine)} — ${escapeHtml(req.dose)}</div>
                ${isPending ? `<button class="btn-accept-request" onclick="acceptRequest(${req.id})"><i class="bi bi-check-circle"></i> Accept Request</button>` : `<span class="dose-badge ${isCompleted ? 'dose-badge-complete' : 'dose-badge-1'}">${statusLabel}</span>`}
            </div>
            <div class="request-card-meta">
                <i class="bi bi-calendar3"></i> Requested: ${req.request_date}
                ${req.administered_date ? ` | <i class="bi bi-check-circle"></i> Administered: ${req.administered_date}` : ''}
                ${req.scheduled_date ? ` | <i class="bi bi-calendar-plus"></i> Next dose: ${req.scheduled_date}` : ''}
            </div>
        </div>`;
    });
    container.innerHTML = html;

    const approved = relevant.find(r => r.status === 'approved' && !r.scheduled_date);
    if (approved) {
        const aliases = { 'OPV': 'Polio', 'Hep B': 'Hepatitis B' };
        const lookupName = aliases[approved.vaccine] || approved.vaccine;
        const match = allVaccines.find(v =>
            v.name === approved.vaccine ||
            v.name === lookupName ||
            v.name.includes(approved.vaccine) ||
            approved.vaccine.includes(v.name)
        );
        if (match) {
            document.getElementById('vaccine_id').value = match.id;
            document.getElementById('active_request_id').value = approved.id;
            document.getElementById('active_vaccine_id').value = match.id;
            document.getElementById('administered_date').value = approved.request_date;
        }
    }
}

function manageVaccines(patientId, patientName){
    currentPatientId = patientId;
    document.getElementById('current_patient_id').value = patientId;
    document.getElementById('active_request_id').value = '';
    document.getElementById('active_vaccine_id').value = '';
    document.getElementById('patientName').textContent = patientName;
    document.getElementById('vaccineList').innerHTML = '<div class="no-vaccine-msg"><i class="bi bi-hourglass-split"></i> Loading...</div>';
    document.getElementById('patientRequestsList').innerHTML = '<div class="no-vaccine-msg"><i class="bi bi-hourglass-split"></i> Loading...</div>';
    openModal('vaccinesModal');

    fetch(window.location.href, {
        method:'POST',
        headers:{'Content-Type':'application/x-www-form-urlencoded','X-Requested-With':'XMLHttpRequest'},
        body:`action=get_patient_vaccines&patient_id=${patientId}`
    }).then(r=>r.json()).then(res=>{
        if(!res.success){
            showToast(res.message || 'Error loading vaccine records','error');
            return;
        }

        let opts = '<option value="">Select Vaccine</option>';
        res.all_vaccines.forEach(v=>{ 
            opts+=`<option value="${v.id}" data-doses="${v.doses_required}">${escapeHtml(v.name)} (${v.doses_required} dose${v.doses_required>1?'s':''} required)</option>`;
            vaccineDosesRequired[v.id] = v.doses_required;
        });
        document.getElementById('vaccine_id').innerHTML = opts;

        renderPatientRequests(res.patient_requests || [], res.all_vaccines);

        if(res.assigned_vaccines.length===0){
            document.getElementById('vaccineList').innerHTML = '<div class="no-vaccine-msg"><i class="bi bi-info-circle"></i> No vaccination records yet. Accept a request and record the first dose.</div>';
            return;
        }

        let grouped = {};
        res.assigned_vaccines.forEach(v=>{
            if(!grouped[v.vaccine_id]) grouped[v.vaccine_id]={name:'',doses:[],dosesRequired:0};
            const vac = res.all_vaccines.find(x=>x.id==v.vaccine_id);
            grouped[v.vaccine_id].name = vac ? vac.name : 'Unknown';
            grouped[v.vaccine_id].dosesRequired = vac ? vac.doses_required : 0;
            grouped[v.vaccine_id].doses.push(v);
        });

        let html = '';
        for(let vid in grouped){
            const vac = grouped[vid];
            const isComplete = vac.doses.length >= vac.dosesRequired && vac.dosesRequired > 0;
            html += `<div class="vaccine-item">
                <div class="vaccine-item-name">
                    <i class="bi bi-capsule"></i> ${escapeHtml(vac.name)}
                    <span class="vaccine-progress">(${vac.doses.length}/${vac.dosesRequired} doses${isComplete ? ' ✓ Complete' : ''})</span>
                    ${isComplete ? `<span class="dose-complete-badge"><i class="bi bi-check-circle-fill"></i> Complete</span>` : ''}
                </div>`;
            vac.doses.forEach(dose=>{
                const dn = dose.dose_number;
                const dText = dn==1?'1st Dose':dn==2?'2nd Dose':dn==3?'3rd Dose':`${dn}th Dose`;
                const dClass = dn==1?'dose-badge-1':dn==2?'dose-badge-2':dn==3?'dose-badge-3':'dose-badge-more';
                const isDoseComplete = dn >= vac.dosesRequired;
                html += `<div class="dose-row">
                    <div class="dose-row-left">
                        <span class="dose-badge ${dClass} ${isDoseComplete ? 'dose-badge-complete' : ''}">${dText}${isDoseComplete ? ' ✓' : ''}</span>
                        <div class="dose-date-info">
                            <span><i class="bi bi-calendar-check"></i> Administered: ${dose.administered_date}</span>
                            ${dose.next_dose_date ? `<span><i class="bi bi-calendar-plus"></i> Next: ${dose.next_dose_date}</span>` : '<span><i class="bi bi-calendar-plus"></i> Next: Not scheduled</span>'}
                        </div>
                    </div>
                    <button class="btn-remove-dose" onclick="removeVaccineDose(${vid},${dn})"><i class="bi bi-trash"></i> Remove</button>
                </div>`;
            });
            html += '</div>';
        }
        document.getElementById('vaccineList').innerHTML = html;
    }).catch(()=>showToast('Error loading vaccine records','error'));
}

function acceptRequest(requestId) {
    fetch(window.location.href, {
        method:'POST',
        headers:{'Content-Type':'application/x-www-form-urlencoded','X-Requested-With':'XMLHttpRequest'},
        body:`action=accept_request&request_id=${requestId}`
    }).then(r=>r.json()).then(res=>{
        if(res.success){
            showToast(res.message,'success');
            manageVaccines(currentPatientId, document.getElementById('patientName').textContent);
        } else {
            showToast(res.message,'error');
        }
    }).catch(()=>showToast('Error accepting request','error'));
}

function openScheduleDoseModal(doseNumber, vaccineId, requestId) {
    const nextDose = doseNumber + 1;
    const label = nextDose === 2 ? '2nd Dose' : (nextDose === 3 ? '3rd Dose' : nextDose + 'th Dose');
    document.getElementById('scheduleDoseLabel').value = label;
    document.getElementById('scheduleDoseDate').value = '';
    pendingScheduleContext = { doseNumber: nextDose, vaccineId, requestId };
    openModal('scheduleDoseModal');
}

function saveNextDoseSchedule() {
    const date = document.getElementById('scheduleDoseDate').value;
    if (!date) { showToast('Please select a schedule date','error'); return; }
    if (!pendingScheduleContext) { showToast('Missing schedule context','error'); return; }

    const { doseNumber, vaccineId, requestId } = pendingScheduleContext;
    fetch(window.location.href, {
        method:'POST',
        headers:{'Content-Type':'application/x-www-form-urlencoded','X-Requested-With':'XMLHttpRequest'},
        body:`action=schedule_next_dose&patient_id=${currentPatientId}&vaccine_id=${vaccineId}&dose_number=${doseNumber}&schedule_date=${date}&request_id=${requestId}`
    }).then(r=>r.json()).then(res=>{
        if(res.success){
            showToast(res.message,'success');
            closeModal('scheduleDoseModal');
            pendingScheduleContext = null;
            manageVaccines(currentPatientId, document.getElementById('patientName').textContent);
            setTimeout(()=>location.reload(), 1200);
        } else {
            showToast(res.message,'error');
        }
    }).catch(()=>showToast('Error scheduling next dose','error'));
}

function assignVaccineWithDose(){
    const vid = document.getElementById('vaccine_id').value;
    const date = document.getElementById('administered_date').value;
    const requestId = document.getElementById('active_request_id').value || 0;
    if(!vid){ showToast('Please select a vaccine','error'); return; }

    // Check if patient has completed all doses for this vaccine
    fetch(window.location.href, {
        method:'POST',
        headers:{'Content-Type':'application/x-www-form-urlencoded','X-Requested-With':'XMLHttpRequest'},
        body:`action=get_patient_vaccines&patient_id=${currentPatientId}`
    }).then(r=>r.json()).then(res=>{
        if(!res.success){ showToast('Error checking vaccine status','error'); return; }
        
        const existing = res.assigned_vaccines.filter(v => v.vaccine_id == vid);
        const vacInfo = res.all_vaccines.find(v => v.id == vid);
        if(!vacInfo){ showToast('Vaccine not found','error'); return; }
        
        const dosesRequired = vacInfo.doses_required;
        const currentDoses = existing.length;
        
        if(currentDoses >= dosesRequired) {
            // Allow override with confirmation
            if(!confirm(`Patient already has ${currentDoses}/${dosesRequired} doses for this vaccine. Do you want to add an extra dose?`)){
                return;
            }
            // Send with override
            performAssign(vid, date, requestId, currentDoses + 1);
        } else {
            performAssign(vid, date, requestId, 0);
        }
    }).catch(()=>showToast('Error checking vaccine status','error'));
}

function performAssign(vid, date, requestId, doseOverride) {
    let body = `action=assign_vaccine&patient_id=${currentPatientId}&vaccine_id=${vid}&administered_date=${date}&request_id=${requestId}`;
    if(doseOverride > 0) body += `&dose_number=${doseOverride}`;
    
    fetch(window.location.href, {
        method:'POST',
        headers:{'Content-Type':'application/x-www-form-urlencoded','X-Requested-With':'XMLHttpRequest'},
        body: body
    }).then(r=>r.json()).then(res=>{
        if(res.success){
            let toastType = 'success';
            if (res.remaining_stock !== undefined && res.remaining_stock < 50) {
                toastType = 'warning';
            }
            showToast(res.message, toastType);
            
            if (res.needs_schedule) {
                openScheduleDoseModal(res.dose_number, vid, requestId || res.request_id || 0);
                manageVaccines(currentPatientId, document.getElementById('patientName').textContent);
            } else if (res.is_complete && res.transferred_to_schedule) {
                showToast('All doses completed! Patient moved to Schedule records.', 'success');
                showTransferCompleteModal(res);
            } else if (res.is_complete) {
                showToast('All doses completed! Patient is fully vaccinated.', 'success');
                setTimeout(() => {
                    manageVaccines(currentPatientId, document.getElementById('patientName').textContent);
                }, 500);
            } else {
                manageVaccines(currentPatientId, document.getElementById('patientName').textContent);
            }
        } else {
            showToast(res.message, 'error');
        }
    }).catch(()=>showToast('Error recording dose','error'));
}

function removeVaccineDose(vaccineId, doseNumber){
    if(!confirm(`Remove dose #${doseNumber} for this vaccine? This will restore 1 stock.`)) return;
    fetch(window.location.href, {
        method:'POST',
        headers:{'Content-Type':'application/x-www-form-urlencoded','X-Requested-With':'XMLHttpRequest'},
        body:`action=remove_vaccine&patient_id=${currentPatientId}&vaccine_id=${vaccineId}&dose_number=${doseNumber}`
    }).then(r=>r.json()).then(res=>{
        if(res.success){ showToast(res.message,'success'); manageVaccines(currentPatientId, document.getElementById('patientName').textContent); setTimeout(()=>location.reload(),1500); }
        else { showToast(res.message,'error'); }
    }).catch(()=>showToast('Error removing dose','error'));
}
</script>
</body>
</html>
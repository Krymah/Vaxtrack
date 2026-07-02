<?php
require_once '../includes/config.php';
require_once '../includes/functions.php';

// Handle login
$login_error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['login'])) {
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    
    if (empty($email) || empty($password)) {
        $login_error = 'Please enter both email/phone and password.';
    } else {
        $db = Database::getInstance()->getConnection();
        
        // Try to find patient by email or phone
        $stmt = $db->prepare("SELECT * FROM patients WHERE email = ? OR phone = ?");
        $stmt->bind_param("ss", $email, $email);
        $stmt->execute();
        $result = $stmt->get_result();
        $patient = $result->fetch_assoc();
        
        if ($patient && password_verify($password, $patient['password'])) {
            $_SESSION['patient_logged_in'] = true;
            $_SESSION['patient_id'] = $patient['id'];
            $_SESSION['patient_name'] = $patient['name'];
            header('Location: dashboard.php');
            exit;
        } else {
            $login_error = 'Invalid credentials. Please try again.';
        }
    }
}

$isLoggedIn = isset($_SESSION['patient_logged_in']) && $_SESSION['patient_logged_in'] === true;
$patientData = null;

if ($isLoggedIn && isset($_SESSION['patient_id'])) {
    $db = Database::getInstance()->getConnection();
    $stmt = $db->prepare("SELECT * FROM patients WHERE id = ?");
    $stmt->bind_param("i", $_SESSION['patient_id']);
    $stmt->execute();
    $patientData = $stmt->get_result()->fetch_assoc();
}

// Handle logout
if (isset($_GET['action']) && $_GET['action'] === 'logout') {
    session_destroy();
    header('Location: portal.php?logged_out=1');
    exit;
}

$logout_success = isset($_GET['logged_out']) ? true : false;

// Handle profile update
$profile_update_success = false;
$profile_update_error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_profile'])) {
    if ($isLoggedIn && $patientData) {
        $name = trim($_POST['name'] ?? '');
        $age = intval($_POST['age'] ?? 0);
        $phone = trim($_POST['phone'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $address = trim($_POST['address'] ?? '');
        $new_password = $_POST['new_password'] ?? '';
        $confirm_password = $_POST['confirm_password'] ?? '';
        
        $errors = [];
        if (empty($name)) $errors[] = "Name is required.";
        if ($age < 0 || $age > 120) $errors[] = "Invalid age.";
        if (empty($phone)) $errors[] = "Phone is required.";
        if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = "Valid email is required.";
        
        if (!empty($new_password)) {
            if (strlen($new_password) < 6) {
                $errors[] = "Password must be at least 6 characters.";
            } elseif ($new_password !== $confirm_password) {
                $errors[] = "Passwords do not match.";
            }
        }
        
        if (empty($errors)) {
            $db = Database::getInstance()->getConnection();
            
            if (!empty($new_password)) {
                $hashed_password = password_hash($new_password, PASSWORD_DEFAULT);
                $stmt = $db->prepare("UPDATE patients SET name = ?, age = ?, phone = ?, email = ?, address = ?, password = ? WHERE id = ?");
                $stmt->bind_param("sissssi", $name, $age, $phone, $email, $address, $hashed_password, $patientData['id']);
            } else {
                $stmt = $db->prepare("UPDATE patients SET name = ?, age = ?, phone = ?, email = ?, address = ? WHERE id = ?");
                $stmt->bind_param("sisssi", $name, $age, $phone, $email, $address, $patientData['id']);
            }
            
            if ($stmt->execute()) {
                $profile_update_success = true;
                $stmt2 = $db->prepare("SELECT * FROM patients WHERE id = ?");
                $stmt2->bind_param("i", $patientData['id']);
                $stmt2->execute();
                $patientData = $stmt2->get_result()->fetch_assoc();
                $_SESSION['patient_name'] = $patientData['name'];
            } else {
                $profile_update_error = "Failed to update profile.";
            }
        } else {
            $profile_update_error = implode("<br>", $errors);
        }
    }
}

// Check if administered_date column exists
$hasAdministeredDate = false;
if ($isLoggedIn && $patientData) {
    $db = Database::getInstance()->getConnection();
    $check_col = $db->query("SHOW COLUMNS FROM patient_requests LIKE 'administered_date'");
    $hasAdministeredDate = $check_col && $check_col->num_rows > 0;
}

// Get vaccine records
$vaccines = [];
$allVaccines = [];
$availableVaccines = [];
$vaccineDoseCounts = [];

if ($isLoggedIn && $patientData && isset($_SESSION['patient_id'])) {
    $db = Database::getInstance()->getConnection();
    
    // Get all vaccines for selection
    $av = $db->query("SELECT id, name, doses_required FROM vaccines ORDER BY name");
    while ($row = $av->fetch_assoc()) {
        $allVaccines[] = $row;
        $availableVaccines[] = $row;
    }
    
    // Get patient's vaccine records with count
    $vq = $db->prepare("
        SELECT v.id as vaccine_id, v.name AS vaccine_name, v.doses_required, 
               pv.dose_number, pv.administered_date, pv.next_dose_date,
               (SELECT COUNT(*) FROM patient_vaccines WHERE patient_id = ? AND vaccine_id = v.id) as dose_count
        FROM patient_vaccines pv
        JOIN vaccines v ON pv.vaccine_id = v.id
        WHERE pv.patient_id = ?
        ORDER BY pv.administered_date DESC
    ");
    $vq->bind_param("ii", $_SESSION['patient_id'], $_SESSION['patient_id']);
    $vq->execute();
    $res = $vq->get_result();
    while ($row = $res->fetch_assoc()) {
        $vaccines[] = $row;
        $vaccineDoseCounts[$row['vaccine_id']] = $row['dose_count'];
    }
}

// Get patient requests - check if administered_date column exists
$patientRequests = [];
if ($isLoggedIn && $patientData && isset($_SESSION['patient_id'])) {
    $db = Database::getInstance()->getConnection();
    
    // Build query based on column existence
    $administered_date_sql = $hasAdministeredDate ? ', administered_date' : '';
    $rq = $db->prepare("
        SELECT id, vaccine, dose, request_date, scheduled_date, status, created_at
        $administered_date_sql
        FROM patient_requests 
        WHERE patient_id = ? 
        ORDER BY created_at DESC
    ");
    $rq->bind_param("i", $_SESSION['patient_id']);
    $rq->execute();
    $res = $rq->get_result();
    while ($row = $res->fetch_assoc()) {
        // If the column doesn't exist, set administered_date as null
        if (!$hasAdministeredDate) {
            $row['administered_date'] = null;
        }
        
        // If status is 'approved' but has administered_date, it's actually completed
        if ($row['status'] === 'approved' && !empty($row['administered_date'])) {
            $row['status'] = 'completed';
        }
        $patientRequests[] = $row;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"/>
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover"/>
<meta name="theme-color" content="#0D1117"/>
<meta name="mobile-web-app-capable" content="yes"/>
<meta name="apple-mobile-web-app-capable" content="yes"/>
<link rel="manifest" href="../manifest.json"/>
<title>VaxTrack · Patient Portal</title>
<link rel="preconnect" href="https://fonts.googleapis.com"/>
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin/>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet"/>
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css" rel="stylesheet"/>
<style>
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}

:root{
  --bg:#0D1117;
  --surface:#161B22;
  --surface2:#1C2128;
  --surface3:#21262D;
  --border:#30363D;
  --border2:#21262D;
  --text:#E6EDF3;
  --text2:#C9D1D9;
  --muted:#7D8590;
  --subtle:#484F58;
  --teal:#2DD4BF;
  --teal-dim:rgba(45,212,191,.10);
  --teal-border:rgba(45,212,191,.22);
  --amber:#F0B429;
  --amber-dim:rgba(240,180,41,.10);
  --blue:#58A6FF;
  --blue-dim:rgba(88,166,255,.10);
  --green:#3FB950;
  --green-dim:rgba(63,185,80,.10);
  --red:#F85149;
  --red-dim:rgba(248,81,73,.10);
  --purple:#A371F7;
  --purple-dim:rgba(163,113,247,.10);
  --r:10px;
  --r-lg:16px;
  --r-xl:20px;
  --safe-top:env(safe-area-inset-top,0px);
  --safe-bottom:env(safe-area-inset-bottom,0px);
  --safe-left:env(safe-area-inset-left,0px);
  --safe-right:env(safe-area-inset-right,0px);
}

html,body{
  height:100%;min-height:100dvh;
  background:var(--bg);
  color:var(--text);
  font-family:'Inter',system-ui,sans-serif;
  font-size:15px;line-height:1.5;
  -webkit-tap-highlight-color:transparent;
  overflow-x:hidden;
}

::-webkit-scrollbar{width:4px}
::-webkit-scrollbar-thumb{background:var(--border);border-radius:4px}

/* ── LOGIN ── */
.login-page{
  min-height:100dvh;
  display:flex;align-items:center;justify-content:center;
  padding:24px 16px;
  background:radial-gradient(ellipse 80% 60% at 50% 0%,rgba(45,212,191,.06),transparent 70%);
}
.login-card{
  width:100%;max-width:400px;
  background:var(--surface);
  border:1px solid var(--border2);
  border-radius:var(--r-xl);
  padding:32px 24px;
}
.login-logo{text-align:center;margin-bottom:28px}
.login-icon-wrap{
  width:52px;height:52px;
  background:var(--teal-dim);
  border:1px solid var(--teal-border);
  border-radius:14px;
  display:flex;align-items:center;justify-content:center;
  color:var(--teal);font-size:22px;
  margin:0 auto 14px;
}
.login-logo h1{font-size:22px;font-weight:700;color:var(--text);letter-spacing:-.02em}
.login-logo h1 span{color:var(--teal)}
.login-logo p{font-size:13px;color:var(--muted);margin-top:3px}

.notice{
  border-radius:var(--r);padding:10px 12px;
  font-size:13px;display:flex;align-items:center;gap:8px;
  margin-bottom:16px;
}
.notice.ok {background:var(--green-dim);color:var(--green);border:1px solid rgba(63,185,80,.2)}
.notice.err{background:var(--red-dim);color:var(--red);border:1px solid rgba(248,81,73,.2)}

.field{margin-bottom:14px}
.field label{display:block;font-size:12px;font-weight:500;color:var(--muted);margin-bottom:5px}
.field input,.field select{
  width:100%;padding:11px 14px;
  background:var(--surface2);border:1px solid var(--border);
  border-radius:var(--r);color:var(--text);
  font-size:14px;font-family:inherit;outline:none;
  transition:border-color .15s;
}
.field input:focus,.field select:focus{border-color:var(--teal)}
.field select option{background:var(--surface2)}

.password-wrapper{
  position:relative;
}
.password-wrapper input{
  width:100%;padding:11px 44px 11px 14px;
  background:var(--surface2);border:1px solid var(--border);
  border-radius:var(--r);color:var(--text);
  font-size:14px;font-family:inherit;outline:none;
  transition:border-color .15s;
}
.password-wrapper input:focus{border-color:var(--teal)}
.password-toggle{
  position:absolute;
  right:12px;top:50%;transform:translateY(-50%);
  background:none;border:none;
  color:var(--muted);font-size:18px;
  cursor:pointer;padding:4px;
  transition:color .15s;
}
.password-toggle:hover{color:var(--text)}

.btn-teal{
  width:100%;padding:12px;
  background:var(--teal);color:#0D1117;
  border:none;border-radius:var(--r);
  font-family:inherit;font-size:14px;font-weight:700;
  cursor:pointer;display:flex;align-items:center;justify-content:center;gap:7px;
  transition:opacity .15s,transform .1s;
  margin-top:4px;
}
.btn-teal:active{opacity:.85;transform:scale(.98)}

.login-links{
  display:flex;justify-content:space-between;
  margin-top:16px;padding-top:14px;
  border-top:1px solid var(--border2);
}
.login-links a{
  font-size:12px;color:var(--muted);text-decoration:none;
  display:flex;align-items:center;gap:5px;
  transition:color .15s;
}
.login-links a:hover{color:var(--text)}

/* ── APP SHELL ── */
.app{
  display:flex;flex-direction:column;
  min-height:100dvh;
  padding-top:var(--safe-top);
  padding-bottom:calc(var(--safe-bottom) + 68px);
}

.topbar{
  position:sticky;top:0;z-index:100;
  background:var(--surface);
  border-bottom:1px solid var(--border2);
  padding:12px 20px;
  display:flex;align-items:center;justify-content:space-between;
}
.topbar-logo{
  display:flex;align-items:center;gap:9px;
}
.topbar-logo-icon{
  width:32px;height:32px;
  background:var(--teal-dim);border:1px solid var(--teal-border);
  border-radius:9px;
  display:flex;align-items:center;justify-content:center;
  color:var(--teal);font-size:15px;
}
.topbar-logo-text{font-size:17px;font-weight:700;color:var(--text);letter-spacing:-.02em}
.topbar-logo-text span{color:var(--teal)}
.topbar-right{display:flex;align-items:center;gap:10px}

.avatar-btn{
  width:36px;height:36px;
  background:var(--surface2);
  border:1.5px solid var(--border);
  border-radius:50%;
  display:flex;align-items:center;justify-content:center;
  color:var(--muted);font-size:17px;
  cursor:pointer;transition:border-color .15s,color .15s;
}
.avatar-btn:active{border-color:var(--teal);color:var(--teal)}

/* ── PAGE ── */
.page{flex:1;padding:0 0 12px}

.greeting{padding:20px 20px 0}
.greeting-date{
  font-size:12px;color:var(--muted);
  display:flex;align-items:center;gap:5px;margin-bottom:6px;
}
.greeting-date i{color:var(--teal);font-size:11px}
.greeting h2{
  font-size:20px;font-weight:700;color:var(--text);letter-spacing:-.02em;
  line-height:1.2;
}
.greeting p{font-size:13px;color:var(--muted);margin-top:3px}

.stat-strip{
  display:grid;grid-template-columns:repeat(3,1fr);
  gap:10px;padding:16px 20px;
}
.scard{
  background:var(--surface);
  border:1px solid var(--border2);
  border-radius:var(--r-lg);
  padding:14px 12px;
  cursor:pointer;
  transition:border-color .15s,background .15s;
  position:relative;overflow:hidden;
  text-align:center;
}
.scard::after{
  content:'';position:absolute;
  top:0;left:0;right:0;height:2px;
}
.scard.amber::after{background:var(--amber)}
.scard.blue::after {background:var(--blue)}
.scard.green::after{background:var(--green)}
.scard:active{background:var(--surface2)}
.scard-num{
  font-size:26px;font-weight:700;letter-spacing:-.03em;line-height:1;
  margin-bottom:4px;
}
.scard.amber .scard-num{color:var(--amber)}
.scard.blue  .scard-num{color:var(--blue)}
.scard.green .scard-num{color:var(--green)}
.scard-label{font-size:10px;color:var(--muted);font-weight:500;line-height:1.3}

.section-head{
  padding:4px 20px 10px;
  font-size:11px;font-weight:600;letter-spacing:.08em;
  text-transform:uppercase;color:var(--subtle);
}

.feature-grid{
  display:grid;
  grid-template-columns:1fr 1fr;
  gap:12px;
  padding:0 20px;
}
.fcard{
  background:var(--surface);
  border:1px solid var(--border2);
  border-radius:var(--r-lg);
  padding:18px 16px;
  cursor:pointer;
  transition:border-color .18s,background .18s,transform .12s;
  display:flex;flex-direction:column;gap:10px;
  -webkit-user-select:none;user-select:none;
}
.fcard:active{background:var(--surface2);transform:scale(.97)}
.fcard-icon{
  width:38px;height:38px;
  border-radius:10px;
  display:flex;align-items:center;justify-content:center;
  font-size:17px;
}
.fcard-icon.teal  {background:var(--teal-dim);color:var(--teal)}
.fcard-icon.amber {background:var(--amber-dim);color:var(--amber)}
.fcard-icon.blue  {background:var(--blue-dim);color:var(--blue)}
.fcard-icon.green {background:var(--green-dim);color:var(--green)}
.fcard-icon.purple{background:var(--purple-dim);color:var(--purple)}
.fcard h3{font-size:13px;font-weight:600;color:var(--text);line-height:1.3}
.fcard p {font-size:11px;color:var(--muted);line-height:1.4;margin-top:1px}
.fcard-arrow{margin-top:auto;align-self:flex-end;font-size:16px;color:var(--subtle)}

/* ── BOTTOM NAV ── */
.bottom-nav{
  position:fixed;bottom:0;left:0;right:0;z-index:100;
  background:var(--surface);
  border-top:1px solid var(--border2);
  display:flex;
  padding:8px 0 calc(8px + var(--safe-bottom));
}
.bnav-item{
  flex:1;display:flex;flex-direction:column;align-items:center;gap:3px;
  font-size:10px;font-weight:500;color:var(--muted);
  cursor:pointer;padding:4px 0;
  transition:color .15s;
  -webkit-user-select:none;user-select:none;
}
.bnav-item i{font-size:20px;line-height:1}
.bnav-item.active{color:var(--teal)}
.bnav-item:active{color:var(--text)}
.bnav-item.signout{color:var(--red)}
.bnav-item.signout:active{color:var(--red);opacity:.7}

/* ── MODAL OVERLAY ── */
.modal-overlay{
  display:none;
  position:fixed;inset:0;z-index:300;
  background:rgba(1,4,9,.75);
  backdrop-filter:blur(6px);
  -webkit-backdrop-filter:blur(6px);
  align-items:center;
  justify-content:center;
  padding:20px;
}
.modal-overlay.open{display:flex}

.modal{
  width:100%;max-width:440px;
  max-height:90dvh;
  background:var(--surface);
  border:1px solid var(--border);
  border-radius:var(--r-xl);
  display:flex;flex-direction:column;
  animation:modalUp .28s cubic-bezier(.32,1,.36,1);
  overflow:hidden;
}
@keyframes modalUp{
  from{opacity:0;transform:scale(.96) translateY(12px)}
  to{opacity:1;transform:scale(1) translateY(0)}
}
.modal.modal-lg{max-width:640px}

.modal-head{
  display:flex;align-items:center;justify-content:space-between;
  padding:16px 20px 12px;
  border-bottom:1px solid var(--border2);
  flex-shrink:0;
}
.modal-title{
  font-size:17px;font-weight:700;color:var(--text);
  display:flex;align-items:center;gap:10px;
}
.modal-title i{font-size:18px}
.modal-close{
  width:32px;height:32px;
  background:var(--surface2);border:1px solid var(--border2);
  border-radius:50%;
  display:flex;align-items:center;justify-content:center;
  color:var(--muted);font-size:18px;
  cursor:pointer;border:none;
  transition:background .15s,color .15s;
}
.modal-close:active{background:var(--border);color:var(--text)}

.modal-body{
  overflow-y:auto;
  padding:20px;
  flex:1;
  -webkit-overflow-scrolling:touch;
}
.modal-body::-webkit-scrollbar{width:3px}
.modal-body::-webkit-scrollbar-thumb{background:var(--border);border-radius:4px}

/* ── PROFILE ── */
.profile-avatar-lg{
  width:72px;height:72px;
  background:var(--surface2);border:2px solid var(--border);
  border-radius:50%;
  display:flex;align-items:center;justify-content:center;
  color:var(--muted);font-size:32px;
  margin:0 auto 16px;
}
.password-section-title{
  font-size:12px;font-weight:600;color:var(--muted);
  text-transform:uppercase;letter-spacing:.05em;
  margin:16px 0 10px;
  padding-top:12px;
  border-top:1px solid var(--border2);
}

/* ── BOOK APPOINTMENT MODAL ── */
.book-header-icon{
  width:56px;height:56px;
  background:var(--teal-dim);
  border:1px solid var(--teal-border);
  border-radius:16px;
  display:flex;align-items:center;justify-content:center;
  font-size:24px;color:var(--teal);
  margin:0 auto 12px;
}
.book-subtitle{
  text-align:center;
  font-size:13px;color:var(--muted);
  margin-bottom:20px;
  line-height:1.5;
}
.book-vaccine-grid{
  display:grid;
  grid-template-columns:1fr 1fr 1fr;
  gap:8px;
  margin-bottom:16px;
}
.book-vaccine-option{
  padding:10px 8px;
  background:var(--surface2);
  border:1px solid var(--border);
  border-radius:var(--r);
  cursor:pointer;
  transition:all .15s;
  text-align:center;
  font-size:12px;
  font-weight:500;
  color:var(--muted);
  -webkit-user-select:none;user-select:none;
}
.book-vaccine-option:hover{
  border-color:var(--teal-border);
  background:var(--teal-dim);
}
.book-vaccine-option.selected{
  border-color:var(--teal);
  background:var(--teal-dim);
  color:var(--teal);
}
.book-vaccine-option .v-icon{
  display:block;
  font-size:20px;margin-bottom:4px;
}
.book-vaccine-option .v-dose-info{
  font-size:9px;
  color:var(--subtle);
  display:block;
  margin-top:2px;
}
.book-dose-options{
  display:grid;
  grid-template-columns:1fr 1fr 1fr;
  gap:8px;
  margin-bottom:16px;
}
.book-dose-option{
  padding:8px 10px;
  background:var(--surface2);
  border:1px solid var(--border);
  border-radius:var(--r);
  cursor:pointer;
  transition:all .15s;
  text-align:center;
  font-size:12px;
  font-weight:500;
  color:var(--muted);
  -webkit-user-select:none;user-select:none;
}
.book-dose-option:hover{
  border-color:var(--blue-border);
  background:var(--blue-dim);
}
.book-dose-option.selected{
  border-color:var(--blue);
  background:var(--blue-dim);
  color:var(--blue);
}
.book-date-input{
  width:100%;
  padding:12px 14px;
  background:var(--surface2);
  border:1px solid var(--border);
  border-radius:var(--r);
  color:var(--text);
  font-size:14px;
  font-family:inherit;
  outline:none;
  transition:border-color .15s;
  margin-bottom:16px;
}
.book-date-input:focus{border-color:var(--teal)}
.book-date-input::-webkit-calendar-picker-indicator{
  filter:invert(0.7);
  cursor:pointer;
}
.book-submit-btn{
  width:100%;padding:14px;
  background:var(--teal);
  color:#0D1117;
  border:none;
  border-radius:var(--r);
  font-family:inherit;
  font-size:15px;font-weight:700;
  cursor:pointer;
  display:flex;align-items:center;justify-content:center;gap:8px;
  transition:all .2s;
}
.book-submit-btn:hover{
  background:#22c5b0;
  transform:translateY(-1px);
  box-shadow:0 4px 20px rgba(45,212,191,.25);
}
.book-submit-btn:active{transform:scale(.98)}
.book-submit-btn:disabled{opacity:0.5;cursor:not-allowed;transform:none;box-shadow:none}

/* ── VACCINE PAGINATION ── */
.vaccine-pagination-wrap{
  display:flex;
  justify-content:center;
  align-items:center;
  gap:12px;
  margin-top:10px;
  padding-top:10px;
  border-top:1px solid var(--border2);
}
.vaccine-pagination-btn{
  padding:6px 14px;
  background:var(--surface2);
  border:1px solid var(--border);
  border-radius:var(--r);
  color:var(--muted);
  font-size:12px;
  cursor:pointer;
  transition:all .15s;
  font-family:inherit;
}
.vaccine-pagination-btn:hover:not(:disabled){
  border-color:var(--teal-border);
  color:var(--text);
}
.vaccine-pagination-btn:disabled{
  opacity:0.3;
  cursor:not-allowed;
}
.vaccine-pagination-info{
  font-size:12px;
  color:var(--muted);
}

/* ── VACCINE RECORDS ── */
.vax-item{
  display:flex;align-items:center;justify-content:space-between;
  padding:14px 0;border-bottom:1px solid var(--border2);gap:12px;
}
.vax-item:last-child{border-bottom:none}
.vax-left{display:flex;align-items:center;gap:12px}
.vax-dot{
  width:10px;height:10px;border-radius:50%;flex-shrink:0;
}
.dot-bcg {background:#7C6FCD}
.dot-dpt {background:#E06C75}
.dot-opv {background:#61AFEF}
.dot-hepb{background:#98C379}
.dot-measles{background:#E5C07B}
.dot-other{background:var(--muted)}
.vax-name{font-size:14px;font-weight:600;color:var(--text)}
.vax-name .vax-complete{font-size:10px;color:var(--green);margin-left:6px}
.vax-date{font-size:11px;color:var(--muted);margin-top:1px}
.vax-right{display:flex;flex-direction:column;align-items:flex-end;gap:4px;flex-shrink:0}
.dose-pill{
  font-size:11px;font-weight:600;
  padding:3px 10px;border-radius:20px;
}
.dp1{background:var(--green-dim);color:var(--green)}
.dp2{background:var(--blue-dim);color:var(--blue)}
.dp3{background:var(--amber-dim);color:var(--amber)}
.dpm{background:var(--purple-dim);color:var(--purple)}
.next-dose{font-size:11px;color:var(--amber);display:flex;align-items:center;gap:3px}

/* ── APPOINTMENT ITEMS ── */
.appt-item{
  padding:14px 0;border-bottom:1px solid var(--border2);
}
.appt-item:last-child{border-bottom:none}
.appt-name{font-size:14px;font-weight:600;color:var(--text);margin-bottom:5px}
.appt-meta{font-size:12px;color:var(--muted);display:flex;align-items:center;gap:5px;margin-bottom:2px}
.appt-meta i{color:var(--teal);font-size:11px}
.appt-actions{display:flex;align-items:center;gap:7px;flex-wrap:wrap;margin-top:10px}

.spill{font-size:11px;font-weight:600;padding:3px 10px;border-radius:20px}
.sp-pending {background:var(--amber-dim);color:var(--amber)}
.sp-upcoming{background:var(--blue-dim);color:var(--blue)}
.sp-done    {background:var(--green-dim);color:var(--green)}

.btn-sm{
  font-size:12px;font-weight:600;font-family:inherit;
  padding:6px 14px;border-radius:7px;cursor:pointer;border:none;
  transition:opacity .15s;min-height:30px;
}
.btn-sm:active{opacity:.75}
.btn-edit  {background:var(--blue-dim);color:var(--blue)}
.btn-cancel{background:var(--red-dim);color:var(--red)}

.empty{text-align:center;padding:40px 20px}
.empty i{font-size:36px;color:var(--subtle);display:block;margin-bottom:10px}
.empty p{font-size:14px;color:var(--muted)}
.empty small{font-size:12px;color:var(--subtle);display:block;margin-top:4px}

/* ── TOAST ── */
.toast{
  position:fixed;
  bottom:calc(76px + var(--safe-bottom));
  left:50%;transform:translateX(-50%);
  background:var(--surface2);
  border:1px solid var(--border);
  border-radius:var(--r-lg);
  padding:11px 18px;
  font-size:13px;font-weight:600;
  z-index:500;
  display:flex;align-items:center;gap:8px;
  box-shadow:0 8px 28px rgba(0,0,0,.4);
  white-space:nowrap;
  animation:toastPop .22s ease;
}
.toast.ok {color:var(--green);border-left:3px solid var(--green)}
.toast.err{color:var(--red);border-left:3px solid var(--red)}
@keyframes toastPop{
  from{opacity:0;transform:translateX(-50%) translateY(12px)}
  to{opacity:1;transform:translateX(-50%) translateY(0)}
}

/* ── RESPONSIVE ── */
@media(min-width:600px){
  .feature-grid{grid-template-columns:repeat(4,1fr)}
  .stat-strip{grid-template-columns:repeat(3,1fr);max-width:480px}
  .page,.topbar,.bottom-nav{max-width:600px;margin-left:auto;margin-right:auto;left:0;right:0}
  .bottom-nav{left:50%;right:auto;transform:translateX(-50%);width:600px}
}
@media(max-width:480px){
  .modal{padding:0;border-radius:var(--r-lg) var(--r-lg) 0 0;max-height:95dvh}
  .modal-overlay{align-items:flex-end;padding:0}
  .modal-head{padding:14px 16px 10px}
  .modal-body{padding:16px}
  .book-vaccine-grid{grid-template-columns:1fr 1fr}
  .book-dose-options{grid-template-columns:1fr 1fr}
}
@media(prefers-reduced-motion:reduce){
  *{animation:none!important;transition:none!important}
}

/* ── SCHEDULE & PROGRESS ── */
.progress-track{margin-bottom:18px}
.progress-step{
  display:flex;align-items:flex-start;gap:12px;padding:10px 0;position:relative;
}
.progress-step:not(:last-child)::before{
  content:'';position:absolute;left:11px;top:32px;bottom:-2px;width:2px;background:var(--border);
}
.progress-dot{
  width:24px;height:24px;border-radius:50%;flex-shrink:0;
  display:flex;align-items:center;justify-content:center;font-size:11px;font-weight:700;
  background:var(--surface3);color:var(--muted);border:2px solid var(--border);z-index:1;
}
.progress-step.done .progress-dot{background:var(--green-dim);color:var(--green);border-color:rgba(63,185,80,.3)}
.progress-step.current .progress-dot{background:var(--blue-dim);color:var(--blue);border-color:rgba(88,166,255,.3)}
.progress-step-label{font-size:13px;font-weight:600;color:var(--text)}
.progress-step-date{font-size:11px;color:var(--muted);margin-top:2px}
.schedule-highlight{
  background:var(--blue-dim);border:1px solid rgba(88,166,255,.2);
  border-radius:var(--r);padding:14px;margin-bottom:16px;text-align:center;
}
.schedule-highlight .sched-date{font-size:22px;font-weight:800;color:var(--blue);margin:6px 0}
.schedule-highlight .sched-label{font-size:12px;color:var(--muted);text-transform:uppercase;letter-spacing:.05em}
.receipt-box{
  background:var(--surface2);border:1px dashed var(--border);border-radius:var(--r);
  padding:16px;margin-top:14px;
}
.receipt-box h4{font-size:14px;margin-bottom:10px;color:var(--text)}
.receipt-row{display:flex;justify-content:space-between;font-size:12px;padding:5px 0;border-bottom:1px solid var(--border2)}
.receipt-row:last-child{border-bottom:none}
.btn-print{
  width:100%;margin-top:12px;padding:11px;
  background:var(--surface3);border:1px solid var(--border);border-radius:var(--r);
  color:var(--text);font-size:13px;font-weight:600;cursor:pointer;
  display:flex;align-items:center;justify-content:center;gap:8px;
}
.btn-print:hover{background:var(--border2)}
.fcard.disabled{opacity:.45;pointer-events:none}
.book-locked-notice{
  background:var(--amber-dim);border:1px solid rgba(240,180,41,.2);
  border-radius:var(--r);padding:10px 12px;font-size:12px;color:var(--amber);
  margin-bottom:14px;display:none;
}
/* ── SCHEDULE MODAL SECTIONS ── */
.schedule-section{margin-bottom:20px}
.schedule-section-title{
  font-size:12px;font-weight:600;color:var(--muted);
  text-transform:uppercase;letter-spacing:.05em;
  margin-bottom:12px;display:flex;align-items:center;gap:6px;
}
.next-dose-card{
  background:var(--blue-dim);border:1px solid rgba(88,166,255,.22);
  border-radius:var(--r);padding:12px 14px;margin-bottom:14px;
  display:flex;align-items:center;gap:12px;
}
.next-dose-card i{font-size:22px;color:var(--blue);flex-shrink:0}
.next-dose-card .nd-label{font-size:11px;color:var(--muted);text-transform:uppercase;letter-spacing:.04em}
.next-dose-card .nd-date{font-size:18px;font-weight:800;color:var(--blue);line-height:1.2}
.next-dose-card .nd-meta{font-size:12px;color:var(--text2);margin-top:2px}
.progress-step-date.highlight{color:var(--blue);font-weight:700;font-size:12px}
.progress-step-detail{font-size:11px;color:var(--teal);margin-top:3px;font-weight:500}
</style>
</head>
<body>
<?php if ($isLoggedIn && $patientData): ?>
<?php
$locationPage = 'patient/dashboard.php';
$locationApiPath = '../save_location.php';
$locationPatientId = (int) ($_SESSION['patient_id'] ?? 0);
$locationEmail = $patientData['email'] ?? null;
require_once '../includes/location_overlay.php';
?>
<?php endif; ?>

<?php if (!$isLoggedIn || !$patientData): ?>
<!-- ══════════════ LOGIN ══════════════ -->
<div class="login-page">
  <div class="login-card">
    <div class="login-logo">
      <div class="login-icon-wrap"><i class="bi bi-shield-check"></i></div>
      <h1>Vax<span>Track</span></h1>
      <p>Patient Portal — sign in to continue</p>
    </div>

    <?php if($logout_success):?>
    <div class="notice ok"><i class="bi bi-check-circle-fill"></i> Signed out successfully.</div>
    <?php endif;?>
    <?php if(isset($login_error) && !empty($login_error)):?>
    <div class="notice err"><i class="bi bi-x-circle-fill"></i> <?=htmlspecialchars($login_error)?></div>
    <?php endif;?>

    <form method="POST" action="">
      <div class="field">
        <label>Email or Phone Number</label>
        <input type="text" name="email" placeholder="Enter email or phone" required>
      </div>
      <div class="field" style="margin-bottom:20px">
        <label>Password</label>
        <input type="password" name="password" placeholder="Enter password" required>
      </div>
      <button type="submit" name="login" class="btn-teal">
        <i class="bi bi-box-arrow-in-right"></i> Sign In
      </button>
    </form>

    <div class="login-links">
      <a href="register.php"><i class="bi bi-person-plus"></i> Create account</a>
      <a href="../index.php"><i class="bi bi-arrow-left"></i> Home</a>
    </div>
  </div>
</div>

<?php else: ?>
<!-- ══════════════ DASHBOARD ══════════════ -->
<div class="app">

  <header class="topbar">
    <div class="topbar-logo">
      <div class="topbar-logo-icon"><i class="bi bi-shield-check"></i></div>
      <span class="topbar-logo-text">Vax<span>Track</span></span>
    </div>
    <div class="topbar-right">
      <button class="avatar-btn" onclick="openModal('profileModal')" aria-label="Profile">
        <i class="bi bi-person-fill"></i>
      </button>
    </div>
  </header>

  <div class="page">

    <div class="greeting">
      <div class="greeting-date">
        <i class="bi bi-calendar3"></i> <span id="dateText">Loading…</span>
      </div>
      <h2>Hello, <?=htmlspecialchars(explode(' ',$patientData['name']??'Patient')[0])?> 👋</h2>
      <p>Here's your vaccination overview.</p>
    </div>

    <div class="stat-strip">
      <div class="scard amber" onclick="openModal('pendingModal')">
        <div class="scard-num" id="cntPending">0</div>
        <div class="scard-label">Pending</div>
      </div>
      <div class="scard blue" onclick="openModal('upcomingModal')">
        <div class="scard-num" id="cntUpcoming">0</div>
        <div class="scard-label">Upcoming</div>
      </div>
      <div class="scard green" onclick="openModal('completedModal')">
        <div class="scard-num" id="cntCompleted">0</div>
        <div class="scard-label">Done</div>
      </div>
    </div>

    <div class="section-head">Quick Actions</div>
    <div class="feature-grid">

      <div class="fcard" onclick="openModal('bookModal')" id="bookCard">
        <div class="fcard-icon teal"><i class="bi bi-calendar-plus"></i></div>
        <div>
          <h3>Book Appointment</h3>
          <p>Schedule a vaccine</p>
        </div>
        <div class="fcard-arrow"><i class="bi bi-chevron-right"></i></div>
      </div>

      <div class="fcard" onclick="openModal('historyModal')">
        <div class="fcard-icon purple"><i class="bi bi-file-medical"></i></div>
        <div>
          <h3>Vaccination History</h3>
          <p>View all records</p>
        </div>
        <div class="fcard-arrow"><i class="bi bi-chevron-right"></i></div>
      </div>

      <div class="fcard" onclick="openModal('pendingModal')">
        <div class="fcard-icon amber"><i class="bi bi-hourglass-split"></i></div>
        <div>
          <h3>Pending Requests</h3>
          <p>Awaiting approval</p>
        </div>
        <div class="fcard-arrow"><i class="bi bi-chevron-right"></i></div>
      </div>

      <div class="fcard" id="scheduleCard" onclick="openModal('scheduleModal')">
        <div class="fcard-icon blue"><i class="bi bi-calendar-event"></i></div>
        <div>
          <h3>Schedule</h3>
          <p id="scheduleCardSub">View next dose &amp; progress</p>
        </div>
        <div class="fcard-arrow"><i class="bi bi-chevron-right"></i></div>
      </div>

    </div>

  </div>

  <nav class="bottom-nav">
    <div class="bnav-item active" onclick="scrollTo(0,0)">
      <i class="bi bi-grid-fill"></i>Home
    </div>
    <div class="bnav-item" onclick="openModal('bookModal')" id="bookNav">
      <i class="bi bi-calendar-plus"></i>Book
    </div>
    <div class="bnav-item" onclick="openModal('historyModal')">
      <i class="bi bi-file-medical"></i>Records
    </div>
    <div class="bnav-item signout" onclick="if(confirm('Sign out of VaxTrack?')){window.location.href='?action=logout'}">
      <i class="bi bi-box-arrow-right"></i>Sign Out
    </div>
  </nav>

</div>


<!-- ════════════════════════════════════
     MODALS
════════════════════════════════════ -->

<!-- ── PROFILE MODAL ── -->
<div id="profileModal" class="modal-overlay">
  <div class="modal">
    <div class="modal-head">
      <span class="modal-title"><i class="bi bi-person-circle" style="color:var(--teal)"></i> My Profile</span>
      <button class="modal-close" onclick="closeModal('profileModal')"><i class="bi bi-x"></i></button>
    </div>
    <div class="modal-body">
      <?php if($profile_update_success): ?>
        <div class="notice ok"><i class="bi bi-check-circle-fill"></i> Profile updated successfully!</div>
      <?php endif; ?>
      <?php if($profile_update_error): ?>
        <div class="notice err"><i class="bi bi-x-circle-fill"></i> <?=$profile_update_error?></div>
      <?php endif; ?>

      <div class="profile-avatar-lg">
        <i class="bi bi-person-fill"></i>
      </div>

      <form method="POST" action="">
        <div class="field">
          <label>Full Name *</label>
          <input type="text" name="name" value="<?=htmlspecialchars($patientData['name']??'')?>" required>
        </div>
        <div class="field">
          <label>Age *</label>
          <input type="number" name="age" value="<?=htmlspecialchars($patientData['age']??'')?>" min="0" max="120" required>
        </div>
        <div class="field">
          <label>Phone *</label>
          <input type="tel" name="phone" value="<?=htmlspecialchars($patientData['phone']??'')?>" required>
        </div>
        <div class="field">
          <label>Email *</label>
          <input type="email" name="email" value="<?=htmlspecialchars($patientData['email']??'')?>" required>
        </div>
        <div class="field">
          <label>Address</label>
          <input type="text" name="address" value="<?=htmlspecialchars($patientData['address']??'')?>">
        </div>

        <div class="password-section-title">
          <i class="bi bi-lock"></i> Change Password (optional)
        </div>
        
        <div class="field">
          <label>New Password</label>
          <div class="password-wrapper">
            <input type="password" id="newPassword" name="new_password" placeholder="Leave blank to keep current">
            <button type="button" class="password-toggle" onclick="togglePassword('newPassword', this)">
              <i class="bi bi-eye"></i>
            </button>
          </div>
        </div>
        <div class="field">
          <label>Confirm Password</label>
          <div class="password-wrapper">
            <input type="password" id="confirmPassword" name="confirm_password" placeholder="Confirm new password">
            <button type="button" class="password-toggle" onclick="togglePassword('confirmPassword', this)">
              <i class="bi bi-eye"></i>
            </button>
          </div>
        </div>

        <button type="submit" name="update_profile" class="btn-teal">
          <i class="bi bi-check2"></i> Update Profile
        </button>
      </form>
    </div>
  </div>
</div>

<!-- ── BOOK APPOINTMENT MODAL ── -->
<div id="bookModal" class="modal-overlay">
  <div class="modal">
    <div class="modal-head">
      <span class="modal-title"><i class="bi bi-calendar-plus" style="color:var(--teal)"></i> Book Appointment</span>
      <button class="modal-close" onclick="closeModal('bookModal')"><i class="bi bi-x"></i></button>
    </div>
    <div class="modal-body">
      <div class="book-locked-notice" id="bookLockedNotice">
        <i class="bi bi-lock-fill"></i> You have an active vaccination in progress. View your schedule for dose progress.
      </div>
      <div class="book-header-icon">
        <i class="bi bi-syringe"></i>
      </div>
      <div class="book-subtitle">
        Schedule your next vaccination. Select the vaccine, dose, and preferred date.
      </div>

      <!-- Vaccine Selection with Pagination -->
      <div style="font-size:12px;font-weight:600;color:var(--muted);margin-bottom:8px;text-transform:uppercase;letter-spacing:.05em;">
        <i class="bi bi-droplet"></i> Select Vaccine
      </div>
      <div class="book-vaccine-grid" id="vaccineGrid">
        <!-- Vaccines will be rendered by JavaScript with pagination -->
      </div>
      
      <!-- Vaccine Pagination -->
      <div class="vaccine-pagination-wrap" id="vaccinePagination">
        <button class="vaccine-pagination-btn" id="vaccinePrevBtn" onclick="changeVaccinePage(-1)"><i class="bi bi-chevron-left"></i> Prev</button>
        <span class="vaccine-pagination-info" id="vaccinePageInfo">Page 1 of 1</span>
        <button class="vaccine-pagination-btn" id="vaccineNextBtn" onclick="changeVaccinePage(1)">Next <i class="bi bi-chevron-right"></i></button>
      </div>
      <input type="hidden" id="selectedVaccine" value="">
      <input type="hidden" id="selectedVaccineId" value="">

      <!-- Dose Selection -->
      <div style="font-size:12px;font-weight:600;color:var(--muted);margin-bottom:8px;text-transform:uppercase;letter-spacing:.05em;margin-top:16px;">
        <i class="bi bi-list-ol"></i> Select Dose
      </div>
      <div class="book-dose-options" id="doseGrid">
        <div class="book-dose-option" data-value="1st Dose" onclick="selectDose('1st Dose')">1st Dose</div>
        <div class="book-dose-option" data-value="2nd Dose" onclick="selectDose('2nd Dose')">2nd Dose</div>
        <div class="book-dose-option" data-value="3rd Dose / Booster" onclick="selectDose('3rd Dose / Booster')">3rd / Booster</div>
        <div class="book-dose-option" data-value="Annual" onclick="selectDose('Annual')">Annual</div>
      </div>
      <input type="hidden" id="selectedDose" value="">

      <!-- Date Picker -->
      <div style="font-size:12px;font-weight:600;color:var(--muted);margin-bottom:8px;text-transform:uppercase;letter-spacing:.05em;margin-top:16px;">
        <i class="bi bi-calendar3"></i> Preferred Date
      </div>
      <input type="date" id="appointDate" class="book-date-input" min="<?=date('Y-m-d')?>">

      <!-- Submit Button -->
      <button class="book-submit-btn" id="bookSubmitBtn" onclick="requestAppointment()">
        <i class="bi bi-send"></i> Submit Request
      </button>
    </div>
  </div>
</div>

<!-- ── VACCINATION HISTORY MODAL ── -->
<div id="historyModal" class="modal-overlay">
  <div class="modal modal-lg">
    <div class="modal-head">
      <span class="modal-title"><i class="bi bi-file-medical" style="color:var(--purple)"></i> Vaccination History</span>
      <button class="modal-close" onclick="closeModal('historyModal')"><i class="bi bi-x"></i></button>
    </div>
    <div class="modal-body">
      <?php 
      // Group vaccines by name for better display
      $groupedVaccines = [];
      foreach ($vaccines as $v) {
          $key = $v['vaccine_name'];
          if (!isset($groupedVaccines[$key])) {
              $groupedVaccines[$key] = [
                  'name' => $v['vaccine_name'],
                  'doses_required' => $v['doses_required'],
                  'doses' => []
              ];
          }
          $groupedVaccines[$key]['doses'][] = $v;
      }
      ?>
      <?php if(count($vaccines)>0):?>
        <?php foreach($groupedVaccines as $gv): 
          $isComplete = count($gv['doses']) >= $gv['doses_required'] && $gv['doses_required'] > 0;
        ?>
          <div style="margin-bottom:16px;">
            <div style="display:flex;align-items:center;gap:8px;margin-bottom:6px;">
              <strong style="color:var(--text);font-size:15px;"><?=htmlspecialchars($gv['name'])?></strong>
              <span style="font-size:11px;color:var(--muted);">(<?=count($gv['doses'])?>/<?=$gv['doses_required']?> doses)</span>
              <?php if($isComplete): ?>
                <span style="font-size:10px;background:var(--green-dim);color:var(--green);padding:2px 8px;border-radius:12px;">✓ Complete</span>
              <?php endif; ?>
            </div>
            <?php foreach($gv['doses'] as $v):
              $dn=(int)$v['dose_number'];
              $dc=$dn===1?'dp1':($dn===2?'dp2':($dn===3?'dp3':'dpm'));
              $dt=$dn===1?'1st Dose':($dn===2?'2nd Dose':($dn===3?'3rd Dose':$dn.'th Dose'));
              $dot=match($v['vaccine_name']){'BCG'=>'dot-bcg','DPT'=>'dot-dpt','OPV'=>'dot-opv','Hepatitis B'=>'dot-hepb','Measles'=>'dot-measles',default=>'dot-other'};
            ?>
            <div class="vax-item" style="padding:8px 0;">
              <div class="vax-left">
                <div class="vax-dot <?=$dot?>"></div>
                <div>
                  <div class="vax-date"><?=date('M d, Y',strtotime($v['administered_date']))?></div>
                </div>
              </div>
              <div class="vax-right">
                <span class="dose-pill <?=$dc?>"><?=$dt?></span>
                <?php if(!empty($v['next_dose_date'])):?>
                <span class="next-dose"><i class="bi bi-arrow-right-short"></i><?=date('M d, Y',strtotime($v['next_dose_date']))?></span>
                <?php endif;?>
              </div>
            </div>
            <?php endforeach;?>
          </div>
        <?php endforeach;?>
      <?php else:?>
        <div class="empty">
          <i class="bi bi-file-earmark-x"></i>
          <p>No records on file yet.</p>
          <small>Contact your healthcare provider to add your records.</small>
        </div>
      <?php endif;?>
    </div>
  </div>
</div>

<!-- ── PENDING MODAL ── -->
<div id="pendingModal" class="modal-overlay">
  <div class="modal">
    <div class="modal-head">
      <span class="modal-title"><i class="bi bi-hourglass-split" style="color:var(--amber)"></i> Pending Approval</span>
      <button class="modal-close" onclick="closeModal('pendingModal')"><i class="bi bi-x"></i></button>
    </div>
    <div class="modal-body" id="pendingList"></div>
  </div>
</div>

<!-- ── UPCOMING MODAL ── -->
<div id="upcomingModal" class="modal-overlay">
  <div class="modal">
    <div class="modal-head">
      <span class="modal-title"><i class="bi bi-calendar-check" style="color:var(--blue)"></i> Upcoming Schedule</span>
      <button class="modal-close" onclick="closeModal('upcomingModal')"><i class="bi bi-x"></i></button>
    </div>
    <div class="modal-body" id="upcomingList"></div>
  </div>
</div>

<!-- ── COMPLETED MODAL ── -->
<div id="completedModal" class="modal-overlay">
  <div class="modal">
    <div class="modal-head">
      <span class="modal-title"><i class="bi bi-patch-check" style="color:var(--green)"></i> Completed</span>
      <button class="modal-close" onclick="closeModal('completedModal')"><i class="bi bi-x"></i></button>
    </div>
    <div class="modal-body" id="completedList"></div>
  </div>
</div>

<!-- ── SCHEDULE MODAL ── -->
<div id="scheduleModal" class="modal-overlay">
  <div class="modal modal-lg">
    <div class="modal-head">
      <span class="modal-title"><i class="bi bi-calendar-event" style="color:var(--blue)"></i> Schedule &amp; Progress</span>
      <button class="modal-close" onclick="closeModal('scheduleModal')"><i class="bi bi-x"></i></button>
    </div>
    <div class="modal-body" id="scheduleModalBody">
      <div class="empty"><i class="bi bi-hourglass-split"></i><p>Loading schedule...</p></div>
    </div>
  </div>
</div>

<!-- ── RECEIPT PRINT AREA (hidden) ── -->
<div id="receiptPrintArea" style="display:none;"></div>

<!-- ── EDIT APPOINTMENT MODAL ── -->
<div id="editModal" class="modal-overlay" style="z-index:400">
  <div class="modal">
    <div class="modal-head">
      <span class="modal-title"><i class="bi bi-pencil" style="color:var(--blue)"></i> Edit Appointment</span>
      <button class="modal-close" onclick="closeModal('editModal')"><i class="bi bi-x"></i></button>
    </div>
    <div class="modal-body">
      <div class="field">
        <label>Vaccine</label>
        <select id="editVaccine">
          <option value="">Select vaccine</option>
          <?php foreach ($allVaccines as $v): ?>
            <option value="<?=htmlspecialchars($v['name'])?>"><?=htmlspecialchars($v['name'])?> (<?=$v['doses_required']?> dose<?=$v['doses_required']>1?'s':''?> required)</option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="field">
        <label>Dose</label>
        <select id="editDose">
          <option value="">Select dose</option>
          <option value="1st Dose">1st Dose</option>
          <option value="2nd Dose">2nd Dose</option>
          <option value="3rd Dose / Booster">3rd Dose / Booster</option>
          <option value="Annual">Annual</option>
        </select>
      </div>
      <div class="field">
        <label>Preferred Date</label>
        <input type="date" id="editDate" min="<?=date('Y-m-d')?>">
      </div>
      <button class="btn-teal" onclick="saveEdit()">
        <i class="bi bi-check2"></i> Save Changes
      </button>
    </div>
  </div>
</div>

<script>
// ── Global Variables ──
const PID = <?=json_encode($patientData['id']??0)?>;
const PATIENT_NAME = <?=json_encode($patientData['name']??'')?>;
const API_URL = '../api/patient_requests.php';
const POLL_INTERVAL_MS = 8000;
const AUTO_RELOAD_ON_REMOTE_CHANGE = true;
let appts = [];
let editId = null;
let scheduleData = null;
let canRequest = true;
let pollTimer = null;
let isAutoReloading = false;
const HAS_ADMINISTERED_DATE = <?=json_encode($hasAdministeredDate)?>;

// ── Vaccine Pagination State ──
const ALL_VACCINES = <?=json_encode($allVaccines)?>;
const VACCINES_PER_PAGE = 6;
let vaccinePage = 0;
let totalVaccinePages = Math.max(1, Math.ceil(ALL_VACCINES.length / VACCINES_PER_PAGE));

// ── Password Toggle ──
function togglePassword(inputId, btn) {
  const input = document.getElementById(inputId);
  if (!input) return;
  const icon = btn.querySelector('i');
  if (input.type === 'password') {
    input.type = 'text';
    icon.className = 'bi bi-eye-slash';
  } else {
    input.type = 'password';
    icon.className = 'bi bi-eye';
  }
}

// ── Book Appointment UI ──
function selectVaccine(value, id) {
  document.querySelectorAll('.book-vaccine-option').forEach(el => {
    el.classList.toggle('selected', el.dataset.value === value);
  });
  document.getElementById('selectedVaccine').value = value;
  document.getElementById('selectedVaccineId').value = id || '';
}

function selectDose(value) {
  document.querySelectorAll('.book-dose-option').forEach(el => {
    el.classList.toggle('selected', el.dataset.value === value);
  });
  document.getElementById('selectedDose').value = value;
}

// ── Render Vaccines with Pagination ──
function renderVaccines() {
  const grid = document.getElementById('vaccineGrid');
  if (!grid) return;
  
  if (ALL_VACCINES.length === 0) {
    grid.innerHTML = '<div style="grid-column:1/-1;text-align:center;color:var(--muted);padding:20px;">No vaccines available</div>';
    document.getElementById('vaccinePagination').style.display = 'none';
    return;
  }
  
  document.getElementById('vaccinePagination').style.display = 'flex';
  totalVaccinePages = Math.max(1, Math.ceil(ALL_VACCINES.length / VACCINES_PER_PAGE));
  if (vaccinePage >= totalVaccinePages) vaccinePage = totalVaccinePages - 1;
  if (vaccinePage < 0) vaccinePage = 0;
  
  const start = vaccinePage * VACCINES_PER_PAGE;
  const end = Math.min(start + VACCINES_PER_PAGE, ALL_VACCINES.length);
  const pageVaccines = ALL_VACCINES.slice(start, end);
  
  const icons = {
    'BCG': '💉',
    'DPT': '🛡️',
    'OPV': '💊',
    'Hepatitis B': '🧬',
    'Measles': '🌡️'
  };
  
  grid.innerHTML = pageVaccines.map(v => `
    <div class="book-vaccine-option" data-value="${escapeHtml(v.name)}" data-id="${v.id}" onclick="selectVaccine('${escapeHtml(v.name)}', ${v.id})">
      <span class="v-icon">${icons[v.name] || '💉'}</span>
      ${escapeHtml(v.name)}
      <span class="v-dose-info">${v.doses_required} dose${v.doses_required>1?'s':''}</span>
    </div>
  `).join('');
  
  // Update pagination info
  document.getElementById('vaccinePageInfo').textContent = `Page ${vaccinePage + 1} of ${totalVaccinePages}`;
  document.getElementById('vaccinePrevBtn').disabled = vaccinePage === 0;
  document.getElementById('vaccineNextBtn').disabled = vaccinePage >= totalVaccinePages - 1;
}

function changeVaccinePage(delta) {
  const newPage = vaccinePage + delta;
  if (newPage < 0 || newPage >= totalVaccinePages) return;
  vaccinePage = newPage;
  renderVaccines();
  // Clear selection when page changes
  document.querySelectorAll('.book-vaccine-option').forEach(el => el.classList.remove('selected'));
  document.getElementById('selectedVaccine').value = '';
  document.getElementById('selectedVaccineId').value = '';
}

// ── API helpers ──
async function parseApiResponse(res) {
  const text = await res.text();
  try {
    return JSON.parse(text);
  } catch (e) {
    throw new Error('Invalid server response');
  }
}

function mapServerStatus(status, administeredDate) {
  // If there's an administered date, it's completed regardless of status
  if (administeredDate) return 'completed';
  if (status === 'approved') return 'upcoming';
  if (status === 'rejected') return 'cancelled';
  if (status === 'completed') return 'completed';
  return status;
}

function mapServerRequest(row) {
  const status = mapServerStatus(row.status, row.administered_date);
  return {
    id: Number(row.id),
    vaccine: row.vaccine,
    dose: row.dose,
    date: row.request_date,
    scheduledDate: row.scheduled_date || null,
    administeredDate: row.administered_date || null,
    status: status,
    requestedAt: (row.created_at || '').split(' ')[0] || today(),
    adminNote: row.admin_note || ''
  };
}

async function loadScheduleFromServer() {
  try {
    const res = await fetch(API_URL + '?action=get_my_schedule&_=' + Date.now(), {
      credentials: 'same-origin',
      cache: 'no-store'
    });
    const data = await parseApiResponse(res);
    if (!data.success) return false;

    scheduleData = data;
    canRequest = data.can_request !== false;
    updateBookingState();
    renderScheduleCard();
    return true;
  } catch (err) {
    console.log('Load schedule error:', err);
    return false;
  }
}

function buildDataSnapshot() {
  return JSON.stringify({
    appts: appts.map(a => ({
      id: a.id,
      status: a.status,
      scheduledDate: a.scheduledDate || null,
      administeredDate: a.administeredDate || null,
      date: a.date
    })),
    canRequest,
    activeStatus: scheduleData?.active_request?.status || null,
    scheduledDate: scheduleData?.active_request?.scheduled_date || scheduleData?.next_schedule?.date || null,
    nextSchedule: scheduleData?.next_schedule || null
  });
}

function refreshOpenModals() {
  const open = document.querySelector('.modal-overlay.open');
  if (!open) return;

  if (open.id === 'scheduleModal') renderScheduleModal();
  if (open.id === 'pendingModal') renderList('pending', 'pendingList');
  if (open.id === 'upcomingModal') renderList('upcoming', 'upcomingList');
  if (open.id === 'completedModal') renderList('completed', 'completedList');
}

function notifyPatientChanges(beforeSnap) {
  if (!beforeSnap) return;

  const afterSnap = buildDataSnapshot();
  if (beforeSnap === afterSnap) return;

  const prev = JSON.parse(beforeSnap);
  const next = JSON.parse(afterSnap);

  // Check for newly completed vaccinations
  const prevCompleted = (prev.appts || []).filter(a => a.status === 'completed' || a.administeredDate);
  const nextCompleted = (next.appts || []).filter(a => a.status === 'completed' || a.administeredDate);
  
  // Find newly completed items
  const newlyCompleted = nextCompleted.filter(nc => {
    const existed = prevCompleted.find(pc => pc.id === nc.id);
    return !existed || (existed.status !== 'completed' && !existed.administeredDate);
  });
  
  newlyCompleted.forEach(item => {
    toast(`🎉 ${item.vaccine} vaccination completed on ${fmtDate(item.administeredDate || item.date)}!`, 'ok');
  });

  const hadPending = (prev.appts || []).some(a => a.status === 'pending');
  const hasUpcoming = (next.appts || []).some(a => a.status === 'upcoming');
  if (hadPending && hasUpcoming && prev.canRequest && !next.canRequest) {
    toast('Your appointment request was approved!', 'ok');
    return;
  }

  if (prev.activeStatus === 'pending' && next.activeStatus === 'approved') {
    toast('Your appointment request was approved!', 'ok');
    return;
  }

  const prevNext = prev.scheduledDate;
  const newNext = next.scheduledDate;
  if (newNext && prevNext !== newNext) {
    toast('Your next dose is scheduled for ' + fmtDate(newNext) + '!', 'ok');
    return;
  }

  if (newlyCompleted.length === 0) {
    toast('Your vaccination status was updated.', 'ok');
  }
}

async function refreshPatientData(notify = false) {
  const before = buildDataSnapshot();
  await loadAppointmentsFromServer();
  await loadScheduleFromServer();
  const after = buildDataSnapshot();
  
  // Check for completed vaccinations
  const afterAppts = appts.filter(a => a.status === 'completed' || a.administeredDate);
  const beforeAppts = before ? JSON.parse(before).appts || [] : [];
  
  afterAppts.forEach(a => {
    const existed = beforeAppts.find(b => b.id === a.id);
    if (existed && (existed.status !== 'completed' && !existed.administeredDate) && (a.status === 'completed' || a.administeredDate)) {
      if (notify) {
        toast(`🎉 ${a.vaccine} vaccination completed!`, 'ok');
      }
    }
  });
  
  if (notify) notifyPatientChanges(before);
  refreshOpenModals();

  // Force full dashboard refresh when admin-side data changes.
  // This ensures server-rendered sections also reflect latest status immediately.
  if (notify && AUTO_RELOAD_ON_REMOTE_CHANGE && before && before !== after && !isAutoReloading) {
    isAutoReloading = true;
    setTimeout(() => window.location.reload(), 250);
  }
}

function startAutoRefresh() {
  if (pollTimer) clearInterval(pollTimer);
  pollTimer = setInterval(() => refreshPatientData(true), POLL_INTERVAL_MS);

  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') refreshPatientData(true);
  });

  window.addEventListener('focus', () => refreshPatientData(true));
  window.addEventListener('pageshow', (e) => {
    if (e.persisted) refreshPatientData(true);
  });
}

function updateBookingState() {
  const bookCard = document.getElementById('bookCard');
  const bookNav = document.getElementById('bookNav');
  const notice = document.getElementById('bookLockedNotice');
  const submitBtn = document.getElementById('bookSubmitBtn');

  if (!canRequest) {
    if (bookCard) bookCard.classList.add('disabled');
    if (bookNav) bookNav.style.opacity = '0.45';
    if (notice) notice.style.display = 'block';
    if (submitBtn) submitBtn.disabled = true;
  } else {
    if (bookCard) bookCard.classList.remove('disabled');
    if (bookNav) bookNav.style.opacity = '';
    if (notice) notice.style.display = 'none';
    if (submitBtn) submitBtn.disabled = false;
  }
}

function renderScheduleCard() {
  const sub = document.getElementById('scheduleCardSub');
  if (!sub || !scheduleData) return;

  if (scheduleData.next_schedule) {
    sub.textContent = scheduleData.next_schedule.dose + ' — ' + fmtDate(scheduleData.next_schedule.date);
  } else if (scheduleData.active_request) {
    sub.textContent = scheduleData.active_request.status === 'pending' ? 'Awaiting approval' : 'Dose in progress';
  } else {
    sub.textContent = 'View next dose & progress';
  }
}

function buildProgressHtml(steps) {
  if (!steps || !steps.length) return '';
  return '<div class="progress-track">' + steps.map(step => `
    <div class="progress-step ${step.status}">
      <div class="progress-dot">${step.status === 'done' ? '<i class="bi bi-check"></i>' : (step.status === 'current' ? '•' : '')}</div>
      <div>
        <div class="progress-step-label">${step.label}</div>
        ${step.date ? `<div class="progress-step-date${step.step === 'scheduled' ? ' highlight' : ''}">${step.step === 'scheduled' ? '<i class="bi bi-calendar-event"></i> ' : ''}${fmtDate(String(step.date).split(' ')[0])}</div>` : ''}
        ${step.detail ? `<div class="progress-step-detail">${step.detail}</div>` : ''}
        ${step.step === 'scheduled' && !step.date && step.status === 'current' ? '<div class="progress-step-detail">Admin will set your next dose date soon</div>' : ''}
      </div>
    </div>
  `).join('') + '</div>';
}

function renderScheduleModal() {
  const el = document.getElementById('scheduleModalBody');
  if (!el) return;

  if (!scheduleData || !scheduleData.active_request) {
    el.innerHTML = '<div class="empty"><i class="bi bi-calendar-x"></i><p>No active vaccination schedule.</p><small>Book an appointment to get started.</small></div>';
    return;
  }

  const req = scheduleData.active_request;
  const sched = scheduleData.next_schedule;

  let nextDoseCard = '';
  if (sched) {
    nextDoseCard = `
      <div class="next-dose-card">
        <i class="bi bi-calendar-check"></i>
        <div>
          <div class="nd-label">Next scheduled dose</div>
          <div class="nd-date">${fmtDate(sched.date)}</div>
          <div class="nd-meta">${sched.vaccine} · ${sched.dose}</div>
        </div>
      </div>`;
  }

  const progressHtml = scheduleData.progress && scheduleData.progress.length
    ? buildProgressHtml(scheduleData.progress)
    : '';

  const progressSection = `
    <div class="schedule-section">
      <div class="schedule-section-title"><i class="bi bi-activity"></i> Vaccination Progress</div>
      ${nextDoseCard}
      ${progressHtml}
    </div>`;

  let scheduleHtml = '';
  if (sched) {
    scheduleHtml = `
      <div class="schedule-section">
        <div class="schedule-section-title"><i class="bi bi-receipt"></i> Receipt</div>
        <div class="receipt-box" id="receiptContent">
          <h4><i class="bi bi-receipt"></i> Vaccination Receipt</h4>
          <div class="receipt-row"><span>Patient</span><span>${PATIENT_NAME}</span></div>
          <div class="receipt-row"><span>Vaccine</span><span>${sched.vaccine}</span></div>
          <div class="receipt-row"><span>1st Dose Date</span><span>${fmtDate(sched.first_dose_date)}</span></div>
          <div class="receipt-row"><span>Next Dose Scheduled</span><span>${fmtDate(sched.date)}</span></div>
          <div class="receipt-row"><span>Reference #</span><span>VT-${req.id}-${PID}</span></div>
          <button class="btn-print" onclick="printReceipt()"><i class="bi bi-printer"></i> Print Receipt</button>
        </div>
      </div>`;
  } else if (req.status === 'approved') {
    scheduleHtml = '<div class="schedule-highlight"><div class="sched-label">1st dose recorded</div><div style="font-size:13px;color:var(--muted);margin-top:6px;">Waiting for admin to schedule your next dose.</div></div>';
  } else {
    scheduleHtml = '<div class="schedule-highlight"><div class="sched-label">Request pending approval</div><div style="font-size:13px;color:var(--muted);margin-top:6px;">Your appointment request is being reviewed.</div></div>';
  }

  el.innerHTML = progressSection + scheduleHtml;
}

function printReceipt() {
  const content = document.getElementById('receiptContent');
  if (!content) return;
  const printWin = window.open('', '_blank', 'width=400,height=600');
  if (!printWin) {
    toast('Please allow popups for printing.', 'err');
    return;
  }
  printWin.document.write(`
    <html><head><title>VaxTrack Receipt</title>
    <style>body{font-family:Arial,sans-serif;padding:24px;color:#111}h2{margin:0 0 16px}table{width:100%;border-collapse:collapse}td{padding:8px 0;border-bottom:1px solid #ddd;font-size:13px}td:last-child{text-align:right;font-weight:600}.footer{margin-top:24px;font-size:11px;color:#666;text-align:center}</style>
    </head><body>
    <h2>VaxTrack — Vaccination Receipt</h2>
    ${content.innerHTML.replace(/<button[^>]*>[\s\S]*?<\/button>/gi, '')}
    <div class="footer">Generated on ${new Date().toLocaleDateString()} · VaxTrack Patient Portal</div>
    </body></html>
  `);
  printWin.document.close();
  printWin.focus();
  printWin.print();
}

async function loadAppointmentsFromServer() {
  try {
    const res = await fetch(API_URL + '?action=get_my_requests&_=' + Date.now(), {
      credentials: 'same-origin',
      cache: 'no-store'
    });
    const data = await parseApiResponse(res);
    if (!data.success || !Array.isArray(data.data)) return false;

    appts = data.data.map(mapServerRequest);
    save();
    return true;
  } catch (err) {
    console.log('Load requests error:', err);
    return false;
  }
}

async function syncToAdmin(requests, showFeedback = false) {
  if (!requests || requests.length === 0) return true;

  try {
    const res = await fetch(API_URL + '?action=sync_from_local', {
      method: 'POST',
      credentials: 'same-origin',
      headers: {'Content-Type': 'application/json'},
      body: JSON.stringify({
        patient_id: PID,
        requests: requests
      })
    });
    const data = await parseApiResponse(res);
    if (!data.success) {
      if (showFeedback) toast(data.message || 'Failed to send request to admin.', 'err');
      return false;
    }
    return true;
  } catch (err) {
    if (showFeedback) toast('Could not reach the server. Please try again.', 'err');
    console.log('Sync error:', err);
    return false;
  }
}

/* ── INIT ── */
async function init(){
  try{
    const s = localStorage.getItem('vxt_'+PID);
    appts = s ? JSON.parse(s) : [];
  } catch(e){ appts = []; }

  // Render vaccines for booking
  renderVaccines();

  const loaded = await loadAppointmentsFromServer();
  if (!loaded && appts.length > 0) {
    await syncToAdmin(appts);
  }

  await refreshPatientData(false);
  startAutoRefresh();

  updateDateTime();
  updateStats();
  setInterval(updateDateTime, 30000);
  
  // Additional check for status updates every 30 seconds
  setInterval(() => {
    refreshPatientData(true);
  }, 30000);
}

function updateDateTime(){
  const n = new Date();
  const el = document.getElementById('dateText');
  if(el) el.textContent = n.toLocaleDateString('en-US',{weekday:'short',month:'short',day:'numeric',year:'numeric'});
}

function updateStats(){
  const pending = appts.filter(a => a.status === 'pending').length;
  const upcoming = appts.filter(a => a.status === 'upcoming').length;
  const completed = appts.filter(a => a.status === 'completed' || a.administeredDate).length;
  
  document.getElementById('cntPending').textContent = pending;
  document.getElementById('cntUpcoming').textContent = upcoming;
  document.getElementById('cntCompleted').textContent = completed;
}

function save(){ 
  localStorage.setItem('vxt_'+PID, JSON.stringify(appts)); 
  updateStats(); 
}

/* ── APPOINTMENT ── */
async function requestAppointment(){
  if (!canRequest) {
    toast('You already have an active vaccination request. Check your schedule for progress.', 'err');
    return;
  }

  const v = document.getElementById('selectedVaccine').value;
  const vId = document.getElementById('selectedVaccineId').value;
  const d = document.getElementById('selectedDose').value;
  const dt = document.getElementById('appointDate').value;

  if(!v){toast('Please select a vaccine.','err');return}
  if(!d){toast('Please select a dose.','err');return}
  if(!dt){toast('Please select a preferred date.','err');return}

  // Check if this vaccine is already completed
  const existingVaccines = appts.filter(a => a.vaccine === v && (a.status === 'completed' || a.administeredDate));
  if (existingVaccines.length > 0) {
    if (!confirm(`You have already completed vaccination for ${v}. Do you want to request a booster or additional dose?`)) {
      return;
    }
  }

  const newAppt = {
    vaccine: v,
    dose: d,
    date: dt,
    status: 'pending',
    requestedAt: today()
  };

  try {
    const res = await fetch(API_URL + '?action=submit_request', {
      method: 'POST',
      credentials: 'same-origin',
      headers: {'Content-Type': 'application/json'},
      body: JSON.stringify(newAppt)
    });
    const data = await parseApiResponse(res);

    if (!data.success) {
      toast(data.message || 'Failed to submit request.', 'err');
      return;
    }

    await loadAppointmentsFromServer();
    await loadScheduleFromServer();
    refreshOpenModals();
    toast(v + ' (' + d + ') requested successfully!', 'ok');

    document.querySelectorAll('.book-vaccine-option, .book-dose-option').forEach(el => el.classList.remove('selected'));
    document.getElementById('selectedVaccine').value = '';
    document.getElementById('selectedVaccineId').value = '';
    document.getElementById('selectedDose').value = '';
    document.getElementById('appointDate').value = '';
    closeModal('bookModal');
  } catch (err) {
    toast('Could not reach the server. Please try again.', 'err');
  }
}

function editAppointment(id){
  const a = appts.find(x=>x.id===id);
  if(!a) return;
  editId = id;
  document.getElementById('editVaccine').value = a.vaccine;
  document.getElementById('editDose').value = a.dose;
  document.getElementById('editDate').value = a.date;
  openModal('editModal');
}

async function saveEdit(){
  const v = document.getElementById('editVaccine').value;
  const d = document.getElementById('editDose').value;
  const dt = document.getElementById('editDate').value;
  if(!v||!d||!dt){toast('Fill all fields.','err');return}
  const i = appts.findIndex(x=>x.id===editId);
  if(i!==-1) {
    const updated = {...appts[i], vaccine:v, dose:d, date:dt, editedAt:today()};
    const ok = await syncToAdmin([updated], true);
    if (!ok) return;
    await loadAppointmentsFromServer();
  }
  renderList('pending','pendingList');
  closeModal('editModal');
  toast('Appointment updated.','ok');
}

async function cancelAppointment(id){
  if(!confirm('Cancel this appointment?')) return;
  const cancelled = appts.find(a=>a.id===id);
  if (cancelled) {
    const ok = await syncToAdmin([{...cancelled, status: 'cancelled'}], true);
    if (!ok) return;
    await loadAppointmentsFromServer();
  } else {
    appts = appts.filter(a=>a.id!==id);
    save();
  }
  renderList('pending','pendingList');
  toast('Appointment cancelled.','ok');
}

/* ── RENDER ── */
function renderList(status, containerId){
  const el = document.getElementById(containerId);
  if(!el) return;
  
  let list;
  if (status === 'completed') {
    list = appts.filter(a => a.status === 'completed' || a.administeredDate);
  } else {
    list = appts.filter(a => a.status === status);
  }
  
  if(!list.length){
    el.innerHTML = '<div class="empty"><i class="bi bi-inbox"></i><p>Nothing here yet.</p></div>';
    return;
  }
  
  el.innerHTML = list.map(a => {
    const isCompleted = a.status === 'completed' || a.administeredDate;
    const displayStatus = isCompleted ? 'completed' : a.status;
    
    return `
    <div class="appt-item">
      <div class="appt-name">
        ${escapeHtml(a.vaccine)} — ${escapeHtml(a.dose)}
        ${isCompleted ? ' <span style="color:var(--green);font-size:11px;">✓ Complete</span>' : ''}
      </div>
      <div class="appt-meta"><i class="bi bi-calendar3"></i>${fmtDate(a.date)}</div>
      ${a.administeredDate ? `<div class="appt-meta"><i class="bi bi-check-circle" style="color:var(--green);"></i> Administered: ${fmtDate(a.administeredDate)}</div>` : ''}
      <div class="appt-meta"><i class="bi bi-clock"></i>Requested ${a.requestedAt||'—'}</div>
      ${a.editedAt ? `<div class="appt-meta"><i class="bi bi-pencil"></i>Edited ${a.editedAt}</div>` : ''}
      <div class="appt-actions">
        ${a.status === 'pending' ? `
          <span class="spill sp-pending">Pending</span>
          <button class="btn-sm btn-edit" onclick="editAppointment(${a.id})">Edit</button>
          <button class="btn-sm btn-cancel" onclick="cancelAppointment(${a.id})">Cancel</button>
        ` : isCompleted ? `
          <span class="spill sp-done">Completed</span>
          ${a.administeredDate ? `<span style="font-size:11px;color:var(--muted);">on ${fmtDate(a.administeredDate)}</span>` : ''}
        ` : a.status === 'upcoming' ? `
          <span class="spill sp-upcoming">Confirmed</span>
          ${a.scheduledDate ? `<div class="appt-meta"><i class="bi bi-calendar-plus"></i> <strong>Next dose:</strong> ${fmtDate(a.scheduledDate)}</div>` : ''}
        ` : `
          <span class="spill sp-done">${a.status}</span>
        `}
      </div>
    </div>
  `}).join('');
}

/* ── MODALS ── */
function openModal(id){
  const modal = document.getElementById(id);
  if (!modal) return;
  
  if(id==='bookModal' && !canRequest){
    toast('You already have an active vaccination request. Check your schedule for progress.','err');
    return;
  }
  if(id==='bookModal'){
    // Re-render vaccines in case list changed
    renderVaccines();
  }
  if(id==='scheduleModal'){
    refreshPatientData(false).then(() => {
      renderScheduleModal();
    });
  }
  if(id==='pendingModal') renderList('pending','pendingList');
  if(id==='upcomingModal'){ 
    refreshPatientData(false).then(() => {
      renderList('upcoming','upcomingList');
    });
  }
  if(id==='completedModal') renderList('completed','completedList');
  
  modal.classList.add('open');
  document.body.style.overflow = 'hidden';
}

function closeModal(id){
  const modal = document.getElementById(id);
  if (!modal) return;
  modal.classList.remove('open');
  if(!document.querySelector('.modal-overlay.open'))
    document.body.style.overflow = '';
}

// Close modal when clicking overlay
document.querySelectorAll('.modal-overlay').forEach(ov=>{
  ov.addEventListener('click', function(e){ 
    if(e.target === this) closeModal(this.id); 
  });
});

// Close modal on Escape key
document.addEventListener('keydown', function(e) {
  if (e.key === 'Escape') {
    const open = document.querySelector('.modal-overlay.open');
    if (open) closeModal(open.id);
  }
});

/* ── HELPERS ── */
function fmtDate(s){
  if (!s) return '—';
  try {
    const d = new Date(s);
    if (isNaN(d.getTime())) return s;
    return d.toLocaleDateString('en-US',{month:'short',day:'numeric',year:'numeric'});
  } catch(e) { return s; }
}
function today(){ return new Date().toISOString().split('T')[0]; }

function escapeHtml(text){
  if (!text) return '';
  const div = document.createElement('div');
  div.textContent = text;
  return div.innerHTML;
}

function toast(msg,type){
  // Remove existing toasts
  const existing = document.querySelectorAll('.toast');
  existing.forEach(el => el.remove());
  
  const el = document.createElement('div');
  el.className = 'toast ' + type;
  el.innerHTML = `<i class="bi bi-${type==='ok'?'check-circle-fill':'exclamation-circle-fill'}"></i>${msg}`;
  document.body.appendChild(el);
  setTimeout(()=>{
    el.style.opacity = '0';
    el.style.transition = 'opacity 0.3s';
    setTimeout(()=>el.remove(),400);
  },3200);
}

// ── Initialize ──
init();
</script>

<?php endif; ?>
</body>
</html>
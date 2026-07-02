<?php
require_once '../includes/config.php';
require_once '../includes/functions.php';

// Check authentication
if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    header('Location: index.php');
    exit;
}

$db = Database::getInstance()->getConnection();

// Handle user actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['action'])) {
        switch ($_POST['action']) {
            case 'toggle_status':
                $user_id = $_POST['user_id'] ?? 0;
                $new_status = $_POST['status'] === 'active' ? 'inactive' : 'active';
                $stmt = $db->prepare("UPDATE users SET status = ? WHERE id = ?");
                $stmt->bind_param("si", $new_status, $user_id);
                $stmt->execute();
                break;
                
            case 'delete_user':
                $user_id = $_POST['user_id'] ?? 0;
                $stmt = $db->prepare("DELETE FROM users WHERE id = ? AND role != 'admin'");
                $stmt->bind_param("i", $user_id);
                $stmt->execute();
                break;
                
            case 'reset_password':
                $user_id = $_POST['user_id'] ?? 0;
                $new_password = password_hash('password123', PASSWORD_BCRYPT);
                $stmt = $db->prepare("UPDATE users SET password = ? WHERE id = ?");
                $stmt->bind_param("si", $new_password, $user_id);
                $stmt->execute();
                break;
        }
    }
}

// Get all users with patient details
$users = $db->query("
    SELECT u.*, p.name, p.phone, p.email as patient_email, p.age, p.address 
    FROM users u 
    LEFT JOIN patients p ON u.id = p.user_id 
    WHERE u.role != 'admin' OR u.role IS NULL
    ORDER BY u.created_at DESC
")->fetch_all(MYSQLI_ASSOC);

$stats = [
    'total_patients' => $db->query("SELECT COUNT(*) as count FROM patients")->fetch_assoc()['count'],
    'active_users' => $db->query("SELECT COUNT(*) as count FROM users WHERE status = 'active' AND role != 'admin'")->fetch_assoc()['count'],
    'new_this_month' => $db->query("SELECT COUNT(*) as count FROM users WHERE MONTH(created_at) = MONTH(NOW()) AND role != 'admin'")->fetch_assoc()['count']
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>User Management - VaxTrack Admin</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css" rel="stylesheet">
    <link href="https://cdn.datatables.net/1.13.4/css/dataTables.bootstrap5.min.css" rel="stylesheet">
    <style>
        .stats-card {
            border-radius: 15px;
            transition: transform 0.3s;
        }
        .stats-card:hover {
            transform: translateY(-5px);
        }
    </style>
</head>
<body>
    <nav class="navbar navbar-dark bg-dark">
        <div class="container-fluid">
            <span class="navbar-brand">💉 VaxTrack Admin - User Management</span>
            <div class="d-flex">
                <a href="dashboard.php" class="btn btn-outline-light me-2">Dashboard</a>
                <a href="patients.php" class="btn btn-outline-light me-2">Patients</a>
                <a href="vaccines.php" class="btn btn-outline-light me-2">Vaccines</a>
                <a href="schedule.php" class="btn btn-outline-light me-2">Schedule</a>
                <a href="../index.php" class="btn btn-danger">Logout</a>
            </div>
        </div>
    </nav>
    
    <div class="container-fluid mt-4">
        <div class="d-flex justify-content-between align-items-center mb-4">
            <h2><i class="bi bi-people"></i> User Management</h2>
            <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#addUserModal">
                <i class="bi bi-person-plus"></i> Add New User
            </button>
        </div>
        
        <!-- Statistics -->
        <div class="row mb-4">
            <div class="col-md-4">
                <div class="card stats-card bg-primary text-white">
                    <div class="card-body">
                        <i class="bi bi-people-fill fs-1 float-end"></i>
                        <h5>Total Patients</h5>
                        <h2><?php echo $stats['total_patients']; ?></h2>
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="card stats-card bg-success text-white">
                    <div class="card-body">
                        <i class="bi bi-person-check-fill fs-1 float-end"></i>
                        <h5>Active Users</h5>
                        <h2><?php echo $stats['active_users']; ?></h2>
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="card stats-card bg-info text-white">
                    <div class="card-body">
                        <i class="bi bi-calendar-plus fs-1 float-end"></i>
                        <h5>New This Month</h5>
                        <h2><?php echo $stats['new_this_month']; ?></h2>
                    </div>
                </div>
            </div>
        </div>
        
        <!-- Users Table -->
        <div class="card">
            <div class="card-header bg-primary text-white">
                <i class="bi bi-table"></i> Registered Users
            </div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-striped table-hover" id="usersTable">
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>Username</th>
                                <th>Full Name</th>
                                <th>Phone</th>
                                <th>Email</th>
                                <th>Age</th>
                                <th>Status</th>
                                <th>Registered</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($users as $user): ?>
                            <tr>
                                <td><?php echo $user['id']; ?></td>
                                <td><?php echo htmlspecialchars($user['username']); ?></td>
                                <td><?php echo htmlspecialchars($user['name'] ?? 'N/A'); ?></td>
                                <td><?php echo htmlspecialchars($user['phone'] ?? 'N/A'); ?></td>
                                <td><?php echo htmlspecialchars($user['patient_email'] ?? $user['username']); ?></td>
                                <td><?php echo $user['age'] ?? 'N/A'; ?></td>
                                <td>
                                    <?php if ($user['status'] === 'active'): ?>
                                        <span class="badge bg-success">Active</span>
                                    <?php else: ?>
                                        <span class="badge bg-danger">Inactive</span>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo date('M d, Y', strtotime($user['created_at'])); ?></td>
                                <td>
                                    <button class="btn btn-sm btn-info" onclick="viewUser(<?php echo $user['id']; ?>)">
                                        <i class="bi bi-eye"></i>
                                    </button>
                                    <button class="btn btn-sm btn-warning" onclick="toggleUserStatus(<?php echo $user['id']; ?>, '<?php echo $user['status']; ?>')">
                                        <i class="bi bi-toggle-<?php echo $user['status'] === 'active' ? 'on' : 'off'; ?>"></i>
                                    </button>
                                    <button class="btn btn-sm btn-danger" onclick="deleteUser(<?php echo $user['id']; ?>)">
                                        <i class="bi bi-trash"></i>
                                    </button>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
    
    <!-- Add User Modal -->
    <div class="modal fade" id="addUserModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header bg-primary text-white">
                    <h5 class="modal-title"><i class="bi bi-person-plus"></i> Add New User</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <form method="POST" action="add_user.php">
                    <div class="modal-body">
                        <div class="mb-3">
                            <label>Full Name *</label>
                            <input type="text" name="name" class="form-control" required>
                        </div>
                        <div class="mb-3">
                            <label>Age</label>
                            <input type="number" name="age" class="form-control">
                        </div>
                        <div class="mb-3">
                            <label>Phone *</label>
                            <input type="tel" name="phone" class="form-control" required>
                        </div>
                        <div class="mb-3">
                            <label>Email *</label>
                            <input type="email" name="email" class="form-control" required>
                        </div>
                        <div class="mb-3">
                            <label>Address</label>
                            <textarea name="address" class="form-control" rows="2"></textarea>
                        </div>
                        <div class="mb-3">
                            <label>Password</label>
                            <input type="text" name="password" class="form-control" value="password123" readonly>
                            <small class="text-muted">Default password: password123</small>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">Add User</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    
    <!-- View User Modal -->
    <div class="modal fade" id="viewUserModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header bg-info text-white">
                    <h5 class="modal-title"><i class="bi bi-person-badge"></i> User Details</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body" id="userDetails">
                    Loading...
                </div>
            </div>
        </div>
    </div>
    
    <script src="https://code.jquery.com/jquery-3.7.0.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.4/js/jquery.dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.4/js/dataTables.bootstrap5.min.js"></script>
    <script>
        $(document).ready(function() {
            $('#usersTable').DataTable({
                pageLength: 25,
                order: [[0, 'desc']],
                language: {
                    search: "<i class='bi bi-search'></i> Search:",
                    lengthMenu: "Show _MENU_ entries"
                }
            });
        });
        
        function viewUser(userId) {
            $.get(`../api/api.php?action=get_user&id=${userId}`, function(data) {
                if (data.success) {
                    const user = data.user;
                    const patient = data.patient || {};
                    $('#userDetails').html(`
                        <div class="text-center mb-3">
                            <i class="bi bi-person-circle fs-1 text-primary"></i>
                        </div>
                        <table class="table table-bordered">
                            <tr><th>Username:</th><td>${escapeHtml(user.username)}</td></tr>
                            <tr><th>Full Name:</th><td>${escapeHtml(patient.name || 'N/A')}</td></tr>
                            <tr><th>Age:</th><td>${patient.age || 'N/A'}</td></tr>
                            <tr><th>Phone:</th><td>${escapeHtml(patient.phone || 'N/A')}</td></tr>
                            <tr><th>Email:</th><td>${escapeHtml(patient.email || user.username)}</td></tr>
                            <tr><th>Address:</th><td>${escapeHtml(patient.address || 'N/A')}</td></tr>
                            <tr><th>Status:</th><td><span class="badge bg-${user.status === 'active' ? 'success' : 'danger'}">${user.status}</span></td></tr>
                            <tr><th>Registered:</th><td>${new Date(user.created_at).toLocaleString()}</td></tr>
                        </table>
                    `);
                    new bootstrap.Modal(document.getElementById('viewUserModal')).show();
                }
            });
        }
        
        function toggleUserStatus(userId, currentStatus) {
            const newStatus = currentStatus === 'active' ? 'inactive' : 'active';
            if (confirm(`Are you sure you want to ${newStatus} this user?`)) {
                $.post(window.location.href, {
                    action: 'toggle_status',
                    user_id: userId,
                    status: currentStatus
                }, function() {
                    location.reload();
                });
            }
        }
        
        function deleteUser(userId) {
            if (confirm('WARNING: This will permanently delete the user and all their records. Continue?')) {
                $.post(window.location.href, {
                    action: 'delete_user',
                    user_id: userId
                }, function() {
                    location.reload();
                });
            }
        }
        
        function escapeHtml(text) {
            if (!text) return '';
            const div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML;
        }
    </script>
</body>
</html>
// Global AJAX functions for admin panel
$(document).ready(function() {
    if ($.fn.DataTable) {
        $('#patientsTable, #vaccinesTable, #scheduleTable').DataTable();
    }
});

function openAddModal() {
    $('#patient_id').val('');
    $('#patientForm')[0].reset();
}

function editPatient(id) {
    $.get(`../api/api.php?action=get_patient&id=${id}`, function(data) {
        if (data.success) {
            $('#patient_id').val(data.patient.id);
            $('#name').val(data.patient.name);
            $('#age').val(data.patient.age);
            $('#phone').val(data.patient.phone);
            $('#email').val(data.patient.email);
            $('#address').val(data.patient.address);
            $('#patientModal').modal('show');
        }
    });
}

function savePatient() {
    const data = {
        id: $('#patient_id').val(),
        name: $('#name').val(),
        age: $('#age').val(),
        phone: $('#phone').val(),
        email: $('#email').val(),
        address: $('#address').val()
    };
    
    $.post('../api/api.php?action=save_patient', data, function(response) {
        if (response.success) {
            showToast('Patient saved successfully!', 'success');
            setTimeout(() => location.reload(), 1000);
        } else {
            showToast('Error saving patient', 'danger');
        }
    });
}

function deletePatient(id) {
    if (confirm('Are you sure you want to delete this patient?')) {
        $.post('../api/api.php?action=delete_patient', {id: id}, function(response) {
            if (response.success) {
                showToast('Patient deleted', 'success');
                location.reload();
            } else {
                showToast('Error deleting patient', 'danger');
            }
        });
    }
}

function showToast(message, type = 'success') {
    const toastHtml = `
        <div class="toast align-items-center text-bg-${type} border-0" role="alert">
            <div class="d-flex">
                <div class="toast-body">${message}</div>
                <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast"></button>
            </div>
        </div>
    `;
    $('.toast-container').append(toastHtml);
    const toastEl = $('.toast').last();
    const bsToast = new bootstrap.Toast(toastEl[0], {autohide: true, delay: 3000});
    bsToast.show();
}
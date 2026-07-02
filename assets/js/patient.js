$('#checkStatusForm').on('submit', function(e) {
    e.preventDefault();
    const search = $('#searchInput').val();
    
    $.get(`../api/api.php?action=patient_status&search=${encodeURIComponent(search)}`, function(data) {
        if (data.success && data.patient) {
            let html = `
                <div class="alert alert-success">
                    <h4>Patient: ${data.patient.name}</h4>
                    <p>Age: ${data.patient.age} | Phone: ${data.patient.phone}</p>
                    <h5>Vaccination Status:</h5>
                    <ul class="list-group">
            `;
            
            if (data.vaccines && data.vaccines.length > 0) {
                data.vaccines.forEach(v => {
                    html += `<li class="list-group-item">${v.vaccine_name} - Dose ${v.dose_number}: ${v.status} (Next dose: ${v.next_dose_date || 'N/A'})</li>`;
                });
            } else {
                html += `<li class="list-group-item">No vaccination records found</li>`;
            }
            
            html += `</ul></div>`;
            $('#result').html(html);
        } else {
            $('#result').html('<div class="alert alert-danger">No patient found with that phone/email</div>');
        }
    });
});
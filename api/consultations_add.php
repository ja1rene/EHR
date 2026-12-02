
<?php
require_once __DIR__ . "/../includes/auth.php";

require_role('doctor');

header('Content-Type: application/json');

function respond(array $data): void
{
    echo json_encode($data);
    exit();
}

// Validate request method
if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    respond([
        "success" => false,
        "message" => "Invalid request method."
    ]);
}

// Validate CSRF token
if (!validate_csrf_token($_POST['csrf_token'] ?? null)) {
    http_response_code(419);
    respond([
        "success" => false,
        "message" => "Your session has expired. Please try again.",
        "csrf_token" => current_csrf_token()
    ]);
}

// Collect and sanitize form inputs
$appointment_id = (int)($_POST['appointment_id'] ?? 0);

$chief_complaint = clean_input($_POST['chief_complaint'] ?? '');
$symptoms        = clean_input($_POST['symptoms'] ?? '');
$physical_exam   = clean_input($_POST['physical_exam'] ?? '');
$diagnosis       = clean_input($_POST['diagnosis'] ?? '');
$treatment_plan  = clean_input($_POST['treatment_plan'] ?? '');
$doctor_notes    = clean_input($_POST['doctor_notes'] ?? '');

// Diagnosis code and name
$diagnosis_code = strtoupper(trim((string)($_POST['diagnosis_code'] ?? '')));
$diagnosis_name = mb_substr(
    trim(strip_tags((string)($_POST['diagnosis_name'] ?? ''))),
    0,
    255
);

// Validate diagnosis code format
if (
    $diagnosis_code !== '' &&
    !preg_match('/^[A-Z][0-9]{2}(\.[A-Z0-9]{1,4})?$/', $diagnosis_code)
) {
    respond([
        "success" => false,
        "message" => "Invalid diagnosis code.",
        "csrf_token" => current_csrf_token()
    ]);
}

// Diagnosis name and code must be provided together
if ($diagnosis_code === '') {
    $diagnosis_code = null;
    $diagnosis_name = null;
}

// Validate required fields
if ($appointment_id <= 0) {
    respond([
        "success" => false,
        "message" => "Invalid appointment.",
        "csrf_token" => current_csrf_token()
    ]);
}

if ($chief_complaint === '') {
    respond([
        "success" => false,
        "message" => "Chief complaint is required.",
        "csrf_token" => current_csrf_token()
    ]);
}

// Fetch appointment details
$stmt = $conn->prepare(
    "SELECT patient_id, doctor_id, status
     FROM appointments
     WHERE appointment_id = ?"
);

$stmt->bind_param("i", $appointment_id);
$stmt->execute();

$result = $stmt->get_result();

if ($result->num_rows !== 1) {
    $stmt->close();

    http_response_code(404);

    respond([
        "success" => false,
        "message" => "Appointment not found.",
        "csrf_token" => current_csrf_token()
    ]);
}

$appointment = $result->fetch_assoc();
$stmt->close();

// Ensure appointment belongs to the logged-in doctor
if ((int)$appointment['doctor_id'] !== (int)$_SESSION['user_id']) {
    http_response_code(403);

    respond([
        "success" => false,
        "message" => "You can only start a consultation for your own appointments.",
        "csrf_token" => current_csrf_token()
    ]);
}

// Ensure appointment is still scheduled
if ($appointment['status'] !== 'scheduled') {
    respond([
        "success" => false,
        "message" => "This appointment is no longer scheduled.",
        "csrf_token" => current_csrf_token()
    ]);
}

// Begin database transaction
$conn->begin_transaction();

try {

    // Insert consultation record
    $insert = $conn->prepare(
        "INSERT INTO consultations
            (
                appointment_id,
                patient_id,
                doctor_id,
                chief_complaint,
                symptoms,
                physical_exam,
                diagnosis,
                diagnosis_code,
                diagnosis_name,
                treatment_plan,
                doctor_notes
            )
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );

    $insert->bind_param(
        "iiissssssss",
        $appointment_id,
        $appointment['patient_id'],
        $_SESSION['user_id'],
        $chief_complaint,
        $symptoms,
        $physical_exam,
        $diagnosis,
        $diagnosis_code,
        $diagnosis_name,
        $treatment_plan,
        $doctor_notes
    );

    $insert->execute();

    $newId = $conn->insert_id;

    $insert->close();

    // Update appointment status
    $updateAppt = $conn->prepare(
        "UPDATE appointments
         SET status = 'completed'
         WHERE appointment_id = ?"
    );

    $updateAppt->bind_param("i", $appointment_id);
    $updateAppt->execute();
    $updateAppt->close();

    // Commit transaction
    $conn->commit();

} catch (Throwable $e) {

    // Roll back if anything fails
    $conn->rollback();

    error_log("Consultation creation failed: " . $e->getMessage());

    respond([
        "success" => false,
        "message" => "Could not save the consultation. Please try again.",
        "csrf_token" => current_csrf_token()
    ]);
}

// Record audit log
log_action(
    'consultation_created',
    'Consultations',
    (string)$newId,
    "Consultation for appointment #$appointment_id"
);

// Return success response
respond([
    "success" => true,
    "consultation_id" => $newId,
    "csrf_token" => current_csrf_token()
]);

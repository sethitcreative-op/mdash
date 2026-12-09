<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
ini_set('display_errors', 0);
error_reporting(0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';

require_role(['ADMIN', 'ACCOUNTING', 'EMPLOYEE']);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf_token();
}
include(MDASH_BACKEND_ROOT . '/database/connect.php');


// Check if the request method is POST
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    // Retrieve box id from POST data
    $CRInsId = $_POST['CSRIns_id'];

    // --- ⬇️ FIX: PREPARED STATEMENT TO PREVENT SQL INJECTION ⬇️ ---
    
    // 1. Prepare the query with a placeholder (?)
    $fetchSpecialInsQuery = "SELECT csr_comment FROM customer WHERE customer_id = ?";
    $stmt = mysqli_prepare($conn, $fetchSpecialInsQuery);

    // 2. Bind the variable (i = integer)
    mysqli_stmt_bind_param($stmt, "i", $CRInsId);

    // 3. Execute the statement
    mysqli_stmt_execute($stmt);
    $fetchSpecialInsResult = mysqli_stmt_get_result($stmt);

    // --- ⬆️ END OF SQL INJECTION FIX ⬆️ ---

    if ($fetchSpecialInsResult) {
        if (mysqli_num_rows($fetchSpecialInsResult) > 0) {
            $row = mysqli_fetch_assoc($fetchSpecialInsResult);
            $specialIns = $row['csr_comment'];

            // Check if special_ins is null or empty
            if ($specialIns === null || $specialIns === '') {
                echo 'No special instructions found for this pharmacy.';
            } else {
                // This part was already good! It prevents XSS.
                $specialIns = htmlspecialchars(stripslashes($specialIns), ENT_QUOTES, 'UTF-8');
                echo $specialIns;
            }
        } else {
            echo 'No special instructions found for this pharmacy.';
        }
    } else {
        echo 'Error fetching special instructions from database.';
    }

    // Close the statement
    mysqli_stmt_close($stmt);
    // Close database connection
    mysqli_close($conn);
    
} else {
    echo 'Invalid request method.';
}
?>
<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
error_reporting(E_ALL);
ini_set('display_errors', 1);

$_FILES['payment_pdf'] = [
    'tmp_name' => 'last_pdf_text.txt',
    'name' => 'test.pdf',
    'type' => 'application/pdf',
    'error' => 0,
    'size' => filesize('last_pdf_text.txt')
];
$_POST['customer_id'] = 1;
$_SESSION['username'] = 'test';
$_SESSION['user_type'] = 'ADMIN';

ob_start();
include 'import_payment_pdf.php';
$output = ob_get_clean();
echo $output;
?>

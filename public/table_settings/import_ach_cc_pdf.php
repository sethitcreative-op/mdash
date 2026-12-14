<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
ini_set('display_errors', 0);
error_reporting(0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/UploadGuard.php';

require_role(['ACCOUNTING', 'ADMIN']);
header("Content-Type: application/json");

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit(json_encode(["success" => false, "message" => "Invalid request method."]));
}
verify_csrf_token();

require_once MDASH_VENDOR_AUTOLOAD;
include(MDASH_BACKEND_ROOT . '/database/connect.php');
\Mdash\Services\PaymentService::requirePaymentGateUnlocked($conn);
require_once MDASH_BACKEND_ROOT . '/access/SecurityCrypto.php';
require_once MDASH_BACKEND_ROOT . '/access/TextNormalizer.php';

try {
    $customer_id = $_POST["customer_id"] ?? null;
    if (!$customer_id || !isset($_FILES["payment_pdf"])) {
        throw new Exception("Missing required data.");
    }
    $pdfCheck = mdash_validate_pdf_upload($_FILES["payment_pdf"], 20 * 1024 * 1024);
    if (!$pdfCheck['ok']) {
        throw new Exception($pdfCheck['error']);
    }

    $parser = new \Smalot\PdfParser\Parser();
    $pdf = $parser->parseFile($_FILES["payment_pdf"]["tmp_name"]);
    $text = $pdf->getText();
    $text = str_replace("_", "", $text); // Remove underscores used for lines

    $data = [
        "customer_name" => "",
        "shipping_address" => "",
        "city" => "",
        "state_zip" => "",
        "phone" => "",
        "fax" => "",
        "email" => "",
        "credit_cards" => [],
        "ach_accounts" => []
    ];

    if (preg_match("/Pharmacy Name:\s*(.*?)\s+Customer No/i", $text, $m)) $data["customer_name"] = normalize_upper($m[1]);
    if (preg_match("/Shipping Address:\s*(.*?)\s+City:/i", $text, $m)) $data["shipping_address"] = normalize_upper($m[1]);
    elseif (preg_match("/Shipping Address:\s*([^\n]+)/i", $text, $m)) $data["shipping_address"] = normalize_upper($m[1]);
    
    // We can extract City, State, Zip from the first occurrence
    if (preg_match("/City:\s*(.*?)\s+State:/i", $text, $m)) $data["city"] = normalize_upper($m[1]);
    if (preg_match("/State:\s*(.*?)\s+Zip:/i", $text, $m)) $data["state_zip"] = normalize_upper($m[1]);
    
    if (preg_match("/Phone:\s*(.*?)\s+Fax:/i", $text, $m)) $data["phone"] = trim($m[1]);
    if (preg_match("/Fax:\s*(.*?)\s+Contact/i", $text, $m)) $data["fax"] = trim($m[1]);
    if (preg_match("/Email:\s*([^\n]+)/i", $text, $m)) $data["email"] = normalize_email($m[1]);

    // Credit Card
    $cc = [];
    if (preg_match("/Number:\s*([0-9\s]{13,19})/i", $text, $m)) $cc["cc_num"] = trim(preg_replace("/\s+/", "", $m[1]));
    if (preg_match("/Exp(?:\.|iration)?\s*Date:\s*([0-9]{2}\/[0-9]{2,4})/i", $text, $m)) $cc["exp_date"] = trim($m[1]);
    if (preg_match("/CVV:\s*([0-9]{3,4})/i", $text, $m)) $cc["cvv"] = trim($m[1]);
    if (preg_match("/Name as it appears on the Card:\s*([^\n]+)/i", $text, $m)) $cc["card_name"] = normalize_upper($m[1]);
    if (preg_match("/Billing Address:\s*([^\n]+)/i", $text, $m)) $cc["cc_billing_address"] = normalize_upper($m[1]);
    
    if (!empty($cc["cc_num"])) {
        $cc["cc_date"] = date("Y-m-d"); // fallback
        $data["credit_cards"][] = $cc;
    }

    // ACH
    $ach = [];
    if (preg_match("/Name on the Account:\s*([^\n]+)/i", $text, $m)) $ach["name_on_bank"] = normalize_upper($m[1]);
    if (preg_match("/Bank Name:\s*(.*?)\s+Account No/i", $text, $m)) $ach["bank_name"] = normalize_upper($m[1]);
    if (preg_match("/Account No\.\s*([0-9]{5,17})/i", $text, $m)) $ach["acc_num"] = trim($m[1]);
    if (preg_match("/Routing No\.\s*([0-9]{9})/i", $text, $m)) $ach["routing"] = trim($m[1]);
    if (preg_match("/Bank Address:\s*([^\n]+)/i", $text, $m)) $ach["bank_billing_address"] = normalize_upper($m[1]);

    if (!empty($ach["acc_num"]) || !empty($ach["routing"])) {
        $ach["ach_date"] = date("Y-m-d");
        $data["ach_accounts"][] = $ach;
    }

    echo json_encode([
        "success" => true,
        "message" => "ACH/CC Authorization PDF parsed successfully",
        "data" => $data
    ]);

} catch (Exception $e) {
    echo json_encode(["success" => false, "message" => $e->getMessage()]);
}
?>

<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
ini_set('display_errors', 0);
error_reporting(0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/UploadGuard.php';

require_role(['ACCOUNTING', 'ADMIN']);
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit(json_encode(['success' => false, 'message' => 'Invalid request method.']));
}
verify_csrf_token();

// 1. Dependencies & Security
require_once MDASH_VENDOR_AUTOLOAD; // Path to Smalot PDFParser
include(MDASH_BACKEND_ROOT . '/database/connect.php');
\Mdash\Services\PaymentService::requirePaymentGateUnlocked($conn);
require_once MDASH_BACKEND_ROOT . '/access/SecurityCrypto.php';
require_once MDASH_BACKEND_ROOT . '/access/TextNormalizer.php';

try {
    $customer_id = $_POST['customer_id'] ?? null;
    if (!$customer_id || !isset($_FILES['payment_pdf'])) {
        throw new Exception("Missing required data.");
    }
    $pdfCheck = mdash_validate_pdf_upload($_FILES['payment_pdf'], 20 * 1024 * 1024);
    if (!$pdfCheck['ok']) {
        throw new Exception($pdfCheck['error']);
    }

    // 2. Parse PDF
    $parser = new \Smalot\PdfParser\Parser();
    $pdf = $parser->parseFile($_FILES['payment_pdf']['tmp_name']);
    $text = $pdf->getText();

    // 3. Extract Data using Regex (Tailored to your image format)
    // Note: These patterns assume the PDF is digital text, not a scanned image.
    $data = [
        'customer_name' => '',
        'shipping_address' => '',
        'city' => '',
        'state_zip' => '',
        'phone' => '',
        'fax' => '',
        'email' => '',
        'cc_num'      => '',
        'exp_date'    => null,
        'cvv'         => '',
        'card_name'   => '',
        'cc_billing_address' => '',
        'routing'     => '',
        'acc_num'     => '',
        'bank_name'   => '',
        'name_on_bank' => '',
        'bank_billing_address' => '',
        'mop'         => 'CREDIT CARD' // Default
    ];

    // Customer details extraction
    if (preg_match('/Customer Name:\s*(.+)/i', $text, $m)) $data['customer_name'] = trim($m[1]);
    if (preg_match('/Shipping Address:\s*(.*?)\s+City:/i', $text, $m)) $data['shipping_address'] = trim($m[1]);
    if (preg_match('/City:\s*(.*?)\s*State \/ Zip:/i', $text, $m)) $data['city'] = trim($m[1]);
    if (preg_match('/State \/ Zip:\s*(.+)/i', $text, $m)) $data['state_zip'] = trim($m[1]);
    if (preg_match('/Phone Number:\s*(.*?)\s+Fax Number:/i', $text, $m)) $data['phone'] = trim($m[1]);
    if (preg_match('/Fax Number:\s*(.*?)\s+Email:/i', $text, $m)) $data['fax'] = trim($m[1]);
    if (preg_match('/Email:\s*(.+)/i', $text, $m)) $data['email'] = trim($m[1]);

    // Enhanced Regex extractions based on the provided PDF form patterns
    // Primary labeled extraction
    if (preg_match('/(?:Number|CC Number)\s*[:\.\-\s]*([0-9\s]{13,19})/i', $text, $matches)) $data['cc_num'] = trim(preg_replace('/\s+/', '', $matches[1]));
    if (preg_match('/(?:Exp\. Date|Exp\.)\s*[:\.\-\s]*([0-9]{2}\/[0-9]{2,4})/i', $text, $matches)) $data['exp_date'] = trim($matches[1]);
    if (preg_match('/CVV\s*[:\.\-\s]*([0-9]{3,4})/i', $text, $matches)) $data['cvv'] = trim($matches[1]);
    if (preg_match('/(?:Routing No\.|ROUTING #)\s*[:\.\-\s]*([0-9]{9})/i', $text, $matches)) $data['routing'] = trim($matches[1]);


    // Enhanced Regex extractions based on the provided PDF form patterns
    // Primary labeled extraction
    if (preg_match('/(?:Number|CC Number)\s*[:\.\-\s]*([0-9\s]{13,19})/i', $text, $matches)) $data['cc_num'] = trim(preg_replace('/\s+/', '', $matches[1]));
    if (preg_match('/(?:Exp\. Date|Exp\.)\s*[:\.\-\s]*([0-9]{2}\/[0-9]{2,4})/i', $text, $matches)) $data['exp_date'] = trim($matches[1]);
    if (preg_match('/CVV\s*[:\.\-\s]*([0-9]{3,4})/i', $text, $matches)) $data['cvv'] = trim($matches[1]);
    if (preg_match('/(?:Routing No\.|ROUTING #)\s*[:\.\-\s]*([0-9]{9})/i', $text, $matches)) $data['routing'] = trim($matches[1]);
    if (preg_match('/(?:Account No\.|ACCOUNT #)\s*[:\.\-\s]*([0-9]{5,17})/i', $text, $matches)) $data['acc_num'] = trim(preg_replace('/\s+/', '', $matches[1]));
    if (preg_match('/(?:Bank Name|BANK NAME)\s*[:\.\-\s]*([A-Za-z\s]+)(?:Account|NAME ON)/i', $text, $matches)) $data['bank_name'] = trim($matches[1]);
    elseif (preg_match('/(?:Bank Name|BANK NAME)\s*[:\.\-\s]*([^\n]+)/i', $text, $matches)) $data['bank_name'] = trim($matches[1]);
    if (preg_match('/(?:Name on the Card|Name as it appears on the Card)\s*[:\.\-\s]*([A-Za-z\s]+)(?:Billing|State)/i', $text, $matches)) $data['card_name'] = trim($matches[1]);
    elseif (preg_match('/(?:Name on the Card|Name as it appears on the Card)\s*[:\.\-\s]*([^\n]+)/i', $text, $matches)) $data['card_name'] = trim($matches[1]);

    // --- Tabular Extraction ---
    $data['credit_cards'] = [];
    $data['ach_accounts'] = [];
    
    // 1. Credit Cards: Match by Expiration Date
    if (preg_match_all('/(?:^|\s)((?:0[1-9]|1[0-2])[\/\-](?:20[2-9]\d))/', $text, $exp_matches, PREG_OFFSET_CAPTURE)) {
        $cc_count = count($exp_matches[1]);
        preg_match_all('/\b(\d{12,19})\b/', $text, $cc_num_matches);
        preg_match_all('/\b(\d{1,2}[\/\-]\d{1,2}[\/\-]\d{2,4})\b/', $text, $date_matches, PREG_OFFSET_CAPTURE);
        
        for ($i = 0; $i < $cc_count; $i++) {
            $exp_val = $exp_matches[1][$i][0];
            $exp_offset = $exp_matches[1][$i][1];
            
            $cc = [
                'exp_date' => $exp_val,
                'cc_num' => $cc_num_matches[1][$i] ?? '',
                'cc_date' => $date_matches[1][$i][0] ?? '',
                'cvv' => '',
                'card_name' => '',
                'cc_billing_address' => ''
            ];
            
            // Find the next date to bound our search
            $next_date_offset = strlen($text);
            if (isset($date_matches[1][$i+1])) {
                $next_date_offset = $date_matches[1][$i+1][1];
            }
            
            // Limit search area to either 80 chars or the next date, whichever is smaller
            $max_len = min(80, $next_date_offset - ($exp_offset + strlen($exp_val)));
            if ($max_len < 0) $max_len = 80;
            
            $search_area = substr($text, $exp_offset + strlen($exp_val), $max_len);
            
            if (preg_match('/^[^\d]*(\d{3,4})/', $search_area, $cvv_match)) {
                $cc['cvv'] = $cvv_match[1];
                // Remove CVV from search area to find name and address
                $search_area = preg_replace('/' . preg_quote($cc['cvv'], '/') . '/', ' ', $search_area, 1);
            }
            
            // Split by tabs, newlines, or multiple spaces
            $parts = preg_split('/[\t\n]+|\s{2,}/', trim($search_area));
            $parts = array_values(array_filter(array_map('trim', $parts)));
            
            if (count($parts) >= 2) {
                $cc['card_name'] = $parts[0];
                $cc['cc_billing_address'] = $parts[1];
            } elseif (count($parts) == 1) {
                $cc['card_name'] = $parts[0];
            }
            
            $data['credit_cards'][] = $cc;
        }
    }

    // 2. ACH Pattern: Date Routing Account
    if (preg_match_all('/\b(\d{1,2}[\/\-]\d{1,2}[\/\-]\d{2,4})\s+(\d{9,12})\s+(\d{5,17})\b/', $text, $ach_matches, PREG_OFFSET_CAPTURE)) {
        $ach_count = count($ach_matches[0]);
        for ($i = 0; $i < $ach_count; $i++) {
            $match_str = $ach_matches[0][$i][0];
            $offset = $ach_matches[0][$i][1];
            
            $ach = [
                'ach_date' => trim($ach_matches[1][$i][0]),
                'routing'  => trim($ach_matches[2][$i][0]),
                'acc_num'  => trim($ach_matches[3][$i][0]),
                'bank_name'=> '',
                'name_on_bank' => '',
                'bank_billing_address' => ''
            ];
            
            $next_offset = strlen($text);
            if (isset($ach_matches[0][$i+1])) {
                $next_offset = $ach_matches[0][$i+1][1];
            }
            
            $search_area = substr($text, $offset + strlen($match_str), $next_offset - ($offset + strlen($match_str)));
            
            $parts = preg_split('/[\t\n]+|\s{2,}/', trim($search_area));
            $parts = array_values(array_filter(array_map('trim', $parts)));
            
            if (count($parts) >= 3) {
                $ach['bank_name'] = $parts[0];
                $ach['name_on_bank'] = $parts[1];
                $ach['bank_billing_address'] = $parts[2];
            } elseif (count($parts) == 2) {
                $ach['bank_name'] = $parts[0];
                // The name and address are likely merged with a single space.
                $sub = explode(' ', $parts[1], 2);
                if (count($sub) == 2) {
                    $ach['name_on_bank'] = $sub[0];
                    $ach['bank_billing_address'] = $sub[1];
                } else {
                    $ach['name_on_bank'] = $parts[1];
                }
            } elseif (count($parts) == 1) {
                $ach['bank_name'] = $parts[0];
            }
            
            $data['ach_accounts'][] = $ach;
        }
    }
    
    // 3. Fallback logic for single form extraction (if table not matched)
    if (empty($data['credit_cards']) && empty($data['ach_accounts'])) {
        if (empty($data['cc_num'])) {
            if (preg_match_all('/\b(\d{12,19})\b/', $text, $cc_fallback_matches)) {
                foreach ($cc_fallback_matches[1] as $match) {
                    if ($match !== $data['routing'] && $match !== $data['acc_num']) {
                        $data['cc_num'] = $match;
                        break;
                    }
                }
            }
        }
        if (empty($data['exp_date'])) {
            if (preg_match('/\b((?:0[1-9]|1[0-2])\/(?:20[2-9]\d))\b/', $text, $exp_matches)) {
                $data['exp_date'] = $exp_matches[1];
            }
        }
        if (empty($data['cvv']) && !empty($data['exp_date'])) {
            $exp_quote = preg_quote($data['exp_date'], '/');
            if (preg_match('/' . $exp_quote . '[^\d]*(\d{3,4})/', $text, $cvv_match)) {
                $data['cvv'] = $cvv_match[1];
            }
        }
        
        if (!empty($data['cc_num'])) {
            $data['credit_cards'][] = [
                'cc_date' => $data['cc_date'] ?? '',
                'cc_num' => $data['cc_num'],
                'exp_date' => $data['exp_date'],
                'cvv' => $data['cvv'],
                'card_name' => $data['card_name'],
                'cc_billing_address' => $data['cc_billing_address']
            ];
        }
        
        if (!empty($data['acc_num'])) {
            $data['ach_accounts'][] = [
                'ach_date' => $data['ach_date'] ?? '',
                'routing' => $data['routing'],
                'acc_num' => $data['acc_num'],
                'bank_name' => $data['bank_name'],
                'name_on_bank' => $data['name_on_bank'],
                'bank_billing_address' => $data['bank_billing_address']
            ];
        }
    }

    if (empty($data['credit_cards']) && empty($data['ach_accounts'])) {
        throw new Exception("Could not find Credit Card or Account Number in the PDF.");
    }
    
    // Format expiration for input type="month" (YYYY-MM)
    $formatMonth = function($ds) {
        if (empty($ds)) return '';
        $parts = explode('/', $ds);
        if (count($parts) == 2) {
            $year = strlen(trim($parts[1])) == 2 ? '20' . trim($parts[1]) : trim($parts[1]);
            $month = str_pad(trim($parts[0]), 2, '0', STR_PAD_LEFT);
            return $year . '-' . $month;
        }
        return '';
    };

    // Format dates for input type="date" (YYYY-MM-DD)
    $formatDate = function($ds) {
        if (empty($ds)) return '';
        $p = preg_split('/[\/\-]/', $ds);
        if (count($p) === 3) {
            $m = str_pad($p[0], 2, '0', STR_PAD_LEFT);
            $d = str_pad($p[1], 2, '0', STR_PAD_LEFT);
            $y = $p[2];
            if (strlen($y) === 2) $y = '20' . $y;
            return "$y-$m-$d";
        }
        return $ds;
    };

    $data['customer_name'] = normalize_upper($data['customer_name']);
    $data['shipping_address'] = normalize_upper($data['shipping_address']);
    $data['city'] = normalize_upper($data['city']);
    $data['state_zip'] = normalize_upper($data['state_zip']);
    $data['email'] = normalize_email($data['email']);
    $data['card_name'] = normalize_upper($data['card_name']);
    $data['cc_billing_address'] = normalize_upper($data['cc_billing_address']);
    $data['bank_name'] = normalize_upper($data['bank_name']);
    $data['name_on_bank'] = normalize_upper($data['name_on_bank']);
    $data['bank_billing_address'] = normalize_upper($data['bank_billing_address']);
    $data['mop'] = normalize_upper($data['mop']);

    // PCI-DSS: Strip any extracted CVV before returning preview data
    $data['cvv'] = '';
    foreach ($data['credit_cards'] as &$cc) {
        $cc['cvv'] = '';
        $cc['exp_date'] = $formatMonth($cc['exp_date']);
        $cc['cc_date'] = $formatDate($cc['cc_date']);
        $cc['card_name'] = normalize_upper($cc['card_name'] ?? '');
        $cc['cc_billing_address'] = normalize_upper($cc['cc_billing_address'] ?? '');
    }
    unset($cc);

    foreach ($data['ach_accounts'] as &$ach) {
        $ach['ach_date'] = $formatDate($ach['ach_date']);
        $ach['bank_name'] = normalize_upper($ach['bank_name'] ?? '');
        $ach['name_on_bank'] = normalize_upper($ach['name_on_bank'] ?? '');
        $ach['bank_billing_address'] = normalize_upper($ach['bank_billing_address'] ?? '');
    }
    unset($ach);

    echo json_encode(['success' => true, 'data' => $data]);

} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
$text = file_get_contents('last_pdf_text.txt');
    $data = [
        'customer_name' => '', 'shipping_address' => '', 'city' => '', 'state_zip' => '',
        'phone' => '', 'fax' => '', 'email' => '', 'cc_num'      => '', 'exp_date'    => null,
        'cvv'         => '', 'card_name'   => '', 'cc_billing_address' => '', 'routing'     => '',
        'acc_num'     => '', 'bank_name'   => '', 'name_on_bank' => '', 'bank_billing_address' => '',
        'mop'         => 'CREDIT CARD'
    ];
    $data['credit_cards'] = [];
    $data['ach_accounts'] = [];
    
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
            
            $next_date_offset = strlen($text);
            if (isset($date_matches[1][$i+1])) {
                $next_date_offset = $date_matches[1][$i+1][1];
            }
            
            $max_len = min(80, $next_date_offset - ($exp_offset + strlen($exp_val)));
            if ($max_len < 0) $max_len = 80;
            
            $search_area = substr($text, $exp_offset + strlen($exp_val), $max_len);
            
            if (preg_match('/^[^\d]*(\d{3,4})/', $search_area, $cvv_match)) {
                $cc['cvv'] = $cvv_match[1];
                $search_area = preg_replace('/' . preg_quote($cc['cvv'], '/') . '/', ' ', $search_area, 1);
            }
            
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
echo json_encode($data, JSON_PRETTY_PRINT);
?>

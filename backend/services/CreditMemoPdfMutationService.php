<?php

namespace Mdash\Services;

use DateTime;
use Mdash\Database\Connection;
use mysqli;
use Smalot\PdfParser\Parser;

require_once MDASH_BACKEND_ROOT . '/access/UploadGuard.php';

/**
 * Legacy Credit Memo PDF Upload, Metadata Update, Incident Report Upload, and Safe Delete Service
 */
class CreditMemoPdfMutationService
{
    public static function uploadCreditMemoPdf(mysqli $conn, array $input, ?array $pdfFile): array
    {
        if (!class_exists(Parser::class)) {
            throw new \RuntimeException('PDF parser dependency is not installed. Please run composer install in backend/.', 500);
        }
        if (!is_array($pdfFile)) {
            throw new \InvalidArgumentException('No PDF file was uploaded.');
        }
        $pdfCheck = mdash_validate_pdf_upload($pdfFile, 10 * 1024 * 1024);
        if (!$pdfCheck['ok']) {
            throw new \InvalidArgumentException((string)($pdfCheck['error'] ?? 'Invalid PDF upload.'));
        }

        $rawCustomerName = trim((string)($input['customer_name'] ?? ''));
        if ($rawCustomerName === '') {
            throw new \InvalidArgumentException('Pharmacy Name was not provided.');
        }

        $uploadDir = mdash_storage_path('credit_memos') . DIRECTORY_SEPARATOR;
        if (!is_dir($uploadDir)) {
            @mkdir($uploadDir, 0755, true);
        }

        $uniqueFilename = time() . '_' . bin2hex(random_bytes(6)) . '.pdf';
        $targetPath = $uploadDir . $uniqueFilename;
        if (!@move_uploaded_file((string)($pdfFile['tmp_name'] ?? ''), $targetPath)) {
            throw new \RuntimeException('Failed to move uploaded file.', 500);
        }

        try {
            $parser = new Parser();
            $pdf = $parser->parseFile($targetPath);
            $text = $pdf->getText();
            if ($text === '') {
                @unlink($targetPath);
                throw new \InvalidArgumentException('Could not extract text from PDF.');
            }

            $pharmacyName = mb_substr($rawCustomerName, 0, 255);

            $dateString = self::extractFirstMatch($text, [
                '/Date\s+Credit No\.\s+([\d\/]+)/i',
                '/Date\s*:?\s*([\d\/]+)/i',
                '/(\d{1,2}\/\d{1,2}\/\d{4})/',
            ]);
            $creditNo = self::extractFirstMatch($text, [
                '/Credit No\.\s+(\d+)/i',
                '/Date\s+Credit No\.\s+\d+\/\d+\/\d+\s+(\d+)/i',
                '/Credit\s*#?\s*:?\s*(\d{5,})/i',
            ]);
            $balanceCredit = self::extractBalanceCreditAmount($text);

            if (!$dateString) {
                @unlink($targetPath);
                throw new \InvalidArgumentException('Could not parse Date from PDF.');
            }
            if (!$creditNo) {
                @unlink($targetPath);
                throw new \InvalidArgumentException('Could not parse Credit No. from PDF.');
            }
            if ($balanceCredit === null) {
                @unlink($targetPath);
                throw new \InvalidArgumentException('Could not find Balance Credit amount in PDF. Please check the PDF format.');
            }

            $dateObj = DateTime::createFromFormat('m/d/Y', $dateString);
            $dateFormatted = $dateObj ? $dateObj->format('Y-m-d') : date('Y-m-d');
            $balanceNumeric = round((float)str_replace([',', '$', ' '], '', $balanceCredit), 2);
            if ($balanceNumeric <= 0.0) {
                @unlink($targetPath);
                throw new \InvalidArgumentException('Credit Memo Balance Credit must be greater than zero.');
            }
            $uploadedBy = mb_substr((string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Unknown User'), 0, 255);
            $creditNo = mb_substr((string)$creditNo, 0, 50);

            $custRow = Connection::fetchOne(
                $conn,
                'SELECT customer_id, customer_name FROM customer WHERE LOWER(TRIM(customer_name)) = LOWER(TRIM(?)) AND (is_deleted = 0 OR is_deleted IS NULL) LIMIT 1',
                's',
                [$pharmacyName]
            );
            InvoiceSyncService::ensureAccountingSchema($conn);
            $customerIdVal = $custRow ? (int)$custRow['customer_id'] : 0;
            if ($custRow && !empty($custRow['customer_name'])) {
                $pharmacyName = mb_substr((string)$custRow['customer_name'], 0, 255);
            }
            $irFileEmpty = '';
            $reasonVal = mb_substr(trim((string)($input['reason'] ?? 'Damaged Items')) ?: 'Damaged Items', 0, 120);
            $notesVal = trim((string)($input['notes'] ?? ''));

            if (Connection::columnExists($conn, 'credit_memo', 'remaining_credit')) {
                $cmId = Connection::insert(
                    $conn,
                    "INSERT INTO credit_memo (customer_id, date, pharmacy_name, credit_no, balance_credit, applied_amount, remaining_credit, status, reason, notes, creditfile, uploaded_by, uploaded_at, IRfile)
                     VALUES (?, ?, ?, ?, ?, 0.00, ?, 'Available', ?, ?, ?, ?, NOW(), ?)",
                    'isssddsssss',
                    [$customerIdVal, $dateFormatted, $pharmacyName, $creditNo, $balanceNumeric, $balanceNumeric, $reasonVal, $notesVal, $uniqueFilename, $uploadedBy, $irFileEmpty]
                );
            } else {
                $cmId = Connection::insert(
                    $conn,
                    'INSERT INTO credit_memo (customer_id, date, pharmacy_name, credit_no, balance_credit, creditfile, uploaded_by, uploaded_at, IRfile)
                     VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), ?)',
                    'isssdsss',
                    [$customerIdVal, $dateFormatted, $pharmacyName, $creditNo, $balanceNumeric, $uniqueFilename, $uploadedBy, $irFileEmpty]
                );
            }

            try {
                $currentUserId = (int)($_SESSION['user_id'] ?? 0);
                $notifTitle = 'New Credit Memo Uploaded';
                $notifMessage = "{$uploadedBy} uploaded credit memo #{$creditNo} for {$pharmacyName}. Amount: $" . number_format($balanceNumeric, 2);
                $notifLink = NotificationService::buildSafeLink('/credit-memos', [
                    'highlight_cm' => $cmId,
                    'credit_no'    => $creditNo,
                ]);
                $userRows = Connection::fetchAll(
                    $conn,
                    "SELECT emp_id FROM user WHERE emp_type IN ('ACCOUNTING', 'ADMIN_SALES') AND emp_id != ?",
                    'i',
                    [$currentUserId]
                );
                foreach ($userRows as $uRow) {
                    Connection::execute(
                        $conn,
                        "INSERT INTO notifications (user_id, type, title, message, link, created_by, date) VALUES (?, 'credit_memo', ?, ?, ?, ?, NOW())",
                        'issss',
                        [(int)$uRow['emp_id'], $notifTitle, $notifMessage, $notifLink, $uploadedBy]
                    );
                }
            } catch (\Throwable $notifyErr) {
                error_log('uploadCreditMemoPdf notification warning: ' . $notifyErr->getMessage());
            }

            return [
                'success' => true,
                'message' => "Credit Memo #{$creditNo} uploaded successfully! Amount: $" . number_format($balanceNumeric, 2),
            ];
        } catch (\InvalidArgumentException $e) {
            if (is_file($targetPath)) {
                @unlink($targetPath);
            }
            throw $e;
        } catch (\Throwable $e) {
            if (is_file($targetPath)) {
                @unlink($targetPath);
            }
            error_log('Credit Memo PDF upload error: ' . $e->getMessage());
            throw new \RuntimeException('Failed to process credit memo PDF.', 500, $e);
        }
    }

    public static function updateCreditMemoRow(mysqli $conn, array $input): array
    {
        $creditMemoId = (int)($input['creditmemo_id'] ?? 0);
        $date = trim((string)($input['date'] ?? ''));
        $creditNo = mb_substr(trim((string)($input['credit_no'] ?? '')), 0, 100);
        $balanceCredit = round((float)($input['balance_credit'] ?? 0), 2);
        $pharmacyName = trim((string)($input['pharmacy_name'] ?? ''));
        $requestedCustomerId = (int)($input['customer_id'] ?? 0);

        if ($creditMemoId <= 0) {
            throw new \InvalidArgumentException('Invalid Credit Memo ID.');
        }
        if ($date === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $creditNo === '') {
            throw new \InvalidArgumentException('Valid Date and Credit No. are required.');
        }
        if ($balanceCredit <= 0.0) {
            throw new \InvalidArgumentException('Credit amount must be greater than zero.');
        }

        $finalPharmacy = '';
        $conn->begin_transaction();
        try {
            $oldRow = Connection::fetchOne(
                $conn,
                'SELECT customer_id, pharmacy_name, credit_no, balance_credit, date FROM credit_memo WHERE creditmemo_id = ? LIMIT 1 FOR UPDATE',
                'i',
                [$creditMemoId]
            );
            if (!$oldRow) {
                throw new \RuntimeException('Credit Memo record not found.', 404);
            }

            if (Connection::tableExists($conn, 'erp_credit_memo_applications')) {
                $appSum = Connection::fetchOne(
                    $conn,
                    'SELECT COALESCE(SUM(applied_amount), 0) AS applied FROM erp_credit_memo_applications WHERE creditmemo_id = ? AND is_reversed = 0',
                    'i',
                    [$creditMemoId]
                );
                $appliedAmt = round((float)($appSum['applied'] ?? 0), 2);
                if ($balanceCredit + 0.005 < $appliedAmt) {
                    throw new \InvalidArgumentException('Credit amount cannot be less than already-applied Store Credit ($' . number_format($appliedAmt, 2) . ').');
                }
            }

            $finalPharmacy = $pharmacyName !== '' ? mb_substr($pharmacyName, 0, 255) : (string)$oldRow['pharmacy_name'];
            $finalCustomerId = (int)$oldRow['customer_id'];

            if ($requestedCustomerId > 0) {
                $custRow = Connection::fetchOne(
                    $conn,
                    'SELECT customer_id, customer_name FROM customer WHERE customer_id = ? AND (is_deleted = 0 OR is_deleted IS NULL) LIMIT 1',
                    'i',
                    [$requestedCustomerId]
                );
                if (!$custRow) {
                    throw new \InvalidArgumentException('Selected customer not found or is archived.');
                }
                $finalCustomerId = (int)$custRow['customer_id'];
                if ($pharmacyName === '') {
                    $finalPharmacy = mb_substr((string)$custRow['customer_name'], 0, 255);
                }
            } elseif ($pharmacyName !== '' && strcasecmp($finalPharmacy, (string)$oldRow['pharmacy_name']) !== 0) {
                $custRow = Connection::fetchOne(
                    $conn,
                    'SELECT customer_id, customer_name FROM customer WHERE LOWER(TRIM(customer_name)) = LOWER(TRIM(?)) AND (is_deleted = 0 OR is_deleted IS NULL) LIMIT 1',
                    's',
                    [$finalPharmacy]
                );
                if ($custRow) {
                    $finalCustomerId = (int)$custRow['customer_id'];
                    $finalPharmacy = mb_substr((string)$custRow['customer_name'], 0, 255);
                } else {
                    $finalCustomerId = 0;
                }
            }

            Connection::execute(
                $conn,
                'UPDATE credit_memo SET customer_id = ?, pharmacy_name = ?, date = ?, credit_no = ?, balance_credit = ? WHERE creditmemo_id = ?',
                'isssdi',
                [$finalCustomerId, $finalPharmacy, $date, $creditNo, $balanceCredit, $creditMemoId]
            );

            if (Connection::columnExists($conn, 'credit_memo', 'remaining_credit')) {
                CreditMemoService::refreshCreditMemoTotals($conn, $creditMemoId);
            }
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollback();
            throw $e;
        }

        $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');
        AuditLogService::writeActivity(
            $conn,
            "{$actor} updated Credit Memo #{$creditNo} (ID {$creditMemoId}, {$finalPharmacy}, Amount: $" . number_format($balanceCredit, 2) . ').',
            'Credit Memo'
        );

        return ['success' => true, 'message' => 'Credit Memo details updated successfully!'];
    }

    public static function uploadIncidentReportPdf(mysqli $conn, int $creditMemoId, ?array $pdfFile): array
    {
        if ($creditMemoId <= 0) {
            throw new \InvalidArgumentException('Invalid Credit Memo ID.');
        }
        if (!is_array($pdfFile)) {
            throw new \InvalidArgumentException('Please select a PDF file to upload.');
        }
        $pdfCheck = mdash_validate_pdf_upload($pdfFile, 20 * 1024 * 1024);
        if (!$pdfCheck['ok']) {
            throw new \InvalidArgumentException((string)($pdfCheck['error'] ?? 'Invalid PDF upload.'));
        }

        $existing = Connection::fetchOne(
            $conn,
            'SELECT creditmemo_id, IRfile FROM credit_memo WHERE creditmemo_id = ? LIMIT 1',
            'i',
            [$creditMemoId]
        );
        if (!$existing) {
            throw new \RuntimeException('Credit Memo record not found.', 404);
        }

        $uploadDir = mdash_storage_path('incident_reports') . DIRECTORY_SEPARATOR;
        if (!is_dir($uploadDir)) {
            @mkdir($uploadDir, 0755, true);
        }

        $newFilename = 'IR_' . $creditMemoId . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.pdf';
        $targetPath = $uploadDir . $newFilename;
        if (!@move_uploaded_file((string)($pdfFile['tmp_name'] ?? ''), $targetPath)) {
            throw new \RuntimeException('Failed to store uploaded file.', 500);
        }

        try {
            Connection::execute(
                $conn,
                'UPDATE credit_memo SET IRfile = ? WHERE creditmemo_id = ?',
                'si',
                [$newFilename, $creditMemoId]
            );
            if (!empty($existing['IRfile']) && (string)$existing['IRfile'] !== $newFilename) {
                $oldIr = mdash_resolve_safe_path(mdash_storage_path('incident_reports'), (string)$existing['IRfile']);
                if ($oldIr !== null) {
                    @unlink($oldIr);
                }
            }
            return ['success' => true, 'message' => 'Supporting document uploaded successfully!'];
        } catch (\Throwable $e) {
            if (is_file($targetPath)) {
                @unlink($targetPath);
            }
            error_log('uploadIncidentReportPdf DB error: ' . $e->getMessage());
            throw new \RuntimeException('A server error occurred during database update.', 500, $e);
        }
    }

    public static function deleteCreditMemoRow(mysqli $conn, int $creditMemoId): array
    {
        if ($creditMemoId <= 0) {
            throw new \InvalidArgumentException('Invalid Credit Memo ID.');
        }

        $row = Connection::fetchOne(
            $conn,
            'SELECT * FROM credit_memo WHERE creditmemo_id = ? LIMIT 1',
            'i',
            [$creditMemoId]
        );
        if (!$row) {
            throw new \RuntimeException('Credit Memo record not found.', 404);
        }

        if (Connection::tableExists($conn, 'erp_credit_memo_applications')) {
            $chk = Connection::fetchOne(
                $conn,
                'SELECT COUNT(*) AS cnt FROM erp_credit_memo_applications WHERE creditmemo_id = ? AND is_reversed = 0',
                'i',
                [$creditMemoId]
            );
            if ((int)($chk['cnt'] ?? 0) > 0) {
                throw new \RuntimeException('Cannot delete a Credit Memo with active invoice applications. Reverse the application first.', 409);
            }
        }

        Connection::execute($conn, 'DELETE FROM credit_memo WHERE creditmemo_id = ?', 'i', [$creditMemoId]);

        $quarantinedFiles = [];
        if (!empty($row['creditfile'])) {
            $qCm = RecycleBinService::quarantineFile(
                'credit_memos',
                ['uploads/credit_memos', 'credit_memos'],
                (string)$row['creditfile'],
                'cm_' . $creditMemoId
            );
            if ($qCm !== null) {
                $quarantinedFiles[] = $qCm;
            }
        }
        if (!empty($row['IRfile'])) {
            $qIr = RecycleBinService::quarantineFile(
                'incident_reports',
                ['uploads/incident_reports', 'incident_reports'],
                (string)$row['IRfile'],
                'ir_' . $creditMemoId
            );
            if ($qIr !== null) {
                $quarantinedFiles[] = $qIr;
            }
        }

        $cmNo = trim((string)($row['credit_no'] ?? ''));
        $cmPharm = trim((string)($row['pharmacy_name'] ?? ''));
        RecycleBinService::recordDeletion(
            $conn,
            'credit_memo',
            $creditMemoId,
            ($cmNo !== '' ? "CM {$cmNo}" : "Credit Memo #{$creditMemoId}") . ($cmPharm !== '' ? " — {$cmPharm}" : ''),
            [
                'Credit No' => $cmNo,
                'Pharmacy'  => $cmPharm,
                'Balance'   => isset($row['balance_credit']) ? '$' . number_format((float)$row['balance_credit'], 2) : '',
                'Date'      => $row['date'] ?? '',
                'Status'    => $row['status'] ?? '',
            ],
            $row,
            '',
            $quarantinedFiles
        );

        $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');
        AuditLogService::writeActivity(
            $conn,
            "{$actor} deleted Credit Memo #{$row['credit_no']} (ID {$creditMemoId}, {$row['pharmacy_name']}).",
            'Credit Memo'
        );

        return ['success' => true, 'message' => 'Credit Memo record deleted successfully!'];
    }

    private static function extractFirstMatch(string $text, array $patterns): ?string
    {
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text, $m)) {
                return $m[1];
            }
        }
        return null;
    }

    private static function extractBalanceCreditAmount(string $text): ?string
    {
        if (preg_match('/Balance\s+Credit\s+\$?\s*(-?[\d\.,]+)/is', $text, $m)) {
            return $m[1];
        }
        if (preg_match('/Total\s+\$?\s*(-?[\d\.,]+).*?Invoices\s+\$?\s*(-?[\d\.,]+).*?Balance\s+Credit\s+\$?\s*(-?[\d\.,]+)/is', $text, $m)) {
            return $m[3];
        }
        $balancePos = stripos($text, 'Balance Credit');
        if ($balancePos !== false) {
            if (preg_match('/\$\s*(-?[\d\.,]+)/i', substr($text, $balancePos), $m)) {
                return $m[1];
            }
        }
        if (preg_match_all('/\$\s*(-?[\d\.,]+)/i', $text, $m) && !empty($m[1])) {
            return end($m[1]);
        }
        return null;
    }
}

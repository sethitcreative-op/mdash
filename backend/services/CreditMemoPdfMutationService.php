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

            error_log("=== PDF TEXT ===\n" . $text . "\n=== END ===");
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
            $balanceNumeric = abs((float)str_replace([',', '$', ' '], '', $balanceCredit));
            $uploadedBy = mb_substr((string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Unknown User'), 0, 255);
            $creditNo = mb_substr((string)$creditNo, 0, 50);

            $custRow = Connection::fetchOne($conn, 'SELECT customer_id FROM customer WHERE customer_name = ? LIMIT 1', 's', [$pharmacyName]);
            InvoiceSyncService::ensureAccountingSchema($conn);
            $customerIdVal = $custRow ? (int)$custRow['customer_id'] : 0;
            $irFileEmpty = '';
            $reasonVal = mb_substr(trim((string)($input['reason'] ?? 'Damaged Items')) ?: 'Damaged Items', 0, 120);
            $notesVal = trim((string)($input['notes'] ?? ''));

            if (Connection::columnExists($conn, 'credit_memo', 'remaining_credit')) {
                Connection::execute(
                    $conn,
                    "INSERT INTO credit_memo (customer_id, date, pharmacy_name, credit_no, balance_credit, applied_amount, remaining_credit, status, reason, notes, creditfile, uploaded_by, uploaded_at, IRfile)
                     VALUES (?, ?, ?, ?, ?, 0.00, ?, 'Available', ?, ?, ?, ?, NOW(), ?)",
                    'isssddsssss',
                    [$customerIdVal, $dateFormatted, $pharmacyName, $creditNo, $balanceNumeric, $balanceNumeric, $reasonVal, $notesVal, $uniqueFilename, $uploadedBy, $irFileEmpty]
                );
            } else {
                Connection::execute(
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
                $userRows = Connection::fetchAll(
                    $conn,
                    "SELECT emp_id FROM user WHERE emp_type IN ('ACCOUNTING', 'ADMIN_SALES') AND emp_id != ?",
                    'i',
                    [$currentUserId]
                );
                foreach ($userRows as $uRow) {
                    Connection::execute(
                        $conn,
                        "INSERT INTO notifications (user_id, type, title, message, link, created_by, date) VALUES (?, 'credit_memo', ?, ?, '/credit-memos', ?, NOW())",
                        'issss',
                        [(int)$uRow['emp_id'], $notifTitle, $notifMessage, $uploadedBy]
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
        $creditNo = trim((string)($input['credit_no'] ?? ''));
        $balanceCredit = isset($input['balance_credit']) ? (float)$input['balance_credit'] : 0.0;
        $pharmacyName = trim((string)($input['pharmacy_name'] ?? ''));

        if ($creditMemoId <= 0) {
            throw new \InvalidArgumentException('Invalid Credit Memo ID.');
        }
        if ($date === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $creditNo === '') {
            throw new \InvalidArgumentException('Valid Date and Credit No. are required.');
        }

        $oldRow = Connection::fetchOne(
            $conn,
            'SELECT customer_id, pharmacy_name, credit_no, balance_credit, date FROM credit_memo WHERE creditmemo_id = ? LIMIT 1',
            'i',
            [$creditMemoId]
        );
        if (!$oldRow) {
            throw new \RuntimeException('Credit Memo record not found.', 404);
        }

        $finalPharmacy = $pharmacyName !== '' ? mb_substr($pharmacyName, 0, 255) : (string)$oldRow['pharmacy_name'];
        $finalCustomerId = (int)$oldRow['customer_id'];

        if ($pharmacyName !== '' && strcasecmp($finalPharmacy, (string)$oldRow['pharmacy_name']) !== 0) {
            $custRow = Connection::fetchOne(
                $conn,
                'SELECT customer_id FROM customer WHERE LOWER(TRIM(customer_name)) = LOWER(TRIM(?)) LIMIT 1',
                's',
                [$finalPharmacy]
            );
            if ($custRow) {
                $finalCustomerId = (int)$custRow['customer_id'];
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
            'SELECT creditfile, IRfile, credit_no, pharmacy_name FROM credit_memo WHERE creditmemo_id = ? LIMIT 1',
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

        if (!empty($row['creditfile'])) {
            $cmPath = mdash_resolve_safe_path(mdash_storage_path('credit_memos'), (string)$row['creditfile']);
            if ($cmPath !== null) {
                @unlink($cmPath);
            }
        }
        if (!empty($row['IRfile'])) {
            $irPath = mdash_resolve_safe_path(mdash_storage_path('incident_reports'), (string)$row['IRfile']);
            if ($irPath !== null) {
                @unlink($irPath);
            }
        }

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

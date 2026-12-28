<?php
/**
 * Aging Report Workflow: period close/reopen, universal password check, terms updates, overrides & notifications.
 */

/**
 * Close a monthly Aging Report period, freezing all pharmacy summary rows and drilldown lines.
 */
function agingClosePeriod(mysqli $conn, string $month, array $actor, ?DateTimeImmutable $today = null): array
{
    agingSyncMysqlTimezone($conn);
    $actorRoleUpper = strtoupper(trim((string)($actor['role'] ?? '')));
    if (
        $actorRoleUpper !== 'SYSTEM'
        && !agingCanUserCloseMonth(
            $conn,
            $actorRoleUpper,
            isset($actor['id']) ? (int)$actor['id'] : null
        )
    ) {
        throw new RuntimeException('Access denied. Only ADMIN or authorized Accounting users can close a month.');
    }
    $validMonth = agingParseMonth($month);
    if ($validMonth === null) {
        throw new InvalidArgumentException('Invalid month format (expected YYYY-MM).');
    }
    if (!agingHasTable($conn, 'aging_report_period') || !agingHasTable($conn, 'aging_report_snapshot')) {
        throw new RuntimeException('Aging Report migration tables are not installed yet. Run migrations/aging_report_migration.sql first.');
    }

    $period = agingGetOrCreatePeriod($conn, $validMonth);
    $periodId = (int)$period['id'];

    $todayObj = $today ?? agingGetToday();
    $defaultDay = agingGetDefaultAsOfDay($conn);

    $conn->begin_transaction();
    try {
        // Lock the period row inside the transaction to prevent concurrent close/auto-close races
        $lockStmt = $conn->prepare("
            SELECT id, month, as_of_date, status, closed_at, closed_by, reopened_at, reopened_by, reopen_reason
            FROM aging_report_period
            WHERE id = ?
            FOR UPDATE
        ");
        if (!$lockStmt) {
            throw new RuntimeException('Failed to lock aging period row.');
        }
        $lockStmt->bind_param('i', $periodId);
        $lockStmt->execute();
        $lockedPeriod = $lockStmt->get_result()->fetch_assoc();
        $lockStmt->close();

        if (!$lockedPeriod) {
            throw new RuntimeException("Period {$validMonth} could not be found.");
        }
        if (($lockedPeriod['status'] ?? 'open') === 'closed') {
            throw new RuntimeException("Month {$validMonth} is already closed.");
        }
        $period = $lockedPeriod;

        $inputs = agingFetchLiveInputsFromDb($conn);
        $fileMap = $inputs['file_map'] ?? [];
        $report = agingBuildMonthlyReportData(
            $inputs['customers'],
            $inputs['invoices'],
            $inputs['payments'],
            $validMonth,
            $period['as_of_date'],
            $todayObj,
            $period,
            $defaultDay,
            $fileMap,
            null,
            null,
            $inputs['credit_memos'] ?? [],
            $inputs['credit_applications'] ?? []
        );

        $closedBy = mb_substr((string)($actor['name'] ?? 'User'), 0, 150);
        $hasSnapArch = agingHasColumn($conn, 'aging_report_snapshot', 'is_archived');
        $hasLineArch = agingHasColumn($conn, 'aging_report_snapshot_line', 'is_archived');
        $hasSnapCm = agingHasColumn($conn, 'aging_report_snapshot', 'credit_memos_json');
        $hasLineExt = agingHasColumn($conn, 'aging_report_snapshot_line', 'credit_applied');
        $hasPeriodMeta = agingHasColumn($conn, 'aging_report_period', 'needs_review_json');
        $nextSnapVersion = max(1, (int)($lockedPeriod['snapshot_version'] ?? 0) + 1);

        if ($hasPeriodMeta) {
            $revJson = json_encode($report['needs_review'] ?? []);
            $updPeriod = $conn->prepare("
                UPDATE aging_report_period
                SET status = 'closed', closed_at = NOW(), closed_by = ?, as_of_date = ?,
                    snapshot_version = ?, needs_review_json = ?
                WHERE id = ? AND status != 'closed'
            ");
            $updPeriod->bind_param('ssisi', $closedBy, $report['as_of_date'], $nextSnapVersion, $revJson, $periodId);
        } else {
            $updPeriod = $conn->prepare("
                UPDATE aging_report_period
                SET status = 'closed', closed_at = NOW(), closed_by = ?, as_of_date = ?
                WHERE id = ? AND status != 'closed'
            ");
            $updPeriod->bind_param('ssi', $closedBy, $report['as_of_date'], $periodId);
        }
        if (!$updPeriod->execute()) {
            throw new RuntimeException('Failed to update period status: ' . $updPeriod->error);
        }
        if ($updPeriod->affected_rows === 0) {
            $updPeriod->close();
            throw new RuntimeException("Month {$validMonth} is already closed.");
        }
        $updPeriod->close();

        if ($hasLineArch) {
            $archL = $conn->prepare("UPDATE aging_report_snapshot_line SET is_archived = 1, archived_at = NOW(), archived_by = ? WHERE period_id = ? AND is_archived = 0");
            $archL->bind_param('si', $closedBy, $periodId);
            $archL->execute();
            $archL->close();
        } else {
            $delLines = $conn->prepare("DELETE FROM aging_report_snapshot_line WHERE period_id = ?");
            $delLines->bind_param('i', $periodId);
            $delLines->execute();
            $delLines->close();
        }

        if ($hasSnapArch) {
            $archS = $conn->prepare("UPDATE aging_report_snapshot SET is_archived = 1, archived_at = NOW(), archived_by = ? WHERE period_id = ? AND is_archived = 0");
            $archS->bind_param('si', $closedBy, $periodId);
            $archS->execute();
            $archS->close();
        } else {
            $delSnap = $conn->prepare("DELETE FROM aging_report_snapshot WHERE period_id = ?");
            $delSnap->bind_param('i', $periodId);
            $delSnap->execute();
            $delSnap->close();
        }

        if ($hasSnapCm) {
            $insSnap = $conn->prepare("
                INSERT INTO aging_report_snapshot
                    (period_id, snapshot_version, is_archived, customerID, pharmacy_key, pharmacy_name, terms_label, terms_days, terms_is_set,
                     current_amt, bucket_1_10, bucket_11_30, bucket_31_60, bucket_61_90, bucket_90_plus,
                     total_due, collected, balance, invoice_count, payment_count, has_multi_buckets, row_notes,
                     credit_memo_total, available_store_credit_total, net_balance_after_cm, credit_memo_count, credit_memos_json)
                VALUES (?, ?, 0, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
        } else {
            $insSnap = $conn->prepare("
                INSERT INTO aging_report_snapshot
                    (period_id, customerID, pharmacy_key, pharmacy_name, terms_label, terms_days, terms_is_set,
                     current_amt, bucket_1_10, bucket_11_30, bucket_31_60, bucket_61_90, bucket_90_plus,
                     total_due, collected, balance, invoice_count, payment_count, has_multi_buckets, row_notes)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
        }

        if ($hasLineExt) {
            $insLine = $conn->prepare("
                INSERT INTO aging_report_snapshot_line
                    (period_id, snapshot_id, snapshot_version, is_archived, line_type, mgptracker_id, proc_trackerid, inv_no, normalized_inv_no,
                     invoice_date, terms_label, terms_days, due_date, base_due_date, due_date_override, orig_month,
                     amount, credit_applied, open_amount, paid_amount, age_days, bucket, bucket_label, paid_status, payment_date,
                     tags_json, invoice_file, ccdigit, trans_number, raw_status)
                VALUES (?, ?, ?, 0, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
        } else {
            $insLine = $conn->prepare("
                INSERT INTO aging_report_snapshot_line
                    (period_id, snapshot_id, line_type, mgptracker_id, proc_trackerid, inv_no, normalized_inv_no,
                     invoice_date, terms_label, terms_days, due_date, due_date_override, orig_month,
                     amount, open_amount, paid_amount, age_days, bucket, bucket_label, paid_status, payment_date,
                     tags_json, invoice_file, ccdigit, trans_number, raw_status)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
        }

        foreach ($report['rows'] as $row) {
            $custId = (int)$row['primary_customer_id'];
            $pk = mb_substr((string)$row['pharmacy_key'], 0, 255);
            $pName = mb_substr((string)$row['pharmacy_name'], 0, 255);
            $tLabel = mb_substr((string)$row['terms_label'], 0, 50);
            $tDays = (int)$row['terms_days'];
            $tIsSet = $row['terms_is_set'] ? 1 : 0;
            $invCnt = (int)$row['invoice_count'];
            $payCnt = (int)$row['payment_count'];
            $multiB = $row['has_multi_buckets'] ? 1 : 0;
            $rNotes = mb_substr((string)$row['row_notes_text'], 0, 255);

            if ($hasSnapCm) {
                $cmTot = round((float)($row['credit_memo_total'] ?? 0.0), 2);
                $availCmTot = round((float)($row['available_store_credit_total'] ?? 0.0), 2);
                $netAfterCm = round((float)($row['net_balance_after_cm'] ?? ($row['balance'] - $availCmTot)), 2);
                $cmCount = (int)($row['credit_memo_count'] ?? 0);
                $cmJson = json_encode($row['credit_memos'] ?? []);
                $insSnap->bind_param(
                    'iiisssiidddddddddiiisdddis',
                    $periodId,
                    $nextSnapVersion,
                    $custId,
                    $pk,
                    $pName,
                    $tLabel,
                    $tDays,
                    $tIsSet,
                    $row['current'],
                    $row['1_10'],
                    $row['11_30'],
                    $row['31_60'],
                    $row['61_90'],
                    $row['90_plus'],
                    $row['total_due'],
                    $row['collected'],
                    $row['balance'],
                    $invCnt,
                    $payCnt,
                    $multiB,
                    $rNotes,
                    $cmTot,
                    $availCmTot,
                    $netAfterCm,
                    $cmCount,
                    $cmJson
                );
            } else {
                $insSnap->bind_param(
                    'iisssiidddddddddiiis',
                    $periodId,
                    $custId,
                    $pk,
                    $pName,
                    $tLabel,
                    $tDays,
                    $tIsSet,
                    $row['current'],
                    $row['1_10'],
                    $row['11_30'],
                    $row['31_60'],
                    $row['61_90'],
                    $row['90_plus'],
                    $row['total_due'],
                    $row['collected'],
                    $row['balance'],
                    $invCnt,
                    $payCnt,
                    $multiB,
                    $rNotes
                );
            }
            if (!$insSnap->execute()) {
                throw new RuntimeException('Failed to write snapshot row: ' . $insSnap->error);
            }
            $snapId = $insSnap->insert_id;

            foreach ($row['invoices'] as $inv) {
                $lineType = 'invoice';
                $mgpId = (int)$inv['mgptracker_id'];
                $procId = null;
                $invNo = mb_substr((string)$inv['inv_no'], 0, 255);
                $normInv = mb_substr((string)$inv['normalized_inv_no'], 0, 100);
                $invDate = $inv['date'] ?: null;
                $invTLabel = mb_substr((string)$inv['terms_label'], 0, 50);
                $invTDays = (int)$inv['terms_days'];
                $dueDate = $inv['due_date'] ?: null;
                $baseDueDate = ($inv['base_due_date'] ?? $dueDate) ?: null;
                $dueOv = $inv['due_date_override'] ?: null;
                $origM = $inv['orig_month'] ?: null;
                $amt = (float)$inv['amount'];
                $crApp = (float)($inv['credit_applied'] ?? 0.0);
                $openAmt = (float)$inv['open_amount'];
                $paidAmt = (float)$inv['paid_in_month'];
                $age = $inv['age_days'] !== null ? (int)$inv['age_days'] : null;
                $bKey = (string)$inv['bucket'];
                $bLabel = (string)$inv['bucket_label'];
                $pStat = (string)$inv['paid_status'];
                $pDate = $inv['payment_date'] !== '' ? $inv['payment_date'] : null;
                $tagsJson = json_encode($inv['tags'] ?? []);
                $invFile = $inv['invoice_file'] ?: null;
                $ccNull = null;
                $trNull = null;
                $rsNull = null;

                if ($hasLineExt) {
                    $insLine->bind_param(
                        'iiisiissssissssddddisssssssss',
                        $periodId,
                        $snapId,
                        $nextSnapVersion,
                        $lineType,
                        $mgpId,
                        $procId,
                        $invNo,
                        $normInv,
                        $invDate,
                        $invTLabel,
                        $invTDays,
                        $dueDate,
                        $baseDueDate,
                        $dueOv,
                        $origM,
                        $amt,
                        $crApp,
                        $openAmt,
                        $paidAmt,
                        $age,
                        $bKey,
                        $bLabel,
                        $pStat,
                        $pDate,
                        $tagsJson,
                        $invFile,
                        $ccNull,
                        $trNull,
                        $rsNull
                    );
                } else {
                    $insLine->bind_param(
                        'iisiissssisssdddisssssssss',
                        $periodId,
                        $snapId,
                        $lineType,
                        $mgpId,
                        $procId,
                        $invNo,
                        $normInv,
                        $invDate,
                        $invTLabel,
                        $invTDays,
                        $dueDate,
                        $dueOv,
                        $origM,
                        $amt,
                        $openAmt,
                        $paidAmt,
                        $age,
                        $bKey,
                        $bLabel,
                        $pStat,
                        $pDate,
                        $tagsJson,
                        $invFile,
                        $ccNull,
                        $trNull,
                        $rsNull
                    );
                }
                if (!$insLine->execute()) {
                    throw new RuntimeException('Failed to write snapshot invoice line: ' . $insLine->error);
                }
            }

            foreach ($row['future_invoices'] as $finv) {
                $lineType = 'future_invoice';
                $mgpId = (int)$finv['mgptracker_id'];
                $procId = null;
                $invNo = mb_substr((string)$finv['inv_no'], 0, 255);
                $normInv = mb_substr((string)$finv['normalized_inv_no'], 0, 100);
                $invDate = $finv['date'] ?: null;
                $invTLabel = mb_substr((string)$finv['terms_label'], 0, 50);
                $invTDays = (int)$finv['terms_days'];
                $dueDate = $finv['due_date'] ?: null;
                $baseDueDate = ($finv['base_due_date'] ?? $dueDate) ?: null;
                $dueOv = $finv['due_date_override'] ?: null;
                $origM = $finv['orig_month'] ?: null;
                $amt = (float)$finv['amount'];
                $crApp = 0.0;
                $openAmt = (float)$finv['open_amount'];
                $paidAmt = 0.0;
                $age = $finv['age_days'] !== null ? (int)$finv['age_days'] : null;
                $bKey = 'future';
                $bLabel = 'Not Yet Due';
                $pStat = 'NOT YET DUE';
                $pDate = null;
                $tagsJson = json_encode($finv['tags'] ?? []);
                $invFile = $finv['invoice_file'] ?: null;
                $ccNull = null;
                $trNull = null;
                $rsNull = null;

                if ($hasLineExt) {
                    $insLine->bind_param(
                        'iiisiissssissssddddisssssssss',
                        $periodId,
                        $snapId,
                        $nextSnapVersion,
                        $lineType,
                        $mgpId,
                        $procId,
                        $invNo,
                        $normInv,
                        $invDate,
                        $invTLabel,
                        $invTDays,
                        $dueDate,
                        $baseDueDate,
                        $dueOv,
                        $origM,
                        $amt,
                        $crApp,
                        $openAmt,
                        $paidAmt,
                        $age,
                        $bKey,
                        $bLabel,
                        $pStat,
                        $pDate,
                        $tagsJson,
                        $invFile,
                        $ccNull,
                        $trNull,
                        $rsNull
                    );
                } else {
                    $insLine->bind_param(
                        'iisiissssisssdddisssssssss',
                        $periodId,
                        $snapId,
                        $lineType,
                        $mgpId,
                        $procId,
                        $invNo,
                        $normInv,
                        $invDate,
                        $invTLabel,
                        $invTDays,
                        $dueDate,
                        $dueOv,
                        $origM,
                        $amt,
                        $openAmt,
                        $paidAmt,
                        $age,
                        $bKey,
                        $bLabel,
                        $pStat,
                        $pDate,
                        $tagsJson,
                        $invFile,
                        $ccNull,
                        $trNull,
                        $rsNull
                    );
                }
                $insLine->execute();
            }

            foreach ($row['payments'] as $pay) {
                $lineType = 'payment';
                $mgpId = null;
                $procId = (int)$pay['proc_trackerid'];
                $invNo = mb_substr((string)$pay['inv_number'], 0, 255);
                $normInv = mb_substr((string)($pay['normalized_inv_no'] ?? ''), 0, 100);
                $invDate = null;
                $invTLabel = null;
                $invTDays = null;
                $dueDate = null;
                $baseDueDate = null;
                $dueOv = null;
                $origM = null;
                $amt = (float)$pay['amount'];
                $crApp = 0.0;
                $openAmt = 0.0;
                $paidAmt = (float)$pay['amount'];
                $age = null;
                $bKey = null;
                $bLabel = null;
                $pStat = null;
                $pDate = $pay['date'] !== '' ? $pay['date'] : null;
                $tagsJson = null;
                $invFile = !empty($pay['invoice_file']) ? $pay['invoice_file'] : null;
                $cc = '';
                $tr = mb_substr((string)($pay['trans_number'] ?? ''), 0, 100);
                $rs = mb_substr((string)($pay['status'] ?? ''), 0, 100);

                if ($hasLineExt) {
                    $insLine->bind_param(
                        'iiisiissssissssddddisssssssss',
                        $periodId,
                        $snapId,
                        $nextSnapVersion,
                        $lineType,
                        $mgpId,
                        $procId,
                        $invNo,
                        $normInv,
                        $invDate,
                        $invTLabel,
                        $invTDays,
                        $dueDate,
                        $baseDueDate,
                        $dueOv,
                        $origM,
                        $amt,
                        $crApp,
                        $openAmt,
                        $paidAmt,
                        $age,
                        $bKey,
                        $bLabel,
                        $pStat,
                        $pDate,
                        $tagsJson,
                        $invFile,
                        $cc,
                        $tr,
                        $rs
                    );
                } else {
                    $insLine->bind_param(
                        'iisiissssisssdddisssssssss',
                        $periodId,
                        $snapId,
                        $lineType,
                        $mgpId,
                        $procId,
                        $invNo,
                        $normInv,
                        $invDate,
                        $invTLabel,
                        $invTDays,
                        $dueDate,
                        $dueOv,
                        $origM,
                        $amt,
                        $openAmt,
                        $paidAmt,
                        $age,
                        $bKey,
                        $bLabel,
                        $pStat,
                        $pDate,
                        $tagsJson,
                        $invFile,
                        $cc,
                        $tr,
                        $rs
                    );
                }
                if (!$insLine->execute()) {
                    throw new RuntimeException('Failed to write snapshot payment line: ' . $insLine->error);
                }
            }
        }

        $insSnap->close();
        $insLine->close();

        agingSyncPaymentApplications($conn, $report['payment_applications_log']);

        agingWriteAuditLog(
            $conn,
            'close_month',
            'aging_report_period',
            $periodId,
            $validMonth,
            $actor,
            'Month closed and frozen',
            'open',
            'closed (as_of=' . $report['as_of_date'] . ', balance=$' . number_format($report['grand_totals']['balance'], 2) . ')',
            "{$closedBy} closed Aging Report for {$validMonth} (As of {$report['as_of_date']}). Grand Balance: $" . number_format($report['grand_totals']['balance'], 2)
        );

        $conn->commit();
        return agingFetchMonthlyReportFromDb($conn, $validMonth, $todayObj);
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
}

/**
 * Pure helper: verify a plaintext password against a stored password hash.
 */
function agingVerifyUniversalPasswordHash(string $password, ?string $storedHash): bool
{
    if ($password === '' || $storedHash === null || $storedHash === '') {
        return false;
    }
    return password_verify($password, $storedHash);
}

/**
 * Verify the system-wide Universal Password stored in system_settings (`universal_password`).
 * Returns ['configured' => bool, 'valid' => bool].
 */
function agingVerifyUniversalPassword(mysqli $conn, string $password): array
{
    if (class_exists('\Mdash\Services\AuthService')) {
        return \Mdash\Services\AuthService::verifyUniversalSettingPassword($conn, $password);
    }

    if (!agingHasTable($conn, 'system_settings')) {
        return ['configured' => false, 'valid' => false];
    }

    $stmt = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'universal_password' LIMIT 1");
    if (!$stmt) {
        return ['configured' => false, 'valid' => false];
    }

    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $storedHash = isset($row['setting_value']) ? (string)$row['setting_value'] : '';
    if ($storedHash === '') {
        return ['configured' => false, 'valid' => false];
    }

    return [
        'configured' => true,
        'valid'      => agingVerifyUniversalPasswordHash($password, $storedHash),
    ];
}

/**
 * Reopen a closed month (ADMIN and authorized Accounting leads only).
 * Removes frozen snapshot rows so the month computes live again.
 */
function agingReopenPeriod(mysqli $conn, string $month, string $auditNote, array $actor): array
{
    agingSyncMysqlTimezone($conn);
    if (!agingCanUserReopenMonth(
        $conn,
        (string)($actor['role'] ?? ''),
        isset($actor['id']) ? (int)$actor['id'] : null
    )) {
        throw new RuntimeException('Access denied. Only ADMIN or authorized Accounting users can reopen a closed month.');
    }

    $validMonth = agingParseMonth($month);
    if ($validMonth === null) {
        throw new InvalidArgumentException('Invalid month format (expected YYYY-MM).');
    }

    $cleanNote = trim($auditNote);
    if ($cleanNote === '') {
        $cleanNote = 'Verified via Universal Password';
    }

    if (!agingHasTable($conn, 'aging_report_period')) {
        throw new RuntimeException('Aging Report period table is not installed yet.');
    }

    $period = agingGetOrCreatePeriod($conn, $validMonth);
    if (($period['status'] ?? 'open') !== 'closed') {
        throw new RuntimeException("Month {$validMonth} is already open.");
    }

    $periodId = (int)$period['id'];
    $reopenedBy = mb_substr((string)($actor['name'] ?? 'Admin'), 0, 150);
    $noteShort = mb_substr($cleanNote, 0, 255);

    $conn->begin_transaction();
    try {
        $upd = $conn->prepare("
            UPDATE aging_report_period
            SET status = 'open', reopened_at = NOW(), reopened_by = ?, reopen_reason = ?
            WHERE id = ?
        ");
        $upd->bind_param('ssi', $reopenedBy, $noteShort, $periodId);
        if (!$upd->execute()) {
            throw new RuntimeException('Failed to reopen period: ' . $upd->error);
        }
        $upd->close();

        if (agingHasTable($conn, 'aging_report_snapshot_line')) {
            if (agingHasColumn($conn, 'aging_report_snapshot_line', 'is_archived')) {
                $archL = $conn->prepare("UPDATE aging_report_snapshot_line SET is_archived = 1, archived_at = NOW(), archived_by = ? WHERE period_id = ? AND is_archived = 0");
                $archL->bind_param('si', $reopenedBy, $periodId);
                $archL->execute();
                $archL->close();
            } else {
                $delL = $conn->prepare("DELETE FROM aging_report_snapshot_line WHERE period_id = ?");
                $delL->bind_param('i', $periodId);
                $delL->execute();
                $delL->close();
            }
        }
        if (agingHasTable($conn, 'aging_report_snapshot')) {
            if (agingHasColumn($conn, 'aging_report_snapshot', 'is_archived')) {
                $archS = $conn->prepare("UPDATE aging_report_snapshot SET is_archived = 1, archived_at = NOW(), archived_by = ? WHERE period_id = ? AND is_archived = 0");
                $archS->bind_param('si', $reopenedBy, $periodId);
                $archS->execute();
                $archS->close();
            } else {
                $delS = $conn->prepare("DELETE FROM aging_report_snapshot WHERE period_id = ?");
                $delS->bind_param('i', $periodId);
                $delS->execute();
                $delS->close();
            }
        }

        agingWriteAuditLog(
            $conn,
            'reopen_month',
            'aging_report_period',
            $periodId,
            $validMonth,
            $actor,
            $noteShort,
            'closed',
            'open',
            "{$reopenedBy} reopened Aging Report for {$validMonth} ({$noteShort})."
        );

        $conn->commit();
        return agingFetchMonthlyReportFromDb($conn, $validMonth);
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
}

/**
 * Optionally auto-close the previous month on/after 12:00 AM America/New_York on the 1st of the new month
 * when system_settings['aging_auto_close_enabled'] === '1'.
 */
function agingAutoClosePreviousMonthIfDue(mysqli $conn, ?DateTimeImmutable $nowEastern = null): void
{
    if (!agingHasTable($conn, 'system_settings') || !agingHasTable($conn, 'aging_report_period')) {
        return;
    }

    agingSyncMysqlTimezone($conn);
    $tz = new DateTimeZone(AGING_TIMEZONE);
    $now = $nowEastern ?? new DateTimeImmutable('now', $tz);

    $res = @$conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'aging_auto_close_enabled' LIMIT 1");
    $enabled = false;
    if ($res instanceof mysqli_result) {
        $r = $res->fetch_assoc();
        $res->free();
        $enabled = ($r && trim((string)$r['setting_value']) === '1');
    }
    if (!$enabled) {
        return;
    }

    $prevMonth = $now->modify('first day of last month')->format('Y-m');
    $stmt = $conn->prepare("SELECT status FROM aging_report_period WHERE month = ? LIMIT 1");
    if (!$stmt) {
        return;
    }
    $stmt->bind_param('s', $prevMonth);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($row && $row['status'] === 'open') {
        try {
            agingClosePeriod($conn, $prevMonth, [
                'id'   => 0,
                'name' => 'SYSTEM (Auto-Close)',
                'role' => 'SYSTEM',
            ], $now->setTime(0, 0, 0));
        } catch (Throwable $e) {
            error_log('Aging auto-close error for ' . $prevMonth . ': ' . $e->getMessage());
        }
    }
}

/**
 * Pure helper: format the audit log summary string for a customer payment terms update.
 */
function agingFormatTermsAuditSummary(
    string $actorName,
    string $customerName,
    int $customerId,
    string $oldDesc,
    string $newDesc,
    string $reason = ''
): string {
    $cleanActor = trim($actorName) !== '' ? trim($actorName) : 'User';
    $cleanReason = trim($reason);
    $base = "{$cleanActor} set payment terms for {$customerName} (#{$customerId}) from {$oldDesc} to {$newDesc}";
    if ($cleanReason !== '') {
        $base .= ". Reason: {$cleanReason}";
    }
    return mb_substr($base, 0, 255);
}

/**
 * Update a customer's payment terms (AUTOPAY, NET15, NET30, or CUSTOM days).
 * Existing invoices retain their snapshotted terms_days_applied.
 */
function agingUpdateCustomerTerms(mysqli $conn, int $customerId, string $termsLabel, int $termsDays, array $actor, string $reason = ''): array
{
    if (!agingCustomerHasTermsColumns($conn)) {
        throw new RuntimeException('Customer payment terms columns are missing. Please run migrations/aging_report_migration.sql.');
    }

    $terms = agingNormalizeTerms($termsLabel, $termsDays);
    $stmtOld = $conn->prepare("SELECT customer_name, payment_terms_label, payment_terms_days FROM customer WHERE customer_id = ? LIMIT 1");
    $stmtOld->bind_param('i', $customerId);
    $stmtOld->execute();
    $oldRow = $stmtOld->get_result()->fetch_assoc();
    $stmtOld->close();

    if (!$oldRow) {
        throw new RuntimeException('Customer not found.');
    }

    $upd = $conn->prepare("UPDATE customer SET payment_terms_label = ?, payment_terms_days = ? WHERE customer_id = ?");
    $upd->bind_param('sii', $terms['label'], $terms['days'], $customerId);
    if (!$upd->execute()) {
        throw new RuntimeException('Failed to update customer payment terms: ' . $upd->error);
    }
    $upd->close();

    $oldDesc = ($oldRow['payment_terms_label'] ?? 'UNSET') . ' (' . ($oldRow['payment_terms_days'] ?? 'NULL') . 'd)';
    $newDesc = $terms['label'] . ' (' . $terms['days'] . 'd)';
    $cleanReason = trim($reason);
    $reasonForAudit = $cleanReason !== '' ? mb_substr($cleanReason, 0, 255) : 'Updated customer payment terms';
    $summaryText = agingFormatTermsAuditSummary(
        (string)($actor['name'] ?? 'User'),
        (string)$oldRow['customer_name'],
        $customerId,
        $oldDesc,
        $newDesc,
        $cleanReason
    );

    agingWriteAuditLog(
        $conn,
        'terms_edit',
        'customer',
        $customerId,
        null,
        $actor,
        $reasonForAudit,
        $oldDesc,
        $newDesc,
        $summaryText
    );

    $terms['reason'] = $reasonForAudit;
    return $terms;
}

/**
 * Manually override the due date of a single invoice (logged with who, when, why).
 */
function agingOverrideInvoiceDueDate(mysqli $conn, int $trackerId, ?string $overrideDateStr, string $reason, array $actor): array
{
    agingSyncMysqlTimezone($conn);
    if (!agingTrackerHasOverrideColumns($conn)) {
        throw new RuntimeException('Invoice due date override columns are missing. Please run migrations/aging_report_migration.sql.');
    }

    $cleanReason = trim($reason);
    if ($cleanReason === '') {
        throw new InvalidArgumentException('A reason is required to override an invoice due date.');
    }

    $parsedOv = null;
    if ($overrideDateStr !== null && trim($overrideDateStr) !== '') {
        $parsedOv = agingParseDate($overrideDateStr);
        if ($parsedOv === null) {
            throw new InvalidArgumentException('Please provide a valid due date (YYYY-MM-DD).');
        }
    }

    $stmtOld = $conn->prepare("SELECT inv_no, account_name, due_date, due_date_override FROM mgp_maintracker WHERE mgptracker_id = ? AND (is_deleted = 0 OR is_deleted IS NULL) LIMIT 1");
    $stmtOld->bind_param('i', $trackerId);
    $stmtOld->execute();
    $oldRow = $stmtOld->get_result()->fetch_assoc();
    $stmtOld->close();

    if (!$oldRow) {
        throw new RuntimeException('Invoice record not found.');
    }

    $ovVal = $parsedOv ? $parsedOv->format('Y-m-d') : null;
    $actorName = mb_substr((string)($actor['name'] ?? 'User'), 0, 150);
    $reasonShort = mb_substr($cleanReason, 0, 255);

    if ($ovVal !== null) {
        $upd = $conn->prepare("
            UPDATE mgp_maintracker
            SET due_date_override = ?, due_date_override_by = ?, due_date_override_at = NOW(), due_date_override_reason = ?
            WHERE mgptracker_id = ?
        ");
        $upd->bind_param('sssi', $ovVal, $actorName, $reasonShort, $trackerId);
    } else {
        $upd = $conn->prepare("
            UPDATE mgp_maintracker
            SET due_date_override = NULL, due_date_override_by = ?, due_date_override_at = NOW(), due_date_override_reason = ?
            WHERE mgptracker_id = ?
        ");
        $upd->bind_param('ssi', $actorName, $reasonShort, $trackerId);
    }

    if (!$upd->execute()) {
        throw new RuntimeException('Failed to update due date override: ' . $upd->error);
    }
    $upd->close();

    $oldEff = $oldRow['due_date_override'] ?: ($oldRow['due_date'] ?? 'NULL');
    $newEff = $ovVal ?: ($oldRow['due_date'] ?? 'RESET');

    agingWriteAuditLog(
        $conn,
        'due_date_override',
        'mgp_maintracker',
        $trackerId,
        $ovVal ? substr($ovVal, 0, 7) : null,
        $actor,
        $reasonShort,
        (string)$oldEff,
        (string)$newEff,
        "{$actorName} overrode due date for {$oldRow['inv_no']} ({$oldRow['account_name']}) from {$oldEff} to {$newEff}. Reason: {$reasonShort}"
    );

    return [
        'mgptracker_id' => $trackerId,
        'due_date_override' => $ovVal,
        'due_date_override_by' => $actorName,
        'due_date_override_reason' => $reasonShort,
    ];
}

/**
 * When a new valid invoice is uploaded or resolved, find any confirmed unapplied/early payments
 * in process_tracker matching (customerID / normalized pharmacy name + normalized inv_no) and
 * record them in payment_application so they auto-apply without double counting.
 */
function agingAutoApplyPrepaymentsForInvoice(
    mysqli $conn,
    int $trackerId,
    int $customerId,
    string $pharmacyName,
    string $invNo,
    string $invoiceDate,
    string $dueDate
): array {
    $normInv = agingNormalizeInvoiceNo($invNo);
    $normPharm = agingNormalizePharmacyName($pharmacyName);
    if ($trackerId <= 0 || $normInv === '' || ($customerId <= 0 && $normPharm === '')) {
        return [];
    }

    $entryMonth = substr($dueDate, 0, 7);
    $res = $conn->query("
        SELECT proc_trackerid, customer_id, date, pharmacy_name, inv_number, processed_amount, status
        FROM process_tracker
        ORDER BY date ASC, proc_trackerid ASC
    ");
    if (!$res) {
        return [];
    }

    $matched = [];
    while ($p = $res->fetch_assoc()) {
        if (!agingIsCollectedPaymentStatus($p['status'] ?? '')) {
            continue;
        }
        if (agingNormalizeInvoiceNo($p['inv_number'] ?? '') !== $normInv) {
            continue;
        }
        $pCust = (int)($p['customer_id'] ?? 0);
        $pPharm = agingNormalizePharmacyName($p['pharmacy_name'] ?? '');
        $sameCustomer = ($customerId > 0 && $pCust > 0)
            ? ($pCust === $customerId)
            : ($normPharm !== '' && $pPharm === $normPharm);
        if (!$sameCustomer) {
            continue;
        }

        $amt = is_numeric($p['processed_amount'] ?? null) ? round((float)$p['processed_amount'], 2) : 0.0;
        if ($amt == 0.0) {
            continue;
        }

        $payDateObj = agingParseDate($p['date'] ?? null);
        $pDateStr = $payDateObj ? $payDateObj->format('Y-m-d') : $invoiceDate;
        $pMonth = substr($pDateStr, 0, 7);
        $appMonth = ($pMonth > $entryMonth) ? $pMonth : $entryMonth;

        $matched[] = [
            'proc_trackerid'    => (int)$p['proc_trackerid'],
            'mgptracker_id'     => $trackerId,
            'customer_id'       => $customerId > 0 ? $customerId : $pCust,
            'pharmacy_key'      => $normPharm,
            'normalized_inv_no' => $normInv,
            'payment_date'      => $pDateStr,
            'payment_month'     => $pMonth,
            'applied_month'     => $appMonth,
            'amount_applied'    => $amt,
            'unapplied_amount'  => 0.0,
            'status'            => 'applied',
            'notes'             => ($pMonth < $entryMonth || $pDateStr < $invoiceDate)
                ? 'Prepaid auto-applied on invoice upload'
                : 'Auto-applied on invoice upload',
        ];
    }
    $res->free();

    if (!empty($matched)) {
        agingSyncPaymentApplications($conn, $matched);
    }

    return $matched;
}

/**
 * Pure helper: build the notification payload for a resolved unreadable upload.
 * Keeps title/message safely within VARCHAR(255) and returns role-specific Aging Report links.
 */
function agingBuildReviewResolvedNotificationPayload(array $resolved, array $actor): array
{
    $actorName = trim((string)($actor['name'] ?? 'Accounting'));
    if ($actorName === '') {
        $actorName = 'Accounting';
    }

    $trackerId = (int)($resolved['mgptracker_id'] ?? 0);
    $pharmacyName = trim((string)($resolved['pharmacy_name'] ?? 'Unknown Pharmacy'));
    $invNo = trim((string)($resolved['inv_no'] ?? ''));
    $dateStr = trim((string)($resolved['date'] ?? ''));
    $dueDateStr = trim((string)($resolved['due_date'] ?? ''));
    $amount = round((float)($resolved['amount'] ?? 0.0), 2);
    $entryMonth = agingParseMonth($resolved['entry_month'] ?? ($dueDateStr !== '' ? substr($dueDateStr, 0, 7) : null));
    $entryMonthLabel = $entryMonth !== null ? agingFormatMonthLabel($entryMonth) : '';

    $amountFormatted = '$' . number_format($amount, 2);
    $detailsParts = [];
    if ($invNo !== '') {
        $detailsParts[] = $invNo;
    }
    if ($dateStr !== '') {
        $detailsParts[] = $dateStr;
    }
    if ($dueDateStr !== '') {
        $detailsParts[] = 'due ' . $dueDateStr;
    }
    $detailsParts[] = $amountFormatted;

    $idPrefix = $trackerId > 0 ? " #{$trackerId}" : '';
    $movedSuffix = $entryMonthLabel !== '' ? " -> {$entryMonthLabel} Aging Report" : ' -> Aging Report';

    $message = "{$actorName} fixed unreadable upload{$idPrefix}: {$pharmacyName} (" . implode(', ', $detailsParts) . "){$movedSuffix}.";
    $linkParams = [];
    if ($entryMonth !== null) {
        $linkParams['month'] = $entryMonth;
    }
    if ($trackerId > 0) {
        $linkParams['highlight_tracker'] = (string)$trackerId;
    }
    if ($invNo !== '') {
        $linkParams['inv_no'] = $invNo;
    }
    if ($pharmacyName !== '') {
        $linkParams['pharmacy'] = mb_substr($pharmacyName, 0, 80);
    }
    $agingLink = \Mdash\Services\NotificationService::buildSafeLink('/aging', $linkParams);

    return [
        'type'       => 'aging_review_resolved',
        'title'      => mb_substr('Unreadable Upload Fixed (Aging Report)', 0, 255),
        'message'    => mb_substr($message, 0, 255),
        'created_by' => mb_substr($actorName, 0, 255),
        'links'      => [
            'ADMIN'      => $agingLink,
            'ACCOUNTING' => $agingLink,
        ],
    ];
}

/**
 * Insert in-app notifications for ADMIN and ACCOUNTING users (excluding the acting user)
 * when an unreadable upload is resolved in the Aging Report module.
 * Returns the number of notifications created.
 */
function agingSendReviewResolvedNotifications(mysqli $conn, array $resolved, array $actor): int
{
    if (!agingHasTable($conn, 'notifications') || !agingHasTable($conn, 'user')) {
        return 0;
    }

    $payload = agingBuildReviewResolvedNotificationPayload($resolved, $actor);
    $actorId = (int)($actor['id'] ?? 0);

    if ($actorId > 0) {
        $userStmt = $conn->prepare("
            SELECT emp_id, emp_type
            FROM user
            WHERE UPPER(TRIM(emp_type)) IN ('ADMIN', 'ACCOUNTING')
              AND emp_id != ?
        ");
        if (!$userStmt) {
            return 0;
        }
        $userStmt->bind_param('i', $actorId);
    } else {
        $userStmt = $conn->prepare("
            SELECT emp_id, emp_type
            FROM user
            WHERE UPPER(TRIM(emp_type)) IN ('ADMIN', 'ACCOUNTING')
        ");
        if (!$userStmt) {
            return 0;
        }
    }

    if (!$userStmt->execute()) {
        $userStmt->close();
        return 0;
    }

    $usersRes = $userStmt->get_result();
    $recipients = [];
    while ($u = $usersRes->fetch_assoc()) {
        $recipients[] = $u;
    }
    $userStmt->close();

    if (empty($recipients)) {
        return 0;
    }

    $insStmt = $conn->prepare("
        INSERT INTO notifications
            (user_id, type, title, message, link, created_by, date, is_read)
        VALUES
            (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), 0)
    ");
    if (!$insStmt) {
        return 0;
    }

    $sentCount = 0;
    foreach ($recipients as $rec) {
        $recipientId = (int)($rec['emp_id'] ?? 0);
        if ($recipientId <= 0) {
            continue;
        }
        $roleUpper = strtoupper(trim((string)($rec['emp_type'] ?? '')));
        $link = $payload['links'][$roleUpper] ?? $payload['links']['ACCOUNTING'];
        $linkClean = mb_substr($link, 0, 255);

        $insStmt->bind_param(
            'isssss',
            $recipientId,
            $payload['type'],
            $payload['title'],
            $payload['message'],
            $linkClean,
            $payload['created_by']
        );
        if (@$insStmt->execute()) {
            $sentCount++;
        }
    }
    $insStmt->close();

    return $sentCount;
}


import React, { useState } from 'react';
import {
  AlertTriangle,
  CheckCircle2,
  Download,
  FileSpreadsheet,
  Upload,
} from 'lucide-react';
import { paymentService } from '../../services';
import { useToast } from '../../context/ToastContext';
import { Modal } from '../../components/Modal';
import { triggerPaymentGateLockEvent } from './PaymentSecurityGate';
import { CardValidationPill } from './components/CardValidationBadge';
import type { CustomerRow, ImportPreviewRow } from '../../types';

interface ImportPaymentModalProps {
  open: boolean;
  onClose: () => void;
  customers: CustomerRow[];
  defaultCustomerId?: number;
  onImported: () => void;
}

export const ImportPaymentModal: React.FC<ImportPaymentModalProps> = ({
  open,
  onClose,
  customers,
  defaultCustomerId = 0,
  onImported,
}) => {
  const { notify } = useToast();
  const [file, setFile] = useState<File | null>(null);
  const [parsing, setParsing] = useState(false);
  const [committing, setCommitting] = useState(false);
  const [parseError, setParseError] = useState('');
  const [rows, setRows] = useState<ImportPreviewRow[]>([]);
  const [selected, setSelected] = useState<Record<number, boolean>>({});
  const [importResult, setImportResult] = useState<{
    imported_count: number;
    skipped_count: number;
    errors: string[];
  } | null>(null);

  const resetState = () => {
    setFile(null);
    setParseError('');
    setRows([]);
    setSelected({});
    setImportResult(null);
  };

  const handleClose = () => {
    if (parsing || committing) return;
    resetState();
    onClose();
  };

  const handleParse = async (targetFile: File) => {
    setFile(targetFile);
    setParsing(true);
    setParseError('');
    setImportResult(null);
    try {
      const res = await paymentService.parseImport(targetFile, defaultCustomerId);
      const parsed = res?.data?.rows || [];
      setRows(parsed);
      const selMap: Record<number, boolean> = {};
      parsed.forEach((r) => {
        const cardOk = r.modeofpayment !== 'CREDIT CARD' || (r.card_is_valid !== false && !r.card_validation_error);
        selMap[r.row_index] = r.customer_id > 0 && cardOk;
      });
      setSelected(selMap);
      notify(`Parsed ${parsed.length} payment record(s). Review and confirm import.`, 'info');
    } catch (err: any) {
      if (err?.status === 423) triggerPaymentGateLockEvent();
      const errMsg = err?.message || 'Unable to parse uploaded file.';
      setRows([]);
      setParseError(errMsg);
      notify(errMsg, 'error');
    } finally {
      setParsing(false);
    }
  };

  const updateRowCustomer = (rowIndex: number, customerId: number) => {
    const cust = customers.find((c) => Number(c.customer_id) === customerId);
    setRows((prev) =>
      prev.map((r) =>
        r.row_index === rowIndex
          ? {
              ...r,
              customer_id: customerId,
              customer_name: cust?.customer_name || '',
              warnings: r.warnings.filter((w) => !w.includes('Customer not auto-matched')),
              valid: customerId > 0 && (r.modeofpayment !== 'CREDIT CARD' || (r.card_is_valid !== false && !r.card_validation_error)),
            }
          : r
      )
    );
    if (customerId > 0) {
      const targetRow = rows.find((r) => r.row_index === rowIndex);
      const cardOk = !targetRow || targetRow.modeofpayment !== 'CREDIT CARD' || (targetRow.card_is_valid !== false && !targetRow.card_validation_error);
      if (cardOk) {
        setSelected((prev) => ({ ...prev, [rowIndex]: true }));
      }
    }
  };

  const handleCommit = async () => {
    const picked = rows.filter((r) => selected[r.row_index]);
    if (!picked.length) {
      notify('Select at least one valid row to import.', 'warning');
      return;
    }
    const missingCustomer = picked.find((r) => !r.customer_id);
    if (missingCustomer) {
      notify(`Row #${missingCustomer.row_index} needs a Customer selected before importing.`, 'warning');
      return;
    }

    setCommitting(true);
    try {
      const res = await paymentService.commitImport(picked);
      if (res?.success && res.data) {
        setImportResult(res.data);
        notify(
          `Imported ${res.data.imported_count} method(s)` +
            (res.data.skipped_count > 0 ? ` (${res.data.skipped_count} skipped)` : ''),
          res.data.imported_count > 0 ? 'success' : 'warning'
        );
        if (res.data.imported_count > 0) {
          onImported();
        }
      }
    } catch (err: any) {
      if (err?.status === 423) triggerPaymentGateLockEvent();
      notify(err?.message || 'Import failed.', 'error');
    } finally {
      setCommitting(false);
    }
  };

  const selectedCount = rows.filter((r) => selected[r.row_index]).length;

  return (
    <Modal
      open={open}
      onClose={handleClose}
      title="Import CC / ACH Information"
      subtitle="Upload an Authorization PDF, CSV, or Excel (.xlsx) file to preview and encrypt into the Payment Vault"
      icon={<Upload />}
      tone="indigo"
      size="xl"
      footer={
        <>
          <a
            href={paymentService.importTemplateUrl()}
            className="cust-btn cust-btn--export mr-auto"
          >
            <Download /> CSV Template
          </a>
          <button type="button" onClick={handleClose} disabled={parsing || committing} className="cust-btn cust-btn--secondary">
            Close
          </button>
          {rows.length > 0 && (
            <button
              type="button"
              disabled={committing || selectedCount === 0}
              onClick={handleCommit}
              className="cust-btn cust-btn--primary"
            >
              <CheckCircle2 />
              <span>{committing ? 'Importing...' : `Import ${selectedCount} Selected`}</span>
            </button>
          )}
        </>
      }
    >
      <div className="space-y-4">
        <label className="pay-import-dropzone">
          <FileSpreadsheet className="w-7 h-7 text-indigo-500" />
          <div className="text-sm font-semibold text-slate-800 dark:text-slate-100">
            {parsing
              ? 'Parsing CC / ACH file...'
              : file
                ? `Selected: ${file.name} (click to choose another)`
                : 'Click to upload CC/ACH Authorization PDF, CSV, or Excel (.xlsx)'}
          </div>
          <div className="text-xs text-slate-500 dark:text-slate-400">
            Supports MGP CC/ACH Authorization PDFs, tabular PDFs, and bulk CSV / XLSX spreadsheets
          </div>
          <input
            type="file"
            accept=".pdf,.csv,.xlsx,application/pdf,text/csv"
            className="hidden"
            disabled={parsing || committing}
            onChange={(e) => {
              const f = e.target.files?.[0];
              if (f) handleParse(f);
            }}
          />
        </label>

        {parseError && (
          <div className="rounded-xl border border-rose-200 dark:border-rose-800/70 bg-rose-50 dark:bg-rose-950/40 px-4 py-3 text-xs text-rose-800 dark:text-rose-200 flex items-start gap-2.5">
            <AlertTriangle className="w-4 h-4 text-rose-600 dark:text-rose-400 shrink-0 mt-0.5" />
            <div className="space-y-1">
              <div className="font-bold">Could not detect fields to import: {parseError}</div>
              <div className="text-[11px] opacity-90">
                No records were staged so the Import button is hidden until valid rows are parsed. Scanned/image-only PDFs cannot be read automatically—please upload a text-selectable MGP CC/ACH PDF or use the CSV Template / Excel (.xlsx) format.
              </div>
            </div>
          </div>
        )}

        {importResult && (
          <div className="pay-auth-success space-y-1">
            <div className="font-bold text-sm text-emerald-800 dark:text-emerald-200">
              Import Summary: {importResult.imported_count} imported · {importResult.skipped_count} skipped
            </div>
            {importResult.errors?.length > 0 && (
              <ul className="text-xs text-amber-700 dark:text-amber-300 list-disc pl-4">
                {importResult.errors.map((err, i) => (
                  <li key={i}>{err}</li>
                ))}
              </ul>
            )}
          </div>
        )}

        {rows.length > 0 && (
          <div className="cust-table-scroll erp-scroll-thin">
            <table className="cust-table">
              <thead>
                <tr className="cust-col-row">
                  <th style={{ width: 36 }}>
                    <input
                      type="checkbox"
                      checked={rows.length > 0 && selectedCount === rows.length}
                      onChange={(e) => {
                        const next: Record<number, boolean> = {};
                        rows.forEach((r) => {
                          next[r.row_index] = e.target.checked;
                        });
                        setSelected(next);
                      }}
                      aria-label="Select all rows"
                    />
                  </th>
                  <th>Customer / Pharmacy</th>
                  <th>MOP / Terms</th>
                  <th>Card / Bank Details</th>
                  <th>Account / Exp</th>
                  <th>Warnings</th>
                </tr>
              </thead>
              <tbody>
                {rows.map((r) => (
                  <tr key={r.row_index}>
                    <td>
                      <input
                        type="checkbox"
                        checked={Boolean(selected[r.row_index])}
                        onChange={(e) =>
                          setSelected((prev) => ({ ...prev, [r.row_index]: e.target.checked }))
                        }
                      />
                    </td>
                    <td>
                      <select
                        value={r.customer_id || ''}
                        onChange={(e) => updateRowCustomer(r.row_index, Number(e.target.value))}
                        className="cust-select"
                        style={{ maxWidth: 230 }}
                      >
                        <option value="">-- Select Customer --</option>
                        {customers.map((c) => (
                          <option key={c.customer_id} value={c.customer_id}>
                            {c.customer_name} {c.customer_no ? `(${c.customer_no})` : ''}
                          </option>
                        ))}
                      </select>
                    </td>
                    <td>
                      <div className="text-xs font-semibold">{r.modeofpayment}</div>
                      <div className="text-[11px] text-slate-500">{r.payment_terms} · {r.status}</div>
                    </td>
                    <td>
                      <div className="text-xs font-semibold">
                        {r.card_name || r.bank_name || r.name_on_bank || '—'}
                      </div>
                      {r.modeofpayment === 'CREDIT CARD' && (
                        <div className="mt-1 flex flex-wrap items-center gap-1">
                          <CardValidationPill
                            brand={r.card_brand}
                            isValid={r.card_is_valid}
                            isTest={r.card_is_test}
                            riskLevel={r.card_risk_level}
                            cardType={r.card_type}
                          />
                          {r.card_issuer && (
                            <span className="text-[10px] text-slate-500 truncate max-w-[160px]" title={r.card_issuer}>
                              {r.card_issuer}
                            </span>
                          )}
                        </div>
                      )}
                      {r.routing_number && (
                        <div className="text-[11px] cust-mono text-slate-500">Routing: {r.routing_number}</div>
                      )}
                    </td>
                    <td>
                      <div className="cust-mono text-xs">•••• {r.last4 || 'XXXX'}</div>
                      {r.expiration && (
                        <div className="text-[11px] cust-mono text-slate-500">Exp: {r.expiration}</div>
                      )}
                    </td>
                    <td>
                      {r.warnings.length > 0 ? (
                        <div className="flex items-start gap-1 text-xs text-amber-600 dark:text-amber-400">
                          <AlertTriangle className="w-3.5 h-3.5 shrink-0 mt-0.5" />
                          <span>{r.warnings.join('; ')}</span>
                        </div>
                      ) : (
                        <span className="text-xs text-emerald-600 dark:text-emerald-400 font-semibold">Ready</span>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </div>
    </Modal>
  );
};

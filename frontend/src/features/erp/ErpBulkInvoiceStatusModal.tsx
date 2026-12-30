import React, { useEffect, useMemo, useState } from 'react';
import {
  AlertTriangle,
  CheckCircle2,
  ClipboardList,
  Loader2,
  Search,
  ShieldCheck,
  XCircle,
} from 'lucide-react';
import { erpService } from '../../services';
import { fmtMoney, todayYmd } from '../../lib/format';
import { useToast } from '../../context/ToastContext';
import { Modal } from '../../components/Modal';
import { StatusBadge } from '../../components/StatusBadge';

type BulkTargetStatus = 'Paid' | 'Cancelled';

interface PreviewRow {
  input: string;
  classification: 'ready' | 'skip' | 'blocked' | 'not_found' | 'duplicate';
  reason: string;
  invoice_id: number;
  invoice_no: string;
  customer_id: number;
  customer_name: string;
  source_so_code: string;
  invoice_date: string;
  total_amount: number;
  balance_due: number;
  current_status: string;
  tracker_id: number;
  candidates: Array<{
    input: string;
    classification: 'ready' | 'skip' | 'blocked' | 'not_found' | 'duplicate';
    reason: string;
    invoice_id: number;
    invoice_no: string;
    customer_id: number;
    customer_name: string;
    source_so_code: string;
    invoice_date: string;
    total_amount: number;
    balance_due: number;
    current_status: string;
    tracker_id: number;
  }>;
}

interface BulkResult {
  batch_id: string;
  target_status: BulkTargetStatus;
  updated: Array<{
    invoice_id: number;
    invoice_no: string;
    previous_status: string;
    new_status: string;
    total_amount: number;
  }>;
  skipped: Array<{ invoice_id: number; invoice_no: string; reason: string }>;
  failed: Array<{ invoice_id: number; invoice_no: string; reason: string }>;
  counts: { updated: number; skipped: number; failed: number };
}

interface ErpBulkInvoiceStatusModalProps {
  open: boolean;
  initialTargetStatus: BulkTargetStatus;
  initialInvoiceIds: number[];
  onClose: () => void;
  onCompleted: () => void;
}

export const ErpBulkInvoiceStatusModal: React.FC<ErpBulkInvoiceStatusModalProps> = ({
  open,
  initialTargetStatus,
  initialInvoiceIds,
  onClose,
  onCompleted,
}) => {
  const { notify } = useToast();
  const [targetStatus, setTargetStatus] = useState<BulkTargetStatus>(initialTargetStatus);
  const [seedIds, setSeedIds] = useState<number[]>(initialInvoiceIds);
  const [nosText, setNosText] = useState('');
  const [previewRows, setPreviewRows] = useState<PreviewRow[] | null>(null);
  const [pickedDuplicates, setPickedDuplicates] = useState<Record<number, number>>({});
  const [checkedIds, setCheckedIds] = useState<Record<number, boolean>>({});
  const [paymentMethod, setPaymentMethod] = useState('Verified Paid');
  const [paidDate, setPaidDate] = useState(todayYmd());
  const [paymentRef, setPaymentRef] = useState('');
  const [notes, setNotes] = useState('');
  const [cancelReason, setCancelReason] = useState('Cancelled per physical invoice review');
  const [previewBusy, setPreviewBusy] = useState(false);
  const [commitBusy, setCommitBusy] = useState(false);
  const [result, setResult] = useState<BulkResult | null>(null);

  const runPreview = async (nextTarget: BulkTargetStatus, ids: number[], rawNos: string) => {
    if (!ids.length && !rawNos.trim()) {
      setPreviewRows(null);
      setCheckedIds({});
      setPickedDuplicates({});
      return;
    }
    setPreviewBusy(true);
    try {
      const res = await erpService.previewBulkInvoiceStatus({
        target_status: nextTarget,
        invoice_ids: ids,
        invoice_nos_text: rawNos,
      });
      if (res?.success && res.data) {
        const rows = res.data.rows || [];
        setPreviewRows(rows);
        setPickedDuplicates({});
        const initChecked: Record<number, boolean> = {};
        rows.forEach((r) => {
          if (r.classification === 'ready' && r.invoice_id > 0) {
            initChecked[r.invoice_id] = true;
          }
        });
        setCheckedIds(initChecked);
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to preview invoices.', 'error');
    } finally {
      setPreviewBusy(false);
    }
  };

  useEffect(() => {
    if (!open) return;
    setTargetStatus(initialTargetStatus);
    setSeedIds(initialInvoiceIds);
    setNosText('');
    setPaymentMethod('Verified Paid');
    setPaidDate(todayYmd());
    setPaymentRef('');
    setNotes('');
    setCancelReason('Cancelled per physical invoice review');
    setResult(null);
    if (initialInvoiceIds.length > 0) {
      void runPreview(initialTargetStatus, initialInvoiceIds, '');
    } else {
      setPreviewRows(null);
      setCheckedIds({});
      setPickedDuplicates({});
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [open, initialTargetStatus, initialInvoiceIds]);

  const effectiveRows = useMemo(() => {
    if (!previewRows) return [];
    return previewRows.map((row, idx) => {
      if (row.classification === 'duplicate' && pickedDuplicates[idx]) {
        const picked = row.candidates.find((c) => c.invoice_id === pickedDuplicates[idx]);
        if (picked) {
          return { ...picked, input: row.input, candidates: row.candidates, originalIdx: idx, wasDuplicate: true };
        }
      }
      return { ...row, originalIdx: idx, wasDuplicate: false };
    });
  }, [previewRows, pickedDuplicates]);

  const counts = useMemo(() => {
    const c = { ready: 0, skip: 0, blocked: 0, not_found: 0, duplicate: 0 };
    effectiveRows.forEach((r) => {
      c[r.classification] = (c[r.classification] || 0) + 1;
    });
    return c;
  }, [effectiveRows]);

  const selectedInvoiceIds = useMemo(() => {
    const set = new Set<number>();
    effectiveRows.forEach((r) => {
      if (r.classification === 'ready' && r.invoice_id > 0 && checkedIds[r.invoice_id]) {
        set.add(r.invoice_id);
      }
    });
    return Array.from(set);
  }, [effectiveRows, checkedIds]);

  const selectedTotal = useMemo(() => {
    const idSet = new Set(selectedInvoiceIds);
    return effectiveRows.reduce((sum, r) => (idSet.has(r.invoice_id) ? sum + Number(r.total_amount || 0) : sum), 0);
  }, [effectiveRows, selectedInvoiceIds]);

  const handleSwitchTarget = (next: BulkTargetStatus) => {
    if (next === targetStatus || commitBusy) return;
    setTargetStatus(next);
    if (seedIds.length > 0 || nosText.trim()) {
      void runPreview(next, seedIds, nosText);
    }
  };

  const handleApply = async () => {
    if (!selectedInvoiceIds.length) {
      notify('Select at least one ready invoice to update.', 'warning');
      return;
    }
    if (targetStatus === 'Cancelled' && !cancelReason.trim()) {
      notify('Please enter a cancellation reason.', 'warning');
      return;
    }
    setCommitBusy(true);
    try {
      const res = await erpService.bulkUpdateInvoiceStatus({
        target_status: targetStatus,
        invoice_ids: selectedInvoiceIds,
        payment_method: targetStatus === 'Paid' ? paymentMethod : undefined,
        paid_date: targetStatus === 'Paid' ? paidDate : undefined,
        payment_ref: targetStatus === 'Paid' ? paymentRef.trim() : undefined,
        notes: targetStatus === 'Paid' ? notes.trim() : undefined,
        reason: targetStatus === 'Cancelled' ? cancelReason.trim() : undefined,
        send_email: false,
      });
      if (res?.success && res.data) {
        setResult(res.data);
        const { updated, failed } = res.data.counts;
        notify(
          res.message || `Updated ${updated} invoice(s) to ${targetStatus}.`,
          failed > 0 ? 'warning' : 'success'
        );
        onCompleted();
      }
    } catch (err: any) {
      notify(err?.message || 'Bulk update failed.', 'error');
    } finally {
      setCommitBusy(false);
    }
  };

  const badgeForClass = (cls: PreviewRow['classification']) => {
    switch (cls) {
      case 'ready':
        return (
          <span className={`cust-status-pill ${targetStatus === 'Paid' ? 'cust-status-pill--active' : 'cust-status-pill--inactive'}`}>
            Ready
          </span>
        );
      case 'skip':
        return <span className="cust-status-pill cust-status-pill--unset">Skip</span>;
      case 'blocked':
        return <span className="cust-status-pill cust-status-pill--pending">Blocked</span>;
      case 'duplicate':
        return <span className="cust-status-pill cust-status-pill--info">Duplicate #</span>;
      default:
        return <span className="cust-status-pill cust-status-pill--inactive">Not Found</span>;
    }
  };

  const readyRows = effectiveRows.filter((r) => r.classification === 'ready' && r.invoice_id > 0);
  const allReadyChecked = readyRows.length > 0 && readyRows.every((r) => Boolean(checkedIds[r.invoice_id]));

  return (
    <Modal
      open={open}
      onClose={() => !commitBusy && onClose()}
      title="Bulk Update Invoice Status"
      subtitle="Update existing imported invoices to canonical Paid or Cancelled from physical invoice records"
      icon={targetStatus === 'Paid' ? <CheckCircle2 /> : <XCircle />}
      tone={targetStatus === 'Paid' ? 'teal' : 'rose'}
      size="lg"
      footer={
        result ? (
          <button type="button" onClick={onClose} className="cust-btn cust-btn--primary">
            Done
          </button>
        ) : (
          <>
            <button
              type="button"
              disabled={commitBusy}
              onClick={onClose}
              className="cust-btn cust-btn--secondary"
            >
              Cancel
            </button>
            <button
              type="button"
              disabled={commitBusy || previewBusy || selectedInvoiceIds.length === 0}
              onClick={handleApply}
              className={`cust-btn ${targetStatus === 'Paid' ? 'cust-btn--teal' : 'cust-btn--danger'}`}
            >
              {commitBusy ? <Loader2 className="animate-spin" /> : targetStatus === 'Paid' ? <CheckCircle2 /> : <XCircle />}
              <span>
                {commitBusy
                  ? 'Updating...'
                  : targetStatus === 'Paid'
                    ? `Mark ${selectedInvoiceIds.length} Paid`
                    : `Cancel ${selectedInvoiceIds.length} Invoice${selectedInvoiceIds.length === 1 ? '' : 's'}`}
              </span>
            </button>
          </>
        )
      }
    >
      {result ? (
        <div className="space-y-4">
          <div className="grid grid-cols-3 gap-3">
            <div className="cust-modal-panel erp-modal-panel--flush text-center py-3">
              <div className="text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">Updated</div>
              <div className="text-2xl font-bold text-emerald-700 dark:text-emerald-300 mt-1">{result.counts.updated}</div>
            </div>
            <div className="cust-modal-panel erp-modal-panel--flush text-center py-3">
              <div className="text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">Skipped</div>
              <div className="text-2xl font-bold text-slate-600 dark:text-slate-300 mt-1">{result.counts.skipped}</div>
            </div>
            <div className="cust-modal-panel erp-modal-panel--flush text-center py-3">
              <div className="text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">Failed</div>
              <div className="text-2xl font-bold text-rose-600 dark:text-rose-400 mt-1">{result.counts.failed}</div>
            </div>
          </div>

          <div className="cust-info-banner text-xs">
            <ShieldCheck className="w-4 h-4 shrink-0" />
            <span>
              Batch reference: <strong>{result.batch_id}</strong> · Target status: <strong>{result.target_status}</strong>
            </span>
          </div>

          {result.updated.length > 0 && (
            <div className="cust-modal-panel erp-modal-panel--flush">
              <div className="cust-modal-section-label">Updated Invoices ({result.updated.length})</div>
              <div className="max-h-40 overflow-y-auto divide-y divide-slate-200/70 dark:divide-slate-700/60 text-xs">
                {result.updated.map((u) => (
                  <div key={u.invoice_id} className="flex items-center justify-between py-1.5 px-1">
                    <span className="font-semibold text-slate-800 dark:text-slate-100">{u.invoice_no}</span>
                    <span className="text-slate-500 dark:text-slate-400">
                      {u.previous_status} → <strong className="text-emerald-700 dark:text-emerald-300">{u.new_status}</strong>
                    </span>
                    <span className="cust-num font-semibold">{fmtMoney(u.total_amount)}</span>
                  </div>
                ))}
              </div>
            </div>
          )}

          {(result.skipped.length > 0 || result.failed.length > 0) && (
            <div className="cust-modal-panel erp-modal-panel--flush">
              <div className="cust-modal-section-label">Skipped / Failed Details</div>
              <div className="max-h-40 overflow-y-auto divide-y divide-slate-200/70 dark:divide-slate-700/60 text-xs">
                {result.skipped.map((s, i) => (
                  <div key={`s-${i}`} className="flex items-center justify-between gap-3 py-1.5 px-1">
                    <span className="font-semibold">{s.invoice_no}</span>
                    <span className="text-slate-500 dark:text-slate-400 truncate">{s.reason}</span>
                  </div>
                ))}
                {result.failed.map((f, i) => (
                  <div key={`f-${i}`} className="flex items-center justify-between gap-3 py-1.5 px-1 text-rose-600 dark:text-rose-400">
                    <span className="font-semibold">{f.invoice_no}</span>
                    <span className="truncate">{f.reason}</span>
                  </div>
                ))}
              </div>
            </div>
          )}
        </div>
      ) : (
        <div className="space-y-4">
          {/* Target Status Selector */}
          <div className="flex flex-wrap items-center justify-between gap-3">
            <div className="inline-flex rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-100/70 dark:bg-slate-800/70 p-1 gap-1">
              <button
                type="button"
                onClick={() => handleSwitchTarget('Paid')}
                className={`inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold transition ${
                  targetStatus === 'Paid'
                    ? 'bg-teal-600 text-white shadow-sm'
                    : 'text-slate-600 dark:text-slate-300 hover:bg-white/60 dark:hover:bg-slate-700/60'
                }`}
              >
                <CheckCircle2 className="w-3.5 h-3.5" /> Mark as Paid
              </button>
              <button
                type="button"
                onClick={() => handleSwitchTarget('Cancelled')}
                className={`inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold transition ${
                  targetStatus === 'Cancelled'
                    ? 'bg-rose-600 text-white shadow-sm'
                    : 'text-slate-600 dark:text-slate-300 hover:bg-white/60 dark:hover:bg-slate-700/60'
                }`}
              >
                <XCircle className="w-3.5 h-3.5" /> Mark as Cancelled
              </button>
            </div>
            {seedIds.length > 0 && (
              <div className="inline-flex items-center gap-2 text-xs">
                <span className="cust-status-pill cust-status-pill--info">
                  {seedIds.length} selected from table
                </span>
                <button
                  type="button"
                  onClick={() => {
                    setSeedIds([]);
                    if (nosText.trim()) {
                      void runPreview(targetStatus, [], nosText);
                    } else {
                      setPreviewRows(null);
                      setCheckedIds({});
                    }
                  }}
                  className="text-slate-500 hover:text-slate-800 dark:hover:text-slate-200 underline"
                >
                  Clear
                </button>
              </div>
            )}
          </div>

          {/* Physical Invoice # Lookup */}
          <div className="cust-modal-panel erp-modal-panel--flush space-y-2.5">
            <div className="flex items-center justify-between gap-2">
              <label className="cust-modal-section-label !mb-0 flex items-center gap-1.5" htmlFor="bulk-inv-nos-input">
                <ClipboardList className="w-3.5 h-3.5" /> Lookup Invoice Numbers (optional)
              </label>
              <span className="text-[11px] text-slate-500 dark:text-slate-400">One per line or comma-separated</span>
            </div>
            <div className="flex flex-col sm:flex-row gap-2">
              <textarea
                id="bulk-inv-nos-input"
                rows={2}
                value={nosText}
                onChange={(e) => setNosText(e.target.value)}
                placeholder="e.g., CINV-1042, #12345, INV-8891..."
                className="cust-input erp-textarea flex-1 text-xs"
              />
              <button
                type="button"
                disabled={previewBusy || (!seedIds.length && !nosText.trim())}
                onClick={() => void runPreview(targetStatus, seedIds, nosText)}
                className="cust-btn cust-btn--secondary sm:self-end shrink-0"
              >
                {previewBusy ? <Loader2 className="animate-spin" /> : <Search />}
                <span>Match &amp; Preview</span>
              </button>
            </div>
          </div>

          {/* Batch Details */}
          <div className="cust-modal-panel erp-modal-panel--flush space-y-3">
            <div className="cust-modal-section-label">
              {targetStatus === 'Paid' ? 'Paid Details (Applied to Selected Rows)' : 'Cancellation Details'}
            </div>
            {targetStatus === 'Paid' ? (
              <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <div>
                  <label className="cust-label" htmlFor="bulk-pay-method">Payment Method</label>
                  <select
                    id="bulk-pay-method"
                    value={paymentMethod}
                    onChange={(e) => setPaymentMethod(e.target.value)}
                    className="cust-select erp-select-full"
                  >
                    <option value="Verified Paid">Verified Paid</option>
                    <option value="ACH">ACH</option>
                    <option value="CREDIT CARD">CREDIT CARD</option>
                    <option value="CHEQUE">CHEQUE</option>
                    <option value="ACH CHEQUE">ACH CHEQUE</option>
                    <option value="COD">COD</option>
                    <option value="WEBSITE">WEBSITE</option>
                    <option value="PAYLINK">PAYLINK</option>
                  </select>
                </div>
                <div>
                  <label className="cust-label" htmlFor="bulk-paid-date">Paid Date</label>
                  <input
                    id="bulk-paid-date"
                    type="date"
                    value={paidDate}
                    onChange={(e) => setPaidDate(e.target.value)}
                    className="cust-input"
                  />
                </div>
                <div>
                  <label className="cust-label" htmlFor="bulk-pay-ref">Reference # (Optional)</label>
                  <input
                    id="bulk-pay-ref"
                    type="text"
                    value={paymentRef}
                    onChange={(e) => setPaymentRef(e.target.value)}
                    placeholder="e.g., Legacy batch / Check #"
                    className="cust-input"
                  />
                </div>
                <div className="sm:col-span-3">
                  <label className="cust-label" htmlFor="bulk-pay-notes">Notes (Optional)</label>
                  <input
                    id="bulk-pay-notes"
                    type="text"
                    value={notes}
                    onChange={(e) => setNotes(e.target.value)}
                    placeholder="e.g., Verified against physical paid invoice folder"
                    className="cust-input"
                  />
                </div>
                <div className="sm:col-span-3 cust-info-banner text-xs !py-2">
                  <ShieldCheck className="w-4 h-4 shrink-0" />
                  <span>
                    Uses canonical <strong>PAID</strong> status, syncs to Main Tracker &amp; Process Tracker, and <strong>does not</strong> email customers.
                  </span>
                </div>
              </div>
            ) : (
              <div className="space-y-2">
                <div>
                  <label className="cust-label" htmlFor="bulk-cancel-reason">
                    Cancellation Reason <span className="cust-req">*</span>
                  </label>
                  <input
                    id="bulk-cancel-reason"
                    type="text"
                    value={cancelReason}
                    onChange={(e) => setCancelReason(e.target.value)}
                    placeholder="e.g., Cancelled per physical invoice review"
                    className="cust-input"
                  />
                </div>
                <div className="cust-info-banner text-xs !py-2">
                  <AlertTriangle className="w-4 h-4 shrink-0" />
                  <span>
                    Cancels selected invoices and automatically syncs linked Sales Orders and Main Tracker rows.
                  </span>
                </div>
              </div>
            )}
          </div>

          {/* Preview Results */}
          {previewBusy ? (
            <div className="flex items-center justify-center gap-2 py-8 text-sm text-slate-500">
              <Loader2 className="w-4 h-4 animate-spin" /> Matching invoices...
            </div>
          ) : effectiveRows.length > 0 ? (
            <div className="cust-modal-panel erp-modal-panel--flush space-y-2.5">
              <div className="flex flex-wrap items-center justify-between gap-2">
                <div className="flex flex-wrap items-center gap-2 text-xs">
                  <span className="cust-modal-section-label !mb-0">Preview ({effectiveRows.length})</span>
                  <span className="cust-status-pill cust-status-pill--active">{counts.ready} Ready</span>
                  {counts.skip > 0 && <span className="cust-status-pill cust-status-pill--unset">{counts.skip} Skip</span>}
                  {counts.blocked > 0 && <span className="cust-status-pill cust-status-pill--pending">{counts.blocked} Blocked</span>}
                  {counts.duplicate > 0 && <span className="cust-status-pill cust-status-pill--info">{counts.duplicate} Duplicate</span>}
                  {counts.not_found > 0 && <span className="cust-status-pill cust-status-pill--inactive">{counts.not_found} Not Found</span>}
                </div>
                {selectedInvoiceIds.length > 0 && (
                  <span className="text-xs font-semibold text-slate-700 dark:text-slate-200 cust-num">
                    Selected: {selectedInvoiceIds.length} ({fmtMoney(selectedTotal)})
                  </span>
                )}
              </div>

              <div className="max-h-64 overflow-auto border border-slate-200/80 dark:border-slate-700/70 rounded-xl">
                <table className="cust-table text-xs">
                  <thead>
                    <tr className="cust-col-row">
                      <th className="w-9">
                        <input
                          type="checkbox"
                          checked={allReadyChecked}
                          disabled={readyRows.length === 0}
                          onChange={(e) => {
                            const next: Record<number, boolean> = { ...checkedIds };
                            readyRows.forEach((r) => {
                              next[r.invoice_id] = e.target.checked;
                            });
                            setCheckedIds(next);
                          }}
                          aria-label="Select all ready invoices"
                        />
                      </th>
                      <th>Invoice #</th>
                      <th>Customer</th>
                      <th className="cust-right">Total</th>
                      <th>Status</th>
                      <th>Result</th>
                    </tr>
                  </thead>
                  <tbody>
                    {effectiveRows.map((row, idx) => {
                      const isReady = row.classification === 'ready' && row.invoice_id > 0;
                      return (
                        <tr key={`${row.input}-${row.invoice_id}-${idx}`}>
                          <td>
                            <input
                              type="checkbox"
                              checked={isReady && Boolean(checkedIds[row.invoice_id])}
                              disabled={!isReady}
                              onChange={(e) =>
                                setCheckedIds((prev) => ({
                                  ...prev,
                                  [row.invoice_id]: e.target.checked,
                                }))
                              }
                              aria-label={`Select ${row.invoice_no}`}
                            />
                          </td>
                          <td>
                            <span className="cust-no-chip">{row.invoice_no || row.input}</span>
                          </td>
                          <td>
                            {row.classification === 'duplicate' ? (
                              <select
                                className="cust-select text-xs"
                                value={pickedDuplicates[row.originalIdx] || ''}
                                onChange={(e) => {
                                  const pickedId = Number(e.target.value);
                                  setPickedDuplicates((prev) => ({ ...prev, [row.originalIdx]: pickedId }));
                                  const cand = row.candidates.find((c) => c.invoice_id === pickedId);
                                  if (cand && cand.classification === 'ready') {
                                    setCheckedIds((prev) => ({ ...prev, [pickedId]: true }));
                                  }
                                }}
                              >
                                <option value="">Select matching customer...</option>
                                {row.candidates.map((c) => (
                                  <option key={c.invoice_id} value={c.invoice_id}>
                                    {c.customer_name} · {fmtMoney(c.total_amount)} ({c.current_status})
                                  </option>
                                ))}
                              </select>
                            ) : (
                              <span>{row.customer_name || '—'}</span>
                            )}
                          </td>
                          <td className="cust-right cust-num">
                            {row.invoice_id > 0 ? fmtMoney(row.total_amount) : '—'}
                          </td>
                          <td>
                            {row.current_status ? <StatusBadge status={row.current_status} /> : '—'}
                          </td>
                          <td>
                            <div className="flex flex-wrap items-center gap-1.5">
                              {badgeForClass(row.classification)}
                              <span className="text-[11px] text-slate-500 dark:text-slate-400">{row.reason}</span>
                            </div>
                          </td>
                        </tr>
                      );
                    })}
                  </tbody>
                </table>
              </div>
            </div>
          ) : (
            <div className="cust-empty-box text-xs py-6">
              Select rows in the Invoices table or paste invoice numbers above, then click <strong>Match &amp; Preview</strong>.
            </div>
          )}
        </div>
      )}
    </Modal>
  );
};

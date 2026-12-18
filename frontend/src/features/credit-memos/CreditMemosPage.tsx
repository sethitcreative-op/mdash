import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import {
  AlertTriangle,
  DollarSign,
  Download,
  FileCheck2,
  FileDown,
  FileSpreadsheet,
  FileText,
  Paperclip,
  Pencil,
  Plus,
  ReceiptText,
  RefreshCw,
  RotateCcw,
  Search,
  Trash2,
  Upload,
} from 'lucide-react';
import { creditMemoService, erpService } from '../../services';
import { fmtDate, fmtMoney } from '../../lib/format';
import { useAuth } from '../../context/AuthContext';
import { useToast } from '../../context/ToastContext';
import { Pagination } from '../../components/Pagination';
import { Modal } from '../../components/Modal';
import { StatusBadge } from '../../components/StatusBadge';
import { ErpDocumentViewerModal } from '../erp/ErpDocumentViewerModal';
import { canDeleteCreditMemo, canManageCreditMemos } from '../../types';
import type { CustomerRow } from '../../types';
import './credit-memos.css';

interface DeleteTarget {
  creditmemo_id: number;
  credit_no: string;
  pharmacy_name: string;
  date?: string;
  balance_credit?: string | number;
}

interface EditTarget {
  creditmemo_id: number;
  pharmacy_name: string;
  date: string;
  credit_no: string;
  balance_credit: string;
}

function getInitials(name?: string | null): string {
  const parts = String(name || '')
    .trim()
    .split(/\s+/)
    .filter(Boolean);
  if (!parts.length) return 'CM';
  if (parts.length === 1) return parts[0].slice(0, 2).toUpperCase();
  return `${parts[0][0]}${parts[1][0]}`.toUpperCase();
}

function parseBalance(val: unknown): number {
  const cleaned = String(val ?? '0').replace(/,/g, '').trim();
  const num = Number(cleaned);
  return Number.isFinite(num) ? num : 0;
}

export const CreditMemosPage: React.FC = () => {
  const { user } = useAuth();
  const { notify } = useToast();
  const [searchParams, setSearchParams] = useSearchParams();
  const canManage = canManageCreditMemos(user?.role);
  const canDelete = canDeleteCreditMemo(user?.role);
  const [q, setQ] = useState(() => searchParams.get('q') || '');
  const [page, setPage] = useState(1);
  const limit = 25;
  const [rows, setRows] = useState<any[]>([]);
  const [total, setTotal] = useState(0);
  const [loading, setLoading] = useState(true);
  const [customers, setCustomers] = useState<CustomerRow[]>([]);

  const [uploadOpen, setUploadOpen] = useState(false);
  const [custName, setCustName] = useState('');
  const [pdfFile, setPdfFile] = useState<File | null>(null);
  const [uploading, setUploading] = useState(false);

  const [editTarget, setEditTarget] = useState<EditTarget | null>(null);
  const [editIrFile, setEditIrFile] = useState<File | null>(null);
  const [savingEdit, setSavingEdit] = useState(false);

  const [deleteTarget, setDeleteTarget] = useState<DeleteTarget | null>(null);
  const [deleting, setDeleting] = useState(false);
  const [cmViewerId, setCmViewerId] = useState<number>(0);

  const loadRows = useCallback(async () => {
    setLoading(true);
    try {
      const res = await creditMemoService.list({ q, page, limit });
      if (res?.success && res.data) {
        setRows(res.data.rows || []);
        setTotal(res.data.total || 0);
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to load credit memos.', 'error');
    } finally {
      setLoading(false);
    }
  }, [q, page, notify]);

  useEffect(() => {
    const t = window.setTimeout(loadRows, 150);
    return () => window.clearTimeout(t);
  }, [loadRows]);

  const handleUpload = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!custName || !pdfFile) {
      notify('Pharmacy name and PDF file are required.', 'warning');
      return;
    }
    setUploading(true);
    try {
      const res = await creditMemoService.uploadPdf(custName, pdfFile);
      if (res?.success) {
        notify(res.message || 'Credit memo uploaded.', 'success');
        setUploadOpen(false);
        setPdfFile(null);
        loadRows();
      } else {
        notify(res?.message || 'Upload failed.', 'error');
      }
    } catch (err: any) {
      notify(err?.message || 'Upload failed.', 'error');
    } finally {
      setUploading(false);
    }
  };

  const handleDelete = async (id: number, creditNo: string) => {
    if (!id) return;
    setDeleting(true);
    try {
      const res = await creditMemoService.deleteRow(id);
      if (res?.success) {
        notify(`Credit memo ${creditNo || `#${id}`} deleted.`, 'success');
        setDeleteTarget(null);
        loadRows();
      } else {
        notify(res?.message || 'Delete failed.', 'error');
      }
    } catch (err: any) {
      notify(err?.message || 'Delete failed.', 'error');
    } finally {
      setDeleting(false);
    }
  };

  const openUploadModal = () => {
    if (!customers.length) {
      erpService.listCustomers('').then((r) => setCustomers(r?.data || []));
    }
    setUploadOpen(true);
  };

  useEffect(() => {
    const qp = searchParams.get('q') || '';
    if (qp) {
      setPage(1);
      setQ(qp);
    }
    if (searchParams.get('action') === 'upload') {
      if (canManage) {
        openUploadModal();
      }
      const next = new URLSearchParams(searchParams);
      next.delete('action');
      setSearchParams(next, { replace: true });
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [searchParams]);

  const openEditModal = (r: any) => {
    if (!customers.length) {
      erpService.listCustomers('').then((res) => setCustomers(res?.data || []));
    }
    setEditTarget({
      creditmemo_id: Number(r.creditmemo_id),
      pharmacy_name: String(r.pharmacy_name || ''),
      date: String(r.date || '').slice(0, 10),
      credit_no: String(r.credit_no || ''),
      balance_credit: String(parseBalance(r.balance_credit)),
    });
    setEditIrFile(null);
  };

  const handleSaveEdit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!editTarget) return;
    if (!editTarget.date || !editTarget.credit_no.trim()) {
      notify('Valid Date and Credit # are required.', 'warning');
      return;
    }
    setSavingEdit(true);
    try {
      const res = await creditMemoService.updateRow({
        creditmemo_id: editTarget.creditmemo_id,
        pharmacy_name: editTarget.pharmacy_name.trim(),
        date: editTarget.date,
        credit_no: editTarget.credit_no.trim(),
        balance_credit: parseFloat(editTarget.balance_credit) || 0,
      });
      if (!res?.success) {
        notify(res?.message || 'Failed to update credit memo.', 'error');
        return;
      }
      if (editIrFile) {
        const irRes = await creditMemoService.uploadIr(editTarget.creditmemo_id, editIrFile);
        if (!irRes?.success) {
          notify(irRes?.message || 'Credit memo updated, but Incident Report upload failed.', 'warning');
          setEditTarget(null);
          loadRows();
          return;
        }
      }
      notify(res.message || 'Credit memo updated.', 'success');
      setEditTarget(null);
      setEditIrFile(null);
      loadRows();
    } catch (err: any) {
      notify(err?.message || 'Failed to update credit memo.', 'error');
    } finally {
      setSavingEdit(false);
    }
  };

  const clearFilters = () => {
    setQ('');
    setPage(1);
  };

  const stats = useMemo(() => {
    const pageBalance = rows.reduce((acc, r) => acc + parseBalance(r.balance_credit), 0);
    const cmCount = rows.filter((r) => Boolean(r.cm_view_url || r.cm_download_url)).length;
    const irCount = rows.filter((r) => Boolean(r.ir_view_url || r.ir_download_url)).length;
    return { pageBalance, cmCount, irCount };
  }, [rows]);

  const hasActiveFilter = q.trim().length > 0;

  return (
    <div className="cust-page">
      <div className="cust-inner">
        <header className="cust-header">
          <div className="cust-header__titles">
            <span className="cust-kicker">Receivables &amp; Credits</span>
            <h1 className="cust-title">Credit Memos &amp; Incident Reports</h1>
            <p className="cust-subtitle">
              Authenticated credit memo downloads, balances, and supporting PDF imports
            </p>
          </div>
          <div className="cust-actions">
            <button
              type="button"
              onClick={loadRows}
              disabled={loading}
              className="cust-btn cust-btn--secondary"
            >
              <RefreshCw className={loading ? 'animate-spin' : ''} />
              <span>Refresh</span>
            </button>
            {canManage && (
              <>
                <Link
                  to="/erp?view=credit_memos"
                  className="cust-btn cust-btn--secondary"
                  title="Create and apply Credit Memos directly in OneUp ERP"
                >
                  <Plus />
                  <span>Create CM in MDash</span>
                </Link>
                <button
                  type="button"
                  onClick={openUploadModal}
                  className="cust-btn cust-btn--primary"
                >
                  <Upload />
                  <span>Upload Credit Memo PDF</span>
                </button>
              </>
            )}
          </div>
        </header>

        <section className="cust-stat-grid" aria-label="Credit memo summary">
          <div className="cust-stat">
            <span className="cust-stat__icon">
              <ReceiptText />
            </span>
            <div className="min-w-0">
              <div className="cust-stat__label">Total Records</div>
              <div className="cust-stat__value">{total.toLocaleString()}</div>
              <div className="cust-stat__hint">
                {hasActiveFilter ? 'Matching current search' : 'Across credit memo archive'}
              </div>
            </div>
          </div>

          <div className="cust-stat cust-stat--amber">
            <span className="cust-stat__icon">
              <DollarSign />
            </span>
            <div className="min-w-0">
              <div className="cust-stat__label">Page Balance Total</div>
              <div className="cust-stat__value">{fmtMoney(stats.pageBalance)}</div>
              <div className="cust-stat__hint">
                Across {rows.length} {rows.length === 1 ? 'row' : 'rows'} on page {page}
              </div>
            </div>
          </div>

          <div className="cust-stat cust-stat--teal">
            <span className="cust-stat__icon">
              <FileCheck2 />
            </span>
            <div className="min-w-0">
              <div className="cust-stat__label">CM PDFs Ready</div>
              <div className="cust-stat__value">
                {stats.cmCount} / {rows.length}
              </div>
              <div className="cust-stat__hint">Credit memo files on current page</div>
            </div>
          </div>

          <div className="cust-stat cust-stat--violet">
            <span className="cust-stat__icon">
              <Paperclip />
            </span>
            <div className="min-w-0">
              <div className="cust-stat__label">Incident Reports</div>
              <div className="cust-stat__value">
                {stats.irCount} / {rows.length}
              </div>
              <div className="cust-stat__hint">Supporting IR PDFs on page</div>
            </div>
          </div>
        </section>

        <section className="cust-card" aria-labelledby="cmRecordsTitle">
          <div className="cust-card-head">
            <div className="cust-card-head__left">
              <span className="cust-card-icon cust-card-icon--amber">
                <FileSpreadsheet />
              </span>
              <div>
                <h2 id="cmRecordsTitle" className="cust-card-title">
                  Credit Memo Records
                </h2>
                <p className="cust-card-sub">
                  Search pharmacy name, credit #, or issue date to inspect and download PDFs
                </p>
              </div>
              <span className="cust-count-pill cust-count-pill--amber">
                {total.toLocaleString()} {total === 1 ? 'record' : 'records'}
              </span>
            </div>

            <div className="cust-card-head__right">
              {hasActiveFilter && (
                <button
                  type="button"
                  onClick={clearFilters}
                  className="cust-btn cust-btn--ghost"
                >
                  <RotateCcw />
                  <span>Clear filters</span>
                </button>
              )}
            </div>
          </div>

          <div className="cust-toolbar">
            <div className="cust-search">
              <Search />
              <input
                type="text"
                value={q}
                onChange={(e) => {
                  setPage(1);
                  setQ(e.target.value);
                }}
                placeholder="Search pharmacy name, credit #, or date..."
                className="cust-input"
                aria-label="Search credit memos"
              />
            </div>
          </div>

          <div className="cust-table-scroll erp-scroll-thin">
            <table className="cust-table">
              <thead>
                <tr className="cust-col-row">
                  <th>Date</th>
                  <th>Pharmacy Name</th>
                  <th>Credit #</th>
                  <th className="cust-right">Balance Credit</th>
                  <th>Status</th>
                  <th>Files</th>
                  <th className="cust-right">Actions</th>
                </tr>
              </thead>
              <tbody>
                {loading ? (
                  Array.from({ length: 6 }).map((_, idx) => (
                    <tr key={`cm-skel-${idx}`}>
                      <td>
                        <span className="cust-skel-bar" style={{ width: '82px' }} />
                      </td>
                      <td>
                        <span className="cust-skel-bar" style={{ width: '190px' }} />
                      </td>
                      <td>
                        <span className="cust-skel-bar" style={{ width: '96px' }} />
                      </td>
                      <td className="cust-right">
                        <span
                          className="cust-skel-bar"
                          style={{ width: '78px', marginLeft: 'auto' }}
                        />
                      </td>
                      <td>
                        <span className="cust-skel-bar" style={{ width: '84px' }} />
                      </td>
                      <td>
                        <span className="cust-skel-bar" style={{ width: '120px' }} />
                      </td>
                      <td className="cust-right">
                        <span
                          className="cust-skel-bar"
                          style={{ width: '68px', marginLeft: 'auto' }}
                        />
                      </td>
                    </tr>
                  ))
                ) : !rows.length ? (
                  <tr>
                    <td colSpan={7} className="cust-empty-cell">
                      <div className="cust-empty-box">
                        <div className="cm-empty-icon">
                          <FileText />
                        </div>
                        <div>No credit memos found.</div>
                        <p className="cm-empty-sub">
                          {hasActiveFilter
                            ? 'Try adjusting or clearing your search filter.'
                            : 'Upload a credit memo PDF to create the first record.'}
                        </p>
                      </div>
                    </td>
                  </tr>
                ) : (
                  rows.map((r, idx) => {
                    const hasCm = Boolean(r.cm_view_url || r.cm_download_url);
                    const hasIr = Boolean(r.ir_view_url || r.ir_download_url);
                    return (
                      <tr key={r.creditmemo_id}>
                        <td>
                          <span className="cust-plain cust-mono">{fmtDate(r.date)}</span>
                        </td>
                        <td>
                          <div className="cust-pharm-cell">
                            <span
                              className={`cust-avatar cust-avatar--${idx % 7}`}
                              aria-hidden="true"
                            >
                              {getInitials(r.pharmacy_name)}
                            </span>
                            <div className="min-w-0">
                              <div className="cust-pharm-name">
                                {r.pharmacy_name || 'Unknown Pharmacy'}
                              </div>
                              <span className="cust-sub">Record #{r.creditmemo_id}</span>
                            </div>
                          </div>
                        </td>
                        <td>
                          {r.credit_no ? (
                            <span className="cust-no-chip cust-mono">{r.credit_no}</span>
                          ) : (
                            <span className="cust-empty-dash">—</span>
                          )}
                        </td>
                        <td className="cust-right">
                          <span className="cust-num cm-amount">
                            {fmtMoney(parseBalance(r.balance_credit))}
                          </span>
                        </td>
                        <td>
                          <div className="cm-status-stack">
                            <StatusBadge status={hasCm ? 'AVAILABLE' : 'PENDING'} />
                            {hasIr && (
                              <span className="cust-status-pill cust-status-pill--info">
                                IR Attached
                              </span>
                            )}
                          </div>
                        </td>
                        <td>
                          <div className="cm-file-pills">
                            {hasCm && (
                              <a
                                href={r.cm_view_url || r.cm_download_url}
                                target="_blank"
                                rel="noreferrer"
                                className="cm-pdf-pill cm-pdf-pill--cm"
                                title="View Uploaded Credit Memo PDF"
                              >
                                <FileText />
                                <span>Uploaded CM</span>
                              </a>
                            )}
                            <button
                              type="button"
                              onClick={() => setCmViewerId(Number(r.creditmemo_id))}
                              className="cm-pdf-pill cm-pdf-pill--cm"
                              title="View / Customize Auto-Generated Credit Memo PDF"
                            >
                              <ReceiptText />
                              <span>Auto CM PDF</span>
                            </button>
                            {hasIr && (
                              <a
                                href={r.ir_view_url || r.ir_download_url}
                                target="_blank"
                                rel="noreferrer"
                                className="cm-pdf-pill cm-pdf-pill--ir"
                                title="View Incident Report PDF"
                              >
                                <FileText />
                                <span>IR PDF</span>
                              </a>
                            )}
                          </div>
                        </td>
                        <td className="cust-right">
                          <div className="cust-row-actions">
                            <button
                              type="button"
                              onClick={() => setCmViewerId(Number(r.creditmemo_id))}
                              className="cust-icon-btn"
                              title="View / Customize Generated Credit Memo PDF"
                              aria-label={`View generated CM PDF for ${r.credit_no || r.pharmacy_name}`}
                            >
                              <FileText />
                            </button>
                            <a
                              href={r.generated_download_url || erpService.documentPdfUrl('cm', Number(r.creditmemo_id), true)}
                              download
                              className="cust-icon-btn cust-icon-btn--teal"
                              title="Download Auto-Generated Credit Memo PDF"
                              aria-label={`Download generated CM PDF for ${r.credit_no || r.pharmacy_name}`}
                            >
                              <FileDown />
                            </a>
                            {hasCm && (
                              <a
                                href={r.cm_download_url || r.cm_view_url}
                                download
                                className="cust-icon-btn"
                                title="Download Uploaded Credit Memo PDF"
                                aria-label={`Download uploaded CM PDF for ${r.credit_no || r.pharmacy_name}`}
                              >
                                <Download />
                              </a>
                            )}
                            {hasIr && (
                              <a
                                href={r.ir_download_url || r.ir_view_url}
                                download
                                className="cust-icon-btn"
                                title="Download Incident Report PDF"
                                aria-label={`Download IR PDF for ${r.credit_no || r.pharmacy_name}`}
                              >
                                <Paperclip />
                              </a>
                            )}
                            {canManage && (
                              <button
                                type="button"
                                onClick={() => openEditModal(r)}
                                className="cust-icon-btn cust-icon-btn--warning"
                                title="Edit Credit Memo"
                                aria-label={`Edit credit memo ${r.credit_no || r.creditmemo_id}`}
                              >
                                <Pencil />
                              </button>
                            )}
                            {canDelete && (
                              <button
                                type="button"
                                onClick={() =>
                                  setDeleteTarget({
                                    creditmemo_id: r.creditmemo_id,
                                    credit_no: r.credit_no || '',
                                    pharmacy_name: r.pharmacy_name || '',
                                    date: r.date,
                                    balance_credit: r.balance_credit,
                                  })
                                }
                                className="cust-icon-btn cust-icon-btn--danger"
                                title="Delete Credit Memo"
                                aria-label={`Delete credit memo ${r.credit_no || r.creditmemo_id}`}
                              >
                                <Trash2 />
                              </button>
                            )}
                          </div>
                        </td>
                      </tr>
                    );
                  })
                )}
              </tbody>
            </table>
          </div>

          <Pagination page={page} limit={limit} total={total} onPageChange={setPage} />
        </section>

        <Modal
          open={uploadOpen}
          onClose={() => setUploadOpen(false)}
          title="Upload Credit Memo PDF"
          subtitle="Import a pharmacy credit memo PDF record"
          size="sm"
          icon={<Upload />}
          tone="indigo"
          footer={
            <>
              <button
                type="button"
                onClick={() => setUploadOpen(false)}
                className="cust-btn cust-btn--secondary"
              >
                Cancel
              </button>
              <button
                type="submit"
                form="cmUploadForm"
                disabled={uploading}
                className="cust-btn cust-btn--primary"
              >
                <Upload />
                <span>{uploading ? 'Uploading...' : 'Upload & Process'}</span>
              </button>
            </>
          }
        >
          <form id="cmUploadForm" onSubmit={handleUpload} className="space-y-4">
            <div>
              <div className="cust-modal-section-label">Pharmacy Assignment</div>
              <label htmlFor="cmPharmacyInput" className="cust-label">
                Pharmacy <span className="cust-req">*</span>
              </label>
              <input
                id="cmPharmacyInput"
                type="text"
                required
                list="cmCustList"
                value={custName}
                onChange={(e) => setCustName(e.target.value)}
                className="cust-input"
                placeholder="Start typing pharmacy..."
              />
              <datalist id="cmCustList">
                {customers.map((c) => (
                  <option key={c.customer_id} value={c.customer_name} />
                ))}
              </datalist>
            </div>

            <div className="cust-modal-panel">
              <div className="cust-modal-section-label">PDF Document</div>
              <label htmlFor="cmPdfInput" className="cust-label">
                Credit Memo PDF <span className="cust-req">*</span>
              </label>
              <input
                id="cmPdfInput"
                type="file"
                required
                accept="application/pdf"
                onChange={(e) => setPdfFile(e.target.files?.[0] || null)}
                className="cm-file-input"
              />
              <div className="cm-helper-text">Maximum file size: 10MB • PDF format only</div>

              {pdfFile && (
                <div className="cm-selected-file">
                  <FileText />
                  <div className="min-w-0 flex-1">
                    <div className="truncate">{pdfFile.name}</div>
                    <div className="cm-selected-file__meta">
                      {(pdfFile.size / 1024).toFixed(1)} KB
                    </div>
                  </div>
                </div>
              )}
            </div>
          </form>
        </Modal>

        <Modal
          open={Boolean(editTarget)}
          onClose={() => {
            if (!savingEdit) setEditTarget(null);
          }}
          title="Edit Credit Memo"
          subtitle="Update pharmacy name, date, credit #, balance credit, or incident report"
          size="md"
          icon={<Pencil />}
          tone="amber"
          footer={
            <>
              <button
                type="button"
                disabled={savingEdit}
                onClick={() => setEditTarget(null)}
                className="cust-btn cust-btn--secondary"
              >
                Cancel
              </button>
              <button
                type="submit"
                form="cmEditForm"
                disabled={savingEdit}
                className="cust-btn cust-btn--primary"
              >
                <Pencil />
                <span>{savingEdit ? 'Saving...' : 'Save Changes'}</span>
              </button>
            </>
          }
        >
          {editTarget && (
            <form id="cmEditForm" onSubmit={handleSaveEdit} className="space-y-4">
              <div>
                <div className="cust-modal-section-label">Credit Memo Details</div>
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                  <div className="sm:col-span-2">
                    <label htmlFor="cmEditPharmacy" className="cust-label">
                      Pharmacy Name <span className="cust-req">*</span>
                    </label>
                    <input
                      id="cmEditPharmacy"
                      type="text"
                      required
                      list="cmCustList"
                      value={editTarget.pharmacy_name}
                      onChange={(e) =>
                        setEditTarget((prev) => (prev ? { ...prev, pharmacy_name: e.target.value } : prev))
                      }
                      className="cust-input"
                    />
                  </div>
                  <div>
                    <label htmlFor="cmEditDate" className="cust-label">
                      Date <span className="cust-req">*</span>
                    </label>
                    <input
                      id="cmEditDate"
                      type="date"
                      required
                      value={editTarget.date}
                      onChange={(e) =>
                        setEditTarget((prev) => (prev ? { ...prev, date: e.target.value } : prev))
                      }
                      className="cust-input"
                    />
                  </div>
                  <div>
                    <label htmlFor="cmEditNo" className="cust-label">
                      Credit # <span className="cust-req">*</span>
                    </label>
                    <input
                      id="cmEditNo"
                      type="text"
                      required
                      value={editTarget.credit_no}
                      onChange={(e) =>
                        setEditTarget((prev) => (prev ? { ...prev, credit_no: e.target.value } : prev))
                      }
                      className="cust-input"
                    />
                  </div>
                  <div className="sm:col-span-2">
                    <label htmlFor="cmEditBalance" className="cust-label">
                      Balance Credit ($) <span className="cust-req">*</span>
                    </label>
                    <input
                      id="cmEditBalance"
                      type="number"
                      step="0.01"
                      min="0"
                      required
                      value={editTarget.balance_credit}
                      onChange={(e) =>
                        setEditTarget((prev) => (prev ? { ...prev, balance_credit: e.target.value } : prev))
                      }
                      className="cust-input"
                    />
                  </div>
                </div>
              </div>

              <div className="cust-modal-panel">
                <div className="cust-modal-section-label">Incident Report PDF (Optional)</div>
                <input
                  type="file"
                  accept="application/pdf"
                  onChange={(e) => setEditIrFile(e.target.files?.[0] || null)}
                  className="cm-file-input"
                />
                <div className="cm-helper-text">Attach or replace supporting Incident Report PDF (max 20MB)</div>
              </div>
            </form>
          )}
        </Modal>

        <Modal
          open={Boolean(deleteTarget)}
          onClose={() => {
            if (!deleting) setDeleteTarget(null);
          }}
          title="Delete Credit Memo"
          subtitle="Permanent record and file removal"
          size="sm"
          icon={<Trash2 />}
          tone="rose"
          footer={
            <>
              <button
                type="button"
                disabled={deleting}
                onClick={() => setDeleteTarget(null)}
                className="cust-btn cust-btn--secondary"
              >
                Cancel
              </button>
              <button
                type="button"
                disabled={deleting}
                onClick={() =>
                  deleteTarget && handleDelete(deleteTarget.creditmemo_id, deleteTarget.credit_no)
                }
                className="cust-btn cust-btn--danger"
              >
                <Trash2 />
                <span>{deleting ? 'Deleting...' : 'Delete Credit Memo'}</span>
              </button>
            </>
          }
        >
          {deleteTarget && (
            <div className="space-y-4">
              <div className="cust-warning-banner">
                <AlertTriangle className="w-4 h-4 shrink-0 mt-0.5" />
                <div>
                  Are you sure you want to delete Credit Memo{' '}
                  <strong>{deleteTarget.credit_no || `#${deleteTarget.creditmemo_id}`}</strong>?
                  This will remove the record and associated files and cannot be undone.
                </div>
              </div>

              <div className="cust-modal-panel">
                <div className="cust-modal-section-label">Record Summary</div>
                <div className="cust-kv">
                  <span>Pharmacy</span>
                  <span>{deleteTarget.pharmacy_name || '—'}</span>
                </div>
                <div className="cust-kv">
                  <span>Credit #</span>
                  <span className="cust-mono">{deleteTarget.credit_no || '—'}</span>
                </div>
                <div className="cust-kv">
                  <span>Date</span>
                  <span className="cust-mono">{fmtDate(deleteTarget.date)}</span>
                </div>
                <div className="cust-kv">
                  <span>Balance</span>
                  <span>{fmtMoney(parseBalance(deleteTarget.balance_credit))}</span>
                </div>
              </div>
            </div>
          )}
        </Modal>

        <ErpDocumentViewerModal
          open={cmViewerId > 0}
          docType="cm"
          docId={cmViewerId}
          onClose={() => setCmViewerId(0)}
        />
      </div>
    </div>
  );
};

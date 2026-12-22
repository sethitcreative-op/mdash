import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useLocation, useSearchParams } from 'react-router-dom';
import {
  AlertTriangle,
  ArrowRight,
  CheckCircle2,
  Download,
  FileCheck2,
  FileDown,
  FileSpreadsheet,
  FileText,
  History,
  Paperclip,
  Pencil,
  Plus,
  ReceiptText,
  RefreshCw,
  RotateCcw,
  Search,
  ShieldCheck,
  Trash2,
  Upload,
  Wallet,
  X,
} from 'lucide-react';
import { creditMemoService, erpService } from '../../services';
import { fmtDate, fmtMoney } from '../../lib/format';
import { useAuth } from '../../context/AuthContext';
import { useToast } from '../../context/ToastContext';
import { Pagination } from '../../components/Pagination';
import { Modal } from '../../components/Modal';
import { StatusBadge } from '../../components/StatusBadge';
import { ErpDocumentViewerModal } from '../erp/ErpDocumentViewerModal';
import {
  canApproveCreditMemo,
  canDeleteCreditMemo,
  canManageCreditMemos,
  canSubmitCreditMemo,
} from '../../types';
import type { CustomerRow } from '../../types';
import {
  ApplyCreditMemoModal,
  CreditMemoHistoryModal,
  NewCreditMemoModal,
  ReviewCreditMemoModal,
} from './CreditMemoModals';
import '../erp/erp.css';
import './credit-memos.css';

interface DeleteTarget {
  creditmemo_id: number;
  credit_no: string;
  pharmacy_name: string;
  date?: string;
  balance_credit?: string | number;
  applied_amount?: string | number;
  remaining_credit?: string | number;
  active_apps: number;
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
  const location = useLocation();
  const [searchParams, setSearchParams] = useSearchParams();
  const canManage = canManageCreditMemos(user?.role);
  const canSubmit = canSubmitCreditMemo(user?.role);
  const canApprove = canApproveCreditMemo(user?.role);
  const canDelete = canDeleteCreditMemo(user?.role);
  const isAgent = user?.role === 'EMPLOYEE';

  const [q, setQ] = useState(() => searchParams.get('q') || '');
  const [statusFilter, setStatusFilter] = useState(() => searchParams.get('status') || 'All');
  const [customerFilter, setCustomerFilter] = useState(() =>
    Number(searchParams.get('customer_id') || 0)
  );
  const [page, setPage] = useState(1);
  const limit = 25;

  const [rows, setRows] = useState<any[]>([]);
  const [total, setTotal] = useState(0);
  const [summary, setSummary] = useState<any>({});
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [customers, setCustomers] = useState<CustomerRow[]>([]);

  const [createOpen, setCreateOpen] = useState(false);
  const [uploadOpen, setUploadOpen] = useState(false);
  const [custName, setCustName] = useState('');
  const [pdfFile, setPdfFile] = useState<File | null>(null);
  const [uploading, setUploading] = useState(false);

  const [applyTargetCm, setApplyTargetCm] = useState<any>(null);
  const [reviewTargetCm, setReviewTargetCm] = useState<any>(null);
  const [historyCm, setHistoryCm] = useState<any>(null);

  const [editTarget, setEditTarget] = useState<EditTarget | null>(null);
  const [editIrFile, setEditIrFile] = useState<File | null>(null);
  const [savingEdit, setSavingEdit] = useState(false);

  const [deleteTarget, setDeleteTarget] = useState<DeleteTarget | null>(null);
  const [deleting, setDeleting] = useState(false);
  const [cmViewerId, setCmViewerId] = useState<number>(0);

  const [notifHighlight, setNotifHighlight] = useState<{ id: number; code: string; trigger: number } | null>(() => {
    const id = Number(searchParams.get('highlight_cm') || 0);
    const code = (searchParams.get('credit_no') || '').trim();
    return id > 0 || code !== '' ? { id, code, trigger: Date.now() } : null;
  });
  const [reloadNonce, setReloadNonce] = useState(0);
  const pendingLocateRef = useRef<{ id: number; code: string } | null>(
    (() => {
      const id = Number(searchParams.get('highlight_cm') || 0);
      const code = (searchParams.get('credit_no') || '').trim();
      return id > 0 || code !== '' ? { id, code } : null;
    })()
  );
  const suppressPageFetchRef = useRef(0);
  const lastNotifNavKeyRef = useRef('');
  const scrolledTriggerRef = useRef(0);

  const ensureCustomersLoaded = useCallback(() => {
    if (customers.length > 0) return;
    erpService
      .listCustomers('', 'All')
      .then((r) => setCustomers(r?.data || []))
      .catch(() => {});
  }, [customers.length]);

  const loadRows = useCallback(async () => {
    if (suppressPageFetchRef.current > 0 && suppressPageFetchRef.current === page) {
      suppressPageFetchRef.current = 0;
      return;
    }
    suppressPageFetchRef.current = 0;
    const locate = pendingLocateRef.current;
    setLoading(true);
    try {
      const res = await creditMemoService.list({
        q,
        status: statusFilter,
        customer_id: customerFilter > 0 ? customerFilter : undefined,
        page,
        limit,
        ...(locate?.id ? { locate_id: locate.id } : {}),
        ...(locate?.code ? { locate_code: locate.code } : {}),
      });
      if (res?.success && res.data) {
        if (locate) {
          const locatedId = Number(res.data.located_id || 0);
          if (locatedId > 0) {
            pendingLocateRef.current = null;
            const resolvedPage = Number(res.data.resolved_page || page);
            if (resolvedPage > 0 && resolvedPage !== page) {
              suppressPageFetchRef.current = resolvedPage;
              setPage(resolvedPage);
            }
          } else if (statusFilter !== 'All') {
            setStatusFilter('All');
            setPage(1);
            return;
          } else {
            pendingLocateRef.current = null;
          }
        }
        setRows(res.data.rows || []);
        setTotal(res.data.total || 0);
        setSummary(res.data.summary || {});
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to load credit memos.', 'error');
    } finally {
      setLoading(false);
    }
  }, [q, statusFilter, customerFilter, page, reloadNonce, notify]);

  useEffect(() => {
    const t = window.setTimeout(loadRows, 150);
    return () => window.clearTimeout(t);
  }, [loadRows]);

  useEffect(() => {
    if (customerFilter > 0) ensureCustomersLoaded();
  }, [customerFilter, ensureCustomersLoaded]);

  const openCreateModal = () => {
    ensureCustomersLoaded();
    setCreateOpen(true);
  };

  const openUploadModal = () => {
    ensureCustomersLoaded();
    setUploadOpen(true);
  };

  useEffect(() => {
    const qp = searchParams.get('q');
    const sp = searchParams.get('status');
    const cp = Number(searchParams.get('customer_id') || 0);
    const actionParam = searchParams.get('action');
    const hCmId = Number(searchParams.get('highlight_cm') || 0);
    const hCreditNo = (searchParams.get('credit_no') || '').trim();
    const notifState = location.state as { notifTrigger?: number } | null;
    const notifTrigger = Number(notifState?.notifTrigger || 0);
    const hasHighlight = hCmId > 0 || hCreditNo !== '';
    const navKey = `${location.key}|${notifTrigger}|${location.search}`;

    if ((notifTrigger > 0 || hasHighlight) && lastNotifNavKeyRef.current !== navKey) {
      lastNotifNavKeyRef.current = navKey;
      setCreateOpen(false);
      setUploadOpen(false);
      setApplyTargetCm(null);
      setReviewTargetCm(null);
      setHistoryCm(null);
      setEditTarget(null);
      setDeleteTarget(null);
      setCmViewerId(0);
      setPage(1);
      setQ(qp ?? '');
      setStatusFilter(sp || 'All');
      setCustomerFilter(cp > 0 ? cp : 0);
      if (cp > 0) ensureCustomersLoaded();
      pendingLocateRef.current = hasHighlight ? { id: hCmId, code: hCreditNo } : null;
      setNotifHighlight(hasHighlight ? { id: hCmId, code: hCreditNo, trigger: notifTrigger || Date.now() } : null);
      setReloadNonce((n) => n + 1);
    } else {
      if (qp !== null) {
        setPage(1);
        setQ(qp);
      }
      if (sp !== null) {
        setPage(1);
        setStatusFilter(sp || 'All');
      }
      if (cp > 0) {
        setPage(1);
        setCustomerFilter(cp);
        ensureCustomersLoaded();
      }
    }
    if (actionParam === 'upload' || actionParam === 'new') {
      if (actionParam === 'upload' && canManage) openUploadModal();
      else if (actionParam === 'new' && canSubmit) openCreateModal();
      const next = new URLSearchParams(searchParams);
      next.delete('action');
      setSearchParams(next, { replace: true });
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [searchParams, location.key, location.search, location.state]);

  const normCreditCode = (val: unknown) => String(val ?? '').trim().replace(/^#/, '').toUpperCase();

  useEffect(() => {
    if (!notifHighlight || loading || !rows.length) return;
    if (scrolledTriggerRef.current === notifHighlight.trigger) return;
    const targetCode = normCreditCode(notifHighlight.code);
    const matched = rows.find(
      (r) =>
        (notifHighlight.id > 0 && Number(r.creditmemo_id) === notifHighlight.id) ||
        (targetCode !== '' && normCreditCode(r.credit_no) === targetCode)
    );
    if (!matched) return;
    const triggerVal = notifHighlight.trigger;
    const t = window.setTimeout(() => {
      const el = document.querySelector(`[data-notif-row-id="cm-${matched.creditmemo_id}"]`);
      if (el) {
        scrolledTriggerRef.current = triggerVal;
        el.scrollIntoView({ behavior: 'smooth', block: 'center' });
      }
    }, 60);
    return () => window.clearTimeout(t);
  }, [notifHighlight, loading, rows]);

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
        setCustName('');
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

  const handleActivateLegacy = async (cmId: number) => {
    setBusy(true);
    try {
      const res = await erpService.activateLegacyCm(cmId);
      if (res?.success) {
        notify('Historical Credit Memo activated as Available Store Credit.', 'success');
        loadRows();
      } else {
        notify(res?.message || 'Unable to activate Legacy Credit Memo.', 'error');
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to activate Legacy Credit Memo.', 'error');
    } finally {
      setBusy(false);
    }
  };

  const openEditModal = (r: any) => {
    ensureCustomersLoaded();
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
          notify(
            irRes?.message || 'Credit memo updated, but Incident Report upload failed.',
            'warning'
          );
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

  const stripFilterUrlParams = (keys: string[]) => {
    let changed = false;
    const next = new URLSearchParams(searchParams);
    keys.forEach((k) => {
      if (next.has(k)) {
        next.delete(k);
        changed = true;
      }
    });
    if (changed) setSearchParams(next, { replace: true });
  };

  const clearCustomerFilter = () => {
    setCustomerFilter(0);
    setPage(1);
    stripFilterUrlParams(['customer_id']);
  };

  const clearFilters = () => {
    setQ('');
    setStatusFilter('All');
    setCustomerFilter(0);
    setPage(1);
    stripFilterUrlParams(['q', 'status', 'customer_id']);
  };

  const pageFileStats = useMemo(() => {
    const cmCount = rows.filter((r) => Boolean(r.cm_view_url || r.cm_download_url)).length;
    const irCount = rows.filter((r) => Boolean(r.ir_view_url || r.ir_download_url)).length;
    return { cmCount, irCount };
  }, [rows]);

  const filteredCustomerName = useMemo(() => {
    if (customerFilter <= 0) return '';
    const match = customers.find((c) => Number(c.customer_id) === customerFilter);
    return match ? match.display_label || match.customer_name : `Customer #${customerFilter}`;
  }, [customers, customerFilter]);

  const hasActiveFilter =
    q.trim().length > 0 || statusFilter !== 'All' || customerFilter > 0;

  return (
    <div className="cust-page erp-page">
      <div className="cust-inner">
        <header className="cust-header">
          <div className="cust-header__titles">
            <span className="cust-kicker">Receivables &amp; Credits</span>
            <h1 className="cust-title">Credit Memos &amp; Store Credit</h1>
            <p className="cust-subtitle">
              Create credit memos, apply customer store credit to unpaid invoices, and manage OneUp
              PDF imports &amp; incident reports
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
              <button
                type="button"
                onClick={openUploadModal}
                className="cust-btn cust-btn--secondary"
                title="Import and parse a OneUp Credit Memo PDF into Store Credit"
              >
                <Upload />
                <span>Upload OneUp PDF</span>
              </button>
            )}
            {canSubmit && (
              <button
                type="button"
                onClick={openCreateModal}
                className="cust-btn cust-btn--primary"
              >
                <Plus />
                <span>{isAgent ? 'Submit Credit Memo' : 'New Credit Memo'}</span>
              </button>
            )}
          </div>
        </header>

        <section className="cust-stat-grid" aria-label="Credit memo and store credit summary">
          <div className="cust-stat cust-stat--violet">
            <span className="cust-stat__icon">
              <ReceiptText />
            </span>
            <div className="min-w-0">
              <div className="cust-stat__label">Total Credit Issued</div>
              <div className="cust-stat__value">{fmtMoney(summary.total_issued || 0)}</div>
              <div className="cust-stat__hint">
                {total.toLocaleString()} {total === 1 ? 'record' : 'records'}
                {hasActiveFilter ? ' matching filter' : ' across ledger'}
              </div>
            </div>
          </div>

          <div className="cust-stat cust-stat--teal">
            <span className="cust-stat__icon">
              <Wallet />
            </span>
            <div className="min-w-0">
              <div className="cust-stat__label">
                Available Store Credit ({Number(summary.available_count || 0).toLocaleString()})
              </div>
              <div className="cust-stat__value">
                {fmtMoney(summary.available_store_credit || 0)}
              </div>
              <div className="cust-stat__hint">Ready to apply to open or future invoices</div>
            </div>
          </div>

          <div className="cust-stat cust-stat--amber">
            <span className="cust-stat__icon">
              <CheckCircle2 />
            </span>
            <div className="min-w-0">
              <div className="cust-stat__label">Applied to Invoices</div>
              <div className="cust-stat__value">{fmtMoney(summary.applied_total || 0)}</div>
              <div className="cust-stat__hint">Credited directly or from store credit</div>
            </div>
          </div>

          <div className="cust-stat">
            <span className="cust-stat__icon">
              <FileCheck2 />
            </span>
            <div className="min-w-0">
              <div className="cust-stat__label">Uploaded PDFs &amp; IRs (Page)</div>
              <div className="cust-stat__value">
                {pageFileStats.cmCount} CM · {pageFileStats.irCount} IR
              </div>
              <div className="cust-stat__hint">
                Across {rows.length} {rows.length === 1 ? 'row' : 'rows'} on page {page}
              </div>
            </div>
          </div>
        </section>

        <section className="cust-card" aria-labelledby="cmRecordsTitle">
          <div className="cust-card-head">
            <div className="cust-card-head__left">
              <span className="cust-card-icon cust-card-icon--pink">
                <FileSpreadsheet />
              </span>
              <div>
                <h2 id="cmRecordsTitle" className="cust-card-title">
                  Credit Memos &amp; Store Credit Ledger
                </h2>
                <p className="cust-card-sub">
                  Direct deduction on Unpaid invoices, or held as Available Customer Store Credit on
                  Paid invoices (no cash refunds)
                </p>
              </div>
              <span className="cust-count-pill cust-count-pill--amber">
                {total.toLocaleString()} {total === 1 ? 'record' : 'records'}
              </span>
              {Number(summary.pending_approval_count || 0) > 0 && (
                <button
                  type="button"
                  onClick={() => {
                    setStatusFilter('Pending Approval');
                    setPage(1);
                  }}
                  className="cust-status-pill cust-status-pill--pending inline-flex items-center gap-1.5 cursor-pointer"
                  title="Filter Credit Memos awaiting Admin approval"
                >
                  <ShieldCheck className="w-3.5 h-3.5" />
                  <span>
                    {Number(summary.pending_approval_count).toLocaleString()} pending approval
                  </span>
                </button>
              )}
              {customerFilter > 0 && (
                <button
                  type="button"
                  onClick={clearCustomerFilter}
                  className="cust-status-pill cust-status-pill--info inline-flex items-center gap-1"
                  title="Clear customer filter"
                >
                  <span>Customer: {filteredCustomerName}</span>
                  <X className="w-3 h-3" />
                </button>
              )}
              {notifHighlight && (
                <span className="cust-notif-focus-pill">
                  <span>
                    Highlighted: {notifHighlight.code ? `#${notifHighlight.code}` : `CM #${notifHighlight.id}`}
                  </span>
                  <button
                    type="button"
                    onClick={() => setNotifHighlight(null)}
                    aria-label="Clear highlight"
                    title="Clear highlight"
                  >
                    <X className="w-3 h-3" />
                  </button>
                </span>
              )}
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
                placeholder="Search pharmacy, credit #, source inv #, reason, or date..."
                className="cust-input"
                aria-label="Search credit memos"
              />
            </div>
            <select
              value={statusFilter}
              onChange={(e) => {
                setPage(1);
                setStatusFilter(e.target.value);
              }}
              className="cust-select"
              aria-label="Filter by credit memo status"
            >
              <option value="All">All Statuses</option>
              <option value="Pending Approval">Pending Approval</option>
              <option value="Available Store Credit">Available Store Credit</option>
              <option value="Available">Available</option>
              <option value="Partially Applied">Partially Applied</option>
              <option value="Fully Applied">Fully Applied</option>
              <option value="Rejected">Rejected</option>
              <option value="Legacy">Legacy Reference</option>
            </select>
          </div>

          <div className="cust-table-scroll erp-scroll-thin">
            <table className="cust-table">
              <thead>
                <tr className="cust-col-row">
                  <th>Date</th>
                  <th>Pharmacy</th>
                  <th>Credit #</th>
                  <th>Reason &amp; Source</th>
                  <th className="cust-right">Total Credit</th>
                  <th className="cust-right">Applied</th>
                  <th className="cust-right">Store Credit Left</th>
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
                        <span className="cust-skel-bar" style={{ width: '175px' }} />
                      </td>
                      <td>
                        <span className="cust-skel-bar" style={{ width: '92px' }} />
                      </td>
                      <td>
                        <span className="cust-skel-bar" style={{ width: '140px' }} />
                      </td>
                      <td className="cust-right">
                        <span
                          className="cust-skel-bar"
                          style={{ width: '74px', marginLeft: 'auto' }}
                        />
                      </td>
                      <td className="cust-right">
                        <span
                          className="cust-skel-bar"
                          style={{ width: '68px', marginLeft: 'auto' }}
                        />
                      </td>
                      <td className="cust-right">
                        <span
                          className="cust-skel-bar"
                          style={{ width: '74px', marginLeft: 'auto' }}
                        />
                      </td>
                      <td>
                        <span className="cust-skel-bar" style={{ width: '96px' }} />
                      </td>
                      <td>
                        <span className="cust-skel-bar" style={{ width: '128px' }} />
                      </td>
                      <td className="cust-right">
                        <span
                          className="cust-skel-bar"
                          style={{ width: '96px', marginLeft: 'auto' }}
                        />
                      </td>
                    </tr>
                  ))
                ) : !rows.length ? (
                  <tr>
                    <td colSpan={10} className="cust-empty-cell">
                      <div className="cust-empty-box">
                        <div className="cm-empty-icon">
                          <FileText />
                        </div>
                        <div>No credit memos found.</div>
                        <p className="cm-empty-sub">
                          {hasActiveFilter
                            ? 'Try adjusting or clearing your search or status filter.'
                            : 'Create a credit memo or upload a OneUp PDF to get started.'}
                        </p>
                      </div>
                    </td>
                  </tr>
                ) : (
                  rows.map((r, idx) => {
                    const hasCm = Boolean(r.cm_view_url || r.cm_download_url);
                    const hasIr = Boolean(r.ir_view_url || r.ir_download_url);
                    const apps: any[] = Array.isArray(r.applications) ? r.applications : [];
                    const activeApps = apps.filter((a: any) => Number(a.is_reversed) !== 1).length;
                    const remaining = parseBalance(r.remaining_credit);
                    const canApply =
                      canManage &&
                      (r.status === 'Available' || r.status === 'Partially Applied') &&
                      remaining > 0.004;
                    const targetCode = normCreditCode(notifHighlight?.code);
                    const isHighlighted = Boolean(
                      notifHighlight &&
                        ((notifHighlight.id > 0 && Number(r.creditmemo_id) === notifHighlight.id) ||
                          (targetCode !== '' && normCreditCode(r.credit_no) === targetCode))
                    );

                    return (
                      <tr
                        key={r.creditmemo_id}
                        data-notif-row-id={`cm-${r.creditmemo_id}`}
                        className={isHighlighted ? 'cust-row--notif-highlight' : undefined}
                      >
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
                        <td>
                          <div className="min-w-0">
                            <span className="cust-plain">{r.reason || 'Damaged Items'}</span>
                            {r.source_invoice_no && (
                              <div className="mt-0.5">
                                <span className="cust-no-chip text-[11px]">
                                  From {r.source_invoice_no}
                                </span>
                              </div>
                            )}
                            {r.notes && (
                              <div className="cust-sub truncate max-w-[200px]" title={r.notes}>
                                {r.notes}
                              </div>
                            )}
                          </div>
                        </td>
                        <td className="cust-right">
                          <span className="cust-num cm-amount">
                            {fmtMoney(parseBalance(r.balance_credit))}
                          </span>
                        </td>
                        <td className="cust-right">
                          <span className="cust-num">{fmtMoney(parseBalance(r.applied_amount))}</span>
                        </td>
                        <td className="cust-right">
                          <span
                            className={`cust-num font-semibold ${
                              remaining > 0.004
                                ? 'text-emerald-700 dark:text-emerald-300'
                                : 'text-slate-500 dark:text-slate-400'
                            }`}
                          >
                            {fmtMoney(remaining)}
                          </span>
                        </td>
                        <td>
                          <div className="cm-status-stack">
                            <StatusBadge status={r.status || 'Legacy'} />
                            {hasIr && (
                              <span className="cust-status-pill cust-status-pill--info">
                                IR Attached
                              </span>
                            )}
                            {r.submitted_by_name && (r.status === 'Pending Approval' || r.status === 'Rejected') && (
                              <span className="cust-sub">By {r.submitted_by_name}</span>
                            )}
                            {r.approved_by_name && r.status === 'Rejected' && (
                              <span className="cust-sub text-rose-600 dark:text-rose-400" title={r.approval_notes || ''}>
                                Rejected by {r.approved_by_name}
                              </span>
                            )}
                            {r.approval_notes && (
                              <span className="cust-sub truncate max-w-[170px]" title={r.approval_notes}>
                                {r.approval_notes}
                              </span>
                            )}
                          </div>
                        </td>
                        <td>
                          <div className="cm-file-pills">
                            <button
                              type="button"
                              onClick={() => setCmViewerId(Number(r.creditmemo_id))}
                              className="cm-pdf-pill cm-pdf-pill--cm"
                              title="View / Customize Auto-Generated Credit Memo PDF"
                            >
                              <ReceiptText />
                              <span>Auto CM PDF</span>
                            </button>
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
                            {canApprove && r.status === 'Pending Approval' && (
                              <button
                                type="button"
                                onClick={() => setReviewTargetCm(r)}
                                className="cust-btn cust-btn--primary cust-btn--sm"
                                title="Approve or Reject Agent Credit Memo"
                              >
                                <ShieldCheck />
                                <span>Review</span>
                              </button>
                            )}
                            {canApply && (
                              <button
                                type="button"
                                onClick={() => setApplyTargetCm(r)}
                                className="cust-btn cust-btn--secondary cust-btn--sm"
                                title="Apply Store Credit to an Unpaid Invoice"
                              >
                                <ArrowRight />
                                <span>Apply</span>
                              </button>
                            )}
                            {canManage && r.status === 'Legacy' && (
                              <button
                                type="button"
                                disabled={busy}
                                onClick={() => handleActivateLegacy(Number(r.creditmemo_id))}
                                className="cust-btn cust-btn--secondary cust-btn--sm"
                                title="Activate historical Credit Memo as Available Store Credit"
                              >
                                <CheckCircle2 />
                                <span>Activate</span>
                              </button>
                            )}
                            {apps.length > 0 && (
                              <button
                                type="button"
                                onClick={() => setHistoryCm(r)}
                                className="cust-icon-btn cust-icon-btn--teal"
                                title={
                                  canManage
                                    ? 'View / Reverse Applications'
                                    : 'View Applications History'
                                }
                                aria-label={`View applications for ${r.credit_no || r.creditmemo_id}`}
                              >
                                <History />
                              </button>
                            )}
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
                              href={
                                r.generated_download_url ||
                                erpService.documentPdfUrl('cm', Number(r.creditmemo_id), true)
                              }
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
                                title="Edit Credit Memo & Attach IR PDF"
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
                                    creditmemo_id: Number(r.creditmemo_id),
                                    credit_no: r.credit_no || '',
                                    pharmacy_name: r.pharmacy_name || '',
                                    date: r.date,
                                    balance_credit: r.balance_credit,
                                    applied_amount: r.applied_amount,
                                    remaining_credit: r.remaining_credit,
                                    active_apps: activeApps,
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

        <datalist id="cmCustList">
          {customers.map((c) => (
            <option key={c.customer_id} value={c.customer_name} />
          ))}
        </datalist>

        <NewCreditMemoModal
          open={createOpen}
          onClose={() => setCreateOpen(false)}
          customers={customers}
          initialCustomerId={customerFilter}
          isAgentSubmission={isAgent}
          onSaved={loadRows}
        />

        <ReviewCreditMemoModal
          creditMemo={reviewTargetCm}
          onClose={() => setReviewTargetCm(null)}
          onReviewed={loadRows}
        />

        <ApplyCreditMemoModal
          creditMemo={applyTargetCm}
          onClose={() => setApplyTargetCm(null)}
          onApplied={loadRows}
        />

        <CreditMemoHistoryModal
          creditMemo={historyCm}
          canManage={canManage}
          onClose={() => setHistoryCm(null)}
          onReversed={loadRows}
        />

        <Modal
          open={uploadOpen}
          onClose={() => setUploadOpen(false)}
          title="Upload OneUp Credit Memo PDF"
          subtitle="Import and auto-parse a pharmacy credit memo PDF into Store Credit"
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
                        setEditTarget((prev) =>
                          prev ? { ...prev, pharmacy_name: e.target.value } : prev
                        )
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
                        setEditTarget((prev) =>
                          prev ? { ...prev, credit_no: e.target.value } : prev
                        )
                      }
                      className="cust-input"
                    />
                  </div>
                  <div className="sm:col-span-2">
                    <label htmlFor="cmEditBalance" className="cust-label">
                      Total Credit Amount ($) <span className="cust-req">*</span>
                    </label>
                    <input
                      id="cmEditBalance"
                      type="number"
                      step="0.01"
                      min="0"
                      required
                      value={editTarget.balance_credit}
                      onChange={(e) =>
                        setEditTarget((prev) =>
                          prev ? { ...prev, balance_credit: e.target.value } : prev
                        )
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
                <div className="cm-helper-text">
                  Attach or replace supporting Incident Report PDF (max 20MB)
                </div>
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
                disabled={deleting || (deleteTarget?.active_apps || 0) > 0}
                onClick={() =>
                  deleteTarget && handleDelete(deleteTarget.creditmemo_id, deleteTarget.credit_no)
                }
                className="cust-btn cust-btn--danger"
              >
                <Trash2 />
                <span>
                  {deleting
                    ? 'Deleting...'
                    : (deleteTarget?.active_apps || 0) > 0
                      ? 'Reverse Applications First'
                      : 'Delete Credit Memo'}
                </span>
              </button>
            </>
          }
        >
          {deleteTarget && (
            <div className="space-y-4">
              {deleteTarget.active_apps > 0 ? (
                <div className="cust-warning-banner">
                  <AlertTriangle className="w-4 h-4 shrink-0 mt-0.5" />
                  <div>
                    This Credit Memo currently has{' '}
                    <strong>{deleteTarget.active_apps} active invoice application(s)</strong>.
                    Reverse active applications from the row&apos;s History action before deleting.
                  </div>
                </div>
              ) : (
                <div className="cust-warning-banner">
                  <AlertTriangle className="w-4 h-4 shrink-0 mt-0.5" />
                  <div>
                    Are you sure you want to delete Credit Memo{' '}
                    <strong>{deleteTarget.credit_no || `#${deleteTarget.creditmemo_id}`}</strong>?
                    This will remove the record and associated files and cannot be undone.
                  </div>
                </div>
              )}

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
                  <span>Total Credit</span>
                  <span>{fmtMoney(parseBalance(deleteTarget.balance_credit))}</span>
                </div>
                <div className="cust-kv">
                  <span>Applied to Invoices</span>
                  <span>{fmtMoney(parseBalance(deleteTarget.applied_amount))}</span>
                </div>
                <div className="cust-kv">
                  <span>Remaining Store Credit</span>
                  <span>{fmtMoney(parseBalance(deleteTarget.remaining_credit))}</span>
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

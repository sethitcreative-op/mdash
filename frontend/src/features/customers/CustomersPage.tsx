import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Link, useLocation, useSearchParams } from 'react-router-dom';
import {
  ArrowLeftRight,
  BookOpen,
  Building2,
  CreditCard,
  ExternalLink,
  Eye,
  FileDown,
  FilePlus2,
  FileText,
  MessageSquare,
  MessageSquarePlus,
  Pencil,
  Plus,
  RotateCcw,
  Search,
  ShoppingBag,
  Trash2,
  Users,
  X,
  XCircle,
} from 'lucide-react';
import { customerService } from '../../services';
import { fmtDate, fmtMoney } from '../../lib/format';
import { useAuth } from '../../context/AuthContext';
import { useToast } from '../../context/ToastContext';
import { Pagination } from '../../components/Pagination';
import { StatusBadge } from '../../components/StatusBadge';
import { Modal } from '../../components/Modal';
import { ErpCustomerModal } from '../erp/ErpModals';
import { CardValidationPill } from '../payments/components/CardValidationBadge';
import { canManageInvoices, canManageQuotes } from '../../types';
import type { CustomerRow } from '../../types';
import './customer.css';

const EMPTY_COL_FILTERS = {
  no: '',
  name: '',
  rep: '',
  contact: '',
  email: '',
  status: '',
};

function getInitials(name?: string | null): string {
  const clean = String(name || '')
    .replace(/[^A-Za-z0-9\s]/g, ' ')
    .trim();
  if (!clean) return 'PH';
  const parts = clean.split(/\s+/).filter(Boolean);
  if (parts.length >= 2) {
    return (parts[0].charAt(0) + parts[1].charAt(0)).toUpperCase();
  }
  return clean.slice(0, 2).toUpperCase();
}

export const CustomersPage: React.FC = () => {
  const { user } = useAuth();
  const { notify } = useToast();
  const location = useLocation();
  const [searchParams, setSearchParams] = useSearchParams();
  const canDelete = user?.role === 'ADMIN' || user?.role === 'ACCOUNTING';
  const canManageCustomers = canManageInvoices(user?.role);
  const canEditQuotes = canManageQuotes(user?.role);

  const [q, setQ] = useState(() => searchParams.get('q') || '');

  const [status, setStatus] = useState('All');
  const [stage, setStage] = useState(() => {
    const s = String(searchParams.get('stage') || '').toUpperCase();
    return s === 'CUSTOMER' || s === 'LEAD' ? s : 'All';
  });
  const [rep, setRep] = useState('All');
  const [page, setPage] = useState(1);
  const [colFilters, setColFilters] = useState(EMPTY_COL_FILTERS);
  const [reloadNonce, setReloadNonce] = useState(0);
  const [notifHighlight, setNotifHighlight] = useState<{ id: number; q: string; trigger: number } | null>(() => {
    const cid = Number(searchParams.get('highlight_customer') || 0);
    const qp = (searchParams.get('q') || '').trim();
    return cid > 0 ? { id: cid, q: qp, trigger: Date.now() } : null;
  });
  const lastNotifNavKeyRef = useRef('');
  const scrolledTriggerRef = useRef(0);

  useEffect(() => {
    const qp = searchParams.get('q') || '';
    const sp = String(searchParams.get('stage') || '').toUpperCase();
    const hCustId = Number(searchParams.get('highlight_customer') || 0);
    const notifState = location.state as { notifTrigger?: number } | null;
    const notifTrigger = Number(notifState?.notifTrigger || 0);
    const navKey = `${location.key}|${notifTrigger}|${location.search}`;

    if ((notifTrigger > 0 || hCustId > 0) && lastNotifNavKeyRef.current !== navKey) {
      lastNotifNavKeyRef.current = navKey;
      setEditModal({ open: false, id: 0 });
      setDetailId(0);
      setPage(1);
      setQ(qp);
      setStatus('All');
      setStage(sp === 'CUSTOMER' || sp === 'LEAD' ? sp : 'All');
      setRep('All');
      setColFilters(EMPTY_COL_FILTERS);
      setNotifHighlight(
        hCustId > 0 || qp ? { id: hCustId, q: qp, trigger: notifTrigger || Date.now() } : null
      );
      setReloadNonce((n) => n + 1);
      return;
    }

    if (qp) {
      setPage(1);
      setQ(qp);
    }
    if (sp === 'CUSTOMER' || sp === 'LEAD') {
      setPage(1);
      setStage(sp);
    }
  }, [searchParams, location.key, location.search, location.state]);
  const limit = 25;

  const [rows, setRows] = useState<CustomerRow[]>([]);
  const [total, setTotal] = useState(0);
  const [reps, setReps] = useState<string[]>([]);
  const [loading, setLoading] = useState(true);

  const [editModal, setEditModal] = useState<{ open: boolean; id: number }>({ open: false, id: 0 });
  const [detailId, setDetailId] = useState<number>(0);
  const [detailData, setDetailData] = useState<any>(null);
  const [detailTab, setDetailTab] = useState<'overview' | 'notes' | 'orders' | 'invoices' | 'payments' | 'transactions'>('overview');
  const [noteInput, setNoteInput] = useState('');
  const [savingNote, setSavingNote] = useState(false);

  const loadList = useCallback(async () => {
    setLoading(true);
    try {
      const res = await customerService.list({ q, status, rep, stage, page, limit });
      if (res?.success && res.data) {
        setRows(res.data.rows || []);
        setTotal(res.data.total || 0);
        setReps(res.data.reps || []);
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to load customers.', 'error');
    } finally {
      setLoading(false);
    }
  }, [q, status, rep, stage, page, reloadNonce, notify]);

  useEffect(() => {
    const t = window.setTimeout(loadList, 180);
    return () => window.clearTimeout(t);
  }, [loadList]);

  const loadDetail = useCallback(async (cid: number) => {
    setDetailId(cid);
    setDetailTab('overview');
    setDetailData(null);
    try {
      const res = await customerService.getDetail(cid);
      if (res?.success) {
        setDetailData(res.data);
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to load customer details.', 'error');
    }
  }, [notify]);

  useEffect(() => {
    const rawCid = Number(searchParams.get('customer_id') || 0);
    if (rawCid > 0) {
      loadDetail(rawCid);
      const next = new URLSearchParams(searchParams);
      next.delete('customer_id');
      setSearchParams(next, { replace: true });
    }
  }, [searchParams, setSearchParams, loadDetail]);

  const handleRestoreCustomer = async (cid: number, name: string) => {
    if (!window.confirm(`Restore archived customer "${name}" back to active directory?`)) return;
    try {
      const res = await customerService.restore(cid);
      if (res?.success) {
        notify('Customer restored.', 'success');
        if (detailId === cid) loadDetail(cid);
        loadList();
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to restore customer.', 'error');
    }
  };

  const handleAddNote = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!noteInput.trim() || !detailId) return;
    setSavingNote(true);
    try {
      const res = await customerService.addNote(detailId, noteInput.trim());
      if (res?.success) {
        setNoteInput('');
        notify('Customer note added.', 'success');
        loadDetail(detailId);
      }
    } catch (err: any) {
      notify(err?.message || 'Failed to save note.', 'error');
    } finally {
      setSavingNote(false);
    }
  };

  const handleDeleteCustomer = async (cid: number, name: string) => {
    if (!window.confirm(`Archive customer "${name}"?`)) return;
    try {
      const res = await customerService.archive(cid);
      if (res?.success) {
        notify('Customer archived.', 'success');
        if (detailId === cid) setDetailId(0);
        loadList();
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to archive customer.', 'error');
    }
  };

  const hasColFilters = useMemo(
    () => Object.values(colFilters).some((v) => v.trim() !== ''),
    [colFilters],
  );
  const hasFilters = Boolean(q || status !== 'All' || stage !== 'All' || rep !== 'All' || hasColFilters);

  const handleClearFilters = () => {
    setQ('');
    setStatus('All');
    setStage('All');
    setRep('All');
    setPage(1);
    setColFilters(EMPTY_COL_FILTERS);
    if (searchParams.has('q') || searchParams.has('stage')) {
      const next = new URLSearchParams(searchParams);
      next.delete('q');
      next.delete('stage');
      setSearchParams(next, { replace: true });
    }
  };

  const displayedRows = useMemo(() => {
    const fNo = colFilters.no.trim().toLowerCase();
    const fName = colFilters.name.trim().toLowerCase();
    const fRep = colFilters.rep.trim().toLowerCase();
    const fContact = colFilters.contact.trim().toLowerCase();
    const fEmail = colFilters.email.trim().toLowerCase();
    const fStatus = colFilters.status.trim().toLowerCase();

    if (!fNo && !fName && !fRep && !fContact && !fEmail && !fStatus) {
      return rows;
    }

    return rows.filter((c) => {
      if (fNo && !(c.customer_no || '').toLowerCase().includes(fNo)) return false;
      if (fName) {
        const nameHaystack = `${c.customer_name || ''} ${c.dba || ''}`.toLowerCase();
        if (!nameHaystack.includes(fName)) return false;
      }
      if (fRep && !(c.sales_rep || '').toLowerCase().includes(fRep)) return false;
      if (fContact) {
        const contactHaystack = `${c.customer_contact || ''} ${c.customer_phone || ''} ${c.direct_number || ''}`.toLowerCase();
        if (!contactHaystack.includes(fContact)) return false;
      }
      if (fEmail && !(c.customer_email || '').toLowerCase().includes(fEmail)) return false;
      if (fStatus && !(c.pharmacy_status || 'ACTIVE').toLowerCase().includes(fStatus)) return false;
      return true;
    });
  }, [rows, colFilters]);

  useEffect(() => {
    if (!notifHighlight || loading || !displayedRows.length) return;
    if (scrolledTriggerRef.current === notifHighlight.trigger) return;
    const hq = notifHighlight.q.trim().toLowerCase();
    const matched = displayedRows.find(
      (c) =>
        (notifHighlight.id > 0 && Number(c.customer_id) === notifHighlight.id) ||
        (hq && `${c.customer_name || ''} ${c.customer_no || ''}`.toLowerCase().includes(hq))
    );
    if (!matched) return;
    const triggerVal = notifHighlight.trigger;
    const t = window.setTimeout(() => {
      const el = document.querySelector(`[data-notif-row-id="cust-${matched.customer_id}"]`);
      if (el) {
        scrolledTriggerRef.current = triggerVal;
        el.scrollIntoView({ behavior: 'smooth', block: 'center' });
      }
    }, 60);
    return () => window.clearTimeout(t);
  }, [notifHighlight, loading, displayedRows]);

  return (
    <div className="cust-page">
      <div className="cust-inner">
        <header className="cust-header">
          <div className="cust-header__titles">
            <h1 className="cust-title">Customers &amp; Pharmacies</h1>
            <p className="cust-subtitle">Unified directory with notes, payment profiles, invoices, and orders</p>
          </div>
          {canManageCustomers && (
            <div className="cust-header__actions">
              <button
                type="button"
                onClick={() => setEditModal({ open: true, id: 0 })}
                className="cust-btn cust-btn--primary"
              >
                <Plus />
                <span>Register customer</span>
              </button>
            </div>
          )}
        </header>

        <section className="cust-card" aria-labelledby="customerDirectoryTitle">
          <div className="cust-card-head">
            <div className="cust-card-head__left">
              <span className="cust-card-icon" aria-hidden="true">
                <Users />
              </span>
              <h2 id="customerDirectoryTitle" className="cust-card-title">Customer Directory</h2>
              <span className="cust-count-pill">{total} customers</span>
              {notifHighlight && (
                <span className="cust-notif-focus-pill">
                  <span>Highlighted: {notifHighlight.q || `Customer #${notifHighlight.id}`}</span>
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

            <div className="cust-card-head__right cu-head-filters">
              <select
                value={stage}
                onChange={(e) => {
                  setPage(1);
                  setStage(e.target.value);
                }}
                className="cust-select cu-filter-select"
                aria-label="Filter by customer stage"
              >
                <option value="All">All Stages</option>
                <option value="CUSTOMER">Customers</option>
                <option value="LEAD">Lead Customers</option>
              </select>

              <select
                value={status}
                onChange={(e) => {
                  setPage(1);
                  setStatus(e.target.value);
                }}
                className="cust-select cu-filter-select"
                aria-label="Filter by status"
              >
                <option value="All">All Statuses</option>
                <option value="ACTIVE">ACTIVE</option>
                <option value="INACTIVE">INACTIVE</option>
                <option value="ON HOLD">ON HOLD</option>
                <option value="ARCHIVED">ARCHIVED</option>
              </select>

              <select
                value={rep}
                onChange={(e) => {
                  setPage(1);
                  setRep(e.target.value);
                }}
                className="cust-select cu-filter-select"
                aria-label="Filter by account owner"
              >
                <option value="All">All Account Owners</option>
                {reps.map((r) => (
                  <option key={r} value={r}>{r}</option>
                ))}
              </select>

              {hasFilters && (
                <button
                  type="button"
                  onClick={handleClearFilters}
                  className="cust-btn cust-btn--ghost"
                >
                  <XCircle />
                  <span>Clear filters</span>
                </button>
              )}
            </div>
          </div>

          <div className="cust-toolbar">
            <div className="cust-search">
              <Search aria-hidden="true" />
              <input
                type="text"
                value={q}
                onChange={(e) => {
                  setPage(1);
                  setQ(e.target.value);
                }}
                placeholder="Search name, CUS#, DBA, phone, email..."
                aria-label="Search customers"
                className="cust-input cu-search-input"
              />
              {q && (
                <button
                  type="button"
                  onClick={() => {
                    setPage(1);
                    setQ('');
                  }}
                  className="cu-search-clear"
                  aria-label="Clear search"
                  title="Clear search"
                >
                  <X />
                </button>
              )}
            </div>
            {hasColFilters && (
              <span className="cust-count-pill cust-count-pill--amber">
                {displayedRows.length} of {rows.length} on page
              </span>
            )}
          </div>

          <div className="cust-table-scroll erp-scroll-thin">
            <table className="cust-table">
              <thead>
                <tr className="cust-col-row">
                  <th>No.</th>
                  <th>Pharmacy Name</th>
                  <th>Account Owner</th>
                  <th>Contact &amp; Phone</th>
                  <th>Email</th>
                  <th>Status</th>
                  <th className="cust-right">Actions</th>
                </tr>
                <tr className="cust-filter-row">
                  <th>
                    <input
                      type="text"
                      value={colFilters.no}
                      onChange={(e) => setColFilters((prev) => ({ ...prev, no: e.target.value }))}
                      placeholder="Search"
                      aria-label="Filter No."
                    />
                  </th>
                  <th>
                    <input
                      type="text"
                      value={colFilters.name}
                      onChange={(e) => setColFilters((prev) => ({ ...prev, name: e.target.value }))}
                      placeholder="Search"
                      aria-label="Filter Pharmacy Name"
                    />
                  </th>
                  <th>
                    <input
                      type="text"
                      value={colFilters.rep}
                      onChange={(e) => setColFilters((prev) => ({ ...prev, rep: e.target.value }))}
                      placeholder="Search"
                      aria-label="Filter Account Owner"
                    />
                  </th>
                  <th>
                    <input
                      type="text"
                      value={colFilters.contact}
                      onChange={(e) => setColFilters((prev) => ({ ...prev, contact: e.target.value }))}
                      placeholder="Search"
                      aria-label="Filter Contact & Phone"
                    />
                  </th>
                  <th>
                    <input
                      type="text"
                      value={colFilters.email}
                      onChange={(e) => setColFilters((prev) => ({ ...prev, email: e.target.value }))}
                      placeholder="Search"
                      aria-label="Filter Email"
                    />
                  </th>
                  <th>
                    <input
                      type="text"
                      value={colFilters.status}
                      onChange={(e) => setColFilters((prev) => ({ ...prev, status: e.target.value }))}
                      placeholder="Search"
                      aria-label="Filter Status"
                    />
                  </th>
                  <th className="cust-right" />
                </tr>
              </thead>
              <tbody>
                {loading ? (
                  Array.from({ length: 6 }).map((_, rIdx) => (
                    <tr key={`skel-${rIdx}`} aria-hidden="true">
                      <td><span className="cust-skel-bar" style={{ width: '74px' }} /></td>
                      <td>
                        <div className="cu-skel-pharm">
                          <span className="cust-skel-bar cu-skel-avatar" />
                          <span className="cust-skel-bar" style={{ width: '72%' }} />
                        </div>
                      </td>
                      <td><span className="cust-skel-bar" style={{ width: '68%' }} /></td>
                      <td><span className="cust-skel-bar" style={{ width: '78%' }} /></td>
                      <td><span className="cust-skel-bar" style={{ width: '82%' }} /></td>
                      <td><span className="cust-skel-bar" style={{ width: '64px' }} /></td>
                      <td className="cust-right">
                        <div className="cu-skel-actions">
                          <span className="cust-skel-bar cu-skel-btn" />
                          <span className="cust-skel-bar cu-skel-btn" />
                        </div>
                      </td>
                    </tr>
                  ))
                ) : !displayedRows.length ? (
                  <tr>
                    <td colSpan={7} className="cust-empty-cell">
                      <div className="cust-empty-box">
                        {hasFilters ? 'No customers matched filters.' : 'No customers found.'}
                      </div>
                    </td>
                  </tr>
                ) : (
                  displayedRows.map((c, idx) => {
                    const isHighlighted = Boolean(
                      notifHighlight &&
                        ((notifHighlight.id > 0 && Number(c.customer_id) === notifHighlight.id) ||
                          (notifHighlight.q &&
                            `${c.customer_name || ''} ${c.customer_no || ''}`
                              .toLowerCase()
                              .includes(notifHighlight.q.trim().toLowerCase())))
                    );
                    return (
                    <tr
                      key={c.customer_id}
                      data-notif-row-id={`cust-${c.customer_id}`}
                      className={isHighlighted ? 'cust-row--notif-highlight' : undefined}
                    >
                      <td>
                        {c.customer_no ? (
                          <span className="cust-no-chip" title={c.customer_no}>{c.customer_no}</span>
                        ) : (
                          <span className="cust-empty-dash" aria-label="Empty">—</span>
                        )}
                      </td>
                      <td>
                        <button
                          type="button"
                          onClick={() => loadDetail(c.customer_id)}
                          className="cust-pharm-cell cu-pharm-btn"
                          title={c.customer_name}
                        >
                          <span className={`cust-avatar cust-avatar--${idx % 7}`} aria-hidden="true">
                            {getInitials(c.customer_name)}
                          </span>
                          <span className="cu-pharm-text">
                            <span className="cust-pharm-name">
                              {c.customer_name}
                              {String(c.customer_stage || '').toUpperCase() === 'LEAD' && (
                                <span className="cust-status-pill cust-status-pill--pending ml-2">LEAD</span>
                              )}
                              {c.payment_terms_label && (
                                <span className="cust-sub ml-2">({c.payment_terms_label})</span>
                              )}
                            </span>
                            {c.dba && <span className="cust-sub">DBA: {c.dba}</span>}
                          </span>
                        </button>
                      </td>
                      <td>
                        {c.sales_rep ? (
                          <span className="cust-plain">{c.sales_rep}</span>
                        ) : (
                          <span className="cust-empty-dash" aria-label="Empty">—</span>
                        )}
                      </td>
                      <td>
                        {c.customer_contact || c.customer_phone || c.direct_number ? (
                          <div className="cu-contact-cell">
                            {c.customer_contact ? (
                              <span className="cust-contact">{c.customer_contact}</span>
                            ) : (
                              <span className="cust-empty-dash" aria-label="Empty">—</span>
                            )}
                            {(c.customer_phone || c.direct_number) && (
                              <span className="cust-sub">{c.customer_phone || c.direct_number}</span>
                            )}
                          </div>
                        ) : (
                          <span className="cust-empty-dash" aria-label="Empty">—</span>
                        )}
                      </td>
                      <td>
                        {c.customer_email ? (
                          <span className="cust-email">{c.customer_email}</span>
                        ) : (
                          <span className="cust-empty-dash" aria-label="Empty">—</span>
                        )}
                      </td>
                      <td>
                        {Number(c.is_deleted) === 1 ? (
                          <StatusBadge status="ARCHIVED" />
                        ) : (
                          <StatusBadge status={c.pharmacy_status || 'ACTIVE'} />
                        )}
                      </td>
                      <td className="cust-right">
                        <div className="cust-row-actions">
                          <button
                            type="button"
                            onClick={() => loadDetail(c.customer_id)}
                            className="cust-icon-btn"
                            title="Profile"
                            aria-label={`View profile for ${c.customer_name}`}
                          >
                            <Eye />
                          </button>
                          {canDelete && Number(c.is_deleted) !== 1 && (
                            <Link
                              to={`/payments/customer/${c.customer_id}`}
                              className="cust-icon-btn cust-icon-btn--teal"
                              title="Customer Payment Vault"
                              aria-label={`Open payment page for ${c.customer_name}`}
                            >
                              <CreditCard />
                            </Link>
                          )}
                          {Number(c.is_deleted) !== 1 && canEditQuotes && (
                            <Link
                              to={`/erp?view=new_quote&customer_id=${c.customer_id}`}
                              className="cust-icon-btn"
                              title="New Quote (+ Quote)"
                              aria-label={`New quote for ${c.customer_name}`}
                            >
                              <FileText />
                            </Link>
                          )}
                          {Number(c.is_deleted) !== 1 && (
                            <Link
                              to={`/erp?view=new_sales_order&customer_id=${c.customer_id}`}
                              className="cust-icon-btn cust-icon-btn--teal"
                              title="New Sales Order (+ SO)"
                              aria-label={`New sales order for ${c.customer_name}`}
                            >
                              <FilePlus2 />
                            </Link>
                          )}
                          {canManageCustomers && Number(c.is_deleted) !== 1 && (
                            <Link
                              to={`/erp?view=customer_statement&customer_id=${c.customer_id}`}
                              className="cust-icon-btn"
                              title="View Customer Statement"
                              aria-label={`View statement for ${c.customer_name}`}
                            >
                              <BookOpen />
                            </Link>
                          )}
                          {canManageCustomers && Number(c.is_deleted) !== 1 && (
                            <button
                              type="button"
                              onClick={() => setEditModal({ open: true, id: c.customer_id })}
                              className="cust-icon-btn cust-icon-btn--warning"
                              title="Edit"
                              aria-label={`Edit ${c.customer_name}`}
                            >
                              <Pencil />
                            </button>
                          )}
                          {canDelete && Number(c.is_deleted) === 1 && (
                            <button
                              type="button"
                              onClick={() => handleRestoreCustomer(c.customer_id, c.customer_name)}
                              className="cust-icon-btn cust-icon-btn--teal"
                              title="Restore archived customer"
                              aria-label={`Restore ${c.customer_name}`}
                            >
                              <RotateCcw />
                            </button>
                          )}
                          {canDelete && Number(c.is_deleted) !== 1 && (
                            <button
                              type="button"
                              onClick={() => handleDeleteCustomer(c.customer_id, c.customer_name)}
                              className="cust-icon-btn cust-icon-btn--danger"
                              title="Archive customer"
                              aria-label={`Archive ${c.customer_name}`}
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

        {/* Customer 360 Detail Modal */}
        <Modal
          open={detailId > 0}
          onClose={() => setDetailId(0)}
          title={detailData?.customer?.customer_name || 'Customer Profile'}
          subtitle={
            detailData?.customer
              ? `${detailData.customer.customer_no ? `${detailData.customer.customer_no} • ` : ''}Owner: ${detailData.customer.sales_rep || 'Unassigned'}`
              : 'Loading...'
          }
          size="xl"
          icon={<Building2 />}
          tone="indigo"
          footer={
            <>
              {detailData?.customer && Number(detailData.customer.is_deleted) !== 1 && (
                <>
                  {canEditQuotes && (
                    <Link
                      to={`/erp?view=new_quote&customer_id=${detailId}`}
                      className="cust-btn cust-btn--secondary"
                    >
                      <FileText />
                      <span>+ Quote</span>
                    </Link>
                  )}
                  <Link
                    to={`/erp?view=new_sales_order&customer_id=${detailId}`}
                    className="cust-btn cust-btn--secondary"
                  >
                    <FilePlus2 />
                    <span>+ SO</span>
                  </Link>
                  {canManageCustomers && (
                    <Link
                      to={`/erp?view=customer_statement&customer_id=${detailId}`}
                      className="cust-btn cust-btn--secondary"
                    >
                      <BookOpen />
                      <span>Statement</span>
                    </Link>
                  )}
                </>
              )}
              {canManageCustomers && detailData?.customer && (
                <button
                  type="button"
                  onClick={() => setEditModal({ open: true, id: detailId })}
                  className="cust-btn cust-btn--secondary"
                >
                  <Pencil />
                  <span>Edit customer</span>
                </button>
              )}
              <button
                type="button"
                onClick={() => setDetailId(0)}
                className="cust-btn cust-btn--primary"
              >
                Close
              </button>
            </>
          }
        >
          {!detailData ? (
            <div className="cu-detail-body" aria-busy="true">
              <span className="sr-only">Loading customer details...</span>
              <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div className="cust-info-card space-y-2.5">
                  <span className="cust-skel-bar" style={{ width: '44%' }} />
                  <span className="cust-skel-bar" style={{ width: '80%' }} />
                  <span className="cust-skel-bar" style={{ width: '66%' }} />
                  <span className="cust-skel-bar" style={{ width: '88%' }} />
                </div>
                <div className="cust-info-card space-y-2.5">
                  <span className="cust-skel-bar" style={{ width: '48%' }} />
                  <span className="cust-skel-bar" style={{ width: '74%' }} />
                  <span className="cust-skel-bar" style={{ width: '60%' }} />
                </div>
              </div>
            </div>
          ) : (
            <div className="cu-detail-body">
              <div className="cu-detail-tabs-wrap">
                <div className="cust-tabs" role="tablist" aria-label="Customer 360 sections">
                  <button
                    type="button"
                    role="tab"
                    aria-selected={detailTab === 'overview'}
                    onClick={() => setDetailTab('overview')}
                    className={`cust-tab ${detailTab === 'overview' ? 'cust-tab--active' : ''}`}
                  >
                    <Building2 />
                    <span>Overview</span>
                  </button>
                  <button
                    type="button"
                    role="tab"
                    aria-selected={detailTab === 'notes'}
                    onClick={() => setDetailTab('notes')}
                    className={`cust-tab ${detailTab === 'notes' ? 'cust-tab--active' : ''}`}
                  >
                    <MessageSquare />
                    <span>Notes</span>
                    <span className="cust-tab__count">{detailData.notes?.length || 0}</span>
                  </button>
                  <button
                    type="button"
                    role="tab"
                    aria-selected={detailTab === 'payments'}
                    onClick={() => setDetailTab('payments')}
                    className={`cust-tab ${detailTab === 'payments' ? 'cust-tab--active' : ''}`}
                  >
                    <CreditCard />
                    <span>Payment Info</span>
                    <span className="cust-tab__count">{detailData.payments?.length || 0}</span>
                  </button>
                  <button
                    type="button"
                    role="tab"
                    aria-selected={detailTab === 'orders'}
                    onClick={() => setDetailTab('orders')}
                    className={`cust-tab ${detailTab === 'orders' ? 'cust-tab--active' : ''}`}
                  >
                    <ShoppingBag />
                    <span>Orders</span>
                    <span className="cust-tab__count">{detailData.sales_orders?.length || 0}</span>
                  </button>
                  <button
                    type="button"
                    role="tab"
                    aria-selected={detailTab === 'invoices'}
                    onClick={() => setDetailTab('invoices')}
                    className={`cust-tab ${detailTab === 'invoices' ? 'cust-tab--active' : ''}`}
                  >
                    <FileText />
                    <span>Invoices</span>
                    <span className="cust-tab__count">{detailData.invoices?.length || 0}</span>
                  </button>
                  <button
                    type="button"
                    role="tab"
                    aria-selected={detailTab === 'transactions'}
                    onClick={() => setDetailTab('transactions')}
                    className={`cust-tab ${detailTab === 'transactions' ? 'cust-tab--active' : ''}`}
                  >
                    <ArrowLeftRight />
                    <span>Payments</span>
                    <span className="cust-tab__count">{detailData.transactions?.length || 0}</span>
                  </button>
                </div>
              </div>

              {detailTab === 'overview' && (
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                  <div className="cust-info-card">
                    <div className="cust-info-card__label">Contact &amp; Billing</div>
                    <div className="cust-kv">
                      <span>Contact</span>
                      <span>
                        {detailData.customer.customer_contact || (
                          <span className="cust-empty-dash" aria-label="Empty">—</span>
                        )}
                      </span>
                    </div>
                    <div className="cust-kv">
                      <span>Phone</span>
                      <span>
                        {detailData.customer.customer_phone || (
                          <span className="cust-empty-dash" aria-label="Empty">—</span>
                        )}
                      </span>
                    </div>
                    <div className="cust-kv">
                      <span>Email</span>
                      <span>
                        {detailData.customer.customer_email ? (
                          <span className="cust-email">{detailData.customer.customer_email}</span>
                        ) : (
                          <span className="cust-empty-dash" aria-label="Empty">—</span>
                        )}
                      </span>
                    </div>
                    <div className="cust-kv">
                      <span>Billing Address</span>
                      <span>
                        {detailData.customer.billing_address || (
                          <span className="cust-empty-dash" aria-label="Empty">—</span>
                        )}
                      </span>
                    </div>
                    <div className="cust-kv">
                      <span>Shipping Address</span>
                      <span>
                        {detailData.customer.shipping_address || (
                          <span className="cust-empty-dash" aria-label="Empty">—</span>
                        )}
                      </span>
                    </div>
                  </div>

                  <div className="cust-info-card">
                    <div className="cust-info-card__label">Additional Contacts</div>
                    {!detailData.contacts?.length ? (
                      <div className="cust-plain">No structured contacts recorded yet.</div>
                    ) : (
                      <div className="cu-contact-list">
                        {detailData.contacts.map((ct: any) => (
                          <div key={ct.contact_id} className="cu-contact-item">
                            <div className="cu-contact-item__top">
                              <span className="cu-contact-item__name">{ct.contact_name}</span>
                              {ct.role_title && (
                                <span className="cu-contact-item__role">{ct.role_title}</span>
                              )}
                            </div>
                            {(ct.email || ct.phone) && (
                              <div className="cu-contact-item__meta">
                                {ct.email || ''}
                                {ct.email && ct.phone ? ' • ' : ''}
                                {ct.phone || ''}
                              </div>
                            )}
                          </div>
                        ))}
                      </div>
                    )}
                  </div>
                </div>
              )}

              {detailTab === 'notes' && (
                <div>
                  <div className="cust-notes-box erp-scroll-thin">
                    {!detailData.notes?.length ? (
                      <div className="cu-notes-empty">
                        <MessageSquare aria-hidden="true" />
                        <span>No notes yet.</span>
                      </div>
                    ) : (
                      <div className="cu-notes-list">
                        {detailData.notes.map((n: any) => (
                          <div key={n.notes_id} className="cust-note">
                            <div className="cu-note-head">
                              <span className="cu-note-author">{n.user_name}</span>
                              <span className="cust-sub">{n.date}</span>
                            </div>
                            <p className="cu-note-body">{n.notes}</p>
                          </div>
                        ))}
                      </div>
                    )}
                  </div>

                  {canManageCustomers && (
                    <form onSubmit={handleAddNote} className="cu-note-form">
                      <input
                        type="text"
                        value={noteInput}
                        onChange={(e) => setNoteInput(e.target.value)}
                        placeholder="Add internal customer note..."
                        aria-label="Internal customer note"
                        className="cust-input"
                      />
                      <button
                        type="submit"
                        disabled={savingNote || !noteInput.trim()}
                        className="cust-btn cust-btn--primary"
                      >
                        <MessageSquarePlus />
                        <span>{savingNote ? 'Saving...' : 'Add Note'}</span>
                      </button>
                    </form>
                  )}
                </div>
              )}

              {detailTab === 'payments' && (
                <div className="space-y-3">
                  {(user?.role === 'ADMIN' || user?.role === 'ACCOUNTING') && detailId > 0 && (
                    <div className="flex flex-wrap items-center justify-between gap-2 px-1">
                      <span className="text-xs text-slate-500 dark:text-slate-400">
                        Manage saved CC/ACH methods, manual authorizations, and detailed card charge logs on this pharmacy&rsquo;s payment page.
                      </span>
                      <Link
                        to={`/payments/customer/${detailId}`}
                        className="cust-btn cust-btn--primary !py-1.5 !px-3 !text-xs"
                      >
                        <ExternalLink className="w-3.5 h-3.5" /> Open Customer Payment Page
                      </Link>
                    </div>
                  )}
                  <div className="cust-table-scroll erp-scroll-thin">
                    <table className="cust-table">
                    <thead>
                      <tr className="cust-col-row">
                        <th>MOP</th>
                        <th>Terms</th>
                        <th>Card / Bank</th>
                        <th>Last 4 / Routing</th>
                        <th>Status</th>
                      </tr>
                    </thead>
                    <tbody>
                      {!detailData.payments?.length ? (
                        <tr>
                          <td colSpan={5} className="cust-empty-cell">
                            <div className="cust-empty-box">No payment methods on file.</div>
                          </td>
                        </tr>
                      ) : (
                        detailData.payments.map((p: any) => (
                          <tr key={p.pay_id}>
                            <td className="font-semibold">{p.customer_mop}</td>
                            <td>{p.payment_terms}</td>
                            <td>
                              {p.card_name || p.bank_name || (
                                <span className="cust-empty-dash" aria-label="Empty">—</span>
                              )}
                            </td>
                            <td>
                              {p.customer_cc_last4 ? (
                                <div className="flex flex-col items-start gap-1">
                                  <span className="cust-mono">•••• {p.customer_cc_last4}</span>
                                  {String(p.customer_mop || '').toUpperCase() === 'CREDIT CARD' && (
                                    <CardValidationPill
                                      brand={p.card_brand}
                                      isValid={p.card_is_valid}
                                      isTest={p.card_is_test}
                                      riskLevel={p.card_risk_level}
                                    />
                                  )}
                                </div>
                              ) : p.routing_number ? (
                                <span className="cust-mono">{p.routing_number}</span>
                              ) : (
                                <span className="cust-empty-dash" aria-label="Empty">—</span>
                              )}
                            </td>
                            <td>
                              <StatusBadge status={p.customer_status} />
                            </td>
                          </tr>
                        ))
                      )}
                    </tbody>
                  </table>
                </div>
                </div>
              )}

              {detailTab === 'orders' && (
                <div className="cust-table-scroll erp-scroll-thin">
                  <table className="cust-table">
                    <thead>
                      <tr className="cust-col-row">
                        <th>Order #</th>
                        <th>Date</th>
                        <th className="cust-right">Total</th>
                        <th>Delivery</th>
                        <th>Assigned</th>
                        <th className="cust-right">File</th>
                      </tr>
                    </thead>
                    <tbody>
                      {!detailData.sales_orders?.length ? (
                        <tr>
                          <td colSpan={6} className="cust-empty-cell">
                            <div className="cust-empty-box">No orders found.</div>
                          </td>
                        </tr>
                      ) : (
                        detailData.sales_orders.map((s: any) => {
                          const hasOrderFile = Boolean(s.view_url || s.download_url);
                          return (
                            <tr key={s.sales_order}>
                              <td>
                                <span className="cust-no-chip">{s.order_no}</span>
                              </td>
                              <td>{fmtDate(s.sales_date)}</td>
                              <td className="cust-right cust-num">{fmtMoney(s.total_amount)}</td>
                              <td>
                                <StatusBadge status={s.delivery_status} />
                              </td>
                              <td>
                                {s.assigned_to || (
                                  <span className="cust-empty-dash" aria-label="Empty">—</span>
                                )}
                              </td>
                              <td className="cust-right">
                                {hasOrderFile ? (
                                  <div className="cust-row-actions" style={{ justifyContent: 'flex-end' }}>
                                    <a
                                      href={s.view_url || s.download_url}
                                      target="_blank"
                                      rel="noreferrer"
                                      className="cust-link cu-pdf-link"
                                      title="View Sales Order PDF"
                                    >
                                      <span>View</span>
                                      <ExternalLink />
                                    </a>
                                    {s.download_url && (
                                      <a
                                        href={s.download_url}
                                        download
                                        className="cust-icon-btn cust-icon-btn--teal"
                                        title="Download Sales Order PDF"
                                        aria-label={`Download ${s.order_no}`}
                                      >
                                        <FileDown />
                                      </a>
                                    )}
                                  </div>
                                ) : (
                                  <span className="cust-empty-dash" aria-label="Empty">—</span>
                                )}
                              </td>
                            </tr>
                          );
                        })
                      )}
                    </tbody>
                  </table>
                </div>
              )}

              {detailTab === 'invoices' && (
                <div className="cust-table-scroll erp-scroll-thin">
                  <table className="cust-table">
                    <thead>
                      <tr className="cust-col-row">
                        <th>Invoice #</th>
                        <th>Status</th>
                        <th>Assigned</th>
                        <th>Uploaded</th>
                        <th className="cust-right">File</th>
                      </tr>
                    </thead>
                    <tbody>
                      {!detailData.invoices?.length ? (
                        <tr>
                          <td colSpan={5} className="cust-empty-cell">
                            <div className="cust-empty-box">No invoices found.</div>
                          </td>
                        </tr>
                      ) : (
                        detailData.invoices.map((i: any) => {
                          const viewHref = i.view_url || i.download_url;
                          const dlHref = i.download_url || i.view_url;
                          return (
                            <tr key={i.invoice_id}>
                              <td>
                                <span className="cust-no-chip">{i.invoice_no}</span>
                              </td>
                              <td>
                                <StatusBadge status={i.status} />
                              </td>
                              <td>
                                {i.assigned_to || (
                                  <span className="cust-empty-dash" aria-label="Empty">—</span>
                                )}
                              </td>
                              <td>{fmtDate(i.date_uploaded)}</td>
                              <td className="cust-right">
                                {viewHref || dlHref ? (
                                  <div className="cust-row-actions" style={{ justifyContent: 'flex-end' }}>
                                    {viewHref && (
                                      <a
                                        href={viewHref}
                                        target="_blank"
                                        rel="noreferrer"
                                        className="cust-link cu-pdf-link"
                                        title="View Invoice PDF"
                                      >
                                        <span>View</span>
                                        <ExternalLink />
                                      </a>
                                    )}
                                    {dlHref && (
                                      <a
                                        href={dlHref}
                                        download
                                        className="cust-icon-btn cust-icon-btn--teal"
                                        title="Download Invoice PDF"
                                        aria-label={`Download ${i.invoice_no}`}
                                      >
                                        <FileDown />
                                      </a>
                                    )}
                                  </div>
                                ) : (
                                  <span className="cust-empty-dash" aria-label="Empty">—</span>
                                )}
                              </td>
                            </tr>
                          );
                        })
                      )}
                    </tbody>
                  </table>
                </div>
              )}

              {detailTab === 'transactions' && (
                <div className="cust-table-scroll erp-scroll-thin">
                  <table className="cust-table">
                    <thead>
                      <tr className="cust-col-row">
                        <th>Date</th>
                        <th>Trans #</th>
                        <th>Invoice</th>
                        <th className="cust-right">Amount</th>
                        <th>Status</th>
                      </tr>
                    </thead>
                    <tbody>
                      {!detailData.transactions?.length ? (
                        <tr>
                          <td colSpan={5} className="cust-empty-cell">
                            <div className="cust-empty-box">No transactions found.</div>
                          </td>
                        </tr>
                      ) : (
                        detailData.transactions.map((t: any) => (
                          <tr key={t.trans_id}>
                            <td>{fmtDate(t.trans_date)}</td>
                            <td>
                              <span className="cust-mono">{t.trans_no}</span>
                            </td>
                            <td>
                              {t.trans_invoice || (
                                <span className="cust-empty-dash" aria-label="Empty">—</span>
                              )}
                            </td>
                            <td className="cust-right cust-num">{fmtMoney(t.trans_sales)}</td>
                            <td>
                              <StatusBadge status={t.trans_status} />
                            </td>
                          </tr>
                        ))
                      )}
                    </tbody>
                  </table>
                </div>
              )}
            </div>
          )}
        </Modal>

        <ErpCustomerModal
          open={editModal.open}
          customerId={editModal.id}
          onClose={() => setEditModal({ open: false, id: 0 })}
          onSaved={(_saved) => {
            // If creating a new customer (id was 0), reset filters and page to show the new customer
            if (editModal.id === 0) {
              setQ('');
              setStatus('All');
              setStage('All');
              setRep('All');
              setPage(1);
              setColFilters(EMPTY_COL_FILTERS);
            }
            loadList();
            if (detailId > 0) loadDetail(detailId);
          }}
        />
      </div>
    </div>
  );
};

import React, { useCallback, useEffect, useMemo, useState } from 'react';
import {
  AlertTriangle,
  CheckCircle2,
  Eye,
  Pencil,
  Search,
  Trash2,
  X,
  XCircle,
} from 'lucide-react';
import { agingService } from '../../../services';
import { fmtMoney } from '../../../lib/format';
import { withLegacySelectOption } from '../../../lib/trackerOptions';
import { useToast } from '../../../context/ToastContext';
import { Modal } from '../../../components/Modal';
import { Pagination } from '../../../components/Pagination';
import { StatusBadge } from '../../../components/StatusBadge';
import {
  type CustomerOption,
  PAYMENT_STATUS_OPTIONS,
  REVIEW_PAGE_SIZE,
  type ReviewTab,
  type UnappliedFilter,
  normalizePharmacyClient,
  sanitizeDateInput,
} from '../agingHelpers';
import { CustomerPickerField } from './CustomerPickerField';

interface AgingReviewModalProps {
  open: boolean;
  initialTab: ReviewTab;
  onClose: () => void;
  month: string;
  monthLabel: string;
  isClosed: boolean;
  canResolveReview: boolean;
  canEditTerms: boolean;
  customersList: CustomerOption[];
  needsReview: any;
  allRows: any[];
  onReloadReport: () => void;
}

export const AgingReviewModal: React.FC<AgingReviewModalProps> = ({
  open,
  initialTab,
  onClose,
  month,
  monthLabel,
  isClosed,
  canResolveReview,
  canEditTerms,
  customersList,
  needsReview,
  allRows,
  onReloadReport,
}) => {
  const { notify } = useToast();
  const [reviewTab, setReviewTab] = useState<ReviewTab>(initialTab);
  const [busy, setBusy] = useState(false);

  const [invSearch, setInvSearch] = useState('');
  const [paySearch, setPaySearch] = useState('');
  const [payFilter, setPayFilter] = useState<UnappliedFilter>('all');
  const [payPage, setPayPage] = useState(1);
  const [termsSearch, setTermsSearch] = useState('');
  const [termsPage, setTermsPage] = useState(1);
  const [selectedTermIds, setSelectedTermIds] = useState<number[]>([]);
  const [bulkTerms, setBulkTerms] = useState<{ label: string; days: string; reason: string }>({
    label: 'NET30',
    days: '30',
    reason: 'Bulk assign customer aging payment terms',
  });
  const [termsEdit, setTermsEdit] = useState<{
    customerId: number;
    name: string;
    label: string;
    days: string;
    reason: string;
  } | null>(null);
  const [revEdit, setRevEdit] = useState<{
    trackerId: number;
    customerId: number;
    accountName: string;
    invNo: string;
    date: string;
    amount: string;
    paymentStatus: string;
    notes: string;
    invoiceFile: string;
    reasons: string[];
  } | null>(null);
  const [payEdit, setPayEdit] = useState<{
    procTrackerId: number;
    customerId: number;
    pharmacyName: string;
    invNumber: string;
    date: string;
    amount: string;
    status: string;
    notes: string;
    invoiceFile: string;
    reason: string;
  } | null>(null);
  const [payLookupInvoices, setPayLookupInvoices] = useState<any[]>([]);
  const [payLookupLoading, setPayLookupLoading] = useState(false);

  useEffect(() => {
    if (open) {
      setReviewTab(initialTab);
      setRevEdit(null);
      setPayEdit(null);
      setTermsEdit(null);
      setPayLookupInvoices([]);
    }
  }, [open, initialTab]);

  const canEditAnyReview = canResolveReview || canEditTerms;

  const flaggedInvoices: any[] = useMemo(
    () => (Array.isArray(needsReview?.items) ? needsReview.items : []),
    [needsReview?.items]
  );
  const unappliedPayments: any[] = useMemo(
    () => (Array.isArray(needsReview?.unapplied_payments) ? needsReview.unapplied_payments : []),
    [needsReview?.unapplied_payments]
  );
  const termsNotSetItems: any[] = useMemo(
    () => (Array.isArray(needsReview?.terms_not_set) ? needsReview.terms_not_set : []),
    [needsReview?.terms_not_set]
  );

  const flaggedCount = Number(needsReview?.count ?? flaggedInvoices.length);
  const flaggedTotal = Number(needsReview?.total_amount ?? 0);
  const unappliedCount = Number(needsReview?.unapplied_count ?? unappliedPayments.length);
  const unappliedTotal = Number(needsReview?.unapplied_total ?? 0);
  const termsNotSetCount = Number(needsReview?.terms_not_set_count ?? termsNotSetItems.length);

  const loadPayLookup = useCallback(
    async (pharmacyName: string) => {
      const targetNorm = normalizePharmacyClient(pharmacyName);
      if (!targetNorm) {
        setPayLookupInvoices([]);
        return;
      }
      const rowMatch = allRows.find(
        (r) =>
          normalizePharmacyClient(r.pharmacy_key) === targetNorm ||
          normalizePharmacyClient(r.pharmacy_name) === targetNorm
      );
      if (!rowMatch?.pharmacy_key) {
        setPayLookupInvoices([]);
        return;
      }
      setPayLookupLoading(true);
      try {
        const res = await agingService.fetchPharmacyDetails(month, rowMatch.pharmacy_key);
        if (res?.success && res.pharmacy) {
          const combined = [
            ...(Array.isArray(res.pharmacy.invoices) ? res.pharmacy.invoices : []),
            ...(Array.isArray(res.pharmacy.future_invoices) ? res.pharmacy.future_invoices : []),
          ];
          setPayLookupInvoices(combined);
        } else {
          setPayLookupInvoices([]);
        }
      } catch {
        setPayLookupInvoices([]);
      } finally {
        setPayLookupLoading(false);
      }
    },
    [allRows, month]
  );

  const filteredFlaggedInvoices = useMemo(() => {
    const q = invSearch.trim().toLowerCase();
    if (!q) return flaggedInvoices;
    return flaggedInvoices.filter((item) => {
      const hay = [
        item.account_name,
        item.inv_no,
        item.date,
        item.payment_status,
        item.notes,
        item.review_reason,
        ...(Array.isArray(item.reasons) ? item.reasons : []),
      ]
        .join(' ')
        .toLowerCase();
      return hay.includes(q);
    });
  }, [flaggedInvoices, invSearch]);

  const unappliedBreakdown = useMemo(() => {
    let future = 0;
    let unmatched = 0;
    for (const p of unappliedPayments) {
      const isFuture = Boolean(p.is_future_prepay) || String(p.reason || '').includes('(enters ');
      if (isFuture) future += 1;
      else unmatched += 1;
    }
    return { future, unmatched };
  }, [unappliedPayments]);

  const filteredUnapplied = useMemo(() => {
    const q = paySearch.trim().toLowerCase();
    return unappliedPayments.filter((p) => {
      const isFuture = Boolean(p.is_future_prepay) || String(p.reason || '').includes('(enters ');
      if (payFilter === 'unmatched' && isFuture) return false;
      if (payFilter === 'future' && !isFuture) return false;
      if (!q) return true;
      const hay = [p.pharmacy_name, p.inv_number, p.date, p.trans_number, p.status, p.reason, p.notes]
        .join(' ')
        .toLowerCase();
      return hay.includes(q);
    });
  }, [unappliedPayments, payFilter, paySearch]);

  const safePayPage = Math.min(payPage, Math.max(1, Math.ceil(filteredUnapplied.length / REVIEW_PAGE_SIZE)));
  const pagedUnapplied = useMemo(() => {
    const start = (safePayPage - 1) * REVIEW_PAGE_SIZE;
    return filteredUnapplied.slice(start, start + REVIEW_PAGE_SIZE);
  }, [filteredUnapplied, safePayPage]);

  const filteredTerms = useMemo(() => {
    const q = termsSearch.trim().toLowerCase();
    if (!q) return termsNotSetItems;
    return termsNotSetItems.filter((tc) => String(tc.pharmacy_name || '').toLowerCase().includes(q));
  }, [termsNotSetItems, termsSearch]);

  const safeTermsPage = Math.min(termsPage, Math.max(1, Math.ceil(filteredTerms.length / REVIEW_PAGE_SIZE)));
  const pagedTerms = useMemo(() => {
    const start = (safeTermsPage - 1) * REVIEW_PAGE_SIZE;
    return filteredTerms.slice(start, start + REVIEW_PAGE_SIZE);
  }, [filteredTerms, safeTermsPage]);

  const handleDismissReview = async (trackerId: number, mode: 'cancel' | 'delete', invLabel: string) => {
    const promptMsg =
      mode === 'cancel'
        ? `Mark "${invLabel || `#${trackerId}`}" as CANCELLED and remove it from Needs Review?`
        : `Delete entry "${invLabel || `#${trackerId}`}" and remove it from Needs Review?`;
    if (!window.confirm(promptMsg)) return;
    setBusy(true);
    try {
      const res = await agingService.dismissReview(
        trackerId,
        mode,
        mode === 'cancel'
          ? 'Marked cancelled via Aging Needs Review queue'
          : 'Removed duplicate/invalid entry via Aging Needs Review queue'
      );
      if (res?.success) {
        notify(res.message || 'Review entry cleared.', 'success');
        if (revEdit?.trackerId === trackerId) setRevEdit(null);
        onReloadReport();
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to clear review entry.', 'error');
    } finally {
      setBusy(false);
    }
  };

  const handleClose = () => {
    setRevEdit(null);
    setPayEdit(null);
    setTermsEdit(null);
    onClose();
  };

  return (
    <Modal
      open={open}
      onClose={handleClose}
      title="Needs Review, Unapplied Payments & Terms Queue"
      subtitle={
        canEditAnyReview
          ? 'Edit and resolve flagged invoices, match unapplied payments, or assign customer payment terms'
          : 'Inspect flagged invoices, unapplied payments, and customers without payment terms'
      }
      icon={<AlertTriangle />}
      tone="amber"
      size="2xl"
      footer={
        <button type="button" onClick={handleClose} className="cust-btn cust-btn--secondary">
          Close
        </button>
      }
    >
      <div className="space-y-4">
        {isClosed && (
          <div className="cust-warning-banner">
            <AlertTriangle className="w-4 h-4 shrink-0 mt-0.5" />
            <span>
              You are viewing a <strong>Closed &amp; Frozen</strong> month ({monthLabel}). Fixes made here update
              live tracker/customer records and open months; reopen this month if you want its frozen snapshot
              recalculated.
            </span>
          </div>
        )}

        <div className="flex flex-wrap items-center justify-between gap-3">
          <div className="cust-tabs" role="tablist" aria-label="Needs Review Categories">
            <button
              type="button"
              role="tab"
              aria-selected={reviewTab === 'invoices'}
              onClick={() => setReviewTab('invoices')}
              className={`cust-tab ${reviewTab === 'invoices' ? 'cust-tab--active' : ''}`}
            >
              <span>Flagged Invoices</span>
              <span className="cust-tab__count">{flaggedCount.toLocaleString()}</span>
            </button>
            <button
              type="button"
              role="tab"
              aria-selected={reviewTab === 'unapplied'}
              onClick={() => setReviewTab('unapplied')}
              className={`cust-tab ${reviewTab === 'unapplied' ? 'cust-tab--active' : ''}`}
            >
              <span>Unapplied Payments</span>
              <span className="cust-tab__count">{unappliedCount.toLocaleString()}</span>
            </button>
            <button
              type="button"
              role="tab"
              aria-selected={reviewTab === 'terms'}
              onClick={() => setReviewTab('terms')}
              className={`cust-tab ${reviewTab === 'terms' ? 'cust-tab--active' : ''}`}
            >
              <span>Missing Payment Terms</span>
              <span className="cust-tab__count">{termsNotSetCount.toLocaleString()}</span>
            </button>
          </div>

          <div className="text-xs text-slate-500 dark:text-slate-400 font-medium">
            {reviewTab === 'invoices' && (
              <span>
                Flagged Total:{' '}
                <strong className="text-slate-900 dark:text-slate-100">{fmtMoney(flaggedTotal)}</strong>
              </span>
            )}
            {reviewTab === 'unapplied' && (
              <span>
                Unapplied Total:{' '}
                <strong className="text-slate-900 dark:text-slate-100">{fmtMoney(unappliedTotal)}</strong>
              </span>
            )}
            {reviewTab === 'terms' && (
              <span>
                Defaulting to <strong>NET30 (30d)</strong> until assigned
              </span>
            )}
          </div>
        </div>

        {reviewTab === 'invoices' && (
          <div className="space-y-4">
            <div className="flex flex-wrap items-center gap-2">
              <div className="cust-search">
                <Search />
                <input
                  type="text"
                  value={invSearch}
                  onChange={(e) => setInvSearch(e.target.value)}
                  placeholder="Search pharmacy, invoice #, notes, reason..."
                  className="cust-input"
                />
              </div>
              {invSearch && (
                <button
                  type="button"
                  onClick={() => setInvSearch('')}
                  className="cust-btn cust-btn--ghost cust-btn--sm"
                >
                  <XCircle />
                  <span>Clear</span>
                </button>
              )}
            </div>

            <div className="cust-table-scroll max-h-72 overflow-y-auto erp-scroll-thin">
              <table className="cust-table">
                <thead>
                  <tr className="cust-col-row">
                    <th>Pharmacy</th>
                    <th>Invoice #</th>
                    <th>Date</th>
                    <th className="cust-right">Amount</th>
                    <th>Reasons &amp; Notes</th>
                    <th className="cust-right">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {!filteredFlaggedInvoices.length ? (
                    <tr>
                      <td colSpan={6} className="cust-empty-cell">
                        <div className="cust-empty-box">
                          {flaggedInvoices.length
                            ? 'No flagged invoices match your search.'
                            : 'No excluded or flagged invoices.'}
                        </div>
                      </td>
                    </tr>
                  ) : (
                    filteredFlaggedInvoices.map((item) => {
                      const rowAmt = item.total_amount ?? item.amount ?? 0;
                      const isEditingThis = revEdit?.trackerId === Number(item.mgptracker_id);
                      return (
                        <tr
                          key={item.mgptracker_id}
                          className={isEditingThis ? 'bg-amber-50/70 dark:bg-amber-950/30' : ''}
                        >
                          <td>
                            <div className="font-semibold">
                              {item.account_name || (
                                <span className="text-amber-600 dark:text-amber-400">Missing Pharmacy</span>
                              )}
                            </div>
                            {item.uploaded_by && <div className="cust-sub">By: {item.uploaded_by}</div>}
                          </td>
                          <td>
                            <span className="cust-no-chip cust-mono">{item.inv_no || '—'}</span>
                            {item.payment_status && (
                              <div className="mt-1">
                                <StatusBadge status={item.payment_status} />
                              </div>
                            )}
                          </td>
                          <td>
                            {sanitizeDateInput(item.date) || (
                              <span className="text-amber-600 dark:text-amber-400">{item.date || 'Missing'}</span>
                            )}
                          </td>
                          <td className="cust-right cust-num">{fmtMoney(rowAmt)}</td>
                          <td>
                            <div className="text-xs font-medium text-amber-800 dark:text-amber-300">
                              {(item.reasons || []).join('; ') || item.review_reason || 'Needs review'}
                            </div>
                            {item.notes && <div className="cust-sub mt-0.5">Note: {item.notes}</div>}
                          </td>
                          <td className="cust-right">
                            <div className="cust-row-actions">
                              {item.invoice_file && (
                                <a
                                  href={agingService.invoiceFileUrl(item.invoice_file, 'preview')}
                                  target="_blank"
                                  rel="noreferrer"
                                  className="cust-icon-btn"
                                  title="View uploaded invoice file"
                                  aria-label={`View file for ${item.inv_no || item.mgptracker_id}`}
                                >
                                  <Eye />
                                </a>
                              )}
                              {canResolveReview && (
                                <>
                                  <button
                                    type="button"
                                    onClick={() =>
                                      setRevEdit({
                                        trackerId: Number(item.mgptracker_id),
                                        customerId: Number(item.customer_id || 0),
                                        accountName: String(item.account_name || ''),
                                        invNo: String(item.inv_no || ''),
                                        date: sanitizeDateInput(item.date),
                                        amount: String(rowAmt ?? '0'),
                                        paymentStatus: String(item.payment_status || '').trim(),
                                        notes: String(item.notes || ''),
                                        invoiceFile: String(item.invoice_file || ''),
                                        reasons: Array.isArray(item.reasons) ? item.reasons : [],
                                      })
                                    }
                                    className="cust-btn cust-btn--secondary cust-btn--sm"
                                  >
                                    <Pencil />
                                    <span>Edit / Fix</span>
                                  </button>
                                  <button
                                    type="button"
                                    disabled={busy}
                                    onClick={() =>
                                      handleDismissReview(
                                        Number(item.mgptracker_id),
                                        'cancel',
                                        String(item.inv_no || '')
                                      )
                                    }
                                    className="cust-icon-btn cust-icon-btn--danger"
                                    title="Mark as Cancelled & remove from Needs Review"
                                    aria-label={`Mark cancelled ${item.inv_no || item.mgptracker_id}`}
                                  >
                                    <Trash2 />
                                  </button>
                                </>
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

            {revEdit && canResolveReview && (
              <form
                onSubmit={async (e) => {
                  e.preventDefault();
                  setBusy(true);
                  try {
                    const res = await agingService.resolveReview(revEdit.trackerId, {
                      customer_id: revEdit.customerId,
                      account_name: revEdit.accountName,
                      inv_no: revEdit.invNo,
                      date: revEdit.date,
                      total_amount: parseFloat(revEdit.amount) || 0,
                      payment_status: revEdit.paymentStatus,
                      notes: revEdit.notes,
                    });
                    if (res?.success) {
                      notify(res.message || 'Review item resolved.', 'success');
                      setRevEdit(null);
                      onReloadReport();
                    }
                  } catch (err: any) {
                    notify(err?.message || 'Unable to resolve item.', 'error');
                  } finally {
                    setBusy(false);
                  }
                }}
                className="cust-modal-panel space-y-3"
              >
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <div>
                    <div className="text-sm font-bold text-slate-900 dark:text-slate-100">
                      Edit &amp; Resolve Flagged Invoice #{revEdit.trackerId}
                    </div>
                    {revEdit.reasons.length > 0 && (
                      <div className="text-xs text-amber-700 dark:text-amber-300">
                        Issue: {revEdit.reasons.join('; ')}
                      </div>
                    )}
                  </div>
                  <div className="flex items-center gap-2">
                    {revEdit.invoiceFile && (
                      <a
                        href={agingService.invoiceFileUrl(revEdit.invoiceFile, 'preview')}
                        target="_blank"
                        rel="noreferrer"
                        className="cust-btn cust-btn--secondary cust-btn--sm"
                      >
                        <Eye />
                        <span>View Invoice PDF</span>
                      </a>
                    )}
                    <button
                      type="button"
                      onClick={() => setRevEdit(null)}
                      className="cust-btn cust-btn--ghost cust-btn--sm"
                    >
                      <X />
                      <span>Cancel</span>
                    </button>
                  </div>
                </div>

                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
                  <div className="sm:col-span-2 lg:col-span-1">
                    <label className="cust-label">
                      Pharmacy / Customer <span className="cust-req">*</span>
                    </label>
                    <CustomerPickerField
                      customers={customersList}
                      customerId={revEdit.customerId}
                      accountName={revEdit.accountName}
                      onChange={({ customerId, accountName }) =>
                        setRevEdit((prev) => (prev ? { ...prev, customerId, accountName } : null))
                      }
                    />
                  </div>
                  <div>
                    <label className="cust-label">
                      Invoice # <span className="cust-req">*</span>
                    </label>
                    <input
                      type="text"
                      required
                      placeholder="e.g. CINV-12345"
                      value={revEdit.invNo}
                      onChange={(e) => setRevEdit({ ...revEdit, invNo: e.target.value })}
                      className="cust-input"
                    />
                  </div>
                  <div>
                    <label className="cust-label">
                      Invoice Date <span className="cust-req">*</span>
                    </label>
                    <input
                      type="date"
                      required
                      value={revEdit.date}
                      onChange={(e) => setRevEdit({ ...revEdit, date: e.target.value })}
                      className="cust-input"
                    />
                  </div>
                  <div>
                    <label className="cust-label">
                      Total Amount ($) <span className="cust-req">*</span>
                    </label>
                    <input
                      type="number"
                      step="0.01"
                      min="0.01"
                      required
                      value={revEdit.amount}
                      onChange={(e) => setRevEdit({ ...revEdit, amount: e.target.value })}
                      className="cust-input"
                    />
                  </div>
                  <div>
                    <label className="cust-label">Payment Status</label>
                    <select
                      value={revEdit.paymentStatus}
                      onChange={(e) => setRevEdit({ ...revEdit, paymentStatus: e.target.value })}
                      className="cust-select !w-full"
                    >
                      <option value="">-- Select Payment Status --</option>
                      {withLegacySelectOption(revEdit.paymentStatus, PAYMENT_STATUS_OPTIONS).map((st) => (
                        <option key={st} value={st}>
                          {st}
                        </option>
                      ))}
                    </select>
                  </div>
                  <div>
                    <label className="cust-label">Notes</label>
                    <input
                      type="text"
                      placeholder="Optional notes..."
                      value={revEdit.notes}
                      onChange={(e) => setRevEdit({ ...revEdit, notes: e.target.value })}
                      className="cust-input"
                    />
                  </div>
                </div>

                <div className="flex flex-wrap items-center justify-between gap-2 pt-1">
                  <div className="flex flex-wrap items-center gap-2">
                    <button
                      type="button"
                      disabled={busy}
                      onClick={() => handleDismissReview(revEdit.trackerId, 'cancel', revEdit.invNo)}
                      className="cust-btn cust-btn--amber cust-btn--sm"
                    >
                      <XCircle />
                      <span>Mark Cancelled</span>
                    </button>
                    <button
                      type="button"
                      disabled={busy}
                      onClick={() => handleDismissReview(revEdit.trackerId, 'delete', revEdit.invNo)}
                      className="cust-btn cust-btn--danger cust-btn--sm"
                    >
                      <Trash2 />
                      <span>Delete Entry</span>
                    </button>
                  </div>
                  <button type="submit" disabled={busy} className="cust-btn cust-btn--primary cust-btn--sm">
                    <CheckCircle2 />
                    <span>{busy ? 'Saving...' : 'Save & Move to Aging'}</span>
                  </button>
                </div>
              </form>
            )}
          </div>
        )}

        {reviewTab === 'unapplied' && (
          <div className="space-y-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <div className="cust-search">
                <Search />
                <input
                  type="text"
                  value={paySearch}
                  onChange={(e) => {
                    setPayPage(1);
                    setPaySearch(e.target.value);
                  }}
                  placeholder="Search pharmacy, invoice #, trans #, reason..."
                  className="cust-input"
                />
              </div>
              <div className="flex flex-wrap items-center gap-1.5">
                <button
                  type="button"
                  onClick={() => {
                    setPayPage(1);
                    setPayFilter('all');
                  }}
                  className={`cust-chip ${payFilter === 'all' ? 'cust-chip--active' : ''}`}
                >
                  <span>All</span>
                  <span className="cust-chip__count">{unappliedPayments.length}</span>
                </button>
                <button
                  type="button"
                  onClick={() => {
                    setPayPage(1);
                    setPayFilter('unmatched');
                  }}
                  className={`cust-chip ${payFilter === 'unmatched' ? 'cust-chip--active' : ''}`}
                >
                  <span>Unmatched / Missing Inv #</span>
                  <span className="cust-chip__count">{unappliedBreakdown.unmatched}</span>
                </button>
                <button
                  type="button"
                  onClick={() => {
                    setPayPage(1);
                    setPayFilter('future');
                  }}
                  className={`cust-chip ${payFilter === 'future' ? 'cust-chip--active' : ''}`}
                >
                  <span>Future Prepayments</span>
                  <span className="cust-chip__count">{unappliedBreakdown.future}</span>
                </button>
              </div>
            </div>

            <div className="cust-table-scroll max-h-72 overflow-y-auto erp-scroll-thin">
              <table className="cust-table">
                <thead>
                  <tr className="cust-col-row">
                    <th>Date</th>
                    <th>Pharmacy</th>
                    <th>Invoice #</th>
                    <th className="cust-right">Amount</th>
                    <th>Status</th>
                    <th>Reason</th>
                    <th className="cust-right">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {!pagedUnapplied.length ? (
                    <tr>
                      <td colSpan={7} className="cust-empty-cell">
                        <div className="cust-empty-box">No unapplied payments matching this filter.</div>
                      </td>
                    </tr>
                  ) : (
                    pagedUnapplied.map((p) => {
                      const isEditingThis = payEdit?.procTrackerId === Number(p.proc_trackerid);
                      return (
                        <tr
                          key={p.proc_trackerid}
                          className={isEditingThis ? 'bg-amber-50/70 dark:bg-amber-950/30' : ''}
                        >
                          <td className="whitespace-nowrap">{p.date || '—'}</td>
                          <td>
                            <div className="font-semibold">{p.pharmacy_name || '—'}</div>
                            {!p.customer_id && (
                              <div className="text-[11px] text-amber-600 dark:text-amber-400">Customer not linked</div>
                            )}
                          </td>
                          <td>
                            {p.inv_number ? (
                              <span className="cust-no-chip cust-mono">{p.inv_number}</span>
                            ) : (
                              <span className="text-xs font-semibold text-amber-600 dark:text-amber-400">
                                Missing #
                              </span>
                            )}
                          </td>
                          <td className="cust-right cust-num ar-cell-collected">{fmtMoney(p.amount)}</td>
                          <td>
                            <StatusBadge status={p.status || 'PAID'} />
                            {(p.trans_number || p.ccdigit) && (
                              <div className="cust-sub mt-0.5">
                                {p.ccdigit ? `${p.ccdigit}` : ''}
                                {p.ccdigit && p.trans_number ? ' • ' : ''}
                                {p.trans_number ? `#${p.trans_number}` : ''}
                              </div>
                            )}
                          </td>
                          <td>
                            <div className="text-xs text-slate-700 dark:text-slate-300">{p.reason}</div>
                            {p.notes && <div className="cust-sub mt-0.5">Note: {p.notes}</div>}
                          </td>
                          <td className="cust-right">
                            <div className="cust-row-actions">
                              {p.invoice_file && (
                                <a
                                  href={agingService.invoiceFileUrl(p.invoice_file, 'preview')}
                                  target="_blank"
                                  rel="noreferrer"
                                  className="cust-icon-btn"
                                  title="View matched invoice file"
                                >
                                  <Eye />
                                </a>
                              )}
                              {canResolveReview && (
                                <button
                                  type="button"
                                  onClick={() => {
                                    const pharm = String(p.pharmacy_name || '');
                                    setPayEdit({
                                      procTrackerId: Number(p.proc_trackerid),
                                      customerId: Number(p.customer_id || 0),
                                      pharmacyName: pharm,
                                      invNumber: String(p.inv_number || ''),
                                      date: sanitizeDateInput(p.date),
                                      amount: String(p.amount ?? '0'),
                                      status: String(p.status || 'PAID'),
                                      notes: String(p.notes || ''),
                                      invoiceFile: String(p.invoice_file || ''),
                                      reason: String(p.reason || ''),
                                    });
                                    loadPayLookup(pharm);
                                  }}
                                  className="cust-btn cust-btn--secondary cust-btn--sm"
                                >
                                  <Pencil />
                                  <span>Edit / Match</span>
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

            {filteredUnapplied.length > REVIEW_PAGE_SIZE && (
              <Pagination
                page={safePayPage}
                limit={REVIEW_PAGE_SIZE}
                total={filteredUnapplied.length}
                onPageChange={setPayPage}
              />
            )}

            {payEdit && canResolveReview && (
              <form
                onSubmit={async (e) => {
                  e.preventDefault();
                  setBusy(true);
                  try {
                    const res = await agingService.updateUnappliedPayment(payEdit.procTrackerId, {
                      customer_id: payEdit.customerId,
                      pharmacy_name: payEdit.pharmacyName,
                      inv_number: payEdit.invNumber,
                      date: payEdit.date,
                      processed_amount: parseFloat(payEdit.amount) || 0,
                      status: payEdit.status,
                      notes: payEdit.notes,
                    });
                    if (res?.success) {
                      notify(res.message || 'Payment updated.', 'success');
                      setPayEdit(null);
                      setPayLookupInvoices([]);
                      onReloadReport();
                    }
                  } catch (err: any) {
                    notify(err?.message || 'Unable to update payment.', 'error');
                  } finally {
                    setBusy(false);
                  }
                }}
                className="cust-modal-panel space-y-3"
              >
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <div>
                    <div className="text-sm font-bold text-slate-900 dark:text-slate-100">
                      Edit Payment #{payEdit.procTrackerId}
                    </div>
                    {payEdit.reason && (
                      <div className="text-xs text-amber-700 dark:text-amber-300">{payEdit.reason}</div>
                    )}
                  </div>
                  <div className="flex items-center gap-2">
                    {payEdit.invoiceFile && (
                      <a
                        href={agingService.invoiceFileUrl(payEdit.invoiceFile, 'preview')}
                        target="_blank"
                        rel="noreferrer"
                        className="cust-btn cust-btn--secondary cust-btn--sm"
                      >
                        <Eye />
                        <span>View Invoice PDF</span>
                      </a>
                    )}
                    <button
                      type="button"
                      onClick={() => {
                        setPayEdit(null);
                        setPayLookupInvoices([]);
                      }}
                      className="cust-btn cust-btn--ghost cust-btn--sm"
                    >
                      <X />
                      <span>Cancel</span>
                    </button>
                  </div>
                </div>

                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
                  <div>
                    <label className="cust-label">
                      Pharmacy / Customer <span className="cust-req">*</span>
                    </label>
                    <CustomerPickerField
                      customers={customersList}
                      customerId={payEdit.customerId}
                      accountName={payEdit.pharmacyName}
                      onChange={({ customerId, accountName }) => {
                        setPayEdit((prev) => (prev ? { ...prev, customerId, pharmacyName: accountName } : null));
                        if (customerId > 0) loadPayLookup(accountName);
                      }}
                    />
                  </div>
                  <div>
                    <label className="cust-label">Invoice # (to match)</label>
                    <input
                      type="text"
                      placeholder="e.g. CINV-12345"
                      value={payEdit.invNumber}
                      onChange={(e) => setPayEdit({ ...payEdit, invNumber: e.target.value })}
                      className="cust-input"
                    />
                  </div>
                  <div>
                    <label className="cust-label">
                      Payment Date <span className="cust-req">*</span>
                    </label>
                    <input
                      type="date"
                      required
                      value={payEdit.date}
                      onChange={(e) => setPayEdit({ ...payEdit, date: e.target.value })}
                      className="cust-input"
                    />
                  </div>
                  <div>
                    <label className="cust-label">
                      Processed Amount ($) <span className="cust-req">*</span>
                    </label>
                    <input
                      type="number"
                      step="0.01"
                      min="0"
                      required
                      value={payEdit.amount}
                      onChange={(e) => setPayEdit({ ...payEdit, amount: e.target.value })}
                      className="cust-input"
                    />
                  </div>
                  <div>
                    <label className="cust-label">Status</label>
                    <select
                      value={payEdit.status}
                      onChange={(e) => setPayEdit({ ...payEdit, status: e.target.value })}
                      className="cust-select !w-full"
                    >
                      {!PAYMENT_STATUS_OPTIONS.includes(payEdit.status) && payEdit.status && (
                        <option value={payEdit.status}>{payEdit.status}</option>
                      )}
                      {PAYMENT_STATUS_OPTIONS.map((st) => (
                        <option key={st} value={st}>
                          {st}
                        </option>
                      ))}
                    </select>
                  </div>
                  <div>
                    <label className="cust-label">Notes</label>
                    <input
                      type="text"
                      placeholder="Optional notes..."
                      value={payEdit.notes}
                      onChange={(e) => setPayEdit({ ...payEdit, notes: e.target.value })}
                      className="cust-input"
                    />
                  </div>
                </div>

                <div className="rounded-xl border border-slate-200/80 dark:border-slate-700/80 bg-white/70 dark:bg-slate-900/60 p-2.5">
                  <div className="flex items-center justify-between gap-2 mb-1.5">
                    <span className="text-[11px] font-semibold text-slate-600 dark:text-slate-300">
                      Invoices on file for {payEdit.pharmacyName || 'selected pharmacy'} (click to fill Invoice #):
                    </span>
                    <button
                      type="button"
                      onClick={() => loadPayLookup(payEdit.pharmacyName)}
                      className="text-[11px] font-semibold text-indigo-600 dark:text-indigo-400 hover:underline"
                    >
                      {payLookupLoading ? 'Loading...' : 'Refresh'}
                    </button>
                  </div>
                  {payLookupLoading ? (
                    <div className="text-xs text-slate-400">Looking up pharmacy invoices...</div>
                  ) : !payLookupInvoices.length ? (
                    <div className="text-xs text-slate-400">
                      No open/future invoices found for this pharmacy name in {monthLabel}.
                    </div>
                  ) : (
                    <div className="flex flex-wrap gap-1.5 max-h-24 overflow-y-auto erp-scroll-thin">
                      {payLookupInvoices.slice(0, 24).map((inv: any) => {
                        const invNo = String(inv.inv_no || '');
                        const invAmt = inv.total_amount ?? inv.amount ?? 0;
                        const remBal = inv.remaining_balance ?? inv.balance ?? invAmt;
                        return (
                          <button
                            key={`${inv.mgptracker_id || invNo}-${inv.due_date}`}
                            type="button"
                            onClick={() => setPayEdit({ ...payEdit, invNumber: invNo })}
                            className="cust-chip !h-7 !text-[11px]"
                            title={`Date: ${inv.date || '—'} | Due: ${inv.due_date || '—'} | Status: ${inv.paid_status || 'OPEN'}`}
                          >
                            <span className="font-mono font-bold">{invNo}</span>
                            <span>{fmtMoney(invAmt)}</span>
                            {Number(remBal) > 0.004 && (
                              <span className="text-rose-600 dark:text-rose-400">Bal {fmtMoney(remBal)}</span>
                            )}
                          </button>
                        );
                      })}
                    </div>
                  )}
                </div>

                <div className="flex items-center justify-end gap-2">
                  <button
                    type="button"
                    onClick={() => {
                      setPayEdit(null);
                      setPayLookupInvoices([]);
                    }}
                    className="cust-btn cust-btn--secondary cust-btn--sm"
                  >
                    Cancel
                  </button>
                  <button type="submit" disabled={busy} className="cust-btn cust-btn--primary cust-btn--sm">
                    <CheckCircle2 />
                    <span>{busy ? 'Saving...' : 'Save Payment'}</span>
                  </button>
                </div>
              </form>
            )}
          </div>
        )}

        {reviewTab === 'terms' && (
          <div className="space-y-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <div className="cust-search">
                <Search />
                <input
                  type="text"
                  value={termsSearch}
                  onChange={(e) => {
                    setTermsPage(1);
                    setTermsSearch(e.target.value);
                  }}
                  placeholder="Search pharmacy name..."
                  className="cust-input"
                />
              </div>
              {canEditTerms && filteredTerms.length > 0 && (
                <div className="flex flex-wrap items-center gap-2">
                  <button
                    type="button"
                    onClick={() => {
                      const filteredIds = filteredTerms.map((t) => Number(t.customer_id)).filter((id) => id > 0);
                      setSelectedTermIds(filteredIds);
                    }}
                    className="cust-btn cust-btn--secondary cust-btn--sm"
                  >
                    Select All Filtered ({filteredTerms.length})
                  </button>
                  {selectedTermIds.length > 0 && (
                    <button
                      type="button"
                      onClick={() => setSelectedTermIds([])}
                      className="cust-btn cust-btn--ghost cust-btn--sm"
                    >
                      Clear Selection ({selectedTermIds.length})
                    </button>
                  )}
                </div>
              )}
            </div>

            {canEditTerms && selectedTermIds.length > 0 && (
              <form
                onSubmit={async (e) => {
                  e.preventDefault();
                  setBusy(true);
                  try {
                    const res = await agingService.bulkUpdateCustomerTerms(
                      selectedTermIds,
                      bulkTerms.label,
                      parseInt(bulkTerms.days, 10) || 0,
                      bulkTerms.reason
                    );
                    if (res?.success) {
                      notify(res.message || 'Customer terms updated.', 'success');
                      setSelectedTermIds([]);
                      onReloadReport();
                    }
                  } catch (err: any) {
                    notify(err?.message || 'Unable to bulk update customer terms.', 'error');
                  } finally {
                    setBusy(false);
                  }
                }}
                className="cust-modal-panel !mt-0 grid grid-cols-1 sm:grid-cols-4 gap-3 items-end"
              >
                <div>
                  <label className="cust-label">Bulk Terms ({selectedTermIds.length} selected)</label>
                  <select
                    value={bulkTerms.label}
                    onChange={(e) => {
                      const lbl = e.target.value;
                      const defDays = lbl === 'NET15' ? '15' : lbl === 'AUTOPAY' ? '8' : lbl === 'NET30' ? '30' : '0';
                      setBulkTerms({ ...bulkTerms, label: lbl, days: defDays });
                    }}
                    className="cust-select !w-full"
                  >
                    <option value="NET30">NET30</option>
                    <option value="NET15">NET15</option>
                    <option value="AUTOPAY">AUTOPAY</option>
                    <option value="CUSTOM">CUSTOM (Days)</option>
                  </select>
                </div>
                <div>
                  <label className="cust-label">Days</label>
                  <input
                    type="number"
                    min="0"
                    value={bulkTerms.days}
                    onChange={(e) => setBulkTerms({ ...bulkTerms, days: e.target.value })}
                    className="cust-input"
                  />
                </div>
                <div>
                  <label className="cust-label">Audit Reason</label>
                  <input
                    type="text"
                    required
                    value={bulkTerms.reason}
                    onChange={(e) => setBulkTerms({ ...bulkTerms, reason: e.target.value })}
                    className="cust-input"
                  />
                </div>
                <button type="submit" disabled={busy} className="cust-btn cust-btn--primary cust-btn--sm">
                  {busy ? 'Applying...' : `Apply to ${selectedTermIds.length}`}
                </button>
              </form>
            )}

            <div className="cust-table-scroll max-h-72 overflow-y-auto erp-scroll-thin">
              <table className="cust-table">
                <thead>
                  <tr className="cust-col-row">
                    {canEditTerms && (
                      <th style={{ width: 38 }}>
                        <input
                          type="checkbox"
                          aria-label="Select all customers on page"
                          checked={
                            pagedTerms.length > 0 &&
                            pagedTerms.every((tc) => selectedTermIds.includes(Number(tc.customer_id)))
                          }
                          onChange={(e) => {
                            const pageIds = pagedTerms.map((tc) => Number(tc.customer_id)).filter((id) => id > 0);
                            if (e.target.checked) {
                              setSelectedTermIds((prev) => Array.from(new Set([...prev, ...pageIds])));
                            } else {
                              setSelectedTermIds((prev) => prev.filter((id) => !pageIds.includes(id)));
                            }
                          }}
                        />
                      </th>
                    )}
                    <th>Pharmacy</th>
                    <th>Current Fallback</th>
                    <th className="cust-right">Action</th>
                  </tr>
                </thead>
                <tbody>
                  {!pagedTerms.length ? (
                    <tr>
                      <td colSpan={canEditTerms ? 4 : 3} className="cust-empty-cell">
                        <div className="cust-empty-box">
                          {termsNotSetItems.length
                            ? 'No customers match your search.'
                            : 'All active customers have payment terms set.'}
                        </div>
                      </td>
                    </tr>
                  ) : (
                    pagedTerms.map((tc) => {
                      const cid = Number(tc.customer_id);
                      const checked = selectedTermIds.includes(cid);
                      return (
                        <tr key={cid}>
                          {canEditTerms && (
                            <td>
                              <input
                                type="checkbox"
                                aria-label={`Select ${tc.pharmacy_name}`}
                                checked={checked}
                                onChange={(e) => {
                                  if (e.target.checked) {
                                    setSelectedTermIds((prev) => (prev.includes(cid) ? prev : [...prev, cid]));
                                  } else {
                                    setSelectedTermIds((prev) => prev.filter((id) => id !== cid));
                                  }
                                }}
                              />
                            </td>
                          )}
                          <td className="font-semibold">{tc.pharmacy_name}</td>
                          <td>
                            {tc.default_label} ({tc.default_days}d)
                          </td>
                          <td className="cust-right">
                            {canEditTerms && (
                              <button
                                type="button"
                                onClick={() =>
                                  setTermsEdit({
                                    customerId: cid,
                                    name: tc.pharmacy_name,
                                    label: 'NET30',
                                    days: '30',
                                    reason: 'Set customer aging payment terms',
                                  })
                                }
                                className="cust-btn cust-btn--secondary cust-btn--sm"
                              >
                                <Pencil />
                                <span>Set Terms</span>
                              </button>
                            )}
                          </td>
                        </tr>
                      );
                    })
                  )}
                </tbody>
              </table>
            </div>

            {filteredTerms.length > REVIEW_PAGE_SIZE && (
              <Pagination
                page={safeTermsPage}
                limit={REVIEW_PAGE_SIZE}
                total={filteredTerms.length}
                onPageChange={setTermsPage}
              />
            )}

            {termsEdit && canEditTerms && (
              <form
                onSubmit={async (e) => {
                  e.preventDefault();
                  setBusy(true);
                  try {
                    const res = await agingService.updateCustomerTerms(
                      termsEdit.customerId,
                      termsEdit.label,
                      parseInt(termsEdit.days, 10) || 0,
                      termsEdit.reason
                    );
                    if (res?.success) {
                      notify(res.message || 'Customer terms updated.', 'success');
                      setSelectedTermIds((prev) => prev.filter((id) => id !== termsEdit.customerId));
                      setTermsEdit(null);
                      onReloadReport();
                    }
                  } catch (err: any) {
                    notify(err?.message || 'Unable to save customer terms.', 'error');
                  } finally {
                    setBusy(false);
                  }
                }}
                className="cust-modal-panel grid grid-cols-1 sm:grid-cols-4 gap-3 items-end"
              >
                <div>
                  <label className="cust-label">Terms ({termsEdit.name})</label>
                  <select
                    value={termsEdit.label}
                    onChange={(e) => {
                      const lbl = e.target.value;
                      const defDays = lbl === 'NET15' ? '15' : lbl === 'AUTOPAY' ? '8' : lbl === 'NET30' ? '30' : '0';
                      setTermsEdit({ ...termsEdit, label: lbl, days: defDays });
                    }}
                    className="cust-select !w-full"
                  >
                    <option value="NET30">NET30</option>
                    <option value="NET15">NET15</option>
                    <option value="AUTOPAY">AUTOPAY</option>
                    <option value="CUSTOM">CUSTOM (Days)</option>
                  </select>
                </div>
                <div>
                  <label className="cust-label">Days</label>
                  <input
                    type="number"
                    min="0"
                    value={termsEdit.days}
                    onChange={(e) => setTermsEdit({ ...termsEdit, days: e.target.value })}
                    className="cust-input"
                  />
                </div>
                <div>
                  <label className="cust-label">Audit Reason</label>
                  <input
                    type="text"
                    required
                    value={termsEdit.reason}
                    onChange={(e) => setTermsEdit({ ...termsEdit, reason: e.target.value })}
                    className="cust-input"
                  />
                </div>
                <div className="flex items-center gap-2">
                  <button type="submit" disabled={busy} className="cust-btn cust-btn--primary cust-btn--sm">
                    {busy ? 'Saving...' : 'Update Terms'}
                  </button>
                  <button
                    type="button"
                    onClick={() => setTermsEdit(null)}
                    className="cust-btn cust-btn--ghost cust-btn--sm"
                  >
                    Cancel
                  </button>
                </div>
              </form>
            )}
          </div>
        )}
      </div>
    </Modal>
  );
};

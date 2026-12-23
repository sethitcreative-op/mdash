import React, { useCallback, useEffect, useRef, useState } from 'react';
import { Link, useLocation, useSearchParams } from 'react-router-dom';
import {
  AlertTriangle,
  Archive,
  Building2,
  Calendar,
  Check,
  CheckCircle2,
  ChevronDown,
  Clock,
  CreditCard,
  DollarSign,
  Download,
  ExternalLink,
  Eye,
  FileDown,
  FileSpreadsheet,
  FileText,
  Flag,
  Hash,
  History,
  Loader2,
  Lock,
  Mail,
  PackageCheck,
  Paperclip,
  PenLine,
  Pencil,
  Plus,
  Receipt,
  Search,
  Send,
  Shield,
  ShieldCheck,
  Trash2,
  Truck,
  Unlock,
  Upload,
  UserCheck,
  X,
  XCircle,
} from 'lucide-react';
import { erpService, paymentService, trackerService } from '../../services';
import type { PharmacyAvailableCard, PharmacyInvoiceOption, ProcessTrackerSummary } from '../../services/trackerService';
import { fmtDate, fmtMoney, todayYmd } from '../../lib/format';
import {
  DELIVERY_STATUS_OPTIONS,
  MAIN_TRACKER_PAYMENT_STATUS_OPTIONS,
  PROCESS_TRACKER_STATUS_OPTIONS,
  formatPaymentStatusLabel,
  normalizeSelectOption,
  withLegacySelectOption,
} from '../../lib/trackerOptions';
import { useAuth } from '../../context/AuthContext';
import { useCompanySettings } from '../../context/CompanySettingsContext';
import { useToast } from '../../context/ToastContext';
import { AppHeaderSlot } from '../../components';
import { Pagination } from '../../components/Pagination';
import { StatusBadge } from '../../components/StatusBadge';
import { Modal } from '../../components/Modal';
import { CreditCardsVaultWorkspace } from '../payments/CreditCardsVaultWorkspace';
import { ImportPaymentModal } from '../payments/ImportPaymentModal';
import { ManualAuthModal } from '../payments/ManualAuthModal';
import { PaymentSecurityGate } from '../payments/PaymentSecurityGate';
import { PaymentMethodFormModal } from '../payments/components/PaymentMethodFormModal';
import { canManageAccounting, canManageInvoices, canVerifyInvoicePayment } from '../../types';
import type { CustomerRow } from '../../types';
import './tracker.css';

type TopTabKey = 'orders' | 'process' | 'cards' | 'transactions';
type OrderFilterMode = 'all' | 'open' | 'processed' | 'sales_orders';

interface TopTabMeta {
  key: TopTabKey;
  label: string;
  icon: React.ReactNode;
  restrictedToAccountingAdmin?: boolean;
}

interface ViewMeta {
  cardTitle: string;
  cardSub: string;
  icon: React.ReactNode;
  cardIconMod: string;
  countPillMod: string;
  emptyIconMod: string;
  searchPlaceholder: string;
  emptyTitle: string;
  emptyDesc: string;
}

const TOP_TABS: TopTabMeta[] = [
  { key: 'orders', label: 'Orders & Delivery', icon: <Truck /> },
  { key: 'process', label: 'Payments', icon: <CreditCard /> },
  { key: 'cards', label: 'Credit Cards', icon: <ShieldCheck />, restrictedToAccountingAdmin: true },
  { key: 'transactions', label: 'Transaction History', icon: <Receipt /> },
];

const ORDER_MODE_FILTERS: { key: OrderFilterMode; label: string; icon: React.ReactNode }[] = [
  { key: 'all', label: 'All Orders', icon: <Truck /> },
  { key: 'open', label: 'Open Invoices', icon: <Clock /> },
  { key: 'processed', label: 'Processed', icon: <CheckCircle2 /> },
  { key: 'sales_orders', label: 'Legacy SO Archive', icon: <Archive /> },
];

const ORDER_VIEW_META: Record<OrderFilterMode, ViewMeta> = {
  all: {
    cardTitle: 'Orders & delivery tracker',
    cardSub: 'Track customer invoices, payment statuses, delivery updates, tracking numbers, and modification logs',
    icon: <Truck />,
    cardIconMod: '',
    countPillMod: '',
    emptyIconMod: '',
    searchPlaceholder: 'Search account, invoice #, tracking #, status, notes...',
    emptyTitle: 'No tracker entries found',
    emptyDesc: 'Customer invoices, payment statuses, and delivery updates will appear here.',
  },
  open: {
    cardTitle: 'Open invoices',
    cardSub: 'Pending and unsettled tracker invoices awaiting payment or delivery follow-up',
    icon: <Clock />,
    cardIconMod: 'cust-card-icon--amber',
    countPillMod: 'cust-count-pill--amber',
    emptyIconMod: 'trk-empty-icon--amber',
    searchPlaceholder: 'Search open accounts, invoice #, tracking #, delivery status...',
    emptyTitle: 'No open invoices found',
    emptyDesc: 'Unsettled or pending tracker entries matching your filters will appear here.',
  },
  processed: {
    cardTitle: 'Processed invoices',
    cardSub: 'Settled, paid, and reconciled main tracker invoice records',
    icon: <CheckCircle2 />,
    cardIconMod: 'cust-card-icon--teal',
    countPillMod: 'cust-count-pill--teal',
    emptyIconMod: 'trk-empty-icon--teal',
    searchPlaceholder: 'Search processed accounts, invoice #, tracking #, notes...',
    emptyTitle: 'No processed invoices found',
    emptyDesc: 'Paid and completed tracker records will appear here.',
  },
  sales_orders: {
    cardTitle: 'Legacy sales orders (Archive)',
    cardSub: 'Historical sales order records, status snapshots, and downloadable PDFs',
    icon: <Archive />,
    cardIconMod: 'cust-card-icon--sky',
    countPillMod: '',
    emptyIconMod: 'trk-empty-icon--sky',
    searchPlaceholder: 'Search order #, account, payment or delivery status...',
    emptyTitle: 'No legacy sales orders found',
    emptyDesc: 'Historical sales order archives matching your criteria will appear here.',
  },
};

const EXTRA_VIEW_META: Record<'process' | 'transactions', ViewMeta> = {
  process: {
    cardTitle: 'Payments (Process Tracker)',
    cardSub: 'Monitor payment authorizations, processed amounts, and invoice settlement status. New payment methods auto-save to Credit Cards.',
    icon: <CreditCard />,
    cardIconMod: 'cust-card-icon--pink',
    countPillMod: '',
    emptyIconMod: 'trk-empty-icon--pink',
    searchPlaceholder: 'Search pharmacy, invoice #, CC digits, trans #, notes...',
    emptyTitle: 'No payment records found',
    emptyDesc: 'Payment authorizations and card processing records will appear here.',
  },
  transactions: {
    cardTitle: 'Transaction history',
    cardSub: 'Card and ACH payment logs, authorization numbers, and settlement statuses',
    icon: <Receipt />,
    cardIconMod: 'cust-card-icon--teal',
    countPillMod: 'cust-count-pill--teal',
    emptyIconMod: 'trk-empty-icon--teal',
    searchPlaceholder: 'Search trans #, invoice, pharmacy, card type...',
    emptyTitle: 'No transactions found',
    emptyDesc: 'Recorded card and ACH transactions will appear here.',
  },
};

function parseTrackerUrl(
  params: URLSearchParams,
  allowCardsTab = true
): { topTab: TopTabKey; orderMode: OrderFilterMode } {
  const rawTab = String(params.get('tab') || '').toLowerCase();
  const rawMode = String(params.get('mode') || '').toLowerCase();

  if (rawTab === 'cards' || rawTab === 'vault') {
    return { topTab: allowCardsTab ? 'cards' : 'orders', orderMode: 'all' };
  }
  if (rawTab === 'process') return { topTab: 'process', orderMode: 'all' };
  if (rawTab === 'transactions') return { topTab: 'transactions', orderMode: 'all' };
  if (rawTab === 'open' || rawTab === 'processed' || rawTab === 'sales_orders') {
    return { topTab: 'orders', orderMode: rawTab };
  }
  if (rawTab === 'orders' && (rawMode === 'open' || rawMode === 'processed' || rawMode === 'sales_orders')) {
    return { topTab: 'orders', orderMode: rawMode };
  }
  return { topTab: 'orders', orderMode: 'all' };
}

const SKEL_WIDTHS = [
  ['72%', '84%', '66%', '62%', '70%', '78%', '74%', '64%', '56%', '60%'],
  ['64%', '76%', '74%', '58%', '64%', '70%', '66%', '60%', '56%', '68%'],
  ['76%', '88%', '62%', '68%', '74%', '82%', '60%', '68%', '56%', '72%'],
  ['68%', '80%', '70%', '64%', '66%', '74%', '68%', '62%', '56%', '64%'],
];

function getInitials(name?: string | null): string {
  const clean = String(name || '').trim();
  if (!clean) return '?';
  const parts = clean.split(/\s+/).filter(Boolean);
  if (parts.length === 1) return parts[0].slice(0, 2).toUpperCase();
  return (parts[0][0] + parts[parts.length - 1][0]).toUpperCase();
}

function getDeliveryPillTone(status?: string | null): string {
  const norm = String(status || '').trim().toUpperCase();
  if (!norm) return 'unset';
  if (norm === 'RECEIVED ORDER' || norm === 'DELIVERED' || norm === 'COMPLETED') return 'active';
  if (norm === 'OUT FOR DELIVERY' || norm === 'ON THE WAY' || norm === 'TO SHIP') return 'info';
  if (norm === 'CANCELLED ORDER' || norm === 'WITH ISSUE' || norm === 'MISSING ITEM') return 'inactive';
  if (
    norm === 'DELAYED ORDER' ||
    norm === 'NO RESPONSE YET' ||
    norm === 'EMAILED WAITING FOR THE REPLY' ||
    norm === 'REACH THE PHARMACY TO CONFIRM' ||
    norm === 'WILL CALL IF THERE IS A PROBLEM'
  ) {
    return 'pending';
  }
  return 'info';
}

function isPaidOrCollectedStatusValue(status?: string | null): boolean {
  const upper = String(status || '').trim().toUpperCase();
  if (!upper) return false;
  const exact = new Set([
    'PAID',
    'PAID IN ONE UP',
    'WEBSITE PAID',
    'PAYLINK PAID',
    'COMPLETED',
    'COLLECTED',
    'SENT',
    'WEBSITE',
    'PAYLINK',
    'SUCCESS',
  ]);
  if (exact.has(upper)) return true;
  return /\bPAID\b/.test(upper);
}

export const TrackersPage: React.FC = () => {
  const { user } = useAuth();
  const { settings: companySettings } = useCompanySettings();
  const companyDisplay = (companySettings.company_name || 'Medical General Products, LLC').trim();
  const canVerifyPaid = canVerifyInvoicePayment(user?.role);
  const canManagePaymentStatus = canManageAccounting(user?.role);
  const canManagePayments = canManagePaymentStatus;
  const canManageTrackers = canManageInvoices(user?.role);
  const canAccessCreditCards = user?.role === 'ADMIN' || user?.role === 'ACCOUNTING';
  const { notify } = useToast();
  const location = useLocation();
  const [searchParams, setSearchParams] = useSearchParams();
  const initialRoute = parseTrackerUrl(searchParams, canAccessCreditCards);
  const [tab, setTabState] = useState<TopTabKey>(initialRoute.topTab);
  const [orderMode, setOrderModeState] = useState<OrderFilterMode>(initialRoute.orderMode);

  const syncTrackerUrl = (nextTab: TopTabKey, nextMode: OrderFilterMode) => {
    const next = new URLSearchParams();
    next.set('tab', nextTab);
    if (nextTab === 'orders' && nextMode !== 'all') {
      next.set('mode', nextMode);
    }
    setSearchParams(next, { replace: true });
  };

  const setTab = (t: TopTabKey) => {
    if (t === 'cards' && !canAccessCreditCards) return;
    setPage(1);
    setTabState(t);
    const nextMode = t === 'orders' ? orderMode : 'all';
    syncTrackerUrl(t, nextMode);
  };

  const setOrderMode = (m: OrderFilterMode) => {
    setPage(1);
    setTabState('orders');
    setOrderModeState(m);
    syncTrackerUrl('orders', m);
  };

  const [q, setQ] = useState(() => searchParams.get('q') || '');
  const [startDate, setStartDate] = useState(() => searchParams.get('start_date') || '');
  const [endDate, setEndDate] = useState(() => searchParams.get('end_date') || '');
  const [ptFilter, setPtFilter] = useState<'all' | 'pending' | 'paid' | 'declined' | 'unpaid' | 'processed'>('all');
  const [reloadNonce, setReloadNonce] = useState(0);
  const [notifHighlight, setNotifHighlight] = useState<{
    tab: TopTabKey;
    ptId: number;
    mtId: number;
    invNo: string;
    trigger: number;
  } | null>(() => {
    const ptId = Number(searchParams.get('highlight_pt') || 0);
    const mtId = Number(searchParams.get('highlight_mt') || 0);
    const invNo = (searchParams.get('highlight_inv') || searchParams.get('inv_no') || '').trim();
    if (ptId > 0 || mtId > 0 || invNo !== '') {
      return { tab: initialRoute.topTab, ptId, mtId, invNo, trigger: Date.now() };
    }
    return null;
  });
  const pendingLocateRef = useRef<{ id: number; invNo: string } | null>(
    (() => {
      const ptId = Number(searchParams.get('highlight_pt') || 0);
      const mtId = Number(searchParams.get('highlight_mt') || 0);
      const invNo = (searchParams.get('highlight_inv') || searchParams.get('inv_no') || '').trim();
      if (ptId > 0 || mtId > 0 || invNo !== '') {
        return { id: initialRoute.topTab === 'process' ? ptId : mtId, invNo };
      }
      return null;
    })()
  );
  const suppressPageFetchRef = useRef(0);
  const lastNotifNavKeyRef = useRef('');
  const scrolledTriggerRef = useRef(0);

  useEffect(() => {
    const parsed = parseTrackerUrl(searchParams, canAccessCreditCards);
    const qp = searchParams.get('q');
    const sd = searchParams.get('start_date');
    const ed = searchParams.get('end_date');
    const hPtId = Number(searchParams.get('highlight_pt') || 0);
    const hMtId = Number(searchParams.get('highlight_mt') || 0);
    const hInvNo = (searchParams.get('highlight_inv') || searchParams.get('inv_no') || '').trim();
    const notifState = location.state as { notifTrigger?: number } | null;
    const notifTrigger = Number(notifState?.notifTrigger || 0);
    const hasHighlight = hPtId > 0 || hMtId > 0 || hInvNo !== '';
    const navKey = `${location.key}|${notifTrigger}|${location.search}`;

    if ((notifTrigger > 0 || hasHighlight) && lastNotifNavKeyRef.current !== navKey) {
      lastNotifNavKeyRef.current = navKey;
      setMtModal({ open: false, row: null });
      setPtModal({ open: false, row: null });
      setHistModal({ open: false, inv: '', logs: [] });
      setMailModal({ open: false, row: null });
      setTrModalOpen(false);
      setImportOpen(false);
      setGateUnlockOpen(false);

      setTabState(parsed.topTab);
      if (parsed.topTab === 'orders') {
        setOrderModeState(parsed.orderMode);
      }
      setPage(1);
      setQ(qp ?? '');
      setStartDate(sd ?? '');
      setEndDate(ed ?? '');
      setPtFilter('all');

      const locId = parsed.topTab === 'process' ? hPtId : hMtId;
      pendingLocateRef.current = hasHighlight ? { id: locId, invNo: hInvNo } : null;
      setNotifHighlight(
        hasHighlight
          ? { tab: parsed.topTab, ptId: hPtId, mtId: hMtId, invNo: hInvNo, trigger: notifTrigger || Date.now() }
          : null
      );
      setReloadNonce((n) => n + 1);
      return;
    }

    if (searchParams.has('tab')) {
      if (parsed.topTab !== tab) setTabState(parsed.topTab);
      if (parsed.topTab === 'orders' && parsed.orderMode !== orderMode) {
        setOrderModeState(parsed.orderMode);
      }
    }
    if (qp !== null) {
      setPage(1);
      setQ(qp);
    }
    if (sd !== null) {
      setPage(1);
      setStartDate(sd);
    }
    if (ed !== null) {
      setPage(1);
      setEndDate(ed);
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [searchParams, location.key, location.search, location.state]);
  const [ptSummary, setPtSummary] = useState<ProcessTrackerSummary>({
    pending_count: 0,
    paid_count: 0,
    declined_count: 0,
    processed_amount: 0,
    pending_amount: 0,
    declined_amount: 0,
    mtd_processed_amount: 0,
    mtd_processed_count: 0,
    mtd_label: '',
  });
  const [kpiCountMode, setKpiCountMode] = useState<'pending' | 'paid' | 'declined'>('pending');
  const [kpiAmountMode, setKpiAmountMode] = useState<'processed' | 'pending' | 'declined'>('processed');
  const [page, setPage] = useState(1);
  const limit = 25;

  const [rows, setRows] = useState<any[]>([]);
  const [total, setTotal] = useState(0);
  const [loading, setLoading] = useState(true);
  const [customers, setCustomers] = useState<CustomerRow[]>([]);
  const [cardsTotal, setCardsTotal] = useState<number | null>(null);
  const [cardsLoading, setCardsLoading] = useState(false);
  const [cardsRefreshNonce, setCardsRefreshNonce] = useState(0);
  const headerTabsScrollRef = useRef<HTMLDivElement>(null);

  useEffect(() => {
    const container = headerTabsScrollRef.current;
    if (!container) return;
    const activeEl = container.querySelector<HTMLElement>('.cust-tab--active');
    if (!activeEl) return;
    const left = activeEl.offsetLeft;
    const right = left + activeEl.offsetWidth;
    if (left < container.scrollLeft) {
      container.scrollTo({ left: Math.max(0, left - 8), behavior: 'smooth' });
    } else if (right > container.scrollLeft + container.clientWidth) {
      container.scrollTo({ left: right - container.clientWidth + 8, behavior: 'smooth' });
    }
  }, [tab, loading, total, cardsLoading, cardsTotal]);

  // Main Tracker Modal
  const [mtModal, setMtModal] = useState<{ open: boolean; row: any | null }>({ open: false, row: null });
  const [mtDate, setMtDate] = useState(todayYmd());
  const [mtAccount, setMtAccount] = useState('');
  const [mtInv, setMtInv] = useState('');
  const [mtAmt, setMtAmt] = useState('0.00');
  const [mtPayStat, setMtPayStat] = useState('PENDING');
  const [mtDelStat, setMtDelStat] = useState('');
  const [mtTracking, setMtTracking] = useState('');
  const [mtNotes, setMtNotes] = useState('');
  const [mtBusy, setMtBusy] = useState(false);
  const [deletingKey, setDeletingKey] = useState<string | null>(null);

  // History modal
  const [histModal, setHistModal] = useState<{ open: boolean; inv: string; logs: any[] }>({ open: false, inv: '', logs: [] });

  // Process Tracker Modal
  const [ptModal, setPtModal] = useState<{ open: boolean; row: any | null }>({ open: false, row: null });
  const [ptDate, setPtDate] = useState(todayYmd());
  const [ptPharmacy, setPtPharmacy] = useState('');
  const [ptInv, setPtInv] = useState('');
  const [ptErpInvId, setPtErpInvId] = useState<number | null>(null);
  const [ptPayId, setPtPayId] = useState<number>(0);
  const [ptCc, setPtCc] = useState('');
  const [ptAmt, setPtAmt] = useState('0.00');
  const [ptAuthBy, setPtAuthBy] = useState('');
  const [ptTransNo, setPtTransNo] = useState('');
  const [ptStatus, setPtStatus] = useState('Pending');
  const [ptMethod, setPtMethod] = useState('');
  const [ptRevertReason, setPtRevertReason] = useState('');
  const [ptEmail, setPtEmail] = useState('');
  const [ptNotes, setPtNotes] = useState('');
  const [ptAvailableCards, setPtAvailableCards] = useState<PharmacyAvailableCard[]>([]);
  const [ptUnavailableCardsCount, setPtUnavailableCardsCount] = useState(0);
  const [ptCardsLoading, setPtCardsLoading] = useState(false);
  const [ptInvoices, setPtInvoices] = useState<PharmacyInvoiceOption[]>([]);
  const [ptInvoicesLoading, setPtInvoicesLoading] = useState(false);
  const [ptSendEmail, setPtSendEmail] = useState(false);
  const [ptEmailCc, setPtEmailCc] = useState('');
  const [ptEmailSubject, setPtEmailSubject] = useState('');
  const [ptEmailMessage, setPtEmailMessage] = useState('');
  const [ptInvPreviewOpen, setPtInvPreviewOpen] = useState(false);

  // Import ACH/CC + Payment Method + Manual Auth + Inline Vault Gate Unlock for Tracker
  type PendingVaultAction =
    | { type: 'import' }
    | { type: 'add_method' }
    | {
        type: 'manual_auth';
        customerId?: number;
        customerName?: string;
        payId?: number;
        invoiceNo?: string;
        amount?: string | number;
      };
  const [importOpen, setImportOpen] = useState(false);
  const [addMethodOpen, setAddMethodOpen] = useState(false);
  const [manualAuthTarget, setManualAuthTarget] = useState<{
    customerId?: number;
    customerName?: string;
    payId?: number;
    invoiceNo?: string;
    amount?: string | number;
  } | null>(null);
  const [pendingVaultAction, setPendingVaultAction] = useState<PendingVaultAction | null>(null);
  const [gateUnlockOpen, setGateUnlockOpen] = useState(false);
  const [gateCodeInput, setGateCodeInput] = useState('');
  const [gateBusy, setGateBusy] = useState(false);

  // Add Transaction Modal
  const [trModalOpen, setTrModalOpen] = useState(false);
  const [trCustId, setTrCustId] = useState('');
  const [trDate, setTrDate] = useState(todayYmd());
  const [trInv, setTrInv] = useState('');
  const [trSales, setTrSales] = useState('');
  const [trNo, setTrNo] = useState('');
  const [trStatus, setTrStatus] = useState('SUCCESS');
  const [trCardUsed, setTrCardUsed] = useState('');
  const [trLast4, setTrLast4] = useState('');
  const [trSign, setTrSign] = useState(user?.full_name || '');
  const [trNotes, setTrNotes] = useState('');

  // Paid Invoice Mailer Modal
  const [mailModal, setMailModal] = useState<{ open: boolean; row: any | null }>({ open: false, row: null });
  const [mailTo, setMailTo] = useState('');
  const [mailCc, setMailCc] = useState('');
  const [mailSubject, setMailSubject] = useState('');
  const [mailMessage, setMailMessage] = useState('');
  const [mailAttachInvoice, setMailAttachInvoice] = useState(false);
  const [mailFiles, setMailFiles] = useState<File[]>([]);
  const [mailDragActive, setMailDragActive] = useState(false);
  const [mailBusy, setMailBusy] = useState(false);
  const mailFileInputRef = useRef<HTMLInputElement>(null);

  const loadRows = useCallback(async () => {
    if (tab === 'cards') {
      setLoading(false);
      return;
    }
    if (suppressPageFetchRef.current > 0 && suppressPageFetchRef.current === page) {
      suppressPageFetchRef.current = 0;
      return;
    }
    suppressPageFetchRef.current = 0;
    const locate = pendingLocateRef.current;
    setLoading(true);
    try {
      let action = 'main_tracker';
      const params: Record<string, any> = { q, start_date: startDate, end_date: endDate, page, limit };
      if (tab === 'orders') {
        if (orderMode === 'sales_orders') {
          action = 'sales_orders';
        } else {
          action = 'main_tracker';
          params.mode = orderMode;
          if (locate?.id) params.locate_id = locate.id;
          if (locate?.invNo) params.locate_inv = locate.invNo;
        }
      } else if (tab === 'process') {
        action = 'process_tracker';
        params.filter_status = ptFilter;
        if (locate?.id) params.locate_id = locate.id;
        if (locate?.invNo) params.locate_inv = locate.invNo;
      } else if (tab === 'transactions') {
        action = 'transactions';
      }

      const res = await trackerService.list(action, params);
      if (res?.success && res.data) {
        if (locate && (action === 'main_tracker' || action === 'process_tracker')) {
          const locatedId = Number(res.data.located_id || 0);
          if (locatedId > 0) {
            pendingLocateRef.current = null;
            const resolvedPage = Number(res.data.resolved_page || page);
            if (resolvedPage > 0 && resolvedPage !== page) {
              suppressPageFetchRef.current = resolvedPage;
              setPage(resolvedPage);
            }
          } else if (action === 'process_tracker' && ptFilter !== 'all') {
            setPtFilter('all');
            setPage(1);
            return;
          } else if (action === 'main_tracker' && orderMode !== 'all') {
            setOrderModeState('all');
            setPage(1);
            return;
          } else {
            pendingLocateRef.current = null;
          }
        }
        setRows(res.data.rows || []);
        setTotal(res.data.total || 0);
        if (tab === 'process' && res.data.summary) {
          setPtSummary(res.data.summary);
        }
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to load tracker records.', 'error');
    } finally {
      setLoading(false);
    }
  }, [tab, orderMode, q, startDate, endDate, ptFilter, page, reloadNonce, notify]);

  useEffect(() => {
    const t = window.setTimeout(loadRows, 160);
    return () => window.clearTimeout(t);
  }, [loadRows]);

  const normTrkInv = (val: unknown) => String(val ?? '').trim().replace(/^#/, '').toUpperCase();

  useEffect(() => {
    if (!notifHighlight || loading || !rows.length) return;
    if (scrolledTriggerRef.current === notifHighlight.trigger) return;
    const targetInv = normTrkInv(notifHighlight.invNo);
    let domId = '';
    if (tab === 'process' && notifHighlight.tab === 'process') {
      const m = rows.find(
        (r) =>
          (notifHighlight.ptId > 0 && Number(r.proc_trackerid) === notifHighlight.ptId) ||
          (targetInv !== '' && normTrkInv(r.inv_number) === targetInv)
      );
      if (m) domId = `pt-${m.proc_trackerid}`;
    } else if (tab === 'orders' && orderMode !== 'sales_orders') {
      const m = rows.find(
        (r) =>
          (notifHighlight.mtId > 0 && Number(r.mgptracker_id) === notifHighlight.mtId) ||
          (targetInv !== '' && normTrkInv(r.inv_no) === targetInv)
      );
      if (m) domId = `mt-${m.mgptracker_id}`;
    }
    if (!domId) return;
    const triggerVal = notifHighlight.trigger;
    const t = window.setTimeout(() => {
      const el = document.querySelector(`[data-notif-row-id="${domId}"]`);
      if (el) {
        scrolledTriggerRef.current = triggerVal;
        el.scrollIntoView({ behavior: 'smooth', block: 'center' });
      }
    }, 60);
    return () => window.clearTimeout(t);
  }, [notifHighlight, loading, rows, tab, orderMode]);

  const ensureCustomers = useCallback(async () => {
    if (customers.length) return;
    const res = await erpService.listCustomers('').catch(() => ({ data: [] }));
    setCustomers(res?.data || []);
  }, [customers.length]);

  const openMtModal = (r: any | null) => {
    if (!r) return;
    ensureCustomers();
    setMtModal({ open: true, row: r });
    setMtDate(r?.date || todayYmd());
    setMtAccount(r?.account_name || '');
    setMtInv(r?.inv_no || '');
    setMtAmt(String(r?.total_amount ?? '0.00'));
    setMtPayStat(normalizeSelectOption(r?.payment_status, MAIN_TRACKER_PAYMENT_STATUS_OPTIONS));
    setMtDelStat(normalizeSelectOption(r?.delivery_status, DELIVERY_STATUS_OPTIONS));
    setMtTracking(r?.tracking_number || '');
    setMtNotes(r?.notes || '');
  };

  const mtRowIsPaid = Boolean(
    mtModal.row &&
      (isPaidOrCollectedStatusValue(mtModal.row.payment_status) ||
        String(mtModal.row.erp_invoice_status || '').trim().toUpperCase() === 'PAID')
  );

  const saveMainTracker = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!mtModal.row) return;
    const lockedPayStat = normalizeSelectOption(
      mtModal.row.payment_status,
      MAIN_TRACKER_PAYMENT_STATUS_OPTIONS
    );
    if (!canManagePaymentStatus) {
      if (mtPayStat.trim().toUpperCase() !== lockedPayStat.toUpperCase()) {
        notify('Only Accounting and Admin can set or change Payment status.', 'warning');
        return;
      }
    }
    const effectivePayStat = canManagePaymentStatus
      ? mtPayStat
      : mtModal.row
        ? String(mtModal.row.payment_status ?? '').trim()
        : 'PENDING';
    setMtBusy(true);
    try {
      const payload: Record<string, string> = {
        date: mtDate,
        account_name: mtAccount,
        inv_no: mtInv,
        total_amount: mtAmt,
        payment_status: effectivePayStat,
        delivery_status: mtDelStat,
        tracking_number: mtTracking,
        notes: mtNotes,
      };
      if (mtModal.row) {
        payload.id = String(mtModal.row.mgptracker_id);
      } else {
        payload.action = 'add';
      }
      const res = await trackerService.saveMainTracker(payload);
      if (res?.status === 'success' || res?.success) {
        notify(res.message || 'Tracker entry saved.', 'success');
        setMtModal({ open: false, row: null });
        loadRows();
      } else {
        notify(res?.message || 'Unable to save entry.', 'error');
      }
    } catch (err: any) {
      notify(err?.message || 'Save failed.', 'error');
    } finally {
      setMtBusy(false);
    }
  };

  const deleteMainTracker = async (id: number, inv: string) => {
    const key = `main-${id}`;
    if (deletingKey === key) return;
    if (!window.confirm(`Delete Main Tracker invoice ${inv}?`)) return;
    setDeletingKey(key);
    try {
      const res = await trackerService.deleteMainTracker(id);
      if (res?.success) {
        notify('Tracker entry removed.', 'success');
        loadRows();
      } else {
        notify(res?.message || 'Delete failed.', 'error');
      }
    } catch (err: any) {
      notify(err?.message || 'Delete failed.', 'error');
    } finally {
      setDeletingKey((prev) => (prev === key ? null : prev));
    }
  };

  const openHistory = async (id: number, inv: string) => {
    setHistModal({ open: true, inv, logs: [] });
    try {
      const res = await trackerService.fetchMainTrackerHistory(id);
      setHistModal({ open: true, inv, logs: res?.logs || res?.data || [] });
    } catch {
      setHistModal({ open: true, inv, logs: [] });
    }
  };

  const fetchPharmacyLookupData = useCallback(async (pharmacyName: string) => {
    const clean = pharmacyName.trim();
    if (!clean) {
      setPtAvailableCards([]);
      setPtUnavailableCardsCount(0);
      setPtInvoices([]);
      return;
    }
    setPtCardsLoading(true);
    setPtInvoicesLoading(true);
    try {
      const [cardsRes, invRes] = await Promise.all([
        canAccessCreditCards ? trackerService.getPharmacyCards(clean).catch(() => null) : Promise.resolve(null),
        trackerService.getPharmacyInvoices(clean).catch(() => null),
      ]);
      if (cardsRes?.success) {
        setPtAvailableCards(cardsRes.cards || []);
        setPtUnavailableCardsCount(cardsRes.unavailable_count || 0);
      } else {
        setPtAvailableCards([]);
        setPtUnavailableCardsCount(0);
      }
      if (invRes?.success) {
        setPtInvoices(invRes.invoices || []);
        if (invRes.customer_email) {
          setPtEmail((prev) => (prev.trim() === '' ? invRes.customer_email || '' : prev));
        }
      } else {
        setPtInvoices([]);
      }
    } finally {
      setPtCardsLoading(false);
      setPtInvoicesLoading(false);
    }
  }, [canAccessCreditCards]);

  useEffect(() => {
    if (!ptModal.open) return;
    const clean = ptPharmacy.trim();
    if (!clean) {
      setPtAvailableCards([]);
      setPtUnavailableCardsCount(0);
      setPtInvoices([]);
      return;
    }
    const timer = window.setTimeout(() => {
      void fetchPharmacyLookupData(clean);
    }, 260);
    return () => window.clearTimeout(timer);
  }, [ptModal.open, ptPharmacy, fetchPharmacyLookupData]);

  const executeVaultAction = useCallback((action: PendingVaultAction) => {
    if (action.type === 'import') {
      setImportOpen(true);
    } else if (action.type === 'add_method') {
      setAddMethodOpen(true);
    } else if (action.type === 'manual_auth') {
      setManualAuthTarget({
        customerId: action.customerId,
        customerName: action.customerName,
        payId: action.payId,
        invoiceNo: action.invoiceNo,
        amount: action.amount,
      });
    }
  }, []);

  useEffect(() => {
    const onGateLocked = () => {
      if (importOpen || addMethodOpen || manualAuthTarget) {
        if (importOpen) setPendingVaultAction({ type: 'import' });
        else if (addMethodOpen) setPendingVaultAction({ type: 'add_method' });
        else if (manualAuthTarget) setPendingVaultAction({ type: 'manual_auth', ...manualAuthTarget });
        setImportOpen(false);
        setAddMethodOpen(false);
        setManualAuthTarget(null);
        setGateCodeInput('');
        setGateUnlockOpen(true);
      }
    };
    window.addEventListener('mdash:payment-gate-locked', onGateLocked);
    return () => window.removeEventListener('mdash:payment-gate-locked', onGateLocked);
  }, [importOpen, addMethodOpen, manualAuthTarget]);

  const runVaultProtectedAction = useCallback(async (action: PendingVaultAction) => {
    await ensureCustomers();
    try {
      const st = await paymentService.securityStatus();
      if (st?.success && st.data) {
        if (!st.data.allowed) {
          notify('Only Admin and Accounting can access Credit Cards and Manual Authorization.', 'warning');
          return;
        }
        if (!st.data.has_code) {
          notify('Please set your personal security code in the Credit Cards tab first.', 'warning');
          setPage(1);
          setTabState('cards');
          const next = new URLSearchParams();
          next.set('tab', 'cards');
          setSearchParams(next, { replace: true });
          return;
        }
        if (!st.data.unlocked) {
          setPendingVaultAction(action);
          setGateCodeInput('');
          setGateUnlockOpen(true);
          return;
        }
      }
      executeVaultAction(action);
    } catch (err: any) {
      notify(err?.message || 'Unable to verify Credit Card vault access.', 'error');
    }
  }, [ensureCustomers, executeVaultAction, notify, setSearchParams]);

  const handleUnlockGateForAction = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!gateCodeInput.trim()) return;
    setGateBusy(true);
    try {
      const res = await paymentService.verifySecurityCode(gateCodeInput.trim());
      if (res?.success && res.unlocked) {
        const nextAction = pendingVaultAction || { type: 'import' as const };
        setGateUnlockOpen(false);
        setGateCodeInput('');
        setPendingVaultAction(null);
        executeVaultAction(nextAction);
        notify('Credit Cards vault unlocked.', 'success');
      } else {
        notify(res?.message || 'Incorrect security code.', 'error');
      }
    } catch (err: any) {
      notify(err?.message || 'Security code verification failed.', 'error');
    } finally {
      setGateBusy(false);
    }
  };

  const openPtModal = (r: any | null) => {
    if (!canManagePayments) return;
    ensureCustomers();
    setPtModal({ open: true, row: r });
    setPtDate(r?.date || todayYmd());
    setPtPharmacy(r?.pharmacy_name || '');
    setPtInv(r?.inv_number || '');
    setPtErpInvId(r?.erp_invoice_id ? Number(r.erp_invoice_id) : null);
    setPtPayId(r?.pay_id ? Number(r.pay_id) : 0);
    setPtCc(r?.ccdigit || '');
    setPtAmt(String(r?.processed_amount ?? '0.00'));
    setPtAuthBy(r?.authorization_form || '');
    setPtTransNo(r?.trans_number || '');
    setPtStatus(normalizeSelectOption(r?.status || 'Pending', PROCESS_TRACKER_STATUS_OPTIONS));
    setPtMethod(r?.payment_method || '');
    setPtRevertReason('');
    setPtEmail(r?.email || '');
    setPtNotes(r?.notes || '');
    setPtAvailableCards([]);
    setPtUnavailableCardsCount(0);
    setPtInvoices([]);
    setPtSendEmail(false);
    setPtEmailCc('');
    setPtEmailSubject('');
    setPtEmailMessage('');
    setPtInvPreviewOpen(false);
  };

  const hasPaidWord = (val?: string | null): boolean => /\bPAID\b/i.test(String(val || '').trim());

  const PAID_STATUS_SET = new Set(['PAID', 'PAID IN ONE UP', 'WEBSITE PAID', 'PAYLINK PAID']);
  const ptOldWasPaid = Boolean(ptModal.row && PAID_STATUS_SET.has(String(ptModal.row.status || '').trim().toUpperCase()));
  const ptOldWasCollected = Boolean(ptModal.row && isPaidOrCollectedStatusValue(ptModal.row.status));
  const ptNewIsPaid = PAID_STATUS_SET.has(String(ptStatus || '').trim().toUpperCase());
  const ptRequiresRevertReason = ptOldWasPaid && !ptNewIsPaid;

  const selectedPtInvoice =
    ptInvoices.find((inv) => inv.inv_no.trim().toUpperCase() === ptInv.trim().toUpperCase()) || null;
  const ptStatusHasPaid = hasPaidWord(ptStatus);
  const ptInvoiceHasPaid = Boolean(
    selectedPtInvoice && (selectedPtInvoice.contains_paid || hasPaidWord(selectedPtInvoice.payment_status)),
  );
  const showPtEmailPanel = ptStatusHasPaid || ptInvoiceHasPaid;

  const ptPreviewUrl =
    selectedPtInvoice?.invoice_view_url ||
    (ptErpInvId && ptErpInvId > 0 ? `/table_settings/erp_so_pdf.php?type=inv&id=${ptErpInvId}` : '');
  const ptDownloadUrl =
    selectedPtInvoice?.invoice_download_url ||
    (ptErpInvId && ptErpInvId > 0 ? `/table_settings/erp_so_pdf.php?type=inv&id=${ptErpInvId}&download=1` : '');

  const isPtSectionOneComplete = Boolean(ptDate.trim() && ptPharmacy.trim() && ptInv.trim());
  const isPtSectionTwoComplete = Boolean(
    ptStatus.trim() && (!ptRequiresRevertReason || ptRevertReason.trim())
  );
  const isPtSectionThreeComplete = !ptSendEmail || Boolean(ptEmail.trim());

  const renderSectionBadge = (complete: boolean) => (
    <span
      className={`inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 text-[11px] font-semibold border transition-colors shrink-0 ${
        complete
          ? 'bg-emerald-50 text-emerald-700 border-emerald-200 dark:bg-emerald-950/40 dark:text-emerald-300 dark:border-emerald-800/60'
          : 'bg-slate-100 text-slate-500 border-slate-200 dark:bg-slate-800/70 dark:text-slate-400 dark:border-slate-700'
      }`}
    >
      <CheckCircle2
        className={`w-3.5 h-3.5 ${
          complete ? 'text-emerald-600 dark:text-emerald-400' : 'text-slate-400 dark:text-slate-500'
        }`}
      />
      {complete ? 'Complete' : 'Incomplete'}
    </span>
  );

  const saveProcessTracker = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!canManagePayments) {
      notify('Only Accounting and Admin can add or modify payment records.', 'warning');
      return;
    }
    if (!canVerifyPaid && (ptOldWasCollected || isPaidOrCollectedStatusValue(ptStatus))) {
      notify('Only Accounting and Admin can verify, mark, or modify Paid invoice payments.', 'warning');
      return;
    }
    if (ptRequiresRevertReason && !ptRevertReason.trim()) {
      notify('Please enter a reversal reason before changing a Paid entry back to ' + ptStatus + '.', 'warning');
      return;
    }
    if (showPtEmailPanel && ptSendEmail && !ptEmail.trim()) {
      notify('Please enter the customer email address to send the paid invoice email (or uncheck Send to Customer).', 'warning');
      return;
    }
    setMtBusy(true);
    try {
      const res = await trackerService.saveProcessTracker({
        id: ptModal.row ? ptModal.row.proc_trackerid : 0,
        date: ptDate,
        pharmacy_name: ptPharmacy,
        inv_number: ptInv,
        ...(ptErpInvId ? { erp_invoice_id: ptErpInvId } : {}),
        ...(ptPayId > 0 ? { pay_id: ptPayId } : {}),
        ccdigit: ptCc,
        processed_amount: ptAmt,
        authorization_form: ptAuthBy,
        payment_method: ptMethod,
        trans_number: ptTransNo,
        status: ptStatus,
        revert_reason: ptRequiresRevertReason ? ptRevertReason.trim() : '',
        email: ptEmail,
        notes: ptNotes,
        ...(showPtEmailPanel && ptSendEmail
          ? {
              send_email: 1,
              send_to_email: ptEmail.trim(),
              cc_emails: ptEmailCc.trim(),
              email_subject: ptEmailSubject.trim(),
              email_message: ptEmailMessage.trim(),
            }
          : {}),
      });
      if (res?.success) {
        if (showPtEmailPanel && ptSendEmail && res.email_error) {
          notify(res.message || 'Saved, but email could not be sent.', 'warning');
        } else {
          notify(res.message || 'Payment process entry saved.', 'success');
        }
        setPtModal({ open: false, row: null });
        setPtInvPreviewOpen(false);
        loadRows();
      } else {
        notify(res?.message || 'Could not save record.', 'error');
      }
    } catch (err: any) {
      notify(err?.message || 'Failed to save process tracker record.', 'error');
    } finally {
      setMtBusy(false);
    }
  };

  const deleteProcessTracker = async (id: number) => {
    if (!canManagePayments) {
      notify('Only Accounting and Admin can delete payment records.', 'warning');
      return;
    }
    const key = `proc-${id}`;
    if (deletingKey === key) return;
    if (!window.confirm('Delete this process tracker record?')) return;
    setDeletingKey(key);
    try {
      const res = await trackerService.deleteProcessTracker(id);
      if (res?.success) {
        notify('Deleted.', 'success');
        loadRows();
      } else {
        notify(res?.message || 'Failed to delete process tracker record.', 'error');
      }
    } catch (err: any) {
      notify(err?.message || 'Failed to delete.', 'error');
    } finally {
      setDeletingKey((prev) => (prev === key ? null : prev));
    }
  };

  const saveTransaction = async (e: React.FormEvent) => {
    e.preventDefault();
    setMtBusy(true);
    try {
      const res = await trackerService.addTransaction({
        customer_pay_id: trCustId,
        transactionDate: trDate,
        invoice: trInv,
        totalSales: trSales,
        transactionNumber: trNo,
        status: trStatus,
        cardUsed: trCardUsed,
        trans_cc: trLast4,
        sign: trSign,
        ar_comment: trNotes,
      });
      if (res?.status === 'success') {
        notify('Transaction saved.', 'success');
        setTrModalOpen(false);
        setTrInv('');
        setTrSales('');
        setTrNo('');
        setTrNotes('');
        loadRows();
      } else {
        notify(res?.message || 'Failed to save transaction.', 'error');
      }
    } catch (err: any) {
      notify(err?.message || 'Failed to save transaction.', 'error');
    } finally {
      setMtBusy(false);
    }
  };

  const formatAttachmentSize = (bytes: number): string => {
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
    return `${(bytes / (1024 * 1024)).toFixed(2)} MB`;
  };

  const resolveCustomerEmailForRow = useCallback(
    (r: any, customerList: CustomerRow[]): string => {
      const direct = String(r?.customer_email || '').trim();
      if (direct) return direct;
      const cid = Number(r?.customerID || 0);
      if (cid > 0) {
        const byId = customerList.find((c) => Number(c.customer_id) === cid && String(c.customer_email || '').trim());
        if (byId?.customer_email) return String(byId.customer_email).trim();
      }
      const acctNorm = String(r?.account_name || '').trim().toUpperCase();
      if (acctNorm) {
        const byName = customerList.find(
          (c) => String(c.customer_name || '').trim().toUpperCase() === acctNorm && String(c.customer_email || '').trim(),
        );
        if (byName?.customer_email) return String(byName.customer_email).trim();
      }
      return '';
    },
    [],
  );

  useEffect(() => {
    if (!mailModal.open || !mailModal.row || mailTo.trim() !== '' || !customers.length) return;
    const resolved = resolveCustomerEmailForRow(mailModal.row, customers);
    if (resolved) {
      setMailTo(resolved);
    }
  }, [mailModal, mailTo, customers, resolveCustomerEmailForRow]);

  const openPaidMailer = (r: any) => {
    ensureCustomers();
    const invNo = String(r?.inv_no || '').trim();
    const accountName = String(r?.account_name || '').trim() || 'Customer';
    const amtFmt = fmtMoney(String(r?.total_amount || '0').replace(/,/g, ''));
    const payStatus = formatPaymentStatusLabel(r?.payment_status, 'PAID');
    const dateFmt = fmtDate(r?.date) || todayYmd();
    const initialEmail = resolveCustomerEmailForRow(r, customers);

    setMailModal({ open: true, row: r });
    setMailTo(initialEmail);
    setMailCc('');
    setMailSubject(
      `Payment Confirmation: ${invNo ? `Invoice #${invNo} Paid` : 'Invoice Paid'} — ${companyDisplay}`,
    );
    setMailMessage(
      `Hello ${accountName},\n\n` +
        `This is to notify you that ${invNo ? `your Invoice #${invNo}` : 'your invoice'} ` +
        `in the amount of ${amtFmt}${payStatus ? ` (${payStatus})` : ''} dated ${dateFmt} has been marked as paid.\n\n` +
        `Thank you for your business!\n\n` +
        `Best regards,\n${companyDisplay}`,
    );
    setMailAttachInvoice(false);
    setMailFiles([]);
    setMailDragActive(false);
  };

  const closePaidMailer = () => {
    if (mailBusy) return;
    setMailModal({ open: false, row: null });
    setMailFiles([]);
    setMailDragActive(false);
  };

  const addMailerFiles = (incoming: FileList | File[]) => {
    const picked = Array.from(incoming || []);
    if (!picked.length) return;
    const maxPerFile = 10 * 1024 * 1024;
    const maxTotal = 20 * 1024 * 1024;
    const allowedExt = new Set(['pdf', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'csv', 'txt', 'doc', 'docx', 'xls', 'xlsx']);

    setMailFiles((prev) => {
      const next = [...prev];
      let totalSize = next.reduce((acc, f) => acc + f.size, 0);
      for (const file of picked) {
        if (next.length >= 10) {
          notify('You can attach at most 10 files per email.', 'warning');
          break;
        }
        const ext = file.name.split('.').pop()?.toLowerCase() || '';
        if (!allowedExt.has(ext)) {
          notify(
            `Unsupported file "${file.name}". Allowed: PDF, JPG, PNG, GIF, WEBP, CSV, TXT, DOC, DOCX, XLS, XLSX.`,
            'warning',
          );
          continue;
        }
        if (file.size <= 0 || file.size > maxPerFile) {
          notify(`"${file.name}" must be between 1 byte and 10 MB.`, 'warning');
          continue;
        }
        if (totalSize + file.size > maxTotal) {
          notify('Total attachment size cannot exceed 20 MB.', 'warning');
          break;
        }
        const dup = next.some(
          (f) => f.name === file.name && f.size === file.size && f.lastModified === file.lastModified,
        );
        if (!dup) {
          next.push(file);
          totalSize += file.size;
        }
      }
      return next;
    });
  };

  const removeMailerFile = (idx: number) => {
    setMailFiles((prev) => prev.filter((_, i) => i !== idx));
  };

  const sendPaidInvoiceEmail = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!mailModal.row) return;
    if (!mailTo.trim()) {
      notify('Please enter at least one recipient email address.', 'warning');
      return;
    }
    setMailBusy(true);
    try {
      const fd = new FormData();
      fd.append('tracker_id', String(mailModal.row.mgptracker_id));
      fd.append('to_email', mailTo.trim());
      fd.append('cc_emails', mailCc.trim());
      fd.append('subject', mailSubject.trim());
      fd.append('message', mailMessage);
      fd.append('attach_invoice_pdf', mailAttachInvoice ? '1' : '0');
      mailFiles.forEach((file) => {
        fd.append('attachments[]', file, file.name);
      });

      const res = await trackerService.sendPaidEmail(fd);
      if (res?.success) {
        const attCount = res.data?.attachments?.length || 0;
        notify(
          res.message ||
            `Paid invoice notification sent to ${mailTo.trim()}${attCount ? ` (${attCount} attachment${attCount === 1 ? '' : 's'})` : ''}.`,
          'success',
        );
        setMailModal({ open: false, row: null });
        setMailFiles([]);
      } else {
        notify(res?.message || 'Unable to send paid invoice email.', 'error');
      }
    } catch (err: any) {
      notify(err?.message || 'Failed to send paid invoice email.', 'error');
    } finally {
      setMailBusy(false);
    }
  };

  const isMainTab = tab === 'orders' && orderMode !== 'sales_orders';
  const isSalesOrdersView = tab === 'orders' && orderMode === 'sales_orders';
  const activeMeta: ViewMeta =
    tab === 'orders'
      ? ORDER_VIEW_META[orderMode]
      : tab === 'transactions'
        ? EXTRA_VIEW_META.transactions
        : EXTRA_VIEW_META.process;
  const hasActiveFilters = Boolean(q || startDate || endDate || (tab === 'process' && ptFilter !== 'all'));

  const [exportingMain, setExportingMain] = useState(false);
  const [exportMenuOpen, setExportMenuOpen] = useState(false);
  const exportMenuRef = useRef<HTMLDivElement | null>(null);

  useEffect(() => {
    if (!exportMenuOpen) return;
    const onMouseDown = (e: MouseEvent) => {
      if (exportMenuRef.current && !exportMenuRef.current.contains(e.target as Node)) {
        setExportMenuOpen(false);
      }
    };
    const onKeyDown = (e: KeyboardEvent) => {
      if (e.key === 'Escape') {
        setExportMenuOpen(false);
      }
    };
    document.addEventListener('mousedown', onMouseDown);
    document.addEventListener('keydown', onKeyDown);
    return () => {
      document.removeEventListener('mousedown', onMouseDown);
      document.removeEventListener('keydown', onKeyDown);
    };
  }, [exportMenuOpen]);

  const currentMainMode: 'all' | 'open' | 'processed' =
    orderMode === 'open' ? 'open' : orderMode === 'processed' ? 'processed' : 'all';
  const hasMainScopeOrFilters = Boolean(
    q.trim() || startDate.trim() || endDate.trim() || currentMainMode !== 'all',
  );

  const handleExportMainTracker = async (
    format: 'xlsx' | 'xls' | 'csv',
    exportAllUnfiltered = false,
  ) => {
    if (exportingMain) return;
    setExportMenuOpen(false);
    setExportingMain(true);
    try {
      const { filename } = await trackerService.downloadMainTrackerExport({
        format,
        mode: exportAllUnfiltered ? 'all' : currentMainMode,
        q: exportAllUnfiltered ? '' : q,
        startDate: exportAllUnfiltered ? '' : startDate,
        endDate: exportAllUnfiltered ? '' : endDate,
      });
      notify(`Exported ${filename}`, 'success');
    } catch (err: any) {
      notify(err?.message || 'Unable to export Main Tracker.', 'error');
    } finally {
      setExportingMain(false);
    }
  };

  const clearFilters = () => {
    setPage(1);
    setQ('');
    setStartDate('');
    setEndDate('');
    setPtFilter('all');
    if (searchParams.get('q') || searchParams.get('start_date') || searchParams.get('end_date')) {
      syncTrackerUrl(tab, orderMode);
    }
  };

  const renderSkeletonRows = (colCount: number) =>
    SKEL_WIDTHS.map((widths, rowIdx) => (
      <tr key={rowIdx} className="trk-skel-row" aria-hidden="true">
        {Array.from({ length: colCount }).map((_, colIdx) => {
          const w = widths[colIdx % widths.length];
          const pink = (rowIdx + colIdx) % 3 === 1 ? 'trk-skel-pill--pink' : '';
          return (
            <td key={colIdx}>
              <span className={`cust-skel-bar trk-skel-pill ${pink}`} style={{ width: w }} />
            </td>
          );
        })}
      </tr>
    ));

  const renderEmptyRow = (colCount: number) => (
    <tr className="trk-empty-row">
      <td colSpan={colCount} className="cust-empty-cell">
        <div className="cust-empty-box trk-empty-box">
          <span className={`trk-empty-icon ${activeMeta.emptyIconMod}`} aria-hidden="true">
            {activeMeta.icon}
          </span>
          <p className="trk-empty-title">{activeMeta.emptyTitle}</p>
          <p className="trk-empty-desc">{activeMeta.emptyDesc}</p>
          {hasActiveFilters && (
            <button type="button" onClick={clearFilters} className="cust-btn cust-btn--ghost mt-2">
              <XCircle />
              <span>Clear filters</span>
            </button>
          )}
        </div>
      </td>
    </tr>
  );

  const renderTabsList = (inHeader: boolean) => (
    <div
      className={`cust-tabs trk-tabs ${inHeader ? 'trk-tabs--header' : ''}`}
      role="tablist"
      aria-label="Tracker views"
    >
      {TOP_TABS.filter((tMeta) => !tMeta.restrictedToAccountingAdmin || canAccessCreditCards).map((tMeta) => {
        const isActive = tab === tMeta.key;
        return (
          <button
            key={tMeta.key}
            type="button"
            role="tab"
            aria-selected={isActive}
            onClick={() => setTab(tMeta.key)}
            className={`cust-tab trk-tab ${isActive ? 'cust-tab--active' : ''}`}
          >
            {tMeta.icon}
            <span>{tMeta.label}</span>
            {isActive && (
              <span className="cust-tab__count">
                {tab === 'cards'
                  ? (cardsLoading ? '…' : cardsTotal !== null ? cardsTotal.toLocaleString() : 'Vault')
                  : (loading ? '…' : total.toLocaleString())}
              </span>
            )}
          </button>
        );
      })}
    </div>
  );

  return (
    <div className="cust-page mt-page">
      <AppHeaderSlot>
        <div
          ref={headerTabsScrollRef}
          className="cust-scope trk-header-tabs-wrap erp-scroll-thin hidden md:flex items-center"
        >
          {renderTabsList(true)}
        </div>
      </AppHeaderSlot>

      <div className="cust-inner">
        <header className="cust-header">
          <div className="cust-header__titles">
            <h1 className="cust-title">Trackers &amp; Order Logs</h1>
            <p className="cust-subtitle">
              {canAccessCreditCards
                ? 'Orders & Delivery, Payments, Credit Cards & Transaction History'
                : 'Orders & Delivery, Payments & Transaction History'}
            </p>
          </div>

          <div className="cust-actions">
            {isMainTab && (
              <div className="cust-split-btn" ref={exportMenuRef}>
                <button
                  type="button"
                  onClick={() => handleExportMainTracker('xlsx', false)}
                  disabled={exportingMain}
                  className="cust-btn cust-btn--export cust-split-btn__main"
                  title={`Export ${activeMeta.cardTitle} to a formatted Excel workbook (.xlsx)`}
                >
                  {exportingMain ? <Loader2 className="animate-spin" /> : <FileSpreadsheet />}
                  <span>{exportingMain ? 'Exporting...' : 'Export Excel'}</span>
                </button>
                <button
                  type="button"
                  onClick={() => setExportMenuOpen((prev) => !prev)}
                  disabled={exportingMain}
                  className="cust-btn cust-btn--export cust-split-btn__caret"
                  aria-haspopup="menu"
                  aria-expanded={exportMenuOpen}
                  aria-label="Main Tracker export options"
                  title="Choose Excel (.xlsx / .xls) or CSV format"
                >
                  <ChevronDown />
                </button>

                {exportMenuOpen && (
                  <div className="cust-dropdown-menu" role="menu">
                    <div className="cust-dropdown-menu__label">
                      {hasMainScopeOrFilters
                        ? `${activeMeta.cardTitle}${loading ? '' : ` (${total.toLocaleString()})`}`
                        : 'Export All Orders'}
                    </div>
                    <button
                      type="button"
                      role="menuitem"
                      className="cust-dropdown-menu__item"
                      onClick={() => handleExportMainTracker('xlsx', false)}
                    >
                      <span>Excel Workbook (.xlsx)</span>
                      <span className="cust-dropdown-menu__badge">Recommended</span>
                    </button>
                    <button
                      type="button"
                      role="menuitem"
                      className="cust-dropdown-menu__item"
                      onClick={() => handleExportMainTracker('xls', false)}
                    >
                      <span>Legacy Excel (.xls)</span>
                      <span className="cust-dropdown-menu__hint">Styled XML</span>
                    </button>
                    <button
                      type="button"
                      role="menuitem"
                      className="cust-dropdown-menu__item"
                      onClick={() => handleExportMainTracker('csv', false)}
                    >
                      <span>CSV File (.csv)</span>
                      <span className="cust-dropdown-menu__hint">Clean data</span>
                    </button>

                    {hasMainScopeOrFilters && (
                      <>
                        <div className="cust-dropdown-menu__divider" />
                        <div className="cust-dropdown-menu__label">Export All Orders (Unfiltered)</div>
                        <button
                          type="button"
                          role="menuitem"
                          className="cust-dropdown-menu__item"
                          onClick={() => handleExportMainTracker('xlsx', true)}
                        >
                          <span>All Orders Excel (.xlsx)</span>
                        </button>
                        <button
                          type="button"
                          role="menuitem"
                          className="cust-dropdown-menu__item"
                          onClick={() => handleExportMainTracker('xls', true)}
                        >
                          <span>All Orders Legacy Excel (.xls)</span>
                        </button>
                        <button
                          type="button"
                          role="menuitem"
                          className="cust-dropdown-menu__item"
                          onClick={() => handleExportMainTracker('csv', true)}
                        >
                          <span>All Orders CSV (.csv)</span>
                        </button>
                      </>
                    )}
                  </div>
                )}
              </div>
            )}
            {tab === 'process' && (
              <>
                {canAccessCreditCards && (
                  <button
                    type="button"
                    onClick={() => void runVaultProtectedAction({ type: 'import' })}
                    className="cust-btn cust-btn--secondary"
                    title="Import ACH / Credit Card authorization forms directly into Credit Cards & Payments"
                  >
                    <Upload />
                    <span>Import ACH/CC</span>
                  </button>
                )}
                <a
                  href={trackerService.exportProcessTrackerCsvUrl(ptFilter, q, startDate, endDate)}
                  className="cust-btn cust-btn--export"
                  title="Download Payments CSV"
                >
                  <Download />
                  <span>CSV</span>
                </a>
                {canAccessCreditCards && (
                  <>
                    <button
                      type="button"
                      onClick={() => openPtModal(null)}
                      className="cust-btn cust-btn--secondary"
                      title="Log non-card payment (Cheque, Website, Paylink, COD) or pending queue entry"
                    >
                      <Plus />
                      <span>Queue / Non-Card</span>
                    </button>
                    <button
                      type="button"
                      onClick={() => void runVaultProtectedAction({ type: 'add_method' })}
                      className="cust-btn cust-btn--secondary"
                      title="Register an encrypted card, ACH, or cheque profile"
                    >
                      <CreditCard />
                      <span>Add Payment Method</span>
                    </button>
                    <button
                      type="button"
                      onClick={() => void runVaultProtectedAction({ type: 'manual_auth' })}
                      className="cust-btn cust-btn--primary"
                      title="Charge card/ACH, sync Process Tracker / ERP Invoices, and auto-email CC & Invoice PDFs"
                    >
                      <ShieldCheck />
                      <span>Manual Authorization</span>
                    </button>
                  </>
                )}
              </>
            )}
            {isSalesOrdersView && (
              <a
                href={trackerService.exportSalesOrdersCsvUrl(q, startDate, endDate)}
                className="cust-btn cust-btn--export"
                title="Export Legacy Sales Orders CSV"
              >
                <Download />
                <span>Export SO CSV</span>
              </a>
            )}
            {tab === 'transactions' && (
              <>
                <a
                  href={trackerService.exportTransactionsCsvUrl(q, startDate, endDate)}
                  className="cust-btn cust-btn--export"
                  title="Download Transactions CSV"
                >
                  <Download />
                  <span>CSV</span>
                </a>
                {canVerifyPaid && (
                  <button
                    type="button"
                    onClick={() => {
                      ensureCustomers();
                      setTrModalOpen(true);
                    }}
                    className="cust-btn cust-btn--primary"
                  >
                    <Plus />
                    <span>Add Transaction</span>
                  </button>
                )}
              </>
            )}
          </div>
        </header>

        {/* Mobile fallback sub-navigation pill tabs */}
        <div className="trk-tabs-wrap md:hidden">
          {renderTabsList(false)}
        </div>

        {/* Payments (Process Tracker) 3-Card KPI Strip */}
        {tab === 'process' && (
          <section className="trk-kpi-grid" aria-label="Payments summary metrics">
            {/* Card 1: Pending / Paid / Declined Count Dropdown */}
            <article
              className={`trk-kpi-card ${
                kpiCountMode === 'paid'
                  ? 'trk-kpi-card--teal'
                  : kpiCountMode === 'declined'
                    ? 'trk-kpi-card--rose'
                    : 'trk-kpi-card--amber'
              }`}
            >
              <div className="trk-kpi-top">
                <select
                  value={kpiCountMode}
                  onChange={(e) => setKpiCountMode(e.target.value as 'pending' | 'paid' | 'declined')}
                  className="trk-kpi-select"
                  aria-label="Select payment status count metric"
                >
                  <option value="pending">Pending</option>
                  <option value="paid">Paid</option>
                  <option value="declined">Declined</option>
                </select>
                <span
                  className={`trk-kpi-icon ${
                    kpiCountMode === 'paid'
                      ? 'trk-kpi-icon--teal'
                      : kpiCountMode === 'declined'
                        ? 'trk-kpi-icon--rose'
                        : 'trk-kpi-icon--amber'
                  }`}
                  aria-hidden="true"
                >
                  {kpiCountMode === 'paid' ? (
                    <CheckCircle2 />
                  ) : kpiCountMode === 'declined' ? (
                    <XCircle />
                  ) : (
                    <Clock />
                  )}
                </span>
              </div>
              <div className="trk-kpi-value">
                {(kpiCountMode === 'paid'
                  ? ptSummary.paid_count
                  : kpiCountMode === 'declined'
                    ? ptSummary.declined_count
                    : ptSummary.pending_count
                ).toLocaleString()}
              </div>
              <div className="trk-kpi-foot">
                <span>
                  {kpiCountMode === 'paid'
                    ? 'Settled & verified payments'
                    : kpiCountMode === 'declined'
                      ? 'Declined / failed attempts'
                      : 'Awaiting payment processing'}
                </span>
                <button
                  type="button"
                  className="trk-kpi-filter-link"
                  onClick={() => {
                    setPage(1);
                    setPtFilter(kpiCountMode);
                  }}
                >
                  Filter list
                </button>
              </div>
            </article>

            {/* Card 2: Amount Processed / Pending Amount / Declined Amount Dropdown */}
            <article
              className={`trk-kpi-card ${
                kpiAmountMode === 'processed'
                  ? 'trk-kpi-card--teal'
                  : kpiAmountMode === 'declined'
                    ? 'trk-kpi-card--rose'
                    : 'trk-kpi-card--amber'
              }`}
            >
              <div className="trk-kpi-top">
                <select
                  value={kpiAmountMode}
                  onChange={(e) => setKpiAmountMode(e.target.value as 'processed' | 'pending' | 'declined')}
                  className="trk-kpi-select"
                  aria-label="Select payment amount metric"
                >
                  <option value="processed">Amount Processed</option>
                  <option value="pending">Pending Amount</option>
                  <option value="declined">Declined Amount</option>
                </select>
                <span
                  className={`trk-kpi-icon ${
                    kpiAmountMode === 'processed'
                      ? 'trk-kpi-icon--teal'
                      : kpiAmountMode === 'declined'
                        ? 'trk-kpi-icon--rose'
                        : 'trk-kpi-icon--amber'
                  }`}
                  aria-hidden="true"
                >
                  <DollarSign />
                </span>
              </div>
              <div className="trk-kpi-value">
                {fmtMoney(
                  kpiAmountMode === 'processed'
                    ? ptSummary.processed_amount
                    : kpiAmountMode === 'declined'
                      ? ptSummary.declined_amount
                      : ptSummary.pending_amount,
                )}
              </div>
              <div className="trk-kpi-foot">
                <span>
                  {kpiAmountMode === 'processed'
                    ? 'Total settled volume'
                    : kpiAmountMode === 'declined'
                      ? 'Total declined volume'
                      : 'Total awaiting collection'}
                </span>
                <button
                  type="button"
                  className="trk-kpi-filter-link"
                  onClick={() => {
                    setPage(1);
                    setPtFilter(kpiAmountMode === 'processed' ? 'paid' : kpiAmountMode);
                  }}
                >
                  View rows
                </button>
              </div>
            </article>

            {/* Card 3: MTD Processed */}
            <article className="trk-kpi-card trk-kpi-card--indigo">
              <div className="trk-kpi-top">
                <span className="trk-kpi-label">MTD Processed</span>
                <span className="trk-kpi-icon" aria-hidden="true">
                  <CreditCard />
                </span>
              </div>
              <div className="trk-kpi-value">{fmtMoney(ptSummary.mtd_processed_amount)}</div>
              <div className="trk-kpi-foot">
                <span>
                  Paid &amp; settled in {ptSummary.mtd_label || 'this month'} ·{' '}
                  {ptSummary.mtd_processed_count.toLocaleString()} record
                  {ptSummary.mtd_processed_count === 1 ? '' : 's'}
                </span>
              </div>
            </article>
          </section>
        )}

        {/* Credit Cards Vault Tab (Admin & Accounting only) */}
        {tab === 'cards' && canAccessCreditCards && (
          <PaymentSecurityGate embedded>
            {({ lockVault, openChangeCode }) => (
              <CreditCardsVaultWorkspace
                key={cardsRefreshNonce}
                embedded
                customers={customers}
                lockVault={lockVault}
                openChangeCode={openChangeCode}
                onTotalChange={(nextTotal, nextLoading) => {
                  setCardsTotal(nextTotal);
                  setCardsLoading(nextLoading);
                }}
                onDataChanged={() => {
                  setReloadNonce((n) => n + 1);
                }}
              />
            )}
          </PaymentSecurityGate>
        )}

        {/* Active Tracker Card */}
        {tab !== 'cards' && (
        <section className="cust-card" aria-label={activeMeta.cardTitle}>
          <div className="cust-card-head">
            <div className="cust-card-head__left">
              <span className={`cust-card-icon ${activeMeta.cardIconMod}`} aria-hidden="true">
                {activeMeta.icon}
              </span>
              <div className="min-w-0">
                <h2 className="cust-card-title">{activeMeta.cardTitle}</h2>
                <p className="cust-card-sub">{activeMeta.cardSub}</p>
              </div>
              <span className={`cust-count-pill ${activeMeta.countPillMod}`}>
                {loading ? 'Loading...' : `${total.toLocaleString()} ${total === 1 ? 'entry' : 'entries'}`}
              </span>
              {notifHighlight && (
                <span className="cust-notif-focus-pill">
                  <span>
                    Highlighted: {notifHighlight.invNo || `#${notifHighlight.ptId || notifHighlight.mtId}`}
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
              <div className="cust-date-range trk-date-range" aria-label="Filter by date range">
                <div className="trk-date-field">
                  <span className="cust-date-range__label">From</span>
                  <input
                    type="date"
                    value={startDate}
                    onChange={(e) => {
                      setPage(1);
                      setStartDate(e.target.value);
                    }}
                    aria-label="Start date"
                  />
                </div>
                <span className="cust-date-range__arrow" aria-hidden="true">&rarr;</span>
                <div className="trk-date-field">
                  <span className="cust-date-range__label">To</span>
                  <input
                    type="date"
                    value={endDate}
                    onChange={(e) => {
                      setPage(1);
                      setEndDate(e.target.value);
                    }}
                    aria-label="End date"
                  />
                </div>
              </div>

              {hasActiveFilters && (
                <button
                  type="button"
                  onClick={clearFilters}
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
              <Search />
              <input
                type="text"
                value={q}
                onChange={(e) => {
                  setPage(1);
                  setQ(e.target.value);
                }}
                placeholder={activeMeta.searchPlaceholder}
                className="cust-input"
                aria-label="Search tracker entries"
              />
            </div>

            {tab === 'orders' && (
              <div className="cust-tabs" role="tablist" aria-label="Filter order tracker status">
                {ORDER_MODE_FILTERS.map((f) => {
                  const active = orderMode === f.key;
                  return (
                    <button
                      key={f.key}
                      type="button"
                      role="tab"
                      aria-selected={active}
                      onClick={() => setOrderMode(f.key)}
                      className={`cust-tab ${active ? 'cust-tab--active' : ''}`}
                    >
                      {f.icon}
                      <span>{f.label}</span>
                    </button>
                  );
                })}
              </div>
            )}

            {tab === 'process' && (
              <select
                value={ptFilter}
                onChange={(e) => {
                  setPage(1);
                  setPtFilter(e.target.value as 'all' | 'pending' | 'paid' | 'declined' | 'unpaid' | 'processed');
                }}
                className="cust-select"
                aria-label="Filter payments status"
              >
                <option value="all">All Payments</option>
                <option value="pending">Pending / Unpaid Only</option>
                <option value="paid">Paid / Processed</option>
                <option value="declined">Declined Only</option>
                <option value="unpaid">Unpaid / Past Due / Declined</option>
                <option value="processed">All Settled / Closed</option>
              </select>
            )}
          </div>

          <div className="cust-table-scroll erp-scroll-thin">
            {isMainTab && (
              <table className="cust-table trk-table">
                <thead>
                  <tr className="cust-col-row">
                    <th scope="col">Date</th>
                    <th scope="col">Account</th>
                    <th scope="col">Invoice #</th>
                    <th scope="col" className="cust-right">Amount</th>
                    <th scope="col">Payment status</th>
                    <th scope="col">Delivery</th>
                    <th scope="col">Notes</th>
                    <th scope="col">Uploaded by</th>
                    <th scope="col" className="cust-center trk-actions-col">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {loading
                    ? renderSkeletonRows(9)
                    : !rows.length
                      ? renderEmptyRow(9)
                      : rows.map((r, idx) => {
                        const targetInv = normTrkInv(notifHighlight?.invNo);
                        const isHighlighted = Boolean(
                          notifHighlight &&
                            tab === 'orders' &&
                            ((notifHighlight.mtId > 0 && Number(r.mgptracker_id) === notifHighlight.mtId) ||
                              (targetInv !== '' && normTrkInv(r.inv_no) === targetInv))
                        );
                        return (
                        <tr
                          key={r.mgptracker_id}
                          data-notif-row-id={`mt-${r.mgptracker_id}`}
                          className={isHighlighted ? 'cust-row--notif-highlight' : undefined}
                        >
                          <td className="trk-cell-date">{fmtDate(r.date)}</td>
                          <td>
                            <div className="cust-pharm-cell">
                              <span className={`cust-avatar cust-avatar--${idx % 7}`} aria-hidden="true">
                                {getInitials(r.account_name)}
                              </span>
                              <span className="cust-pharm-name" title={r.account_name}>
                                {r.account_name || '—'}
                              </span>
                            </div>
                          </td>
                          <td>
                            {r.inv_no ? (
                              r.erp_invoice_id > 0 ? (
                                <Link
                                  to={r.erp_invoice_url || `/erp?view=edit_invoice&invoice_id=${r.erp_invoice_id}`}
                                  className="cust-no-chip cust-mono trk-erp-link"
                                  title={`Open ${r.inv_no} in Operations Hub${r.erp_source_so_code ? ` (Source SO: ${r.erp_source_so_code})` : ''}`}
                                >
                                  <span>{r.inv_no}</span>
                                  <ExternalLink className="trk-erp-link__icon" aria-hidden="true" />
                                </Link>
                              ) : (
                                <span className="cust-no-chip cust-mono">{r.inv_no}</span>
                              )
                            ) : (
                              <span className="cust-empty-dash">—</span>
                            )}
                          </td>
                          <td className="cust-right cust-num">
                            {fmtMoney(String(r.total_amount || '0').replace(/,/g, ''))}
                          </td>
                          <td>
                            <StatusBadge status={r.payment_status} />
                          </td>
                          <td>
                            <div className="space-y-1">
                              {r.delivery_status ? (
                                <span className={`cust-status-pill cust-status-pill--${getDeliveryPillTone(r.delivery_status)}`}>
                                  {r.delivery_status}
                                </span>
                              ) : (
                                !r.tracking_number && <span className="cust-empty-dash">—</span>
                              )}
                              {r.tracking_number && (
                                <div className="cust-sub cust-mono" title={`Tracking #: ${r.tracking_number}`}>
                                  Trk: {r.tracking_number}
                                </div>
                              )}
                            </div>
                          </td>
                          <td>
                            {r.notes ? (
                              <span className="trk-notes-text" title={r.notes}>
                                {r.notes}
                              </span>
                            ) : (
                              <span className="cust-empty-dash">—</span>
                            )}
                          </td>
                          <td>
                            {r.uploaded_by_name ? (
                              <span className="trk-user-text">{r.uploaded_by_name}</span>
                            ) : (
                              <span className="cust-empty-dash">—</span>
                            )}
                          </td>
                          <td className="trk-actions-cell">
                            {(() => {
                              const showCharge =
                                canAccessCreditCards &&
                                !isPaidOrCollectedStatusValue(r.payment_status) &&
                                String(r.payment_status || '').trim().toUpperCase() !== 'CANCELLED';
                              const showEmail =
                                canManageTrackers &&
                                (orderMode === 'processed' || isPaidOrCollectedStatusValue(r.payment_status));
                              const showPrimarySlot = canAccessCreditCards || canManageTrackers;
                              const hasPdf = Boolean(r.invoice_view_url || r.invoice_download_url);
                              const showDelete =
                                canManageTrackers &&
                                (canVerifyPaid ||
                                  (!isPaidOrCollectedStatusValue(r.payment_status) &&
                                    String(r.erp_invoice_status || '').trim().toUpperCase() !== 'PAID'));
                              return (
                                <div className="trk-row-actions">
                                  {showPrimarySlot && (
                                    <div className="trk-row-actions__primary">
                                      {showCharge && (
                                        <button
                                          type="button"
                                          onClick={() =>
                                            void runVaultProtectedAction({
                                              type: 'manual_auth',
                                              customerId: Number(r.customerID || 0) || undefined,
                                              customerName: String(r.account_name || ''),
                                              invoiceNo: String(r.inv_no || ''),
                                              amount: r.balance_due ?? r.total_amount,
                                            })
                                          }
                                          className="pay-charge-btn trk-action-pill"
                                          title="Charge card / Manual Authorization for this invoice"
                                          aria-label={`Charge invoice ${r.inv_no || ''}`}
                                        >
                                          <Send aria-hidden="true" />
                                          <span>Charge</span>
                                        </button>
                                      )}
                                      {showEmail && (
                                        <button
                                          type="button"
                                          onClick={() => openPaidMailer(r)}
                                          className="trk-action-pill trk-action-pill--email"
                                          title="Send paid invoice email to customer"
                                          aria-label={`Send paid invoice email for ${r.inv_no || r.account_name || ''}`}
                                        >
                                          <Mail aria-hidden="true" />
                                          <span>Email</span>
                                        </button>
                                      )}
                                    </div>
                                  )}
                                  <div className="trk-row-actions__icons">
                                    <button
                                      type="button"
                                      onClick={() => openMtModal(r)}
                                      className="cust-icon-btn"
                                      title="Edit entry"
                                      aria-label={`Edit invoice ${r.inv_no || ''}`}
                                    >
                                      <Pencil />
                                    </button>
                                    <button
                                      type="button"
                                      onClick={() => openHistory(r.mgptracker_id, r.inv_no)}
                                      className="cust-icon-btn cust-icon-btn--teal"
                                      title="Modification history"
                                      aria-label={`View history for invoice ${r.inv_no || ''}`}
                                    >
                                      <History />
                                    </button>
                                    {hasPdf ? (
                                      <>
                                        <a
                                          href={r.invoice_view_url || r.invoice_download_url}
                                          target="_blank"
                                          rel="noreferrer"
                                          className="cust-icon-btn"
                                          title={r.erp_invoice_id > 0 ? 'View Operations Hub invoice PDF' : 'View invoice PDF'}
                                          aria-label={`View PDF for invoice ${r.inv_no || ''}`}
                                        >
                                          <Eye />
                                        </a>
                                        <a
                                          href={r.invoice_download_url || r.invoice_view_url}
                                          download
                                          className="cust-icon-btn cust-icon-btn--teal"
                                          title={r.erp_invoice_id > 0 ? 'Download Operations Hub invoice PDF' : 'Download invoice PDF'}
                                          aria-label={`Download PDF for invoice ${r.inv_no || ''}`}
                                        >
                                          <FileDown />
                                        </a>
                                      </>
                                    ) : (
                                      <>
                                        <span className="trk-action-spacer" aria-hidden="true" />
                                        <span className="trk-action-spacer" aria-hidden="true" />
                                      </>
                                    )}
                                    {canManageTrackers &&
                                      (showDelete ? (
                                        <button
                                          type="button"
                                          disabled={deletingKey === `main-${r.mgptracker_id}`}
                                          onClick={() => deleteMainTracker(r.mgptracker_id, r.inv_no)}
                                          className="cust-icon-btn cust-icon-btn--danger"
                                          title="Delete entry"
                                          aria-label={`Delete invoice ${r.inv_no || ''}`}
                                        >
                                          <Trash2 />
                                        </button>
                                      ) : (
                                        <span className="trk-action-spacer" aria-hidden="true" />
                                      ))}
                                  </div>
                                </div>
                              );
                            })()}
                          </td>
                        </tr>
                        );
                      })}
                </tbody>
              </table>
            )}

            {tab === 'process' && (
              <table className="cust-table trk-table trk-table--process">
                <thead>
                  <tr className="cust-col-row">
                    <th scope="col">Date</th>
                    <th scope="col">Pharmacy</th>
                    <th scope="col">Invoice #</th>
                    <th scope="col">CC digits</th>
                    <th scope="col">Trans #</th>
                    <th scope="col">Authorized by</th>
                    <th scope="col" className="cust-right">Amount</th>
                    <th scope="col">Status</th>
                    <th scope="col">Notes</th>
                    {canManagePayments && <th scope="col" className="cust-center">Actions</th>}
                  </tr>
                </thead>
                <tbody>
                  {loading
                    ? renderSkeletonRows(canManagePayments ? 10 : 9)
                    : !rows.length
                      ? renderEmptyRow(canManagePayments ? 10 : 9)
                      : rows.map((r, idx) => {
                        const targetInv = normTrkInv(notifHighlight?.invNo);
                        const isHighlighted = Boolean(
                          notifHighlight &&
                            tab === 'process' &&
                            ((notifHighlight.ptId > 0 && Number(r.proc_trackerid) === notifHighlight.ptId) ||
                              (targetInv !== '' && normTrkInv(r.inv_number) === targetInv))
                        );
                        return (
                        <tr
                          key={r.proc_trackerid}
                          data-notif-row-id={`pt-${r.proc_trackerid}`}
                          className={isHighlighted ? 'cust-row--notif-highlight' : undefined}
                        >
                          <td className="trk-cell-date">{fmtDate(r.date)}</td>
                          <td>
                            <div className="cust-pharm-cell">
                              <span className={`cust-avatar cust-avatar--${idx % 7}`} aria-hidden="true">
                                {getInitials(r.pharmacy_name)}
                              </span>
                              <div className="min-w-0">
                                <span className="cust-pharm-name" title={r.pharmacy_name}>
                                  {r.pharmacy_name || '—'}
                                </span>
                                {r.email && (
                                  <span className="cust-sub cust-email">{r.email}</span>
                                )}
                              </div>
                            </div>
                          </td>
                          <td>
                            {r.inv_number ? (
                              <span className="cust-no-chip cust-mono">{r.inv_number}</span>
                            ) : (
                              <span className="cust-empty-dash">—</span>
                            )}
                          </td>
                          <td>
                            {r.ccdigit ? (
                              <span className="trk-card-chip" title={`Card ending ${r.ccdigit}`}>
                                <CreditCard />
                                <span>
                                  {/^\d{4}$/.test(String(r.ccdigit).trim())
                                    ? `•••• ${String(r.ccdigit).trim()}`
                                    : r.ccdigit}
                                </span>
                              </span>
                            ) : (
                              <span className="cust-empty-dash">—</span>
                            )}
                          </td>
                          <td>
                            {r.trans_number ? (
                              <span className="cust-no-chip cust-mono">{r.trans_number}</span>
                            ) : (
                              <span className="cust-empty-dash">—</span>
                            )}
                          </td>
                          <td>
                            {r.authorization_form ? (
                              <span className="trk-user-text">{r.authorization_form}</span>
                            ) : (
                              <span className="cust-empty-dash">—</span>
                            )}
                          </td>
                          <td className="cust-right cust-num">{fmtMoney(r.processed_amount)}</td>
                          <td>
                            <StatusBadge status={r.status} />
                            {r.payment_method && (
                              <div className="cust-sub">{r.payment_method}</div>
                            )}
                            {r.revert_reason && (
                              <div className="cust-sub text-rose-600 dark:text-rose-400" title={r.revert_reason}>
                                Reverted: {r.revert_reason}
                              </div>
                            )}
                          </td>
                          <td>
                            {r.notes ? (
                              <span className="trk-notes-text" title={r.notes}>
                                {r.notes}
                              </span>
                            ) : (
                              <span className="cust-empty-dash">—</span>
                            )}
                          </td>
                          {canManagePayments && (
                            <td className="cust-center">
                              {(canVerifyPaid || !isPaidOrCollectedStatusValue(r.status)) ? (
                                <div className="cust-row-actions">
                                  {canAccessCreditCards &&
                                    !isPaidOrCollectedStatusValue(r.status) &&
                                    String(r.status || '').trim().toUpperCase() !== 'CANCELLED' && (
                                      <button
                                        type="button"
                                        onClick={() =>
                                          void runVaultProtectedAction({
                                            type: 'manual_auth',
                                            customerId: Number(r.customer_id || 0) || undefined,
                                            customerName: String(r.pharmacy_name || ''),
                                            payId: Number(r.pay_id || 0) || undefined,
                                            invoiceNo: String(r.inv_number || ''),
                                            amount: r.processed_amount,
                                          })
                                        }
                                        className="pay-charge-btn"
                                        title="Manual Authorization & Charge Card"
                                        aria-label={`Charge payment for ${r.pharmacy_name || ''}`}
                                      >
                                        <Send aria-hidden="true" />
                                        <span>Charge</span>
                                      </button>
                                    )}
                                  <button
                                    type="button"
                                    onClick={() => openPtModal(r)}
                                    className="cust-icon-btn cust-icon-btn--warning"
                                    title="Edit Payment"
                                    aria-label={`Edit Payment for ${r.pharmacy_name || ''}`}
                                  >
                                    <Pencil />
                                  </button>
                                  <button
                                    type="button"
                                    disabled={deletingKey === `proc-${r.proc_trackerid}`}
                                    onClick={() => deleteProcessTracker(r.proc_trackerid)}
                                    className="cust-icon-btn cust-icon-btn--danger"
                                    title="Delete process record"
                                    aria-label={`Delete process record for ${r.pharmacy_name || ''}`}
                                  >
                                    <Trash2 />
                                  </button>
                                </div>
                              ) : (
                                <span className="cust-sub" title="Verified Paid records are managed by Accounting & Admin">Locked</span>
                              )}
                            </td>
                          )}
                        </tr>
                        );
                      })}
                </tbody>
              </table>
            )}

            {isSalesOrdersView && (
              <table className="cust-table trk-table">
                <thead>
                  <tr className="cust-col-row">
                    <th scope="col">Sales date</th>
                    <th scope="col">Order no</th>
                    <th scope="col">Account</th>
                    <th scope="col" className="cust-right">Amount</th>
                    <th scope="col">Payment</th>
                    <th scope="col">Delivery</th>
                    <th scope="col" className="cust-center">PDF</th>
                  </tr>
                </thead>
                <tbody>
                  {loading
                    ? renderSkeletonRows(7)
                    : !rows.length
                      ? renderEmptyRow(7)
                      : rows.map((r, idx) => (
                        <tr key={r.sales_order}>
                          <td className="trk-cell-date">{fmtDate(r.sales_date)}</td>
                          <td>
                            {r.order_no ? (
                              <span className="cust-no-chip cust-mono">{r.order_no}</span>
                            ) : (
                              <span className="cust-empty-dash">—</span>
                            )}
                          </td>
                          <td>
                            <div className="cust-pharm-cell">
                              <span className={`cust-avatar cust-avatar--${idx % 7}`} aria-hidden="true">
                                {getInitials(r.account_name)}
                              </span>
                              <span className="cust-pharm-name" title={r.account_name}>
                                {r.account_name || '—'}
                              </span>
                            </div>
                          </td>
                          <td className="cust-right cust-num">{fmtMoney(r.total_amount)}</td>
                          <td>
                            <StatusBadge status={r.payment_status} />
                          </td>
                          <td>
                            <StatusBadge status={r.delivery_status} />
                          </td>
                          <td className="cust-center">
                            {r.view_url || r.download_url ? (
                              <div className="cust-row-actions">
                                <a
                                  href={r.view_url || r.download_url}
                                  target="_blank"
                                  rel="noreferrer"
                                  className="cust-icon-btn"
                                  title="View sales order PDF"
                                  aria-label={`View PDF for order ${r.order_no || ''}`}
                                >
                                  <Eye />
                                </a>
                                <a
                                  href={r.download_url || r.view_url}
                                  download
                                  className="cust-icon-btn cust-icon-btn--teal"
                                  title="Download sales order PDF"
                                  aria-label={`Download PDF for order ${r.order_no || ''}`}
                                >
                                  <FileDown />
                                </a>
                              </div>
                            ) : (
                              <span className="cust-empty-dash">—</span>
                            )}
                          </td>
                        </tr>
                      ))}
                </tbody>
              </table>
            )}

            {tab === 'transactions' && (
              <table className="cust-table trk-table">
                <thead>
                  <tr className="cust-col-row">
                    <th scope="col">Date</th>
                    <th scope="col">Trans #</th>
                    <th scope="col">Invoice</th>
                    <th scope="col">Pharmacy</th>
                    <th scope="col">Card / Last 4</th>
                    <th scope="col" className="cust-right">Amount</th>
                    <th scope="col">Status</th>
                  </tr>
                </thead>
                <tbody>
                  {loading
                    ? renderSkeletonRows(7)
                    : !rows.length
                      ? renderEmptyRow(7)
                      : rows.map((r, idx) => {
                        const displayPharmacy = r.pharmacy_name || r.customer_name || '—';
                        const cardSummary = [
                          r.card_used || '',
                          r.trans_cc ? `•••• ${r.trans_cc}` : '',
                        ]
                          .filter(Boolean)
                          .join(' ');
                        return (
                          <tr key={r.trans_id}>
                            <td className="trk-cell-date">{fmtDate(r.trans_date)}</td>
                            <td>
                              {r.trans_no ? (
                                <span className="cust-no-chip cust-mono">{r.trans_no}</span>
                              ) : (
                                <span className="cust-empty-dash">—</span>
                              )}
                            </td>
                            <td>
                              {r.trans_invoice ? (
                                <span className="cust-no-chip cust-mono">{r.trans_invoice}</span>
                              ) : (
                                <span className="cust-empty-dash">—</span>
                              )}
                            </td>
                            <td>
                              <div className="cust-pharm-cell">
                                <span className={`cust-avatar cust-avatar--${idx % 7}`} aria-hidden="true">
                                  {getInitials(displayPharmacy)}
                                </span>
                                <div className="min-w-0">
                                  <span className="cust-pharm-name" title={displayPharmacy}>
                                    {displayPharmacy}
                                  </span>
                                  {r.pharmacy_name && r.customer_name && r.pharmacy_name !== r.customer_name && (
                                    <span className="cust-sub">{r.customer_name}</span>
                                  )}
                                </div>
                              </div>
                            </td>
                            <td>
                              {cardSummary ? (
                                <span className="trk-card-chip">
                                  <CreditCard />
                                  <span>{cardSummary}</span>
                                </span>
                              ) : (
                                <span className="cust-empty-dash">—</span>
                              )}
                            </td>
                            <td className="cust-right cust-num">{fmtMoney(r.trans_sales)}</td>
                            <td>
                              <StatusBadge status={r.trans_status} />
                            </td>
                          </tr>
                        );
                      })}
                </tbody>
              </table>
            )}
          </div>

          <Pagination page={page} limit={limit} total={total} onPageChange={setPage} />
        </section>
        )}

        {/* Main Tracker Edit Modal */}
        <Modal
          open={mtModal.open}
          onClose={() => !mtBusy && setMtModal({ open: false, row: null })}
          title="Edit Main Tracker Entry"
          subtitle="Update invoice amount, payment status, or delivery progress"
          icon={<Pencil />}
          tone="amber"
          size="lg"
          footer={
            <>
              <button
                type="button"
                disabled={mtBusy}
                onClick={() => setMtModal({ open: false, row: null })}
                className="cust-btn cust-btn--secondary"
              >
                Cancel
              </button>
              <button
                type="submit"
                form="mt-entry-form"
                disabled={mtBusy}
                className="cust-btn cust-btn--primary"
              >
                <Check />
                <span>{mtBusy ? 'Saving...' : 'Save'}</span>
              </button>
            </>
          }
        >
          <form id="mt-entry-form" onSubmit={saveMainTracker}>
            {mtModal.row?.erp_invoice_id > 0 && (
              <div className="cust-info-banner mb-3">
                <Receipt className="w-4 h-4 shrink-0" />
                <div className="flex flex-wrap items-center justify-between gap-2 w-full text-sm">
                  <span>
                    Linked to Operations Hub Invoice <strong>{mtModal.row.erp_invoice_no || mtModal.row.inv_no}</strong>
                    {mtModal.row.erp_invoice_status ? ` (${mtModal.row.erp_invoice_status})` : ''}. Updating Payment Status here syncs back to Operations Hub.
                  </span>
                  <Link
                    to={mtModal.row.erp_invoice_url || `/erp?view=edit_invoice&invoice_id=${mtModal.row.erp_invoice_id}`}
                    onClick={() => setMtModal({ open: false, row: null })}
                    className="cust-btn cust-btn--secondary cust-btn--sm"
                  >
                    <ExternalLink />
                    <span>Open in Operations Hub</span>
                  </Link>
                </div>
              </div>
            )}
            {mtRowIsPaid && !canVerifyPaid && (
              <div className="cust-warning-banner mb-3">
                <AlertTriangle className="w-4 h-4 shrink-0 mt-0.5" />
                <span>
                  This invoice is marked <strong>Paid</strong>. Payment status, invoice #, and amount can only be changed by Accounting or Admin — you may still update delivery status and notes.
                </span>
              </div>
            )}
            <p className="cust-modal-section-label">Invoice &amp; customer details</p>
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
              <div>
                <label className="cust-label" htmlFor="mt-date">
                  <Calendar className="trk-label-icon" />
                  <span>Date <span className="cust-req">*</span></span>
                </label>
                <input
                  id="mt-date"
                  type="date"
                  required
                  value={mtDate}
                  onChange={(e) => setMtDate(e.target.value)}
                  className="cust-input"
                />
              </div>
              <div>
                <label className="cust-label" htmlFor="mt-inv">
                  <Receipt className="trk-label-icon" />
                  <span>Invoice # <span className="cust-req">*</span></span>
                </label>
                <input
                  id="mt-inv"
                  type="text"
                  required
                  disabled={!canVerifyPaid && mtRowIsPaid}
                  placeholder="Enter invoice number"
                  value={mtInv}
                  onChange={(e) => setMtInv(e.target.value)}
                  className="cust-input"
                />
              </div>
              <div className="sm:col-span-2">
                <label className="cust-label" htmlFor="mt-account">
                  <Building2 className="trk-label-icon" />
                  <span>Account / Pharmacy <span className="cust-req">*</span></span>
                </label>
                <input
                  id="mt-account"
                  type="text"
                  required
                  list="mtCustList"
                  placeholder="Search or enter pharmacy name"
                  value={mtAccount}
                  onChange={(e) => setMtAccount(e.target.value)}
                  className="cust-input"
                />
                <datalist id="mtCustList">
                  {customers.map((c) => (
                    <option key={c.customer_id} value={c.customer_name} />
                  ))}
                </datalist>
              </div>
            </div>

            <div className="cust-modal-panel">
              <p className="cust-modal-section-label">Payment, delivery &amp; notes</p>
              <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                <div>
                  <label className="cust-label" htmlFor="mt-amt">
                    <DollarSign className="trk-label-icon" />
                    <span>Amount</span>
                  </label>
                  <div className="cust-input-group">
                    <span className="cust-input-group__text" aria-hidden="true">$</span>
                    <input
                      id="mt-amt"
                      type="number"
                      min="0"
                      step="0.01"
                      disabled={!canVerifyPaid && mtRowIsPaid}
                      value={mtAmt}
                      onChange={(e) => setMtAmt(e.target.value)}
                      className="cust-input"
                    />
                  </div>
                </div>
                <div>
                  <label className="cust-label" htmlFor="mt-pay-stat">
                    <CreditCard className="trk-label-icon" />
                    <span>Payment status</span>
                  </label>
                  <select
                    id="mt-pay-stat"
                    disabled={!canManagePaymentStatus}
                    value={mtPayStat}
                    onChange={(e) => setMtPayStat(e.target.value)}
                    className="cust-select trk-select-full"
                  >
                    {mtPayStat.trim() === '' && <option value="">-- Not Set --</option>}
                    {withLegacySelectOption(mtPayStat, MAIN_TRACKER_PAYMENT_STATUS_OPTIONS).map((opt) => (
                      <option key={opt} value={opt}>
                        {opt}
                      </option>
                    ))}
                  </select>
                  {!canManagePaymentStatus && (
                    <div className="cust-sub mt-1">Only Accounting &amp; Admin can set or change Payment status.</div>
                  )}
                </div>
                <div>
                  <label className="cust-label" htmlFor="mt-del-stat">
                    <Truck className="trk-label-icon" />
                    <span>Delivery status</span>
                  </label>
                  <select
                    id="mt-del-stat"
                    value={mtDelStat}
                    onChange={(e) => setMtDelStat(e.target.value)}
                    className="cust-select trk-select-full"
                  >
                    <option value="">-- Select Delivery Status --</option>
                    {withLegacySelectOption(mtDelStat, DELIVERY_STATUS_OPTIONS).map((opt) => (
                      <option key={opt} value={opt}>
                        {opt}
                      </option>
                    ))}
                  </select>
                </div>
                <div>
                  <label className="cust-label" htmlFor="mt-tracking">
                    <PackageCheck className="trk-label-icon" />
                    <span>Tracking #</span>
                  </label>
                  <input
                    id="mt-tracking"
                    type="text"
                    placeholder="Carrier / FedEx / UPS tracking #"
                    value={mtTracking}
                    onChange={(e) => setMtTracking(e.target.value)}
                    className="cust-input cust-mono"
                  />
                </div>
                <div className="sm:col-span-2">
                  <label className="cust-label" htmlFor="mt-notes">
                    <FileText className="trk-label-icon" />
                    <span>Notes</span>
                  </label>
                  <textarea
                    id="mt-notes"
                    rows={3}
                    placeholder="Add follow-up or delivery notes..."
                    value={mtNotes}
                    onChange={(e) => setMtNotes(e.target.value)}
                    className="cust-input"
                  />
                </div>
              </div>
            </div>
          </form>
        </Modal>

        {/* Main Tracker History Modal */}
        <Modal
          open={histModal.open}
          onClose={() => setHistModal({ open: false, inv: '', logs: [] })}
          title={`Audit History — ${histModal.inv}`}
          subtitle="Modification logs and field history for this tracker entry"
          icon={<History />}
          tone="teal"
          size="lg"
          footer={
            <button
              type="button"
              onClick={() => setHistModal({ open: false, inv: '', logs: [] })}
              className="cust-btn cust-btn--secondary"
            >
              Close
            </button>
          }
        >
          <p className="cust-modal-section-label">Modification logs</p>
          {!histModal.logs.length ? (
            <div className="cust-empty-box">No field history found.</div>
          ) : (
            <div className="cust-table-scroll trk-history-scroll erp-scroll-thin">
              <table className="cust-table">
                <thead>
                  <tr className="cust-col-row">
                    <th scope="col" style={{ width: '190px' }}>Date</th>
                    <th scope="col">Log details</th>
                  </tr>
                </thead>
                <tbody>
                  {histModal.logs.map((l, idx) => (
                    <tr key={idx}>
                      <td className="trk-cell-date">{l.formatted_date || l.date}</td>
                      <td>{l.description}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </Modal>

        {/* New / Edit Payment Process Modal */}
        {canManagePayments && (
        <>
        <Modal
          open={ptModal.open}
          onClose={() => {
            if (!mtBusy) {
              setPtModal({ open: false, row: null });
              setPtInvPreviewOpen(false);
            }
          }}
          title={ptModal.row ? 'Edit Payment Process' : 'New Payment Process'}
          subtitle="Enter card authorization, pharmacy, and invoice processing details"
          icon={<CreditCard />}
          tone={ptModal.row ? 'amber' : 'pink'}
          size={showPtEmailPanel ? '3xl' : '2xl'}
          footer={
            <div className="w-full flex flex-wrap items-center justify-between gap-2">
              <div className="flex items-center gap-2">
                {ptInv.trim() !== '' && ptPreviewUrl !== '' && (
                  <button
                    type="button"
                    disabled={mtBusy}
                    onClick={() => setPtInvPreviewOpen(true)}
                    className="cust-btn cust-btn--secondary"
                    title={`Preview invoice ${ptInv}`}
                  >
                    <Eye />
                    <span>Preview Invoice</span>
                  </button>
                )}
              </div>
              <div className="flex items-center gap-2">
                <button
                  type="button"
                  disabled={mtBusy}
                  onClick={() => {
                    setPtModal({ open: false, row: null });
                    setPtInvPreviewOpen(false);
                  }}
                  className="cust-btn cust-btn--secondary"
                >
                  Cancel
                </button>
                <button
                  type="submit"
                  form="pt-entry-form"
                  disabled={mtBusy}
                  className="cust-btn cust-btn--primary"
                >
                  <Check />
                  <span>{mtBusy ? 'Saving...' : showPtEmailPanel && ptSendEmail ? 'Save & Send Email' : 'Save'}</span>
                </button>
              </div>
            </div>
          }
        >
          <form
            id="pt-entry-form"
            onSubmit={saveProcessTracker}
            className={`grid grid-cols-1 gap-4 items-stretch ${showPtEmailPanel ? 'lg:grid-cols-12' : 'md:grid-cols-12'}`}
          >
            <div className={`cust-modal-panel !mt-0 flex flex-col ${showPtEmailPanel ? 'lg:col-span-4' : 'md:col-span-6'}`}>
              <div className="flex items-center justify-between gap-2 mb-3">
                <div className="cust-modal-section-label !mb-0">Card &amp; invoice details</div>
                {renderSectionBadge(isPtSectionOneComplete)}
              </div>
              <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                  <label className="cust-label" htmlFor="pt-date">
                    <Calendar className="trk-label-icon" />
                    <span>Date <span className="cust-req">*</span></span>
                  </label>
                  <input
                    id="pt-date"
                    type="date"
                    required
                    value={ptDate}
                    onChange={(e) => setPtDate(e.target.value)}
                    className="cust-input"
                  />
                </div>
                <div>
                  <label className="cust-label" htmlFor="pt-cc">
                    <CreditCard className="trk-label-icon" />
                    <span>CC last 4 digits</span>
                  </label>
                  <input
                    id="pt-cc"
                    type="text"
                    placeholder="e.g. 1234"
                    value={ptCc}
                    onChange={(e) => {
                      setPtCc(e.target.value);
                      setPtPayId(0);
                    }}
                    className="cust-input cust-mono"
                  />
                </div>
                <div className="sm:col-span-2">
                  <label className="cust-label" htmlFor="pt-pharmacy">
                    <Building2 className="trk-label-icon" />
                    <span>Pharmacy name <span className="cust-req">*</span></span>
                  </label>
                  <input
                    id="pt-pharmacy"
                    type="text"
                    required
                    placeholder="Search pharmacy name"
                    list="ptCustList"
                    value={ptPharmacy}
                    onChange={(e) => {
                      setPtPharmacy(e.target.value);
                      setPtPayId(0);
                      setPtErpInvId(null);
                    }}
                    className="cust-input"
                  />
                  <datalist id="ptCustList">
                    {customers.map((c) => (
                      <option key={c.customer_id} value={c.customer_name} />
                    ))}
                  </datalist>
                </div>

                {/* Registered AVAILABLE Credit Cards Picker */}
                {ptPharmacy.trim() !== '' && (ptCardsLoading || ptAvailableCards.length > 0 || ptUnavailableCardsCount > 0) && (
                  <div className="sm:col-span-2">
                    <div className="flex items-center justify-between gap-2 mb-1">
                      <label className="cust-label !mb-0" htmlFor="pt-saved-card">
                        <CreditCard className="trk-label-icon" />
                        <span>Registered Credit Cards (AVAILABLE only)</span>
                      </label>
                      {!ptCardsLoading && ptAvailableCards.length > 0 && (
                        <span className="trk-picker-meta">
                          {ptAvailableCards.length} available
                        </span>
                      )}
                    </div>
                    {ptCardsLoading ? (
                      <div className="trk-picker-hint">Checking registered AVAILABLE credit cards...</div>
                    ) : ptAvailableCards.length > 0 ? (
                      <select
                        id="pt-saved-card"
                        value={ptPayId || ''}
                        onChange={(e) => {
                          const selectedId = Number(e.target.value || 0);
                          setPtPayId(selectedId);
                          const card = ptAvailableCards.find((c) => c.pay_id === selectedId);
                          if (card) {
                            setPtCc(card.last4 || '');
                            setPtMethod('CREDIT CARD');
                            if (!ptAuthBy.trim() && card.card_name && card.card_name !== 'Unnamed Card') {
                              setPtAuthBy(card.card_name);
                            }
                          }
                        }}
                        className="cust-select trk-select-full"
                      >
                        <option value="">-- Select AVAILABLE credit card --</option>
                        {ptAvailableCards.map((c) => (
                          <option key={c.pay_id} value={c.pay_id}>
                            {c.card_brand ? `${c.card_brand} ` : ''}•••• {c.last4 || 'XXXX'} — {c.card_name}
                            {c.expiration ? ` (Exp ${c.expiration})` : ''} · AVAILABLE
                          </option>
                        ))}
                      </select>
                    ) : (
                      <div className="trk-picker-hint">
                        {ptUnavailableCardsCount} card(s) on file are not AVAILABLE and were hidden. Enter last 4 digits manually if needed.
                      </div>
                    )}
                  </div>
                )}

                {/* Existing Invoices Picker (ALL registered invoices for pharmacy) */}
                {ptPharmacy.trim() !== '' && (ptInvoicesLoading || ptInvoices.length > 0) && (
                  <div className="sm:col-span-2">
                    <div className="flex items-center justify-between gap-2 mb-1">
                      <label className="cust-label !mb-0" htmlFor="pt-existing-inv">
                        <Receipt className="trk-label-icon" />
                        <span>Existing Pharmacy Invoices</span>
                      </label>
                      {!ptInvoicesLoading && ptInvoices.length > 0 && (
                        <span className="trk-picker-meta">
                          {ptInvoices.length} invoice{ptInvoices.length === 1 ? '' : 's'} found
                        </span>
                      )}
                    </div>
                    {ptInvoicesLoading ? (
                      <div className="trk-picker-hint">Fetching existing invoices...</div>
                    ) : (
                      <select
                        id="pt-existing-inv"
                        value={ptInv}
                        onChange={(e) => {
                          const val = e.target.value;
                          if (!val) return;
                          const found = ptInvoices.find((inv) => inv.inv_no === val);
                          if (found) {
                            setPtInv(found.inv_no);
                            setPtErpInvId(found.erp_invoice_id ?? null);
                            const amtToUse = !found.is_paid && Number(found.balance_due) > 0
                              ? found.balance_due
                              : found.total_amount;
                            setPtAmt(amtToUse);
                            if (found.contains_paid || hasPaidWord(found.payment_status)) {
                              setPtSendEmail(true);
                            }
                          }
                        }}
                        className="cust-select trk-select-full"
                      >
                        <option value="">-- Select existing invoice or type below --</option>
                        {ptInvoices.some((i) => !i.is_paid) && (
                          <optgroup label="Open / Unpaid Invoices">
                            {ptInvoices
                              .filter((i) => !i.is_paid)
                              .map((inv) => (
                                <option key={`open-${inv.source}-${inv.inv_no}`} value={inv.inv_no}>
                                  {inv.inv_no} — Balance ${inv.formatted_balance} ({inv.payment_status})
                                  {inv.date ? ` · ${inv.date}` : ''}
                                </option>
                              ))}
                          </optgroup>
                        )}
                        {ptInvoices.some((i) => i.is_paid) && (
                          <optgroup label="Paid / Closed Invoices">
                            {ptInvoices
                              .filter((i) => i.is_paid)
                              .map((inv) => (
                                <option key={`closed-${inv.source}-${inv.inv_no}`} value={inv.inv_no}>
                                  {inv.inv_no} — ${inv.formatted_amount} ({inv.payment_status})
                                  {inv.date ? ` · ${inv.date}` : ''}
                                </option>
                              ))}
                          </optgroup>
                        )}
                      </select>
                    )}
                  </div>
                )}

                <div>
                  <label className="cust-label" htmlFor="pt-inv">
                    <Receipt className="trk-label-icon" />
                    <span>Invoice number <span className="cust-req">*</span></span>
                  </label>
                  <input
                    id="pt-inv"
                    type="text"
                    required
                    placeholder="Enter invoice number"
                    value={ptInv}
                    onChange={(e) => {
                      setPtInv(e.target.value);
                      setPtErpInvId(null);
                    }}
                    className="cust-input cust-mono"
                  />
                </div>
                <div>
                  <label className="cust-label" htmlFor="pt-amt">
                    <DollarSign className="trk-label-icon" />
                    <span>Processed amount</span>
                  </label>
                  <div className="cust-input-group">
                    <span className="cust-input-group__text" aria-hidden="true">$</span>
                    <input
                      id="pt-amt"
                      type="number"
                      min="0"
                      step="0.01"
                      placeholder="0.00"
                      value={ptAmt}
                      onChange={(e) => setPtAmt(e.target.value)}
                      className="cust-input"
                    />
                  </div>
                </div>
                <div className="sm:col-span-2">
                  <label className="cust-label" htmlFor="pt-auth">
                    <UserCheck className="trk-label-icon" />
                    <span>Authorized by</span>
                  </label>
                  <input
                    id="pt-auth"
                    type="text"
                    placeholder="Authorizing person or form"
                    value={ptAuthBy}
                    onChange={(e) => setPtAuthBy(e.target.value)}
                    className="cust-input"
                  />
                </div>
              </div>
            </div>

            <div className={`cust-modal-panel !mt-0 flex flex-col ${showPtEmailPanel ? 'lg:col-span-4' : 'md:col-span-6'}`}>
              <div className="flex items-center justify-between gap-2 mb-3">
                <div className="cust-modal-section-label !mb-0">Transaction status &amp; notes</div>
                {renderSectionBadge(isPtSectionTwoComplete)}
              </div>
              <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                  <label className="cust-label" htmlFor="pt-trans">
                    <Hash className="trk-label-icon" />
                    <span>Transaction number</span>
                  </label>
                  <input
                    id="pt-trans"
                    type="text"
                    placeholder="Enter transaction #"
                    value={ptTransNo}
                    onChange={(e) => setPtTransNo(e.target.value)}
                    className="cust-input"
                  />
                </div>
                <div>
                  <label className="cust-label" htmlFor="pt-status">
                    <Flag className="trk-label-icon" />
                    <span>Status</span>
                  </label>
                  <select
                    id="pt-status"
                    disabled={!canVerifyPaid && ptOldWasCollected}
                    value={ptStatus}
                    onChange={(e) => {
                      const nextStatus = e.target.value;
                      setPtStatus(nextStatus);
                      if (hasPaidWord(nextStatus) && !ptModal.row) {
                        setPtSendEmail(true);
                      }
                    }}
                    className="cust-select trk-select-full"
                  >
                    {withLegacySelectOption(
                      ptStatus,
                      PROCESS_TRACKER_STATUS_OPTIONS.filter(
                        (opt) => canVerifyPaid || !['PAID', 'WEBSITE PAID', 'PAYLINK PAID'].includes(opt)
                      )
                    ).map((opt) => (
                      <option key={opt} value={opt}>
                        {opt}
                      </option>
                    ))}
                  </select>
                  {!canVerifyPaid && (
                    <div className="cust-sub mt-1">Only Accounting &amp; Admin can verify Paid payments.</div>
                  )}
                </div>
                <div>
                  <label className="cust-label" htmlFor="pt-method">
                    <CreditCard className="trk-label-icon" />
                    <span>Payment Method</span>
                  </label>
                  <select
                    id="pt-method"
                    value={ptMethod}
                    onChange={(e) => setPtMethod(e.target.value)}
                    className="cust-select trk-select-full"
                  >
                    <option value="">-- Optional / Auto --</option>
                    <option value="CREDIT CARD">CREDIT CARD</option>
                    <option value="ACH">ACH</option>
                    <option value="CHEQUE">CHEQUE</option>
                    <option value="ACH CHEQUE">ACH CHEQUE</option>
                    <option value="COD">COD</option>
                    <option value="WEBSITE">WEBSITE</option>
                    <option value="PAYLINK">PAYLINK</option>
                  </select>
                </div>
                {ptRequiresRevertReason && (
                  <div className="sm:col-span-2 space-y-2">
                    <div className="cust-warning-banner">
                      <AlertTriangle className="w-4 h-4 shrink-0 mt-0.5" />
                      <span>
                        Reverting a Paid entry to <strong>{ptStatus}</strong> will mark the linked Transaction as{' '}
                        <strong>{String(ptStatus).toUpperCase().includes('DECLINE') ? 'DECLINED' : 'VOID'}</strong> (preserving history for backtracking), reopen the Invoice as <strong>Unpaid</strong>, and notify the team.
                      </span>
                    </div>
                    <label className="cust-label" htmlFor="pt-revert-reason">
                      <span>Reversal Reason <span className="cust-req">*</span></span>
                    </label>
                    <input
                      id="pt-revert-reason"
                      type="text"
                      required
                      placeholder="Why are you reverting this payment back to Unpaid? (e.g. Bounced check, wrong invoice, encoding error)"
                      value={ptRevertReason}
                      onChange={(e) => setPtRevertReason(e.target.value)}
                      className="cust-input"
                    />
                  </div>
                )}
                <div className={ptRequiresRevertReason ? 'sm:col-span-2' : ''}>
                  <label className="cust-label" htmlFor="pt-email">
                    <Mail className="trk-label-icon" />
                    <span>Receipt email</span>
                  </label>
                  <input
                    id="pt-email"
                    type="email"
                    placeholder="billing@pharmacy.com"
                    value={ptEmail}
                    onChange={(e) => setPtEmail(e.target.value)}
                    className="cust-input"
                  />
                </div>
              </div>
              <div className="mt-3 flex flex-col flex-1">
                <label className="cust-label" htmlFor="pt-notes">
                  <FileText className="trk-label-icon" />
                  <span>Notes</span>
                </label>
                <textarea
                  id="pt-notes"
                  rows={3}
                  placeholder="Add authorization or follow-up notes..."
                  value={ptNotes}
                  onChange={(e) => setPtNotes(e.target.value)}
                  className="cust-input flex-1 min-h-[96px]"
                />
              </div>
            </div>

            {showPtEmailPanel && (
              <div className="cust-modal-panel !mt-0 lg:col-span-4 flex flex-col space-y-3">
                <div className="flex items-center justify-between gap-2">
                  <div className="cust-modal-section-label !mb-0">Send to Customer (Email)</div>
                  {renderSectionBadge(isPtSectionThreeComplete)}
                </div>

                {ptInvoiceHasPaid && !ptStatusHasPaid && (
                  <div className="cust-info-banner text-xs">
                    <CheckCircle2 className="w-4 h-4 shrink-0" />
                    <span>
                      Selected invoice <strong>{ptInv}</strong> is marked <strong>{selectedPtInvoice?.payment_status}</strong> — email confirmation enabled.
                    </span>
                  </div>
                )}

                <label className="inline-flex items-center gap-2 text-xs font-semibold cursor-pointer text-slate-700 dark:text-slate-200">
                  <input
                    type="checkbox"
                    checked={ptSendEmail}
                    onChange={(e) => setPtSendEmail(e.target.checked)}
                    className="h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
                  />
                  <span>Send email automatically on Save</span>
                </label>

                {ptSendEmail && (
                  <div className="space-y-2.5 flex flex-col flex-1">
                    <div className="rounded-xl border border-indigo-200/80 dark:border-indigo-800/50 bg-indigo-50/60 dark:bg-indigo-950/30 px-3 py-2 text-[11px] text-indigo-700 dark:text-indigo-200 flex items-start gap-2">
                      <Mail className="w-3.5 h-3.5 shrink-0 mt-0.5" />
                      <span>
                        Auto-attaches <strong>Payment Receipt PDF</strong> + <strong>Invoice PDF</strong> to the customer&apos;s email.
                      </span>
                    </div>

                    <div>
                      <label className="cust-label" htmlFor="pt-send-to">
                        <Mail className="trk-label-icon" />
                        <span>Customer Email <span className="cust-req">*</span></span>
                      </label>
                      <input
                        id="pt-send-to"
                        type="email"
                        required={ptSendEmail}
                        value={ptEmail}
                        onChange={(e) => setPtEmail(e.target.value)}
                        placeholder="billing@pharmacy.com"
                        className="cust-input"
                      />
                    </div>

                    <div>
                      <label className="cust-label" htmlFor="pt-send-cc">
                        <Mail className="trk-label-icon" />
                        <span>CC Emails (optional)</span>
                      </label>
                      <input
                        id="pt-send-cc"
                        type="text"
                        value={ptEmailCc}
                        onChange={(e) => setPtEmailCc(e.target.value)}
                        placeholder="Comma-separated CC emails"
                        className="cust-input"
                      />
                    </div>

                    <div>
                      <label className="cust-label" htmlFor="pt-send-subject">
                        <FileText className="trk-label-icon" />
                        <span>Subject (optional)</span>
                      </label>
                      <input
                        id="pt-send-subject"
                        type="text"
                        value={ptEmailSubject}
                        onChange={(e) => setPtEmailSubject(e.target.value)}
                        placeholder={`Payment Receipt & Invoice${ptInv ? ` #${ptInv}` : ''} — ${companyDisplay}`}
                        className="cust-input"
                      />
                    </div>

                    <div className="flex flex-col flex-1">
                      <label className="cust-label" htmlFor="pt-send-message">
                        <PenLine className="trk-label-icon" />
                        <span>Message (optional)</span>
                      </label>
                      <textarea
                        id="pt-send-message"
                        rows={3}
                        value={ptEmailMessage}
                        onChange={(e) => setPtEmailMessage(e.target.value)}
                        placeholder="Leave blank for standard paid invoice & receipt message..."
                        className="cust-input flex-1 min-h-[78px]"
                      />
                    </div>
                  </div>
                )}
              </div>
            )}
          </form>
        </Modal>

        {/* Invoice Preview Modal (opened from lower-left Preview Invoice button) */}
        <Modal
          open={ptInvPreviewOpen && ptPreviewUrl !== ''}
          onClose={() => setPtInvPreviewOpen(false)}
          title={`Invoice Preview — ${ptInv || 'Document'}`}
          subtitle={
            selectedPtInvoice
              ? `${selectedPtInvoice.payment_status} · Total $${selectedPtInvoice.formatted_amount}${
                  !selectedPtInvoice.is_paid ? ` · Balance $${selectedPtInvoice.formatted_balance}` : ''
                }`
              : 'PDF Preview'
          }
          icon={<Eye />}
          tone="indigo"
          size="3xl"
          footer={
            <div className="w-full flex flex-wrap items-center justify-between gap-2">
              <div className="flex items-center gap-2">
                {ptDownloadUrl && (
                  <a href={ptDownloadUrl} download className="cust-btn cust-btn--export">
                    <FileDown />
                    <span>Download PDF</span>
                  </a>
                )}
                {ptPreviewUrl && (
                  <a href={ptPreviewUrl} target="_blank" rel="noreferrer" className="cust-btn cust-btn--secondary">
                    <ExternalLink />
                    <span>Open in New Tab</span>
                  </a>
                )}
              </div>
              <button
                type="button"
                onClick={() => setPtInvPreviewOpen(false)}
                className="cust-btn cust-btn--primary"
              >
                Close Preview
              </button>
            </div>
          }
        >
          <div className="w-full h-[76vh] rounded-xl overflow-hidden border border-slate-200 dark:border-slate-700 bg-slate-100 dark:bg-slate-900">
            <iframe
              src={ptPreviewUrl}
              title={`Invoice Preview ${ptInv}`}
              className="w-full h-full border-0"
            />
          </div>
        </Modal>
        </>
        )}

        {/* Add Transaction Modal */}
        <Modal
          open={trModalOpen}
          onClose={() => !mtBusy && setTrModalOpen(false)}
          title="Record Card / ACH Transaction"
          subtitle="Record a new card or ACH payment transaction for a pharmacy"
          icon={<Receipt />}
          tone="teal"
          size="lg"
          footer={
            <>
              <button
                type="button"
                disabled={mtBusy}
                onClick={() => setTrModalOpen(false)}
                className="cust-btn cust-btn--secondary"
              >
                Cancel
              </button>
              <button
                type="submit"
                form="tr-entry-form"
                disabled={mtBusy}
                className="cust-btn cust-btn--primary"
              >
                <Check />
                <span>{mtBusy ? 'Saving...' : 'Save Transaction'}</span>
              </button>
            </>
          }
        >
          <form id="tr-entry-form" onSubmit={saveTransaction}>
            <p className="cust-modal-section-label">Transaction overview</p>
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
              <div className="sm:col-span-2">
                <label className="cust-label" htmlFor="tr-cust">
                  <Building2 className="trk-label-icon" />
                  <span>Customer / Pharmacy <span className="cust-req">*</span></span>
                </label>
                <select
                  id="tr-cust"
                  required
                  value={trCustId}
                  onChange={(e) => setTrCustId(e.target.value)}
                  className="cust-select trk-select-full"
                >
                  <option value="">-- Select Customer --</option>
                  {customers.map((c) => (
                    <option key={c.customer_id} value={c.customer_id}>
                      {c.customer_name}
                    </option>
                  ))}
                </select>
              </div>
              <div>
                <label className="cust-label" htmlFor="tr-date">
                  <Calendar className="trk-label-icon" />
                  <span>Transaction date <span className="cust-req">*</span></span>
                </label>
                <input
                  id="tr-date"
                  type="date"
                  required
                  value={trDate}
                  onChange={(e) => setTrDate(e.target.value)}
                  className="cust-input"
                />
              </div>
              <div>
                <label className="cust-label" htmlFor="tr-no">
                  <Hash className="trk-label-icon" />
                  <span>Transaction # <span className="cust-req">*</span></span>
                </label>
                <input
                  id="tr-no"
                  type="text"
                  required
                  placeholder="e.g. TXN-10045"
                  value={trNo}
                  onChange={(e) => setTrNo(e.target.value)}
                  className="cust-input"
                />
              </div>
              <div>
                <label className="cust-label" htmlFor="tr-inv">
                  <Receipt className="trk-label-icon" />
                  <span>Invoice #</span>
                </label>
                <input
                  id="tr-inv"
                  type="text"
                  placeholder="e.g. CINV-5342"
                  value={trInv}
                  onChange={(e) => setTrInv(e.target.value)}
                  className="cust-input"
                />
              </div>
              <div>
                <label className="cust-label" htmlFor="tr-status">
                  <CheckCircle2 className="trk-label-icon" />
                  <span>Status</span>
                </label>
                <select
                  id="tr-status"
                  value={trStatus}
                  onChange={(e) => setTrStatus(e.target.value)}
                  className="cust-select trk-select-full"
                >
                  <option value="SUCCESS">SUCCESS</option>
                  <option value="DECLINED">DECLINED</option>
                  <option value="REFUND">REFUND</option>
                  <option value="CARD INVALID">CARD INVALID</option>
                  <option value="PENDING">PENDING</option>
                </select>
              </div>
            </div>

            <div className="cust-modal-panel">
              <p className="cust-modal-section-label">Payment &amp; authorization</p>
              <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                <div>
                  <label className="cust-label" htmlFor="tr-sales">
                    <DollarSign className="trk-label-icon" />
                    <span>Amount ($)</span>
                  </label>
                  <div className="cust-input-group">
                    <span className="cust-input-group__text" aria-hidden="true">$</span>
                    <input
                      id="tr-sales"
                      type="number"
                      min="0"
                      step="0.01"
                      placeholder="0.00"
                      value={trSales}
                      onChange={(e) => setTrSales(e.target.value)}
                      className="cust-input"
                    />
                  </div>
                </div>
                <div>
                  <label className="cust-label" htmlFor="tr-card">
                    <CreditCard className="trk-label-icon" />
                    <span>Card type</span>
                  </label>
                  <input
                    id="tr-card"
                    type="text"
                    placeholder="Card Type (VISA/MC)"
                    value={trCardUsed}
                    onChange={(e) => setTrCardUsed(e.target.value)}
                    className="cust-input"
                  />
                </div>
                <div>
                  <label className="cust-label" htmlFor="tr-last4">
                    <Shield className="trk-label-icon" />
                    <span>Last 4 digits</span>
                  </label>
                  <input
                    id="tr-last4"
                    type="text"
                    maxLength={4}
                    placeholder="1234"
                    value={trLast4}
                    onChange={(e) => setTrLast4(e.target.value)}
                    className="cust-input"
                  />
                  <span className="trk-field-hint">Enter only the last 4 card digits</span>
                </div>
                <div>
                  <label className="cust-label" htmlFor="tr-sign">
                    <PenLine className="trk-label-icon" />
                    <span>Processed / Authorized by</span>
                  </label>
                  <input
                    id="tr-sign"
                    type="text"
                    placeholder="Authorized name or initials"
                    value={trSign}
                    onChange={(e) => setTrSign(e.target.value)}
                    className="cust-input"
                  />
                </div>
                <div className="sm:col-span-2">
                  <label className="cust-label" htmlFor="tr-notes">
                    <PenLine className="trk-label-icon" />
                    <span>AR Note / Comment (Optional)</span>
                  </label>
                  <input
                    id="tr-notes"
                    type="text"
                    placeholder="Optional internal note or settlement comment"
                    value={trNotes}
                    onChange={(e) => setTrNotes(e.target.value)}
                    className="cust-input"
                  />
                </div>
              </div>
            </div>
          </form>
        </Modal>

        {/* Paid Invoice Mailer Modal */}
        <Modal
          open={mailModal.open}
          onClose={closePaidMailer}
          title={`Paid Invoice Mailer — ${mailModal.row?.inv_no || mailModal.row?.account_name || ''}`}
          subtitle={`Notify ${mailModal.row?.account_name || 'customer'} that their invoice has been paid`}
          icon={<Mail />}
          tone="indigo"
          size="md"
          footer={
            <>
              <button
                type="button"
                disabled={mailBusy}
                onClick={closePaidMailer}
                className="cust-btn cust-btn--secondary"
              >
                Cancel
              </button>
              <button
                type="submit"
                form="trk-paid-mailer-form"
                disabled={mailBusy}
                className="cust-btn cust-btn--primary"
              >
                <Send />
                <span>{mailBusy ? 'Sending...' : 'Send Email'}</span>
              </button>
            </>
          }
        >
          <form id="trk-paid-mailer-form" onSubmit={sendPaidInvoiceEmail} className="space-y-3.5">
            {mailModal.row && (
              <div className="cust-info-banner">
                <CheckCircle2 className="w-4 h-4 shrink-0" />
                <div className="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs sm:text-sm">
                  <span>
                    Account: <strong>{mailModal.row.account_name || '—'}</strong>
                  </span>
                  {mailModal.row.inv_no && (
                    <span>
                      Invoice: <strong className="cust-mono">{mailModal.row.inv_no}</strong>
                    </span>
                  )}
                  <span>
                    Amount:{' '}
                    <strong>{fmtMoney(String(mailModal.row.total_amount || '0').replace(/,/g, ''))}</strong>
                  </span>
                  <span>
                    Status: <strong>{formatPaymentStatusLabel(mailModal.row.payment_status, 'PAID')}</strong>
                  </span>
                </div>
              </div>
            )}

            <div>
              <label className="cust-label" htmlFor="trk-mail-to">
                <Mail className="trk-label-icon" />
                <span>
                  Customer / Account Email <span className="cust-req">*</span>
                </span>
              </label>
              <input
                id="trk-mail-to"
                type="email"
                multiple
                required
                disabled={mailBusy}
                value={mailTo}
                onChange={(e) => setMailTo(e.target.value)}
                placeholder="billing@pharmacy.com (comma-separated for multiple)"
                className="cust-input"
                autoFocus
              />
              {!mailTo.trim() && (
                <span className="trk-field-hint">
                  No registered email found on this account — enter the recipient email address above.
                </span>
              )}
            </div>

            <div>
              <label className="cust-label" htmlFor="trk-mail-cc">
                <Mail className="trk-label-icon" />
                <span>CC Emails (optional, comma-separated)</span>
              </label>
              <input
                id="trk-mail-cc"
                type="text"
                disabled={mailBusy}
                value={mailCc}
                onChange={(e) => setMailCc(e.target.value)}
                placeholder="accounting@mgpwholesale.com, manager@pharmacy.com"
                className="cust-input"
              />
            </div>

            <div>
              <label className="cust-label" htmlFor="trk-mail-subject">
                <FileText className="trk-label-icon" />
                <span>
                  Subject <span className="cust-req">*</span>
                </span>
              </label>
              <input
                id="trk-mail-subject"
                type="text"
                required
                disabled={mailBusy}
                value={mailSubject}
                onChange={(e) => setMailSubject(e.target.value)}
                className="cust-input"
              />
            </div>

            <div>
              <label className="cust-label" htmlFor="trk-mail-message">
                <PenLine className="trk-label-icon" />
                <span>
                  Message <span className="cust-req">*</span>
                </span>
              </label>
              <textarea
                id="trk-mail-message"
                rows={5}
                required
                disabled={mailBusy}
                value={mailMessage}
                onChange={(e) => setMailMessage(e.target.value)}
                className="cust-input"
              />
            </div>

            <div className="cust-modal-panel">
              <p className="cust-modal-section-label">Attachments (optional)</p>

              {mailModal.row && (
                <label className="flex items-center gap-2.5 text-sm text-slate-700 dark:text-slate-200 mb-3 cursor-pointer select-none">
                  <input
                    type="checkbox"
                    checked={mailAttachInvoice}
                    disabled={mailBusy}
                    onChange={(e) => setMailAttachInvoice(e.target.checked)}
                    className="h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
                  />
                  <span>
                    {mailModal.row.invoice_view_url || mailModal.row.invoice_download_url
                      ? `Attach linked Invoice PDF (${mailModal.row.inv_no || 'Document'})`
                      : `Attach Paid Invoice Confirmation PDF (${mailModal.row.inv_no || 'Summary'})`}
                  </span>
                </label>
              )}

              <input
                ref={mailFileInputRef}
                type="file"
                multiple
                disabled={mailBusy}
                accept=".pdf,.jpg,.jpeg,.png,.gif,.webp,.csv,.txt,.doc,.docx,.xls,.xlsx"
                className="hidden"
                onChange={(e) => {
                  if (e.target.files?.length) {
                    addMailerFiles(e.target.files);
                  }
                  e.target.value = '';
                }}
              />

              <button
                type="button"
                disabled={mailBusy}
                onClick={() => mailFileInputRef.current?.click()}
                onDragOver={(e) => {
                  e.preventDefault();
                  if (!mailBusy) setMailDragActive(true);
                }}
                onDragLeave={() => setMailDragActive(false)}
                onDrop={(e) => {
                  e.preventDefault();
                  setMailDragActive(false);
                  if (!mailBusy && e.dataTransfer.files?.length) {
                    addMailerFiles(e.dataTransfer.files);
                  }
                }}
                className={`trk-mail-dropzone ${mailDragActive ? 'trk-mail-dropzone--active' : ''}`}
              >
                <Upload className="w-5 h-5" />
                <span className="text-sm font-semibold">Click to attach files or drag &amp; drop here</span>
                <span className="text-xs opacity-80">
                  PDF, Images, CSV, TXT, Word, Excel — up to 10 files (10 MB each, 20 MB total)
                </span>
              </button>

              {mailFiles.length > 0 && (
                <div className="trk-mail-file-list" aria-label="Attached files">
                  {mailFiles.map((file, idx) => (
                    <div key={`${file.name}-${file.size}-${file.lastModified}`} className="trk-mail-file-item">
                      <div className="trk-mail-file-meta">
                        <Paperclip className="w-4 h-4 shrink-0 text-indigo-500" />
                        <span className="trk-mail-file-name" title={file.name}>
                          {file.name}
                        </span>
                        <span className="trk-mail-file-size">{formatAttachmentSize(file.size)}</span>
                      </div>
                      <button
                        type="button"
                        disabled={mailBusy}
                        onClick={() => removeMailerFile(idx)}
                        className="trk-mail-file-remove"
                        title={`Remove ${file.name}`}
                        aria-label={`Remove ${file.name}`}
                      >
                        <X className="w-4 h-4" />
                      </button>
                    </div>
                  ))}
                </div>
              )}
            </div>
          </form>
        </Modal>

        {/* Import ACH / Credit Card Forms Modal */}
        {canAccessCreditCards && (
          <ImportPaymentModal
            open={importOpen}
            onClose={() => setImportOpen(false)}
            customers={customers}
            onImported={() => {
              loadRows();
              setCardsRefreshNonce((n) => n + 1);
            }}
          />
        )}

        {/* Add Payment Method Modal (launched from Payments tab) */}
        {canAccessCreditCards && (
          <PaymentMethodFormModal
            open={addMethodOpen}
            editingPay={null}
            customers={customers}
            onClose={() => setAddMethodOpen(false)}
            onSaved={() => {
              loadRows();
              setCardsRefreshNonce((n) => n + 1);
            }}
          />
        )}

        {/* Manual Authorization Modal (launched from Payments / Open Invoices tabs) */}
        {canAccessCreditCards && manualAuthTarget && (
          <ManualAuthModal
            open={Boolean(manualAuthTarget)}
            onClose={() => setManualAuthTarget(null)}
            customerId={manualAuthTarget.customerId}
            customers={customers}
            initialCustomerName={manualAuthTarget.customerName}
            initialPayId={manualAuthTarget.payId}
            initialInvoiceNo={manualAuthTarget.invoiceNo}
            initialAmount={manualAuthTarget.amount}
            onSuccess={() => {
              loadRows();
              setCardsRefreshNonce((n) => n + 1);
            }}
          />
        )}

        {/* Inline Credit Cards Vault Unlock Modal */}
        <Modal
          open={gateUnlockOpen}
          onClose={() => {
            if (!gateBusy) {
              setGateUnlockOpen(false);
              setPendingVaultAction(null);
            }
          }}
          title="Unlock Credit Cards Vault"
          subtitle={
            pendingVaultAction?.type === 'manual_auth'
              ? 'Enter your personal security code to authorize a card/ACH charge'
              : pendingVaultAction?.type === 'add_method'
                ? 'Enter your personal security code to register a payment method'
                : 'Enter your personal security code to import ACH/CC authorization forms'
          }
          icon={<Lock />}
          tone="amber"
          size="sm"
          footer={
            <>
              <button
                type="button"
                disabled={gateBusy}
                onClick={() => {
                  setGateUnlockOpen(false);
                  setPendingVaultAction(null);
                }}
                className="cust-btn cust-btn--secondary"
              >
                Cancel
              </button>
              <button
                type="submit"
                form="trk-gate-unlock-form"
                disabled={gateBusy || !gateCodeInput.trim()}
                className="cust-btn cust-btn--primary"
              >
                <Unlock />
                <span>
                  {gateBusy
                    ? 'Verifying...'
                    : pendingVaultAction?.type === 'manual_auth'
                      ? 'Unlock & Authorize'
                      : pendingVaultAction?.type === 'add_method'
                        ? 'Unlock & Add Method'
                        : 'Unlock & Import'}
                </span>
              </button>
            </>
          }
        >
          <form id="trk-gate-unlock-form" onSubmit={handleUnlockGateForAction} className="space-y-3">
            <label className="cust-label" htmlFor="trk-gate-code">
              Personal Security Code <span className="cust-req">*</span>
            </label>
            <input
              id="trk-gate-code"
              type="password"
              required
              autoFocus
              value={gateCodeInput}
              onChange={(e) => setGateCodeInput(e.target.value)}
              placeholder="Enter your personal security code"
              className="cust-input cust-mono"
            />
            <p className="text-xs text-slate-500 dark:text-slate-400">
              Credit cards, ACH records, and manual authorizations are encrypted and logged in the Credit Cards vault.
            </p>
          </form>
        </Modal>
      </div>
    </div>
  );
};

import { createPortal } from 'react-dom';
import React, { useCallback, useEffect, useRef, useState } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import {
  Search,
  MessageSquare,
  FileSpreadsheet,
  Receipt,
  Package,
  PieChart,
  Plus,
  Trash2,
  Upload,
  FileDown,
  RefreshCw,
  RotateCcw,
  CheckCircle2,
  ArrowDownToLine,
  AlertTriangle,
  BarChart3,
  BookOpen,
  LayoutGrid,
  Users,
  Building2,
  CreditCard,
  DollarSign,
  Landmark,
  Scale,
  TrendingUp,
  Wallet,
  Pencil,
  Eye,
  Paperclip,
  FilePlus2,
  FileText,
  Send,
  ShieldCheck,
  Truck,
  X,
  XCircle,
  ChevronDown,
} from 'lucide-react';
import { useAuth } from '../../context/AuthContext';
import { useToast } from '../../context/ToastContext';
import { erpService } from '../../services';
import { fmtMoney, todayMdy, todayYmd } from '../../lib/format';
import { StatusBadge } from '../../components/StatusBadge';
import { Modal } from '../../components/Modal';
import { Pagination } from '../../components/Pagination';
import {
  ErpConvertSoModal,
  ErpCustomerModal,
  ErpCustomerPickerModal,
  ErpProductModal,
  ErpProductPickerModal,
  ErpVendorModal,
  ErpVendorPickerModal,
} from './ErpModals';
import { ErpLineItemsEditor } from './ErpLineItemsEditor';
import {
  canManageAccounting,
  canManageInvoices,
  canManagePurchasing,
  canManageQuotes,
  canVerifyInvoicePayment,
  canVerifySalesOrder,
} from '../../types';
import type { CustomerRow, ErpDocKind, ErpLineItem, ErpVendor, ErpView, SoCreditPlan } from '../../types';
import { ErpDocPreview } from './ErpDocPreview';
import { ErpDocumentViewerModal } from './ErpDocumentViewerModal';
import {
  type AvailableCreditRow,
  ErpCreditPlanSelector,
  type SoCreditReservationRow,
  computeCreditPlanPreview,
  round2,
} from './ErpCreditPlanSelector';
import { ErpCreditMemosView, ErpCustomerStatementView } from './ErpStatementAndCreditView';
import {
  ErpAccountingSetupView,
  ErpBalanceSheetView,
  ErpCashFlowView,
  ErpIncomeBreakdownView,
  ErpPaymentBreakdownView,
  ErpProfitAndLossView,
} from './ErpAccountingViews';
import { ErpPayableReportView } from './ErpPayableReportView';
import './erp.css';

const ERP_PAGE_SIZE = 20;

function isUploadedLegacyUrl(url?: string | null): boolean {
  return Boolean(url && String(url).includes('download_invoice.php'));
}

function getInitials(label?: string | null): string {
  const clean = String(label || '').trim();
  if (!clean) return '?';
  const parts = clean.split(/\s+/).filter(Boolean);
  if (parts.length === 1) return parts[0].slice(0, 2).toUpperCase();
  return `${parts[0][0] || ''}${parts[1][0] || ''}`.toUpperCase();
}

function avatarToneClass(seed: number | string): string {
  const n = typeof seed === 'number'
    ? Math.abs(seed)
    : Array.from(String(seed)).reduce((acc, ch) => acc + ch.charCodeAt(0), 0);
  return `cust-avatar--${n % 7}`;
}

function paginateItems<T>(items: T[], page: number, limit = ERP_PAGE_SIZE): { pageItems: T[]; safePage: number } {
  const totalPages = Math.max(1, Math.ceil(items.length / limit));
  const safePage = Math.min(Math.max(1, page), totalPages);
  const start = (safePage - 1) * limit;
  return {
    pageItems: items.slice(start, start + limit),
    safePage,
  };
}

export const OneUpErpPage: React.FC = () => {
  const { user } = useAuth();
  const { notify } = useToast();
  const navigate = useNavigate();
  const [searchParams, setSearchParams] = useSearchParams();

  const role = user?.role || 'EMPLOYEE';
  const isAgent = role === 'EMPLOYEE';
  const canVerifySo = canVerifySalesOrder(role);
  const canEditQuotes = canManageQuotes(role);
  const canConvert = canManageInvoices(role);
  const canPurchasing = canManagePurchasing(role);
  const canAccounting = canManageAccounting(role);
  const canVerifyPaid = canVerifyInvoicePayment(role);

  const initialViewParam = (searchParams.get('view') as ErpView) || 'hub';
  const isPurchasingView = (v: ErpView) =>
    v === 'purchase_orders' || v === 'new_purchase_order' || v === 'receiving_notes' || v === 'vendors' || v === 'payable_report';
  const isAccountingView = (v: ErpView) =>
    v === 'payment_breakdown' || v === 'income_breakdown' || v === 'accounting_setup' || v === 'profit_loss' || v === 'cash_flow' || v === 'balance_sheet';
  const isCreditMemoView = (v: ErpView) => v === 'credit_memos';
  const initialView: ErpView =
    (!canPurchasing && isPurchasingView(initialViewParam)) ||
    (!canAccounting && isAccountingView(initialViewParam)) ||
    (!canConvert && isCreditMemoView(initialViewParam))
      ? 'hub'
      : initialViewParam;
  const [topbarSlot, setTopbarSlot] = useState<HTMLElement | null>(null);
  useEffect(() => {
    setTopbarSlot(document.getElementById('erp-topbar-slot'));
  }, []);
  const [view, setViewState] = useState<ErpView>(initialView);

  const loadedUrlInvIdRef = useRef(0);

  const setView = useCallback(
    (next: ErpView) => {
      if (!canPurchasing && isPurchasingView(next)) {
        notify('Purchasing modules are restricted from Sales Agents.', 'warning');
        return;
      }
      if (!canAccounting && isAccountingView(next)) {
        notify('Accounting financial reports are restricted to Accounting and Admin.', 'warning');
        return;
      }
      if (!canConvert && isCreditMemoView(next)) {
        notify('Credit Memo management is restricted from Sales Agents.', 'warning');
        return;
      }
      if (next !== 'edit_invoice') {
        loadedUrlInvIdRef.current = 0;
      }
      setViewState(next);
      setSearchParams({ view: next }, { replace: true });
    },
    [canPurchasing, canAccounting, canConvert, notify, setSearchParams]
  );

  // Hub state
  const [summary, setSummary] = useState<any>({});
  const [cmdQuery, setCmdQuery] = useState('');
  const [cmdOpen, setCmdOpen] = useState(false);
  const [cmdData, setCmdData] = useState<{ actions: any[]; records: any[] }>({ actions: [], records: [] });
  const [cmdIdx, setCmdIdx] = useState(-1);

  // Master data
  const [customers, setCustomers] = useState<CustomerRow[]>([]);
  const [vendors, setVendors] = useState<ErpVendor[]>([]);

  // Lists & filters
  const [custQ, setCustQ] = useState('');
  const [custStageFilter, setCustStageFilter] = useState('All');
  const [vndQ, setVndQ] = useState('');
  const [quoteList, setQuoteList] = useState<any[]>([]);
  const [quoteQ, setQuoteQ] = useState('');
  const [quoteStatusFilter, setQuoteStatusFilter] = useState('All');
  const [soList, setSoList] = useState<any[]>([]);
  const [soQ, setSoQ] = useState('');
  const [soStatusFilter, setSoStatusFilter] = useState('All');
  const [invData, setInvData] = useState<{ buckets: any; rows: any[] }>({ buckets: {}, rows: [] });
  const [invBucket, setInvBucket] = useState<'all' | 'draft' | 'unpaid' | 'paid' | 'cancelled'>('all');
  const [invQ, setInvQ] = useState('');
  const [poList, setPoList] = useState<any[]>([]);
  const [poQ, setPoQ] = useState('');
  const [poStatusFilter, setPoStatusFilter] = useState('All');
  const [rnList, setRnList] = useState<any[]>([]);
  const [rnQ, setRnQ] = useState('');
  const [rnStatusFilter, setRnStatusFilter] = useState('All');

  // Client-side pagination per directory/table view
  const [custPage, setCustPage] = useState(1);
  const [quotePage, setQuotePage] = useState(1);
  const [soPage, setSoPage] = useState(1);
  const [invPage, setInvPage] = useState(1);
  const [poPage, setPoPage] = useState(1);
  const [rnPage, setRnPage] = useState(1);
  const [vndPage, setVndPage] = useState(1);

  // Modals
  const [custModal, setCustModal] = useState<{ open: boolean; id: number; pickForSo?: boolean; pickForQuote?: boolean }>({ open: false, id: 0 });
  const [vndModal, setVndModal] = useState<{ open: boolean; vendor: ErpVendor | null; pickForPo?: boolean }>({ open: false, vendor: null });
  const [prodModalOpen, setProdModalOpen] = useState(false);
  const [statementCustomerId, setStatementCustomerId] = useState<number>(0);
  const [cancelInvModal, setCancelInvModal] = useState<{ open: boolean; invoiceId: number; invoiceNo: string }>({ open: false, invoiceId: 0, invoiceNo: '' });
  const [cancelInvReason, setCancelInvReason] = useState('');
  const [soCancelReqModal, setSoCancelReqModal] = useState<{ open: boolean; soId: number; soCode: string; mode: 'request' | 'respond' }>({ open: false, soId: 0, soCode: '', mode: 'request' });
  const [soCancelReqReason, setSoCancelReqReason] = useState('');
  const [applyCreditModal, setApplyCreditModal] = useState<{ open: boolean; notes: string }>({ open: false, notes: '' });
  const [applyCreditPlan, setApplyCreditPlan] = useState<SoCreditPlan>({ mode: 'use', allocation: 'auto', requested_amount: 0, items: [] });
  const [reverseAppModal, setReverseAppModal] = useState<{ open: boolean; appId: number; creditNo: string; amount: number }>({ open: false, appId: 0, creditNo: '', amount: 0 });
  const [reverseAppReason, setReverseAppReason] = useState('');
  const [verifyPaidModal, setVerifyPaidModal] = useState<{ open: boolean; invoiceId: number; invoiceNo: string; totalAmount: number; balanceDue: number }>({ open: false, invoiceId: 0, invoiceNo: '', totalAmount: 0, balanceDue: 0 });
  const [verifyPaidMethod, setVerifyPaidMethod] = useState('Verified Paid');
  const [verifyPaidNotes, setVerifyPaidNotes] = useState('');
  const [invDetailMeta, setInvDetailMeta] = useState<{
    amountPaid: number;
    creditApplied: number;
    balanceDue: number;
    paymentMethod: string;
    cancellationReason: string;
    cancelRequestStatus: string;
    creditApplications: any[];
    availableStoreCredits: any[];
  }>({
    amountPaid: 0,
    creditApplied: 0,
    balanceDue: 0,
    paymentMethod: '',
    cancellationReason: '',
    cancelRequestStatus: '',
    creditApplications: [],
    availableStoreCredits: [],
  });
  const [pickerModal, setPickerModal] = useState<{ open: boolean; target: 'so' | 'po' | 'quote' | 'inv' }>({ open: false, target: 'so' });
  const [customerPickerModal, setCustomerPickerModal] = useState<{ open: boolean; target: 'so' | 'quote' }>({ open: false, target: 'so' });
  const [vendorPickerOpen, setVendorPickerOpen] = useState(false);
  const [docViewer, setDocViewer] = useState<{ open: boolean; docType: ErpDocKind; docId: number }>({
    open: false,
    docType: 'inv',
    docId: 0,
  });
  const [convertModalOpen, setConvertModalOpen] = useState(false);
  const [verifyModal, setVerifyModal] = useState<{ open: boolean; so: any | null }>({ open: false, so: null });
  const [verifyNotes, setVerifyNotes] = useState('');
  const [receiveModal, setReceiveModal] = useState<{ open: boolean; poId: number; poCode: string }>({ open: false, poId: 0, poCode: '' });
  const [recSupInv, setRecSupInv] = useState('');
  const [recDate, setRecDate] = useState(todayYmd());
  const [recNotes, setRecNotes] = useState('');
  const [busyAction, setBusyAction] = useState(false);
  const [newDropdownOpen, setNewDropdownOpen] = useState(false);
  const [openNavGroup, setOpenNavGroup] = useState<string | null>(null);

  // Quote Editor State
  const [quoteId, setQuoteId] = useState(0);
  const [quoteCode, setQuoteCode] = useState('Auto (QUO-*)');
  const [quoteCustomerId, setQuoteCustomerId] = useState<number | ''>('');
  const [quoteRecipient, setQuoteRecipient] = useState('');
  const [quoteAddress, setQuoteAddress] = useState('');
  const [quoteDate, setQuoteDate] = useState(todayYmd());
  const [quoteExpiryDate, setQuoteExpiryDate] = useState('');
  const [quoteTerms, setQuoteTerms] = useState('Due on receipt');
  const [quoteStatus, setQuoteStatus] = useState('Draft');
  const [quoteDiscRate, setQuoteDiscRate] = useState(0);
  const [quoteDocNote, setQuoteDocNote] = useState('');
  const [quoteAttachFile, setQuoteAttachFile] = useState('');
  const [quoteItems, setQuoteItems] = useState<ErpLineItem[]>([]);
  const [quoteConvertedSoNo, setQuoteConvertedSoNo] = useState('');

  // Sales Order Editor State
  const [soHeaderId, setSoHeaderId] = useState(0);
  const [soCode, setSoCode] = useState('Auto (CORD-*)');
  const [soCustomerId, setSoCustomerId] = useState<number | ''>('');
  const [soRecipient, setSoRecipient] = useState('');
  const [soAddress, setSoAddress] = useState('');
  const [soPoNum, setSoPoNum] = useState('');
  const [soOrderDate, setSoOrderDate] = useState(todayYmd());
  const [soDelivDate, setSoDelivDate] = useState('');
  const [soTerms, setSoTerms] = useState('Due on receipt');
  const [soStatus, setSoStatus] = useState('Open');
  const [soDiscRate, setSoDiscRate] = useState(0);
  const [soDocNote, setSoDocNote] = useState('');
  const [soAttachFile, setSoAttachFile] = useState('');
  const [soItems, setSoItems] = useState<ErpLineItem[]>([]);
  const [soLocked, setSoLocked] = useState(false);
  const [previewDoc, setPreviewDoc] = useState<'so' | 'po' | null>(null);
  const [soSubmittedByName, setSoSubmittedByName] = useState('');
  const [soSubmittedAt, setSoSubmittedAt] = useState('');
  const [soVerifiedByName, setSoVerifiedByName] = useState('');
  const [soVerifiedAt, setSoVerifiedAt] = useState('');
  const [soVerificationNotes, setSoVerificationNotes] = useState('');
  const [soCreditPlan, setSoCreditPlan] = useState<SoCreditPlan>({
    mode: 'decide_later',
    allocation: 'auto',
    requested_amount: 0,
    items: [],
  });
  const [soAvailableCredits, setSoAvailableCredits] = useState<AvailableCreditRow[]>([]);
  const [soOtherReservations, setSoOtherReservations] = useState<SoCreditReservationRow[]>([]);

  // Invoice Editor / Viewer State
  const [invId, setInvId] = useState(0);
  const [invNo, setInvNo] = useState('Auto (CINV-*)');
  const [invCustomerId, setInvCustomerId] = useState<number | ''>('');
  const [invSourceSoCode, setInvSourceSoCode] = useState('');
  const [invDate, setInvDate] = useState(todayYmd());
  const [invDueDate, setInvDueDate] = useState('');
  const [invTerms, setInvTerms] = useState('Due on receipt');
  const [invStatus, setInvStatus] = useState('Unpaid');
  const [invOriginalStatus, setInvOriginalStatus] = useState('Unpaid');
  const [invIsVerified, setInvIsVerified] = useState(true);
  const [invDiscRate, setInvDiscRate] = useState(0);
  const [invDocNote, setInvDocNote] = useState('');
  const [invItems, setInvItems] = useState<ErpLineItem[]>([]);
  const [invVerifiedByName, setInvVerifiedByName] = useState('');
  const [invVerifiedAt, setInvVerifiedAt] = useState('');
  const [invPaymentVerifiedByName, setInvPaymentVerifiedByName] = useState('');
  const [invPaymentVerifiedAt, setInvPaymentVerifiedAt] = useState('');
  const [invTrackerId, setInvTrackerId] = useState(0);
  const [invTrackerUrl, setInvTrackerUrl] = useState('');
  const [invViewUrl, setInvViewUrl] = useState('');
  const [invDownloadUrl, setInvDownloadUrl] = useState('');

  // Purchase Order Editor State
  const [poId, setPoId] = useState(0);
  const [poCode, setPoCode] = useState('Auto (CPO-*)');
  const [poVendorId, setPoVendorId] = useState<number | ''>('');
  const [poAddress, setPoAddress] = useState('');
  const [poRecipient, setPoRecipient] = useState('');
  const [poRefNum, setPoRefNum] = useState('');
  const [poDate, setPoDate] = useState(todayYmd());
  const [poTerms, setPoTerms] = useState('Due on receipt');
  const [poDiscRate, setPoDiscRate] = useState(0);
  const [poDocNote, setPoDocNote] = useState('');
  const [poAttachFile, setPoAttachFile] = useState('');
  const [poItems, setPoItems] = useState<ErpLineItem[]>([]);
  const [poLocked, setPoLocked] = useState(false);

  const loadSummary = useCallback(() => {
    erpService.getSummary()
      .then((res) => setSummary(res?.data || {}))
      .catch(() => { });
  }, []);

  const loadCustomers = useCallback((qVal = custQ, stageVal = custStageFilter) => {
    erpService.listCustomers(qVal, stageVal)
      .then((res) => setCustomers(res?.data || []))
      .catch(() => { });
  }, [custQ, custStageFilter]);

  const loadQuotes = useCallback(() => {
    erpService.listQuotes(quoteQ, quoteStatusFilter)
      .then((res) => setQuoteList(res?.data || []))
      .catch(() => { });
  }, [quoteQ, quoteStatusFilter]);

  const loadVendors = useCallback((qVal = vndQ) => {
    if (!canPurchasing) return;
    erpService.listVendors(qVal)
      .then((res) => setVendors(res?.data || []))
      .catch(() => { });
  }, [canPurchasing, vndQ]);

  const loadSalesOrders = useCallback(() => {
    erpService.listSalesOrders(soQ, soStatusFilter)
      .then((res) => setSoList(res?.data || []))
      .catch(() => { });
  }, [soQ, soStatusFilter]);

  const loadInvoices = useCallback(() => {
    erpService.listInvoices(invBucket, invQ)
      .then((res) => setInvData(res?.data || { buckets: {}, rows: [] }))
      .catch(() => { });
  }, [invBucket, invQ]);

  const loadPurchaseOrders = useCallback(() => {
    if (!canPurchasing) return;
    erpService.listPurchaseOrders(poQ, poStatusFilter)
      .then((res) => setPoList(res?.data || []))
      .catch(() => { });
  }, [canPurchasing, poQ, poStatusFilter]);

  const loadReceivingNotes = useCallback(() => {
    if (!canPurchasing) return;
    erpService.listReceivingNotes(rnQ, rnStatusFilter)
      .then((res) => setRnList(res?.data || []))
      .catch(() => { });
  }, [canPurchasing, rnQ, rnStatusFilter]);

  useEffect(() => {
    loadSummary();
  }, [loadSummary]);

  useEffect(() => {
    if (view === 'customers') loadCustomers(custQ, custStageFilter);
    else if (view === 'quotes') {
      loadCustomers('', 'All');
      loadQuotes();
    } else if (view === 'vendors') loadVendors(vndQ);
    else if (view === 'sales_orders') {
      loadCustomers('', 'All');
      loadSalesOrders();
    } else if (view === 'invoices') {
      loadCustomers('', 'All');
      loadInvoices();
    } else if (view === 'purchase_orders') loadPurchaseOrders();
    else if (view === 'receiving_notes') loadReceivingNotes();
    else if (view === 'customer_statement' || view === 'credit_memos' || view === 'new_quote' || view === 'new_sales_order') {
      loadCustomers('', 'All');
    }
  }, [view, custQ, custStageFilter, quoteQ, quoteStatusFilter, vndQ, soQ, soStatusFilter, invBucket, invQ, poQ, poStatusFilter, rnQ, rnStatusFilter, loadCustomers, loadQuotes, loadVendors, loadSalesOrders, loadInvoices, loadPurchaseOrders, loadReceivingNotes]);

  // Products moved to its own page — redirect legacy ?view=products links
  useEffect(() => {
    if (view === 'products') navigate('/products', { replace: true });
  }, [view, navigate]);

  // Command Search effect
  useEffect(() => {
    if (!cmdOpen) return;
    const t = window.setTimeout(() => {
      erpService.commandSearch(cmdQuery)
        .then((res) => {
          setCmdData({ actions: res?.actions || [], records: res?.records || [] });
          setCmdIdx(-1);
        })
        .catch(() => { });
    }, 150);
    return () => window.clearTimeout(t);
  }, [cmdOpen, cmdQuery]);

  // Close dropdown menus when changing view
  useEffect(() => {
    setNewDropdownOpen(false);
    setOpenNavGroup(null);
  }, [view]);

  // Topbar dropdowns (New & grouped nav) click-outside / Escape effect
  useEffect(() => {
    if (!newDropdownOpen && !openNavGroup) return;
    const onMouseDown = (e: MouseEvent) => {
      const target = e.target as HTMLElement | null;
      if (newDropdownOpen && !target?.closest('.erp-new-dropdown-wrap')) {
        setNewDropdownOpen(false);
      }
      if (openNavGroup && !target?.closest('.erp-nav-group-wrap')) {
        setOpenNavGroup(null);
      }
    };
    const onKeyDown = (e: KeyboardEvent) => {
      if (e.key === 'Escape') {
        setNewDropdownOpen(false);
        setOpenNavGroup(null);
      }
    };
    document.addEventListener('mousedown', onMouseDown);
    window.addEventListener('keydown', onKeyDown);
    return () => {
      document.removeEventListener('mousedown', onMouseDown);
      window.removeEventListener('keydown', onKeyDown);
    };
  }, [newDropdownOpen, openNavGroup]);

  // Helpers to open Quote / SO / Invoice / PO Editors
  const loadSoCreditContext = useCallback(async (cid: number, excludeSoId = 0) => {
    if (!cid) {
      setSoAvailableCredits([]);
      setSoOtherReservations([]);
      return;
    }
    try {
      const res = await erpService.getCustomerCreditContext(cid, excludeSoId);
      setSoAvailableCredits(res?.data?.credits || []);
      setSoOtherReservations(res?.data?.reservations || []);
    } catch {
      setSoAvailableCredits([]);
      setSoOtherReservations([]);
    }
  }, []);

  const populateCustomerDefaults = async (cid: number, target: 'so' | 'quote' | 'inv', force = false) => {
    if (!cid) return;
    if (target === 'so') {
      loadSoCreditContext(cid, soHeaderId);
    }
    try {
      const res = await erpService.getCustomerDetail(cid);
      const d = res?.data;
      if (!d) return;
      const contact = d.customer_contact || d.contacts?.[0]?.contact_name || '';
      const addr = d.shipping_address || d.billing_address || '';
      const terms = d.payment_terms_label || 'NET 30';
      if (target === 'so' && (force || soHeaderId === 0)) {
        setSoRecipient(contact);
        setSoAddress(addr);
        setSoTerms(terms);
      } else if (target === 'quote' && (force || quoteId === 0)) {
        setQuoteRecipient(contact);
        setQuoteAddress(addr);
        setQuoteTerms(terms);
      } else if (target === 'inv' && (force || invId === 0)) {
        setInvTerms(terms);
      }
    } catch {
      // ignore
    }
  };

  const openNewQuote = async (presetCustId?: number) => {
    if (!canEditQuotes) {
      notify('Quotes can only be created by authorized staff.', 'warning');
      return;
    }
    await erpService.listCustomers('', 'All').then((r) => setCustomers(r?.data || []));
    setQuoteId(0);
    setQuoteCode('Auto (QUO-*)');
    setQuoteCustomerId(presetCustId || '');
    setQuoteRecipient('');
    setQuoteAddress('');
    setQuoteDate(todayYmd());
    setQuoteExpiryDate('');
    setQuoteTerms('Due on receipt');
    setQuoteStatus('Draft');
    setQuoteDiscRate(0);
    setQuoteDocNote('');
    setQuoteAttachFile('');
    setQuoteItems([]);
    setQuoteConvertedSoNo('');
    setView('new_quote');
    if (presetCustId) populateCustomerDefaults(presetCustId, 'quote', true);
  };

  const openEditQuote = async (id: number) => {
    try {
      const [custRes, qtRes] = await Promise.all([
        erpService.listCustomers('', 'All'),
        erpService.getQuoteDetail(id),
      ]);
      setCustomers(custRes?.data || []);
      const d = qtRes?.data;
      if (!d) return;
      setQuoteId(d.quote_id);
      setQuoteCode(d.quote_code);
      setQuoteCustomerId(Number(d.customer_id) || '');
      setQuoteRecipient(d.recipient_contact || '');
      setQuoteAddress(d.shipping_address || d.billing_address || '');
      setQuoteDate(d.quote_date || todayYmd());
      setQuoteExpiryDate(d.expiry_date || '');
      setQuoteTerms(d.payment_terms || 'Due on receipt');
      setQuoteStatus(d.status || 'Draft');
      setQuoteDiscRate(Number(d.discount_rate || 0));
      setQuoteDocNote(d.document_note || '');
      setQuoteAttachFile(d.attachment_file || '');
      setQuoteItems(d.items || []);
      setQuoteConvertedSoNo(d.converted_so_code || '');
      setView('new_quote');
    } catch (err: any) {
      notify(err?.message || 'Unable to load quote.', 'error');
    }
  };

  const openNewSalesOrder = async (presetCustId?: number) => {
    await erpService.listCustomers('', 'All').then((r) => setCustomers(r?.data || []));
    setSoHeaderId(0);
    setSoCode('Auto (CORD-*)');
    setSoCustomerId(presetCustId || '');
    setSoRecipient('');
    setSoAddress('');
    setSoPoNum('');
    setSoOrderDate(todayYmd());
    setSoDelivDate('');
    setSoTerms('Due on receipt');
    setSoStatus('Open');
    setSoDiscRate(0);
    setSoDocNote('');
    setSoAttachFile('');
    setSoItems([]);
    setSoLocked(false);
    setSoSubmittedByName('');
    setSoSubmittedAt('');
    setSoVerifiedByName('');
    setSoVerifiedAt('');
    setSoVerificationNotes('');
    setSoCreditPlan({ mode: 'decide_later', allocation: 'auto', requested_amount: 0, items: [] });
    setSoAvailableCredits([]);
    setSoOtherReservations([]);
    setView('new_sales_order');
    if (presetCustId) {
      populateCustomerDefaults(presetCustId, 'so', true);
    }
  };

  const openEditSalesOrder = async (id: number) => {
    try {
      const [custRes, soRes] = await Promise.all([
        erpService.listCustomers('', 'All'),
        erpService.getSalesOrderDetail(id),
      ]);
      setCustomers(custRes?.data || []);
      const d = soRes?.data;
      if (!d) return;
      const locked = d.status === 'Converted' || (isAgent && d.status !== 'Open' && d.status !== 'Changes Requested');
      setSoHeaderId(d.so_header_id);
      setSoCode(d.so_code);
      setSoCustomerId(Number(d.customer_id) || '');
      setSoRecipient(d.recipient_contact || '');
      setSoAddress(d.shipping_address || d.billing_address || '');
      setSoPoNum(d.po_number || '');
      setSoOrderDate(d.order_date || todayYmd());
      setSoDelivDate(d.delivery_date || '');
      setSoTerms(d.payment_terms || 'Due on receipt');
      setSoStatus(d.status || 'Open');
      setSoDiscRate(Number(d.discount_rate || 0));
      setSoDocNote(d.document_note || '');
      setSoAttachFile(d.attachment_file || '');
      setSoItems(d.items || []);
      setSoLocked(locked);
      setSoSubmittedByName(d.submitted_by_name || '');
      setSoSubmittedAt(d.submitted_at || '');
      setSoVerifiedByName(d.verified_by_name || '');
      setSoVerifiedAt(d.verified_at || '');
      setSoVerificationNotes(d.verification_notes || '');
      setSoCreditPlan(
        d.credit_plan || {
          mode: d.credit_choice || 'decide_later',
          allocation: 'auto',
          requested_amount: Number(d.planned_credit_amount || 0),
          items: [],
        }
      );
      setSoAvailableCredits(d.available_store_credits || []);
      setSoOtherReservations(d.other_so_credit_reservations || []);
      setView('new_sales_order');
    } catch (err: any) {
      notify(err?.message || 'Unable to load sales order.', 'error');
    }
  };

  const openInvoiceDetail = useCallback(async (id: number, updateUrl = true) => {
    try {
      loadedUrlInvIdRef.current = id;
      const [custRes, invRes] = await Promise.all([
        erpService.listCustomers('', 'All'),
        erpService.getInvoiceDetail(id),
      ]);
      setCustomers(custRes?.data || []);
      const d = invRes?.data;
      if (!d) return;
      const resolvedId = Number(d.invoice_id || d.erp_invoice_id);
      setInvId(resolvedId);
      setInvNo(d.invoice_no || 'CINV');
      setInvCustomerId(Number(d.customer_id) || '');
      setInvSourceSoCode(d.source_so_code || '');
      setInvDate(d.invoice_date || todayYmd());
      setInvDueDate(d.due_date || '');
      setInvTerms(d.payment_terms || 'Due on receipt');
      setInvStatus(d.status || 'Unpaid');
      setInvOriginalStatus(d.status || 'Unpaid');
      setInvIsVerified(Number(d.is_verified ?? 1) === 1);
      setInvDiscRate(Number(d.discount_rate || 0));
      setInvDocNote(d.document_note || '');
      setInvItems(d.items || []);
      setInvVerifiedByName(d.verified_by_name || '');
      setInvVerifiedAt(d.verified_at || '');
      setInvPaymentVerifiedByName(d.payment_verified_by_name || '');
      setInvPaymentVerifiedAt(d.payment_verified_at || '');
      setInvTrackerId(Number(d.tracker_id || 0));
      setInvTrackerUrl(d.tracker_url || '');
      setInvViewUrl(d.view_url || '');
      setInvDownloadUrl(d.download_url || '');
      setInvDetailMeta({
        amountPaid: Number(d.amount_paid || 0),
        creditApplied: Number(d.credit_applied || 0),
        balanceDue: Number(d.balance_due ?? d.total_amount ?? 0),
        paymentMethod: d.payment_method || '',
        cancellationReason: d.cancellation_reason || '',
        cancelRequestStatus: d.cancel_request_status || '',
        creditApplications: d.credit_applications || [],
        availableStoreCredits: d.available_store_credits || [],
      });
      setViewState('edit_invoice');
      if (updateUrl && resolvedId > 0) {
        setSearchParams({ view: 'edit_invoice', invoice_id: String(resolvedId) }, { replace: true });
      }
    } catch (err: any) {
      loadedUrlInvIdRef.current = 0;
      notify(err?.message || 'Unable to load invoice.', 'error');
      setView('invoices');
    }
  }, [notify, setSearchParams]);

  useEffect(() => {
    const viewParam = searchParams.get('view') as ErpView | null;
    const rawInvParam = Number(searchParams.get('invoice_id') || searchParams.get('id') || 0);
    if (viewParam === 'edit_invoice' && rawInvParam > 0 && loadedUrlInvIdRef.current !== rawInvParam) {
      openInvoiceDetail(rawInvParam, false);
    } else if (viewParam === 'edit_invoice' && rawInvParam <= 0 && invId <= 0) {
      setView('invoices');
    }
  }, [searchParams, invId, openInvoiceDetail, setView]);

  const handleCustomerSelectChange = async (cid: number, force = false) => {
    const changed = Number(cid) !== Number(soCustomerId);
    setSoCustomerId(cid);
    if (!cid || changed) {
      setSoCreditPlan({ mode: 'decide_later', allocation: 'auto', requested_amount: 0, items: [] });
    }
    if (!cid) {
      setSoAvailableCredits([]);
      setSoOtherReservations([]);
      return;
    }
    await populateCustomerDefaults(cid, 'so', force);
  };

  const applyCustomerPick = (c: CustomerRow, target: 'so' | 'quote') => {
    const cid = Number(c.customer_id);
    if (!cid) return;
    setCustomers((prev) =>
      prev.some((x) => Number(x.customer_id) === cid)
        ? prev.map((x) => (Number(x.customer_id) === cid ? c : x))
        : [...prev, c]
    );
    const contact = c.customer_contact || '';
    const addr = c.shipping_address || c.billing_address || '';
    const terms = c.payment_terms_label || 'NET 30';
    if (target === 'quote') {
      setQuoteCustomerId(cid);
      if (contact) setQuoteRecipient(contact);
      if (addr) setQuoteAddress(addr);
      setQuoteTerms(terms);
    } else {
      if (cid !== Number(soCustomerId)) {
        setSoCreditPlan({ mode: 'decide_later', allocation: 'auto', requested_amount: 0, items: [] });
      }
      setSoCustomerId(cid);
      if (contact) setSoRecipient(contact);
      if (addr) setSoAddress(addr);
      setSoTerms(terms);
    }
    populateCustomerDefaults(cid, target, true);
  };

  const applyVendorToPo = (v: ErpVendor) => {
    setPoVendorId(v.vendor_id);
    setPoAddress(v.billing_address || '');
    setPoRecipient(v.contact_person || '');
    setPoTerms(v.payment_terms_label || 'Due on receipt');
    setVendors((prev) =>
      prev.some((x) => Number(x.vendor_id) === Number(v.vendor_id))
        ? prev.map((x) => (Number(x.vendor_id) === Number(v.vendor_id) ? v : x))
        : [...prev, v]
    );
  };

  const openNewPurchaseOrder = async (presetVendorId?: number) => {
    if (!canPurchasing) {
      notify('Purchase Orders are restricted from Sales Agents.', 'warning');
      return;
    }
    const vRes = await erpService.listVendors('').catch(() => ({ data: [] }));
    const list: ErpVendor[] = vRes?.data || [];
    setVendors(list);
    setPoId(0);
    setPoCode('Auto (CPO-*)');
    setPoVendorId(presetVendorId || '');
    const picked = list.find((v) => Number(v.vendor_id) === Number(presetVendorId));
    setPoAddress(picked?.billing_address || '');
    setPoRecipient(picked?.contact_person || '');
    setPoRefNum(`${user?.full_name || 'User'} ${todayMdy()}`);
    setPoDate(todayYmd());
    setPoTerms(picked?.payment_terms_label || 'Due on receipt');
    setPoDiscRate(0);
    setPoDocNote('');
    setPoAttachFile('');
    setPoItems([]);
    setPoLocked(false);
    setView('new_purchase_order');
  };

  const openEditPurchaseOrder = async (id: number) => {
    if (!canPurchasing) {
      notify('Purchase Orders are restricted from Sales Agents.', 'warning');
      return;
    }
    try {
      const [vRes, poRes] = await Promise.all([
        erpService.listVendors(''),
        erpService.getPurchaseOrderDetail(id),
      ]);
      setVendors(vRes?.data || []);
      const d = poRes?.data;
      if (!d) return;
      setPoId(d.po_id);
      setPoCode(d.po_code);
      setPoVendorId(Number(d.vendor_id) || '');
      setPoAddress(d.vendor_address || '');
      setPoRecipient(d.recipient_contact || '');
      setPoRefNum(d.ref_number || '');
      setPoDate(d.po_date || todayYmd());
      setPoTerms(d.payment_terms || 'Due on receipt');
      setPoDiscRate(Number(d.discount_rate || 0));
      setPoDocNote(d.document_note || '');
      setPoAttachFile(d.attachment_file || '');
      setPoItems(d.items || []);
      setPoLocked(d.status === 'Billed');
      setView('new_purchase_order');
    } catch (err: any) {
      notify(err?.message || 'Unable to load purchase order.', 'error');
    }
  };

  const computeTotals = (items: ErpLineItem[], discRate: number) => {
    const subtotal = items.reduce((acc, it) => {
      const qty = Math.max(0, Number(it.qty) || 0);
      const price = Math.max(0, Number(it.unit_price) || 0);
      const disc = Math.min(100, Math.max(0, Number(it.discount_pct) || 0));
      return acc + Math.round(qty * price * (1 - disc / 100) * 100) / 100;
    }, 0);
    const cleanSub = Math.round(subtotal * 100) / 100;
    const rate = Math.min(100, Math.max(0, Number(discRate) || 0));
    const discAmt = Math.round(cleanSub * (rate / 100) * 100) / 100;
    const total = Math.max(0, Math.round((cleanSub - discAmt) * 100) / 100);
    return { subtotal: cleanSub, discAmt, total };
  };

  const quoteTotals = computeTotals(quoteItems, quoteDiscRate);
  const soTotals = computeTotals(soItems, soDiscRate);
  const invTotals = computeTotals(invItems, invDiscRate);
  const poTotals = computeTotals(poItems, poDiscRate);

  const handleUploadAttachment = async (target: 'so' | 'po' | 'quote', file: File) => {
    try {
      const res = await erpService.uploadAttachment(file);
      if (res?.success && res.filename) {
        if (target === 'so') setSoAttachFile(res.filename);
        else if (target === 'quote') setQuoteAttachFile(res.filename);
        else setPoAttachFile(res.filename);
        notify('Attachment uploaded.', 'success');
      }
    } catch (err: any) {
      notify(err?.message || 'Attachment upload failed.', 'error');
    }
  };

  const handleSaveQuote = async () => {
    const validItems = quoteItems.filter((it) => it.description.trim() !== '');
    if (!quoteCustomerId) {
      notify('Please select a Customer / Lead.', 'warning');
      return;
    }
    if (!validItems.length) {
      notify('Please add at least one product line item.', 'warning');
      return;
    }
    setBusyAction(true);
    try {
      const res = await erpService.saveQuote({
        quote_id: quoteId,
        customer_id: Number(quoteCustomerId),
        recipient_contact: quoteRecipient,
        address: quoteAddress,
        quote_date: quoteDate,
        expiry_date: quoteExpiryDate,
        payment_terms: quoteTerms,
        status: quoteStatus,
        discount_rate: quoteDiscRate,
        document_note: quoteDocNote,
        attachment_file: quoteAttachFile,
        items: validItems,
      });
      if (res?.success) {
        notify(res.message || 'Quote saved.', 'success');
        loadSummary();
        setView('quotes');
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to save quote.', 'error');
    } finally {
      setBusyAction(false);
    }
  };

  const handleConvertQuoteToSo = async (id: number) => {
    setBusyAction(true);
    try {
      const res = await erpService.convertQuoteToSalesOrder(id);
      if (res?.success) {
        notify(res.message || 'Quote converted to Sales Order.', 'success');
        loadSummary();
        if (res.data?.so_header_id) {
          openEditSalesOrder(Number(res.data.so_header_id));
        } else {
          setView('sales_orders');
        }
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to convert quote.', 'error');
    } finally {
      setBusyAction(false);
    }
  };

  const handleSaveSo = async (overrideStatus?: string) => {
    const validItems = soItems.filter((it) => it.description.trim() !== '');
    if (!soCustomerId) {
      notify('Please select a Customer / Pharmacy.', 'warning');
      return;
    }
    if (!validItems.length) {
      notify('Please add at least one product line item.', 'warning');
      return;
    }
    const soTotalCalc = validItems.reduce(
      (s, it) => s + (Number(it.qty) || 0) * (Number(it.unit_price) || 0) * (1 - (Number(it.discount_pct) || 0) / 100),
      0
    );
    const netSoTot = round2(soTotalCalc * (1 - (Number(soDiscRate) || 0) / 100));
    const soCreditPrev = computeCreditPlanPreview(soAvailableCredits, netSoTot, soCreditPlan);
    setBusyAction(true);
    try {
      const res = await erpService.saveSalesOrder({
        so_header_id: soHeaderId,
        customer_id: Number(soCustomerId),
        recipient_contact: soRecipient,
        address: soAddress,
        po_number: soPoNum,
        order_date: soOrderDate,
        delivery_date: soDelivDate,
        payment_terms: soTerms,
        status: overrideStatus || soStatus,
        discount_rate: soDiscRate,
        document_note: soDocNote,
        attachment_file: soAttachFile,
        credit_choice: soCreditPlan.mode,
        planned_credit_amount: soCreditPlan.mode === 'use' ? soCreditPrev.appliedAmount : 0,
        credit_plan:
          soCreditPlan.mode === 'use'
            ? { ...soCreditPlan, requested_amount: soCreditPrev.appliedAmount }
            : { mode: soCreditPlan.mode, allocation: 'auto', requested_amount: 0, items: [] },
        items: validItems,
      });
      if (res?.success) {
        notify(
          overrideStatus === 'Pending Verification'
            ? 'Sales Order submitted for Admin Sales verification.'
            : res.message || 'Sales Order saved.',
          'success'
        );
        loadSummary();
        setView('sales_orders');
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to save sales order.', 'error');
    } finally {
      setBusyAction(false);
    }
  };

  const handleSubmitSoForVerification = async (id: number) => {
    setBusyAction(true);
    try {
      const res = await erpService.submitSalesOrder(id);
      if (res?.success) {
        notify(res.message || 'Sales Order submitted for verification.', 'success');
        loadSummary();
        loadSalesOrders();
        if (view === 'new_sales_order' && res.data) {
          setSoStatus(res.data.status || 'Pending Verification');
          setSoSubmittedByName(res.data.submitted_by_name || '');
          setSoSubmittedAt(res.data.submitted_at || '');
          if (isAgent) setSoLocked(true);
        }
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to submit sales order.', 'error');
    } finally {
      setBusyAction(false);
    }
  };

  const handleVerifySoDecision = async (decision: 'verify' | 'request_changes') => {
    if (!verifyModal.so) return;
    setBusyAction(true);
    try {
      const res = await erpService.verifySalesOrder(Number(verifyModal.so.so_header_id), decision, verifyNotes);
      if (res?.success) {
        notify(res.message || 'Sales Order updated.', 'success');
        setVerifyModal({ open: false, so: null });
        setVerifyNotes('');
        loadSummary();
        loadSalesOrders();
        if (view === 'new_sales_order' && res.data) {
          setSoStatus(res.data.status);
          setSoVerifiedByName(res.data.verified_by_name || '');
          setSoVerifiedAt(res.data.verified_at || '');
          setSoVerificationNotes(res.data.verification_notes || '');
        }
      }
    } catch (err: any) {
      notify(err?.message || 'Verification action failed.', 'error');
    } finally {
      setBusyAction(false);
    }
  };

  const handleSaveInvoice = async () => {
    if (!canVerifyPaid && (invStatus === 'Paid' || invOriginalStatus === 'Paid')) {
      notify('Only Accounting and Admin can mark, verify, or modify a Paid invoice.', 'warning');
      return;
    }
    if (!invCustomerId) {
      notify('Please select a Customer.', 'warning');
      return;
    }
    const validItems = invItems.filter((it) => it.description.trim() !== '');
    if (!validItems.length) {
      notify('Please add at least one line item.', 'warning');
      return;
    }
    setBusyAction(true);
    try {
      const res = await erpService.saveInvoice({
        erp_invoice_id: invId,
        customer_id: Number(invCustomerId),
        invoice_date: invDate,
        due_date: invDueDate,
        payment_terms: invTerms,
        status: invStatus,
        is_verified: invStatus === 'Draft' ? 0 : (invIsVerified ? 1 : 0),
        discount_rate: invDiscRate,
        document_note: invDocNote,
        items: validItems,
      });
      if (res?.success) {
        notify(res.message || 'Invoice saved.', 'success');
        loadSummary();
        setView('invoices');
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to save invoice.', 'error');
    } finally {
      setBusyAction(false);
    }
  };

  const handleVerifyInvoicePaid = async () => {
    if (!canVerifyPaid || verifyPaidModal.invoiceId <= 0) {
      notify('Only Accounting and Admin can verify an invoice as Paid.', 'warning');
      return;
    }
    setBusyAction(true);
    try {
      const targetId = verifyPaidModal.invoiceId;
      const res = await erpService.verifyInvoicePaid(targetId, verifyPaidMethod, verifyPaidNotes);
      if (res?.success) {
        notify(res.message || 'Invoice payment verified as Paid.', 'success');
        setVerifyPaidModal({ open: false, invoiceId: 0, invoiceNo: '', totalAmount: 0, balanceDue: 0 });
        setVerifyPaidMethod('Verified Paid');
        setVerifyPaidNotes('');
        loadSummary();
        if (view === 'edit_invoice' && invId === targetId) {
          await openInvoiceDetail(targetId, false);
        } else {
          loadInvoices();
        }
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to verify invoice payment.', 'error');
    } finally {
      setBusyAction(false);
    }
  };

  const handleSavePo = async () => {
    const validItems = poItems.filter((it) => it.description.trim() !== '');
    if (!poVendorId) {
      notify('Please select a Vendor.', 'warning');
      return;
    }
    if (!validItems.length) {
      notify('Please add at least one product line item.', 'warning');
      return;
    }
    setBusyAction(true);
    try {
      const res = await erpService.savePurchaseOrder({
        po_id: poId,
        vendor_id: Number(poVendorId),
        recipient_contact: poRecipient,
        ref_number: poRefNum,
        po_date: poDate,
        payment_terms: poTerms,
        discount_rate: poDiscRate,
        document_note: poDocNote,
        attachment_file: poAttachFile,
        items: validItems,
      });
      if (res?.success) {
        notify(res.message || 'Purchase Order saved.', 'success');
        loadSummary();
        setView('purchase_orders');
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to save purchase order.', 'error');
    } finally {
      setBusyAction(false);
    }
  };

  const handleReceivePo = async () => {
    if (!recSupInv.trim()) {
      notify('Supplier Invoice / Ref # is required.', 'warning');
      return;
    }
    setBusyAction(true);
    try {
      const res = await erpService.receivePoToNote({
        po_id: receiveModal.poId,
        supplier_invoice_no: recSupInv.trim(),
        receive_date: recDate,
        notes: recNotes.trim(),
      });
      if (res?.success) {
        notify(res.message || 'Receiving Note created.', 'success');
        setReceiveModal({ open: false, poId: 0, poCode: '' });
        loadSummary();
        loadPurchaseOrders();
      }
    } catch (err: any) {
      notify(err?.message || 'Failed to receive PO.', 'error');
    } finally {
      setBusyAction(false);
    }
  };

  const handleMarkRnBilled = async (rnId: number) => {
    setBusyAction(true);
    try {
      const res = await erpService.markRnBilled(rnId);
      if (res?.success) {
        notify(res.message || 'Marked Billed.', 'success');
        loadSummary();
        loadReceivingNotes();
      }
    } catch (err: any) {
      notify(err?.message || 'Failed to mark Billed.', 'error');
    } finally {
      setBusyAction(false);
    }
  };

  const combinedCmdList = [
    ...cmdData.actions.map((a) => ({ kind: 'action', ...a })),
    ...cmdData.records.map((r) => ({ kind: 'record', ...r })),
  ];

  const executeCommand = (item: any) => {
    setCmdOpen(false);
    if (!item) return;
    if (item.kind === 'record') {
      if (item.type === 'customer') setCustModal({ open: true, id: item.id });
      else if (item.type === 'quote') openEditQuote(item.id);
      else if (item.type === 'sales_order') openEditSalesOrder(item.id);
      else if (item.type === 'purchase_order') openEditPurchaseOrder(item.id);
      return;
    }
    if (item.type === 'view') {
      if (item.target === 'new_sales_order') openNewSalesOrder();
      else if (item.target === 'new_quote') openNewQuote();
      else if (item.target === 'new_purchase_order') openNewPurchaseOrder();
      else setView(item.target);
    } else if (item.type === 'modal') {
      if (item.target === 'new_customer_modal') setCustModal({ open: true, id: 0 });
      else if (item.target === 'new_vendor_modal') setVndModal({ open: true, vendor: null });
      else if (item.target === 'new_product_modal') setProdModalOpen(true);
      else if (item.target === 'convert_so_modal') {
        loadCustomers('', 'All');
        setConvertModalOpen(true);
      }
    } else if (item.type === 'link') {
      if (String(item.id).includes('tracker')) navigate('/trackers');
      else if (String(item.id).includes('aging')) navigate('/aging');
      else if (String(item.id).includes('credit')) navigate('/credit-memos');
      else if (String(item.id).includes('user')) navigate('/users');
    }
  };

  type NavItemDef = {
    key: ErpView;
    label: string;
    hide?: boolean;
    icon: React.ReactNode;
    count?: number;
    matches?: ErpView[];
  };
  type NavGroupDef = {
    key: string;
    label: string;
    hide?: boolean;
    icon: React.ReactNode;
    directView?: ErpView;
    items: NavItemDef[];
  };

  const navGroups: NavGroupDef[] = [
    {
      key: 'home',
      label: 'Home',
      icon: <LayoutGrid />,
      directView: 'hub',
      items: [{ key: 'hub', label: 'Home', icon: <LayoutGrid />, matches: ['hub'] }],
    },
    {
      key: 'sales',
      label: 'Sales',
      icon: <TrendingUp />,
      items: [
        { key: 'customers', label: 'Customers', icon: <Users />, count: summary?.customers_count },
        { key: 'quotes', label: 'Quotes', icon: <FileText />, count: summary?.open_quotes_count, matches: ['quotes', 'new_quote'] },
        { key: 'sales_orders', label: 'Sales Orders', icon: <FileSpreadsheet />, count: summary?.open_so_count, matches: ['sales_orders', 'new_sales_order'] },
      ],
    },
    {
      key: 'billing',
      label: 'Billing & AR',
      icon: <PieChart />,
      items: [
        { key: 'invoices', label: 'Invoices', icon: <PieChart />, count: summary?.unpaid_inv_count, matches: ['invoices', 'edit_invoice'] },
        { key: 'customer_statement', label: 'Statement', icon: <BookOpen /> },
        { key: 'credit_memos', label: 'Credit Memos', hide: !canConvert, icon: <Wallet />, count: summary?.open_credit_memos_count },
      ],
    },
    {
      key: 'purchasing',
      label: 'Purchasing',
      hide: !canPurchasing,
      icon: <Package />,
      items: [
        { key: 'purchase_orders', label: 'Purchase Orders', icon: <Receipt />, count: summary?.open_po_count, matches: ['purchase_orders', 'new_purchase_order'] },
        { key: 'receiving_notes', label: 'Receiving Notes', icon: <Package />, count: summary?.pending_rn_count },
        { key: 'payable_report', label: 'Payables', icon: <DollarSign />, count: summary?.unpaid_payables_count },
        { key: 'vendors', label: 'Vendors', icon: <Building2 />, count: vendors.length > 0 ? vendors.length : undefined },
      ],
    },
    {
      key: 'financials',
      label: 'Financials',
      hide: !canAccounting,
      icon: <BarChart3 />,
      items: [
        { key: 'payment_breakdown', label: 'Payments Breakdown', icon: <CreditCard /> },
        { key: 'income_breakdown', label: 'Income Breakdown', icon: <TrendingUp /> },
        { key: 'accounting_setup', label: 'Expenses & Cash', icon: <Landmark /> },
        { key: 'profit_loss', label: 'P&L', icon: <BarChart3 /> },
        { key: 'cash_flow', label: 'Cash Flow', icon: <Landmark /> },
        { key: 'balance_sheet', label: 'Balance Sheet', icon: <Scale /> },
      ],
    },
  ];

  const visibleNavGroups = navGroups
    .filter((g) => !g.hide)
    .map((g) => ({ ...g, items: g.items.filter((item) => !item.hide) }))
    .filter((g) => g.items.length > 0);

  const isNavItemActive = (item: NavItemDef) =>
    view === item.key || (item.matches ? item.matches.includes(view) : false);

  const renderCommandSearch = () => (
    <div className="erp-cmd-wrap">
      <div className="erp-cmd-box">
        <Search className="erp-cmd-icon" />
        <input
          type="text"
          value={cmdQuery}
          onFocus={() => {
            setCmdOpen(true);
            setOpenNavGroup(null);
            setNewDropdownOpen(false);
          }}
          onBlur={() => window.setTimeout(() => setCmdOpen(false), 180)}
          onChange={(e) => {
            setCmdQuery(e.target.value);
            setCmdOpen(true);
          }}
          onKeyDown={(e) => {
            if (!cmdOpen || !combinedCmdList.length) return;
            if (e.key === 'ArrowDown') {
              e.preventDefault();
              setCmdIdx((i) => (i + 1) % combinedCmdList.length);
            } else if (e.key === 'ArrowUp') {
              e.preventDefault();
              setCmdIdx((i) => (i - 1 + combinedCmdList.length) % combinedCmdList.length);
            } else if (e.key === 'Enter') {
              e.preventDefault();
              executeCommand(combinedCmdList[cmdIdx >= 0 ? cmdIdx : 0]);
            } else if (e.key === 'Escape') {
              setCmdOpen(false);
            }
          }}
          placeholder={canPurchasing
            ? 'Search customers, quotes, orders, POs, or actions...'
            : 'Search customers, quotes, orders, or actions...'}
          className="erp-cmd-input"
        />
        {cmdQuery && (
          <button
            type="button"
            onMouseDown={(e) => {
              e.preventDefault();
              setCmdQuery('');
              setCmdIdx(-1);
            }}
            className="erp-cmd-clear"
            aria-label="Clear command search"
          >
            <X className="w-3.5 h-3.5" />
          </button>
        )}
      </div>

      {cmdOpen && (
        <div className="erp-cmd-dropdown erp-scroll-thin">
          {cmdData.actions.length > 0 && (
            <>
              <div className="erp-cmd-section cust-allow-upper">Actions</div>
              {cmdData.actions.map((a, idx) => (
                <div
                  key={a.id}
                  onMouseDown={() => executeCommand({ kind: 'action', ...a })}
                  className={`erp-cmd-item ${cmdIdx === idx ? 'erp-cmd-item--active' : ''}`}
                >
                  <span className="erp-cmd-item__title">{a.label}</span>
                  <span className="erp-cmd-item__meta">{a.category}</span>
                </div>
              ))}
            </>
          )}
          {cmdData.records.length > 0 && (
            <>
              <div className="erp-cmd-section cust-allow-upper">Records</div>
              {cmdData.records.map((r, rIdx) => {
                const flatIdx = cmdData.actions.length + rIdx;
                return (
                  <div
                    key={`${r.type}-${r.id}`}
                    onMouseDown={() => executeCommand({ kind: 'record', ...r })}
                    className={`erp-cmd-item ${cmdIdx === flatIdx ? 'erp-cmd-item--active' : ''}`}
                  >
                    <span className="erp-cmd-item__title">{r.label}</span>
                    <span className="erp-cmd-item__meta">{r.sub}</span>
                  </div>
                );
              })}
            </>
          )}
          {!combinedCmdList.length && (
            <div className="erp-cmd-empty">No matching commands or records.</div>
          )}
        </div>
      )}
    </div>
  );

  const renderNewDropdown = () => (
    <div className="erp-new-dropdown-wrap relative">
      <button
        type="button"
        onClick={() => {
          setOpenNavGroup(null);
          setNewDropdownOpen((v) => !v);
        }}
        aria-haspopup="menu"
        aria-expanded={newDropdownOpen}
        className="cust-btn cust-btn--primary erp-new-btn"
      >
        <Plus className="w-4 h-4" />
        <span>New</span>
        <ChevronDown className={`w-3.5 h-3.5 erp-nav-chevron ${newDropdownOpen ? 'erp-nav-chevron--open' : ''}`} />
      </button>
      {newDropdownOpen && (
        <div className="erp-new-dropdown" role="menu" aria-label="Create new ERP record">
          <button
            type="button"
            role="menuitem"
            onClick={() => {
              setNewDropdownOpen(false);
              setCustModal({ open: true, id: 0 });
            }}
            className="erp-nav-dropdown__item"
          >
            <Plus className="w-4 h-4 shrink-0 text-slate-400 dark:text-slate-500" />
            <span className="erp-nav-dropdown__label">New Customer / Lead</span>
          </button>
          {canEditQuotes && (
            <button
              type="button"
              role="menuitem"
              onClick={() => {
                setNewDropdownOpen(false);
                openNewQuote();
              }}
              className="erp-nav-dropdown__item"
            >
              <Plus className="w-4 h-4 shrink-0 text-slate-400 dark:text-slate-500" />
              <span className="erp-nav-dropdown__label">New Quote</span>
            </button>
          )}
          <button
            type="button"
            role="menuitem"
            onClick={() => {
              setNewDropdownOpen(false);
              openNewSalesOrder();
            }}
            className="erp-nav-dropdown__item"
          >
            <Plus className="w-4 h-4 shrink-0 text-slate-400 dark:text-slate-500" />
            <span className="erp-nav-dropdown__label">New Sales Order</span>
          </button>
          {canPurchasing && (
            <button
              type="button"
              role="menuitem"
              onClick={() => {
                setNewDropdownOpen(false);
                openNewPurchaseOrder();
              }}
              className="erp-nav-dropdown__item"
            >
              <Plus className="w-4 h-4 shrink-0 text-slate-400 dark:text-slate-500" />
              <span className="erp-nav-dropdown__label">New Purchase Order</span>
            </button>
          )}
        </div>
      )}
    </div>
  );

  // Derived paginated slices for each table view
  const quotePaged = paginateItems(quoteList, quotePage);
  const soPaged = paginateItems(soList, soPage);
  const invRows = invData.rows || [];
  const invPaged = paginateItems(invRows, invPage);
  const poPaged = paginateItems(poList, poPage);
  const rnPaged = paginateItems(rnList, rnPage);
  const custPaged = paginateItems(customers, custPage);
  const vndPaged = paginateItems(vendors, vndPage);

  return (
    <div className="cust-page erp-page">
      <div className="cust-inner">
        {(summary?.schema_ready === false || summary?.v2_schema_ready === false) && (
          <div className="cust-info-banner erp-schema-banner" role="alert">
            <AlertTriangle className="w-5 h-5 shrink-0" />
            <span>
              {summary?.schema_ready === false
                ? <>ERP schema migration (<code className="cust-mono">001_audit_and_oneup_erp.sql</code>) has not been executed yet in MySQL.</>
                : <>OneUp ERP v2 migration (<code className="cust-mono">003_admin_sales_quotes_verification.sql</code>) has not been executed yet in MySQL — Quotes, SO verification audit, and Invoice line-item editing require it.</>
              }
            </span>
          </div>
        )}

        {/* Responsive fallback bar shown only when topbar slot items collapse at <1180px */}
        <div className="erp-mobile-bar">
          <div className="erp-mobile-bar__nav">
            <select
              aria-label="Select ERP module"
              value={
                visibleNavGroups
                  .flatMap((g) => g.items)
                  .find((item) => isNavItemActive(item))?.key || 'hub'
              }
              onChange={(e) => setView(e.target.value as ErpView)}
              className="erp-mobile-select"
            >
              {visibleNavGroups.map((g) =>
                g.directView ? (
                  <option key={g.key} value={g.directView}>
                    {g.label}
                  </option>
                ) : (
                  <optgroup key={g.key} label={g.label}>
                    {g.items.map((item) => (
                      <option key={item.key} value={item.key}>
                        {item.label}{item.count !== undefined ? ` (${item.count})` : ''}
                      </option>
                    ))}
                  </optgroup>
                )
              )}
            </select>
          </div>
          <div className="erp-mobile-bar__search">
            <div className="erp-topbar-search erp-topbar-search--inline">
              {renderCommandSearch()}
            </div>
          </div>
          <div className="erp-mobile-bar__new">
            {renderNewDropdown()}
          </div>
        </div>

        {/* Grouped ERP navigation, command search, and + New rendered in global top header */}
        {topbarSlot && createPortal(
          <div className="erp-page erp-topbar">
            <div className="erp-topbar-tabs">
              <nav className="cust-tabs erp-nav-tabs" aria-label="OneUp ERP Modules">
                {visibleNavGroups.map((g) => {
                  const activeItem = g.items.find((item) => isNavItemActive(item));
                  const isActive = Boolean(activeItem);
                  const isOpen = openNavGroup === g.key;

                  if (g.directView) {
                    const targetView = g.directView;
                    return (
                      <button
                        key={g.key}
                        type="button"
                        onClick={() => {
                          setOpenNavGroup(null);
                          setNewDropdownOpen(false);
                          setView(targetView);
                        }}
                        className={`cust-tab ${isActive ? 'cust-tab--active' : ''}`}
                      >
                        {g.icon}
                        <span>{g.label}</span>
                      </button>
                    );
                  }

                  return (
                    <div key={g.key} className="erp-nav-group-wrap">
                      <button
                        type="button"
                        aria-haspopup="menu"
                        aria-expanded={isOpen}
                        onClick={() => {
                          setNewDropdownOpen(false);
                          setOpenNavGroup((prev) => (prev === g.key ? null : g.key));
                        }}
                        className={`cust-tab erp-nav-group-btn ${isActive ? 'cust-tab--active' : ''}`}
                      >
                        {g.icon}
                        <span className="erp-nav-group-label">
                          {g.label}
                          {activeItem && (
                            <span className="erp-nav-group-sub"> · {activeItem.label}</span>
                          )}
                        </span>
                        <ChevronDown className={`erp-nav-chevron ${isOpen ? 'erp-nav-chevron--open' : ''}`} />
                      </button>

                      {isOpen && (
                        <div className="erp-nav-dropdown" role="menu" aria-label={`${g.label} views`}>
                          {g.items.map((item) => {
                            const itemActive = isNavItemActive(item);
                            return (
                              <button
                                key={item.key}
                                type="button"
                                role="menuitem"
                                onClick={() => {
                                  setOpenNavGroup(null);
                                  setView(item.key);
                                }}
                                className={`erp-nav-dropdown__item ${itemActive ? 'erp-nav-dropdown__item--active' : ''}`}
                              >
                                <span className="erp-nav-dropdown__icon">{item.icon}</span>
                                <span className="erp-nav-dropdown__label">{item.label}</span>
                                {item.count !== undefined && (
                                  <span className="erp-nav-dropdown__count">{item.count}</span>
                                )}
                                {itemActive && (
                                  <CheckCircle2 className="erp-nav-dropdown__check" />
                                )}
                              </button>
                            );
                          })}
                        </div>
                      )}
                    </div>
                  );
                })}
              </nav>
            </div>
            <div className="erp-topbar-actions">
              <div className="erp-topbar-search">
                {renderCommandSearch()}
              </div>
              {renderNewDropdown()}
            </div>
          </div>,
          topbarSlot
        )}

        {/* VIEW: HUB LAUNCHER */}
        {view === 'hub' && (
          <div className="erp-hub-stack">
            {/* Live Pipeline KPI Tiles */}
            <div className="cust-stat-grid erp-kpi-grid">
              <button
                type="button"
                onClick={() => setView('customers')}
                className="cust-stat cust-stat--teal erp-stat-btn"
              >
                <span className="cust-stat__icon"><Users /></span>
                <div className="min-w-0">
                  <div className="cust-stat__label">Customers &amp; Leads</div>
                  <div className="cust-stat__value">{summary?.customers_count ?? 0}</div>
                  <div className="cust-stat__hint">Active directory &amp; lead accounts</div>
                </div>
              </button>

              <button
                type="button"
                onClick={() => setView('quotes')}
                className="cust-stat cust-stat--blue erp-stat-btn"
              >
                <span className="cust-stat__icon"><FileText /></span>
                <div className="min-w-0">
                  <div className="cust-stat__label">Open Quotes</div>
                  <div className="cust-stat__value">{summary?.open_quotes_count ?? 0}</div>
                  <div className="cust-stat__hint">{canEditQuotes ? 'Draft & sent quotes' : 'View customer quotes'}</div>
                </div>
              </button>

              <button
                type="button"
                onClick={() => setView('sales_orders')}
                className="cust-stat cust-stat--blue erp-stat-btn"
              >
                <span className="cust-stat__icon"><FileSpreadsheet /></span>
                <div className="min-w-0">
                  <div className="cust-stat__label">Open Sales Orders</div>
                  <div className="cust-stat__value">{summary?.open_so_count ?? 0}</div>
                  <div className="cust-stat__hint">
                    {(summary?.pending_verification_count ?? 0) > 0
                      ? `${summary.pending_verification_count} pending verification`
                      : 'Open, submitted & verified orders'}
                  </div>
                </div>
              </button>

              {canPurchasing && (
                <button
                  type="button"
                  onClick={() => setView('purchase_orders')}
                  className="cust-stat cust-stat--amber erp-stat-btn"
                >
                  <span className="cust-stat__icon"><Receipt /></span>
                  <div className="min-w-0">
                    <div className="cust-stat__label">Open Purchase Orders</div>
                    <div className="cust-stat__value">{summary?.open_po_count ?? 0}</div>
                    <div className="cust-stat__hint">Awaiting vendor delivery</div>
                  </div>
                </button>
              )}

              {canPurchasing && (
                <button
                  type="button"
                  onClick={() => setView('receiving_notes')}
                  className="cust-stat cust-stat--rose erp-stat-btn"
                >
                  <span className="cust-stat__icon"><Package /></span>
                  <div className="min-w-0">
                    <div className="cust-stat__label">Pending Receiving</div>
                    <div className="cust-stat__value">{summary?.pending_rn_count ?? 0}</div>
                    <div className="cust-stat__hint">Receiving notes to bill</div>
                  </div>
                </button>
              )}

              <button
                type="button"
                onClick={() => setView('invoices')}
                className="cust-stat cust-stat--violet erp-stat-btn"
              >
                <span className="cust-stat__icon"><PieChart /></span>
                <div className="min-w-0">
                  <div className="cust-stat__label">{isAgent ? 'Verified Invoices' : 'Unpaid Invoices'}</div>
                  <div className="cust-stat__value">{summary?.unpaid_inv_count ?? 0}</div>
                  <div className="cust-stat__hint">{isAgent ? 'Verified customer invoices' : 'Accounting receivables'}</div>
                </div>
              </button>
            </div>

            {/* Unified ERP Modules & Quick Actions Card */}
            <section className="cust-card">
              <div className="cust-card-head">
                <div className="cust-card-head__left">
                  <span className="cust-card-icon cust-card-icon--pink"><LayoutGrid /></span>
                  <div>
                    <h2 className="cust-card-title">ERP Modules &amp; Quick Actions</h2>
                    <p className="cust-card-sub">Open a core ERP workspace or jump straight to creating a record</p>
                  </div>
                </div>
                <div className="cust-card-head__right">
                  {canPurchasing && (
                    <>
                      <button
                        type="button"
                        onClick={() => setVndModal({ open: true, vendor: null })}
                        className="cust-btn cust-btn--secondary cust-btn--sm"
                      >
                        <Plus />
                        <span>New Vendor</span>
                      </button>
                      <button
                        type="button"
                        onClick={() => setProdModalOpen(true)}
                        className="cust-btn cust-btn--secondary cust-btn--sm"
                      >
                        <Plus />
                        <span>New Product</span>
                      </button>
                    </>
                  )}
                  {canConvert && (
                    <button
                      type="button"
                      onClick={() => {
                        loadCustomers('', 'All');
                        setConvertModalOpen(true);
                      }}
                      className="cust-btn cust-btn--secondary cust-btn--sm"
                    >
                      <RefreshCw />
                      <span>Convert SO</span>
                    </button>
                  )}
                  <span className="cust-count-pill cust-count-pill--teal">{canPurchasing ? '9 Modules' : '5 Modules'}</span>
                </div>
              </div>

              <div className="cust-card-body">
                <div className="erp-apps-grid">
                  <div className="erp-app-tile erp-app-tile--green">
                    <button type="button" onClick={() => setView('customers')} className="erp-app-tile__main">
                      <div className="erp-app-tile__top">
                        <span className="erp-app-tile__icon"><MessageSquare /></span>
                        <span className="erp-app-tile__badge">{summary?.customers_count ?? 0}</span>
                      </div>
                      <div className="erp-app-tile__body">
                        <h3 className="erp-app-tile__title">Opportunities</h3>
                        <p className="erp-app-tile__desc">Leads, pharmacies &amp; customer profiles</p>
                      </div>
                    </button>
                    <div className="erp-app-tile__footer">
                      <span className="erp-app-tile__open">Open directory →</span>
                      <button
                        type="button"
                        onClick={() => setCustModal({ open: true, id: 0 })}
                        className="erp-app-tile__quick"
                      >
                        <Plus /> New Customer
                      </button>
                    </div>
                  </div>

                  <div className="erp-app-tile erp-app-tile--teal">
                    <button type="button" onClick={() => setView('quotes')} className="erp-app-tile__main">
                      <div className="erp-app-tile__top">
                        <span className="erp-app-tile__icon"><FileText /></span>
                        <span className="erp-app-tile__badge">{summary?.open_quotes_count ?? 0}</span>
                      </div>
                      <div className="erp-app-tile__body">
                        <h3 className="erp-app-tile__title">Quotes</h3>
                        <p className="erp-app-tile__desc">
                          {canEditQuotes ? 'Create, edit & convert customer quotes' : 'Read-only customer price quotes'}
                        </p>
                      </div>
                    </button>
                    <div className="erp-app-tile__footer">
                      <span className="erp-app-tile__open">Open quotes →</span>
                      {canEditQuotes && (
                        <button type="button" onClick={() => openNewQuote()} className="erp-app-tile__quick">
                          <Plus /> New Quote
                        </button>
                      )}
                    </div>
                  </div>

                  <div className="erp-app-tile erp-app-tile--sky">
                    <button type="button" onClick={() => setView('sales_orders')} className="erp-app-tile__main">
                      <div className="erp-app-tile__top">
                        <span className="erp-app-tile__icon"><FileSpreadsheet /></span>
                        <span className="erp-app-tile__badge">{summary?.open_so_count ?? 0}</span>
                      </div>
                      <div className="erp-app-tile__body">
                        <h3 className="erp-app-tile__title">Sales Orders</h3>
                        <p className="erp-app-tile__desc">Sales orders, verification &amp; PDF export</p>
                      </div>
                    </button>
                    <div className="erp-app-tile__footer">
                      <span className="erp-app-tile__open">Open orders →</span>
                      <button type="button" onClick={() => openNewSalesOrder()} className="erp-app-tile__quick">
                        <Plus /> New SO
                      </button>
                    </div>
                  </div>

                  {canPurchasing && (
                    <div className="erp-app-tile erp-app-tile--amber">
                      <button type="button" onClick={() => setView('purchase_orders')} className="erp-app-tile__main">
                        <div className="erp-app-tile__top">
                          <span className="erp-app-tile__icon"><Receipt /></span>
                          <span className="erp-app-tile__badge">{summary?.open_po_count ?? 0}</span>
                        </div>
                        <div className="erp-app-tile__body">
                          <h3 className="erp-app-tile__title">Purchasing</h3>
                          <p className="erp-app-tile__desc">Vendor purchase orders &amp; zone pricing</p>
                        </div>
                      </button>
                      <div className="erp-app-tile__footer">
                        <span className="erp-app-tile__open">Open POs →</span>
                        <button type="button" onClick={() => openNewPurchaseOrder()} className="erp-app-tile__quick">
                          <Plus /> New PO
                        </button>
                      </div>
                    </div>
                  )}

                  {canPurchasing && (
                    <div className="erp-app-tile erp-app-tile--amber">
                      <button type="button" onClick={() => setView('receiving_notes')} className="erp-app-tile__main">
                        <div className="erp-app-tile__top">
                          <span className="erp-app-tile__icon"><Package /></span>
                          <span className="erp-app-tile__badge">{summary?.pending_rn_count ?? 0}</span>
                        </div>
                        <div className="erp-app-tile__body">
                          <h3 className="erp-app-tile__title">Inventory</h3>
                          <p className="erp-app-tile__desc">Receiving notes &amp; supplier billing</p>
                        </div>
                      </button>
                      <div className="erp-app-tile__footer">
                        <span className="erp-app-tile__open">Open receiving →</span>
                        <button type="button" onClick={() => setView('vendors')} className="erp-app-tile__quick">
                          Vendors
                        </button>
                      </div>
                    </div>
                  )}

                  <div className="erp-app-tile erp-app-tile--violet">
                    <button type="button" onClick={() => setView('invoices')} className="erp-app-tile__main">
                      <div className="erp-app-tile__top">
                        <span className="erp-app-tile__icon"><PieChart /></span>
                        <span className="erp-app-tile__badge">{summary?.unpaid_inv_count ?? 0}</span>
                      </div>
                      <div className="erp-app-tile__body">
                        <h3 className="erp-app-tile__title">Accounting</h3>
                        <p className="erp-app-tile__desc">
                          {isAgent ? 'Verified customer invoices (read-only)' : 'Customer invoices & SO conversions'}
                        </p>
                      </div>
                    </button>
                    <div className="erp-app-tile__footer">
                      <span className="erp-app-tile__open">Open invoices →</span>
                      {canConvert && (
                        <button
                          type="button"
                          onClick={() => {
                            loadCustomers('', 'All');
                            setConvertModalOpen(true);
                          }}
                          className="erp-app-tile__quick"
                        >
                          <RefreshCw /> Convert SO
                        </button>
                      )}
                    </div>
                  </div>

                  <div className="erp-app-tile erp-app-tile--rose">
                    <button type="button" onClick={() => navigate('/aging')} className="erp-app-tile__main">
                      <div className="erp-app-tile__top">
                        <span className="erp-app-tile__icon"><BookOpen /></span>
                      </div>
                      <div className="erp-app-tile__body">
                        <h3 className="erp-app-tile__title">Sales — Aging Report</h3>
                        <p className="erp-app-tile__desc">Unified AR aging buckets &amp; period close</p>
                      </div>
                    </button>
                    <div className="erp-app-tile__footer">
                      <span className="erp-app-tile__open">Open Aging Report →</span>
                    </div>
                  </div>

                  {canAccounting && (
                    <div className="erp-app-tile erp-app-tile--teal">
                      <button type="button" onClick={() => setView('payment_breakdown')} className="erp-app-tile__main">
                        <div className="erp-app-tile__top">
                          <span className="erp-app-tile__icon"><CreditCard /></span>
                        </div>
                        <div className="erp-app-tile__body">
                          <h3 className="erp-app-tile__title">Accounting Reports</h3>
                          <p className="erp-app-tile__desc">Payment &amp; Income breakdowns, P&amp;L, Cash Flow &amp; Balance Sheet</p>
                        </div>
                      </button>
                      <div className="erp-app-tile__footer">
                        <span className="erp-app-tile__open">Open financial reports →</span>
                      </div>
                    </div>
                  )}

                  {canPurchasing && (
                    <div className="erp-app-tile erp-app-tile--violet">
                      <button type="button" onClick={() => setView('payable_report')} className="erp-app-tile__main">
                        <div className="erp-app-tile__top">
                          <span className="erp-app-tile__icon"><DollarSign /></span>
                          <span className="erp-app-tile__badge">{summary?.unpaid_payables_count ?? 0}</span>
                        </div>
                        <div className="erp-app-tile__body">
                          <h3 className="erp-app-tile__title">Purchasing — Payable Report</h3>
                          <p className="erp-app-tile__desc">Vendor bills, due dates, AP aging &amp; paid status</p>
                        </div>
                      </button>
                      <div className="erp-app-tile__footer">
                        <span className="erp-app-tile__open">Open payable report →</span>
                      </div>
                    </div>
                  )}
                </div>
              </div>
            </section>
          </div>
        )}

        {/* VIEW: QUOTES LIST */}
        {view === 'quotes' && (
          <section className="cust-card">
            <div className="cust-card-head">
              <div className="cust-card-head__left">
                <span className="cust-card-icon cust-card-icon--teal"><FileText /></span>
                <div>
                  <h2 className="cust-card-title">Quotes</h2>
                  <p className="cust-card-sub">
                    {canEditQuotes
                      ? 'Prepare customer quotations and convert approved quotes into Sales Orders'
                      : 'Browse and inspect customer price quotations (read-only)'}
                  </p>
                </div>
                <span className="cust-count-pill cust-count-pill--teal">{quoteList.length} quotes</span>
              </div>
              <div className="cust-card-head__right">
                {canEditQuotes && (
                  <button type="button" onClick={() => openNewQuote()} className="cust-btn cust-btn--primary">
                    <Plus /> New Quote
                  </button>
                )}
              </div>
            </div>

            <div className="cust-toolbar">
              <div className="cust-search">
                <Search />
                <input
                  type="text"
                  placeholder="Search Quote#, Pharmacy, Sales Rep..."
                  value={quoteQ}
                  onChange={(e) => {
                    setQuoteQ(e.target.value);
                    setQuotePage(1);
                  }}
                  className="cust-input"
                />
              </div>
              <select
                value={quoteStatusFilter}
                onChange={(e) => {
                  setQuoteStatusFilter(e.target.value);
                  setQuotePage(1);
                }}
                className="cust-select"
              >
                <option value="All">All Statuses</option>
                <option value="Draft">Draft</option>
                <option value="Sent">Sent</option>
                <option value="Accepted">Accepted</option>
                <option value="Rejected">Rejected</option>
                <option value="Converted">Converted</option>
              </select>
            </div>

            <div className="cust-table-scroll">
              <table className="cust-table">
                <thead>
                  <tr className="cust-col-row">
                    <th>Quote #</th>
                    <th>Date</th>
                    <th>Expiry</th>
                    <th>Customer</th>
                    <th className="cust-right">Items</th>
                    <th className="cust-right">Total</th>
                    <th>Status</th>
                    <th>Sales Order</th>
                    <th className="cust-right">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {!quotePaged.pageItems.length ? (
                    <tr>
                      <td colSpan={9} className="cust-empty-cell">
                        <div className="cust-empty-box">No quotes found.</div>
                      </td>
                    </tr>
                  ) : (
                    quotePaged.pageItems.map((r, idx) => {
                      const canEditThisQuote = canEditQuotes && r.status !== 'Converted';
                      const canConvertThisQuote = canEditQuotes && r.status !== 'Converted' && r.status !== 'Rejected' && r.status !== 'Declined';
                      return (
                        <tr key={r.quote_id}>
                          <td><span className="cust-no-chip">{r.quote_code}</span></td>
                          <td><span className="cust-plain">{r.quote_date || '—'}</span></td>
                          <td><span className="cust-plain">{r.expiry_date || '—'}</span></td>
                          <td>
                            <div className="cust-pharm-cell">
                              <span className={`cust-avatar ${avatarToneClass(r.customer_id ?? idx)}`}>
                                {getInitials(r.customer_name)}
                              </span>
                              <span className="cust-pharm-name">{r.customer_name}</span>
                            </div>
                          </td>
                          <td className="cust-right cust-num">{r.item_count}</td>
                          <td className="cust-right cust-num">
                            <div>{fmtMoney(r.total_amount)}</div>
                            {r.credit_choice === 'use' && Number(r.planned_credit_amount || 0) > 0.004 && (
                              <div className="text-[11px] font-semibold text-emerald-700 dark:text-emerald-300">
                                Planned CM: -{fmtMoney(r.planned_credit_amount)}
                              </div>
                            )}
                            {r.credit_choice === 'none' && r.status !== 'Converted' && r.status !== 'Cancelled' && (
                              <div className="text-[11px] text-slate-500 dark:text-slate-400">
                                Save CM for later
                              </div>
                            )}
                          </td>
                          <td>
                            <StatusBadge status={r.status} />
                            {r.cancel_request_status === 'Pending' && (
                              <div className="cust-sub text-rose-600 dark:text-rose-400 font-semibold">
                                Cancel Requested
                              </div>
                            )}
                          </td>
                          <td>
                            {r.converted_so_code ? (
                              <span className="cust-no-chip">{r.converted_so_code}</span>
                            ) : (
                              <span className="cust-empty-dash">—</span>
                            )}
                          </td>
                          <td className="cust-right">
                            <div className="cust-row-actions">
                              <button
                                type="button"
                                onClick={() => openEditQuote(r.quote_id)}
                                className="cust-icon-btn"
                                title={canEditThisQuote ? 'Edit Quote' : 'View Quote'}
                                aria-label={canEditThisQuote ? 'Edit' : 'View'}
                              >
                                {canEditThisQuote ? <Pencil /> : <Eye />}
                              </button>
                              {canConvertThisQuote && (
                                <button
                                  type="button"
                                  disabled={busyAction}
                                  onClick={() => handleConvertQuoteToSo(r.quote_id)}
                                  className="cust-icon-btn cust-icon-btn--teal erp-icon-btn--teal-rest"
                                  title="Convert Quote to Sales Order"
                                  aria-label="Convert to Sales Order"
                                >
                                  <FilePlus2 />
                                </button>
                              )}
                              <button
                                type="button"
                                onClick={() => setDocViewer({ open: true, docType: 'quote', docId: r.quote_id })}
                                className="cust-icon-btn"
                                title="View Quote PDF"
                                aria-label="View Quote PDF"
                              >
                                <FileText />
                              </button>
                              <a
                                href={erpService.documentPdfUrl('quote', r.quote_id, true)}
                                download
                                className="cust-icon-btn cust-icon-btn--teal"
                                title="Download Quote PDF"
                                aria-label="Download Quote PDF"
                              >
                                <FileDown />
                              </a>
                            </div>
                          </td>
                        </tr>
                      );
                    })
                  )}
                </tbody>
              </table>
            </div>
            <Pagination page={quotePaged.safePage} limit={ERP_PAGE_SIZE} total={quoteList.length} onPageChange={setQuotePage} />
          </section>
        )}

        {/* VIEW: NEW / EDIT / VIEW QUOTE */}
        {view === 'new_quote' && (() => {
          const quoteLocked = !canEditQuotes || quoteStatus === 'Converted';
          return (
            <section className="cust-card">
              <div className="cust-card-head">
                <div className="cust-card-head__left">
                  <span className="cust-card-icon cust-card-icon--teal"><FileText /></span>
                  <div>
                    <h2 className="cust-card-title">
                      {quoteId > 0 ? `Quote ${quoteCode}` : 'New Quote'}
                    </h2>
                    <p className="cust-card-sub">
                      {canEditQuotes
                        ? 'Customer quotation pricing, expiry schedule, line items & Sales Order conversion'
                        : 'Read-only view of customer quotation pricing & line items'}
                    </p>
                  </div>
                  <span className="cust-no-chip">{quoteCode}</span>
                  <StatusBadge status={quoteStatus} />
                  {quoteConvertedSoNo && <span className="cust-no-chip">SO: {quoteConvertedSoNo}</span>}
                </div>
                <div className="cust-card-head__right">
                  {quoteId > 0 && (
                    <>
                      <button
                        type="button"
                        onClick={() => setDocViewer({ open: true, docType: 'quote', docId: quoteId })}
                        className="cust-btn cust-btn--secondary"
                      >
                        <FileText /> View PDF
                      </button>
                      <a
                        href={erpService.documentPdfUrl('quote', quoteId, true)}
                        download
                        className="cust-btn cust-btn--export"
                      >
                        <FileDown /> Download PDF
                      </a>
                    </>
                  )}
                  {canEditQuotes && quoteId > 0 && quoteStatus !== 'Converted' && quoteStatus !== 'Rejected' && quoteStatus !== 'Declined' && (
                    <button
                      type="button"
                      disabled={busyAction}
                      onClick={() => handleConvertQuoteToSo(quoteId)}
                      className="cust-btn cust-btn--secondary"
                    >
                      <FilePlus2 /> Convert to Sales Order
                    </button>
                  )}
                  <button
                    type="button"
                    onClick={() => setView('quotes')}
                    className="cust-btn cust-btn--secondary"
                  >
                    {quoteLocked ? 'Back to Quotes' : 'Cancel'}
                  </button>
                  {!quoteLocked && (
                    <button
                      type="button"
                      disabled={busyAction}
                      onClick={handleSaveQuote}
                      className="cust-btn cust-btn--primary"
                    >
                      {busyAction ? 'Saving...' : 'Save Quote'}
                    </button>
                  )}
                </div>
              </div>

              <div className="cust-card-body erp-editor-stack">
                {quoteLocked && (
                  <div className="cust-info-banner">
                    <AlertTriangle className="w-4 h-4 shrink-0" />
                    <span>
                      {quoteStatus === 'Converted'
                        ? `This quote was already converted to Sales Order ${quoteConvertedSoNo || ''} and is read-only.`
                        : 'Quotes are read-only for your role. Contact Admin Sales or Admin for changes.'}
                    </span>
                  </div>
                )}

                <div className="erp-editor-grid">
                  <div className="cust-info-card">
                    <div className="cust-info-card__label">Customer &amp; Delivery Details</div>
                    <div className="erp-field-stack">
                      <div>
                        <div className="erp-label-row">
                          <label className="cust-label">Customer / Lead <span className="cust-req">*</span></label>
                          <div className="erp-inline-links">
                            <button
                              type="button"
                              disabled={quoteLocked}
                              onClick={() => setCustomerPickerModal({ open: true, target: 'quote' })}
                              className="erp-inline-link"
                            >
                              View all Leads and Customers
                            </button>
                            {!quoteLocked && (
                              <button
                                type="button"
                                onClick={() => setCustModal({ open: true, id: 0, pickForQuote: true })}
                                className="erp-inline-link erp-inline-link--teal"
                              >
                                + Create Customer / Lead
                              </button>
                            )}
                          </div>
                        </div>
                        <select
                          disabled={quoteLocked}
                          value={quoteCustomerId}
                          onChange={(e) => {
                            const cid = Number(e.target.value);
                            setQuoteCustomerId(cid || '');
                            if (cid) populateCustomerDefaults(cid, 'quote', false);
                          }}
                          className="cust-select erp-select-full"
                        >
                          <option value="">-- Select Customer / Lead --</option>
                          {customers.map((c) => (
                            <option key={c.customer_id} value={c.customer_id}>
                              {c.display_label || `${c.customer_name} (${c.customer_no})`}
                            </option>
                          ))}
                        </select>
                      </div>
                      <div>
                        <label className="cust-label">Recipient</label>
                        <input disabled={quoteLocked} type="text" value={quoteRecipient} onChange={(e) => setQuoteRecipient(e.target.value)} className="cust-input" />
                      </div>
                      <div>
                        <label className="cust-label">Address</label>
                        <textarea disabled={quoteLocked} rows={2} value={quoteAddress} onChange={(e) => setQuoteAddress(e.target.value)} className="cust-input erp-textarea" />
                      </div>
                    </div>
                  </div>

                  <div className="cust-info-card">
                    <div className="cust-info-card__label">Quote Schedule &amp; Payment Terms</div>
                    <div className="erp-field-stack">
                      <div className="erp-field-row2">
                        <div>
                          <label className="cust-label">Quote Date</label>
                          <input disabled={quoteLocked} type="date" value={quoteDate} onChange={(e) => setQuoteDate(e.target.value)} className="cust-input" />
                        </div>
                        <div>
                          <label className="cust-label">Expiry Date</label>
                          <input disabled={quoteLocked} type="date" value={quoteExpiryDate} onChange={(e) => setQuoteExpiryDate(e.target.value)} className="cust-input" />
                        </div>
                      </div>
                      <div className="erp-field-row2">
                        <div>
                          <label className="cust-label">Status</label>
                          <select disabled={quoteLocked} value={quoteStatus} onChange={(e) => setQuoteStatus(e.target.value)} className="cust-select erp-select-full">
                            <option value="Draft">Draft</option>
                            <option value="Sent">Sent</option>
                            <option value="Accepted">Accepted</option>
                            <option value="Declined">Declined</option>
                            {quoteStatus === 'Rejected' && <option value="Rejected">Rejected</option>}
                            {quoteStatus === 'Converted' && <option value="Converted">Converted</option>}
                          </select>
                        </div>
                        <div>
                          <label className="cust-label">Payment Terms</label>
                          <input disabled={quoteLocked} type="text" value={quoteTerms} onChange={(e) => setQuoteTerms(e.target.value)} className="cust-input" />
                        </div>
                      </div>
                    </div>
                  </div>
                </div>

                <ErpLineItemsEditor
                  items={quoteItems}
                  onChange={setQuoteItems}
                  readOnly={quoteLocked}
                  onOpenPicker={() => setPickerModal({ open: true, target: 'quote' })}
                />

                <div className="erp-editor-grid">
                  <div className="cust-info-card erp-field-stack">
                    <div>
                      <label className="cust-label">Document Note</label>
                      <textarea disabled={quoteLocked} rows={2} value={quoteDocNote} onChange={(e) => setQuoteDocNote(e.target.value)} className="cust-input erp-textarea" />
                    </div>
                    {!quoteLocked && (
                      <label className="erp-upload-zone">
                        <Upload />
                        <span>Click to attach PDF/Image</span>
                        <input type="file" accept=".pdf,image/png,image/jpeg" className="hidden" onChange={(e) => e.target.files?.[0] && handleUploadAttachment('quote', e.target.files[0])} />
                      </label>
                    )}
                    {quoteAttachFile && (
                      <div>
                        <span className="erp-attached-pill">
                          <Paperclip className="w-3.5 h-3.5" />
                          Attached:{' '}
                          <a className="cust-link" target="_blank" rel="noreferrer" href={erpService.attachmentDownloadUrl(quoteAttachFile, false)} title="View attachment">
                            {quoteAttachFile}
                          </a>
                          <a className="cust-link" download={quoteAttachFile} href={erpService.attachmentDownloadUrl(quoteAttachFile, true)} title="Download attachment" aria-label="Download attachment" style={{ marginLeft: 4 }}>
                            <FileDown className="w-3.5 h-3.5" />
                          </a>
                        </span>
                      </div>
                    )}
                  </div>

                  <div className="erp-totals-card">
                    <div className="cust-info-card__label" style={{ marginBottom: 4 }}>Quote Summary</div>
                    <div className="erp-totals-row">
                      <span>Subtotal</span>
                      <span className="cust-num">{fmtMoney(quoteTotals.subtotal)}</span>
                    </div>
                    <div className="erp-totals-row">
                      <span>Discount Rate (%)</span>
                      <input
                        disabled={quoteLocked}
                        type="number"
                        min="0"
                        max="100"
                        step="0.01"
                        value={quoteDiscRate}
                        onChange={(e) => setQuoteDiscRate(parseFloat(e.target.value) || 0)}
                        className="cust-input cust-input--sm erp-totals-disc-input"
                      />
                    </div>
                    <div className="erp-totals-row">
                      <span>Discount Amount</span>
                      <span className="cust-num">-{fmtMoney(quoteTotals.discAmt)}</span>
                    </div>
                    <hr className="erp-totals-divider" />
                    <div className="erp-totals-grand">
                      <span>Total</span>
                      <span className="cust-num">{fmtMoney(quoteTotals.total)}</span>
                    </div>
                  </div>
                </div>
              </div>
            </section>
          );
        })()}

      {previewDoc === 'so' && (
        <ErpDocPreview
          open
          onClose={() => setPreviewDoc(null)}
          docTitle="SALES ORDER"
          docNumber={soCode}
          date={soOrderDate}
          terms={soTerms}
          partyLabel="Customer"
          partyName={customers.find((c) => Number(c.customer_id) === Number(soCustomerId))?.customer_name || ''}
          recipient={soRecipient}
          address={soAddress}
          refLabel="PO Number"
          refValue={soPoNum}
          items={soItems}
          subtotal={soTotals.subtotal}
          discRate={soDiscRate}
          discAmt={soTotals.discAmt}
          total={soTotals.total}
          plannedCredit={computeCreditPlanPreview(soAvailableCredits, soTotals.total, soCreditPlan).appliedAmount}
          note={soDocNote}
        />
      )}
      {previewDoc === 'po' && (
        <ErpDocPreview
          open
          onClose={() => setPreviewDoc(null)}
          docTitle="PURCHASE ORDER"
          docNumber={poCode}
          date={poDate}
          terms={poTerms}
          partyLabel="Vendor"
          partyName={vendors.find((v) => Number(v.vendor_id) === Number(poVendorId))?.vendor_name || ''}
          recipient={poRecipient}
          address={poAddress}
          refLabel="Ref #"
          refValue={poRefNum}
          items={poItems}
          subtotal={poTotals.subtotal}
          discRate={poDiscRate}
          discAmt={poTotals.discAmt}
          total={poTotals.total}
          note={poDocNote}
        />
      )}

        {/* VIEW: NEW / EDIT SALES ORDER */}
        {view === 'new_sales_order' && (
          <section className="cust-card">
            <div className="cust-card-head">
              <div className="cust-card-head__left">
                <span className="cust-card-icon cust-card-icon--teal"><FileSpreadsheet /></span>
                <div>
                  <h2 className="cust-card-title">
                    {soHeaderId > 0 ? `Sales Order ${soCode}` : 'New Sales Order'}
                  </h2>
                  <p className="cust-card-sub">Customer order header, verification workflow, line items &amp; attachments</p>
                </div>
                <span className="cust-no-chip">{soCode}</span>
                <StatusBadge status={soStatus} />
              </div>
              <div className="cust-card-head__right">
                {soHeaderId > 0 && (
                  <>
                    <button
                      type="button"
                      onClick={() => setDocViewer({ open: true, docType: 'so', docId: soHeaderId })}
                      className="cust-btn cust-btn--secondary"
                    >
                      <FileText /> View PDF
                    </button>
                    <a
                      href={erpService.documentPdfUrl('so', soHeaderId, true)}
                      download
                      className="cust-btn cust-btn--export"
                    >
                      <FileDown /> Download PDF
                    </a>
                  </>
                )}
                {canVerifySo && soHeaderId > 0 && !['Converted', 'Cancelled'].includes(soStatus) && (
                  <button
                    type="button"
                    disabled={busyAction}
                    onClick={() => {
                      setVerifyNotes(soVerificationNotes || '');
                      setVerifyModal({ open: true, so: { so_header_id: soHeaderId, so_code: soCode, status: soStatus } });
                    }}
                    className="cust-btn cust-btn--secondary"
                  >
                    <ShieldCheck /> {soStatus === 'Verified' ? 'Review Verification' : 'Verify / Review'}
                  </button>
                )}
                {canConvert && soHeaderId > 0 && soStatus === 'Verified' && (
                  <button
                    type="button"
                    onClick={() => {
                      loadCustomers('', 'All');
                      setConvertModalOpen(true);
                    }}
                    className="cust-btn cust-btn--secondary"
                  >
                    <RefreshCw /> Convert to Invoice
                  </button>
                )}
                {soHeaderId > 0 && soStatus === 'Converted' && (
                  <button
                    type="button"
                    onClick={() => {
                      setSoCancelReqReason('');
                      setSoCancelReqModal({ open: true, soId: soHeaderId, soCode, mode: 'request' });
                    }}
                    className="cust-btn cust-btn--danger"
                  >
                    <XCircle /> Request Cancellation
                  </button>
                )}
                <button
                  type="button"
                  onClick={() => setView('sales_orders')}
                  className="cust-btn cust-btn--secondary"
                >
                  {soLocked ? 'Back' : 'Cancel'}
                </button>
                <button
                  type="button"
                  onClick={() => setPreviewDoc('so')}
                  className="cust-btn cust-btn--export"
                >
                  <Eye /> Generate Preview
                </button>
                {!soLocked && (soStatus === 'Open' || soStatus === 'Changes Requested') && (
                  <button
                    type="button"
                    disabled={busyAction}
                    onClick={() => handleSaveSo('Pending Verification')}
                    className="cust-btn cust-btn--amber"
                  >
                    <Send /> Submit for Verification
                  </button>
                )}
                {!soLocked && (
                  <button
                    type="button"
                    disabled={busyAction}
                    onClick={() => handleSaveSo()}
                    className="cust-btn cust-btn--primary"
                  >
                    {busyAction ? 'Saving...' : 'Save Sales Order'}
                  </button>
                )}
              </div>
            </div>

            <div className="cust-card-body erp-editor-stack">
              {(soSubmittedByName || soVerifiedByName || soVerificationNotes || soLocked) && (
                <div className="cust-info-banner">
                  <ShieldCheck className="w-4 h-4 shrink-0" />
                  <div className="text-sm">
                    <span className="font-semibold">Workflow Status: {soStatus}.</span>{' '}
                    {soSubmittedByName && <span>Submitted by {soSubmittedByName}{soSubmittedAt ? ` on ${soSubmittedAt}` : ''}. </span>}
                    {soVerifiedByName && <span>Reviewed by {soVerifiedByName}{soVerifiedAt ? ` on ${soVerifiedAt}` : ''}. </span>}
                    {soVerificationNotes && <span>Notes: {soVerificationNotes}. </span>}
                    {soLocked && (
                      <span>
                        {soStatus === 'Converted'
                          ? 'Converted orders are locked.'
                          : 'This order is locked for Sales Agents while under review or verified.'}
                      </span>
                    )}
                  </div>
                </div>
              )}

              <div className="erp-editor-grid">
                <div className="cust-info-card">
                  <div className="cust-info-card__label">Customer &amp; Delivery Details</div>
                  <div className="erp-field-stack">
                    <div>
                      <div className="erp-label-row">
                        <label className="cust-label">Customer <span className="cust-req">*</span></label>
                        <div className="erp-inline-links">
                          <button
                            type="button"
                            disabled={soLocked}
                            onClick={() => setCustomerPickerModal({ open: true, target: 'so' })}
                            className="erp-inline-link"
                          >
                            View all Leads and Customers
                          </button>
                          {!soLocked && (
                            <button
                              type="button"
                              onClick={() => setCustModal({ open: true, id: 0, pickForSo: true })}
                              className="erp-inline-link erp-inline-link--teal"
                            >
                              + Create Customer / Lead
                            </button>
                          )}
                        </div>
                      </div>
                      <select
                        disabled={soLocked}
                        value={soCustomerId}
                        onChange={(e) => handleCustomerSelectChange(Number(e.target.value))}
                        className="cust-select erp-select-full"
                      >
                        <option value="">-- Select Customer / Pharmacy --</option>
                        {customers.map((c) => (
                          <option key={c.customer_id} value={c.customer_id}>
                            {c.display_label || `${c.customer_name} (${c.customer_no})`}
                          </option>
                        ))}
                      </select>
                    </div>
                    <div>
                      <label className="cust-label">Recipient</label>
                      <input disabled={soLocked} type="text" value={soRecipient} onChange={(e) => setSoRecipient(e.target.value)} className="cust-input" />
                    </div>
                    <div>
                      <label className="cust-label">Address</label>
                      <textarea disabled={soLocked} rows={2} value={soAddress} onChange={(e) => setSoAddress(e.target.value)} className="cust-input erp-textarea" />
                    </div>
                  </div>
                </div>

                <div className="cust-info-card">
                  <div className="cust-info-card__label">Order Schedule &amp; Payment Terms</div>
                  <div className="erp-field-stack">
                    <div className="erp-field-row2">
                      <div>
                        <label className="cust-label">PO Number</label>
                        <input disabled={soLocked} type="text" value={soPoNum} onChange={(e) => setSoPoNum(e.target.value)} className="cust-input" />
                      </div>
                      <div>
                        <label className="cust-label">Date</label>
                        <input disabled={soLocked} type="date" value={soOrderDate} onChange={(e) => setSoOrderDate(e.target.value)} className="cust-input" />
                      </div>
                    </div>
                    <div className="erp-field-row2">
                      <div>
                        <label className="cust-label">Status</label>
                        <select disabled={soLocked} value={soStatus} onChange={(e) => setSoStatus(e.target.value)} className="cust-select erp-select-full">
                          <option value="Open">Open</option>
                          {(!isAgent || soStatus === 'Pending Verification') && (
                            <option value="Pending Verification">Pending Verification</option>
                          )}
                          {(!isAgent || soStatus === 'Changes Requested') && (
                            <option value="Changes Requested">Changes Requested</option>
                          )}
                          {(!isAgent || soStatus === 'Verified') && (
                            <option value="Verified">Verified</option>
                          )}
                          {!isAgent && <option value="Confirmed">Confirmed</option>}
                          {soStatus === 'Converted' && <option value="Converted">Converted</option>}
                          <option value="Cancelled">Cancelled</option>
                        </select>
                      </div>
                      <div>
                        <label className="cust-label">Delivery Date</label>
                        <input disabled={soLocked} type="date" value={soDelivDate} onChange={(e) => setSoDelivDate(e.target.value)} className="cust-input" />
                      </div>
                    </div>
                    <div>
                      <label className="cust-label">Payment Terms</label>
                      <input disabled={soLocked} type="text" value={soTerms} onChange={(e) => setSoTerms(e.target.value)} className="cust-input" />
                    </div>
                  </div>
                </div>
              </div>

              <ErpLineItemsEditor
                items={soItems}
                onChange={setSoItems}
                readOnly={soLocked}
                onOpenPicker={() => setPickerModal({ open: true, target: 'so' })}
              />

              {(soAvailableCredits.length > 0 || soCreditPlan.mode === 'use') && (
                <ErpCreditPlanSelector
                  credits={soAvailableCredits}
                  orderTotal={soTotals.total}
                  plan={soCreditPlan}
                  onChange={setSoCreditPlan}
                  readOnly={soLocked}
                  modeVariant="so"
                  reservations={soOtherReservations}
                />
              )}

              <div className="erp-editor-grid">
                <div className="cust-info-card erp-field-stack">
                  <div>
                    <label className="cust-label">Document Note</label>
                    <textarea disabled={soLocked} rows={2} value={soDocNote} onChange={(e) => setSoDocNote(e.target.value)} className="cust-input erp-textarea" />
                  </div>
                  {!soLocked && (
                    <label className="erp-upload-zone">
                      <Upload />
                      <span>Click to attach PDF/Image</span>
                      <input type="file" accept=".pdf,image/png,image/jpeg" className="hidden" onChange={(e) => e.target.files?.[0] && handleUploadAttachment('so', e.target.files[0])} />
                    </label>
                  )}
                  {soAttachFile && (
                    <div>
                      <span className="erp-attached-pill">
                        <Paperclip className="w-3.5 h-3.5" />
                        Attached:{' '}
                        <a className="cust-link" target="_blank" rel="noreferrer" href={erpService.attachmentDownloadUrl(soAttachFile, false)} title="View attachment">
                          {soAttachFile}
                        </a>
                        <a className="cust-link" download={soAttachFile} href={erpService.attachmentDownloadUrl(soAttachFile, true)} title="Download attachment" aria-label="Download attachment" style={{ marginLeft: 4 }}>
                          <FileDown className="w-3.5 h-3.5" />
                        </a>
                      </span>
                    </div>
                  )}
                </div>

                <div className="erp-totals-card">
                  <div className="cust-info-card__label" style={{ marginBottom: 4 }}>Order Summary</div>
                  <div className="erp-totals-row">
                    <span>Subtotal</span>
                    <span className="cust-num">{fmtMoney(soTotals.subtotal)}</span>
                  </div>
                  <div className="erp-totals-row">
                    <span>Discount Rate (%)</span>
                    <input
                      disabled={soLocked}
                      type="number"
                      min="0"
                      max="100"
                      step="0.01"
                      value={soDiscRate}
                      onChange={(e) => setSoDiscRate(parseFloat(e.target.value) || 0)}
                      className="cust-input cust-input--sm erp-totals-disc-input"
                    />
                  </div>
                  <div className="erp-totals-row">
                    <span>Discount Amount</span>
                    <span className="cust-num">-{fmtMoney(soTotals.discAmt)}</span>
                  </div>
                  <hr className="erp-totals-divider" />
                  <div className="erp-totals-grand">
                    <span>Total</span>
                    <span className="cust-num">{fmtMoney(soTotals.total)}</span>
                  </div>
                  {(() => {
                    const prev = computeCreditPlanPreview(soAvailableCredits, soTotals.total, soCreditPlan);
                    if (prev.appliedAmount <= 0.004) return null;
                    return (
                      <>
                        <div className="erp-totals-row text-emerald-700 dark:text-emerald-300">
                          <span>Planned Store Credit (Upon Invoicing)</span>
                          <span className="cust-num">-{fmtMoney(prev.appliedAmount)}</span>
                        </div>
                        <div className="erp-totals-row font-semibold text-indigo-700 dark:text-indigo-300">
                          <span>Estimated Balance Due</span>
                          <span className="cust-num">{fmtMoney(prev.estimatedBalanceDue)}</span>
                        </div>
                      </>
                    );
                  })()}
                </div>
              </div>
            </div>
          </section>
        )}

        {/* VIEW: SALES ORDERS LIST */}
        {view === 'sales_orders' && (
          <section className="cust-card">
            <div className="cust-card-head">
              <div className="cust-card-head__left">
                <span className="cust-card-icon cust-card-icon--teal"><FileSpreadsheet /></span>
                <div>
                  <h2 className="cust-card-title">Sales Orders</h2>
                  <p className="cust-card-sub">Track customer sales orders, admin verification, PO references &amp; invoice conversion</p>
                </div>
                <span className="cust-count-pill cust-count-pill--teal">{soList.length} orders</span>
              </div>
              <div className="cust-card-head__right">
                {canConvert && (
                  <button
                    type="button"
                    onClick={() => {
                      loadCustomers('', 'All');
                      setConvertModalOpen(true);
                    }}
                    className="cust-btn cust-btn--secondary"
                  >
                    <RefreshCw /> Convert SO to Invoice
                  </button>
                )}
                <button type="button" onClick={() => openNewSalesOrder()} className="cust-btn cust-btn--primary">
                  <Plus /> New Sales Order
                </button>
              </div>
            </div>

            <div className="cust-toolbar">
              <div className="cust-search">
                <Search />
                <input
                  type="text"
                  placeholder="Search SO#, Pharmacy, PO..."
                  value={soQ}
                  onChange={(e) => {
                    setSoQ(e.target.value);
                    setSoPage(1);
                  }}
                  className="cust-input"
                />
              </div>
              <select
                value={soStatusFilter}
                onChange={(e) => {
                  setSoStatusFilter(e.target.value);
                  setSoPage(1);
                }}
                className="cust-select"
              >
                <option value="All">All Statuses</option>
                <option value="Open">Open</option>
                <option value="Pending Verification">Pending Verification</option>
                <option value="Changes Requested">Changes Requested</option>
                <option value="Verified">Verified</option>
                <option value="Confirmed">Confirmed</option>
                <option value="Converted">Converted</option>
                <option value="Cancelled">Cancelled</option>
              </select>
            </div>

            <div className="cust-table-scroll">
              <table className="cust-table">
                <thead>
                  <tr className="cust-col-row">
                    <th>Order Code</th>
                    <th>Date</th>
                    <th>Customer</th>
                    <th>PO #</th>
                    <th className="cust-right">Items</th>
                    <th className="cust-right">Total</th>
                    <th>Status</th>
                    <th>Verification</th>
                    <th>Invoice</th>
                    <th className="cust-right">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {!soPaged.pageItems.length ? (
                    <tr>
                      <td colSpan={10} className="cust-empty-cell">
                        <div className="cust-empty-box">No sales orders found.</div>
                      </td>
                    </tr>
                  ) : (
                    soPaged.pageItems.map((r, idx) => {
                      const soRowLocked = r.status === 'Converted' || (isAgent && r.status !== 'Open' && r.status !== 'Changes Requested');
                      const canSubmitRow = r.status === 'Open' || r.status === 'Changes Requested';
                      const canVerifyRow = canVerifySo && r.status !== 'Converted' && r.status !== 'Cancelled';
                      return (
                        <tr key={r.so_header_id}>
                          <td><span className="cust-no-chip">{r.so_code}</span></td>
                          <td><span className="cust-plain">{r.order_date}</span></td>
                          <td>
                            <div className="cust-pharm-cell">
                              <span className={`cust-avatar ${avatarToneClass(r.customer_id ?? idx)}`}>
                                {getInitials(r.customer_name)}
                              </span>
                              <span className="cust-pharm-name">{r.customer_name}</span>
                            </div>
                          </td>
                          <td>{r.po_number ? <span className="cust-mono">{r.po_number}</span> : <span className="cust-empty-dash">—</span>}</td>
                          <td className="cust-right cust-num">{r.item_count}</td>
                          <td className="cust-right cust-num">
                            <div>{fmtMoney(r.total_amount)}</div>
                            {r.credit_choice === 'use' && Number(r.planned_credit_amount || 0) > 0.004 && (
                              <div className="text-[11px] font-semibold text-emerald-700 dark:text-emerald-300">
                                Planned CM: -{fmtMoney(r.planned_credit_amount)}
                              </div>
                            )}
                            {r.credit_choice === 'none' && r.status !== 'Converted' && r.status !== 'Cancelled' && (
                              <div className="text-[11px] text-slate-500 dark:text-slate-400">
                                Save CM for later
                              </div>
                            )}
                          </td>
                          <td>
                            <StatusBadge status={r.status} />
                            {r.cancel_request_status === 'Pending' && (
                              <div className="cust-sub text-rose-600 dark:text-rose-400 font-semibold">
                                Cancel Requested
                              </div>
                            )}
                          </td>
                          <td>
                            {r.verified_by_name ? (
                              <span className="cust-plain">Verified by {r.verified_by_name}</span>
                            ) : r.submitted_by_name ? (
                              <span className="cust-plain">Submitted by {r.submitted_by_name}</span>
                            ) : (
                              <span className="cust-empty-dash">—</span>
                            )}
                          </td>
                          <td>
                            {r.converted_invoice_no ? (
                              <span className="cust-no-chip">{r.converted_invoice_no}</span>
                            ) : (
                              <span className="cust-empty-dash">—</span>
                            )}
                          </td>
                          <td className="cust-right">
                            <div className="cust-row-actions">
                              <button
                                type="button"
                                onClick={() => openEditSalesOrder(r.so_header_id)}
                                className="cust-icon-btn"
                                title={soRowLocked ? 'View Sales Order' : 'Edit Sales Order'}
                                aria-label={soRowLocked ? 'View' : 'Edit'}
                              >
                                {soRowLocked ? <Eye /> : <Pencil />}
                              </button>
                              {canSubmitRow && (
                                <button
                                  type="button"
                                  disabled={busyAction}
                                  onClick={() => handleSubmitSoForVerification(r.so_header_id)}
                                  className="cust-icon-btn erp-icon-btn--amber-rest"
                                  title="Submit for Admin Verification"
                                  aria-label="Submit for Verification"
                                >
                                  <Send />
                                </button>
                              )}
                              {canVerifyRow && (
                                <button
                                  type="button"
                                  disabled={busyAction}
                                  onClick={() => {
                                    setVerifyNotes(r.verification_notes || '');
                                    setVerifyModal({ open: true, so: r });
                                  }}
                                  className="cust-icon-btn cust-icon-btn--teal erp-icon-btn--teal-rest"
                                  title="Verify / Review Sales Order"
                                  aria-label="Verify Sales Order"
                                >
                                  <ShieldCheck />
                                </button>
                              )}
                              {r.status === 'Converted' && (
                                <button
                                  type="button"
                                  onClick={() => {
                                    setSoCancelReqReason(r.cancel_request_reason || '');
                                    setSoCancelReqModal({
                                      open: true,
                                      soId: r.so_header_id,
                                      soCode: r.so_code,
                                      mode: canConvert && r.cancel_request_status === 'Pending' ? 'respond' : 'request',
                                    });
                                  }}
                                  className="cust-icon-btn cust-icon-btn--danger"
                                  title={canConvert && r.cancel_request_status === 'Pending' ? 'Review Cancellation Request' : 'Request Cancellation'}
                                >
                                  <XCircle />
                                </button>
                              )}
                              <button
                                type="button"
                                onClick={() => setDocViewer({ open: true, docType: 'so', docId: r.so_header_id })}
                                className="cust-icon-btn"
                                title="View Sales Order PDF"
                                aria-label="View Sales Order PDF"
                              >
                                <FileText />
                              </button>
                              <a
                                href={erpService.documentPdfUrl('so', r.so_header_id, true)}
                                download
                                className="cust-icon-btn cust-icon-btn--teal"
                                title="Download Sales Order PDF"
                                aria-label="Download Sales Order PDF"
                              >
                                <FileDown />
                              </a>
                            </div>
                          </td>
                        </tr>
                      );
                    })
                  )}
                </tbody>
              </table>
            </div>
            <Pagination page={soPaged.safePage} limit={ERP_PAGE_SIZE} total={soList.length} onPageChange={setSoPage} />
          </section>
        )}

        {/* VIEW: INVOICES HUB */}
        {view === 'invoices' && (
          <div className="erp-hub-stack">
            {/* Bucket KPI Selector Tiles */}
            <div className="erp-bucket-grid">
              {(
                [
                  { key: 'all', label: 'All', tone: 'cust-stat--violet', icon: <PieChart /> },
                  ...(!isAgent ? [{ key: 'draft' as const, label: 'Draft', tone: 'cust-stat--blue', icon: <FileSpreadsheet /> }] : []),
                  { key: 'unpaid', label: 'Unpaid', tone: 'cust-stat--amber', icon: <AlertTriangle /> },
                  { key: 'paid', label: 'Paid', tone: 'cust-stat--teal', icon: <CheckCircle2 /> },
                  { key: 'cancelled', label: 'Cancelled', tone: 'cust-stat--rose', icon: <X /> },
                ] satisfies {
                  key: 'all' | 'draft' | 'unpaid' | 'paid' | 'cancelled';
                  label: string;
                  tone: string;
                  icon: React.ReactNode;
                }[]
              ).map((item) => {
                const b = invData.buckets?.[item.key] || { count: 0, total: 0 };
                const active = invBucket === item.key;
                return (
                  <button
                    key={item.key}
                    type="button"
                    onClick={() => {
                      setInvBucket(item.key);
                      setInvPage(1);
                    }}
                    className={`cust-stat ${item.tone} erp-bucket-btn ${active ? 'erp-bucket-btn--active' : ''}`}
                  >
                    <span className="cust-stat__icon">{item.icon}</span>
                    <div className="min-w-0">
                      <div className="cust-stat__label erp-bucket-head">
                        <span>{item.label}</span>
                        <span className="erp-bucket-count">{b.count}</span>
                      </div>
                      <div className="cust-stat__value">{fmtMoney(b.total)}</div>
                    </div>
                  </button>
                );
              })}
            </div>

            <section className="cust-card">
              <div className="cust-card-head">
                <div className="cust-card-head__left">
                  <span className="cust-card-icon cust-card-icon--pink"><PieChart /></span>
                  <div>
                    <h2 className="cust-card-title">Invoices</h2>
                    <p className="cust-card-sub">
                      {isAgent
                        ? 'Verified customer invoices (read-only view & PDF download)'
                        : 'Sales order & Main Tracker invoices, line-item editing & billing status ledger'}
                    </p>
                  </div>
                  <span className="cust-count-pill">{invRows.length} invoices</span>
                </div>
                <div className="cust-card-head__right">
                  {canConvert && (
                    <button
                      type="button"
                      onClick={() => {
                        loadCustomers('', 'All');
                        setConvertModalOpen(true);
                      }}
                      className="cust-btn cust-btn--primary"
                    >
                      <RefreshCw /> Convert Sales Orders to Invoices
                    </button>
                  )}
                </div>
              </div>

              <div className="cust-toolbar">
                <div className="cust-search">
                  <Search />
                  <input
                    type="text"
                    placeholder="Search Invoices, Customer, SO#..."
                    value={invQ}
                    onChange={(e) => {
                      setInvQ(e.target.value);
                      setInvPage(1);
                    }}
                    className="cust-input"
                  />
                </div>
                <span className="cust-count-pill cust-count-pill--amber">
                  Filter: {invBucket.charAt(0).toUpperCase() + invBucket.slice(1)}
                </span>
              </div>

              <div className="cust-table-scroll">
                <table className="cust-table">
                  <thead>
                    <tr className="cust-col-row">
                      <th>Invoice #</th>
                      <th>Customer</th>
                      <th>Source SO</th>
                      <th>Date</th>
                      <th>Due Date</th>
                      <th className="cust-right">Total</th>
                      <th className="cust-right">Paid / Credit</th>
                      <th className="cust-right">Balance Due</th>
                      <th>Status</th>
                      <th>Verified</th>
                      <th className="cust-right">Actions</th>
                    </tr>
                  </thead>
                  <tbody>
                    {!invPaged.pageItems.length ? (
                      <tr>
                        <td colSpan={11} className="cust-empty-cell">
                          <div className="cust-empty-box">No matching invoices found.</div>
                        </td>
                      </tr>
                    ) : (
                      invPaged.pageItems.map((r, idx) => {
                        const rowVerified = Number(r.is_verified ?? 1) === 1 && r.status !== 'Draft';
                        const settled = Number(r.amount_paid || 0) + Number(r.credit_applied || 0);
                        const balDue = r.balance_due != null ? Number(r.balance_due) : (r.status === 'Paid' || r.status === 'Cancelled' ? 0 : Number(r.total_amount || 0));
                        return (
                          <tr key={r.invoice_id}>
                            <td><span className="cust-no-chip">{r.invoice_no}</span></td>
                            <td>
                              <div className="cust-pharm-cell">
                                <span className={`cust-avatar ${avatarToneClass(r.customer_name || idx)}`}>
                                  {getInitials(r.customer_name)}
                                </span>
                                <span className="cust-pharm-name">{r.customer_name}</span>
                              </div>
                            </td>
                            <td>
                              {r.source_so_code ? (
                                <span className="cust-no-chip">{r.source_so_code}</span>
                              ) : Number(r.tracker_id || 0) > 0 ? (
                                <span className="cust-status-pill cust-status-pill--info">Tracker</span>
                              ) : (
                                <span className="cust-status-pill cust-status-pill--unset">Direct</span>
                              )}
                            </td>
                            <td><span className="cust-plain">{r.invoice_date || '—'}</span></td>
                            <td><span className="cust-plain">{r.due_date || '—'}</span></td>
                            <td className="cust-right cust-num">
                            <div>{fmtMoney(r.total_amount)}</div>
                            {r.credit_choice === 'use' && Number(r.planned_credit_amount || 0) > 0.004 && (
                              <div className="text-[11px] font-semibold text-emerald-700 dark:text-emerald-300">
                                Planned CM: -{fmtMoney(r.planned_credit_amount)}
                              </div>
                            )}
                            {r.credit_choice === 'none' && r.status !== 'Converted' && r.status !== 'Cancelled' && (
                              <div className="text-[11px] text-slate-500 dark:text-slate-400">
                                Save CM for later
                              </div>
                            )}
                          </td>
                            <td className="cust-right cust-num text-emerald-700 dark:text-emerald-300">
                              {settled > 0.004 ? fmtMoney(settled) : '—'}
                            </td>
                            <td className="cust-right cust-num font-semibold">{fmtMoney(balDue)}</td>
                            <td>
                              <StatusBadge status={r.status} />
                              {r.status === 'Paid' && r.payment_verified_by_name && (
                                <div className="cust-sub text-emerald-700 dark:text-emerald-300 truncate max-w-[170px]" title={`Verified by ${r.payment_verified_by_name}${r.payment_verified_at ? ' on ' + r.payment_verified_at : ''}`}>
                                  Verified: {r.payment_verified_by_name}
                                </div>
                              )}
                              {r.cancellation_reason && (
                                <div className="cust-sub text-rose-600 dark:text-rose-400 truncate max-w-[160px]" title={r.cancellation_reason}>
                                  {r.cancellation_reason}
                                </div>
                              )}
                            </td>
                            <td>
                              {rowVerified ? (
                                <StatusBadge status="Verified" />
                              ) : (
                                <span className="cust-status-pill cust-status-pill--unset">Unverified</span>
                              )}
                            </td>
                            <td className="cust-right">
                              <div className="cust-row-actions">
                                {canVerifyPaid && r.status === 'Unpaid' && (
                                  <button
                                    type="button"
                                    onClick={() => {
                                      setVerifyPaidMethod(r.payment_method || 'Verified Paid');
                                      setVerifyPaidNotes('');
                                      setVerifyPaidModal({
                                        open: true,
                                        invoiceId: Number(r.invoice_id),
                                        invoiceNo: String(r.invoice_no || ''),
                                        totalAmount: Number(r.total_amount || 0),
                                        balanceDue: Number(balDue || 0),
                                      });
                                    }}
                                    className="cust-icon-btn cust-icon-btn--teal"
                                    title="Verify Payment as Paid (Accounting/Admin)"
                                    aria-label={`Verify ${r.invoice_no || ''} Paid`}
                                  >
                                    <CheckCircle2 />
                                  </button>
                                )}
                                {(() => {
                                  const canEditRow = canConvert && (canVerifyPaid || r.status !== 'Paid');
                                  return (
                                    <button
                                      type="button"
                                      onClick={() => openInvoiceDetail(r.invoice_id)}
                                      className="cust-icon-btn"
                                      title={canEditRow ? 'Edit Invoice' : 'View Invoice'}
                                      aria-label={canEditRow ? 'Edit' : 'View'}
                                    >
                                      {canEditRow ? <Pencil /> : <Eye />}
                                    </button>
                                  );
                                })()}
                                {Number(r.tracker_id || 0) > 0 && (
                                  <Link
                                    to={r.tracker_url || `/trackers?tab=all&q=${encodeURIComponent(r.invoice_no || '')}`}
                                    className="cust-icon-btn"
                                    title="View in Main Tracker"
                                    aria-label={`View ${r.invoice_no || ''} in Main Tracker`}
                                  >
                                    <Truck />
                                  </Link>
                                )}
                                {isUploadedLegacyUrl(r.view_url) ? (
                                  <a
                                    href={r.view_url}
                                    target="_blank"
                                    rel="noreferrer"
                                    className="cust-icon-btn"
                                    title="View Invoice PDF"
                                    aria-label="View Invoice PDF"
                                  >
                                    <FileText />
                                  </a>
                                ) : (
                                  <button
                                    type="button"
                                    onClick={() => setDocViewer({ open: true, docType: 'inv', docId: r.invoice_id })}
                                    className="cust-icon-btn"
                                    title="View Invoice PDF"
                                    aria-label="View Invoice PDF"
                                  >
                                    <FileText />
                                  </button>
                                )}
                                <a
                                  href={r.download_url || erpService.documentPdfUrl('inv', r.invoice_id, true)}
                                  download
                                  className="cust-icon-btn cust-icon-btn--teal"
                                  title="Download Invoice PDF"
                                  aria-label="Download Invoice PDF"
                                >
                                  <FileDown />
                                </a>
                              </div>
                            </td>
                          </tr>
                        );
                      })
                    )}
                  </tbody>
                </table>
              </div>
              <Pagination page={invPaged.safePage} limit={ERP_PAGE_SIZE} total={invRows.length} onPageChange={setInvPage} />
            </section>
          </div>
        )}

        {/* VIEW: EDIT / VIEW INVOICE */}
        {view === 'edit_invoice' && (() => {
          const invPaymentLocked = !canVerifyPaid && invOriginalStatus === 'Paid';
          const invReadOnly = !canConvert || invPaymentLocked;
          return (
            <section className="cust-card">
              <div className="cust-card-head">
                <div className="cust-card-head__left">
                  <span className="cust-card-icon cust-card-icon--pink"><PieChart /></span>
                  <div>
                    <h2 className="cust-card-title">
                      {invReadOnly ? `Invoice ${invNo}` : `Edit Invoice ${invNo}`}
                    </h2>
                    <p className="cust-card-sub">
                      {invPaymentLocked
                        ? 'Paid invoices are locked — only Accounting and Admin can modify or revert payment status'
                        : invReadOnly
                          ? 'Verified invoice line items, billing terms & payment details (read-only)'
                          : 'Update invoice dates, line items, discounts & billing status'}
                    </p>
                  </div>
                  <span className="cust-no-chip">{invNo}</span>
                  <StatusBadge status={invStatus} />
                  {invSourceSoCode && <span className="cust-no-chip">SO: {invSourceSoCode}</span>}
                </div>
                <div className="cust-card-head__right">
                  {invTrackerId > 0 && (
                    <Link
                      to={invTrackerUrl || `/trackers?tab=all&q=${encodeURIComponent(invNo)}`}
                      className="cust-btn cust-btn--secondary"
                    >
                      <Truck /> View in Tracker
                    </Link>
                  )}
                  {invId > 0 && (
                    <>
                      {isUploadedLegacyUrl(invViewUrl) ? (
                        <a
                          href={invViewUrl}
                          target="_blank"
                          rel="noreferrer"
                          className="cust-btn cust-btn--secondary"
                        >
                          <FileText /> View PDF
                        </a>
                      ) : (
                        <button
                          type="button"
                          onClick={() => setDocViewer({ open: true, docType: 'inv', docId: invId })}
                          className="cust-btn cust-btn--secondary"
                        >
                          <FileText /> View PDF
                        </button>
                      )}
                      <a
                        href={invDownloadUrl || erpService.documentPdfUrl('inv', invId, true)}
                        download
                        className="cust-btn cust-btn--export"
                      >
                        <FileDown /> Download PDF
                      </a>
                    </>
                  )}
                  <button
                    type="button"
                    onClick={() => setView('invoices')}
                    className="cust-btn cust-btn--secondary"
                  >
                    {invReadOnly ? 'Back to Invoices' : 'Cancel'}
                  </button>
                  {!invReadOnly && (
                    <>
                      {canVerifyPaid && invId > 0 && invOriginalStatus === 'Unpaid' && (
                        <button
                          type="button"
                          disabled={busyAction}
                          onClick={() => {
                            setVerifyPaidMethod(invDetailMeta.paymentMethod || 'Verified Paid');
                            setVerifyPaidNotes('');
                            setVerifyPaidModal({
                              open: true,
                              invoiceId: invId,
                              invoiceNo: invNo,
                              totalAmount: Number(invTotals.total || 0),
                              balanceDue: Math.max(0, round2(invTotals.total - invDetailMeta.amountPaid - invDetailMeta.creditApplied)),
                            });
                          }}
                          className="cust-btn cust-btn--teal"
                        >
                          <CheckCircle2 /> Verify Paid
                        </button>
                      )}
                      {invId > 0 && invStatus === 'Unpaid' && Number(invDetailMeta.amountPaid || 0) <= 0.004 && Number(invDetailMeta.creditApplied || 0) <= 0.004 && (
                        <button
                          type="button"
                          onClick={() => {
                            setCancelInvReason('');
                            setCancelInvModal({ open: true, invoiceId: invId, invoiceNo: invNo });
                          }}
                          className="cust-btn cust-btn--danger"
                        >
                          <XCircle /> Cancel Invoice
                        </button>
                      )}
                      <button
                        type="button"
                        disabled={busyAction}
                        onClick={handleSaveInvoice}
                        className="cust-btn cust-btn--primary"
                      >
                        {busyAction ? 'Saving...' : 'Save Invoice'}
                      </button>
                    </>
                  )}
                </div>
              </div>

              <div className="cust-card-body erp-editor-stack">
                {(invReadOnly || invVerifiedByName || invPaymentVerifiedByName || invSourceSoCode || invDetailMeta.cancellationReason) && (
                  <div className="cust-info-banner">
                    <ShieldCheck className="w-4 h-4 shrink-0" />
                    <div className="text-sm">
                      {invSourceSoCode && <span>Converted from Sales Order <strong>{invSourceSoCode}</strong>. </span>}
                      {invVerifiedByName && <span>Verified by {invVerifiedByName}{invVerifiedAt ? ` on ${invVerifiedAt}` : ''}. </span>}
                      {invPaymentVerifiedByName && <span className="font-semibold text-emerald-700 dark:text-emerald-300">Payment verified Paid by {invPaymentVerifiedByName}{invPaymentVerifiedAt ? ` on ${invPaymentVerifiedAt}` : ''}. </span>}
                      {invDetailMeta.cancellationReason && <span className="text-rose-700 dark:text-rose-300 font-semibold">Cancellation Reason: {invDetailMeta.cancellationReason}. </span>}
                      {invPaymentLocked
                        ? <span>Paid invoices can only be modified or reverted by Accounting or Admin.</span>
                        : !canConvert && <span>Invoices are read-only for Sales Agents.</span>}
                    </div>
                  </div>
                )}

                {!invReadOnly && invId > 0 && invStatus === 'Unpaid' && invDetailMeta.availableStoreCredits.length > 0 && invDetailMeta.balanceDue > 0.004 && (
                  <div className="cust-warning-banner">
                    <Wallet className="w-4 h-4 shrink-0 mt-0.5" />
                    <div className="flex flex-wrap items-center justify-between gap-2 w-full text-sm">
                      <span>
                        This pharmacy has{' '}
                        <strong>
                          {fmtMoney(invDetailMeta.availableStoreCredits.reduce((s: number, cm: any) => s + Number(cm.remaining_credit || 0), 0))} Available Store Credit
                        </strong>{' '}
                        across {invDetailMeta.availableStoreCredits.length} Credit Memo(s)!
                      </span>
                      <div className="flex flex-wrap gap-2">
                        <button
                          type="button"
                          onClick={() => {
                            const totalAvail = invDetailMeta.availableStoreCredits.reduce(
                              (s: number, cm: any) => s + Number(cm.remaining_credit || 0),
                              0
                            );
                            const balDue = Math.max(0, round2(invTotals.total - invDetailMeta.amountPaid - invDetailMeta.creditApplied));
                            const defAmt = round2(Math.min(totalAvail, balDue));
                            setApplyCreditPlan({
                              mode: 'use',
                              allocation: 'auto',
                              requested_amount: defAmt,
                              items: [],
                            });
                            setApplyCreditModal({ open: true, notes: `Applied to ${invNo}` });
                          }}
                          className="cust-btn cust-btn--primary cust-btn--sm"
                        >
                          <Wallet />
                          <span>Apply Store Credit (Combine / Custom)</span>
                        </button>
                        {invDetailMeta.availableStoreCredits.map((cm: any) => (
                          <button
                            key={cm.creditmemo_id}
                            type="button"
                            onClick={() => {
                              const balDue = Math.max(0, round2(invTotals.total - invDetailMeta.amountPaid - invDetailMeta.creditApplied));
                              const defAmt = round2(Math.min(Number(cm.remaining_credit || 0), balDue));
                              setApplyCreditPlan({
                                mode: 'use',
                                allocation: 'manual',
                                requested_amount: defAmt,
                                items: [
                                  {
                                    creditmemo_id: Number(cm.creditmemo_id),
                                    credit_no: String(cm.credit_no || `CM-${cm.creditmemo_id}`),
                                    amount: defAmt,
                                  },
                                ],
                              });
                              setApplyCreditModal({ open: true, notes: `Applied to ${invNo}` });
                            }}
                            className="cust-btn cust-btn--secondary cust-btn--sm"
                          >
                            Apply {cm.credit_no} ({fmtMoney(cm.remaining_credit)})
                          </button>
                        ))}
                      </div>
                    </div>
                  </div>
                )}

                <div className="erp-editor-grid">
                  <div className="cust-info-card">
                    <div className="cust-info-card__label">Customer &amp; Billing Terms</div>
                    <div className="erp-field-stack">
                      <div>
                        <label className="cust-label">Customer <span className="cust-req">*</span></label>
                        <select
                          disabled={invReadOnly}
                          value={invCustomerId}
                          onChange={(e) => {
                            const cid = Number(e.target.value);
                            setInvCustomerId(cid || '');
                            if (cid) populateCustomerDefaults(cid, 'inv', false);
                          }}
                          className="cust-select erp-select-full"
                        >
                          <option value="">-- Select Customer --</option>
                          {customers.map((c) => (
                            <option key={c.customer_id} value={c.customer_id}>
                              {c.display_label || `${c.customer_name} (${c.customer_no})`}
                            </option>
                          ))}
                        </select>
                      </div>
                      <div>
                        <label className="cust-label">Payment Terms</label>
                        <input disabled={invReadOnly} type="text" value={invTerms} onChange={(e) => setInvTerms(e.target.value)} className="cust-input" />
                      </div>
                    </div>
                  </div>

                  <div className="cust-info-card">
                    <div className="cust-info-card__label">Dates, Status &amp; Visibility</div>
                    <div className="erp-field-stack">
                      <div className="erp-field-row2">
                        <div>
                          <label className="cust-label">Invoice Date</label>
                          <input disabled={invReadOnly} type="date" value={invDate} onChange={(e) => setInvDate(e.target.value)} className="cust-input" />
                        </div>
                        <div>
                          <label className="cust-label">Due Date</label>
                          <input disabled={invReadOnly} type="date" value={invDueDate} onChange={(e) => setInvDueDate(e.target.value)} className="cust-input" />
                        </div>
                      </div>
                      <div className="erp-field-row2">
                        <div>
                          <label className="cust-label">Status</label>
                          <select
                            disabled={invReadOnly}
                            value={invStatus}
                            onChange={(e) => {
                              const next = e.target.value;
                              if (next === 'Paid' && !canVerifyPaid) {
                                notify('Only Accounting and Admin can mark or verify an invoice as Paid.', 'warning');
                                return;
                              }
                              setInvStatus(next);
                              if (next === 'Draft') setInvIsVerified(false);
                            }}
                            className="cust-select erp-select-full"
                          >
                            <option value="Draft">Draft</option>
                            <option value="Unpaid">Unpaid</option>
                            {(canVerifyPaid || invStatus === 'Paid') && (
                              <option value="Paid" disabled={!canVerifyPaid}>Paid</option>
                            )}
                            <option value="Cancelled">Cancelled</option>
                          </select>
                          {!canVerifyPaid && !invReadOnly && (
                            <div className="cust-sub mt-1">Only Accounting &amp; Admin can mark or verify Paid.</div>
                          )}
                        </div>
                        <div>
                          <label className="cust-label">Verified for Agents</label>
                          <label className="cust-btn cust-btn--secondary erp-select-full justify-start cursor-pointer">
                            <input
                              type="checkbox"
                              disabled={invReadOnly || invStatus === 'Draft'}
                              checked={invStatus !== 'Draft' && invIsVerified}
                              onChange={(e) => setInvIsVerified(e.target.checked)}
                            />
                            <span>{invStatus !== 'Draft' && invIsVerified ? 'Verified & Visible' : 'Unverified / Hidden'}</span>
                          </label>
                        </div>
                      </div>
                    </div>
                  </div>
                </div>

                <ErpLineItemsEditor
                  items={invItems}
                  onChange={setInvItems}
                  readOnly={invReadOnly}
                  onOpenPicker={() => setPickerModal({ open: true, target: 'inv' })}
                />

                <div className="erp-editor-grid">
                  <div className="cust-info-card erp-field-stack">
                    <div>
                      <label className="cust-label">Document Note</label>
                      <textarea disabled={invReadOnly} rows={2} value={invDocNote} onChange={(e) => setInvDocNote(e.target.value)} className="cust-input erp-textarea" />
                    </div>
                  </div>

                  <div className="erp-totals-card">
                    <div className="cust-info-card__label" style={{ marginBottom: 4 }}>Invoice Summary</div>
                    <div className="erp-totals-row">
                      <span>Subtotal</span>
                      <span className="cust-num">{fmtMoney(invTotals.subtotal)}</span>
                    </div>
                    <div className="erp-totals-row">
                      <span>Discount Rate (%)</span>
                      <input
                        disabled={invReadOnly}
                        type="number"
                        min="0"
                        max="100"
                        step="0.01"
                        value={invDiscRate}
                        onChange={(e) => setInvDiscRate(parseFloat(e.target.value) || 0)}
                        className="cust-input cust-input--sm erp-totals-disc-input"
                      />
                    </div>
                    <div className="erp-totals-row">
                      <span>Discount Amount</span>
                      <span className="cust-num">-{fmtMoney(invTotals.discAmt)}</span>
                    </div>
                    <hr className="erp-totals-divider" />
                    <div className="erp-totals-grand">
                      <span>Invoice Total</span>
                      <span className="cust-num">{fmtMoney(invTotals.total)}</span>
                    </div>
                    {invId > 0 && (
                      <>
                        <div className="erp-totals-row text-emerald-700 dark:text-emerald-300">
                          <span>Paid via Process Tracker</span>
                          <span className="cust-num">-{fmtMoney(invDetailMeta.amountPaid)}</span>
                        </div>
                        <div className="erp-totals-row text-emerald-700 dark:text-emerald-300">
                          <span>Credit Memos Applied</span>
                          <span className="cust-num">-{fmtMoney(invDetailMeta.creditApplied)}</span>
                        </div>
                        <hr className="erp-totals-divider" />
                        <div className="erp-totals-grand">
                          <span>Balance Due</span>
                          <span className="cust-num">{fmtMoney(Math.max(0, invTotals.total - invDetailMeta.amountPaid - invDetailMeta.creditApplied))}</span>
                        </div>
                      </>
                    )}
                  </div>
                </div>

                {invId > 0 && invDetailMeta.creditApplications.length > 0 && (
                  <div className="cust-info-card space-y-2.5">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                      <div className="cust-info-card__label !mb-0">Applied Credit Memos on {invNo}</div>
                      <span className="text-xs text-slate-500 dark:text-slate-400">
                        Reverse an application anytime if the customer decides to save credit for a future order
                      </span>
                    </div>
                    <div className="cust-table-scroll">
                      <table className="cust-table">
                        <thead>
                          <tr className="cust-col-row">
                            <th>Credit #</th>
                            <th>Reason</th>
                            <th>Applied On</th>
                            <th>Applied By</th>
                            <th>Notes</th>
                            <th className="cust-right">Amount</th>
                            <th>Status</th>
                            {!invReadOnly && <th className="cust-right">Action</th>}
                          </tr>
                        </thead>
                        <tbody>
                          {invDetailMeta.creditApplications.map((app: any) => {
                            const reversed = Number(app.is_reversed || 0) === 1;
                            return (
                              <tr key={app.app_id} className={reversed ? 'opacity-60' : ''}>
                                <td><span className="cust-no-chip cust-mono">{app.credit_no || `CM-${app.creditmemo_id}`}</span></td>
                                <td className="cust-plain">{app.reason || 'Store Credit'}</td>
                                <td className="cust-plain">{app.applied_at || '—'}</td>
                                <td className="cust-plain">{app.applied_by_name || '—'}</td>
                                <td className="cust-plain">
                                  {app.notes || '—'}
                                  {reversed && app.reverse_reason && (
                                    <div className="text-[11px] text-rose-600 dark:text-rose-400">
                                      Reversed: {app.reverse_reason}
                                    </div>
                                  )}
                                </td>
                                <td className="cust-right cust-num">{fmtMoney(app.applied_amount)}</td>
                                <td><StatusBadge status={reversed ? 'Reversed' : 'Applied'} /></td>
                                {!invReadOnly && (
                                  <td className="cust-right">
                                    {!reversed ? (
                                      <button
                                        type="button"
                                        onClick={() => {
                                          setReverseAppReason('Customer decided to save Credit Memo for another order');
                                          setReverseAppModal({
                                            open: true,
                                            appId: Number(app.app_id),
                                            creditNo: String(app.credit_no || `CM-${app.creditmemo_id}`),
                                            amount: Number(app.applied_amount || 0),
                                          });
                                        }}
                                        className="cust-btn cust-btn--secondary cust-btn--sm"
                                      >
                                        <RotateCcw />
                                        <span>Reverse</span>
                                      </button>
                                    ) : (
                                      <span className="cust-empty-dash">—</span>
                                    )}
                                  </td>
                                )}
                              </tr>
                            );
                          })}
                        </tbody>
                      </table>
                    </div>
                  </div>
                )}
              </div>
            </section>
          );
        })()}

        {/* VIEW: NEW / EDIT PURCHASE ORDER */}
        {view === 'new_purchase_order' && canPurchasing && (
          <section className="cust-card">
            <div className="cust-card-head">
              <div className="cust-card-head__left">
                <span className="cust-card-icon cust-card-icon--sky"><Receipt /></span>
                <div>
                  <h2 className="cust-card-title">
                    {poId > 0 ? `Purchase Order ${poCode}` : 'New Purchase Order'}
                  </h2>
                  <p className="cust-card-sub">Vendor purchasing details, zone pricing items &amp; supplier quotes</p>
                </div>
                <span className="cust-no-chip">{poCode}</span>
                {poLocked && <StatusBadge status="Billed" />}
              </div>
              <div className="cust-card-head__right">
                {poId > 0 && (
                  <>
                    <button
                      type="button"
                      onClick={() => setDocViewer({ open: true, docType: 'po', docId: poId })}
                      className="cust-btn cust-btn--secondary"
                    >
                      <FileText /> View PDF
                    </button>
                    <a
                      href={erpService.documentPdfUrl('po', poId, true)}
                      download
                      className="cust-btn cust-btn--export"
                    >
                      <FileDown /> Download PDF
                    </a>
                  </>
                )}
                <button
                  type="button"
                  onClick={() => setView('purchase_orders')}
                  className="cust-btn cust-btn--secondary"
                >
                  Cancel
                </button>
                <button
                  type="button"
                  onClick={() => setPreviewDoc('po')}
                  className="cust-btn cust-btn--export"
                >
                  <Eye /> Generate Preview
                </button>
                <button
                  type="button"
                  disabled={busyAction || poLocked}
                  onClick={handleSavePo}
                  className="cust-btn cust-btn--primary"
                >
                  {busyAction ? 'Saving...' : 'Done'}
                </button>
              </div>
            </div>

            <div className="cust-card-body erp-editor-stack">
              <div className="erp-editor-grid">
                <div className="cust-info-card">
                  <div className="cust-info-card__label">Vendor &amp; Address Details</div>
                  <div className="erp-field-stack">
                    <div>
                      <div className="erp-label-row">
                        <label className="cust-label">Vendor <span className="cust-req">*</span></label>
                        <div className="erp-inline-links">
                          <button
                            type="button"
                            disabled={poLocked}
                            onClick={() => setVendorPickerOpen(true)}
                            className="erp-inline-link"
                          >
                            View all Vendors
                          </button>
                          <button
                            type="button"
                            disabled={poLocked}
                            onClick={() => setVndModal({ open: true, vendor: null, pickForPo: true })}
                            className="erp-inline-link erp-inline-link--teal"
                          >
                            + Create Vendor
                          </button>
                        </div>
                      </div>
                      <select
                        disabled={poLocked}
                        value={poVendorId}
                        onChange={(e) => {
                          const vid = Number(e.target.value);
                          if (!vid) {
                            setPoVendorId('');
                            return;
                          }
                          const v = vendors.find((x) => Number(x.vendor_id) === vid);
                          if (v) {
                            applyVendorToPo(v);
                          } else {
                            setPoVendorId(vid);
                          }
                        }}
                        className="cust-select erp-select-full"
                      >
                        <option value="">-- Select Vendor --</option>
                        {vendors.map((v) => (
                          <option key={v.vendor_id} value={v.vendor_id}>
                            {v.vendor_name} ({v.vendor_code})
                          </option>
                        ))}
                      </select>
                    </div>
                    <div>
                      <label className="cust-label">Vendor Address</label>
                      <textarea rows={2} value={poAddress} onChange={(e) => setPoAddress(e.target.value)} className="cust-input erp-textarea" />
                    </div>
                    <div>
                      <label className="cust-label">Recipient</label>
                      <input type="text" value={poRecipient} onChange={(e) => setPoRecipient(e.target.value)} className="cust-input" />
                    </div>
                  </div>
                </div>

                <div className="cust-info-card">
                  <div className="cust-info-card__label">Reference &amp; Payment Terms</div>
                  <div className="erp-field-stack">
                    <div>
                      <label className="cust-label">Ref. Number (Your Name &amp; Date)</label>
                      <input type="text" value={poRefNum} onChange={(e) => setPoRefNum(e.target.value)} className="cust-input" />
                    </div>
                    <div>
                      <label className="cust-label">Date <span className="cust-req">*</span></label>
                      <input type="date" value={poDate} onChange={(e) => setPoDate(e.target.value)} className="cust-input" />
                    </div>
                    <div>
                      <label className="cust-label">Payment Terms</label>
                      <input type="text" value={poTerms} onChange={(e) => setPoTerms(e.target.value)} className="cust-input" />
                    </div>
                  </div>
                </div>
              </div>

              {/* PO Line Items */}
              <div>
                <div className="cust-modal-section-label">Line Items</div>
                <div className="erp-line-wrap">
                  <div className="cust-table-scroll">
                    <table className="cust-table erp-line-table">
                      <thead>
                        <tr className="cust-col-row">
                          <th style={{ minWidth: 220 }}>Description</th>
                          <th className="cust-right" style={{ width: 92 }}>Pack Qty</th>
                          <th className="cust-right" style={{ width: 92 }}>Qty</th>
                          <th className="cust-right" style={{ width: 105 }}>Outstanding</th>
                          <th className="cust-right" style={{ width: 122 }}>Zone Price ($)</th>
                          <th className="cust-right" style={{ width: 92 }}>Disc.%</th>
                          <th className="cust-right" style={{ width: 118 }}>Total</th>
                          <th className="cust-center" style={{ width: 52 }}></th>
                        </tr>
                      </thead>
                      <tbody>
                        {!poItems.length ? (
                          <tr>
                            <td colSpan={8} className="cust-empty-cell">
                              <div className="cust-empty-box">No items added yet. Click &ldquo;+ Add Product&rdquo;.</div>
                            </td>
                          </tr>
                        ) : (
                          poItems.map((it, idx) => {
                            const lineTot = Math.round(it.qty * it.unit_price * (1 - (it.discount_pct || 0) / 100) * 100) / 100;
                            return (
                              <tr key={idx}>
                                <td>
                                  <input
                                    type="text"
                                    value={it.description}
                                    onChange={(e) => setPoItems(poItems.map((r, j) => (j === idx ? { ...r, description: e.target.value } : r)))}
                                    className="cust-input cust-input--sm"
                                  />
                                </td>
                                <td>
                                  <input
                                    type="number"
                                    min="0.01"
                                    step="0.01"
                                    value={it.pack_qty}
                                    onChange={(e) => setPoItems(poItems.map((r, j) => (j === idx ? { ...r, pack_qty: parseFloat(e.target.value) || 1 } : r)))}
                                    className="cust-input cust-input--sm cust-right"
                                  />
                                </td>
                                <td>
                                  <input
                                    type="number"
                                    min="0"
                                    step="0.01"
                                    value={it.qty}
                                    onChange={(e) => {
                                      const qVal = parseFloat(e.target.value) || 0;
                                      setPoItems(poItems.map((r, j) => (j === idx ? { ...r, qty: qVal, outstanding_qty: qVal } : r)));
                                    }}
                                    className="cust-input cust-input--sm cust-right"
                                  />
                                </td>
                                <td>
                                  <input
                                    type="number"
                                    readOnly
                                    value={it.outstanding_qty ?? it.qty}
                                    className="cust-input cust-input--sm cust-right erp-input--readonly"
                                  />
                                </td>
                                <td>
                                  <input
                                    type="number"
                                    min="0"
                                    step="0.01"
                                    value={it.unit_price}
                                    onChange={(e) => setPoItems(poItems.map((r, j) => (j === idx ? { ...r, unit_price: parseFloat(e.target.value) || 0 } : r)))}
                                    className="cust-input cust-input--sm cust-right"
                                  />
                                </td>
                                <td>
                                  <input
                                    type="number"
                                    min="0"
                                    max="100"
                                    step="0.01"
                                    value={it.discount_pct}
                                    onChange={(e) => setPoItems(poItems.map((r, j) => (j === idx ? { ...r, discount_pct: parseFloat(e.target.value) || 0 } : r)))}
                                    className="cust-input cust-input--sm cust-right"
                                  />
                                </td>
                                <td className="cust-right cust-num">{fmtMoney(lineTot)}</td>
                                <td className="cust-center">
                                  <button
                                    type="button"
                                    onClick={() => setPoItems(poItems.filter((_, j) => j !== idx))}
                                    className="cust-icon-btn cust-icon-btn--danger"
                                    title="Remove item"
                                    aria-label="Remove item"
                                  >
                                    <Trash2 />
                                  </button>
                                </td>
                              </tr>
                            );
                          })
                        )}
                      </tbody>
                    </table>
                  </div>
                </div>
                <div className="erp-line-actions">
                  <button
                    type="button"
                    disabled={poLocked}
                    onClick={() => setPickerModal({ open: true, target: 'po' })}
                    className="cust-btn cust-btn--secondary cust-btn--sm"
                  >
                    <Search /> Add Product
                  </button>
                  <button
                    type="button"
                    disabled={poLocked}
                    onClick={() => setPoItems([...poItems, { description: '', pack_qty: 1, qty: 1, outstanding_qty: 1, unit_price: 0, discount_pct: 0 }])}
                    className="cust-btn cust-btn--ghost cust-btn--sm"
                  >
                    <Plus /> Add Blank Row
                  </button>
                </div>
              </div>

              <div className="erp-editor-grid">
                <div className="cust-info-card erp-field-stack">
                  <div>
                    <label className="cust-label">Document Note (Pharmacy Address)</label>
                    <textarea
                      rows={2}
                      value={poDocNote}
                      onChange={(e) => setPoDocNote(e.target.value)}
                      placeholder="Put the pharmacy delivery address & zone note here..."
                      className="cust-input erp-textarea"
                    />
                  </div>
                  <label className="erp-upload-zone">
                    <Upload />
                    <span>Click to attach Vendor/Zone quote</span>
                    <input type="file" accept=".pdf,image/png,image/jpeg" className="hidden" onChange={(e) => e.target.files?.[0] && handleUploadAttachment('po', e.target.files[0])} />
                  </label>
                  {poAttachFile && (
                    <div>
                      <span className="erp-attached-pill">
                        <Paperclip className="w-3.5 h-3.5" />
                        Attached:{' '}
                        <a className="cust-link" target="_blank" rel="noreferrer" href={erpService.attachmentDownloadUrl(poAttachFile, false)} title="View attachment">
                          {poAttachFile}
                        </a>
                        <a className="cust-link" download={poAttachFile} href={erpService.attachmentDownloadUrl(poAttachFile, true)} title="Download attachment" aria-label="Download attachment" style={{ marginLeft: 4 }}>
                          <FileDown className="w-3.5 h-3.5" />
                        </a>
                      </span>
                    </div>
                  )}
                </div>

                <div className="erp-totals-card">
                  <div className="cust-info-card__label" style={{ marginBottom: 4 }}>Purchase Order Summary</div>
                  <div className="erp-totals-row">
                    <span>Subtotal</span>
                    <span className="cust-num">{fmtMoney(poTotals.subtotal)}</span>
                  </div>
                  <div className="erp-totals-row">
                    <span>Discount Rate (%)</span>
                    <input
                      type="number"
                      min="0"
                      max="100"
                      step="0.01"
                      value={poDiscRate}
                      onChange={(e) => setPoDiscRate(parseFloat(e.target.value) || 0)}
                      className="cust-input cust-input--sm erp-totals-disc-input"
                    />
                  </div>
                  <div className="erp-totals-row">
                    <span>Discount Amount</span>
                    <span className="cust-num">-{fmtMoney(poTotals.discAmt)}</span>
                  </div>
                  <hr className="erp-totals-divider" />
                  <div className="erp-totals-grand">
                    <span>Total</span>
                    <span className="cust-num">{fmtMoney(poTotals.total)}</span>
                  </div>
                </div>
              </div>
            </div>
          </section>
        )}

        {/* VIEW: PURCHASE ORDERS LIST */}
        {view === 'purchase_orders' && canPurchasing && (
          <section className="cust-card">
            <div className="cust-card-head">
              <div className="cust-card-head__left">
                <span className="cust-card-icon cust-card-icon--sky"><Receipt /></span>
                <div>
                  <h2 className="cust-card-title">Purchase Orders</h2>
                  <p className="cust-card-sub">Manage supplier purchase orders, inventory receiving, and vendor invoices</p>
                </div>
                <span className="cust-count-pill">{poList.length} orders</span>
              </div>
              <div className="cust-card-head__right">
                <button type="button" onClick={() => openNewPurchaseOrder()} className="cust-btn cust-btn--primary">
                  <Plus /> New Purchase Order
                </button>
              </div>
            </div>

            <div className="cust-toolbar">
              <div className="cust-search">
                <Search />
                <input
                  type="text"
                  placeholder="Search PO#, Vendor, Ref..."
                  value={poQ}
                  onChange={(e) => {
                    setPoQ(e.target.value);
                    setPoPage(1);
                  }}
                  className="cust-input"
                />
              </div>
              <select
                value={poStatusFilter}
                onChange={(e) => {
                  setPoStatusFilter(e.target.value);
                  setPoPage(1);
                }}
                className="cust-select"
              >
                <option value="All">All Statuses</option>
                <option value="Not Received">Not Received</option>
                <option value="Received">Received</option>
                <option value="Billed">Billed</option>
                <option value="Cancelled">Cancelled</option>
              </select>
            </div>

            <div className="cust-table-scroll">
              <table className="cust-table">
                <thead>
                  <tr className="cust-col-row">
                    <th>PO Code</th>
                    <th>Date</th>
                    <th>Vendor</th>
                    <th>Ref. Number</th>
                    <th className="cust-right">Total</th>
                    <th>Status</th>
                    <th>Supplier Inv #</th>
                    <th className="cust-right">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {!poPaged.pageItems.length ? (
                    <tr>
                      <td colSpan={8} className="cust-empty-cell">
                        <div className="cust-empty-box">No purchase orders found.</div>
                      </td>
                    </tr>
                  ) : (
                    poPaged.pageItems.map((r, idx) => {
                      const canReceive = r.status === 'Not Received' || r.status === 'Partially Received';
                      return (
                        <tr key={r.po_id}>
                          <td><span className="cust-no-chip">{r.po_code}</span></td>
                          <td><span className="cust-plain">{r.po_date}</span></td>
                          <td>
                            <div className="cust-pharm-cell">
                              <span className={`cust-avatar ${avatarToneClass(r.vendor_id ?? idx)}`}>
                                {getInitials(r.vendor_name)}
                              </span>
                              <span className="cust-pharm-name">{r.vendor_name}</span>
                            </div>
                          </td>
                          <td>{r.ref_number ? <span className="cust-plain">{r.ref_number}</span> : <span className="cust-empty-dash">—</span>}</td>
                          <td className="cust-right cust-num">
                            <div>{fmtMoney(r.total_amount)}</div>
                            {r.credit_choice === 'use' && Number(r.planned_credit_amount || 0) > 0.004 && (
                              <div className="text-[11px] font-semibold text-emerald-700 dark:text-emerald-300">
                                Planned CM: -{fmtMoney(r.planned_credit_amount)}
                              </div>
                            )}
                            {r.credit_choice === 'none' && r.status !== 'Converted' && r.status !== 'Cancelled' && (
                              <div className="text-[11px] text-slate-500 dark:text-slate-400">
                                Save CM for later
                              </div>
                            )}
                          </td>
                          <td>
                            <StatusBadge status={r.status} />
                            {r.cancel_request_status === 'Pending' && (
                              <div className="cust-sub text-rose-600 dark:text-rose-400 font-semibold">
                                Cancel Requested
                              </div>
                            )}
                          </td>
                          <td>
                            {r.supplier_invoice_no ? (
                              <span className="cust-mono">{r.supplier_invoice_no}</span>
                            ) : (
                              <span className="cust-empty-dash">—</span>
                            )}
                          </td>
                          <td className="cust-right">
                            <div className="cust-row-actions">
                              <button
                                type="button"
                                onClick={() => openEditPurchaseOrder(r.po_id)}
                                className="cust-icon-btn"
                                title={r.status === 'Billed' ? 'View Purchase Order' : 'Edit Purchase Order'}
                                aria-label={r.status === 'Billed' ? 'View' : 'Edit'}
                              >
                                {r.status === 'Billed' ? <Eye /> : <Pencil />}
                              </button>
                              {canReceive && (
                                <button
                                  type="button"
                                  onClick={() => {
                                    setRecSupInv('');
                                    setRecDate(todayYmd());
                                    setRecNotes('');
                                    setReceiveModal({ open: true, poId: r.po_id, poCode: r.po_code });
                                  }}
                                  className="cust-icon-btn cust-icon-btn--warning erp-icon-btn--amber-rest"
                                  title="Receive PO into Inventory"
                                  aria-label="Receive"
                                >
                                  <ArrowDownToLine />
                                </button>
                              )}
                              <button
                                type="button"
                                onClick={() => setDocViewer({ open: true, docType: 'po', docId: r.po_id })}
                                className="cust-icon-btn"
                                title="View Purchase Order PDF"
                                aria-label="View Purchase Order PDF"
                              >
                                <FileText />
                              </button>
                              <a
                                href={erpService.documentPdfUrl('po', r.po_id, true)}
                                download
                                className="cust-icon-btn cust-icon-btn--teal"
                                title="Download Purchase Order PDF"
                                aria-label="Download Purchase Order PDF"
                              >
                                <FileDown />
                              </a>
                            </div>
                          </td>
                        </tr>
                      );
                    })
                  )}
                </tbody>
              </table>
            </div>
            <Pagination page={poPaged.safePage} limit={ERP_PAGE_SIZE} total={poList.length} onPageChange={setPoPage} />
          </section>
        )}

        {/* VIEW: RECEIVING NOTES */}
        {view === 'receiving_notes' && canPurchasing && (
          <section className="cust-card">
            <div className="cust-card-head">
              <div className="cust-card-head__left">
                <span className="cust-card-icon cust-card-icon--amber"><Package /></span>
                <div>
                  <h2 className="cust-card-title">Receiving Notes (Inventory)</h2>
                  <p className="cust-card-sub">Confirm supplier deliveries and mark received inventory notes as billed</p>
                </div>
                <span className="cust-count-pill cust-count-pill--amber">{rnList.length} notes</span>
              </div>
            </div>

            <div className="cust-toolbar">
              <div className="cust-search">
                <Search />
                <input
                  type="text"
                  placeholder="Search RN#, PO#, Supplier Inv..."
                  value={rnQ}
                  onChange={(e) => {
                    setRnQ(e.target.value);
                    setRnPage(1);
                  }}
                  className="cust-input"
                />
              </div>
              <select
                value={rnStatusFilter}
                onChange={(e) => {
                  setRnStatusFilter(e.target.value);
                  setRnPage(1);
                }}
                className="cust-select"
              >
                <option value="All">All Statuses</option>
                <option value="To Bill">To Bill</option>
                <option value="Billed">Billed</option>
              </select>
            </div>

            <div className="cust-table-scroll">
              <table className="cust-table">
                <thead>
                  <tr className="cust-col-row">
                    <th>RN Code</th>
                    <th>Receive Date</th>
                    <th>PO Code</th>
                    <th>Vendor</th>
                    <th>Supplier Inv #</th>
                    <th className="cust-right">Total</th>
                    <th>Status</th>
                    <th className="cust-right">Action</th>
                  </tr>
                </thead>
                <tbody>
                  {!rnPaged.pageItems.length ? (
                    <tr>
                      <td colSpan={8} className="cust-empty-cell">
                        <div className="cust-empty-box">No receiving notes found.</div>
                      </td>
                    </tr>
                  ) : (
                    rnPaged.pageItems.map((r, idx) => (
                      <tr key={r.rn_id}>
                        <td><span className="cust-no-chip">{r.rn_code}</span></td>
                        <td><span className="cust-plain">{r.receive_date}</span></td>
                        <td><span className="cust-no-chip">{r.po_code}</span></td>
                        <td>
                          <div className="cust-pharm-cell">
                            <span className={`cust-avatar ${avatarToneClass(r.vendor_name || idx)}`}>
                              {getInitials(r.vendor_name)}
                            </span>
                            <span className="cust-pharm-name">{r.vendor_name}</span>
                          </div>
                        </td>
                        <td><span className="cust-mono">{r.supplier_invoice_no}</span></td>
                        <td className="cust-right cust-num">{fmtMoney(r.total_amount)}</td>
                        <td><StatusBadge status={r.status} /></td>
                        <td className="cust-right">
                          {r.status === 'To Bill' ? (
                            <div className="cust-row-actions">
                              <button
                                type="button"
                                disabled={busyAction}
                                onClick={() => handleMarkRnBilled(r.rn_id)}
                                className="cust-icon-btn cust-icon-btn--teal erp-icon-btn--teal-rest"
                                title="Mark Billed"
                                aria-label="Mark Billed"
                              >
                                <CheckCircle2 />
                              </button>
                            </div>
                          ) : (
                            <span className="cust-status-pill cust-status-pill--active">Billed</span>
                          )}
                        </td>
                      </tr>
                    ))
                  )}
                </tbody>
              </table>
            </div>
            <Pagination page={rnPaged.safePage} limit={ERP_PAGE_SIZE} total={rnList.length} onPageChange={setRnPage} />
          </section>
        )}

        {/* VIEW: CUSTOMERS DIRECTORY */}
        {view === 'customers' && (
          <section className="cust-card">
            <div className="cust-card-head">
              <div className="cust-card-head__left">
                <span className="cust-card-icon"><Users /></span>
                <div>
                  <h2 className="cust-card-title">Leads &amp; Customers</h2>
                  <p className="cust-card-sub">Manage ERP customer contacts, lead prospects, terms &amp; quick sales orders</p>
                </div>
                <span className="cust-count-pill">{customers.length} accounts</span>
              </div>
              <div className="cust-card-head__right">
                <button type="button" onClick={() => setCustModal({ open: true, id: 0 })} className="cust-btn cust-btn--primary">
                  <Plus /> New Customer / Lead
                </button>
              </div>
            </div>

            <div className="cust-toolbar">
              <div className="cust-search">
                <Search />
                <input
                  type="text"
                  placeholder="Search customer or lead..."
                  value={custQ}
                  onChange={(e) => {
                    setCustQ(e.target.value);
                    setCustPage(1);
                  }}
                  className="cust-input"
                />
              </div>
              <select
                value={custStageFilter}
                onChange={(e) => {
                  setCustStageFilter(e.target.value);
                  setCustPage(1);
                }}
                className="cust-select"
              >
                <option value="All">All Stages</option>
                <option value="CUSTOMER">Active Customers</option>
                <option value="LEAD">Lead Customers</option>
              </select>
            </div>

            <div className="cust-table-scroll">
              <table className="cust-table">
                <thead>
                  <tr className="cust-col-row">
                    <th>Code</th>
                    <th>Customer Name</th>
                    <th>Email</th>
                    <th>Phone</th>
                    <th>Address</th>
                    <th>Terms</th>
                    <th className="cust-right">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {!custPaged.pageItems.length ? (
                    <tr>
                      <td colSpan={7} className="cust-empty-cell">
                        <div className="cust-empty-box">No customers found.</div>
                      </td>
                    </tr>
                  ) : (
                    custPaged.pageItems.map((c, idx) => (
                      <tr key={c.customer_id}>
                        <td><span className="cust-no-chip">{c.customer_no}</span></td>
                        <td>
                          <div className="cust-pharm-cell">
                            <span className={`cust-avatar ${avatarToneClass(c.customer_id ?? idx)}`}>
                              {getInitials(c.customer_name)}
                            </span>
                            <div className="min-w-0">
                              <div className="flex items-center gap-2 flex-wrap">
                                <span className="cust-pharm-name">{c.customer_name}</span>
                                <StatusBadge status={c.customer_stage || 'CUSTOMER'} />
                              </div>
                              {c.dba && <span className="cust-sub">DBA: {c.dba}</span>}
                            </div>
                          </div>
                        </td>
                        <td>{c.customer_email ? <span className="cust-email">{c.customer_email}</span> : <span className="cust-empty-dash">—</span>}</td>
                        <td>{c.customer_phone ? <span className="cust-plain">{c.customer_phone}</span> : <span className="cust-empty-dash">—</span>}</td>
                        <td>
                          {c.billing_address || c.shipping_address ? (
                            <span className="erp-addr-cell">{c.billing_address || c.shipping_address}</span>
                          ) : (
                            <span className="cust-empty-dash">—</span>
                          )}
                        </td>
                        <td><StatusBadge status={c.payment_terms_label || 'NET 30'} /></td>
                        <td className="cust-right">
                          <div className="cust-row-actions">
                            <button
                              type="button"
                              onClick={() => setCustModal({ open: true, id: c.customer_id })}
                              className="cust-icon-btn"
                              title="Edit Customer"
                              aria-label="Edit"
                            >
                              <Pencil />
                            </button>
                            <button
                              type="button"
                              onClick={() => openNewSalesOrder(c.customer_id)}
                              className="cust-icon-btn cust-icon-btn--teal erp-icon-btn--teal-rest"
                              title="New Sales Order (+ SO)"
                              aria-label="+ SO"
                            >
                              <FilePlus2 />
                            </button>
                            <button
                              type="button"
                              onClick={() => {
                                setStatementCustomerId(c.customer_id);
                                setView('customer_statement');
                              }}
                              className="cust-icon-btn"
                              title="View Customer Statement"
                              aria-label="Statement"
                            >
                              <BookOpen />
                            </button>
                          </div>
                        </td>
                      </tr>
                    ))
                  )}
                </tbody>
              </table>
            </div>
            <Pagination page={custPaged.safePage} limit={ERP_PAGE_SIZE} total={customers.length} onPageChange={setCustPage} />
          </section>
        )}

        {/* VIEW: VENDORS DIRECTORY */}
        {view === 'vendors' && canPurchasing && (
          <section className="cust-card">
            <div className="cust-card-head">
              <div className="cust-card-head__left">
                <span className="cust-card-icon cust-card-icon--sky"><Building2 /></span>
                <div>
                  <h2 className="cust-card-title">Vendors Directory</h2>
                  <p className="cust-card-sub">Supplier accounts, primary contacts, terms &amp; purchase order shortcuts</p>
                </div>
                <span className="cust-count-pill">{vendors.length} vendors</span>
              </div>
              <div className="cust-card-head__right">
                <button type="button" onClick={() => setVndModal({ open: true, vendor: null })} className="cust-btn cust-btn--primary">
                  <Plus /> New Vendor
                </button>
              </div>
            </div>

            <div className="cust-toolbar">
              <div className="cust-search">
                <Search />
                <input
                  type="text"
                  placeholder="Search vendor..."
                  value={vndQ}
                  onChange={(e) => {
                    setVndQ(e.target.value);
                    setVndPage(1);
                  }}
                  className="cust-input"
                />
              </div>
            </div>

            <div className="cust-table-scroll">
              <table className="cust-table">
                <thead>
                  <tr className="cust-col-row">
                    <th>Code</th>
                    <th>Vendor Name</th>
                    <th>Contact</th>
                    <th>Email</th>
                    <th>Phone</th>
                    <th>Terms</th>
                    <th className="cust-right">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {!vndPaged.pageItems.length ? (
                    <tr>
                      <td colSpan={7} className="cust-empty-cell">
                        <div className="cust-empty-box">No vendors found.</div>
                      </td>
                    </tr>
                  ) : (
                    vndPaged.pageItems.map((v, idx) => (
                      <tr key={v.vendor_id}>
                        <td><span className="cust-no-chip">{v.vendor_code}</span></td>
                        <td>
                          <div className="cust-pharm-cell">
                            <span className={`cust-avatar ${avatarToneClass(v.vendor_id ?? idx)}`}>
                              {getInitials(v.vendor_name)}
                            </span>
                            <span className="cust-pharm-name">{v.vendor_name}</span>
                          </div>
                        </td>
                        <td>{v.contact_person ? <span className="cust-contact">{v.contact_person}</span> : <span className="cust-empty-dash">—</span>}</td>
                        <td>{v.email ? <span className="cust-email">{v.email}</span> : <span className="cust-empty-dash">—</span>}</td>
                        <td>{v.phone ? <span className="cust-plain">{v.phone}</span> : <span className="cust-empty-dash">—</span>}</td>
                        <td><StatusBadge status={v.payment_terms_label || 'Due on receipt'} /></td>
                        <td className="cust-right">
                          <div className="cust-row-actions">
                            <button
                              type="button"
                              onClick={() => setVndModal({ open: true, vendor: v })}
                              className="cust-icon-btn"
                              title="Edit Vendor"
                              aria-label="Edit"
                            >
                              <Pencil />
                            </button>
                            <button
                              type="button"
                              onClick={() => openNewPurchaseOrder(v.vendor_id)}
                              className="cust-icon-btn cust-icon-btn--teal erp-icon-btn--teal-rest"
                              title="New Purchase Order (+ PO)"
                              aria-label="+ PO"
                            >
                              <Receipt />
                            </button>
                          </div>
                        </td>
                      </tr>
                    ))
                  )}
                </tbody>
              </table>
            </div>
            <Pagination page={vndPaged.safePage} limit={ERP_PAGE_SIZE} total={vendors.length} onPageChange={setVndPage} />
          </section>
        )}

        {view === 'customer_statement' && (
          <ErpCustomerStatementView
            customers={customers}
            initialCustomerId={statementCustomerId}
            canConvert={canConvert}
            onJumpToInvoices={() => setView('invoices')}
          />
        )}

        {view === 'credit_memos' && canConvert && (
          <ErpCreditMemosView
            customers={customers}
            canManage={canConvert}
            onChanged={() => loadSummary()}
          />
        )}

        {view === 'payable_report' && canPurchasing && (
          <ErpPayableReportView onUpdated={() => loadSummary()} />
        )}

        {view === 'payment_breakdown' && canAccounting && <ErpPaymentBreakdownView />}
        {view === 'income_breakdown' && canAccounting && <ErpIncomeBreakdownView />}
        {view === 'accounting_setup' && canAccounting && <ErpAccountingSetupView />}
        {view === 'profit_loss' && canAccounting && <ErpProfitAndLossView />}
        {view === 'cash_flow' && canAccounting && <ErpCashFlowView />}
        {view === 'balance_sheet' && canAccounting && <ErpBalanceSheetView />}

        {/* Modals */}
        <ErpCustomerModal
          open={custModal.open}
          customerId={custModal.id}
          onClose={() => setCustModal({ open: false, id: 0 })}
          onSaved={(saved) => {
            loadCustomers(custQ, custStageFilter);
            loadSummary();
            if (custModal.pickForSo && saved?.customer_id) {
              handleCustomerSelectChange(saved.customer_id, true);
            } else if (custModal.pickForQuote && saved?.customer_id) {
              setQuoteCustomerId(saved.customer_id);
              populateCustomerDefaults(saved.customer_id, 'quote', true);
            }
          }}
        />

        {canPurchasing && (
          <ErpVendorModal
            open={vndModal.open}
            vendor={vndModal.vendor}
            onClose={() => setVndModal({ open: false, vendor: null })}
            onSaved={(saved) => {
              loadVendors(vndQ);
              loadSummary();
              if (vndModal.pickForPo && saved?.vendor_id) {
                applyVendorToPo(saved);
              }
            }}
          />
        )}

        {canPurchasing && (
          <ErpVendorPickerModal
            open={vendorPickerOpen}
            selectedVendorId={poVendorId}
            initialVendors={vendors}
            onClose={() => setVendorPickerOpen(false)}
            onCreateVendor={() => setVndModal({ open: true, vendor: null, pickForPo: true })}
            onSelect={(v) => {
              if (!poLocked) {
                applyVendorToPo(v);
              }
            }}
          />
        )}

        {canPurchasing && (
          <ErpProductModal
            open={prodModalOpen}
            onClose={() => setProdModalOpen(false)}
            onSaved={() => {
              loadSummary();
            }}
          />
        )}

        <ErpCustomerPickerModal
          open={customerPickerModal.open}
          selectedCustomerId={customerPickerModal.target === 'quote' ? quoteCustomerId : soCustomerId}
          initialCustomers={customers}
          onClose={() => setCustomerPickerModal({ open: false, target: 'so' })}
          onCreateCustomer={() =>
            setCustModal({
              open: true,
              id: 0,
              ...(customerPickerModal.target === 'quote' ? { pickForQuote: true } : { pickForSo: true }),
            })
          }
          onSelect={(c) => {
            const isQuoteLocked = !canEditQuotes || quoteStatus === 'Converted';
            if (customerPickerModal.target === 'quote' && !isQuoteLocked) {
              applyCustomerPick(c, 'quote');
            } else if (customerPickerModal.target === 'so' && !soLocked) {
              applyCustomerPick(c, 'so');
            }
          }}
        />

        <ErpProductPickerModal
          open={pickerModal.open}
          canCreateProduct={canPurchasing}
          onClose={() => setPickerModal({ open: false, target: 'so' })}
          onOpenNewProduct={() => setProdModalOpen(true)}
          onSelect={(p) => {
            const item: ErpLineItem = {
              product_id: p.id,
              sku: p.sku || '',
              description: p.name + (p.description && p.description !== p.name ? ` - ${p.description}` : ''),
              pack_qty: 1,
              qty: 1,
              outstanding_qty: 1,
              unit_price: p.final_price || 0,
              discount_pct: 0,
              location: p.default_location || 'MAIN WAREHOUSE',
            };
            if (pickerModal.target === 'so') setSoItems((prev) => [...prev, item]);
            else if (pickerModal.target === 'quote') setQuoteItems((prev) => [...prev, item]);
            else if (pickerModal.target === 'inv') setInvItems((prev) => [...prev, item]);
            else setPoItems((prev) => [...prev, item]);
          }}
        />

        <ErpDocumentViewerModal
          open={docViewer.open}
          docType={docViewer.docType}
          docId={docViewer.docId}
          onClose={() => setDocViewer({ open: false, docType: 'inv', docId: 0 })}
        />

        {canConvert && (
          <ErpConvertSoModal
            open={convertModalOpen}
            customers={customers}
            onClose={() => setConvertModalOpen(false)}
            onConverted={() => {
              loadSummary();
              if (view === 'invoices') {
                loadInvoices();
              } else {
                setView('invoices');
              }
            }}
          />
        )}

        <Modal
          open={verifyModal.open}
          onClose={() => setVerifyModal({ open: false, so: null })}
          title={`Review & Verify ${verifyModal.so?.so_code || 'Sales Order'}`}
          subtitle="Approve this Sales Order before it can be converted to an Invoice, or request changes"
          icon={<ShieldCheck />}
          tone="teal"
          size="md"
          footer={
            <>
              <button
                type="button"
                onClick={() => setVerifyModal({ open: false, so: null })}
                className="cust-btn cust-btn--secondary"
              >
                Cancel
              </button>
              <button
                type="button"
                disabled={busyAction}
                onClick={() => handleVerifySoDecision('request_changes')}
                className="cust-btn cust-btn--amber"
              >
                <XCircle /> Request Changes
              </button>
              <button
                type="button"
                disabled={busyAction}
                onClick={() => handleVerifySoDecision('verify')}
                className="cust-btn cust-btn--primary"
              >
                <ShieldCheck /> {busyAction ? 'Saving...' : 'Verify Sales Order'}
              </button>
            </>
          }
        >
          <div className="cust-modal-panel erp-modal-panel--flush">
            <div className="cust-modal-section-label">Verification Decision</div>
            <div className="space-y-3 text-sm">
              {verifyModal.so?.status && (
                <div className="flex items-center justify-between gap-2">
                  <span className="cust-label" style={{ marginBottom: 0 }}>Current Status</span>
                  <StatusBadge status={verifyModal.so.status} />
                </div>
              )}
              <div>
                <label className="cust-label">Verification / Review Notes</label>
                <textarea
                  rows={3}
                  placeholder="Optional approval notes, or specific adjustments requested from Sales Agent..."
                  value={verifyNotes}
                  onChange={(e) => setVerifyNotes(e.target.value)}
                  className="cust-input erp-textarea"
                />
              </div>
            </div>
          </div>
        </Modal>

        <Modal
          open={receiveModal.open}
          onClose={() => setReceiveModal({ open: false, poId: 0, poCode: '' })}
          title={`Receive PO ${receiveModal.poCode} into Inventory`}
          subtitle="Record supplier invoice reference and inventory arrival date"
          icon={<ArrowDownToLine />}
          tone="amber"
          size="sm"
          footer={
            <>
              <button
                type="button"
                onClick={() => setReceiveModal({ open: false, poId: 0, poCode: '' })}
                className="cust-btn cust-btn--secondary"
              >
                Cancel
              </button>
              <button
                type="button"
                disabled={busyAction}
                onClick={handleReceivePo}
                className="cust-btn cust-btn--amber"
              >
                {busyAction ? 'Creating...' : 'Create Receiving Note'}
              </button>
            </>
          }
        >
          <div className="cust-modal-panel erp-modal-panel--flush">
            <div className="cust-modal-section-label">Receiving Details</div>
            <div className="space-y-3 text-sm">
              <div>
                <label className="cust-label">Supplier Invoice / Reference # <span className="cust-req">*</span></label>
                <input
                  type="text"
                  value={recSupInv}
                  onChange={(e) => setRecSupInv(e.target.value)}
                  className="cust-input"
                  autoFocus
                />
              </div>
              <div>
                <label className="cust-label">Receive Date</label>
                <input
                  type="date"
                  value={recDate}
                  onChange={(e) => setRecDate(e.target.value)}
                  className="cust-input"
                />
              </div>
              <div>
                <label className="cust-label">Notes</label>
                <textarea
                  rows={2}
                  value={recNotes}
                  onChange={(e) => setRecNotes(e.target.value)}
                  className="cust-input erp-textarea"
                />
              </div>
            </div>
          </div>
        </Modal>

        {/* Cancel Invoice Modal */}
        <Modal
          open={cancelInvModal.open}
          onClose={() => !busyAction && setCancelInvModal({ open: false, invoiceId: 0, invoiceNo: '' })}
          title={`Cancel Invoice ${cancelInvModal.invoiceNo}`}
          subtitle="Cancels this Invoice and automatically marks its linked Sales Order and Tracker entry Cancelled"
          icon={<XCircle />}
          tone="rose"
          size="sm"
          footer={
            <>
              <button type="button" disabled={busyAction} onClick={() => setCancelInvModal({ open: false, invoiceId: 0, invoiceNo: '' })} className="cust-btn cust-btn--secondary">Close</button>
              <button
                type="button"
                disabled={busyAction}
                onClick={async () => {
                  if (!cancelInvReason.trim()) {
                    notify('Cancellation reason is required.', 'warning');
                    return;
                  }
                  setBusyAction(true);
                  try {
                    const res = await erpService.cancelInvoice(cancelInvModal.invoiceId, cancelInvReason.trim());
                    if (res?.success) {
                      notify('Invoice, source Sales Order, and Tracker cancelled.', 'success');
                      setCancelInvModal({ open: false, invoiceId: 0, invoiceNo: '' });
                      loadSummary();
                      loadInvoices();
                      setView('invoices');
                    }
                  } catch (err: any) {
                    notify(err?.message || 'Unable to cancel invoice.', 'error');
                  } finally {
                    setBusyAction(false);
                  }
                }}
                className="cust-btn cust-btn--danger"
              >
                {busyAction ? 'Cancelling...' : 'Confirm Cancellation'}
              </button>
            </>
          }
        >
          <div className="space-y-3">
            <label className="cust-label">Cancellation Reason <span className="cust-req">*</span></label>
            <textarea
              rows={3}
              required
              placeholder="Explain why this invoice and Sales Order are being cancelled..."
              value={cancelInvReason}
              onChange={(e) => setCancelInvReason(e.target.value)}
              className="cust-input"
            />
          </div>
        </Modal>

        {/* Sales Order Cancellation Request / Review Modal */}
        <Modal
          open={soCancelReqModal.open}
          onClose={() => !busyAction && setSoCancelReqModal({ open: false, soId: 0, soCode: '', mode: 'request' })}
          title={soCancelReqModal.mode === 'respond' ? `Review Cancel Request · ${soCancelReqModal.soCode}` : `Request Cancellation · ${soCancelReqModal.soCode}`}
          subtitle={soCancelReqModal.mode === 'respond' ? 'Approve to cancel the replicated Invoice, Sales Order, and Tracker entry' : 'Notify Accounting & Admin Sales to cancel this converted order and its invoice'}
          icon={<XCircle />}
          tone="amber"
          size="sm"
          footer={
            soCancelReqModal.mode === 'respond' ? (
              <>
                <button
                  type="button"
                  disabled={busyAction}
                  onClick={async () => {
                    setBusyAction(true);
                    try {
                      const res = await erpService.respondCancelRequest(soCancelReqModal.soId, 'reject', soCancelReqReason);
                      if (res?.success) {
                        notify('Cancellation request declined.', 'info');
                        setSoCancelReqModal({ open: false, soId: 0, soCode: '', mode: 'request' });
                        loadSalesOrders();
                      }
                    } catch (err: any) {
                      notify(err?.message || 'Failed to decline request.', 'error');
                    } finally {
                      setBusyAction(false);
                    }
                  }}
                  className="cust-btn cust-btn--secondary"
                >
                  Decline Request
                </button>
                <button
                  type="button"
                  disabled={busyAction}
                  onClick={async () => {
                    setBusyAction(true);
                    try {
                      const res = await erpService.respondCancelRequest(soCancelReqModal.soId, 'approve', soCancelReqReason);
                      if (res?.success) {
                        notify('Approved! Invoice, Sales Order & Tracker cancelled.', 'success');
                        setSoCancelReqModal({ open: false, soId: 0, soCode: '', mode: 'request' });
                        loadSummary();
                        loadSalesOrders();
                      }
                    } catch (err: any) {
                      notify(err?.message || 'Unable to approve cancellation.', 'error');
                    } finally {
                      setBusyAction(false);
                    }
                  }}
                  className="cust-btn cust-btn--danger"
                >
                  Approve &amp; Cancel Both
                </button>
              </>
            ) : (
              <>
                <button type="button" disabled={busyAction} onClick={() => setSoCancelReqModal({ open: false, soId: 0, soCode: '', mode: 'request' })} className="cust-btn cust-btn--secondary">Close</button>
                <button
                  type="button"
                  disabled={busyAction}
                  onClick={async () => {
                    if (!soCancelReqReason.trim()) {
                      notify('Reason is required.', 'warning');
                      return;
                    }
                    setBusyAction(true);
                    try {
                      const res = await erpService.requestSalesOrderCancel(soCancelReqModal.soId, soCancelReqReason.trim());
                      if (res?.success) {
                        notify('Cancellation request sent to Accounting & Admin Sales.', 'success');
                        setSoCancelReqModal({ open: false, soId: 0, soCode: '', mode: 'request' });
                        loadSummary();
                        loadSalesOrders();
                      }
                    } catch (err: any) {
                      notify(err?.message || 'Unable to submit request.', 'error');
                    } finally {
                      setBusyAction(false);
                    }
                  }}
                  className="cust-btn cust-btn--danger"
                >
                  Submit Cancel Request
                </button>
              </>
            )
          }
        >
          <div className="space-y-3">
            <label className="cust-label">Reason / Notes <span className="cust-req">*</span></label>
            <textarea
              rows={3}
              value={soCancelReqReason}
              onChange={(e) => setSoCancelReqReason(e.target.value)}
              placeholder="Enter reason for cancelling this replicated order..."
              className="cust-input"
            />
          </div>
        </Modal>

        {/* Apply Store Credit to Open Invoice Modal */}
        <Modal
          open={applyCreditModal.open}
          onClose={() => !busyAction && setApplyCreditModal({ open: false, notes: '' })}
          title={`Apply Customer Store Credit -> ${invNo}`}
          subtitle="Apply combined Store Credit oldest-first or pick specific Credit Memo(s) and custom partial amounts"
          icon={<Wallet />}
          tone="teal"
          size="lg"
          footer={
            <>
              <button type="button" disabled={busyAction} onClick={() => setApplyCreditModal({ open: false, notes: '' })} className="cust-btn cust-btn--secondary">Cancel</button>
              <button
                type="button"
                disabled={busyAction}
                onClick={async () => {
                  const invBal = Math.max(0, round2(invTotals.total - invDetailMeta.amountPaid - invDetailMeta.creditApplied));
                  const prev = computeCreditPlanPreview(invDetailMeta.availableStoreCredits, invBal, applyCreditPlan);
                  if (prev.appliedAmount <= 0.004) {
                    notify('Select at least one Credit Memo or enter a valid amount to apply.', 'warning');
                    return;
                  }
                  setBusyAction(true);
                  try {
                    const res = await erpService.applyCreditPlan({
                      target_type: 'ERP_INVOICE',
                      target_id: invId,
                      plan: {
                        allocation: applyCreditPlan.allocation,
                        requested_amount: prev.appliedAmount,
                        items: applyCreditPlan.items,
                      },
                      notes: applyCreditModal.notes,
                      application_type: 'Store Credit Applied',
                    });
                    if (res?.success) {
                      notify(`Applied ${fmtMoney(res?.data?.applied_total ?? prev.appliedAmount)} in Store Credit to ${invNo}.`, 'success');
                      setApplyCreditModal({ open: false, notes: '' });
                      loadSummary();
                      openInvoiceDetail(invId);
                    }
                  } catch (err: any) {
                    notify(err?.message || 'Unable to apply Store Credit.', 'error');
                  } finally {
                    setBusyAction(false);
                  }
                }}
                className="cust-btn cust-btn--primary"
              >
                <Wallet />
                <span>{busyAction ? 'Applying...' : 'Apply Store Credit'}</span>
              </button>
            </>
          }
        >
          <div className="space-y-3">
            <ErpCreditPlanSelector
              credits={invDetailMeta.availableStoreCredits}
              orderTotal={Math.max(0, round2(invTotals.total - invDetailMeta.amountPaid - invDetailMeta.creditApplied))}
              plan={applyCreditPlan}
              onChange={setApplyCreditPlan}
              modeVariant="apply"
            />
            <div>
              <label className="cust-label">Application Notes</label>
              <input
                type="text"
                value={applyCreditModal.notes}
                onChange={(e) => setApplyCreditModal((prev) => ({ ...prev, notes: e.target.value }))}
                className="cust-input"
              />
            </div>
          </div>
        </Modal>

        {/* Reverse Applied Credit Memo on Invoice Modal */}
        <Modal
          open={reverseAppModal.open}
          onClose={() => !busyAction && setReverseAppModal({ open: false, appId: 0, creditNo: '', amount: 0 })}
          title={`Reverse ${reverseAppModal.creditNo} from ${invNo}`}
          subtitle="Restores the applied credit back to Available Store Credit and reopens the Invoice balance"
          icon={<RotateCcw />}
          tone="amber"
          size="sm"
          footer={
            <>
              <button
                type="button"
                disabled={busyAction}
                onClick={() => setReverseAppModal({ open: false, appId: 0, creditNo: '', amount: 0 })}
                className="cust-btn cust-btn--secondary"
              >
                Cancel
              </button>
              <button
                type="button"
                disabled={busyAction}
                onClick={async () => {
                  if (!reverseAppReason.trim()) {
                    notify('Reversal reason is required.', 'warning');
                    return;
                  }
                  setBusyAction(true);
                  try {
                    const res = await erpService.reverseCreditApp(reverseAppModal.appId, reverseAppReason.trim());
                    if (res?.success) {
                      notify(`Reversed ${fmtMoney(reverseAppModal.amount)} back to ${reverseAppModal.creditNo}.`, 'success');
                      setReverseAppModal({ open: false, appId: 0, creditNo: '', amount: 0 });
                      loadSummary();
                      openInvoiceDetail(invId);
                    }
                  } catch (err: any) {
                    notify(err?.message || 'Unable to reverse Credit Memo.', 'error');
                  } finally {
                    setBusyAction(false);
                  }
                }}
                className="cust-btn cust-btn--amber"
              >
                <RotateCcw />
                <span>{busyAction ? 'Reversing...' : `Reverse ${fmtMoney(reverseAppModal.amount)}`}</span>
              </button>
            </>
          }
        >
          <div className="space-y-3">
            <label className="cust-label">Reversal Reason <span className="cust-req">*</span></label>
            <textarea
              rows={3}
              value={reverseAppReason}
              onChange={(e) => setReverseAppReason(e.target.value)}
              placeholder="e.g., Customer prefers to hold store credit for next month's order..."
              className="cust-input"
            />
          </div>
        </Modal>

        {/* Verify Invoice Paid Modal (Accounting & Admin Only) */}
        <Modal
          open={verifyPaidModal.open}
          onClose={() => !busyAction && setVerifyPaidModal({ open: false, invoiceId: 0, invoiceNo: '', totalAmount: 0, balanceDue: 0 })}
          title={`Verify Invoice Paid — ${verifyPaidModal.invoiceNo}`}
          subtitle="Confirm full payment verification as Accounting or Admin and sync Main Tracker"
          icon={<CheckCircle2 />}
          tone="teal"
          size="sm"
          footer={
            <>
              <button
                type="button"
                disabled={busyAction}
                onClick={() => setVerifyPaidModal({ open: false, invoiceId: 0, invoiceNo: '', totalAmount: 0, balanceDue: 0 })}
                className="cust-btn cust-btn--secondary"
              >
                Cancel
              </button>
              <button
                type="button"
                disabled={busyAction}
                onClick={handleVerifyInvoicePaid}
                className="cust-btn cust-btn--teal"
              >
                <CheckCircle2 />
                <span>{busyAction ? 'Verifying...' : 'Confirm & Mark Paid'}</span>
              </button>
            </>
          }
        >
          <div className="space-y-3">
            <div className="cust-info-banner">
              <ShieldCheck className="w-4 h-4 shrink-0" />
              <div className="text-sm">
                Total: <strong>{fmtMoney(verifyPaidModal.totalAmount)}</strong> • Balance Due: <strong>{fmtMoney(verifyPaidModal.balanceDue)}</strong>
              </div>
            </div>
            <div>
              <label className="cust-label" htmlFor="erp-verify-paid-method">Payment Method</label>
              <select
                id="erp-verify-paid-method"
                value={verifyPaidMethod}
                onChange={(e) => setVerifyPaidMethod(e.target.value)}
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
              <label className="cust-label" htmlFor="erp-verify-paid-notes">Verification Notes (Optional)</label>
              <textarea
                id="erp-verify-paid-notes"
                rows={2}
                value={verifyPaidNotes}
                onChange={(e) => setVerifyPaidNotes(e.target.value)}
                placeholder="e.g., Cleared bank deposit / check # verified"
                className="cust-input"
              />
            </div>
          </div>
        </Modal>
      </div>
    </div>
  );
};

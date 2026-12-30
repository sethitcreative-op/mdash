import { createPortal } from 'react-dom';
import React, { useCallback, useEffect, useRef, useState } from 'react';
import { useLocation, useNavigate, useSearchParams } from 'react-router-dom';
import {
  Search,
  FileSpreadsheet,
  Receipt,
  Package,
  PieChart,
  Plus,
  CheckCircle2,
  AlertTriangle,
  BarChart3,
  BookOpen,
  LayoutGrid,
  Building2,
  CreditCard,
  Landmark,
  Scale,
  TrendingUp,
  FileText,
  X,
  ChevronDown,
} from 'lucide-react';
import { useAuth } from '../../context/AuthContext';
import { useToast } from '../../context/ToastContext';
import { erpService } from '../../services';
import { todayMdy, todayYmd } from '../../lib/format';
import { DELIVERY_STATUS_OPTIONS, normalizeSelectOption } from '../../lib/trackerOptions';
import {
  ErpConvertSoModal,
  ErpCustomerModal,
  ErpCustomerPickerModal,
  ErpProductPickerModal,
  ErpVendorModal,
  ErpVendorPickerModal,
} from './ErpModals';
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
  type SoCreditReservationRow,
  computeCreditPlanPreview,
  round2,
} from './ErpCreditPlanSelector';
import { ErpCustomerStatementView } from './ErpStatementAndCreditView';
import {
  ErpAccountingSetupView,
  ErpBalanceSheetView,
  ErpCashFlowView,
  ErpIncomeBreakdownView,
  ErpPaymentBreakdownView,
  ErpProfitAndLossView,
} from './ErpAccountingViews';
import { ErpPayableReportView } from './ErpPayableReportView';
import { ERP_PAGE_SIZE, computeTotals } from './erpHelpers';
import { ErpHubView } from './ErpHubView';
import { ErpVendorsView } from './ErpDirectoryViews';
import { ErpQuoteEditorView, ErpQuotesListView } from './ErpQuotesViews';
import { ErpSalesOrderEditorView, ErpSalesOrdersListView } from './ErpSalesOrdersViews';
import { ErpInvoiceEditorView, ErpInvoicesListView } from './ErpInvoicesViews';
import { ErpBulkInvoiceStatusModal } from './ErpBulkInvoiceStatusModal';
import {
  ErpPurchaseOrderEditorView,
  ErpPurchaseOrdersListView,
} from './ErpPurchasingViews';
import { ErpWorkflowModals } from './ErpWorkflowModals';
import './erp.css';

export const OneUpErpPage: React.FC = () => {
  const { user } = useAuth();
  const { notify } = useToast();
  const navigate = useNavigate();
  const location = useLocation();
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
  const initialView: ErpView =
    (!canPurchasing && isPurchasingView(initialViewParam)) ||
    (!canAccounting && isAccountingView(initialViewParam))
      ? 'hub'
      : initialViewParam;
  const [topbarSlot, setTopbarSlot] = useState<HTMLElement | null>(null);
  useEffect(() => {
    setTopbarSlot(document.getElementById('erp-topbar-slot'));
  }, []);
  const [view, setViewState] = useState<ErpView>(initialView);

  const loadedUrlInvIdRef = useRef(0);
  const loadedUrlCustActionRef = useRef('');
  const urlViewParam = searchParams.get('view') as ErpView | null;
  const prevUrlViewParamRef = useRef<ErpView | null>(urlViewParam);
  const [notifHighlight, setNotifHighlight] = useState<{
    kind: 'so' | 'inv' | 'quote' | 'po';
    id: number;
    code: string;
    trigger: number;
  } | null>(null);
  const [notifFetchPending, setNotifFetchPending] = useState(false);
  const lastNotifNavKeyRef = useRef('');
  const fallbackSearchTriggerRef = useRef(0);
  const scrolledTriggerRef = useRef(0);

  const setView = useCallback(
    (next: ErpView) => {
      if (next === 'customers') {
        setNewDropdownOpen(false);
        setOpenNavGroup(null);
        navigate('/customers');
        return;
      }
      if (next === 'credit_memos') {
        setNewDropdownOpen(false);
        setOpenNavGroup(null);
        navigate('/credit-memos');
        return;
      }
      if (!canPurchasing && isPurchasingView(next)) {
        notify('Purchasing modules are restricted from Sales Agents.', 'warning');
        return;
      }
      if (!canAccounting && isAccountingView(next)) {
        notify('Accounting financial reports are restricted to Accounting and Admin.', 'warning');
        return;
      }
      if (next !== 'edit_invoice') {
        loadedUrlInvIdRef.current = 0;
      }
      setViewState(next);
      setSearchParams({ view: next }, { replace: true });
    },
    [canPurchasing, canAccounting, canConvert, navigate, notify, setSearchParams]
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

  // Client-side pagination per directory/table view
  const [quotePage, setQuotePage] = useState(1);
  const [soPage, setSoPage] = useState(1);
  const [invPage, setInvPage] = useState(1);
  const [poPage, setPoPage] = useState(1);
  const [vndPage, setVndPage] = useState(1);

  // Modals
  const [custModal, setCustModal] = useState<{ open: boolean; id: number; pickForSo?: boolean; pickForQuote?: boolean }>({ open: false, id: 0 });
  const [vndModal, setVndModal] = useState<{ open: boolean; vendor: ErpVendor | null; pickForPo?: boolean }>({ open: false, vendor: null });
  const [statementCustomerId, setStatementCustomerId] = useState<number>(0);
  const [cancelInvModal, setCancelInvModal] = useState<{ open: boolean; invoiceId: number; invoiceNo: string }>({ open: false, invoiceId: 0, invoiceNo: '' });
  const [cancelInvReason, setCancelInvReason] = useState('');
  const [soCancelReqModal, setSoCancelReqModal] = useState<{ open: boolean; soId: number; soCode: string; mode: 'request' | 'respond' }>({ open: false, soId: 0, soCode: '', mode: 'request' });
  const [soCancelReqReason, setSoCancelReqReason] = useState('');
  const [applyCreditModal, setApplyCreditModal] = useState<{ open: boolean; notes: string }>({ open: false, notes: '' });
  const [applyCreditPlan, setApplyCreditPlan] = useState<SoCreditPlan>({ mode: 'use', allocation: 'auto', requested_amount: 0, items: [] });
  const [reverseAppModal, setReverseAppModal] = useState<{ open: boolean; appId: number; creditNo: string; amount: number }>({ open: false, appId: 0, creditNo: '', amount: 0 });
  const [reverseAppReason, setReverseAppReason] = useState('');
  const [verifyPaidModal, setVerifyPaidModal] = useState<{
    open: boolean;
    invoiceId: number;
    invoiceNo: string;
    totalAmount: number;
    balanceDue: number;
    customerName?: string;
    customerEmail?: string;
  }>({ open: false, invoiceId: 0, invoiceNo: '', totalAmount: 0, balanceDue: 0, customerName: '', customerEmail: '' });
  const [verifyPaidMethod, setVerifyPaidMethod] = useState('Verified Paid');
  const [verifyPaidNotes, setVerifyPaidNotes] = useState('');
  const [verifyPaidRef, setVerifyPaidRef] = useState('');
  const [verifyPaidSendEmail, setVerifyPaidSendEmail] = useState(false);
  const [verifyPaidToEmail, setVerifyPaidToEmail] = useState('');
  const [verifyPaidCcEmails, setVerifyPaidCcEmails] = useState('');
  const [verifyPaidSubject, setVerifyPaidSubject] = useState('');
  const [verifyPaidMessage, setVerifyPaidMessage] = useState('');
  const [selectedInvIds, setSelectedInvIds] = useState<number[]>([]);
  const [bulkInvStatusModal, setBulkInvStatusModal] = useState<{
    open: boolean;
    targetStatus: 'Paid' | 'Cancelled';
    invoiceIds: number[];
  }>({ open: false, targetStatus: 'Paid', invoiceIds: [] });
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
  const [zeroPriceModal, setZeroPriceModal] = useState<{
    open: boolean;
    source: 'editor' | 'list';
    soId: number;
    soCode: string;
    overrideStatus?: string;
    targetLabel: string;
    items: { description: string; qty: number }[];
  }>({
    open: false,
    source: 'editor',
    soId: 0,
    soCode: '',
    targetLabel: 'Submit Anyway ($0.00)',
    items: [],
  });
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
  const [invDeliveryStatus, setInvDeliveryStatus] = useState('');
  const [invTrackingNumber, setInvTrackingNumber] = useState('');
  const [invTrackingBusy, setInvTrackingBusy] = useState(false);
  const [invItems, setInvItems] = useState<ErpLineItem[]>([]);
  const [invVerifiedByName, setInvVerifiedByName] = useState('');
  const [invVerifiedAt, setInvVerifiedAt] = useState('');
  const [invPaymentVerifiedByName, setInvPaymentVerifiedByName] = useState('');
  const [invPaymentVerifiedAt, setInvPaymentVerifiedAt] = useState('');
  const [invCustomerEmail, setInvCustomerEmail] = useState('');
  const [invTrackerId, setInvTrackerId] = useState(0);
  const [invTrackerUrl, setInvTrackerUrl] = useState('');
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

  const loadCustomers = useCallback((qVal = '', stageVal = 'All') => {
    erpService.listCustomers(qVal, stageVal)
      .then((res) => setCustomers(res?.data || []))
      .catch(() => { });
  }, []);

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

  useEffect(() => {
    loadSummary();
  }, [loadSummary]);

  useEffect(() => {
    const notifState = location.state as { notifTrigger?: number; notifId?: number } | null;
    const notifTrigger = Number(notifState?.notifTrigger || 0);
    const rawView = (searchParams.get('view') as ErpView | null) || 'hub';
    const allowedView: ErpView =
      (!canPurchasing && isPurchasingView(rawView)) || (!canAccounting && isAccountingView(rawView))
        ? 'hub'
        : rawView;

    const hSoId = Number(searchParams.get('highlight_so') || 0);
    const hSoCode = (searchParams.get('so_code') || '').trim();
    const hInvId = Number(searchParams.get('highlight_invoice') || 0);
    const hInvNo = (searchParams.get('invoice_no') || '').trim();
    const hQuoteId = Number(searchParams.get('highlight_quote') || 0);
    const hQuoteCode = (searchParams.get('quote_code') || '').trim();
    const hPoId = Number(searchParams.get('highlight_po') || 0);
    const hPoCode = (searchParams.get('po_code') || '').trim();
    const hasHighlight =
      hSoId > 0 || hSoCode !== '' || hInvId > 0 || hInvNo !== '' || hQuoteId > 0 || hQuoteCode !== '' || hPoId > 0 || hPoCode !== '';

    const viewChanged = prevUrlViewParamRef.current !== urlViewParam;
    if (viewChanged) {
      prevUrlViewParamRef.current = urlViewParam;
      if (allowedView !== 'edit_invoice') {
        loadedUrlInvIdRef.current = 0;
      }
      setViewState(allowedView);
    }

    const navKey = `${location.key}|${notifTrigger}|${location.search}`;
    if ((notifTrigger > 0 || hasHighlight) && lastNotifNavKeyRef.current !== navKey) {
      lastNotifNavKeyRef.current = navKey;
      const triggerTs = notifTrigger || Date.now();
      if (allowedView !== 'edit_invoice') {
        loadedUrlInvIdRef.current = 0;
      }
      setViewState(allowedView);
      setDocViewer({ open: false, docType: 'inv', docId: 0 });
      setVerifyModal({ open: false, so: null });
      setCancelInvModal({ open: false, invoiceId: 0, invoiceNo: '' });
      setSoCancelReqModal({ open: false, soId: 0, soCode: '', mode: 'request' });
      setConvertModalOpen(false);
      setVerifyPaidModal({ open: false, invoiceId: 0, invoiceNo: '', totalAmount: 0, balanceDue: 0 });
      setApplyCreditModal({ open: false, notes: '' });
      setReverseAppModal({ open: false, appId: 0, creditNo: '', amount: 0 });
      setPreviewDoc(null);
      setNewDropdownOpen(false);
      setOpenNavGroup(null);

      if (allowedView === 'sales_orders') {
        setSoQ('');
        setSoStatusFilter('All');
        setSoPage(1);
        setNotifHighlight(hSoId > 0 || hSoCode ? { kind: 'so', id: hSoId, code: hSoCode, trigger: triggerTs } : null);
        setNotifFetchPending(true);
        erpService
          .listSalesOrders('', 'All')
          .then((res) => setSoList(res?.data || []))
          .catch(() => { })
          .finally(() => setNotifFetchPending(false));
      } else if (allowedView === 'invoices') {
        setInvQ('');
        setInvBucket('all');
        setInvPage(1);
        setNotifHighlight(hInvId > 0 || hInvNo ? { kind: 'inv', id: hInvId, code: hInvNo, trigger: triggerTs } : null);
        setNotifFetchPending(true);
        erpService
          .listInvoices('all', '')
          .then((res) => setInvData(res?.data || { buckets: {}, rows: [] }))
          .catch(() => { })
          .finally(() => setNotifFetchPending(false));
      } else if (allowedView === 'quotes') {
        setQuoteQ('');
        setQuoteStatusFilter('All');
        setQuotePage(1);
        setNotifHighlight(hQuoteId > 0 || hQuoteCode ? { kind: 'quote', id: hQuoteId, code: hQuoteCode, trigger: triggerTs } : null);
        setNotifFetchPending(true);
        erpService
          .listQuotes('', 'All')
          .then((res) => setQuoteList(res?.data || []))
          .catch(() => { })
          .finally(() => setNotifFetchPending(false));
      } else if (allowedView === 'purchase_orders' && canPurchasing) {
        setPoQ('');
        setPoStatusFilter('All');
        setPoPage(1);
        setNotifHighlight(hPoId > 0 || hPoCode ? { kind: 'po', id: hPoId, code: hPoCode, trigger: triggerTs } : null);
        setNotifFetchPending(true);
        erpService
          .listPurchaseOrders('', 'All')
          .then((res) => setPoList(res?.data || []))
          .catch(() => { })
          .finally(() => setNotifFetchPending(false));
      } else {
        setNotifHighlight(null);
      }
    }
  }, [searchParams, urlViewParam, location.key, location.search, location.state, canPurchasing, canAccounting]);

  useEffect(() => {
    if (!notifHighlight || notifFetchPending) return;
    const normCode = (val: unknown) => String(val ?? '').trim().replace(/^#/, '').toUpperCase();
    const targetCode = normCode(notifHighlight.code);

    let list: any[] = [];
    let currentPage = 1;
    let setPageFn: (p: number) => void = () => {};
    let rowDomId = '';

    if (notifHighlight.kind === 'so' && view === 'sales_orders') {
      list = soList;
      currentPage = soPage;
      setPageFn = setSoPage;
      const idx = list.findIndex(
        (r) =>
          (notifHighlight.id > 0 && Number(r.so_header_id) === notifHighlight.id) ||
          (targetCode !== '' && normCode(r.so_code) === targetCode)
      );
      if (idx >= 0) {
        const targetPage = Math.floor(idx / ERP_PAGE_SIZE) + 1;
        if (currentPage !== targetPage) {
          setPageFn(targetPage);
          return;
        }
        rowDomId = `so-${list[idx].so_header_id}`;
      } else if (targetCode !== '' && soQ === '' && fallbackSearchTriggerRef.current !== notifHighlight.trigger) {
        fallbackSearchTriggerRef.current = notifHighlight.trigger;
        setSoQ(notifHighlight.code);
        return;
      }
    } else if (notifHighlight.kind === 'inv' && view === 'invoices') {
      list = invData.rows || [];
      currentPage = invPage;
      setPageFn = setInvPage;
      const idx = list.findIndex(
        (r) =>
          (notifHighlight.id > 0 && Number(r.invoice_id) === notifHighlight.id) ||
          (targetCode !== '' && normCode(r.invoice_no) === targetCode)
      );
      if (idx >= 0) {
        const targetPage = Math.floor(idx / ERP_PAGE_SIZE) + 1;
        if (currentPage !== targetPage) {
          setPageFn(targetPage);
          return;
        }
        rowDomId = `inv-${list[idx].invoice_id}`;
      } else if (targetCode !== '' && invQ === '' && fallbackSearchTriggerRef.current !== notifHighlight.trigger) {
        fallbackSearchTriggerRef.current = notifHighlight.trigger;
        setInvQ(notifHighlight.code);
        return;
      }
    } else if (notifHighlight.kind === 'quote' && view === 'quotes') {
      list = quoteList;
      currentPage = quotePage;
      setPageFn = setQuotePage;
      const idx = list.findIndex(
        (r) =>
          (notifHighlight.id > 0 && Number(r.quote_id) === notifHighlight.id) ||
          (targetCode !== '' && normCode(r.quote_code) === targetCode)
      );
      if (idx >= 0) {
        const targetPage = Math.floor(idx / ERP_PAGE_SIZE) + 1;
        if (currentPage !== targetPage) {
          setPageFn(targetPage);
          return;
        }
        rowDomId = `quote-${list[idx].quote_id}`;
      } else if (targetCode !== '' && quoteQ === '' && fallbackSearchTriggerRef.current !== notifHighlight.trigger) {
        fallbackSearchTriggerRef.current = notifHighlight.trigger;
        setQuoteQ(notifHighlight.code);
        return;
      }
    } else if (notifHighlight.kind === 'po' && view === 'purchase_orders') {
      list = poList;
      currentPage = poPage;
      setPageFn = setPoPage;
      const idx = list.findIndex(
        (r) =>
          (notifHighlight.id > 0 && Number(r.po_id) === notifHighlight.id) ||
          (targetCode !== '' && normCode(r.po_code) === targetCode)
      );
      if (idx >= 0) {
        const targetPage = Math.floor(idx / ERP_PAGE_SIZE) + 1;
        if (currentPage !== targetPage) {
          setPageFn(targetPage);
          return;
        }
        rowDomId = `po-${list[idx].po_id}`;
      } else if (targetCode !== '' && poQ === '' && fallbackSearchTriggerRef.current !== notifHighlight.trigger) {
        fallbackSearchTriggerRef.current = notifHighlight.trigger;
        setPoQ(notifHighlight.code);
        return;
      }
    }

    if (rowDomId && scrolledTriggerRef.current !== notifHighlight.trigger) {
      const triggerVal = notifHighlight.trigger;
      const t = window.setTimeout(() => {
        const el = document.querySelector(`[data-notif-row-id="${rowDomId}"]`);
        if (el) {
          scrolledTriggerRef.current = triggerVal;
          el.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
      }, 60);
      return () => window.clearTimeout(t);
    }
  }, [notifHighlight, notifFetchPending, view, soList, soPage, soQ, invData.rows, invPage, invQ, quoteList, quotePage, quoteQ, poList, poPage, poQ]);

  useEffect(() => {
    if (view === 'quotes') {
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
    else if (view === 'customer_statement' || view === 'new_quote' || view === 'new_sales_order') {
      loadCustomers('', 'All');
    }
  }, [view, quoteQ, quoteStatusFilter, vndQ, soQ, soStatusFilter, invBucket, invQ, poQ, poStatusFilter, loadCustomers, loadQuotes, loadVendors, loadSalesOrders, loadInvoices, loadPurchaseOrders]);

  // Products, Customers & Credit Memos moved to canonical pages — redirect legacy ?view=* links
  useEffect(() => {
    if (view === 'products') {
      navigate('/products', { replace: true });
      return;
    }
    if (view === 'credit_memos') {
      const forward = new URLSearchParams();
      const cidParam = Number(searchParams.get('customer_id') || 0);
      if (cidParam > 0) forward.set('customer_id', String(cidParam));
      const qParam = searchParams.get('q');
      if (qParam) forward.set('q', qParam);
      const statusParam = searchParams.get('status');
      if (statusParam) forward.set('status', statusParam);
      const actionParam = searchParams.get('action');
      if (actionParam) forward.set('action', actionParam);
      const qs = forward.toString();
      navigate(`/credit-memos${qs ? `?${qs}` : ''}`, { replace: true });
      return;
    }
    if (view === 'customers') {
      const actionParam = searchParams.get('action');
      const cidParam = Number(searchParams.get('customer_id') || 0);
      if (actionParam === 'statement' && cidParam > 0) {
        setStatementCustomerId(cidParam);
        setView('customer_statement');
        return;
      }
      const forward = new URLSearchParams();
      if (cidParam > 0) forward.set('customer_id', String(cidParam));
      const qParam = searchParams.get('q');
      if (qParam) forward.set('q', qParam);
      const stageParam = searchParams.get('stage');
      if (stageParam) forward.set('stage', stageParam);
      const qs = forward.toString();
      navigate(`/customers${qs ? `?${qs}` : ''}`, { replace: true });
    }
  }, [view, searchParams, navigate, setView]);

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
      setInvDeliveryStatus(normalizeSelectOption(d.delivery_status, DELIVERY_STATUS_OPTIONS));
      setInvTrackingNumber(d.tracking_number || '');
      setInvItems(d.items || []);
      setInvVerifiedByName(d.verified_by_name || '');
      setInvVerifiedAt(d.verified_at || '');
      setInvPaymentVerifiedByName(d.payment_verified_by_name || '');
      setInvPaymentVerifiedAt(d.payment_verified_at || '');
      setInvCustomerEmail(d.customer_email || '');
      setInvTrackerId(Number(d.tracker_id || 0));
      setInvTrackerUrl(d.tracker_url || '');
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
    const rawCustParam = Number(searchParams.get('customer_id') || 0);

    if (viewParam === 'edit_invoice' && rawInvParam > 0 && loadedUrlInvIdRef.current !== rawInvParam) {
      openInvoiceDetail(rawInvParam, false);
    } else if (viewParam === 'edit_invoice' && rawInvParam <= 0 && invId <= 0) {
      setView('invoices');
    }

    const custActionKey = rawCustParam > 0 ? `${viewParam || ''}:${rawCustParam}` : '';
    if (custActionKey && loadedUrlCustActionRef.current !== custActionKey) {
      if (viewParam === 'new_sales_order') {
        loadedUrlCustActionRef.current = custActionKey;
        openNewSalesOrder(rawCustParam);
      } else if (viewParam === 'new_quote' && canEditQuotes) {
        loadedUrlCustActionRef.current = custActionKey;
        openNewQuote(rawCustParam);
      } else if (viewParam === 'customer_statement') {
        loadedUrlCustActionRef.current = custActionKey;
        setStatementCustomerId(rawCustParam);
        setViewState('customer_statement');
      }
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [searchParams, invId, openInvoiceDetail, setView, canEditQuotes]);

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

  const handleSaveSo = async (overrideStatus?: string, skipZeroPriceCheck = false) => {
    const validItems = soItems.filter((it) => it.description.trim() !== '');
    if (!soCustomerId) {
      notify('Please select a Customer / Pharmacy.', 'warning');
      return;
    }
    if (!validItems.length) {
      notify('Please add at least one product line item.', 'warning');
      return;
    }
    const targetStatus = overrideStatus || soStatus;
    const zeroPriceItems = validItems.filter((it) => (Number(it.unit_price) || 0) <= 0);
    if (
      !skipZeroPriceCheck &&
      zeroPriceItems.length > 0 &&
      ['Pending Verification', 'Verified', 'Confirmed'].includes(targetStatus)
    ) {
      setZeroPriceModal({
        open: true,
        source: 'editor',
        soId: soHeaderId,
        soCode,
        overrideStatus,
        targetLabel: targetStatus === 'Pending Verification' ? 'Submit Anyway ($0.00)' : 'Save Anyway ($0.00)',
        items: zeroPriceItems.map((it) => ({
          description: it.description,
          qty: Number(it.qty) || 0,
        })),
      });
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
        status: targetStatus,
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
        const draftZeroNote =
          targetStatus === 'Open' && zeroPriceItems.length > 0
            ? ` (${zeroPriceItems.length} item(s) still at $0.00)`
            : '';
        notify(
          overrideStatus === 'Pending Verification'
            ? 'Sales Order submitted for Admin Sales verification.'
            : `${res.message || 'Sales Order saved.'}${draftZeroNote}`,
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

  const handleSubmitSoForVerification = async (id: number, skipZeroPriceCheck = false) => {
    if (!skipZeroPriceCheck) {
      const listed = soList.find((r) => Number(r.so_header_id) === id);
      if (Number(listed?.zero_price_count || 0) > 0) {
        setBusyAction(true);
        try {
          const detail = await erpService.getSalesOrderDetail(id);
          const rawItems = Array.isArray(detail?.data?.items) ? detail.data.items : [];
          const zeroItems = rawItems.filter((it: any) => (Number(it.unit_price) || 0) <= 0);
          setZeroPriceModal({
            open: true,
            source: 'list',
            soId: id,
            soCode: String(listed?.so_code || detail?.data?.so_code || ''),
            targetLabel: 'Submit Anyway ($0.00)',
            items: zeroItems.map((it: any) => ({
              description: String(it.description || it.sku || 'Line item'),
              qty: Number(it.qty) || 0,
            })),
          });
        } catch (err: any) {
          notify(err?.message || 'Unable to inspect sales order items.', 'error');
        } finally {
          setBusyAction(false);
        }
        return;
      }
    }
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
        ...(invStatus !== 'Draft'
          ? { delivery_status: invDeliveryStatus, tracking_number: invTrackingNumber }
          : {}),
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

  const handleSaveInvoiceTracking = async () => {
    if (invId <= 0) return;
    setInvTrackingBusy(true);
    try {
      const res = await erpService.updateInvoiceTracking(invId, invDeliveryStatus, invTrackingNumber);
      if (res?.success) {
        if (res.data?.tracker_id) {
          setInvTrackerId(Number(res.data.tracker_id));
        }
        notify(res.message || 'Delivery & tracking details saved.', 'success');
        loadInvoices();
      } else {
        notify(res?.message || 'Unable to update tracking details.', 'error');
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to update tracking details.', 'error');
    } finally {
      setInvTrackingBusy(false);
    }
  };

  const handleVerifyInvoicePaid = async () => {
    if (!canVerifyPaid || verifyPaidModal.invoiceId <= 0) {
      notify('Only Accounting and Admin can verify an invoice as Paid.', 'warning');
      return;
    }
    if (verifyPaidSendEmail && !verifyPaidToEmail.trim()) {
      notify('Please enter a recipient email address to send the confirmation email (or uncheck Send Email).', 'warning');
      return;
    }
    setBusyAction(true);
    try {
      const targetId = verifyPaidModal.invoiceId;
      const res = await erpService.verifyInvoicePaid(
        targetId,
        verifyPaidMethod,
        verifyPaidNotes,
        verifyPaidRef,
        verifyPaidSendEmail
          ? {
              send_email: true,
              to_email: verifyPaidToEmail.trim(),
              cc_emails: verifyPaidCcEmails.trim(),
              email_subject: verifyPaidSubject.trim(),
              email_message: verifyPaidMessage.trim(),
            }
          : { send_email: false }
      );
      if (res?.success) {
        const emailResult = res.data?.email_result;
        const emailFailed = Boolean(emailResult?.requested && !emailResult?.sent);
        notify(
          res.message || 'Invoice payment verified as Paid and synced to Tracker.',
          emailFailed ? 'warning' : 'success'
        );
        setVerifyPaidModal({
          open: false,
          invoiceId: 0,
          invoiceNo: '',
          totalAmount: 0,
          balanceDue: 0,
          customerName: '',
          customerEmail: '',
        });
        setVerifyPaidMethod('Verified Paid');
        setVerifyPaidNotes('');
        setVerifyPaidRef('');
        setVerifyPaidSendEmail(false);
        setVerifyPaidToEmail('');
        setVerifyPaidCcEmails('');
        setVerifyPaidSubject('');
        setVerifyPaidMessage('');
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
      else if (item.target === 'new_product_modal') navigate('/products?action=new');
      else if (item.target === 'convert_so_modal') {
        loadCustomers('', 'All');
        setConvertModalOpen(true);
      }
    } else if (item.type === 'link') {
      if (item.target === 'products_new') navigate('/products?action=new');
      else if (String(item.id).includes('tracker')) navigate('/trackers');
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
      ],
    },
    {
      key: 'purchasing',
      label: 'Purchasing',
      hide: !canPurchasing,
      icon: <Package />,
      items: [
        { key: 'purchase_orders', label: 'Purchase Orders', icon: <Receipt />, count: summary?.open_po_count, matches: ['purchase_orders', 'new_purchase_order'] },
        {
          key: 'payable_report',
          label: 'Receiving & Payables',
          icon: <Package />,
          count: summary?.unpaid_payables_count || summary?.pending_rn_count || undefined,
          matches: ['payable_report', 'receiving_notes'],
        },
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
              <nav className="cust-tabs erp-nav-tabs" aria-label="Operations Hub Modules">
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

        {view === 'hub' && (
          <ErpHubView
            summary={summary}
            isAgent={isAgent}
            canEditQuotes={canEditQuotes}
            canPurchasing={canPurchasing}
            canConvert={canConvert}
            canAccounting={canAccounting}
            onSetView={setView}
            onNavigateAging={() => navigate('/aging')}
            onOpenNewVendor={() => setVndModal({ open: true, vendor: null })}
            onOpenNewProduct={() => navigate('/products?action=new')}
            onOpenConvertSo={() => {
              loadCustomers('', 'All');
              setConvertModalOpen(true);
            }}
            onOpenNewCustomer={() => setCustModal({ open: true, id: 0 })}
            onOpenNewQuote={() => openNewQuote()}
            onOpenNewSalesOrder={() => openNewSalesOrder()}
            onOpenNewPurchaseOrder={() => openNewPurchaseOrder()}
          />
        )}

        {view === 'quotes' && (
          <ErpQuotesListView
            quoteList={quoteList}
            quoteQ={quoteQ}
            quoteStatusFilter={quoteStatusFilter}
            quotePage={quotePage}
            canEditQuotes={canEditQuotes}
            busyAction={busyAction}
            highlightQuoteId={notifHighlight?.kind === 'quote' ? notifHighlight.id : 0}
            highlightQuoteCode={notifHighlight?.kind === 'quote' ? notifHighlight.code : ''}
            onClearHighlight={() => setNotifHighlight(null)}
            onQuoteQChange={setQuoteQ}
            onQuoteStatusFilterChange={setQuoteStatusFilter}
            onQuotePageChange={setQuotePage}
            onOpenNewQuote={() => openNewQuote()}
            onOpenEditQuote={openEditQuote}
            onConvertQuoteToSo={handleConvertQuoteToSo}
            onViewPdf={(docType, docId) => setDocViewer({ open: true, docType, docId })}
          />
        )}

        {view === 'new_quote' && (
          <ErpQuoteEditorView
            customers={customers}
            canEditQuotes={canEditQuotes}
            busyAction={busyAction}
            quoteId={quoteId}
            quoteCode={quoteCode}
            quoteCustomerId={quoteCustomerId}
            quoteRecipient={quoteRecipient}
            quoteAddress={quoteAddress}
            quoteDate={quoteDate}
            quoteExpiryDate={quoteExpiryDate}
            quoteTerms={quoteTerms}
            quoteStatus={quoteStatus}
            quoteDiscRate={quoteDiscRate}
            quoteDocNote={quoteDocNote}
            quoteAttachFile={quoteAttachFile}
            quoteItems={quoteItems}
            quoteConvertedSoNo={quoteConvertedSoNo}
            onCustomerChange={setQuoteCustomerId}
            onSelectCustomer={(c) => applyCustomerPick(c, 'quote')}
            onPopulateCustomerDefaults={(cid) => populateCustomerDefaults(cid, 'quote', false)}
            onRecipientChange={setQuoteRecipient}
            onAddressChange={setQuoteAddress}
            onDateChange={setQuoteDate}
            onExpiryDateChange={setQuoteExpiryDate}
            onTermsChange={setQuoteTerms}
            onStatusChange={setQuoteStatus}
            onDiscRateChange={setQuoteDiscRate}
            onDocNoteChange={setQuoteDocNote}
            onItemsChange={setQuoteItems}
            onUploadAttachment={(file) => handleUploadAttachment('quote', file)}
            onClearAttachment={() => setQuoteAttachFile('')}
            onOpenCreateCustomer={canConvert ? () => setCustModal({ open: true, id: 0, pickForQuote: true }) : undefined}
            onOpenProductPicker={() => setPickerModal({ open: true, target: 'quote' })}
            onViewPdf={(docId) => setDocViewer({ open: true, docType: 'quote', docId })}
            onConvertQuoteToSo={handleConvertQuoteToSo}
            onBackToQuotes={() => setView('quotes')}
            onSaveQuote={handleSaveQuote}
          />
        )}

        {view === 'new_sales_order' && (
          <ErpSalesOrderEditorView
            customers={customers}
            isAgent={isAgent}
            canVerifySo={canVerifySo}
            canConvert={canConvert}
            busyAction={busyAction}
            soHeaderId={soHeaderId}
            soCode={soCode}
            soCustomerId={soCustomerId}
            soRecipient={soRecipient}
            soAddress={soAddress}
            soPoNum={soPoNum}
            soOrderDate={soOrderDate}
            soDelivDate={soDelivDate}
            soTerms={soTerms}
            soStatus={soStatus}
            soDiscRate={soDiscRate}
            soDocNote={soDocNote}
            soAttachFile={soAttachFile}
            soItems={soItems}
            soLocked={soLocked}
            soSubmittedByName={soSubmittedByName}
            soSubmittedAt={soSubmittedAt}
            soVerifiedByName={soVerifiedByName}
            soVerifiedAt={soVerifiedAt}
            soVerificationNotes={soVerificationNotes}
            soCreditPlan={soCreditPlan}
            soAvailableCredits={soAvailableCredits}
            soOtherReservations={soOtherReservations}
            onCustomerChange={(cid) => handleCustomerSelectChange(cid)}
            onSelectCustomer={(c) => applyCustomerPick(c, 'so')}
            onRecipientChange={setSoRecipient}
            onAddressChange={setSoAddress}
            onPoNumChange={setSoPoNum}
            onOrderDateChange={setSoOrderDate}
            onDelivDateChange={setSoDelivDate}
            onStatusChange={setSoStatus}
            onTermsChange={setSoTerms}
            onDiscRateChange={setSoDiscRate}
            onDocNoteChange={setSoDocNote}
            onItemsChange={setSoItems}
            onCreditPlanChange={setSoCreditPlan}
            onUploadAttachment={(file) => handleUploadAttachment('so', file)}
            onClearAttachment={() => setSoAttachFile('')}
            onOpenCreateCustomer={canConvert ? () => setCustModal({ open: true, id: 0, pickForSo: true }) : undefined}
            onOpenProductPicker={() => setPickerModal({ open: true, target: 'so' })}
            onViewPdf={(docId) => setDocViewer({ open: true, docType: 'so', docId })}
            onOpenVerifyModal={() => {
              setVerifyNotes(soVerificationNotes || '');
              const zeroCount = soItems.filter(
                (it) => it.description.trim() !== '' && (Number(it.unit_price) || 0) <= 0
              ).length;
              setVerifyModal({
                open: true,
                so: { so_header_id: soHeaderId, so_code: soCode, status: soStatus, zero_price_count: zeroCount },
              });
            }}
            onOpenConvertModal={() => {
              loadCustomers('', 'All');
              setConvertModalOpen(true);
            }}
            onOpenCancelReqModal={() => {
              setSoCancelReqReason('');
              setSoCancelReqModal({ open: true, soId: soHeaderId, soCode, mode: 'request' });
            }}
            onBackToList={() => setView('sales_orders')}
            onOpenPreview={() => setPreviewDoc('so')}
            onSaveSo={handleSaveSo}
          />
        )}

        {view === 'sales_orders' && (
          <ErpSalesOrdersListView
            soList={soList}
            soQ={soQ}
            soStatusFilter={soStatusFilter}
            soPage={soPage}
            isAgent={isAgent}
            canVerifySo={canVerifySo}
            canConvert={canConvert}
            busyAction={busyAction}
            highlightSoId={notifHighlight?.kind === 'so' ? notifHighlight.id : 0}
            highlightSoCode={notifHighlight?.kind === 'so' ? notifHighlight.code : ''}
            onClearHighlight={() => setNotifHighlight(null)}
            onSoQChange={setSoQ}
            onSoStatusFilterChange={setSoStatusFilter}
            onSoPageChange={setSoPage}
            onOpenConvertSo={() => {
              loadCustomers('', 'All');
              setConvertModalOpen(true);
            }}
            onOpenNewSalesOrder={() => openNewSalesOrder()}
            onOpenEditSalesOrder={openEditSalesOrder}
            onSubmitForVerification={handleSubmitSoForVerification}
            onOpenVerifyModal={(r) => {
              setVerifyNotes(r.verification_notes || '');
              setVerifyModal({ open: true, so: r });
            }}
            onOpenCancelReqModal={(r) => {
              setSoCancelReqReason(r.cancel_request_reason || '');
              setSoCancelReqModal({
                open: true,
                soId: r.so_header_id,
                soCode: r.so_code,
                mode: canConvert && r.cancel_request_status === 'Pending' ? 'respond' : 'request',
              });
            }}
            onViewPdf={(docType, docId) => setDocViewer({ open: true, docType, docId })}
          />
        )}

        {view === 'invoices' && (
          <ErpInvoicesListView
            invData={invData}
            invBucket={invBucket}
            invQ={invQ}
            invPage={invPage}
            isAgent={isAgent}
            canConvert={canConvert}
            canVerifyPaid={canVerifyPaid}
            highlightInvoiceId={notifHighlight?.kind === 'inv' ? notifHighlight.id : 0}
            highlightInvoiceNo={notifHighlight?.kind === 'inv' ? notifHighlight.code : ''}
            onClearHighlight={() => setNotifHighlight(null)}
            onInvBucketChange={setInvBucket}
            onInvQChange={setInvQ}
            onInvPageChange={setInvPage}
            onOpenConvertSo={() => {
              loadCustomers('', 'All');
              setConvertModalOpen(true);
            }}
            onOpenVerifyPaid={(r, balDue) => {
              const custEmail = String(r.customer_email || '').trim();
              const invNum = String(r.invoice_no || '');
              setVerifyPaidMethod(r.payment_method || 'Verified Paid');
              setVerifyPaidNotes('');
              setVerifyPaidRef('');
              setVerifyPaidToEmail(custEmail);
              setVerifyPaidCcEmails('');
              setVerifyPaidSubject(`Payment Confirmation: Invoice ${invNum} Paid`);
              setVerifyPaidMessage('');
              setVerifyPaidSendEmail(Boolean(custEmail));
              setVerifyPaidModal({
                open: true,
                invoiceId: Number(r.invoice_id),
                invoiceNo: invNum,
                totalAmount: Number(r.total_amount || 0),
                balanceDue: Number(balDue || 0),
                customerName: String(r.customer_name || ''),
                customerEmail: custEmail,
              });
            }}
            onOpenInvoiceDetail={openInvoiceDetail}
            onViewPdf={(docType, docId) => setDocViewer({ open: true, docType, docId })}
            selectedIds={selectedInvIds}
            onToggleSelect={(id) =>
              setSelectedInvIds((prev) =>
                prev.includes(id) ? prev.filter((x) => x !== id) : [...prev, id]
              )
            }
            onToggleSelectAllPage={(pageIds, checked) =>
              setSelectedInvIds((prev) => {
                if (checked) {
                  return Array.from(new Set([...prev, ...pageIds]));
                }
                const pageSet = new Set(pageIds);
                return prev.filter((id) => !pageSet.has(id));
              })
            }
            onClearSelection={() => setSelectedInvIds([])}
            onOpenBulkStatus={(targetStatus, ids) =>
              setBulkInvStatusModal({ open: true, targetStatus, invoiceIds: ids })
            }
          />
        )}

        {view === 'edit_invoice' && (
          <ErpInvoiceEditorView
            customers={customers}
            canConvert={canConvert}
            canVerifyPaid={canVerifyPaid}
            busyAction={busyAction}
            invId={invId}
            invNo={invNo}
            invCustomerId={invCustomerId}
            invSourceSoCode={invSourceSoCode}
            invDate={invDate}
            invDueDate={invDueDate}
            invTerms={invTerms}
            invStatus={invStatus}
            invOriginalStatus={invOriginalStatus}
            invIsVerified={invIsVerified}
            invDiscRate={invDiscRate}
            invDocNote={invDocNote}
            invDeliveryStatus={invDeliveryStatus}
            invTrackingNumber={invTrackingNumber}
            invTrackingBusy={invTrackingBusy}
            invItems={invItems}
            invVerifiedByName={invVerifiedByName}
            invVerifiedAt={invVerifiedAt}
            invPaymentVerifiedByName={invPaymentVerifiedByName}
            invPaymentVerifiedAt={invPaymentVerifiedAt}
            invTrackerId={invTrackerId}
            invTrackerUrl={invTrackerUrl}
            invDownloadUrl={invDownloadUrl}
            invDetailMeta={invDetailMeta}
            onCustomerChange={setInvCustomerId}
            onPopulateCustomerDefaults={(cid) => populateCustomerDefaults(cid, 'inv', false)}
            onTermsChange={setInvTerms}
            onDateChange={setInvDate}
            onDueDateChange={setInvDueDate}
            onStatusChange={setInvStatus}
            onIsVerifiedChange={setInvIsVerified}
            onDiscRateChange={setInvDiscRate}
            onDocNoteChange={setInvDocNote}
            onDeliveryStatusChange={setInvDeliveryStatus}
            onTrackingNumberChange={setInvTrackingNumber}
            onSaveTracking={handleSaveInvoiceTracking}
            onItemsChange={setInvItems}
            onViewPdf={(docId) => setDocViewer({ open: true, docType: 'inv', docId })}
            onBackToList={() => setView('invoices')}
            onOpenVerifyPaid={(balDue) => {
              const matchedCust = customers.find((c) => Number(c.customer_id) === Number(invCustomerId));
              const custEmail = String(invCustomerEmail || matchedCust?.customer_email || '').trim();
              const custName = String(matchedCust?.customer_name || '');
              setVerifyPaidMethod(invDetailMeta.paymentMethod || 'Verified Paid');
              setVerifyPaidNotes('');
              setVerifyPaidRef('');
              setVerifyPaidToEmail(custEmail);
              setVerifyPaidCcEmails('');
              setVerifyPaidSubject(`Payment Confirmation: Invoice ${invNo} Paid`);
              setVerifyPaidMessage('');
              setVerifyPaidSendEmail(Boolean(custEmail));
              setVerifyPaidModal({
                open: true,
                invoiceId: invId,
                invoiceNo: invNo,
                totalAmount: Number(invTotals.total || 0),
                balanceDue: balDue,
                customerName: custName,
                customerEmail: custEmail,
              });
            }}
            onOpenCancelInvoice={() => {
              setCancelInvReason('');
              setCancelInvModal({ open: true, invoiceId: invId, invoiceNo: invNo });
            }}
            onSaveInvoice={handleSaveInvoice}
            onOpenApplyCredit={(plan, notes) => {
              setApplyCreditPlan(plan);
              setApplyCreditModal({ open: true, notes });
            }}
            onOpenReverseCreditApp={(app) => {
              setReverseAppReason('Customer decided to save Credit Memo for another order');
              setReverseAppModal({
                open: true,
                appId: Number(app.app_id),
                creditNo: String(app.credit_no || `CM-${app.creditmemo_id}`),
                amount: Number(app.applied_amount || 0),
              });
            }}
            onOpenProductPicker={() => setPickerModal({ open: true, target: 'inv' })}
          />
        )}

        {view === 'new_purchase_order' && canPurchasing && (
          <ErpPurchaseOrderEditorView
            vendors={vendors}
            busyAction={busyAction}
            poId={poId}
            poCode={poCode}
            poVendorId={poVendorId}
            poAddress={poAddress}
            poRecipient={poRecipient}
            poRefNum={poRefNum}
            poDate={poDate}
            poTerms={poTerms}
            poDiscRate={poDiscRate}
            poDocNote={poDocNote}
            poAttachFile={poAttachFile}
            poItems={poItems}
            poLocked={poLocked}
            onVendorChange={setPoVendorId}
            onApplyVendorToPo={applyVendorToPo}
            onAddressChange={setPoAddress}
            onRecipientChange={setPoRecipient}
            onRefNumChange={setPoRefNum}
            onDateChange={setPoDate}
            onTermsChange={setPoTerms}
            onDiscRateChange={setPoDiscRate}
            onDocNoteChange={setPoDocNote}
            onItemsChange={setPoItems}
            onUploadAttachment={(file) => handleUploadAttachment('po', file)}
            onOpenVendorPicker={() => setVendorPickerOpen(true)}
            onOpenCreateVendor={() => setVndModal({ open: true, vendor: null, pickForPo: true })}
            onOpenProductPicker={() => setPickerModal({ open: true, target: 'po' })}
            onViewPdf={(docId) => setDocViewer({ open: true, docType: 'po', docId })}
            onBackToList={() => setView('purchase_orders')}
            onOpenPreview={() => setPreviewDoc('po')}
            onSavePo={handleSavePo}
          />
        )}

        {view === 'purchase_orders' && canPurchasing && (
          <ErpPurchaseOrdersListView
            poList={poList}
            poQ={poQ}
            poStatusFilter={poStatusFilter}
            poPage={poPage}
            highlightPoId={notifHighlight?.kind === 'po' ? notifHighlight.id : 0}
            highlightPoCode={notifHighlight?.kind === 'po' ? notifHighlight.code : ''}
            onClearHighlight={() => setNotifHighlight(null)}
            onPoQChange={setPoQ}
            onPoStatusFilterChange={setPoStatusFilter}
            onPoPageChange={setPoPage}
            onOpenNewPurchaseOrder={() => openNewPurchaseOrder()}
            onOpenEditPurchaseOrder={openEditPurchaseOrder}
            onOpenReceiveModal={(poIdVal, poCodeVal) => {
              setRecSupInv('');
              setRecDate(todayYmd());
              setRecNotes('');
              setReceiveModal({ open: true, poId: poIdVal, poCode: poCodeVal });
            }}
            onViewPdf={(docType, docId) => setDocViewer({ open: true, docType, docId })}
          />
        )}

        {view === 'vendors' && canPurchasing && (
          <ErpVendorsView
            vendors={vendors}
            vndQ={vndQ}
            vndPage={vndPage}
            onVndQChange={setVndQ}
            onVndPageChange={setVndPage}
            onNewVendor={() => setVndModal({ open: true, vendor: null })}
            onEditVendor={(v) => setVndModal({ open: true, vendor: v })}
            onNewPurchaseOrder={(vid) => openNewPurchaseOrder(vid)}
          />
        )}
        {view === 'customer_statement' && (
          <ErpCustomerStatementView
            customers={customers}
            initialCustomerId={statementCustomerId}
            canConvert={canConvert}
            onJumpToInvoices={() => setView('invoices')}
          />
        )}

        {(view === 'payable_report' || view === 'receiving_notes') && canPurchasing && (
          <ErpPayableReportView
            initialFilter={view === 'receiving_notes' ? 'to_bill' : 'all'}
            onUpdated={() => loadSummary()}
          />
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
            loadCustomers('', 'All');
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
          onOpenNewProduct={() => window.open('/products?action=new', '_blank', 'noopener,noreferrer')}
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
          onSelectMultiple={(products) => {
            const newItems: ErpLineItem[] = products.map((p) => ({
              product_id: p.id,
              sku: p.sku || '',
              description: p.name + (p.description && p.description !== p.name ? ` - ${p.description}` : ''),
              pack_qty: 1,
              qty: 1,
              outstanding_qty: 1,
              unit_price: p.final_price || 0,
              discount_pct: 0,
              location: p.default_location || 'MAIN WAREHOUSE',
            }));
            if (pickerModal.target === 'so') setSoItems((prev) => [...prev, ...newItems]);
            else if (pickerModal.target === 'quote') setQuoteItems((prev) => [...prev, ...newItems]);
            else if (pickerModal.target === 'inv') setInvItems((prev) => [...prev, ...newItems]);
            else setPoItems((prev) => [...prev, ...newItems]);
            notify(`Added ${newItems.length} ${newItems.length === 1 ? 'item' : 'items'} to line items.`, 'success');
          }}
        />

        <ErpDocumentViewerModal
          open={docViewer.open}
          docType={docViewer.docType}
          docId={docViewer.docId}
          onClose={() => setDocViewer({ open: false, docType: 'inv', docId: 0 })}
          onDocumentUpdated={() => {
            if (docViewer.docType === 'inv') {
              void loadInvoices();
            }
          }}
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

        <ErpWorkflowModals
          busyAction={busyAction}
          setBusyAction={setBusyAction}
          verifyModal={verifyModal}
          verifyNotes={verifyNotes}
          onCloseVerifyModal={() => setVerifyModal({ open: false, so: null })}
          onVerifyNotesChange={setVerifyNotes}
          onVerifySoDecision={handleVerifySoDecision}
          zeroPriceModal={zeroPriceModal}
          onCloseZeroPriceModal={() => setZeroPriceModal((prev) => ({ ...prev, open: false }))}
          onConfirmZeroPriceSubmit={() => {
            const modalSnapshot = zeroPriceModal;
            setZeroPriceModal((prev) => ({ ...prev, open: false }));
            if (modalSnapshot.source === 'list') {
              handleSubmitSoForVerification(modalSnapshot.soId, true);
            } else {
              handleSaveSo(modalSnapshot.overrideStatus, true);
            }
          }}
          receiveModal={receiveModal}
          recSupInv={recSupInv}
          recDate={recDate}
          recNotes={recNotes}
          onCloseReceiveModal={() => setReceiveModal({ open: false, poId: 0, poCode: '' })}
          onRecSupInvChange={setRecSupInv}
          onRecDateChange={setRecDate}
          onRecNotesChange={setRecNotes}
          onReceivePo={handleReceivePo}
          cancelInvModal={cancelInvModal}
          cancelInvReason={cancelInvReason}
          onCloseCancelInvModal={() => setCancelInvModal({ open: false, invoiceId: 0, invoiceNo: '' })}
          onCancelInvReasonChange={setCancelInvReason}
          onCancelledInvoice={() => {
            loadSummary();
            loadInvoices();
            setView('invoices');
          }}
          soCancelReqModal={soCancelReqModal}
          soCancelReqReason={soCancelReqReason}
          onCloseSoCancelReqModal={() => setSoCancelReqModal({ open: false, soId: 0, soCode: '', mode: 'request' })}
          onSoCancelReqReasonChange={setSoCancelReqReason}
          onSoCancelReqResolved={(reloadSummaryToo) => {
            if (reloadSummaryToo) loadSummary();
            loadSalesOrders();
          }}
          invId={invId}
          invNo={invNo}
          invTotalAmount={invTotals.total}
          invAmountPaid={invDetailMeta.amountPaid}
          invCreditApplied={invDetailMeta.creditApplied}
          availableStoreCredits={invDetailMeta.availableStoreCredits}
          applyCreditModal={applyCreditModal}
          applyCreditPlan={applyCreditPlan}
          onCloseApplyCreditModal={() => setApplyCreditModal({ open: false, notes: '' })}
          onApplyCreditNotesChange={(notes) => setApplyCreditModal((prev) => ({ ...prev, notes }))}
          onApplyCreditPlanChange={setApplyCreditPlan}
          onCreditApplied={() => {
            loadSummary();
            openInvoiceDetail(invId);
          }}
          reverseAppModal={reverseAppModal}
          reverseAppReason={reverseAppReason}
          onCloseReverseAppModal={() => setReverseAppModal({ open: false, appId: 0, creditNo: '', amount: 0 })}
          onReverseAppReasonChange={setReverseAppReason}
          onCreditReversed={() => {
            loadSummary();
            openInvoiceDetail(invId);
          }}
          verifyPaidModal={verifyPaidModal}
          verifyPaidMethod={verifyPaidMethod}
          verifyPaidNotes={verifyPaidNotes}
          verifyPaidRef={verifyPaidRef}
          verifyPaidSendEmail={verifyPaidSendEmail}
          verifyPaidToEmail={verifyPaidToEmail}
          verifyPaidCcEmails={verifyPaidCcEmails}
          verifyPaidSubject={verifyPaidSubject}
          verifyPaidMessage={verifyPaidMessage}
          onCloseVerifyPaidModal={() =>
            setVerifyPaidModal({
              open: false,
              invoiceId: 0,
              invoiceNo: '',
              totalAmount: 0,
              balanceDue: 0,
              customerName: '',
              customerEmail: '',
            })
          }
          onVerifyPaidMethodChange={setVerifyPaidMethod}
          onVerifyPaidNotesChange={setVerifyPaidNotes}
          onVerifyPaidRefChange={setVerifyPaidRef}
          onVerifyPaidSendEmailChange={setVerifyPaidSendEmail}
          onVerifyPaidToEmailChange={setVerifyPaidToEmail}
          onVerifyPaidCcEmailsChange={setVerifyPaidCcEmails}
          onVerifyPaidSubjectChange={setVerifyPaidSubject}
          onVerifyPaidMessageChange={setVerifyPaidMessage}
          onVerifyInvoicePaid={handleVerifyInvoicePaid}
        />

        <ErpBulkInvoiceStatusModal
          open={bulkInvStatusModal.open}
          initialTargetStatus={bulkInvStatusModal.targetStatus}
          initialInvoiceIds={bulkInvStatusModal.invoiceIds}
          onClose={() =>
            setBulkInvStatusModal((prev) => ({ ...prev, open: false }))
          }
          onCompleted={() => {
            setSelectedInvIds([]);
            loadSummary();
            loadInvoices();
          }}
        />
      </div>
    </div>
  );
};

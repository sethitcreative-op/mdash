import React, { useCallback, useEffect, useRef, useState } from 'react';
import { useNavigate, useSearchParams } from 'react-router-dom';
import {
  Search,
  MessageSquare,
  FileSpreadsheet,
  Receipt,
  Package,
  PieChart,
  BookOpen,
  Plus,
  Trash2,
  Upload,
  FileDown,
  RefreshCw,
  CheckCircle2,
  ArrowDownToLine,
  AlertTriangle,
  LayoutGrid,
  Users,
  Building2,
  Tag,
  Pencil,
  Eye,
  Sparkles,
  Paperclip,
  FilePlus2,
  X,
  ChevronDown,
  TrendingUp,
  Activity,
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
  ErpProductModal,
  ErpProductPickerModal,
  ErpVendorModal,
} from './ErpModals';
import type { CustomerRow, ErpLineItem, ErpProduct, ErpVendor } from '../../types';
import './erp.css';

type ErpView =
  | 'hub'
  | 'customers'
  | 'sales_orders'
  | 'new_sales_order'
  | 'invoices'
  | 'purchase_orders'
  | 'new_purchase_order'
  | 'receiving_notes'
  | 'vendors'
  | 'products';

const ERP_PAGE_SIZE = 20;

function greetingForHour(): string {
  const h = new Date().getHours();
  if (h < 12) return 'Good Morning';
  if (h < 18) return 'Good Afternoon';
  return 'Good Evening';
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

  const canConvert = user?.role === 'ADMIN' || user?.role === 'ACCOUNTING';

  const initialView = (searchParams.get('view') as ErpView) || 'hub';
  const [view, setViewState] = useState<ErpView>(initialView);

  const setView = useCallback(
    (next: ErpView) => {
      if (next === 'invoices' && !canConvert) {
        notify('Invoices Hub is restricted to Admin and Accounting.', 'warning');
        return;
      }
      setViewState(next);
      setSearchParams({ view: next }, { replace: true });
    },
    [canConvert, notify, setSearchParams]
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
  const [products, setProducts] = useState<ErpProduct[]>([]);

  // Lists & filters
  const [custQ, setCustQ] = useState('');
  const [vndQ, setVndQ] = useState('');
  const [prdQ, setPrdQ] = useState('');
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
  const [soPage, setSoPage] = useState(1);
  const [invPage, setInvPage] = useState(1);
  const [poPage, setPoPage] = useState(1);
  const [rnPage, setRnPage] = useState(1);
  const [vndPage, setVndPage] = useState(1);
  const [prdPage, setPrdPage] = useState(1);

  // Modals
  const [custModal, setCustModal] = useState<{ open: boolean; id: number; pickForSo?: boolean }>({ open: false, id: 0 });
  const [vndModal, setVndModal] = useState<{ open: boolean; vendor: ErpVendor | null; pickForPo?: boolean }>({ open: false, vendor: null });
  const [prodModalOpen, setProdModalOpen] = useState(false);
  const [pickerModal, setPickerModal] = useState<{ open: boolean; target: 'so' | 'po' }>({ open: false, target: 'so' });
  const [convertModalOpen, setConvertModalOpen] = useState(false);
  const [receiveModal, setReceiveModal] = useState<{ open: boolean; poId: number; poCode: string }>({ open: false, poId: 0, poCode: '' });
  const [recSupInv, setRecSupInv] = useState('');
  const [recDate, setRecDate] = useState(todayYmd());
  const [recNotes, setRecNotes] = useState('');
  const [busyAction, setBusyAction] = useState(false);
  const [newDropdownOpen, setNewDropdownOpen] = useState(false);
  const newDropdownRef = useRef<HTMLDivElement>(null);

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

  const loadCustomers = useCallback((qVal = custQ) => {
    erpService.listCustomers(qVal)
      .then((res) => setCustomers(res?.data || []))
      .catch(() => { });
  }, [custQ]);

  const loadVendors = useCallback((qVal = vndQ) => {
    erpService.listVendors(qVal)
      .then((res) => setVendors(res?.data || []))
      .catch(() => { });
  }, [vndQ]);

  const loadProducts = useCallback((qVal = prdQ) => {
    erpService.listProducts(qVal)
      .then((res) => setProducts(res?.data || []))
      .catch(() => { });
  }, [prdQ]);

  const loadSalesOrders = useCallback(() => {
    erpService.listSalesOrders(soQ, soStatusFilter)
      .then((res) => setSoList(res?.data || []))
      .catch(() => { });
  }, [soQ, soStatusFilter]);

  const loadInvoices = useCallback(() => {
    if (!canConvert) return;
    erpService.listInvoices(invBucket, invQ)
      .then((res) => setInvData(res?.data || { buckets: {}, rows: [] }))
      .catch(() => { });
  }, [canConvert, invBucket, invQ]);

  const loadPurchaseOrders = useCallback(() => {
    erpService.listPurchaseOrders(poQ, poStatusFilter)
      .then((res) => setPoList(res?.data || []))
      .catch(() => { });
  }, [poQ, poStatusFilter]);

  const loadReceivingNotes = useCallback(() => {
    erpService.listReceivingNotes(rnQ, rnStatusFilter)
      .then((res) => setRnList(res?.data || []))
      .catch(() => { });
  }, [rnQ, rnStatusFilter]);

  useEffect(() => {
    loadSummary();
  }, [loadSummary]);

  useEffect(() => {
    if (view === 'customers') loadCustomers(custQ);
    else if (view === 'vendors') loadVendors(vndQ);
    else if (view === 'products') loadProducts(prdQ);
    else if (view === 'sales_orders') {
      loadCustomers('');
      loadSalesOrders();
    } else if (view === 'invoices') {
      loadCustomers('');
      loadInvoices();
    } else if (view === 'purchase_orders') loadPurchaseOrders();
    else if (view === 'receiving_notes') loadReceivingNotes();
  }, [view, custQ, vndQ, prdQ, soQ, soStatusFilter, invBucket, invQ, poQ, poStatusFilter, rnQ, rnStatusFilter, loadCustomers, loadVendors, loadProducts, loadSalesOrders, loadInvoices, loadPurchaseOrders, loadReceivingNotes]);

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

  // New dropdown click outside effect
  useEffect(() => {
    if (!newDropdownOpen) return;
    const onMouseDown = (e: MouseEvent) => {
      if (newDropdownRef.current && !newDropdownRef.current.contains(e.target as Node)) {
        setNewDropdownOpen(false);
      }
    };
    const onKeyDown = (e: KeyboardEvent) => {
      if (e.key === 'Escape') {
        setNewDropdownOpen(false);
      }
    };
    document.addEventListener('mousedown', onMouseDown);
    window.addEventListener('keydown', onKeyDown);
    return () => {
      document.removeEventListener('mousedown', onMouseDown);
      window.removeEventListener('keydown', onKeyDown);
    };
  }, [newDropdownOpen]);

  // Helpers to open SO / PO Editors
  const openNewSalesOrder = async (presetCustId?: number) => {
    await erpService.listCustomers('').then((r) => setCustomers(r?.data || []));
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
    setView('new_sales_order');
    if (presetCustId) handleCustomerSelectChange(presetCustId, true);
  };

  const openEditSalesOrder = async (id: number) => {
    try {
      const [custRes, soRes] = await Promise.all([
        erpService.listCustomers(''),
        erpService.getSalesOrderDetail(id),
      ]);
      setCustomers(custRes?.data || []);
      const d = soRes?.data;
      if (!d) return;
      const locked = d.status === 'Converted';
      setSoHeaderId(d.so_header_id);
      setSoCode(d.so_code);
      setSoCustomerId(Number(d.customer_id) || '');
      setSoRecipient(d.recipient_contact || '');
      setSoAddress(d.shipping_address || d.billing_address || '');
      setSoPoNum(d.po_number || '');
      setSoOrderDate(d.order_date || todayYmd());
      setSoDelivDate(d.delivery_date || '');
      setSoTerms(d.payment_terms || 'Due on receipt');
      setSoStatus(locked ? 'Confirmed' : d.status || 'Open');
      setSoDiscRate(Number(d.discount_rate || 0));
      setSoDocNote(d.document_note || '');
      setSoAttachFile(d.attachment_file || '');
      setSoItems(d.items || []);
      setSoLocked(locked);
      setView('new_sales_order');
    } catch (err: any) {
      notify(err?.message || 'Unable to load sales order.', 'error');
    }
  };

  const handleCustomerSelectChange = async (cid: number, force = false) => {
    setSoCustomerId(cid);
    if (!cid) return;
    try {
      const res = await erpService.getCustomerDetail(cid);
      const d = res?.data;
      if (d && (force || soHeaderId === 0)) {
        const contact = d.customer_contact || d.contacts?.[0]?.contact_name || '';
        setSoRecipient(contact);
        setSoAddress(d.shipping_address || d.billing_address || '');
        setSoTerms(d.payment_terms_label || 'NET 30');
      }
    } catch {
      // ignore
    }
  };

  const openNewPurchaseOrder = async (presetVendorId?: number) => {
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

  const soTotals = computeTotals(soItems, soDiscRate);
  const poTotals = computeTotals(poItems, poDiscRate);

  const handleUploadAttachment = async (target: 'so' | 'po', file: File) => {
    try {
      const res = await erpService.uploadAttachment(file);
      if (res?.success && res.filename) {
        if (target === 'so') setSoAttachFile(res.filename);
        else setPoAttachFile(res.filename);
        notify('Attachment uploaded.', 'success');
      }
    } catch (err: any) {
      notify(err?.message || 'Attachment upload failed.', 'error');
    }
  };

  const handleSaveSo = async () => {
    const validItems = soItems.filter((it) => it.description.trim() !== '');
    if (!soCustomerId) {
      notify('Please select a Customer / Pharmacy.', 'warning');
      return;
    }
    if (!validItems.length) {
      notify('Please add at least one product line item.', 'warning');
      return;
    }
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
        status: soStatus,
        discount_rate: soDiscRate,
        document_note: soDocNote,
        attachment_file: soAttachFile,
        items: validItems,
      });
      if (res?.success) {
        notify(res.message || 'Sales Order saved.', 'success');
        loadSummary();
        setView('sales_orders');
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to save sales order.', 'error');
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
      else if (item.type === 'sales_order') openEditSalesOrder(item.id);
      else if (item.type === 'purchase_order') openEditPurchaseOrder(item.id);
      return;
    }
    if (item.type === 'view') {
      if (item.target === 'new_sales_order') openNewSalesOrder();
      else if (item.target === 'new_purchase_order') openNewPurchaseOrder();
      else setView(item.target);
    } else if (item.type === 'modal') {
      if (item.target === 'new_customer_modal') setCustModal({ open: true, id: 0 });
      else if (item.target === 'new_vendor_modal') setVndModal({ open: true, vendor: null });
      else if (item.target === 'new_product_modal') setProdModalOpen(true);
      else if (item.target === 'convert_so_modal') {
        loadCustomers('');
        setConvertModalOpen(true);
      }
    } else if (item.type === 'link') {
      if (String(item.id).includes('tracker')) navigate('/trackers');
      else if (String(item.id).includes('aging')) navigate('/aging');
      else if (String(item.id).includes('credit')) navigate('/credit-memos');
      else if (String(item.id).includes('user')) navigate('/users');
    }
  };

  const navTabs: { key: ErpView; label: string; hide?: boolean; icon: React.ReactNode; count?: number }[] = [
    { key: 'hub', label: 'Dashboard', icon: <LayoutGrid /> },
    { key: 'customers', label: 'Customers', icon: <Users />, count: summary?.customers_count },
    { key: 'sales_orders', label: 'Sales Orders', icon: <FileSpreadsheet />, count: summary?.open_so_count },
    { key: 'invoices', label: 'Invoices', hide: !canConvert, icon: <PieChart />, count: summary?.unpaid_inv_count },
    { key: 'purchase_orders', label: 'Purchase Orders', icon: <Receipt />, count: summary?.open_po_count },
    { key: 'receiving_notes', label: 'Receiving Notes', icon: <Package />, count: summary?.pending_rn_count },
    { key: 'vendors', label: 'Vendors', icon: <Building2 />, count: vendors.length > 0 ? vendors.length : undefined },
    { key: 'products', label: 'Products', icon: <Tag />, count: products.length > 0 ? products.length : undefined },
  ];

  // Derived paginated slices for each table view
  const soPaged = paginateItems(soList, soPage);
  const invRows = invData.rows || [];
  const invPaged = paginateItems(invRows, invPage);
  const poPaged = paginateItems(poList, poPage);
  const rnPaged = paginateItems(rnList, rnPage);
  const custPaged = paginateItems(customers, custPage);
  const vndPaged = paginateItems(vendors, vndPage);
  const prdPaged = paginateItems(products, prdPage);

  return (
    <div className="cust-page erp-page">
      <div className="cust-inner">
        {summary?.schema_ready === false && (
          <div className="cust-info-banner erp-schema-banner" role="alert">
            <AlertTriangle className="w-5 h-5 shrink-0" />
            <span>
              ERP schema migration (<code className="cust-mono">001_audit_and_oneup_erp.sql</code>) has not been executed yet in MySQL.
            </span>
          </div>
        )}

        {/* Page Header with Integrated Navigation and Search */}
        <header className="cust-header">
          <div className="cust-header__titles">
            <div className="erp-header-badges">
              <span className="cust-kicker">OneUp ERP Suite</span>
              <span className="cust-live-pill">Live ERP Workspace</span>
            </div>
            <h1 className="cust-title">OneUp ERP</h1>
            <p className="cust-subtitle">
              {greetingForHour()} {user?.full_name || 'User'} — unified sales orders, invoicing, purchasing, receiving, customers &amp; catalog
            </p>
          </div>
          <div className="cust-header__actions" ref={newDropdownRef}>
            <div className="relative">
              <button
                type="button"
                onClick={() => setNewDropdownOpen((v) => !v)}
                className="cust-btn cust-btn--primary"
              >
                <Plus /> New <ChevronDown className="w-4 h-4 ml-1" />
              </button>
              {newDropdownOpen && (
                <div className="absolute right-0 mt-2 w-56 bg-white dark:bg-slate-900 rounded-xl shadow-xl border border-slate-200 dark:border-slate-800 z-50 py-1">
                  <button
                    type="button"
                    onClick={() => {
                      setNewDropdownOpen(false);
                      setCustModal({ open: true, id: 0 });
                    }}
                    className="w-full px-4 py-2.5 text-left text-sm font-medium text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-800 flex items-center gap-2"
                  >
                    <Plus className="w-4 h-4 text-slate-400 dark:text-slate-500" /> New Customer
                  </button>
                  <button
                    type="button"
                    onClick={() => {
                      setNewDropdownOpen(false);
                      openNewSalesOrder();
                    }}
                    className="w-full px-4 py-2.5 text-left text-sm font-medium text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-800 flex items-center gap-2"
                  >
                    <Plus className="w-4 h-4 text-slate-400 dark:text-slate-500" /> New Sales Order
                  </button>
                  <button
                    type="button"
                    onClick={() => {
                      setNewDropdownOpen(false);
                      openNewPurchaseOrder();
                    }}
                    className="w-full px-4 py-2.5 text-left text-sm font-medium text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-800 flex items-center gap-2"
                  >
                    <Plus className="w-4 h-4 text-slate-400 dark:text-slate-500" /> New Purchase Order
                  </button>
                </div>
              )}
            </div>
          </div>
          {/* Integrated ERP Module Navigation */}
          <div className="cust-tabs erp-nav-tabs" role="tablist" aria-label="OneUp ERP Modules">
            {navTabs.filter((t) => !t.hide).map((t) => {
              const active =
                view === t.key ||
                (view === 'new_sales_order' && t.key === 'sales_orders') ||
                (view === 'new_purchase_order' && t.key === 'purchase_orders');
              return (
                <button
                  key={t.key}
                  type="button"
                  role="tab"
                  aria-selected={active}
                  onClick={() => setView(t.key)}
                  className={`cust-tab ${active ? 'cust-tab--active' : ''}`}
                >
                  {t.icon}
                  <span>{t.label}</span>
                  {t.count !== undefined && (
                    <span className="cust-tab__count">{t.count}</span>
                  )}
                </button>
              );
            })}
          </div>
          {/* Integrated Command Search Bar */}
          <div className="erp-header-search">
            <div className="erp-cmd-wrap">
              <div className="erp-cmd-box">
                <Search className="erp-cmd-icon" />
                <input
                  type="text"
                  value={cmdQuery}
                  onFocus={() => setCmdOpen(true)}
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
                  placeholder="Search customers, orders, purchase orders, or launch any ERP action..."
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
          </div>
        </header>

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
                  <div className="cust-stat__hint">Active directory accounts</div>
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
                  <div className="cust-stat__hint">Open &amp; confirmed orders</div>
                </div>
              </button>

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

              <button
                type="button"
                onClick={() => setView('invoices')}
                className="cust-stat cust-stat--violet erp-stat-btn"
              >
                <span className="cust-stat__icon"><PieChart /></span>
                <div className="min-w-0">
                  <div className="cust-stat__label">Unpaid Invoices</div>
                  <div className="cust-stat__value">{summary?.unpaid_inv_count ?? 0}</div>
                  <div className="cust-stat__hint">Accounting receivables</div>
                </div>
              </button>
            </div>

            {/* Dashboard Graph for Data Visualization */}
            <section className="cust-card">
              <div className="cust-card-head">
                <div className="cust-card-head__left">
                  <span className="cust-card-icon cust-card-icon--indigo"><TrendingUp /></span>
                  <div>
                    <h2 className="cust-card-title">Activity Overview</h2>
                    <p className="cust-card-sub">Real-time ERP activity trends and metrics</p>
                  </div>
                </div>
                <div className="cust-card-head__right">
                  <span className="cust-count-pill cust-count-pill--indigo">Live</span>
                </div>
              </div>

              <div className="cust-card-body">
                <div className="erp-graph-container">
                  <div className="erp-graph-placeholder">
                    <Activity className="w-16 h-16 text-slate-300 dark:text-slate-600 mx-auto mb-4" />
                    <p className="text-slate-500 dark:text-slate-400 text-sm font-medium">Activity graph visualization</p>
                    <p className="text-slate-400 dark:text-slate-500 text-xs mt-1">Sales, orders, and purchasing trends</p>
                  </div>
                </div>
              </div>
            </section>

            {/* Quick Action Section with Sliders */}
            <section className="cust-card">
              <div className="cust-card-head">
                <div className="cust-card-head__left">
                  <span className="cust-card-icon cust-card-icon--teal"><Sparkles /></span>
                  <div>
                    <h2 className="cust-card-title">Quick Actions</h2>
                    <p className="cust-card-sub">Fast access to common ERP operations</p>
                  </div>
                </div>
              </div>

              <div className="cust-card-body">
                {/* Navigation Sliders/Tabs */}
                <div className="erp-quick-nav">
                  <button
                    type="button"
                    onClick={() => setView('hub')}
                    className={`erp-quick-nav-tab ${view === 'hub' ? 'erp-quick-nav-tab--active' : ''}`}
                  >
                    <LayoutGrid />
                    <span>Dashboard</span>
                  </button>
                  <button
                    type="button"
                    onClick={() => setView('customers')}
                    className={`erp-quick-nav-tab ${view === 'customers' ? 'erp-quick-nav-tab--active' : ''}`}
                  >
                    <Users />
                    <span>Customers</span>
                  </button>
                  <button
                    type="button"
                    onClick={() => setView('sales_orders')}
                    className={`erp-quick-nav-tab ${view === 'sales_orders' ? 'erp-quick-nav-tab--active' : ''}`}
                  >
                    <FileSpreadsheet />
                    <span>Sales Orders</span>
                  </button>
                  <button
                    type="button"
                    onClick={() => setView('purchase_orders')}
                    className={`erp-quick-nav-tab ${view === 'purchase_orders' ? 'erp-quick-nav-tab--active' : ''}`}
                  >
                    <Receipt />
                    <span>Purchase Orders</span>
                  </button>
                </div>

                {/* Quick Action Cards */}
                <div className="erp-quick-actions-grid">
                  <button
                    type="button"
                    onClick={() => setCustModal({ open: true, id: 0 })}
                    className="erp-quick-action-card erp-quick-action-card--green"
                  >
                    <span className="erp-quick-action-icon"><Plus /></span>
                    <div className="erp-quick-action-content">
                      <span className="erp-quick-action-title">New Customer</span>
                      <span className="erp-quick-action-desc">Add a new customer account</span>
                    </div>
                  </button>

                  <button
                    type="button"
                    onClick={() => openNewSalesOrder()}
                    className="erp-quick-action-card erp-quick-action-card--blue"
                  >
                    <span className="erp-quick-action-icon"><Plus /></span>
                    <div className="erp-quick-action-content">
                      <span className="erp-quick-action-title">New Sales Order</span>
                      <span className="erp-quick-action-desc">Create a sales order</span>
                    </div>
                  </button>

                  <button
                    type="button"
                    onClick={() => openNewPurchaseOrder()}
                    className="erp-quick-action-card erp-quick-action-card--amber"
                  >
                    <span className="erp-quick-action-icon"><Plus /></span>
                    <div className="erp-quick-action-content">
                      <span className="erp-quick-action-title">New Purchase Order</span>
                      <span className="erp-quick-action-desc">Create a purchase order</span>
                    </div>
                  </button>

                  <button
                    type="button"
                    onClick={() => setVndModal({ open: true, vendor: null })}
                    className="erp-quick-action-card erp-quick-action-card--teal"
                  >
                    <span className="erp-quick-action-icon"><Plus /></span>
                    <div className="erp-quick-action-content">
                      <span className="erp-quick-action-title">New Vendor</span>
                      <span className="erp-quick-action-desc">Add a new vendor</span>
                    </div>
                  </button>

                  <button
                    type="button"
                    onClick={() => setProdModalOpen(true)}
                    className="erp-quick-action-card erp-quick-action-card--violet"
                  >
                    <span className="erp-quick-action-icon"><Plus /></span>
                    <div className="erp-quick-action-content">
                      <span className="erp-quick-action-title">New Product</span>
                      <span className="erp-quick-action-desc">Add a new product to catalog</span>
                    </div>
                  </button>

                  {canConvert && (
                    <button
                      type="button"
                      onClick={() => {
                        loadCustomers('');
                        setConvertModalOpen(true);
                      }}
                      className="erp-quick-action-card erp-quick-action-card--rose"
                    >
                      <span className="erp-quick-action-icon"><RefreshCw /></span>
                      <div className="erp-quick-action-content">
                        <span className="erp-quick-action-title">Convert SO to Invoice</span>
                        <span className="erp-quick-action-desc">Convert sales order to invoice</span>
                      </div>
                    </button>
                  )}
                </div>
              </div>
            </section>

            {/* 6 Colored App Tiles Card */}
            <section className="cust-card">
              <div className="cust-card-head">
                <div className="cust-card-head__left">
                  <span className="cust-card-icon cust-card-icon--pink"><LayoutGrid /></span>
                  <div>
                    <h2 className="cust-card-title">Apps &amp; Modules</h2>
                    <p className="cust-card-sub">Open a core ERP workspace module or jump to reporting trackers</p>
                  </div>
                </div>
                <div className="cust-card-head__right">
                  <span className="cust-count-pill cust-count-pill--teal">6 Apps</span>
                </div>
              </div>

              <div className="cust-card-body">
                <div className="erp-apps-grid">
                  <button
                    type="button"
                    onClick={() => setView('customers')}
                    className="erp-app-tile erp-app-tile--green"
                  >
                    <div className="erp-app-tile__top">
                      <span className="erp-app-tile__icon"><MessageSquare /></span>
                      <span className="erp-app-tile__badge">{summary?.customers_count ?? 0}</span>
                    </div>
                    <div className="erp-app-tile__body">
                      <h3 className="erp-app-tile__title">Opportunities</h3>
                      <p className="erp-app-tile__desc">Leads, pharmacies &amp; customer profiles</p>
                    </div>
                  </button>

                  <button
                    type="button"
                    onClick={() => setView('sales_orders')}
                    className="erp-app-tile erp-app-tile--teal"
                  >
                    <div className="erp-app-tile__top">
                      <span className="erp-app-tile__icon"><FileSpreadsheet /></span>
                      <span className="erp-app-tile__badge">{summary?.open_so_count ?? 0}</span>
                    </div>
                    <div className="erp-app-tile__body">
                      <h3 className="erp-app-tile__title">Sales</h3>
                      <p className="erp-app-tile__desc">Sales orders, line items &amp; PDF quotes</p>
                    </div>
                  </button>

                  <button
                    type="button"
                    onClick={() => setView('purchase_orders')}
                    className="erp-app-tile erp-app-tile--sky"
                  >
                    <div className="erp-app-tile__top">
                      <span className="erp-app-tile__icon"><Receipt /></span>
                      <span className="erp-app-tile__badge">{summary?.open_po_count ?? 0}</span>
                    </div>
                    <div className="erp-app-tile__body">
                      <h3 className="erp-app-tile__title">Purchasing</h3>
                      <p className="erp-app-tile__desc">Vendor purchase orders &amp; zone pricing</p>
                    </div>
                  </button>

                  <button
                    type="button"
                    onClick={() => setView('receiving_notes')}
                    className="erp-app-tile erp-app-tile--amber"
                  >
                    <div className="erp-app-tile__top">
                      <span className="erp-app-tile__icon"><Package /></span>
                      <span className="erp-app-tile__badge">{summary?.pending_rn_count ?? 0}</span>
                    </div>
                    <div className="erp-app-tile__body">
                      <h3 className="erp-app-tile__title">Inventory</h3>
                      <p className="erp-app-tile__desc">Receiving notes &amp; supplier billing</p>
                    </div>
                  </button>

                  <button
                    type="button"
                    onClick={() => setView('invoices')}
                    className="erp-app-tile erp-app-tile--violet"
                  >
                    <div className="erp-app-tile__top">
                      <span className="erp-app-tile__icon"><PieChart /></span>
                      <span className="erp-app-tile__badge">{summary?.unpaid_inv_count ?? 0}</span>
                    </div>
                    <div className="erp-app-tile__body">
                      <h3 className="erp-app-tile__title">Accounting</h3>
                      <p className="erp-app-tile__desc">Customer invoices &amp; SO conversions</p>
                    </div>
                  </button>

                  <button
                    type="button"
                    onClick={() => navigate('/trackers')}
                    className="erp-app-tile erp-app-tile--rose"
                  >
                    <div className="erp-app-tile__top">
                      <span className="erp-app-tile__icon"><BookOpen /></span>
                    </div>
                    <div className="erp-app-tile__body">
                      <h3 className="erp-app-tile__title">Reports</h3>
                      <p className="erp-app-tile__desc">Main tracker, process tracker &amp; logs</p>
                    </div>
                  </button>
                </div>
              </div>
            </section>
          </div>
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
                  <p className="cust-card-sub">Customer order header, product line items, discounts &amp; attachments</p>
                </div>
                <span className="cust-no-chip">{soCode}</span>
                {soLocked && <StatusBadge status="Converted" />}
              </div>
              <div className="cust-card-head__right">
                {soHeaderId > 0 && (
                  <a
                    href={erpService.documentPdfUrl('so', soHeaderId)}
                    target="_blank"
                    rel="noreferrer"
                    className="cust-btn cust-btn--export"
                  >
                    <FileDown /> PDF
                  </a>
                )}
                <button
                  type="button"
                  onClick={() => setView('sales_orders')}
                  className="cust-btn cust-btn--secondary"
                >
                  Cancel
                </button>
                <button
                  type="button"
                  disabled={busyAction || soLocked}
                  onClick={handleSaveSo}
                  className="cust-btn cust-btn--primary"
                >
                  {busyAction ? 'Saving...' : 'Done'}
                </button>
              </div>
            </div>

            <div className="cust-card-body erp-editor-stack">
              <div className="erp-editor-grid">
                <div className="cust-info-card">
                  <div className="cust-info-card__label">Customer &amp; Delivery Details</div>
                  <div className="erp-field-stack">
                    <div>
                      <div className="erp-label-row">
                        <label className="cust-label">Customer <span className="cust-req">*</span></label>
                        <div className="erp-inline-links">
                          <button type="button" onClick={() => setView('customers')} className="erp-inline-link">
                            View all Leads and Customers
                          </button>
                          <button
                            type="button"
                            onClick={() => setCustModal({ open: true, id: 0, pickForSo: true })}
                            className="erp-inline-link erp-inline-link--teal"
                          >
                            + Create Customer
                          </button>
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
                      <input type="text" value={soRecipient} onChange={(e) => setSoRecipient(e.target.value)} className="cust-input" />
                    </div>
                    <div>
                      <label className="cust-label">Address</label>
                      <textarea rows={2} value={soAddress} onChange={(e) => setSoAddress(e.target.value)} className="cust-input erp-textarea" />
                    </div>
                  </div>
                </div>

                <div className="cust-info-card">
                  <div className="cust-info-card__label">Order Schedule &amp; Payment Terms</div>
                  <div className="erp-field-stack">
                    <div className="erp-field-row2">
                      <div>
                        <label className="cust-label">PO Number</label>
                        <input type="text" value={soPoNum} onChange={(e) => setSoPoNum(e.target.value)} className="cust-input" />
                      </div>
                      <div>
                        <label className="cust-label">Date</label>
                        <input type="date" value={soOrderDate} onChange={(e) => setSoOrderDate(e.target.value)} className="cust-input" />
                      </div>
                    </div>
                    <div className="erp-field-row2">
                      <div>
                        <label className="cust-label">Status</label>
                        <select disabled={soLocked} value={soStatus} onChange={(e) => setSoStatus(e.target.value)} className="cust-select erp-select-full">
                          <option value="Open">Open</option>
                          <option value="Confirmed">Confirmed</option>
                          <option value="Cancelled">Cancelled</option>
                        </select>
                      </div>
                      <div>
                        <label className="cust-label">Delivery Date</label>
                        <input type="date" value={soDelivDate} onChange={(e) => setSoDelivDate(e.target.value)} className="cust-input" />
                      </div>
                    </div>
                    <div>
                      <label className="cust-label">Payment Terms</label>
                      <input type="text" value={soTerms} onChange={(e) => setSoTerms(e.target.value)} className="cust-input" />
                    </div>
                  </div>
                </div>
              </div>

              {/* SO Line Items */}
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
                          <th className="cust-right" style={{ width: 118 }}>Price ($)</th>
                          <th className="cust-right" style={{ width: 92 }}>Disc.%</th>
                          <th className="cust-right" style={{ width: 118 }}>Total</th>
                          <th style={{ width: 165 }}>Location</th>
                          <th className="cust-center" style={{ width: 52 }}></th>
                        </tr>
                      </thead>
                      <tbody>
                        {!soItems.length ? (
                          <tr>
                            <td colSpan={8} className="cust-empty-cell">
                              <div className="cust-empty-box">No items added yet. Click &ldquo;+ Add Product or Service&rdquo;.</div>
                            </td>
                          </tr>
                        ) : (
                          soItems.map((it, idx) => {
                            const lineTot = Math.round(it.qty * it.unit_price * (1 - (it.discount_pct || 0) / 100) * 100) / 100;
                            return (
                              <tr key={idx}>
                                <td>
                                  <input
                                    type="text"
                                    value={it.description}
                                    onChange={(e) => setSoItems(soItems.map((r, j) => (j === idx ? { ...r, description: e.target.value } : r)))}
                                    className="cust-input cust-input--sm"
                                  />
                                </td>
                                <td>
                                  <input
                                    type="number"
                                    min="0.01"
                                    step="0.01"
                                    value={it.pack_qty}
                                    onChange={(e) => setSoItems(soItems.map((r, j) => (j === idx ? { ...r, pack_qty: parseFloat(e.target.value) || 1 } : r)))}
                                    className="cust-input cust-input--sm cust-right"
                                  />
                                </td>
                                <td>
                                  <input
                                    type="number"
                                    min="0"
                                    step="0.01"
                                    value={it.qty}
                                    onChange={(e) => setSoItems(soItems.map((r, j) => (j === idx ? { ...r, qty: parseFloat(e.target.value) || 0 } : r)))}
                                    className="cust-input cust-input--sm cust-right"
                                  />
                                </td>
                                <td>
                                  <input
                                    type="number"
                                    min="0"
                                    step="0.01"
                                    value={it.unit_price}
                                    onChange={(e) => setSoItems(soItems.map((r, j) => (j === idx ? { ...r, unit_price: parseFloat(e.target.value) || 0 } : r)))}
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
                                    onChange={(e) => setSoItems(soItems.map((r, j) => (j === idx ? { ...r, discount_pct: parseFloat(e.target.value) || 0 } : r)))}
                                    className="cust-input cust-input--sm cust-right"
                                  />
                                </td>
                                <td className="cust-right cust-num">{fmtMoney(lineTot)}</td>
                                <td>
                                  <input
                                    type="text"
                                    value={it.location || ''}
                                    onChange={(e) => setSoItems(soItems.map((r, j) => (j === idx ? { ...r, location: e.target.value } : r)))}
                                    className="cust-input cust-input--sm"
                                  />
                                </td>
                                <td className="cust-center">
                                  <button
                                    type="button"
                                    onClick={() => setSoItems(soItems.filter((_, j) => j !== idx))}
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
                    disabled={soLocked}
                    onClick={() => setPickerModal({ open: true, target: 'so' })}
                    className="cust-btn cust-btn--secondary cust-btn--sm"
                  >
                    <Search /> Add Product or Service
                  </button>
                  <button
                    type="button"
                    disabled={soLocked}
                    onClick={() => setSoItems([...soItems, { description: '', pack_qty: 1, qty: 1, unit_price: 0, discount_pct: 0, location: 'MAIN WAREHOUSE' }])}
                    className="cust-btn cust-btn--ghost cust-btn--sm"
                  >
                    <Plus /> Add Blank Row
                  </button>
                </div>
              </div>

              <div className="erp-editor-grid">
                <div className="cust-info-card erp-field-stack">
                  <div>
                    <label className="cust-label">Document Note</label>
                    <textarea rows={2} value={soDocNote} onChange={(e) => setSoDocNote(e.target.value)} className="cust-input erp-textarea" />
                  </div>
                  <label className="erp-upload-zone">
                    <Upload />
                    <span>Click to attach PDF/Image</span>
                    <input type="file" accept=".pdf,image/png,image/jpeg" className="hidden" onChange={(e) => e.target.files?.[0] && handleUploadAttachment('so', e.target.files[0])} />
                  </label>
                  {soAttachFile && (
                    <div>
                      <span className="erp-attached-pill">
                        <Paperclip className="w-3.5 h-3.5" />
                        Attached:{' '}
                        <a className="cust-link" target="_blank" rel="noreferrer" href={erpService.attachmentDownloadUrl(soAttachFile)}>
                          {soAttachFile}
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
                  <p className="cust-card-sub">Track customer sales orders, PO references, and invoice conversion</p>
                </div>
                <span className="cust-count-pill cust-count-pill--teal">{soList.length} orders</span>
              </div>
              <div className="cust-card-head__right">
                {canConvert && (
                  <button type="button" onClick={() => setConvertModalOpen(true)} className="cust-btn cust-btn--secondary">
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
                    <th>Invoice</th>
                    <th className="cust-right">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {!soPaged.pageItems.length ? (
                    <tr>
                      <td colSpan={9} className="cust-empty-cell">
                        <div className="cust-empty-box">No sales orders found.</div>
                      </td>
                    </tr>
                  ) : (
                    soPaged.pageItems.map((r, idx) => (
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
                        <td className="cust-right cust-num">{fmtMoney(r.total_amount)}</td>
                        <td><StatusBadge status={r.status} /></td>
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
                              title={r.status === 'Converted' ? 'View Sales Order' : 'Edit Sales Order'}
                              aria-label={r.status === 'Converted' ? 'View' : 'Edit'}
                            >
                              {r.status === 'Converted' ? <Eye /> : <Pencil />}
                            </button>
                            <a
                              href={erpService.documentPdfUrl('so', r.so_header_id)}
                              target="_blank"
                              rel="noreferrer"
                              className="cust-icon-btn cust-icon-btn--teal"
                              title="Download Sales Order PDF"
                              aria-label="PDF"
                            >
                              <FileDown />
                            </a>
                          </div>
                        </td>
                      </tr>
                    ))
                  )}
                </tbody>
              </table>
            </div>
            <Pagination page={soPaged.safePage} limit={ERP_PAGE_SIZE} total={soList.length} onPageChange={setSoPage} />
          </section>
        )}

        {/* VIEW: INVOICES HUB */}
        {view === 'invoices' && canConvert && (
          <div className="erp-hub-stack">
            {/* 5 Bucket KPI Selector Tiles */}
            <div className="erp-bucket-grid">
              {(
                [
                  { key: 'all', label: 'All', tone: 'cust-stat--violet', icon: <PieChart /> },
                  { key: 'draft', label: 'Draft', tone: 'cust-stat--blue', icon: <FileSpreadsheet /> },
                  { key: 'unpaid', label: 'Unpaid', tone: 'cust-stat--amber', icon: <AlertTriangle /> },
                  { key: 'paid', label: 'Paid', tone: 'cust-stat--teal', icon: <CheckCircle2 /> },
                  { key: 'cancelled', label: 'Cancelled', tone: 'cust-stat--rose', icon: <X /> },
                ] as const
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
                    <p className="cust-card-sub">Converted sales order invoices and billing status ledger</p>
                  </div>
                  <span className="cust-count-pill">{invRows.length} invoices</span>
                </div>
                <div className="cust-card-head__right">
                  <button type="button" onClick={() => setConvertModalOpen(true)} className="cust-btn cust-btn--primary">
                    <RefreshCw /> Convert Sales Orders to Invoices
                  </button>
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
                      <th>Status</th>
                      <th className="cust-right">PDF</th>
                    </tr>
                  </thead>
                  <tbody>
                    {!invPaged.pageItems.length ? (
                      <tr>
                        <td colSpan={8} className="cust-empty-cell">
                          <div className="cust-empty-box">No matching invoices found.</div>
                        </td>
                      </tr>
                    ) : (
                      invPaged.pageItems.map((r, idx) => (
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
                            ) : (
                              <span className="cust-status-pill cust-status-pill--unset">Direct</span>
                            )}
                          </td>
                          <td><span className="cust-plain">{r.invoice_date || '—'}</span></td>
                          <td><span className="cust-plain">{r.due_date || '—'}</span></td>
                          <td className="cust-right cust-num">{fmtMoney(r.total_amount)}</td>
                          <td><StatusBadge status={r.status} /></td>
                          <td className="cust-right">
                            <div className="cust-row-actions">
                              <a
                                href={r.download_url}
                                target="_blank"
                                rel="noreferrer"
                                className="cust-icon-btn cust-icon-btn--teal"
                                title="Download Invoice PDF"
                                aria-label="PDF"
                              >
                                <FileDown />
                              </a>
                            </div>
                          </td>
                        </tr>
                      ))
                    )}
                  </tbody>
                </table>
              </div>
              <Pagination page={invPaged.safePage} limit={ERP_PAGE_SIZE} total={invRows.length} onPageChange={setInvPage} />
            </section>
          </div>
        )}

        {/* VIEW: NEW / EDIT PURCHASE ORDER */}
        {view === 'new_purchase_order' && (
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
                  <a
                    href={erpService.documentPdfUrl('po', poId)}
                    target="_blank"
                    rel="noreferrer"
                    className="cust-btn cust-btn--export"
                  >
                    <FileDown /> PDF
                  </a>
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
                          <button type="button" onClick={() => setView('vendors')} className="erp-inline-link">
                            View all Vendors
                          </button>
                          <button
                            type="button"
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
                          setPoVendorId(vid || '');
                          const v = vendors.find((x) => Number(x.vendor_id) === vid);
                          if (v) {
                            setPoAddress(v.billing_address || '');
                            setPoRecipient(v.contact_person || '');
                            setPoTerms(v.payment_terms_label || 'Due on receipt');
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
                        <a className="cust-link" target="_blank" rel="noreferrer" href={erpService.attachmentDownloadUrl(poAttachFile)}>
                          {poAttachFile}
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
        {view === 'purchase_orders' && (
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
                          <td className="cust-right cust-num">{fmtMoney(r.total_amount)}</td>
                          <td><StatusBadge status={r.status} /></td>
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
                              <a
                                href={erpService.documentPdfUrl('po', r.po_id)}
                                target="_blank"
                                rel="noreferrer"
                                className="cust-icon-btn cust-icon-btn--teal"
                                title="Download Purchase Order PDF"
                                aria-label="PDF"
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
        {view === 'receiving_notes' && (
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
                  <p className="cust-card-sub">Manage ERP customer contacts, addresses, terms &amp; quick sales orders</p>
                </div>
                <span className="cust-count-pill">{customers.length} customers</span>
              </div>
              <div className="cust-card-head__right">
                <button type="button" onClick={() => setCustModal({ open: true, id: 0 })} className="cust-btn cust-btn--primary">
                  <Plus /> New Customer
                </button>
              </div>
            </div>

            <div className="cust-toolbar">
              <div className="cust-search">
                <Search />
                <input
                  type="text"
                  placeholder="Search customer..."
                  value={custQ}
                  onChange={(e) => {
                    setCustQ(e.target.value);
                    setCustPage(1);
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
                              <span className="cust-pharm-name">{c.customer_name}</span>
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
        {view === 'vendors' && (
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

        {/* VIEW: PRODUCTS CATALOG */}
        {view === 'products' && (
          <section className="cust-card">
            <div className="cust-card-head">
              <div className="cust-card-head__left">
                <span className="cust-card-icon cust-card-icon--pink"><Tag /></span>
                <div>
                  <h2 className="cust-card-title">Products Catalog</h2>
                  <p className="cust-card-sub">Catalog SKUs, collections, unit pricing, stock quantities &amp; warehouse locations</p>
                </div>
                <span className="cust-count-pill">{products.length} products</span>
              </div>
              <div className="cust-card-head__right">
                <button type="button" onClick={() => setProdModalOpen(true)} className="cust-btn cust-btn--primary">
                  <Plus /> New Product
                </button>
              </div>
            </div>

            <div className="cust-toolbar">
              <div className="cust-search">
                <Search />
                <input
                  type="text"
                  placeholder="Search SKU or Product..."
                  value={prdQ}
                  onChange={(e) => {
                    setPrdQ(e.target.value);
                    setPrdPage(1);
                  }}
                  className="cust-input"
                />
              </div>
            </div>

            <div className="cust-table-scroll">
              <table className="cust-table">
                <thead>
                  <tr className="cust-col-row">
                    <th>SKU</th>
                    <th>Product Name</th>
                    <th>Collection</th>
                    <th className="cust-right">Price</th>
                    <th className="cust-right">Stock</th>
                    <th>Location</th>
                  </tr>
                </thead>
                <tbody>
                  {!prdPaged.pageItems.length ? (
                    <tr>
                      <td colSpan={6} className="cust-empty-cell">
                        <div className="cust-empty-box">No products found.</div>
                      </td>
                    </tr>
                  ) : (
                    prdPaged.pageItems.map((p, idx) => (
                      <tr key={p.id}>
                        <td>{p.sku ? <span className="cust-no-chip">{p.sku}</span> : <span className="cust-empty-dash">—</span>}</td>
                        <td>
                          <div className="cust-pharm-cell">
                            <span className={`cust-avatar ${avatarToneClass(p.id ?? idx)}`}>
                              {getInitials(p.name)}
                            </span>
                            <div className="min-w-0">
                              <span className="cust-pharm-name">{p.name}</span>
                              {p.description && p.description !== p.name && (
                                <span className="cust-sub">{p.description}</span>
                              )}
                            </div>
                          </div>
                        </td>
                        <td>
                          <span className="cust-status-pill cust-status-pill--violet">
                            {p.collection || 'GENERAL'}
                          </span>
                        </td>
                        <td className="cust-right cust-num">{fmtMoney(p.final_price)}</td>
                        <td className="cust-right cust-num">{p.stock_qty}</td>
                        <td><span className="cust-plain">{p.default_location || 'MAIN WAREHOUSE'}</span></td>
                      </tr>
                    ))
                  )}
                </tbody>
              </table>
            </div>
            <Pagination page={prdPaged.safePage} limit={ERP_PAGE_SIZE} total={products.length} onPageChange={setPrdPage} />
          </section>
        )}

        {/* Modals */}
        <ErpCustomerModal
          open={custModal.open}
          customerId={custModal.id}
          onClose={() => setCustModal({ open: false, id: 0 })}
          onSaved={(saved) => {
            loadCustomers(custQ);
            loadSummary();
            if (custModal.pickForSo && saved?.customer_id) {
              handleCustomerSelectChange(saved.customer_id, true);
            }
          }}
        />

        <ErpVendorModal
          open={vndModal.open}
          vendor={vndModal.vendor}
          onClose={() => setVndModal({ open: false, vendor: null })}
          onSaved={(saved) => {
            loadVendors(vndQ);
            loadSummary();
            if (vndModal.pickForPo && saved?.vendor_id) {
              setPoVendorId(saved.vendor_id);
              setPoAddress(saved.billing_address || '');
              setPoRecipient(saved.contact_person || '');
              setPoTerms(saved.payment_terms_label || 'Due on receipt');
            }
          }}
        />

        <ErpProductModal
          open={prodModalOpen}
          onClose={() => setProdModalOpen(false)}
          onSaved={() => {
            loadProducts(prdQ);
            loadSummary();
          }}
        />

        <ErpProductPickerModal
          open={pickerModal.open}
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
            else setPoItems((prev) => [...prev, item]);
          }}
        />

        <ErpConvertSoModal
          open={convertModalOpen}
          customers={customers}
          onClose={() => setConvertModalOpen(false)}
          onConverted={() => {
            loadSummary();
            setView('invoices');
          }}
        />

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
      </div>
    </div>
  );
};

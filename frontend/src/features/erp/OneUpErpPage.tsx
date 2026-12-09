import React, { useCallback, useEffect, useState } from 'react';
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
} from 'lucide-react';
import { useAuth } from '../../context/AuthContext';
import { useToast } from '../../context/ToastContext';
import { erpService } from '../../services';
import { fmtMoney, todayMdy, todayYmd } from '../../lib/format';
import { StatusBadge } from '../../components/StatusBadge';
import { Modal } from '../../components/Modal';
import {
  ErpConvertSoModal,
  ErpCustomerModal,
  ErpProductModal,
  ErpProductPickerModal,
  ErpVendorModal,
} from './ErpModals';
import type { CustomerRow, ErpLineItem, ErpProduct, ErpVendor } from '../../types';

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

function greetingForHour(): string {
  const h = new Date().getHours();
  if (h < 12) return 'Good Morning';
  if (h < 18) return 'Good Afternoon';
  return 'Good Evening';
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
      .catch(() => {});
  }, []);

  const loadCustomers = useCallback((qVal = custQ) => {
    erpService.listCustomers(qVal)
      .then((res) => setCustomers(res?.data || []))
      .catch(() => {});
  }, [custQ]);

  const loadVendors = useCallback((qVal = vndQ) => {
    erpService.listVendors(qVal)
      .then((res) => setVendors(res?.data || []))
      .catch(() => {});
  }, [vndQ]);

  const loadProducts = useCallback((qVal = prdQ) => {
    erpService.listProducts(qVal)
      .then((res) => setProducts(res?.data || []))
      .catch(() => {});
  }, [prdQ]);

  const loadSalesOrders = useCallback(() => {
    erpService.listSalesOrders(soQ, soStatusFilter)
      .then((res) => setSoList(res?.data || []))
      .catch(() => {});
  }, [soQ, soStatusFilter]);

  const loadInvoices = useCallback(() => {
    if (!canConvert) return;
    erpService.listInvoices(invBucket, invQ)
      .then((res) => setInvData(res?.data || { buckets: {}, rows: [] }))
      .catch(() => {});
  }, [canConvert, invBucket, invQ]);

  const loadPurchaseOrders = useCallback(() => {
    erpService.listPurchaseOrders(poQ, poStatusFilter)
      .then((res) => setPoList(res?.data || []))
      .catch(() => {});
  }, [poQ, poStatusFilter]);

  const loadReceivingNotes = useCallback(() => {
    erpService.listReceivingNotes(rnQ, rnStatusFilter)
      .then((res) => setRnList(res?.data || []))
      .catch(() => {});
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
        .catch(() => {});
    }, 150);
    return () => window.clearTimeout(t);
  }, [cmdOpen, cmdQuery]);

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

  const navTabs: { key: ErpView; label: string; hide?: boolean }[] = [
    { key: 'hub', label: 'Launcher' },
    { key: 'customers', label: 'Customers' },
    { key: 'sales_orders', label: 'Sales Orders' },
    { key: 'invoices', label: 'Invoices', hide: !canConvert },
    { key: 'purchase_orders', label: 'Purchase Orders' },
    { key: 'receiving_notes', label: 'Receiving Notes' },
    { key: 'vendors', label: 'Vendors' },
    { key: 'products', label: 'Products' },
  ];

  return (
    <div className="space-y-5">
      {summary?.schema_ready === false && (
        <div className="rounded-xl bg-amber-50 dark:bg-amber-950/50 border border-amber-300 dark:border-amber-800/70 px-4 py-3 text-sm text-amber-900 dark:text-amber-200 flex items-center gap-3">
          <AlertTriangle className="w-5 h-5 text-amber-600 dark:text-amber-400 shrink-0" />
          <span>
            ERP schema migration (<code className="font-mono">001_audit_and_oneup_erp.sql</code>) has not been executed yet in MySQL.
          </span>
        </div>
      )}

      {/* Top ERP Navigation Strip */}
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div className="flex flex-wrap gap-1.5">
          {navTabs.filter((t) => !t.hide).map((t) => {
            const active =
              view === t.key ||
              (view === 'new_sales_order' && t.key === 'sales_orders') ||
              (view === 'new_purchase_order' && t.key === 'purchase_orders');
            return (
              <button
                key={t.key}
                type="button"
                onClick={() => setView(t.key)}
                className={`px-3.5 py-1.5 rounded-full text-xs font-semibold border transition ${
                  active
                    ? 'bg-brand-800 border-brand-800 text-white shadow-sm'
                    : 'bg-white dark:bg-slate-900 border-slate-200 dark:border-slate-700 text-slate-600 dark:text-slate-300 hover:border-brand-600 dark:hover:border-brand-500 hover:text-brand-700 dark:hover:text-brand-400'
                }`}
              >
                {t.label}
              </button>
            );
          })}
        </div>

        <div className="flex flex-wrap gap-2">
          <button
            type="button"
            onClick={() => setCustModal({ open: true, id: 0 })}
            className="px-3 py-1.5 rounded-lg bg-emerald-600 text-white text-xs font-semibold hover:bg-emerald-700"
          >
            + New Customer
          </button>
          <button
            type="button"
            onClick={() => openNewSalesOrder()}
            className="px-3 py-1.5 rounded-lg bg-teal-600 text-white text-xs font-semibold hover:bg-teal-700"
          >
            + New Sales Order
          </button>
          <button
            type="button"
            onClick={() => openNewPurchaseOrder()}
            className="px-3 py-1.5 rounded-lg bg-sky-600 text-white text-xs font-semibold hover:bg-sky-700"
          >
            + New Purchase Order
          </button>
        </div>
      </div>

      {/* VIEW: HUB LAUNCHER */}
      {view === 'hub' && (
        <div className="max-w-3xl mx-auto py-4 sm:py-8 space-y-8 text-center">
          <h1 className="text-2xl sm:text-3xl font-semibold text-slate-800 dark:text-slate-100 tracking-tight">
            {greetingForHour()} {user?.full_name || 'User'}!
          </h1>

          {/* Command Search */}
          <div className="relative max-w-xl mx-auto text-left">
            <div className="flex items-center bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl px-4 py-1 shadow-sm focus-within:border-brand-600 dark:focus-within:border-brand-500 focus-within:ring-2 focus-within:ring-brand-100 dark:focus-within:ring-brand-900/40">
              <Search className="w-5 h-5 text-slate-400 dark:text-slate-500 mr-2.5 shrink-0" />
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
                placeholder="What do you want to do?"
                className="w-full py-2.5 text-sm bg-transparent text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 focus:outline-none"
              />
            </div>

            {cmdOpen && (
              <div className="absolute left-0 right-0 mt-1.5 bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-xl shadow-2xl z-40 max-h-80 overflow-y-auto erp-scroll-thin">
                {cmdData.actions.length > 0 && (
                  <>
                    <div className="px-3.5 py-1.5 bg-slate-50 dark:bg-slate-800/70 text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">
                      Actions
                    </div>
                    {cmdData.actions.map((a, idx) => (
                      <div
                        key={a.id}
                        onMouseDown={() => executeCommand({ kind: 'action', ...a })}
                        className={`px-4 py-2.5 flex items-center justify-between text-sm cursor-pointer border-b border-slate-100 dark:border-slate-800 ${
                          cmdIdx === idx ? 'bg-blue-50 dark:bg-brand-950/60 text-brand-700 dark:text-brand-300' : 'hover:bg-slate-50 dark:hover:bg-slate-800/70'
                        }`}
                      >
                        <span className="font-medium">{a.label}</span>
                        <span className="text-xs text-slate-400 dark:text-slate-500">{a.category}</span>
                      </div>
                    ))}
                  </>
                )}
                {cmdData.records.length > 0 && (
                  <>
                    <div className="px-3.5 py-1.5 bg-slate-50 dark:bg-slate-800/70 text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400">
                      Records
                    </div>
                    {cmdData.records.map((r, rIdx) => {
                      const flatIdx = cmdData.actions.length + rIdx;
                      return (
                        <div
                          key={`${r.type}-${r.id}`}
                          onMouseDown={() => executeCommand({ kind: 'record', ...r })}
                          className={`px-4 py-2.5 flex items-center justify-between text-sm cursor-pointer border-b border-slate-100 dark:border-slate-800 ${
                            cmdIdx === flatIdx ? 'bg-blue-50 dark:bg-brand-950/60 text-brand-700 dark:text-brand-300' : 'hover:bg-slate-50 dark:hover:bg-slate-800/70'
                          }`}
                        >
                          <span className="font-medium truncate pr-2">{r.label}</span>
                          <span className="text-xs text-slate-400 dark:text-slate-500 shrink-0">{r.sub}</span>
                        </div>
                      );
                    })}
                  </>
                )}
                {!combinedCmdList.length && (
                  <div className="p-4 text-center text-xs text-slate-500 dark:text-slate-400">No matching commands or records.</div>
                )}
              </div>
            )}
          </div>

          {/* 6 Colored App Tiles */}
          <div>
            <div className="text-left text-base font-medium text-slate-500 dark:text-slate-400 mb-3">Apps</div>
            <div className="grid grid-cols-2 sm:grid-cols-3 gap-4">
              <button
                type="button"
                onClick={() => setView('customers')}
                className="relative rounded-xl p-6 text-white bg-gradient-to-br from-[#6cc644] to-[#4aa932] shadow-md hover:-translate-y-0.5 transition flex flex-col items-center gap-2.5"
              >
                <span className="absolute top-2.5 right-3 px-2 py-0.5 rounded-full text-[11px] font-bold bg-white/25">
                  {summary?.customers_count ?? 0}
                </span>
                <MessageSquare className="w-9 h-9" />
                <span className="text-sm font-semibold">Opportunities</span>
              </button>

              <button
                type="button"
                onClick={() => setView('sales_orders')}
                className="relative rounded-xl p-6 text-white bg-gradient-to-br from-[#00bfa5] to-[#009986] shadow-md hover:-translate-y-0.5 transition flex flex-col items-center gap-2.5"
              >
                <span className="absolute top-2.5 right-3 px-2 py-0.5 rounded-full text-[11px] font-bold bg-white/25">
                  {summary?.open_so_count ?? 0}
                </span>
                <FileSpreadsheet className="w-9 h-9" />
                <span className="text-sm font-semibold">Sales</span>
              </button>

              <button
                type="button"
                onClick={() => setView('purchase_orders')}
                className="relative rounded-xl p-6 text-white bg-gradient-to-br from-[#10a5e8] to-[#0284c7] shadow-md hover:-translate-y-0.5 transition flex flex-col items-center gap-2.5"
              >
                <span className="absolute top-2.5 right-3 px-2 py-0.5 rounded-full text-[11px] font-bold bg-white/25">
                  {summary?.open_po_count ?? 0}
                </span>
                <Receipt className="w-9 h-9" />
                <span className="text-sm font-semibold">Purchasing</span>
              </button>

              <button
                type="button"
                onClick={() => setView('receiving_notes')}
                className="relative rounded-xl p-6 text-white bg-gradient-to-br from-[#ffb74d] to-[#f59e0b] shadow-md hover:-translate-y-0.5 transition flex flex-col items-center gap-2.5"
              >
                <span className="absolute top-2.5 right-3 px-2 py-0.5 rounded-full text-[11px] font-bold bg-white/25">
                  {summary?.pending_rn_count ?? 0}
                </span>
                <Package className="w-9 h-9" />
                <span className="text-sm font-semibold">Inventory</span>
              </button>

              <button
                type="button"
                onClick={() => setView('invoices')}
                className="relative rounded-xl p-6 text-white bg-gradient-to-br from-[#7e57c2] to-[#5e35b1] shadow-md hover:-translate-y-0.5 transition flex flex-col items-center gap-2.5"
              >
                <span className="absolute top-2.5 right-3 px-2 py-0.5 rounded-full text-[11px] font-bold bg-white/25">
                  {summary?.unpaid_inv_count ?? 0}
                </span>
                <PieChart className="w-9 h-9" />
                <span className="text-sm font-semibold">Accounting</span>
              </button>

              <button
                type="button"
                onClick={() => navigate('/trackers')}
                className="relative rounded-xl p-6 text-white bg-gradient-to-br from-[#ff5252] to-[#e11d48] shadow-md hover:-translate-y-0.5 transition flex flex-col items-center gap-2.5"
              >
                <BookOpen className="w-9 h-9" />
                <span className="text-sm font-semibold">Reports</span>
              </button>
            </div>
          </div>
        </div>
      )}

      {/* VIEW: NEW / EDIT SALES ORDER */}
      {view === 'new_sales_order' && (
        <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 shadow-sm overflow-hidden">
          <div className="px-5 py-4 border-b border-slate-200 dark:border-slate-800 flex flex-wrap items-center justify-between gap-3">
            <div className="flex items-center gap-3">
              <h2 className="text-lg font-bold text-slate-900 dark:text-slate-100">
                {soHeaderId > 0 ? `Sales Order ${soCode}` : 'New Sales Order'}
              </h2>
              <span className="px-2.5 py-0.5 rounded-full text-xs font-mono font-semibold bg-blue-50 dark:bg-brand-950/60 text-brand-700 dark:text-brand-300">
                {soCode}
              </span>
            </div>
            <div className="flex items-center gap-2">
              {soHeaderId > 0 && (
                <a
                  href={erpService.documentPdfUrl('so', soHeaderId)}
                  target="_blank"
                  rel="noreferrer"
                  className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-xs font-semibold text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-700"
                >
                  <FileDown className="w-3.5 h-3.5" /> PDF
                </a>
              )}
              <button type="button" onClick={() => setView('sales_orders')} className="px-3 py-1.5 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 text-xs font-semibold hover:bg-slate-50 dark:hover:bg-slate-700">
                Cancel
              </button>
              <button
                type="button"
                disabled={busyAction || soLocked}
                onClick={handleSaveSo}
                className="px-4 py-1.5 rounded-lg bg-brand-700 text-white text-xs font-semibold hover:bg-brand-800 disabled:opacity-50"
              >
                {busyAction ? 'Saving...' : 'Done'}
              </button>
            </div>
          </div>

          <div className="p-5 space-y-6 text-sm">
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
              <div className="space-y-3">
                <div>
                  <div className="flex items-center justify-between mb-1">
                    <label className="text-xs font-semibold text-slate-700 dark:text-slate-300">Customer *</label>
                    <div className="flex gap-2 text-xs">
                      <button type="button" onClick={() => setView('customers')} className="text-brand-600 dark:text-brand-400 hover:underline">
                        View all Leads and Customers
                      </button>
                      <button
                        type="button"
                        onClick={() => setCustModal({ open: true, id: 0, pickForSo: true })}
                        className="font-semibold text-emerald-700 dark:text-emerald-400 hover:underline"
                      >
                        + Create Customer
                      </button>
                    </div>
                  </div>
                  <select
                    disabled={soLocked}
                    value={soCustomerId}
                    onChange={(e) => handleCustomerSelectChange(Number(e.target.value))}
                    className="w-full rounded-lg border border-slate-300 dark:border-slate-700 px-3 py-2 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100"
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
                  <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Recipient</label>
                  <input type="text" value={soRecipient} onChange={(e) => setSoRecipient(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-3 py-2" />
                </div>
                <div>
                  <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Address</label>
                  <textarea rows={2} value={soAddress} onChange={(e) => setSoAddress(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-3 py-2" />
                </div>
              </div>

              <div className="space-y-3">
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                  <div>
                    <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">PO Number</label>
                    <input type="text" value={soPoNum} onChange={(e) => setSoPoNum(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-3 py-2" />
                  </div>
                  <div>
                    <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Date</label>
                    <input type="date" value={soOrderDate} onChange={(e) => setSoOrderDate(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-3 py-2" />
                  </div>
                </div>
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                  <div>
                    <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Status</label>
                    <select disabled={soLocked} value={soStatus} onChange={(e) => setSoStatus(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 px-3 py-2 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100">
                      <option value="Open">Open</option>
                      <option value="Confirmed">Confirmed</option>
                      <option value="Cancelled">Cancelled</option>
                    </select>
                  </div>
                  <div>
                    <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Delivery Date</label>
                    <input type="date" value={soDelivDate} onChange={(e) => setSoDelivDate(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-3 py-2" />
                  </div>
                </div>
                <div>
                  <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Payment Terms</label>
                  <input type="text" value={soTerms} onChange={(e) => setSoTerms(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-3 py-2" />
                </div>
              </div>
            </div>

            {/* SO Line Items */}
            <div>
              <div className="overflow-x-auto border border-slate-200 dark:border-slate-800 rounded-xl">
                <table className="w-full text-xs text-left">
                  <thead className="bg-slate-50 dark:bg-slate-800/70 font-semibold text-slate-600 dark:text-slate-400">
                    <tr>
                      <th className="px-3 py-2.5 min-w-[200px]">Description</th>
                      <th className="px-2 py-2.5 w-20 text-right">Pack Qty</th>
                      <th className="px-2 py-2.5 w-20 text-right">Qty</th>
                      <th className="px-2 py-2.5 w-28 text-right">Price ($)</th>
                      <th className="px-2 py-2.5 w-20 text-right">Disc.%</th>
                      <th className="px-3 py-2.5 w-28 text-right">Total</th>
                      <th className="px-2 py-2.5 w-36">Location</th>
                      <th className="px-2 py-2.5 w-10"></th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                    {!soItems.length ? (
                      <tr><td colSpan={8} className="px-3 py-6 text-center text-slate-400 dark:text-slate-500">No items added yet. Click &ldquo;+ Add Product or Service&rdquo;.</td></tr>
                    ) : (
                      soItems.map((it, idx) => {
                        const lineTot = Math.round(it.qty * it.unit_price * (1 - (it.discount_pct || 0) / 100) * 100) / 100;
                        return (
                          <tr key={idx}>
                            <td className="px-2 py-1.5">
                              <input
                                type="text"
                                value={it.description}
                                onChange={(e) => setSoItems(soItems.map((r, j) => (j === idx ? { ...r, description: e.target.value } : r)))}
                                className="w-full rounded border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-2 py-1"
                              />
                            </td>
                            <td className="px-1.5 py-1.5">
                              <input
                                type="number"
                                min="0.01"
                                step="0.01"
                                value={it.pack_qty}
                                onChange={(e) => setSoItems(soItems.map((r, j) => (j === idx ? { ...r, pack_qty: parseFloat(e.target.value) || 1 } : r)))}
                                className="w-full rounded border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-2 py-1 text-right"
                              />
                            </td>
                            <td className="px-1.5 py-1.5">
                              <input
                                type="number"
                                min="0"
                                step="0.01"
                                value={it.qty}
                                onChange={(e) => setSoItems(soItems.map((r, j) => (j === idx ? { ...r, qty: parseFloat(e.target.value) || 0 } : r)))}
                                className="w-full rounded border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-2 py-1 text-right"
                              />
                            </td>
                            <td className="px-1.5 py-1.5">
                              <input
                                type="number"
                                min="0"
                                step="0.01"
                                value={it.unit_price}
                                onChange={(e) => setSoItems(soItems.map((r, j) => (j === idx ? { ...r, unit_price: parseFloat(e.target.value) || 0 } : r)))}
                                className="w-full rounded border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-2 py-1 text-right"
                              />
                            </td>
                            <td className="px-1.5 py-1.5">
                              <input
                                type="number"
                                min="0"
                                max="100"
                                step="0.01"
                                value={it.discount_pct}
                                onChange={(e) => setSoItems(soItems.map((r, j) => (j === idx ? { ...r, discount_pct: parseFloat(e.target.value) || 0 } : r)))}
                                className="w-full rounded border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-2 py-1 text-right"
                              />
                            </td>
                            <td className="px-3 py-1.5 text-right font-semibold">{fmtMoney(lineTot)}</td>
                            <td className="px-1.5 py-1.5">
                              <input
                                type="text"
                                value={it.location || ''}
                                onChange={(e) => setSoItems(soItems.map((r, j) => (j === idx ? { ...r, location: e.target.value } : r)))}
                                className="w-full rounded border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-2 py-1"
                              />
                            </td>
                            <td className="px-1.5 py-1.5 text-right">
                              <button type="button" onClick={() => setSoItems(soItems.filter((_, j) => j !== idx))} className="text-rose-600 dark:text-rose-400 hover:bg-rose-50 dark:hover:bg-rose-950/40 p-1 rounded">
                                <Trash2 className="w-3.5 h-3.5" />
                              </button>
                            </td>
                          </tr>
                        );
                      })
                    )}
                  </tbody>
                </table>
              </div>
              <div className="mt-2.5 flex flex-wrap gap-2">
                <button
                  type="button"
                  disabled={soLocked}
                  onClick={() => setPickerModal({ open: true, target: 'so' })}
                  className="inline-flex items-center gap-1 px-3 py-1.5 rounded-lg border border-brand-200 dark:border-brand-800 bg-blue-50 dark:bg-brand-950/60 text-brand-700 dark:text-brand-300 text-xs font-semibold hover:bg-blue-100 dark:hover:bg-brand-900/60"
                >
                  <Search className="w-3.5 h-3.5" /> Add Product or Service
                </button>
                <button
                  type="button"
                  disabled={soLocked}
                  onClick={() => setSoItems([...soItems, { description: '', pack_qty: 1, qty: 1, unit_price: 0, discount_pct: 0, location: 'MAIN WAREHOUSE' }])}
                  className="inline-flex items-center gap-1 px-3 py-1.5 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 text-xs font-semibold hover:bg-slate-50 dark:hover:bg-slate-700"
                >
                  <Plus className="w-3.5 h-3.5" /> Add Blank Row
                </button>
              </div>
            </div>

            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6 pt-2">
              <div className="space-y-3">
                <div>
                  <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Document Note</label>
                  <textarea rows={2} value={soDocNote} onChange={(e) => setSoDocNote(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-3 py-2" />
                </div>
                <label className="flex flex-col items-center justify-center border-2 border-dashed border-slate-300 dark:border-slate-700 rounded-xl p-4 bg-slate-50 dark:bg-slate-800/50 cursor-pointer hover:border-brand-600 dark:hover:border-brand-500">
                  <Upload className="w-4 h-4 text-slate-500 dark:text-slate-400 mb-1" />
                  <span className="text-xs text-slate-600 dark:text-slate-300">Click to attach PDF/Image</span>
                  <input type="file" accept=".pdf,image/png,image/jpeg" className="hidden" onChange={(e) => e.target.files?.[0] && handleUploadAttachment('so', e.target.files[0])} />
                </label>
                {soAttachFile && (
                  <div className="text-xs text-emerald-700 dark:text-emerald-400 font-medium">
                    Attached: <a className="underline" target="_blank" rel="noreferrer" href={erpService.attachmentDownloadUrl(soAttachFile)}>{soAttachFile}</a>
                  </div>
                )}
              </div>

              <div className="bg-slate-50 dark:bg-slate-800/60 rounded-xl border border-slate-200 dark:border-slate-700 p-4 space-y-2.5">
                <div className="flex justify-between text-sm">
                  <span className="text-slate-600 dark:text-slate-400">Subtotal</span>
                  <span className="font-semibold">{fmtMoney(soTotals.subtotal)}</span>
                </div>
                <div className="flex justify-between items-center text-sm">
                  <span className="text-slate-600 dark:text-slate-400">Discount Rate (%)</span>
                  <input
                    type="number"
                    min="0"
                    max="100"
                    step="0.01"
                    value={soDiscRate}
                    onChange={(e) => setSoDiscRate(parseFloat(e.target.value) || 0)}
                    className="w-24 rounded-lg border border-slate-300 dark:border-slate-700 px-2 py-1 text-right bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100"
                  />
                </div>
                <div className="flex justify-between text-sm">
                  <span className="text-slate-600 dark:text-slate-400">Discount Amount</span>
                  <span>-{fmtMoney(soTotals.discAmt)}</span>
                </div>
                <hr className="border-slate-200 dark:border-slate-700" />
                <div className="flex justify-between text-base font-bold text-slate-900 dark:text-slate-100">
                  <span>Total</span>
                  <span>{fmtMoney(soTotals.total)}</span>
                </div>
              </div>
            </div>
          </div>
        </div>
      )}

      {/* VIEW: SALES ORDERS LIST */}
      {view === 'sales_orders' && (
        <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 shadow-sm overflow-hidden">
          <div className="px-5 py-4 border-b border-slate-200 dark:border-slate-800 flex flex-wrap items-center justify-between gap-3">
            <h2 className="text-lg font-bold text-slate-900 dark:text-slate-100">Sales Orders</h2>
            <div className="flex flex-wrap items-center gap-2">
              <input type="text" placeholder="Search SO#, Pharmacy, PO..." value={soQ} onChange={(e) => setSoQ(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-1.5 text-xs w-56" />
              <select value={soStatusFilter} onChange={(e) => setSoStatusFilter(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 px-2.5 py-1.5 text-xs bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100">
                <option value="All">All Statuses</option>
                <option value="Open">Open</option>
                <option value="Confirmed">Confirmed</option>
                <option value="Converted">Converted</option>
                <option value="Cancelled">Cancelled</option>
              </select>
              {canConvert && (
                <button type="button" onClick={() => setConvertModalOpen(true)} className="inline-flex items-center gap-1 px-3 py-1.5 rounded-lg border border-brand-200 dark:border-brand-800 bg-blue-50 dark:bg-brand-950/60 text-brand-700 dark:text-brand-300 text-xs font-semibold hover:bg-blue-100 dark:hover:bg-brand-900/60">
                  <RefreshCw className="w-3.5 h-3.5" /> Convert SO to Invoice
                </button>
              )}
              <button type="button" onClick={() => openNewSalesOrder()} className="px-3 py-1.5 rounded-lg bg-brand-700 text-white text-xs font-semibold hover:bg-brand-800">
                + New Sales Order
              </button>
            </div>
          </div>
          <div className="overflow-x-auto">
            <table className="w-full text-sm text-left">
              <thead className="bg-slate-50 dark:bg-slate-800/70 text-xs font-semibold text-slate-500 dark:text-slate-400">
                <tr>
                  <th className="px-4 py-3">Order Code</th>
                  <th className="px-4 py-3">Date</th>
                  <th className="px-4 py-3">Customer</th>
                  <th className="px-4 py-3">PO #</th>
                  <th className="px-4 py-3 text-right">Items</th>
                  <th className="px-4 py-3 text-right">Total</th>
                  <th className="px-4 py-3">Status</th>
                  <th className="px-4 py-3">Invoice</th>
                  <th className="px-4 py-3 text-right">Actions</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                {!soList.length ? (
                  <tr><td colSpan={9} className="px-4 py-8 text-center text-xs text-slate-500 dark:text-slate-400">No sales orders found.</td></tr>
                ) : (
                  soList.map((r) => (
                    <tr key={r.so_header_id} className="hover:bg-slate-50 dark:hover:bg-slate-800/60">
                      <td className="px-4 py-3 font-semibold text-brand-700 dark:text-brand-400">{r.so_code}</td>
                      <td className="px-4 py-3">{r.order_date}</td>
                      <td className="px-4 py-3">{r.customer_name}</td>
                      <td className="px-4 py-3">{r.po_number || '—'}</td>
                      <td className="px-4 py-3 text-right">{r.item_count}</td>
                      <td className="px-4 py-3 text-right font-semibold">{fmtMoney(r.total_amount)}</td>
                      <td className="px-4 py-3"><StatusBadge status={r.status} /></td>
                      <td className="px-4 py-3">{r.converted_invoice_no || '—'}</td>
                      <td className="px-4 py-3 text-right whitespace-nowrap space-x-1">
                        <button type="button" onClick={() => openEditSalesOrder(r.so_header_id)} className="px-2.5 py-1 rounded-lg border border-slate-300 dark:border-slate-700 text-slate-700 dark:text-slate-200 text-xs font-semibold hover:bg-slate-100 dark:hover:bg-slate-800">
                          {r.status === 'Converted' ? 'View' : 'Edit'}
                        </button>
                        <a href={erpService.documentPdfUrl('so', r.so_header_id)} target="_blank" rel="noreferrer" className="inline-block px-2.5 py-1 rounded-lg border border-slate-300 dark:border-slate-700 text-slate-700 dark:text-slate-200 text-xs font-semibold hover:bg-slate-100 dark:hover:bg-slate-800">
                          PDF
                        </a>
                      </td>
                    </tr>
                  ))
                )}
              </tbody>
            </table>
          </div>
        </div>
      )}

      {/* VIEW: INVOICES HUB */}
      {view === 'invoices' && canConvert && (
        <div className="space-y-4">
          <div className="flex flex-wrap items-center justify-between gap-3">
            <h2 className="text-xl font-bold text-slate-900 dark:text-slate-100">Invoices</h2>
            <div className="flex flex-wrap items-center gap-2">
              <input type="text" placeholder="Search Invoices, Customer, SO#..." value={invQ} onChange={(e) => setInvQ(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 px-3 py-1.5 text-xs bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 w-64" />
              <button type="button" onClick={() => setConvertModalOpen(true)} className="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-brand-700 text-white text-xs font-semibold hover:bg-brand-800 shadow-sm">
                <RefreshCw className="w-3.5 h-3.5" /> Convert Sales Orders to Invoices
              </button>
            </div>
          </div>

          <div className="grid grid-cols-2 sm:grid-cols-5 bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-xl overflow-hidden shadow-sm">
            {(['all', 'draft', 'unpaid', 'paid', 'cancelled'] as const).map((k) => {
              const b = invData.buckets?.[k] || { count: 0, total: 0 };
              const active = invBucket === k;
              return (
                <button
                  key={k}
                  type="button"
                  onClick={() => setInvBucket(k)}
                  className={`p-3 text-center border-b-4 transition ${
                    active ? 'border-b-brand-600 dark:border-b-brand-500 bg-blue-50/50 dark:bg-brand-950/50' : 'border-b-transparent hover:bg-slate-50 dark:hover:bg-slate-800/60'
                  }`}
                >
                  <div className="text-xs font-semibold capitalize text-slate-600 dark:text-slate-300 flex items-center justify-center gap-1.5">
                    {k}
                    <span className={`px-2 py-0.5 rounded-full text-[11px] font-bold ${active ? 'bg-brand-600 text-white' : 'bg-slate-200 dark:bg-slate-800 text-slate-700 dark:text-slate-300'}`}>
                      {b.count}
                    </span>
                  </div>
                  <div className="text-sm font-bold text-slate-900 dark:text-slate-100 mt-1">{fmtMoney(b.total)}</div>
                </button>
              );
            })}
          </div>

          <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 shadow-sm overflow-x-auto">
            <table className="w-full text-sm text-left">
              <thead className="bg-slate-50 dark:bg-slate-800/70 text-xs font-semibold text-slate-500 dark:text-slate-400">
                <tr>
                  <th className="px-4 py-3">Invoice #</th>
                  <th className="px-4 py-3">Customer</th>
                  <th className="px-4 py-3">Source SO</th>
                  <th className="px-4 py-3">Date</th>
                  <th className="px-4 py-3">Due Date</th>
                  <th className="px-4 py-3 text-right">Total</th>
                  <th className="px-4 py-3">Status</th>
                  <th className="px-4 py-3 text-right">PDF</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                {!invData.rows?.length ? (
                  <tr><td colSpan={8} className="px-4 py-8 text-center text-xs text-slate-500 dark:text-slate-400">No matching invoices found.</td></tr>
                ) : (
                  invData.rows.map((r) => (
                    <tr key={r.invoice_id} className="hover:bg-slate-50 dark:hover:bg-slate-800/60">
                      <td className="px-4 py-3 font-semibold">{r.invoice_no}</td>
                      <td className="px-4 py-3">{r.customer_name}</td>
                      <td className="px-4 py-3">{r.source_so_code || 'Direct'}</td>
                      <td className="px-4 py-3">{r.invoice_date || '—'}</td>
                      <td className="px-4 py-3">{r.due_date || '—'}</td>
                      <td className="px-4 py-3 text-right font-semibold">{fmtMoney(r.total_amount)}</td>
                      <td className="px-4 py-3"><StatusBadge status={r.status} /></td>
                      <td className="px-4 py-3 text-right">
                        <a href={r.download_url} target="_blank" rel="noreferrer" className="px-2.5 py-1 rounded-lg border border-slate-300 dark:border-slate-700 text-slate-700 dark:text-slate-200 text-xs font-semibold hover:bg-slate-100 dark:hover:bg-slate-800">
                          PDF
                        </a>
                      </td>
                    </tr>
                  ))
                )}
              </tbody>
            </table>
          </div>
        </div>
      )}

      {/* VIEW: NEW / EDIT PURCHASE ORDER */}
      {view === 'new_purchase_order' && (
        <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 shadow-sm overflow-hidden">
          <div className="px-5 py-4 border-b border-slate-200 dark:border-slate-800 flex flex-wrap items-center justify-between gap-3">
            <div className="flex items-center gap-3">
              <h2 className="text-lg font-bold text-slate-900 dark:text-slate-100">
                {poId > 0 ? `Purchase Order ${poCode}` : 'New Purchase Order'}
              </h2>
              <span className="px-2.5 py-0.5 rounded-full text-xs font-mono font-semibold bg-sky-50 dark:bg-sky-950/60 text-sky-700 dark:text-sky-300">
                {poCode}
              </span>
            </div>
            <div className="flex items-center gap-2">
              {poId > 0 && (
                <a href={erpService.documentPdfUrl('po', poId)} target="_blank" rel="noreferrer" className="px-3 py-1.5 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 text-xs font-semibold hover:bg-slate-50 dark:hover:bg-slate-700">
                  PDF
                </a>
              )}
              <button type="button" onClick={() => setView('purchase_orders')} className="px-3 py-1.5 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 text-xs font-semibold hover:bg-slate-50 dark:hover:bg-slate-700">
                Cancel
              </button>
              <button
                type="button"
                disabled={busyAction || poLocked}
                onClick={handleSavePo}
                className="px-4 py-1.5 rounded-lg bg-brand-700 text-white text-xs font-semibold hover:bg-brand-800 disabled:opacity-50"
              >
                {busyAction ? 'Saving...' : 'Done'}
              </button>
            </div>
          </div>

          <div className="p-5 space-y-6 text-sm">
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
              <div className="space-y-3">
                <div>
                  <div className="flex items-center justify-between mb-1">
                    <label className="text-xs font-semibold text-slate-700 dark:text-slate-300">Vendor *</label>
                    <div className="flex gap-2 text-xs">
                      <button type="button" onClick={() => setView('vendors')} className="text-brand-600 dark:text-brand-400 hover:underline">View all Vendors</button>
                      <button type="button" onClick={() => setVndModal({ open: true, vendor: null, pickForPo: true })} className="font-semibold text-emerald-700 dark:text-emerald-400 hover:underline">+ Create Vendor</button>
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
                    className="w-full rounded-lg border border-slate-300 dark:border-slate-700 px-3 py-2 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100"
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
                  <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Vendor Address</label>
                  <textarea rows={2} value={poAddress} onChange={(e) => setPoAddress(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-3 py-2" />
                </div>
                <div>
                  <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Recipient</label>
                  <input type="text" value={poRecipient} onChange={(e) => setPoRecipient(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-3 py-2" />
                </div>
              </div>

              <div className="space-y-3">
                <div>
                  <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Ref. Number (Your Name &amp; Date)</label>
                  <input type="text" value={poRefNum} onChange={(e) => setPoRefNum(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-3 py-2" />
                </div>
                <div>
                  <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Date *</label>
                  <input type="date" value={poDate} onChange={(e) => setPoDate(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-3 py-2" />
                </div>
                <div>
                  <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Payment Terms</label>
                  <input type="text" value={poTerms} onChange={(e) => setPoTerms(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-3 py-2" />
                </div>
              </div>
            </div>

            {/* PO Line Items */}
            <div>
              <div className="overflow-x-auto border border-slate-200 dark:border-slate-800 rounded-xl">
                <table className="w-full text-xs text-left">
                  <thead className="bg-slate-50 dark:bg-slate-800/70 font-semibold text-slate-600 dark:text-slate-400">
                    <tr>
                      <th className="px-3 py-2.5 min-w-[200px]">Description</th>
                      <th className="px-2 py-2.5 w-20 text-right">Pack Qty</th>
                      <th className="px-2 py-2.5 w-20 text-right">Qty</th>
                      <th className="px-2 py-2.5 w-24 text-right">Outstanding</th>
                      <th className="px-2 py-2.5 w-28 text-right">Zone Price ($)</th>
                      <th className="px-2 py-2.5 w-20 text-right">Disc.%</th>
                      <th className="px-3 py-2.5 w-28 text-right">Total</th>
                      <th className="px-2 py-2.5 w-10"></th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                    {!poItems.length ? (
                      <tr><td colSpan={8} className="px-3 py-6 text-center text-slate-400 dark:text-slate-500">No items added yet. Click &ldquo;+ Add Product&rdquo;.</td></tr>
                    ) : (
                      poItems.map((it, idx) => {
                        const lineTot = Math.round(it.qty * it.unit_price * (1 - (it.discount_pct || 0) / 100) * 100) / 100;
                        return (
                          <tr key={idx}>
                            <td className="px-2 py-1.5">
                              <input
                                type="text"
                                value={it.description}
                                onChange={(e) => setPoItems(poItems.map((r, j) => (j === idx ? { ...r, description: e.target.value } : r)))}
                                className="w-full rounded border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-2 py-1"
                              />
                            </td>
                            <td className="px-1.5 py-1.5">
                              <input
                                type="number"
                                min="0.01"
                                step="0.01"
                                value={it.pack_qty}
                                onChange={(e) => setPoItems(poItems.map((r, j) => (j === idx ? { ...r, pack_qty: parseFloat(e.target.value) || 1 } : r)))}
                                className="w-full rounded border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-2 py-1 text-right"
                              />
                            </td>
                            <td className="px-1.5 py-1.5">
                              <input
                                type="number"
                                min="0"
                                step="0.01"
                                value={it.qty}
                                onChange={(e) => {
                                  const qVal = parseFloat(e.target.value) || 0;
                                  setPoItems(poItems.map((r, j) => (j === idx ? { ...r, qty: qVal, outstanding_qty: qVal } : r)));
                                }}
                                className="w-full rounded border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-2 py-1 text-right"
                              />
                            </td>
                            <td className="px-1.5 py-1.5">
                              <input type="number" readOnly value={it.outstanding_qty ?? it.qty} className="w-full rounded border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800/60 px-2 py-1 text-right text-slate-500 dark:text-slate-400" />
                            </td>
                            <td className="px-1.5 py-1.5">
                              <input
                                type="number"
                                min="0"
                                step="0.01"
                                value={it.unit_price}
                                onChange={(e) => setPoItems(poItems.map((r, j) => (j === idx ? { ...r, unit_price: parseFloat(e.target.value) || 0 } : r)))}
                                className="w-full rounded border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-2 py-1 text-right"
                              />
                            </td>
                            <td className="px-1.5 py-1.5">
                              <input
                                type="number"
                                min="0"
                                max="100"
                                step="0.01"
                                value={it.discount_pct}
                                onChange={(e) => setPoItems(poItems.map((r, j) => (j === idx ? { ...r, discount_pct: parseFloat(e.target.value) || 0 } : r)))}
                                className="w-full rounded border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-2 py-1 text-right"
                              />
                            </td>
                            <td className="px-3 py-1.5 text-right font-semibold">{fmtMoney(lineTot)}</td>
                            <td className="px-1.5 py-1.5 text-right">
                              <button type="button" onClick={() => setPoItems(poItems.filter((_, j) => j !== idx))} className="text-rose-600 dark:text-rose-400 hover:bg-rose-50 dark:hover:bg-rose-950/40 p-1 rounded">
                                <Trash2 className="w-3.5 h-3.5" />
                              </button>
                            </td>
                          </tr>
                        );
                      })
                    )}
                  </tbody>
                </table>
              </div>
              <div className="mt-2.5 flex flex-wrap gap-2">
                <button
                  type="button"
                  disabled={poLocked}
                  onClick={() => setPickerModal({ open: true, target: 'po' })}
                  className="inline-flex items-center gap-1 px-3 py-1.5 rounded-lg border border-brand-200 dark:border-brand-800 bg-blue-50 dark:bg-brand-950/60 text-brand-700 dark:text-brand-300 text-xs font-semibold hover:bg-blue-100 dark:hover:bg-brand-900/60"
                >
                  <Search className="w-3.5 h-3.5" /> Add Product
                </button>
                <button
                  type="button"
                  disabled={poLocked}
                  onClick={() => setPoItems([...poItems, { description: '', pack_qty: 1, qty: 1, outstanding_qty: 1, unit_price: 0, discount_pct: 0 }])}
                  className="inline-flex items-center gap-1 px-3 py-1.5 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 text-xs font-semibold hover:bg-slate-50 dark:hover:bg-slate-700"
                >
                  <Plus className="w-3.5 h-3.5" /> Add Blank Row
                </button>
              </div>
            </div>

            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6 pt-2">
              <div className="space-y-3">
                <div>
                  <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Document Note (Pharmacy Address)</label>
                  <textarea rows={2} value={poDocNote} onChange={(e) => setPoDocNote(e.target.value)} placeholder="Put the pharmacy delivery address & zone note here..." className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
                </div>
                <label className="flex flex-col items-center justify-center border-2 border-dashed border-slate-300 dark:border-slate-700 rounded-xl p-4 bg-slate-50 dark:bg-slate-800/50 cursor-pointer hover:border-brand-600 dark:hover:border-brand-500">
                  <Upload className="w-4 h-4 text-slate-500 dark:text-slate-400 mb-1" />
                  <span className="text-xs text-slate-600 dark:text-slate-300">Click to attach Vendor/Zone quote</span>
                  <input type="file" accept=".pdf,image/png,image/jpeg" className="hidden" onChange={(e) => e.target.files?.[0] && handleUploadAttachment('po', e.target.files[0])} />
                </label>
                {poAttachFile && (
                  <div className="text-xs text-emerald-700 dark:text-emerald-400 font-medium">
                    Attached: <a className="underline" target="_blank" rel="noreferrer" href={erpService.attachmentDownloadUrl(poAttachFile)}>{poAttachFile}</a>
                  </div>
                )}
              </div>

              <div className="bg-slate-50 dark:bg-slate-800/60 rounded-xl border border-slate-200 dark:border-slate-700 p-4 space-y-2.5">
                <div className="flex justify-between text-sm">
                  <span className="text-slate-600 dark:text-slate-400">Subtotal</span>
                  <span className="font-semibold">{fmtMoney(poTotals.subtotal)}</span>
                </div>
                <div className="flex justify-between items-center text-sm">
                  <span className="text-slate-600 dark:text-slate-400">Discount Rate (%)</span>
                  <input
                    type="number"
                    min="0"
                    max="100"
                    step="0.01"
                    value={poDiscRate}
                    onChange={(e) => setPoDiscRate(parseFloat(e.target.value) || 0)}
                    className="w-24 rounded-lg border border-slate-300 dark:border-slate-700 px-2 py-1 text-right bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100"
                  />
                </div>
                <div className="flex justify-between text-sm">
                  <span className="text-slate-600 dark:text-slate-400">Discount Amount</span>
                  <span>-{fmtMoney(poTotals.discAmt)}</span>
                </div>
                <hr className="border-slate-200 dark:border-slate-700" />
                <div className="flex justify-between text-base font-bold text-slate-900 dark:text-slate-100">
                  <span>Total</span>
                  <span>{fmtMoney(poTotals.total)}</span>
                </div>
              </div>
            </div>
          </div>
        </div>
      )}

      {/* VIEW: PURCHASE ORDERS LIST */}
      {view === 'purchase_orders' && (
        <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 shadow-sm overflow-hidden">
          <div className="px-5 py-4 border-b border-slate-200 dark:border-slate-800 flex flex-wrap items-center justify-between gap-3">
            <h2 className="text-lg font-bold text-slate-900 dark:text-slate-100">Purchase Orders</h2>
            <div className="flex flex-wrap items-center gap-2">
              <input type="text" placeholder="Search PO#, Vendor, Ref..." value={poQ} onChange={(e) => setPoQ(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-1.5 text-xs w-56" />
              <select value={poStatusFilter} onChange={(e) => setPoStatusFilter(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 px-2.5 py-1.5 text-xs bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100">
                <option value="All">All Statuses</option>
                <option value="Not Received">Not Received</option>
                <option value="Received">Received</option>
                <option value="Billed">Billed</option>
                <option value="Cancelled">Cancelled</option>
              </select>
              <button type="button" onClick={() => openNewPurchaseOrder()} className="px-3 py-1.5 rounded-lg bg-brand-700 text-white text-xs font-semibold hover:bg-brand-800">
                + New Purchase Order
              </button>
            </div>
          </div>
          <div className="overflow-x-auto">
            <table className="w-full text-sm text-left">
              <thead className="bg-slate-50 dark:bg-slate-800/70 text-xs font-semibold text-slate-500 dark:text-slate-400">
                <tr>
                  <th className="px-4 py-3">PO Code</th>
                  <th className="px-4 py-3">Date</th>
                  <th className="px-4 py-3">Vendor</th>
                  <th className="px-4 py-3">Ref. Number</th>
                  <th className="px-4 py-3 text-right">Total</th>
                  <th className="px-4 py-3">Status</th>
                  <th className="px-4 py-3">Supplier Inv #</th>
                  <th className="px-4 py-3 text-right">Actions</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                {!poList.length ? (
                  <tr><td colSpan={8} className="px-4 py-8 text-center text-xs text-slate-500 dark:text-slate-400">No purchase orders found.</td></tr>
                ) : (
                  poList.map((r) => {
                    const canReceive = r.status === 'Not Received' || r.status === 'Partially Received';
                    return (
                      <tr key={r.po_id} className="hover:bg-slate-50 dark:hover:bg-slate-800/60">
                        <td className="px-4 py-3 font-semibold text-brand-700 dark:text-brand-400">{r.po_code}</td>
                        <td className="px-4 py-3">{r.po_date}</td>
                        <td className="px-4 py-3">{r.vendor_name}</td>
                        <td className="px-4 py-3">{r.ref_number || '—'}</td>
                        <td className="px-4 py-3 text-right font-semibold">{fmtMoney(r.total_amount)}</td>
                        <td className="px-4 py-3"><StatusBadge status={r.status} /></td>
                        <td className="px-4 py-3">{r.supplier_invoice_no || '—'}</td>
                        <td className="px-4 py-3 text-right whitespace-nowrap space-x-1">
                          <button type="button" onClick={() => openEditPurchaseOrder(r.po_id)} className="px-2.5 py-1 rounded-lg border border-slate-300 dark:border-slate-700 text-slate-700 dark:text-slate-200 text-xs font-semibold hover:bg-slate-100 dark:hover:bg-slate-800">
                            {r.status === 'Billed' ? 'View' : 'Edit'}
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
                              className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-amber-500 text-white text-xs font-semibold hover:bg-amber-600"
                            >
                              <ArrowDownToLine className="w-3 h-3" /> Receive
                            </button>
                          )}
                          <a href={erpService.documentPdfUrl('po', r.po_id)} target="_blank" rel="noreferrer" className="inline-block px-2.5 py-1 rounded-lg border border-slate-300 dark:border-slate-700 text-slate-700 dark:text-slate-200 text-xs font-semibold hover:bg-slate-100 dark:hover:bg-slate-800">
                            PDF
                          </a>
                        </td>
                      </tr>
                    );
                  })
                )}
              </tbody>
            </table>
          </div>
        </div>
      )}

      {/* VIEW: RECEIVING NOTES */}
      {view === 'receiving_notes' && (
        <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 shadow-sm overflow-hidden">
          <div className="px-5 py-4 border-b border-slate-200 dark:border-slate-800 flex flex-wrap items-center justify-between gap-3">
            <h2 className="text-lg font-bold text-slate-900 dark:text-slate-100">Receiving Notes (Inventory)</h2>
            <div className="flex flex-wrap items-center gap-2">
              <input type="text" placeholder="Search RN#, PO#, Supplier Inv..." value={rnQ} onChange={(e) => setRnQ(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-1.5 text-xs w-56" />
              <select value={rnStatusFilter} onChange={(e) => setRnStatusFilter(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 px-2.5 py-1.5 text-xs bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100">
                <option value="All">All Statuses</option>
                <option value="To Bill">To Bill</option>
                <option value="Billed">Billed</option>
              </select>
            </div>
          </div>
          <div className="overflow-x-auto">
            <table className="w-full text-sm text-left">
              <thead className="bg-slate-50 dark:bg-slate-800/70 text-xs font-semibold text-slate-500 dark:text-slate-400">
                <tr>
                  <th className="px-4 py-3">RN Code</th>
                  <th className="px-4 py-3">Receive Date</th>
                  <th className="px-4 py-3">PO Code</th>
                  <th className="px-4 py-3">Vendor</th>
                  <th className="px-4 py-3">Supplier Inv #</th>
                  <th className="px-4 py-3 text-right">Total</th>
                  <th className="px-4 py-3">Status</th>
                  <th className="px-4 py-3 text-right">Action</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                {!rnList.length ? (
                  <tr><td colSpan={8} className="px-4 py-8 text-center text-xs text-slate-500 dark:text-slate-400">No receiving notes found.</td></tr>
                ) : (
                  rnList.map((r) => (
                    <tr key={r.rn_id} className="hover:bg-slate-50 dark:hover:bg-slate-800/60">
                      <td className="px-4 py-3 font-semibold text-brand-700 dark:text-brand-400">{r.rn_code}</td>
                      <td className="px-4 py-3">{r.receive_date}</td>
                      <td className="px-4 py-3">{r.po_code}</td>
                      <td className="px-4 py-3">{r.vendor_name}</td>
                      <td className="px-4 py-3">{r.supplier_invoice_no}</td>
                      <td className="px-4 py-3 text-right font-semibold">{fmtMoney(r.total_amount)}</td>
                      <td className="px-4 py-3"><StatusBadge status={r.status} /></td>
                      <td className="px-4 py-3 text-right">
                        {r.status === 'To Bill' ? (
                          <button
                            type="button"
                            disabled={busyAction}
                            onClick={() => handleMarkRnBilled(r.rn_id)}
                            className="inline-flex items-center gap-1 px-3 py-1 rounded-lg bg-emerald-600 text-white text-xs font-semibold hover:bg-emerald-700"
                          >
                            <CheckCircle2 className="w-3.5 h-3.5" /> Mark Billed
                          </button>
                        ) : (
                          <span className="text-xs font-semibold text-emerald-700 dark:text-emerald-400">Billed</span>
                        )}
                      </td>
                    </tr>
                  ))
                )}
              </tbody>
            </table>
          </div>
        </div>
      )}

      {/* VIEW: CUSTOMERS DIRECTORY */}
      {view === 'customers' && (
        <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 shadow-sm overflow-hidden">
          <div className="px-5 py-4 border-b border-slate-200 dark:border-slate-800 flex flex-wrap items-center justify-between gap-3">
            <h2 className="text-lg font-bold text-slate-900 dark:text-slate-100">Leads &amp; Customers</h2>
            <div className="flex flex-wrap items-center gap-2">
              <input type="text" placeholder="Search customer..." value={custQ} onChange={(e) => setCustQ(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-1.5 text-xs w-56" />
              <button type="button" onClick={() => setCustModal({ open: true, id: 0 })} className="px-3 py-1.5 rounded-lg bg-brand-700 text-white text-xs font-semibold hover:bg-brand-800">+ New Customer</button>
            </div>
          </div>
          <div className="overflow-x-auto">
            <table className="w-full text-sm text-left">
              <thead className="bg-slate-50 dark:bg-slate-800/70 text-xs font-semibold text-slate-500 dark:text-slate-400">
                <tr>
                  <th className="px-4 py-3">Code</th>
                  <th className="px-4 py-3">Customer Name</th>
                  <th className="px-4 py-3">Email</th>
                  <th className="px-4 py-3">Phone</th>
                  <th className="px-4 py-3">Address</th>
                  <th className="px-4 py-3">Terms</th>
                  <th className="px-4 py-3 text-right">Actions</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                {!customers.length ? (
                  <tr><td colSpan={7} className="px-4 py-8 text-center text-xs text-slate-500 dark:text-slate-400">No customers found.</td></tr>
                ) : (
                  customers.map((c) => (
                    <tr key={c.customer_id} className="hover:bg-slate-50 dark:hover:bg-slate-800/60">
                      <td className="px-4 py-3 font-mono text-xs">{c.customer_no}</td>
                      <td className="px-4 py-3 font-semibold text-slate-900 dark:text-slate-100">{c.customer_name}</td>
                      <td className="px-4 py-3 text-xs">{c.customer_email || '—'}</td>
                      <td className="px-4 py-3 text-xs">{c.customer_phone || '—'}</td>
                      <td className="px-4 py-3 text-xs max-w-xs truncate">{c.billing_address || c.shipping_address || '—'}</td>
                      <td className="px-4 py-3"><StatusBadge status={c.payment_terms_label || 'NET 30'} /></td>
                      <td className="px-4 py-3 text-right whitespace-nowrap space-x-1">
                        <button type="button" onClick={() => setCustModal({ open: true, id: c.customer_id })} className="px-2.5 py-1 rounded-lg border border-slate-300 dark:border-slate-700 text-slate-700 dark:text-slate-200 text-xs font-semibold hover:bg-slate-100 dark:hover:bg-slate-800">Edit</button>
                        <button type="button" onClick={() => openNewSalesOrder(c.customer_id)} className="px-2.5 py-1 rounded-lg border border-emerald-300 dark:border-emerald-800 text-emerald-700 dark:text-emerald-400 text-xs font-semibold hover:bg-emerald-50 dark:hover:bg-emerald-950/40">+ SO</button>
                      </td>
                    </tr>
                  ))
                )}
              </tbody>
            </table>
          </div>
        </div>
      )}

      {/* VIEW: VENDORS DIRECTORY */}
      {view === 'vendors' && (
        <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 shadow-sm overflow-hidden">
          <div className="px-5 py-4 border-b border-slate-200 dark:border-slate-800 flex flex-wrap items-center justify-between gap-3">
            <h2 className="text-lg font-bold text-slate-900 dark:text-slate-100">Vendors Directory</h2>
            <div className="flex flex-wrap items-center gap-2">
              <input type="text" placeholder="Search vendor..." value={vndQ} onChange={(e) => setVndQ(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-1.5 text-xs w-56" />
              <button type="button" onClick={() => setVndModal({ open: true, vendor: null })} className="px-3 py-1.5 rounded-lg bg-brand-700 text-white text-xs font-semibold hover:bg-brand-800">+ New Vendor</button>
            </div>
          </div>
          <div className="overflow-x-auto">
            <table className="w-full text-sm text-left">
              <thead className="bg-slate-50 dark:bg-slate-800/70 text-xs font-semibold text-slate-500 dark:text-slate-400">
                <tr>
                  <th className="px-4 py-3">Code</th>
                  <th className="px-4 py-3">Vendor Name</th>
                  <th className="px-4 py-3">Contact</th>
                  <th className="px-4 py-3">Email</th>
                  <th className="px-4 py-3">Phone</th>
                  <th className="px-4 py-3">Terms</th>
                  <th className="px-4 py-3 text-right">Actions</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                {!vendors.length ? (
                  <tr><td colSpan={7} className="px-4 py-8 text-center text-xs text-slate-500 dark:text-slate-400">No vendors found.</td></tr>
                ) : (
                  vendors.map((v) => (
                    <tr key={v.vendor_id} className="hover:bg-slate-50 dark:hover:bg-slate-800/60">
                      <td className="px-4 py-3 font-mono text-xs">{v.vendor_code}</td>
                      <td className="px-4 py-3 font-semibold text-slate-900 dark:text-slate-100">{v.vendor_name}</td>
                      <td className="px-4 py-3 text-xs">{v.contact_person || '—'}</td>
                      <td className="px-4 py-3 text-xs">{v.email || '—'}</td>
                      <td className="px-4 py-3 text-xs">{v.phone || '—'}</td>
                      <td className="px-4 py-3 text-xs">{v.payment_terms_label || 'Due on receipt'}</td>
                      <td className="px-4 py-3 text-right whitespace-nowrap space-x-1">
                        <button type="button" onClick={() => setVndModal({ open: true, vendor: v })} className="px-2.5 py-1 rounded-lg border border-slate-300 dark:border-slate-700 text-slate-700 dark:text-slate-200 text-xs font-semibold hover:bg-slate-100 dark:hover:bg-slate-800">Edit</button>
                        <button type="button" onClick={() => openNewPurchaseOrder(v.vendor_id)} className="px-2.5 py-1 rounded-lg border border-sky-300 dark:border-sky-800 text-sky-700 dark:text-sky-300 text-xs font-semibold hover:bg-sky-50 dark:hover:bg-sky-950/40">+ PO</button>
                      </td>
                    </tr>
                  ))
                )}
              </tbody>
            </table>
          </div>
        </div>
      )}

      {/* VIEW: PRODUCTS CATALOG */}
      {view === 'products' && (
        <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 shadow-sm overflow-hidden">
          <div className="px-5 py-4 border-b border-slate-200 dark:border-slate-800 flex flex-wrap items-center justify-between gap-3">
            <h2 className="text-lg font-bold text-slate-900 dark:text-slate-100">Products Catalog</h2>
            <div className="flex flex-wrap items-center gap-2">
              <input type="text" placeholder="Search SKU or Product..." value={prdQ} onChange={(e) => setPrdQ(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-1.5 text-xs w-56" />
              <button type="button" onClick={() => setProdModalOpen(true)} className="px-3 py-1.5 rounded-lg bg-brand-700 text-white text-xs font-semibold hover:bg-brand-800">+ New Product</button>
            </div>
          </div>
          <div className="overflow-x-auto">
            <table className="w-full text-sm text-left">
              <thead className="bg-slate-50 dark:bg-slate-800/70 text-xs font-semibold text-slate-500 dark:text-slate-400">
                <tr>
                  <th className="px-4 py-3">SKU</th>
                  <th className="px-4 py-3">Product Name</th>
                  <th className="px-4 py-3">Collection</th>
                  <th className="px-4 py-3 text-right">Price</th>
                  <th className="px-4 py-3 text-right">Stock</th>
                  <th className="px-4 py-3">Location</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                {!products.length ? (
                  <tr><td colSpan={6} className="px-4 py-8 text-center text-xs text-slate-500 dark:text-slate-400">No products found.</td></tr>
                ) : (
                  products.map((p) => (
                    <tr key={p.id} className="hover:bg-slate-50 dark:hover:bg-slate-800/60">
                      <td className="px-4 py-3 font-mono text-xs">{p.sku || '—'}</td>
                      <td className="px-4 py-3 font-semibold text-slate-900 dark:text-slate-100">{p.name}</td>
                      <td className="px-4 py-3 text-xs">{p.collection || 'GENERAL'}</td>
                      <td className="px-4 py-3 text-right font-semibold">{fmtMoney(p.final_price)}</td>
                      <td className="px-4 py-3 text-right">{p.stock_qty}</td>
                      <td className="px-4 py-3 text-xs">{p.default_location || 'MAIN WAREHOUSE'}</td>
                    </tr>
                  ))
                )}
              </tbody>
            </table>
          </div>
        </div>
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
        size="sm"
        footer={
          <>
            <button type="button" onClick={() => setReceiveModal({ open: false, poId: 0, poCode: '' })} className="px-4 py-2 rounded-lg text-sm border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-700">Cancel</button>
            <button type="button" disabled={busyAction} onClick={handleReceivePo} className="px-4 py-2 rounded-lg text-sm font-semibold bg-amber-500 text-white hover:bg-amber-600">
              {busyAction ? 'Creating...' : 'Create Receiving Note'}
            </button>
          </>
        }
      >
        <div className="space-y-3 text-sm">
          <div>
            <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Supplier Invoice / Reference # *</label>
            <input type="text" value={recSupInv} onChange={(e) => setRecSupInv(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-3 py-2" autoFocus />
          </div>
          <div>
            <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Receive Date</label>
            <input type="date" value={recDate} onChange={(e) => setRecDate(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-3 py-2" />
          </div>
          <div>
            <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Notes</label>
            <textarea rows={2} value={recNotes} onChange={(e) => setRecNotes(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-3 py-2" />
          </div>
        </div>
      </Modal>
    </div>
  );
};

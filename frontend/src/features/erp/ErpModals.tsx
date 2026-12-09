import React, { useEffect, useState } from 'react';
import { Plus, Trash2, Search, CheckSquare, Square, Zap } from 'lucide-react';
import { Modal } from '../../components/Modal';
import { erpService } from '../../services';
import { fmtMoney, todayYmd } from '../../lib/format';
import { useToast } from '../../context/ToastContext';
import type { CustomerRow, ErpProduct, ErpVendor } from '../../types';

// ---------------- Customer / Contact Modal ----------------
interface CustContact {
  contact_name: string;
  role_title: string;
  email: string;
  phone: string;
  is_primary: number;
}

export const ErpCustomerModal: React.FC<{
  open: boolean;
  customerId: number;
  onClose: () => void;
  onSaved: (saved: CustomerRow) => void;
}> = ({ open, customerId, onClose, onSaved }) => {
  const { notify } = useToast();
  const [busy, setBusy] = useState(false);
  const [custType, setCustType] = useState<'COMPANY' | 'INDIVIDUAL'>('COMPANY');
  const [name, setName] = useState('');
  const [email, setEmail] = useState('');
  const [phone, setPhone] = useState('');
  const [website, setWebsite] = useState('');
  const [taxpayerId, setTaxpayerId] = useState('');
  const [terms, setTerms] = useState('NET 30');
  const [billStreet, setBillStreet] = useState('');
  const [billLine2, setBillLine2] = useState('');
  const [billCity, setBillCity] = useState('');
  const [billState, setBillState] = useState('');
  const [billZip, setBillZip] = useState('');
  const [billCountry, setBillCountry] = useState('United States');
  const [sameDeliv, setSameDeliv] = useState(true);
  const [shipStreet, setShipStreet] = useState('');
  const [shipLine2, setShipLine2] = useState('');
  const [shipCity, setShipCity] = useState('');
  const [shipState, setShipState] = useState('');
  const [shipZip, setShipZip] = useState('');
  const [contacts, setContacts] = useState<CustContact[]>([
    { contact_name: '', role_title: '', email: '', phone: '', is_primary: 1 },
  ]);

  useEffect(() => {
    if (!open) return;
    if (customerId > 0) {
      erpService.getCustomerDetail(customerId)
        .then((res) => {
          const d = res?.data;
          if (!d) return;
          setCustType(d.customer_type === 'INDIVIDUAL' ? 'INDIVIDUAL' : 'COMPANY');
          setName(d.customer_name || '');
          setEmail(d.customer_email || '');
          setPhone(d.customer_phone || '');
          setWebsite(d.website || '');
          setTaxpayerId(d.taxpayer_id || '');
          setTerms(d.payment_terms_label || 'NET 30');
          setBillStreet(d.billing_address || '');
          setBillLine2(d.billing_line2 || '');
          setBillCity(d.billing_city || '');
          setBillState(d.billing_state || '');
          setBillZip(d.billing_zip || '');
          setBillCountry(d.billing_country || 'United States');
          const same = d.same_delivery_address === undefined || d.same_delivery_address === null ? true : Number(d.same_delivery_address) === 1;
          setSameDeliv(same);
          setShipStreet(d.shipping_address || '');
          setShipLine2(d.shipping_line2 || '');
          setShipCity(d.shipping_city || '');
          setShipState(d.shipping_state || '');
          setShipZip(d.shipping_zip || '');
          if (Array.isArray(d.contacts) && d.contacts.length) {
            setContacts(d.contacts);
          } else {
            setContacts([{ contact_name: d.customer_contact || '', role_title: '', email: '', phone: d.direct_number || '', is_primary: 1 }]);
          }
        })
        .catch((err) => notify(err?.message || 'Unable to load customer.', 'error'));
    } else {
      setCustType('COMPANY');
      setName('');
      setEmail('');
      setPhone('');
      setWebsite('');
      setTaxpayerId('');
      setTerms('NET 30');
      setBillStreet('');
      setBillLine2('');
      setBillCity('');
      setBillState('');
      setBillZip('');
      setBillCountry('United States');
      setSameDeliv(true);
      setShipStreet('');
      setShipLine2('');
      setShipCity('');
      setShipState('');
      setShipZip('');
      setContacts([{ contact_name: '', role_title: '', email: '', phone: '', is_primary: 1 }]);
    }
  }, [open, customerId, notify]);

  const handleSave = async () => {
    if (!name.trim()) {
      notify('Customer / Company Name is required.', 'warning');
      return;
    }
    setBusy(true);
    try {
      const res = await erpService.saveCustomer({
        customer_id: customerId,
        customer_type: custType,
        customer_name: name.trim(),
        email: email.trim(),
        phone: phone.trim(),
        website: website.trim(),
        taxpayer_id: taxpayerId.trim(),
        payment_terms_label: terms,
        billing_address: billStreet.trim(),
        billing_line2: billLine2.trim(),
        billing_city: billCity.trim(),
        billing_state: billState.trim(),
        billing_zip: billZip.trim(),
        billing_country: billCountry,
        same_delivery_address: sameDeliv ? 1 : 0,
        shipping_address: shipStreet.trim(),
        shipping_line2: shipLine2.trim(),
        shipping_city: shipCity.trim(),
        shipping_state: shipState.trim(),
        shipping_zip: shipZip.trim(),
        shipping_country: billCountry,
        contacts: contacts.filter((c) => c.contact_name.trim() !== ''),
      });
      if (res?.success && res.data) {
        notify(res.message || 'Customer saved.', 'success');
        onSaved(res.data);
        onClose();
      }
    } catch (err: any) {
      notify(err?.message || 'Failed to save customer.', 'error');
    } finally {
      setBusy(false);
    }
  };

  return (
    <Modal
      open={open}
      onClose={onClose}
      title={customerId > 0 ? 'Edit Customer' : 'New Customer'}
      size="lg"
      footer={
        <>
          <button type="button" onClick={onClose} className="px-4 py-2 rounded-lg text-sm border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-700">Cancel</button>
          <button type="button" disabled={busy} onClick={handleSave} className="px-5 py-2 rounded-lg text-sm font-semibold bg-brand-700 text-white hover:bg-brand-800 disabled:opacity-50">
            {busy ? 'Saving...' : 'Done'}
          </button>
        </>
      }
    >
      <div className="space-y-5 text-sm">
        <div className="grid grid-cols-1 md:grid-cols-12 gap-4 items-start">
          <div className="md:col-span-3 text-xs font-bold uppercase tracking-wide text-slate-500 dark:text-slate-400 pt-2">Overview</div>
          <div className="md:col-span-9 space-y-3">
            <div className="inline-flex rounded-lg border border-slate-300 dark:border-slate-700 overflow-hidden">
              {(['COMPANY', 'INDIVIDUAL'] as const).map((t) => (
                <button
                  key={t}
                  type="button"
                  onClick={() => setCustType(t)}
                  className={`px-4 py-1.5 text-xs font-semibold ${custType === t ? 'bg-brand-600 text-white' : 'bg-white dark:bg-slate-800 text-brand-700 dark:text-brand-300'}`}
                >
                  {t === 'COMPANY' ? 'Company' : 'Individual'}
                </button>
              ))}
            </div>
            <input
              type="text"
              placeholder="Company / Pharmacy Name *"
              value={name}
              onChange={(e) => setName(e.target.value)}
              className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2 focus:border-brand-600 dark:focus:border-brand-500 focus:outline-none"
            />
            <input
              type="email"
              placeholder="Email"
              value={email}
              onChange={(e) => setEmail(e.target.value)}
              className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2 focus:border-brand-600 dark:focus:border-brand-500 focus:outline-none"
            />
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
              <input type="text" placeholder="Phone Number" value={phone} onChange={(e) => setPhone(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
              <input type="text" placeholder="Website" value={website} onChange={(e) => setWebsite(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
            </div>
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
              <input type="text" placeholder="Taxpayer ID Number" value={taxpayerId} onChange={(e) => setTaxpayerId(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
              <select value={terms} onChange={(e) => setTerms(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-3 py-2">
                <option value="Due on receipt">Due on receipt</option>
                <option value="NET 15">NET 15</option>
                <option value="NET 30">NET 30</option>
                <option value="AUTOPAY">AUTOPAY</option>
              </select>
            </div>
          </div>
        </div>

        <hr className="border-slate-200 dark:border-slate-800" />

        <div className="grid grid-cols-1 md:grid-cols-12 gap-4 items-start">
          <div className="md:col-span-3 text-xs font-bold uppercase tracking-wide text-slate-500 dark:text-slate-400 pt-2">Address</div>
          <div className="md:col-span-9 space-y-3">
            <input type="text" placeholder="Billing address" value={billStreet} onChange={(e) => setBillStreet(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
            <input type="text" placeholder="Line 2" value={billLine2} onChange={(e) => setBillLine2(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
            <div className="grid grid-cols-1 sm:grid-cols-3 gap-2">
              <input type="text" placeholder="City" value={billCity} onChange={(e) => setBillCity(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
              <input type="text" placeholder="State" value={billState} onChange={(e) => setBillState(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
              <input type="text" placeholder="Postal / Zip Code" value={billZip} onChange={(e) => setBillZip(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
            </div>
            <div className="flex flex-wrap items-center justify-between gap-3 pt-1">
              <div className="text-xs font-medium text-slate-700 dark:text-slate-300">Use same address for delivery</div>
              <div className="inline-flex rounded-lg border border-slate-300 dark:border-slate-700 overflow-hidden">
                <button type="button" onClick={() => setSameDeliv(true)} className={`px-4 py-1 text-xs font-semibold ${sameDeliv ? 'bg-brand-600 text-white' : 'bg-white dark:bg-slate-800 text-brand-700 dark:text-brand-300'}`}>Yes</button>
                <button type="button" onClick={() => setSameDeliv(false)} className={`px-4 py-1 text-xs font-semibold ${!sameDeliv ? 'bg-brand-600 text-white' : 'bg-white dark:bg-slate-800 text-brand-700 dark:text-brand-300'}`}>No</button>
              </div>
            </div>
            {!sameDeliv && (
              <div className="p-3 rounded-xl bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700 space-y-2">
                <input type="text" placeholder="Delivery street address" value={shipStreet} onChange={(e) => setShipStreet(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 px-3 py-2 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500" />
                <input type="text" placeholder="Delivery Line 2" value={shipLine2} onChange={(e) => setShipLine2(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 px-3 py-2 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500" />
                <div className="grid grid-cols-1 sm:grid-cols-3 gap-2">
                  <input type="text" placeholder="City" value={shipCity} onChange={(e) => setShipCity(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 px-3 py-2 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500" />
                  <input type="text" placeholder="State" value={shipState} onChange={(e) => setShipState(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 px-3 py-2 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500" />
                  <input type="text" placeholder="Zip" value={shipZip} onChange={(e) => setShipZip(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 px-3 py-2 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500" />
                </div>
              </div>
            )}
          </div>
        </div>

        <hr className="border-slate-200 dark:border-slate-800" />

        <div className="grid grid-cols-1 md:grid-cols-12 gap-4 items-start">
          <div className="md:col-span-3 text-xs font-bold uppercase tracking-wide text-slate-500 dark:text-slate-400 pt-2">Contacts</div>
          <div className="md:col-span-9 space-y-2">
            {contacts.map((c, idx) => (
              <div key={idx} className="grid grid-cols-1 sm:grid-cols-12 gap-2 items-center">
                <input
                  type="text"
                  placeholder="Contact Name"
                  value={c.contact_name}
                  onChange={(e) => {
                    const copy = [...contacts];
                    copy[idx] = { ...copy[idx], contact_name: e.target.value };
                    setContacts(copy);
                  }}
                  className="sm:col-span-3 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-2.5 py-1.5 text-xs"
                />
                <input
                  type="text"
                  placeholder="Role"
                  value={c.role_title}
                  onChange={(e) => {
                    const copy = [...contacts];
                    copy[idx] = { ...copy[idx], role_title: e.target.value };
                    setContacts(copy);
                  }}
                  className="sm:col-span-2 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-2.5 py-1.5 text-xs"
                />
                <input
                  type="email"
                  placeholder="Email"
                  value={c.email}
                  onChange={(e) => {
                    const copy = [...contacts];
                    copy[idx] = { ...copy[idx], email: e.target.value };
                    setContacts(copy);
                  }}
                  className="sm:col-span-3 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-2.5 py-1.5 text-xs"
                />
                <input
                  type="text"
                  placeholder="Phone"
                  value={c.phone}
                  onChange={(e) => {
                    const copy = [...contacts];
                    copy[idx] = { ...copy[idx], phone: e.target.value };
                    setContacts(copy);
                  }}
                  className="sm:col-span-2 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-2.5 py-1.5 text-xs"
                />
                <div className="sm:col-span-2 flex items-center justify-between gap-1">
                  <label className="flex items-center gap-1 text-[11px] text-slate-600 dark:text-slate-400 cursor-pointer">
                    <input
                      type="radio"
                      checked={Number(c.is_primary) === 1}
                      onChange={() => setContacts(contacts.map((x, j) => ({ ...x, is_primary: j === idx ? 1 : 0 })))}
                    />
                    Prim
                  </label>
                  <button
                    type="button"
                    onClick={() => setContacts(contacts.filter((_, j) => j !== idx))}
                    className="p-1 text-rose-600 dark:text-rose-400 hover:bg-rose-50 dark:hover:bg-rose-950/40 rounded"
                  >
                    <Trash2 className="w-3.5 h-3.5" />
                  </button>
                </div>
              </div>
            ))}
            <button
              type="button"
              onClick={() => setContacts([...contacts, { contact_name: '', role_title: '', email: '', phone: '', is_primary: 0 }])}
              className="inline-flex items-center gap-1 px-3 py-1.5 rounded-lg border border-brand-200 dark:border-brand-800 text-brand-700 dark:text-brand-300 text-xs font-semibold hover:bg-brand-50 dark:hover:bg-brand-950/50"
            >
              <Plus className="w-3.5 h-3.5" /> New Customer Contact
            </button>
          </div>
        </div>
      </div>
    </Modal>
  );
};

// ---------------- Vendor Modal ----------------
export const ErpVendorModal: React.FC<{
  open: boolean;
  vendor: ErpVendor | null;
  onClose: () => void;
  onSaved: (v: ErpVendor) => void;
}> = ({ open, vendor, onClose, onSaved }) => {
  const { notify } = useToast();
  const [busy, setBusy] = useState(false);
  const [name, setName] = useState('');
  const [contact, setContact] = useState('');
  const [email, setEmail] = useState('');
  const [phone, setPhone] = useState('');
  const [address, setAddress] = useState('');
  const [terms, setTerms] = useState('Due on receipt');

  useEffect(() => {
    if (!open) return;
    setName(vendor?.vendor_name || '');
    setContact(vendor?.contact_person || '');
    setEmail(vendor?.email || '');
    setPhone(vendor?.phone || '');
    setAddress(vendor?.billing_address || '');
    setTerms(vendor?.payment_terms_label || 'Due on receipt');
  }, [open, vendor]);

  const handleSave = async () => {
    if (!name.trim()) {
      notify('Vendor name is required.', 'warning');
      return;
    }
    setBusy(true);
    try {
      const res = await erpService.saveVendor({
        vendor_id: vendor?.vendor_id || 0,
        vendor_name: name.trim(),
        contact_person: contact.trim(),
        email: email.trim(),
        phone: phone.trim(),
        billing_address: address.trim(),
        payment_terms_label: terms,
      });
      if (res?.success && res.data) {
        notify(res.message || 'Vendor saved.', 'success');
        onSaved(res.data);
        onClose();
      }
    } catch (err: any) {
      notify(err?.message || 'Failed to save vendor.', 'error');
    } finally {
      setBusy(false);
    }
  };

  return (
    <Modal
      open={open}
      onClose={onClose}
      title={vendor ? `Edit Vendor (${vendor.vendor_code})` : 'New Vendor'}
      size="md"
      footer={
        <>
          <button type="button" onClick={onClose} className="px-4 py-2 rounded-lg text-sm border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-700">Cancel</button>
          <button type="button" disabled={busy} onClick={handleSave} className="px-5 py-2 rounded-lg text-sm font-semibold bg-brand-700 text-white hover:bg-brand-800 disabled:opacity-50">
            {busy ? 'Saving...' : 'Save Vendor'}
          </button>
        </>
      }
    >
      <div className="space-y-3 text-sm">
        <div>
          <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Vendor Name *</label>
          <input type="text" value={name} onChange={(e) => setName(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-3 py-2" />
        </div>
        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <div>
            <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Contact Person</label>
            <input type="text" value={contact} onChange={(e) => setContact(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-3 py-2" />
          </div>
          <div>
            <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Payment Terms</label>
            <input type="text" value={terms} onChange={(e) => setTerms(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-3 py-2" />
          </div>
        </div>
        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <div>
            <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Email</label>
            <input type="email" value={email} onChange={(e) => setEmail(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-3 py-2" />
          </div>
          <div>
            <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Phone</label>
            <input type="text" value={phone} onChange={(e) => setPhone(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-3 py-2" />
          </div>
        </div>
        <div>
          <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Address</label>
          <textarea rows={2} value={address} onChange={(e) => setAddress(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-3 py-2" />
        </div>
      </div>
    </Modal>
  );
};

// ---------------- New Product Modal ----------------
export const ErpProductModal: React.FC<{
  open: boolean;
  onClose: () => void;
  onSaved: (p: ErpProduct) => void;
}> = ({ open, onClose, onSaved }) => {
  const { notify } = useToast();
  const [busy, setBusy] = useState(false);
  const [name, setName] = useState('');
  const [sku, setSku] = useState('');
  const [price, setPrice] = useState('0.00');
  const [stock, setStock] = useState('0');
  const [loc, setLoc] = useState('MAIN WAREHOUSE');
  const [desc, setDesc] = useState('');

  useEffect(() => {
    if (!open) return;
    setName('');
    setSku('');
    setPrice('0.00');
    setStock('0');
    setLoc('MAIN WAREHOUSE');
    setDesc('');
  }, [open]);

  const handleSave = async () => {
    if (!name.trim()) {
      notify('Product name is required.', 'warning');
      return;
    }
    setBusy(true);
    try {
      const res = await erpService.saveProduct({
        name: name.trim(),
        sku: sku.trim(),
        final_price: parseFloat(price) || 0,
        stock_qty: parseInt(stock, 10) || 0,
        default_location: loc.trim() || 'MAIN WAREHOUSE',
        description: desc.trim(),
      });
      if (res?.success && res.data) {
        notify(res.message || 'Product added.', 'success');
        onSaved(res.data);
        onClose();
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to save product.', 'error');
    } finally {
      setBusy(false);
    }
  };

  return (
    <Modal
      open={open}
      onClose={onClose}
      title="New Product or Service"
      size="md"
      footer={
        <>
          <button type="button" onClick={onClose} className="px-4 py-2 rounded-lg text-sm border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-700">Cancel</button>
          <button type="button" disabled={busy} onClick={handleSave} className="px-5 py-2 rounded-lg text-sm font-semibold bg-brand-700 text-white hover:bg-brand-800 disabled:opacity-50">
            {busy ? 'Adding...' : 'Add Product'}
          </button>
        </>
      }
    >
      <div className="space-y-3 text-sm">
        <div>
          <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Product Name *</label>
          <input type="text" value={name} onChange={(e) => setName(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-3 py-2" />
        </div>
        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <div>
            <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">SKU</label>
            <input type="text" value={sku} onChange={(e) => setSku(e.target.value)} placeholder="Auto if blank" className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
          </div>
          <div>
            <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Default Price (USD)</label>
            <input type="number" step="0.01" min="0" value={price} onChange={(e) => setPrice(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-3 py-2" />
          </div>
        </div>
        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <div>
            <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Initial Stock Qty</label>
            <input type="number" min="0" value={stock} onChange={(e) => setStock(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-3 py-2" />
          </div>
          <div>
            <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Location</label>
            <input type="text" value={loc} onChange={(e) => setLoc(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-3 py-2" />
          </div>
        </div>
        <div>
          <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Description</label>
          <textarea rows={2} value={desc} onChange={(e) => setDesc(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-3 py-2" />
        </div>
      </div>
    </Modal>
  );
};

// ---------------- Product Picker Modal ----------------
export const ErpProductPickerModal: React.FC<{
  open: boolean;
  onClose: () => void;
  onSelect: (p: ErpProduct) => void;
  onOpenNewProduct: () => void;
}> = ({ open, onClose, onSelect, onOpenNewProduct }) => {
  const [q, setQ] = useState('');
  const [rows, setRows] = useState<ErpProduct[]>([]);
  const [loading, setLoading] = useState(false);

  useEffect(() => {
    if (!open) return;
    setLoading(true);
    const t = window.setTimeout(() => {
      erpService.listProducts(q)
        .then((res) => setRows(res?.data || []))
        .catch(() => setRows([]))
        .finally(() => setLoading(false));
    }, 150);
    return () => window.clearTimeout(t);
  }, [open, q]);

  return (
    <Modal open={open} onClose={onClose} title="Select Product or Service" size="lg">
      <div className="flex flex-wrap items-center justify-between gap-2 mb-3">
        <div className="relative flex-1 min-w-[200px]">
          <Search className="w-4 h-4 text-slate-400 dark:text-slate-500 absolute left-3 top-2.5" />
          <input
            type="text"
            value={q}
            onChange={(e) => setQ(e.target.value)}
            placeholder="Search products or SKU..."
            className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 pl-9 pr-3 py-1.5 text-sm"
            autoFocus
          />
        </div>
        <button
          type="button"
          onClick={onOpenNewProduct}
          className="px-3 py-1.5 rounded-lg bg-brand-700 text-white text-xs font-semibold hover:bg-brand-800"
        >
          + New Product
        </button>
      </div>
      <div className="overflow-x-auto border border-slate-200 dark:border-slate-800 rounded-xl max-h-96 overflow-y-auto erp-scroll-thin">
        <table className="w-full text-sm text-left">
          <thead className="bg-slate-50 dark:bg-slate-800 text-xs font-semibold text-slate-500 dark:text-slate-400 sticky top-0">
            <tr>
              <th className="px-3 py-2">SKU</th>
              <th className="px-3 py-2">Product</th>
              <th className="px-3 py-2 text-right">Price</th>
              <th className="px-3 py-2 text-right">Stock</th>
              <th className="px-3 py-2 text-right"></th>
            </tr>
          </thead>
          <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
            {loading ? (
              <tr><td colSpan={5} className="px-3 py-6 text-center text-xs text-slate-500 dark:text-slate-400">Searching...</td></tr>
            ) : !rows.length ? (
              <tr><td colSpan={5} className="px-3 py-6 text-center text-xs text-slate-500 dark:text-slate-400">No products found.</td></tr>
            ) : (
              rows.map((p) => (
                <tr key={p.id} className="hover:bg-slate-50 dark:hover:bg-slate-800/60">
                  <td className="px-3 py-2 font-mono text-xs">{p.sku || '—'}</td>
                  <td className="px-3 py-2 font-medium text-slate-900 dark:text-slate-100">
                    {p.name}
                    {p.description && p.description !== p.name && <div className="text-xs text-slate-500 dark:text-slate-400">{p.description}</div>}
                  </td>
                  <td className="px-3 py-2 text-right font-semibold">{fmtMoney(p.final_price)}</td>
                  <td className="px-3 py-2 text-right">{p.stock_qty}</td>
                  <td className="px-3 py-2 text-right">
                    <button
                      type="button"
                      onClick={() => {
                        onSelect(p);
                        onClose();
                      }}
                      className="px-3 py-1 rounded-lg bg-brand-600 text-white text-xs font-semibold hover:bg-brand-700"
                    >
                      Add
                    </button>
                  </td>
                </tr>
              ))
            )}
          </tbody>
        </table>
      </div>
    </Modal>
  );
};

// ---------------- Batch Convert Sales Orders -> Invoices Modal ----------------
export const ErpConvertSoModal: React.FC<{
  open: boolean;
  customers: CustomerRow[];
  onClose: () => void;
  onConverted: () => void;
}> = ({ open, customers, onClose, onConverted }) => {
  const { notify } = useToast();
  const [after, setAfter] = useState('');
  const [before, setBefore] = useState('');
  const [customerId, setCustomerId] = useState('');
  const [convDate, setConvDate] = useState(todayYmd());
  const [rows, setRows] = useState<any[]>([]);
  const [selectedIds, setSelectedIds] = useState<number[]>([]);
  const [loading, setLoading] = useState(false);
  const [submitting, setSubmitting] = useState(false);

  const loadList = async () => {
    setLoading(true);
    try {
      const res = await erpService.listConvertibleSalesOrders({
        after,
        before,
        customer_id: customerId,
      });
      setRows(res?.data || []);
      setSelectedIds([]);
    } catch (err: any) {
      notify(err?.message || 'Unable to load convertible sales orders.', 'error');
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    if (open) {
      setConvDate(todayYmd());
      loadList();
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [open]);

  const toggleId = (id: number) => {
    setSelectedIds((prev) => (prev.includes(id) ? prev.filter((x) => x !== id) : [...prev, id]));
  };

  const handleConvert = async () => {
    if (!selectedIds.length) {
      notify('Select at least one Sales Order to convert.', 'warning');
      return;
    }
    setSubmitting(true);
    try {
      const res = await erpService.convertSalesOrders(selectedIds, convDate || todayYmd());
      if (res?.success) {
        notify(res.message || 'Sales Orders converted to Invoices.', 'success');
        onConverted();
        onClose();
      }
    } catch (err: any) {
      notify(err?.message || 'Conversion failed.', 'error');
    } finally {
      setSubmitting(false);
    }
  };

  return (
    <Modal
      open={open}
      onClose={onClose}
      title="Convert Sales Orders to Invoices"
      size="xl"
      footer={
        <>
          <button type="button" onClick={onClose} className="px-4 py-2 rounded-lg text-sm border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-700">Cancel</button>
          <button type="button" disabled={submitting} onClick={handleConvert} className="px-5 py-2 rounded-lg text-sm font-semibold bg-brand-700 text-white hover:bg-brand-800 disabled:opacity-50">
            {submitting ? 'Converting...' : `Convert Selected (${selectedIds.length})`}
          </button>
        </>
      }
    >
      <div className="space-y-4">
        <div className="grid grid-cols-1 sm:grid-cols-4 gap-3 bg-slate-50 dark:bg-slate-800/60 p-3 rounded-xl border border-slate-200 dark:border-slate-700 items-end">
          <div>
            <label className="block text-xs font-semibold text-slate-600 dark:text-slate-400 mb-1">After</label>
            <input type="date" value={after} onChange={(e) => setAfter(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 px-2.5 py-1.5 text-sm bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100" />
          </div>
          <div>
            <label className="block text-xs font-semibold text-slate-600 dark:text-slate-400 mb-1">Before</label>
            <input type="date" value={before} onChange={(e) => setBefore(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 px-2.5 py-1.5 text-sm bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100" />
          </div>
          <div>
            <label className="block text-xs font-semibold text-slate-600 dark:text-slate-400 mb-1">Customer</label>
            <select value={customerId} onChange={(e) => setCustomerId(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 px-2.5 py-1.5 text-sm bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100">
              <option value="">All Customers</option>
              {customers.map((c) => (
                <option key={c.customer_id} value={c.customer_id}>{c.display_label || c.customer_name}</option>
              ))}
            </select>
          </div>
          <button
            type="button"
            onClick={loadList}
            className="inline-flex items-center justify-center gap-1.5 px-4 py-2 rounded-lg bg-brand-600 text-white text-xs font-semibold hover:bg-brand-700"
          >
            <Zap className="w-3.5 h-3.5" /> Apply Filters
          </button>
        </div>

        <div className="overflow-x-auto border border-slate-200 dark:border-slate-800 rounded-xl max-h-72 overflow-y-auto erp-scroll-thin">
          <table className="w-full text-sm text-left">
            <thead className="bg-slate-50 dark:bg-slate-800 text-xs font-semibold text-slate-500 dark:text-slate-400 sticky top-0">
              <tr>
                <th className="px-3 py-2 text-center w-16">Convert</th>
                <th className="px-3 py-2">Date</th>
                <th className="px-3 py-2">Customer</th>
                <th className="px-3 py-2">Code</th>
                <th className="px-3 py-2 text-right">Total</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
              {loading ? (
                <tr><td colSpan={5} className="px-3 py-6 text-center text-xs text-slate-500 dark:text-slate-400">Loading open Sales Orders...</td></tr>
              ) : !rows.length ? (
                <tr><td colSpan={5} className="px-3 py-6 text-center text-xs text-slate-500 dark:text-slate-400">No convertible Sales Orders match filters.</td></tr>
              ) : (
                rows.map((r) => {
                  const checked = selectedIds.includes(Number(r.so_header_id));
                  return (
                    <tr
                      key={r.so_header_id}
                      onClick={() => toggleId(Number(r.so_header_id))}
                      className={`cursor-pointer ${checked ? 'bg-brand-600 text-white' : 'hover:bg-slate-50 dark:hover:bg-slate-800/60'}`}
                    >
                      <td className="px-3 py-2 text-center">
                        <input type="checkbox" checked={checked} onChange={() => {}} className="rounded" />
                      </td>
                      <td className="px-3 py-2">{r.order_date}</td>
                      <td className="px-3 py-2 font-medium">{r.customer_name}</td>
                      <td className="px-3 py-2 font-mono text-xs">{r.so_code}</td>
                      <td className="px-3 py-2 text-right font-semibold">{fmtMoney(r.total_amount)}</td>
                    </tr>
                  );
                })
              )}
            </tbody>
          </table>
        </div>

        <div className="flex flex-wrap items-center justify-between gap-3">
          <div className="flex items-center gap-2">
            <button
              type="button"
              onClick={() => setSelectedIds(rows.map((r) => Number(r.so_header_id)))}
              className="inline-flex items-center gap-1 px-3 py-1.5 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 text-xs font-semibold hover:bg-slate-50 dark:hover:bg-slate-700"
            >
              <CheckSquare className="w-3.5 h-3.5" /> Select All
            </button>
            <button
              type="button"
              onClick={() => setSelectedIds([])}
              className="inline-flex items-center gap-1 px-3 py-1.5 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 text-xs font-semibold hover:bg-slate-50 dark:hover:bg-slate-700"
            >
              <Square className="w-3.5 h-3.5" /> Deselect All
            </button>
          </div>
          <div className="flex items-center gap-2">
            <span className="text-xs font-semibold text-slate-700 dark:text-slate-300">Conversion Date:</span>
            <input
              type="date"
              value={convDate}
              onChange={(e) => setConvDate(e.target.value)}
              className="rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-2.5 py-1.5 text-sm"
            />
          </div>
        </div>
      </div>
    </Modal>
  );
};

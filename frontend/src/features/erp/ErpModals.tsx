import React, { useEffect, useState } from 'react';
import {
  Building2,
  Calendar,
  Check,
  CheckSquare,
  CreditCard,
  DollarSign,
  FileText,
  Globe,
  Hash,
  Layers,
  Mail,
  MapPin,
  Package,
  Phone,
  Plus,
  Search,
  ShoppingCart,
  Square,
  Trash2,
  Truck,
  User,
  Users,
  Zap,
} from 'lucide-react';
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
  const [customerStage, setCustomerStage] = useState<'CUSTOMER' | 'LEAD'>('CUSTOMER');
  const [salesRep, setSalesRep] = useState('');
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
          setCustomerStage(String(d.customer_stage || '').toUpperCase() === 'LEAD' ? 'LEAD' : 'CUSTOMER');
          setSalesRep(d.sales_rep || '');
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
      setCustomerStage('CUSTOMER');
      setSalesRep('');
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
        customer_stage: customerStage,
        sales_rep: salesRep.trim(),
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
      subtitle={
        customerId > 0
          ? 'Update account overview, billing and delivery addresses, and contacts'
          : 'Add a new customer account with billing, delivery, and contacts'
      }
      icon={<Users />}
      tone="indigo"
      size="lg"
      footer={
        <>
          <button type="button" onClick={onClose} className="cust-btn cust-btn--secondary">
            Cancel
          </button>
          <button type="button" disabled={busy} onClick={handleSave} className="cust-btn cust-btn--primary">
            <Check />
            <span>{busy ? 'Saving...' : 'Done'}</span>
          </button>
        </>
      }
    >
      <div>
        <p className="cust-modal-section-label">Overview</p>
        <div className="grid grid-cols-1 sm:grid-cols-2 gap-4 mb-4">
          <div>
            <span className="cust-label">Account Type</span>
            <div>
              <div className="cust-tabs">
                {(['COMPANY', 'INDIVIDUAL'] as const).map((t) => (
                  <button
                    key={t}
                    type="button"
                    onClick={() => setCustType(t)}
                    className={`cust-tab ${custType === t ? 'cust-tab--active' : ''}`}
                  >
                    {t === 'COMPANY' ? 'Company' : 'Individual'}
                  </button>
                ))}
              </div>
            </div>
          </div>

          <div>
            <span className="cust-label">Customer Stage</span>
            <div>
              <div className="cust-tabs">
                {(['CUSTOMER', 'LEAD'] as const).map((st) => (
                  <button
                    key={st}
                    type="button"
                    onClick={() => setCustomerStage(st)}
                    className={`cust-tab ${customerStage === st ? 'cust-tab--active' : ''}`}
                  >
                    {st === 'LEAD' ? 'Lead Customer' : 'Active Customer'}
                  </button>
                ))}
              </div>
            </div>
          </div>
        </div>

        <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <div className="sm:col-span-2">
            <label className="cust-label">
              <Building2 className="w-3.5 h-3.5 text-indigo-500 dark:text-indigo-400 shrink-0" />
              <span>
                Company / Pharmacy Name <span className="cust-req">*</span>
              </span>
            </label>
            <input
              type="text"
              placeholder="Company / Pharmacy Name *"
              value={name}
              onChange={(e) => setName(e.target.value)}
              className="cust-input"
            />
          </div>

          <div>
            <label className="cust-label">
              <User className="w-3.5 h-3.5 text-indigo-500 dark:text-indigo-400 shrink-0" />
              <span>Sales Rep / Owner</span>
            </label>
            <input
              type="text"
              placeholder="Assigned agent / rep"
              value={salesRep}
              onChange={(e) => setSalesRep(e.target.value)}
              className="cust-input"
            />
          </div>

          <div>
            <label className="cust-label">
              <Mail className="w-3.5 h-3.5 text-indigo-500 dark:text-indigo-400 shrink-0" />
              <span>Email</span>
            </label>
            <input
              type="email"
              placeholder="Email"
              value={email}
              onChange={(e) => setEmail(e.target.value)}
              className="cust-input"
            />
          </div>

          <div>
            <label className="cust-label">
              <Phone className="w-3.5 h-3.5 text-indigo-500 dark:text-indigo-400 shrink-0" />
              <span>Phone Number</span>
            </label>
            <input
              type="text"
              placeholder="Phone Number"
              value={phone}
              onChange={(e) => setPhone(e.target.value)}
              className="cust-input"
            />
          </div>

          <div>
            <label className="cust-label">
              <Globe className="w-3.5 h-3.5 text-indigo-500 dark:text-indigo-400 shrink-0" />
              <span>Website</span>
            </label>
            <input
              type="text"
              placeholder="Website"
              value={website}
              onChange={(e) => setWebsite(e.target.value)}
              className="cust-input"
            />
          </div>

          <div>
            <label className="cust-label">
              <Hash className="w-3.5 h-3.5 text-indigo-500 dark:text-indigo-400 shrink-0" />
              <span>Taxpayer ID Number</span>
            </label>
            <input
              type="text"
              placeholder="Taxpayer ID Number"
              value={taxpayerId}
              onChange={(e) => setTaxpayerId(e.target.value)}
              className="cust-input"
            />
          </div>

          <div>
            <label className="cust-label">
              <CreditCard className="w-3.5 h-3.5 text-indigo-500 dark:text-indigo-400 shrink-0" />
              <span>Payment Terms</span>
            </label>
            <select value={terms} onChange={(e) => setTerms(e.target.value)} className="cust-select !w-full">
              <option value="Due on receipt">Due on receipt</option>
              <option value="NET 15">NET 15</option>
              <option value="NET 30">NET 30</option>
              <option value="AUTOPAY">AUTOPAY</option>
            </select>
          </div>
        </div>

        <div className="cust-modal-panel">
          <p className="cust-modal-section-label">Address</p>
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div className="sm:col-span-2">
              <label className="cust-label">
                <MapPin className="w-3.5 h-3.5 text-indigo-500 dark:text-indigo-400 shrink-0" />
                <span>Billing Address</span>
              </label>
              <input
                type="text"
                placeholder="Billing address"
                value={billStreet}
                onChange={(e) => setBillStreet(e.target.value)}
                className="cust-input"
              />
            </div>

            <div className="sm:col-span-2">
              <label className="cust-label">
                <span>Line 2</span>
              </label>
              <input
                type="text"
                placeholder="Line 2"
                value={billLine2}
                onChange={(e) => setBillLine2(e.target.value)}
                className="cust-input"
              />
            </div>

            <div className="sm:col-span-2 grid grid-cols-1 sm:grid-cols-3 gap-3">
              <div>
                <label className="cust-label">
                  <span>City</span>
                </label>
                <input
                  type="text"
                  placeholder="City"
                  value={billCity}
                  onChange={(e) => setBillCity(e.target.value)}
                  className="cust-input"
                />
              </div>
              <div>
                <label className="cust-label">
                  <span>State</span>
                </label>
                <input
                  type="text"
                  placeholder="State"
                  value={billState}
                  onChange={(e) => setBillState(e.target.value)}
                  className="cust-input"
                />
              </div>
              <div>
                <label className="cust-label">
                  <span>Postal / Zip Code</span>
                </label>
                <input
                  type="text"
                  placeholder="Postal / Zip Code"
                  value={billZip}
                  onChange={(e) => setBillZip(e.target.value)}
                  className="cust-input"
                />
              </div>
            </div>
          </div>

          <div className="mt-4 pt-3.5 border-t border-slate-200/80 dark:border-slate-700/70 flex flex-wrap items-center justify-between gap-3">
            <span className="cust-label !mb-0">
              <Truck className="w-3.5 h-3.5 text-indigo-500 dark:text-indigo-400 shrink-0" />
              <span>Use same address for delivery</span>
            </span>
            <div className="cust-tabs">
              <button
                type="button"
                onClick={() => setSameDeliv(true)}
                className={`cust-tab ${sameDeliv ? 'cust-tab--active' : ''}`}
              >
                Yes
              </button>
              <button
                type="button"
                onClick={() => setSameDeliv(false)}
                className={`cust-tab ${!sameDeliv ? 'cust-tab--active' : ''}`}
              >
                No
              </button>
            </div>
          </div>

          {!sameDeliv && (
            <div className="cust-note mt-3 space-y-3">
              <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div className="sm:col-span-2">
                  <label className="cust-label">
                    <Truck className="w-3.5 h-3.5 text-indigo-500 dark:text-indigo-400 shrink-0" />
                    <span>Delivery Street Address</span>
                  </label>
                  <input
                    type="text"
                    placeholder="Delivery street address"
                    value={shipStreet}
                    onChange={(e) => setShipStreet(e.target.value)}
                    className="cust-input"
                  />
                </div>
                <div className="sm:col-span-2">
                  <label className="cust-label">
                    <span>Delivery Line 2</span>
                  </label>
                  <input
                    type="text"
                    placeholder="Delivery Line 2"
                    value={shipLine2}
                    onChange={(e) => setShipLine2(e.target.value)}
                    className="cust-input"
                  />
                </div>
                <div className="sm:col-span-2 grid grid-cols-1 sm:grid-cols-3 gap-3">
                  <div>
                    <label className="cust-label">
                      <span>City</span>
                    </label>
                    <input
                      type="text"
                      placeholder="City"
                      value={shipCity}
                      onChange={(e) => setShipCity(e.target.value)}
                      className="cust-input"
                    />
                  </div>
                  <div>
                    <label className="cust-label">
                      <span>State</span>
                    </label>
                    <input
                      type="text"
                      placeholder="State"
                      value={shipState}
                      onChange={(e) => setShipState(e.target.value)}
                      className="cust-input"
                    />
                  </div>
                  <div>
                    <label className="cust-label">
                      <span>Zip</span>
                    </label>
                    <input
                      type="text"
                      placeholder="Zip"
                      value={shipZip}
                      onChange={(e) => setShipZip(e.target.value)}
                      className="cust-input"
                    />
                  </div>
                </div>
              </div>
            </div>
          )}
        </div>

        <div className="cust-modal-panel">
          <div className="flex flex-wrap items-center justify-between gap-2 mb-3">
            <p className="cust-modal-section-label !mb-0">Contacts</p>
            <button
              type="button"
              onClick={() =>
                setContacts([...contacts, { contact_name: '', role_title: '', email: '', phone: '', is_primary: 0 }])
              }
              className="cust-btn cust-btn--ghost cust-btn--sm"
            >
              <Plus />
              <span>New Customer Contact</span>
            </button>
          </div>

          <div className="cust-table-scroll">
            <table className="cust-table">
              <thead>
                <tr className="cust-col-row">
                  <th>Contact Name</th>
                  <th>Role</th>
                  <th>Email</th>
                  <th>Phone</th>
                  <th className="cust-center">Primary</th>
                  <th className="cust-center"></th>
                </tr>
              </thead>
              <tbody>
                {contacts.length === 0 ? (
                  <tr>
                    <td colSpan={6} className="cust-empty-cell">
                      <div className="cust-empty-box">
                        No contacts added yet. Click &ldquo;New Customer Contact&rdquo; to add one.
                      </div>
                    </td>
                  </tr>
                ) : (
                  contacts.map((c, idx) => (
                    <tr key={idx}>
                      <td className="!px-2 !py-2">
                        <input
                          type="text"
                          placeholder="Contact Name"
                          value={c.contact_name}
                          onChange={(e) => {
                            const copy = [...contacts];
                            copy[idx] = { ...copy[idx], contact_name: e.target.value };
                            setContacts(copy);
                          }}
                          className="cust-input cust-input--sm min-w-[125px]"
                        />
                      </td>
                      <td className="!px-2 !py-2">
                        <input
                          type="text"
                          placeholder="Role"
                          value={c.role_title}
                          onChange={(e) => {
                            const copy = [...contacts];
                            copy[idx] = { ...copy[idx], role_title: e.target.value };
                            setContacts(copy);
                          }}
                          className="cust-input cust-input--sm min-w-[95px]"
                        />
                      </td>
                      <td className="!px-2 !py-2">
                        <input
                          type="email"
                          placeholder="Email"
                          value={c.email}
                          onChange={(e) => {
                            const copy = [...contacts];
                            copy[idx] = { ...copy[idx], email: e.target.value };
                            setContacts(copy);
                          }}
                          className="cust-input cust-input--sm min-w-[140px]"
                        />
                      </td>
                      <td className="!px-2 !py-2">
                        <input
                          type="text"
                          placeholder="Phone"
                          value={c.phone}
                          onChange={(e) => {
                            const copy = [...contacts];
                            copy[idx] = { ...copy[idx], phone: e.target.value };
                            setContacts(copy);
                          }}
                          className="cust-input cust-input--sm min-w-[110px]"
                        />
                      </td>
                      <td className="cust-center !px-2 !py-2">
                        <label className="inline-flex items-center justify-center gap-1.5 text-xs font-medium text-slate-600 dark:text-slate-300 cursor-pointer !mb-0">
                          <input
                            type="radio"
                            checked={Number(c.is_primary) === 1}
                            onChange={() =>
                              setContacts(contacts.map((x, j) => ({ ...x, is_primary: j === idx ? 1 : 0 })))
                            }
                          />
                          <span>Prim</span>
                        </label>
                      </td>
                      <td className="cust-center !px-2 !py-2">
                        <button
                          type="button"
                          onClick={() => setContacts(contacts.filter((_, j) => j !== idx))}
                          className="cust-icon-btn cust-icon-btn--danger"
                          title="Remove contact"
                          aria-label="Remove contact"
                        >
                          <Trash2 />
                        </button>
                      </td>
                    </tr>
                  ))
                )}
              </tbody>
            </table>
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
      subtitle={
        vendor
          ? 'Update supplier contact info, payment terms, and billing address'
          : 'Register a new vendor or supplier account'
      }
      icon={<Building2 />}
      tone="teal"
      size="md"
      footer={
        <>
          <button type="button" onClick={onClose} className="cust-btn cust-btn--secondary">
            Cancel
          </button>
          <button type="button" disabled={busy} onClick={handleSave} className="cust-btn cust-btn--primary">
            <Check />
            <span>{busy ? 'Saving...' : 'Save Vendor'}</span>
          </button>
        </>
      }
    >
      <div>
        <p className="cust-modal-section-label">Vendor details</p>
        <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <div className="sm:col-span-2">
            <label className="cust-label">
              <Building2 className="w-3.5 h-3.5 text-indigo-500 dark:text-indigo-400 shrink-0" />
              <span>
                Vendor Name <span className="cust-req">*</span>
              </span>
            </label>
            <input
              type="text"
              value={name}
              onChange={(e) => setName(e.target.value)}
              placeholder="Enter vendor name"
              className="cust-input"
            />
          </div>

          <div>
            <label className="cust-label">
              <User className="w-3.5 h-3.5 text-indigo-500 dark:text-indigo-400 shrink-0" />
              <span>Contact Person</span>
            </label>
            <input
              type="text"
              value={contact}
              onChange={(e) => setContact(e.target.value)}
              placeholder="Primary contact name"
              className="cust-input"
            />
          </div>

          <div>
            <label className="cust-label">
              <CreditCard className="w-3.5 h-3.5 text-indigo-500 dark:text-indigo-400 shrink-0" />
              <span>Payment Terms</span>
            </label>
            <input
              type="text"
              value={terms}
              onChange={(e) => setTerms(e.target.value)}
              placeholder="e.g. Due on receipt"
              className="cust-input"
            />
          </div>
        </div>

        <div className="cust-modal-panel">
          <p className="cust-modal-section-label">Contact &amp; address</p>
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
              <label className="cust-label">
                <Mail className="w-3.5 h-3.5 text-indigo-500 dark:text-indigo-400 shrink-0" />
                <span>Email</span>
              </label>
              <input
                type="email"
                value={email}
                onChange={(e) => setEmail(e.target.value)}
                placeholder="vendor@example.com"
                className="cust-input"
              />
            </div>

            <div>
              <label className="cust-label">
                <Phone className="w-3.5 h-3.5 text-indigo-500 dark:text-indigo-400 shrink-0" />
                <span>Phone</span>
              </label>
              <input
                type="text"
                value={phone}
                onChange={(e) => setPhone(e.target.value)}
                placeholder="e.g. 555-123-4567"
                className="cust-input"
              />
            </div>

            <div className="sm:col-span-2">
              <label className="cust-label">
                <MapPin className="w-3.5 h-3.5 text-indigo-500 dark:text-indigo-400 shrink-0" />
                <span>Address</span>
              </label>
              <textarea
                rows={2}
                value={address}
                onChange={(e) => setAddress(e.target.value)}
                placeholder="Street, city, state, ZIP"
                className="cust-input"
              />
            </div>
          </div>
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
      subtitle="Add a catalog item with default pricing and starting warehouse stock"
      icon={<Package />}
      tone="amber"
      size="md"
      footer={
        <>
          <button type="button" onClick={onClose} className="cust-btn cust-btn--secondary">
            Cancel
          </button>
          <button type="button" disabled={busy} onClick={handleSave} className="cust-btn cust-btn--primary">
            <Plus />
            <span>{busy ? 'Adding...' : 'Add Product'}</span>
          </button>
        </>
      }
    >
      <div>
        <p className="cust-modal-section-label">Catalog &amp; pricing</p>
        <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <div className="sm:col-span-2">
            <label className="cust-label">
              <Package className="w-3.5 h-3.5 text-indigo-500 dark:text-indigo-400 shrink-0" />
              <span>
                Product Name <span className="cust-req">*</span>
              </span>
            </label>
            <input
              type="text"
              value={name}
              onChange={(e) => setName(e.target.value)}
              placeholder="Enter product or service name"
              className="cust-input"
            />
          </div>

          <div>
            <label className="cust-label">
              <Hash className="w-3.5 h-3.5 text-indigo-500 dark:text-indigo-400 shrink-0" />
              <span>SKU</span>
            </label>
            <input
              type="text"
              value={sku}
              onChange={(e) => setSku(e.target.value)}
              placeholder="Auto if blank"
              className="cust-input"
            />
          </div>

          <div>
            <label className="cust-label">
              <DollarSign className="w-3.5 h-3.5 text-indigo-500 dark:text-indigo-400 shrink-0" />
              <span>Default Price (USD)</span>
            </label>
            <div className="cust-input-group">
              <span className="cust-input-group__text" aria-hidden="true">
                $
              </span>
              <input
                type="number"
                step="0.01"
                min="0"
                value={price}
                onChange={(e) => setPrice(e.target.value)}
                className="cust-input"
              />
            </div>
          </div>
        </div>

        <div className="cust-modal-panel">
          <p className="cust-modal-section-label">Inventory &amp; description</p>
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
              <label className="cust-label">
                <Layers className="w-3.5 h-3.5 text-indigo-500 dark:text-indigo-400 shrink-0" />
                <span>Initial Stock Qty</span>
              </label>
              <input
                type="number"
                min="0"
                value={stock}
                onChange={(e) => setStock(e.target.value)}
                className="cust-input"
              />
            </div>

            <div>
              <label className="cust-label">
                <MapPin className="w-3.5 h-3.5 text-indigo-500 dark:text-indigo-400 shrink-0" />
                <span>Location</span>
              </label>
              <input
                type="text"
                value={loc}
                onChange={(e) => setLoc(e.target.value)}
                className="cust-input"
              />
            </div>

            <div className="sm:col-span-2">
              <label className="cust-label">
                <FileText className="w-3.5 h-3.5 text-indigo-500 dark:text-indigo-400 shrink-0" />
                <span>Description</span>
              </label>
              <textarea
                rows={2}
                value={desc}
                onChange={(e) => setDesc(e.target.value)}
                placeholder="Product details or specifications..."
                className="cust-input"
              />
            </div>
          </div>
        </div>
      </div>
    </Modal>
  );
};

// ---------------- Product Picker Modal ----------------
export const ErpProductPickerModal: React.FC<{
  open: boolean;
  canCreateProduct?: boolean;
  onClose: () => void;
  onSelect: (p: ErpProduct) => void;
  onOpenNewProduct: () => void;
}> = ({ open, canCreateProduct = true, onClose, onSelect, onOpenNewProduct }) => {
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
    <Modal
      open={open}
      onClose={onClose}
      title="Select Product or Service"
      subtitle="Search catalog items by name or SKU to add as a line item"
      icon={<ShoppingCart />}
      tone="pink"
      size="lg"
      footer={
        <button type="button" onClick={onClose} className="cust-btn cust-btn--secondary">
          Close
        </button>
      }
    >
      <div className="space-y-4">
        <div className="cust-modal-panel !mt-0 !p-3.5">
          <div className="flex flex-wrap items-center justify-between gap-3">
            <div className="cust-search">
              <Search />
              <input
                type="text"
                value={q}
                onChange={(e) => setQ(e.target.value)}
                placeholder="Search products or SKU..."
                className="cust-input"
                autoFocus
              />
            </div>
            {canCreateProduct && (
              <button
                type="button"
                onClick={onOpenNewProduct}
                className="cust-btn cust-btn--primary cust-btn--sm"
              >
                <Plus />
                <span>New Product</span>
              </button>
            )}
          </div>
        </div>

        <div className="cust-table-scroll max-h-96 overflow-y-auto erp-scroll-thin">
          <table className="cust-table">
            <thead className="sticky top-0 z-10">
              <tr className="cust-col-row">
                <th>SKU</th>
                <th>Product</th>
                <th className="cust-right">Price</th>
                <th className="cust-right">Stock</th>
                <th className="cust-right"></th>
              </tr>
            </thead>
            <tbody>
              {loading ? (
                <tr>
                  <td colSpan={5} className="cust-empty-cell">
                    <div className="cust-empty-box">Searching...</div>
                  </td>
                </tr>
              ) : !rows.length ? (
                <tr>
                  <td colSpan={5} className="cust-empty-cell">
                    <div className="cust-empty-box">No products found.</div>
                  </td>
                </tr>
              ) : (
                rows.map((p) => (
                  <tr key={p.id}>
                    <td>
                      {p.sku ? (
                        <span className="cust-no-chip cust-mono">{p.sku}</span>
                      ) : (
                        <span className="cust-empty-dash">—</span>
                      )}
                    </td>
                    <td>
                      <div className="cust-pharm-name">{p.name}</div>
                      {p.description && p.description !== p.name && (
                        <span className="cust-sub">{p.description}</span>
                      )}
                    </td>
                    <td className="cust-right cust-num">{fmtMoney(p.final_price)}</td>
                    <td className="cust-right cust-num">{p.stock_qty}</td>
                    <td className="cust-right">
                      <button
                        type="button"
                        onClick={() => {
                          onSelect(p);
                          onClose();
                        }}
                        className="cust-btn cust-btn--teal cust-btn--sm"
                      >
                        <Plus />
                        <span>Add</span>
                      </button>
                    </td>
                  </tr>
                ))
              )}
            </tbody>
          </table>
        </div>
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
      title="Convert Verified Sales Orders to Invoices"
      subtitle="Only Admin-verified sales orders can be batch-converted into invoices"
      icon={<FileText />}
      tone="amber"
      size="xl"
      footer={
        <>
          <button type="button" onClick={onClose} className="cust-btn cust-btn--secondary">
            Cancel
          </button>
          <button type="button" disabled={submitting} onClick={handleConvert} className="cust-btn cust-btn--primary">
            <Check />
            <span>{submitting ? 'Converting...' : `Convert Selected (${selectedIds.length})`}</span>
          </button>
        </>
      }
    >
      <div className="space-y-4">
        <div className="cust-modal-panel !mt-0">
          <p className="cust-modal-section-label">Filter verified sales orders</p>
          <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 items-end">
            <div>
              <label className="cust-label">
                <Calendar className="w-3.5 h-3.5 text-indigo-500 dark:text-indigo-400 shrink-0" />
                <span>After</span>
              </label>
              <input
                type="date"
                value={after}
                onChange={(e) => setAfter(e.target.value)}
                className="cust-input"
              />
            </div>

            <div>
              <label className="cust-label">
                <Calendar className="w-3.5 h-3.5 text-indigo-500 dark:text-indigo-400 shrink-0" />
                <span>Before</span>
              </label>
              <input
                type="date"
                value={before}
                onChange={(e) => setBefore(e.target.value)}
                className="cust-input"
              />
            </div>

            <div>
              <label className="cust-label">
                <Users className="w-3.5 h-3.5 text-indigo-500 dark:text-indigo-400 shrink-0" />
                <span>Customer</span>
              </label>
              <select
                value={customerId}
                onChange={(e) => setCustomerId(e.target.value)}
                className="cust-select !w-full"
              >
                <option value="">All Customers</option>
                {customers.map((c) => (
                  <option key={c.customer_id} value={c.customer_id}>
                    {c.display_label || c.customer_name}
                  </option>
                ))}
              </select>
            </div>

            <div>
              <button
                type="button"
                onClick={loadList}
                className="cust-btn cust-btn--primary w-full"
              >
                <Zap />
                <span>Apply Filters</span>
              </button>
            </div>
          </div>
        </div>

        <div className="cust-table-scroll max-h-72 overflow-y-auto erp-scroll-thin">
          <table className="cust-table">
            <thead className="sticky top-0 z-10">
              <tr className="cust-col-row">
                <th className="cust-center w-20">Convert</th>
                <th>Date</th>
                <th>Customer</th>
                <th>Code</th>
                <th>Verified By</th>
                <th className="cust-right">Total</th>
              </tr>
            </thead>
            <tbody>
              {loading ? (
                <tr>
                  <td colSpan={6} className="cust-empty-cell">
                    <div className="cust-empty-box">Loading verified Sales Orders...</div>
                  </td>
                </tr>
              ) : !rows.length ? (
                <tr>
                  <td colSpan={6} className="cust-empty-cell">
                    <div className="cust-empty-box">No verified Sales Orders match filters.</div>
                  </td>
                </tr>
              ) : (
                rows.map((r) => {
                  const checked = selectedIds.includes(Number(r.so_header_id));
                  return (
                    <tr
                      key={r.so_header_id}
                      onClick={() => toggleId(Number(r.so_header_id))}
                      className={`cursor-pointer ${checked ? 'cust-row--green' : ''}`}
                    >
                      <td className="cust-center">
                        <input
                          type="checkbox"
                          checked={checked}
                          onChange={() => { }}
                          className="w-4 h-4 rounded"
                        />
                      </td>
                      <td className="cust-plain">{r.order_date}</td>
                      <td>
                        <span className="cust-pharm-name">{r.customer_name}</span>
                      </td>
                      <td>
                        <span className="cust-no-chip cust-mono">{r.so_code}</span>
                      </td>
                      <td className="cust-plain">{r.verified_by_name || 'Verified'}</td>
                      <td className="cust-right cust-num">{fmtMoney(r.total_amount)}</td>
                    </tr>
                  );
                })
              )}
            </tbody>
          </table>
        </div>

        <div className="cust-modal-panel !mt-0 !p-3.5 flex flex-wrap items-center justify-between gap-3">
          <div className="flex flex-wrap items-center gap-2">
            <button
              type="button"
              onClick={() => setSelectedIds(rows.map((r) => Number(r.so_header_id)))}
              className="cust-btn cust-btn--secondary cust-btn--sm"
            >
              <CheckSquare />
              <span>Select All</span>
            </button>
            <button
              type="button"
              onClick={() => setSelectedIds([])}
              className="cust-btn cust-btn--secondary cust-btn--sm"
            >
              <Square />
              <span>Deselect All</span>
            </button>
            <span className="cust-count-pill cust-count-pill--teal">
              {selectedIds.length} selected
            </span>
          </div>
          <div className="flex flex-wrap items-center gap-2.5">
            <label className="cust-label !mb-0">
              <Calendar className="w-3.5 h-3.5 text-indigo-500 dark:text-indigo-400 shrink-0" />
              <span>Conversion Date:</span>
            </label>
            <input
              type="date"
              value={convDate}
              onChange={(e) => setConvDate(e.target.value)}
              className="cust-input !w-auto"
            />
          </div>
        </div>
      </div>
    </Modal>
  );
};

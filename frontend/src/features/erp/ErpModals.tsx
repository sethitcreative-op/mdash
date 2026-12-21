import React, { useEffect, useState } from 'react';
import {
  Building2,
  Calendar,
  Check,
  CheckCircle2,
  CheckSquare,
  CreditCard,
  ExternalLink,
  FileText,
  KeyRound,
  Mail,
  MapPin,
  Phone,
  Plus,
  RefreshCw,
  Search,
  ShoppingCart,
  Square,
  Trash2,
  Truck,
  User,
  Users,
  X,
  Zap,
} from 'lucide-react';
import { Modal } from '../../components/Modal';
import { GoogleAddressInput } from '../../components/GoogleAddressInput';
import { erpService } from '../../services';
import { fmtMoney, todayYmd } from '../../lib/format';
import type { MapsProvider, ParsedGoogleAddress } from '../../lib/googleMaps';
import { useAuth } from '../../context/AuthContext';
import { useToast } from '../../context/ToastContext';
import type { CustomerRow, ErpProduct, ErpVendor, SoCreditPlan } from '../../types';
import { mergeProductCategories } from '../products/productCategories';
import { ErpCreditPlanSelector, computeCreditPlanPreview, round2 } from './ErpCreditPlanSelector';

// ---------------- Customer / Contact Modal ----------------
interface CustContact {
  contact_name: string;
  role_title: string;
  email: string;
  phone: string;
  is_primary: number;
}

const EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

function parseLegacyAddress(raw?: string | null): {
  street: string;
  city: string;
  state: string;
  zip: string;
  country: string;
} {
  const clean = String(raw || '').trim();
  if (!clean) {
    return { street: '', city: '', state: '', zip: '', country: 'United States' };
  }
  const parts = clean.split(',').map((p) => p.trim()).filter(Boolean);
  if (parts.length >= 3) {
    const tail = parts[parts.length - 1];
    const m = tail.match(/^([A-Za-z]{2})\s+(\d{5}(?:-\d{4})?)$/);
    if (m) {
      return {
        street: parts.slice(0, parts.length - 2).join(', '),
        city: parts[parts.length - 2],
        state: m[1].toUpperCase(),
        zip: m[2],
        country: 'United States',
      };
    }
    if (/^[A-Za-z]{2}$/.test(tail)) {
      return {
        street: parts.slice(0, parts.length - 2).join(', '),
        city: parts[parts.length - 2],
        state: tail.toUpperCase(),
        zip: '',
        country: 'United States',
      };
    }
  }
  return { street: clean, city: '', state: '', zip: '', country: 'United States' };
}

export const ErpCustomerModal: React.FC<{
  open: boolean;
  customerId: number;
  onClose: () => void;
  onSaved: (saved: CustomerRow) => void;
}> = ({ open, customerId, onClose, onSaved }) => {
  const { user } = useAuth();
  const { notify } = useToast();
  const isAdmin = user?.role === 'ADMIN';
  const envGeoKey = String((import.meta as any).env?.VITE_GEOAPIFY_API_KEY || '').trim();
  const envGoogleKey = String((import.meta as any).env?.VITE_GOOGLE_MAPS_API_KEY || '').trim();
  const defaultEnvProvider: MapsProvider = envGeoKey || !envGoogleKey ? 'geoapify' : 'google';
  const defaultEnvKey = defaultEnvProvider === 'google' ? envGoogleKey : envGeoKey;

  const [busy, setBusy] = useState(false);
  const [customerStage, setCustomerStage] = useState<'CUSTOMER' | 'LEAD'>('CUSTOMER');
  const [salesRep, setSalesRep] = useState('');
  const [name, setName] = useState('');
  const [email, setEmail] = useState('');
  const [phone, setPhone] = useState('');
  const [terms, setTerms] = useState('NET 30');
  const [billStreet, setBillStreet] = useState('');
  const [billLine2, setBillLine2] = useState('');
  const [billCity, setBillCity] = useState('');
  const [billState, setBillState] = useState('');
  const [billZip, setBillZip] = useState('');
  const [billCountry, setBillCountry] = useState('United States');
  const [billMapFilled, setBillMapFilled] = useState(false);
  const [sameDeliv, setSameDeliv] = useState(true);
  const [shipStreet, setShipStreet] = useState('');
  const [shipLine2, setShipLine2] = useState('');
  const [shipCity, setShipCity] = useState('');
  const [shipState, setShipState] = useState('');
  const [shipZip, setShipZip] = useState('');
  const [shipCountry, setShipCountry] = useState('United States');
  const [shipMapFilled, setShipMapFilled] = useState(false);
  const [contacts, setContacts] = useState<CustContact[]>([
    { contact_name: '', role_title: '', email: '', phone: '', is_primary: 1 },
  ]);

  const [mapsProvider, setMapsProvider] = useState<MapsProvider>(defaultEnvProvider);
  const [mapsKey, setMapsKey] = useState(defaultEnvKey || (envGeoKey ? '__SERVER_PROXY__' : ''));
  const [geoKeyCache, setGeoKeyCache] = useState('');
  const [geoConfigured, setGeoConfigured] = useState(Boolean(envGeoKey));
  const [googleKeyCache, setGoogleKeyCache] = useState(envGoogleKey);
  const [mapsConfigLoaded, setMapsConfigLoaded] = useState(Boolean(defaultEnvKey));
  const [mapsKeyEditorOpen, setMapsKeyEditorOpen] = useState(false);
  const [mapsProviderDraft, setMapsProviderDraft] = useState<MapsProvider>(defaultEnvProvider);
  const [mapsKeyDraft, setMapsKeyDraft] = useState('');
  const [savingMapsKey, setSavingMapsKey] = useState(false);

  useEffect(() => {
    if (!open) return;
    erpService.getMapsConfig()
      .then((res) => {
        const d = res?.data;
        const hasGeo = Boolean(d?.geoapify_configured || envGeoKey);
        const srvGoogle = String(d?.google_maps_api_key || '').trim() || envGoogleKey;
        const prov: MapsProvider =
          d?.provider === 'google' || d?.provider === 'geoapify'
            ? d.provider
            : hasGeo || !srvGoogle
              ? 'geoapify'
              : 'google';
        const active = prov === 'google' ? srvGoogle : (hasGeo ? '__SERVER_PROXY__' : '');
        setGeoConfigured(hasGeo);
        setGeoKeyCache('');
        setGoogleKeyCache(srvGoogle);
        setMapsProvider(prov);
        setMapsProviderDraft(prov);
        setMapsKey(active);
        setMapsKeyDraft(prov === 'google' ? srvGoogle : '');
      })
      .catch(() => {
        setGeoConfigured(Boolean(envGeoKey));
        setMapsProvider(defaultEnvProvider);
        setMapsProviderDraft(defaultEnvProvider);
        setMapsKey(defaultEnvProvider === 'geoapify' && envGeoKey ? '__SERVER_PROXY__' : defaultEnvKey);
        setMapsKeyDraft('');
      })
      .finally(() => {
        setMapsConfigLoaded(true);
      });
  }, [open, envGeoKey, envGoogleKey, defaultEnvProvider, defaultEnvKey]);

  useEffect(() => {
    if (!open) return;
    setBillMapFilled(false);
    setShipMapFilled(false);
    setMapsKeyEditorOpen(false);
    if (customerId > 0) {
      erpService.getCustomerDetail(customerId)
        .then((res) => {
          const d = res?.data;
          if (!d) return;
          setCustomerStage(String(d.customer_stage || '').toUpperCase() === 'LEAD' ? 'LEAD' : 'CUSTOMER');
          setSalesRep(d.sales_rep || '');
          setName(d.customer_name || '');
          setEmail(d.customer_email || '');
          setPhone(d.customer_phone || '');
          setTerms(d.payment_terms_label || 'NET 30');

          if (d.billing_street || d.billing_city || d.billing_state) {
            setBillStreet(d.billing_street || d.billing_address || '');
            setBillLine2(d.billing_line2 || '');
            setBillCity(d.billing_city || '');
            setBillState(d.billing_state || '');
            setBillZip(d.billing_zip || '');
            setBillCountry(d.billing_country || 'United States');
          } else {
            const parsedBill = parseLegacyAddress(d.billing_address);
            setBillStreet(parsedBill.street);
            setBillLine2('');
            setBillCity(parsedBill.city);
            setBillState(parsedBill.state);
            setBillZip(parsedBill.zip);
            setBillCountry(parsedBill.country);
          }

          const same =
            d.same_delivery_address === undefined || d.same_delivery_address === null
              ? !d.shipping_address || d.shipping_address === d.billing_address
              : Number(d.same_delivery_address) === 1;
          setSameDeliv(same);

          if (d.shipping_street || d.shipping_city || d.shipping_state) {
            setShipStreet(d.shipping_street || d.shipping_address || '');
            setShipLine2(d.shipping_line2 || '');
            setShipCity(d.shipping_city || '');
            setShipState(d.shipping_state || '');
            setShipZip(d.shipping_zip || '');
            setShipCountry(d.shipping_country || d.billing_country || 'United States');
          } else {
            const parsedShip = parseLegacyAddress(d.shipping_address);
            setShipStreet(parsedShip.street);
            setShipLine2('');
            setShipCity(parsedShip.city);
            setShipState(parsedShip.state);
            setShipZip(parsedShip.zip);
            setShipCountry(parsedShip.country);
          }

          if (Array.isArray(d.contacts) && d.contacts.length) {
            setContacts(d.contacts);
          } else {
            setContacts([
              {
                contact_name: d.customer_contact || '',
                role_title: '',
                email: '',
                phone: d.direct_number || '',
                is_primary: 1,
              },
            ]);
          }
        })
        .catch((err) => notify(err?.message || 'Unable to load customer.', 'error'));
    } else {
      setCustomerStage('CUSTOMER');
      setSalesRep('');
      setName('');
      setEmail('');
      setPhone('');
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
      setShipCountry('United States');
      setContacts([{ contact_name: '', role_title: '', email: '', phone: '', is_primary: 1 }]);
    }
  }, [open, customerId, notify]);

  const handleBillPlaceSelected = (parsed: ParsedGoogleAddress) => {
    setBillStreet(parsed.street);
    setBillLine2(parsed.line2);
    setBillCity(parsed.city);
    setBillState(parsed.state);
    setBillZip(parsed.postalCode);
    setBillCountry(parsed.country || 'United States');
    setBillMapFilled(true);
  };

  const handleShipPlaceSelected = (parsed: ParsedGoogleAddress) => {
    setShipStreet(parsed.street);
    setShipLine2(parsed.line2);
    setShipCity(parsed.city);
    setShipState(parsed.state);
    setShipZip(parsed.postalCode);
    setShipCountry(parsed.country || 'United States');
    setShipMapFilled(true);
  };

  const handleSaveMapsKey = async () => {
    setSavingMapsKey(true);
    try {
      const res = await erpService.saveMapsConfig(mapsKeyDraft.trim(), mapsProviderDraft);
      if (res?.success && res.data) {
        const nextProv: MapsProvider = res.data.provider === 'google' ? 'google' : 'geoapify';
        const hasGeo = Boolean(res.data.geoapify_configured);
        const nextGoogle = String(res.data.google_maps_api_key || '').trim();
        const nextKey = nextProv === 'google' ? nextGoogle : (hasGeo ? '__SERVER_PROXY__' : '');
        setGeoConfigured(hasGeo);
        setGeoKeyCache('');
        setGoogleKeyCache(nextGoogle);
        setMapsProvider(nextProv);
        setMapsProviderDraft(nextProv);
        setMapsKey(nextKey);
        setMapsKeyDraft(nextProv === 'google' ? nextGoogle : '');
        setMapsKeyEditorOpen(false);
        const providerLabel = nextProv === 'google' ? 'Google Maps' : 'Geoapify';
        notify(nextKey ? `${providerLabel} API key saved.` : `${providerLabel} API key cleared.`, 'success');
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to save address lookup API key.', 'error');
    } finally {
      setSavingMapsKey(false);
    }
  };

  const handleRemoveContact = (idx: number) => {
    if (contacts.length <= 1) return;
    const removedWasPrimary = Number(contacts[idx]?.is_primary) === 1;
    const next = contacts.filter((_, j) => j !== idx);
    if (removedWasPrimary && next.length > 0 && !next.some((c) => Number(c.is_primary) === 1)) {
      next[0] = { ...next[0], is_primary: 1 };
    }
    setContacts(next);
  };

  const handleSave = async () => {
    if (!name.trim()) {
      notify('Company Name is required.', 'warning');
      return;
    }
    if (!email.trim()) {
      notify('Email is required.', 'warning');
      return;
    }
    if (!EMAIL_RE.test(email.trim())) {
      notify('Please enter a valid email address.', 'warning');
      return;
    }
    if (!billStreet.trim()) {
      notify('Billing address is required.', 'warning');
      return;
    }
    if (!billCity.trim()) {
      notify('Billing city is required.', 'warning');
      return;
    }
    if (!billState.trim()) {
      notify('Billing state is required.', 'warning');
      return;
    }
    if (!sameDeliv) {
      if (!shipStreet.trim()) {
        notify('Delivery street address is required.', 'warning');
        return;
      }
      if (!shipCity.trim()) {
        notify('Delivery city is required.', 'warning');
        return;
      }
      if (!shipState.trim()) {
        notify('Delivery state is required.', 'warning');
        return;
      }
    }

    for (const c of contacts) {
      const hasName = c.contact_name.trim() !== '';
      const hasOther =
        c.role_title.trim() !== '' || c.email.trim() !== '' || c.phone.trim() !== '';
      if (!hasName && hasOther) {
        notify('Contact Name is required for each contact row.', 'warning');
        return;
      }
      if (c.email.trim() && !EMAIL_RE.test(c.email.trim())) {
        notify(`Please enter a valid email for contact ${c.contact_name.trim() || 'entry'}.`, 'warning');
        return;
      }
    }

    const validContacts = contacts.filter((c) => c.contact_name.trim() !== '');
    if (validContacts.length === 0) {
      notify('At least one contact is required.', 'warning');
      return;
    }

    const billFullQuery = [billStreet, billLine2, billCity, billState, billZip, billCountry]
      .map((v) => v.trim())
      .filter(Boolean)
      .join(', ');
    const shipFullQuery = sameDeliv
      ? billFullQuery
      : [shipStreet, shipLine2, shipCity, shipState, shipZip, shipCountry]
          .map((v) => v.trim())
          .filter(Boolean)
          .join(', ');

    setBusy(true);
    try {
      const res = await erpService.saveCustomer({
        customer_id: customerId,
        customer_type: 'COMPANY',
        customer_stage: customerStage,
        sales_rep: salesRep.trim(),
        customer_name: name.trim(),
        email: email.trim(),
        phone: phone.trim(),
        payment_terms_label: terms,
        billing_address: billFullQuery,
        billing_street: billStreet.trim(),
        billing_line2: billLine2.trim(),
        billing_city: billCity.trim(),
        billing_state: billState.trim(),
        billing_zip: billZip.trim(),
        billing_country: billCountry.trim() || 'United States',
        same_delivery_address: sameDeliv ? 1 : 0,
        shipping_address: shipFullQuery,
        shipping_street: sameDeliv ? billStreet.trim() : shipStreet.trim(),
        shipping_line2: sameDeliv ? billLine2.trim() : shipLine2.trim(),
        shipping_city: sameDeliv ? billCity.trim() : shipCity.trim(),
        shipping_state: sameDeliv ? billState.trim() : shipState.trim(),
        shipping_zip: sameDeliv ? billZip.trim() : shipZip.trim(),
        shipping_country: sameDeliv
          ? (billCountry.trim() || 'United States')
          : (shipCountry.trim() || billCountry.trim() || 'United States'),
        contacts: validContacts,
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

  const billMapsPreviewUrl = billStreet.trim()
    ? `https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(
        [billStreet, billCity, billState, billZip, billCountry].map((s) => s.trim()).filter(Boolean).join(', ')
      )}`
    : '';

  return (
    <Modal
      open={open}
      onClose={onClose}
      title={customerId > 0 ? 'Edit Customer' : 'New Customer'}
      subtitle={
        customerId > 0
          ? 'Update pharmacy company overview, address, and contacts'
          : 'Add a new pharmacy customer with billing, delivery, and contacts'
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
              <div className="inline-flex items-center gap-2 px-3 py-1.5 rounded-xl text-xs font-semibold bg-indigo-50 text-indigo-700 border border-indigo-200 dark:bg-indigo-950/60 dark:text-indigo-200 dark:border-indigo-800/70">
                <Building2 className="w-3.5 h-3.5 shrink-0" />
                <span>Company (Pharmacy)</span>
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
                Company Name <span className="cust-req">*</span>
              </span>
            </label>
            <input
              type="text"
              placeholder="Pharmacy / Company Name *"
              value={name}
              onChange={(e) => setName(e.target.value)}
              className="cust-input"
            />
          </div>

          <div>
            <label className="cust-label">
              <Mail className="w-3.5 h-3.5 text-indigo-500 dark:text-indigo-400 shrink-0" />
              <span>
                Email <span className="cust-req">*</span>
              </span>
            </label>
            <input
              type="email"
              placeholder="Email *"
              value={email}
              onChange={(e) => setEmail(e.target.value)}
              className="cust-input"
            />
          </div>

          <div>
            <label className="cust-label">
              <Phone className="w-3.5 h-3.5 text-indigo-500 dark:text-indigo-400 shrink-0" />
              <span>
                Phone Number <span className="text-[11px] font-normal text-slate-400">(optional)</span>
              </span>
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
          <div className="flex flex-wrap items-center justify-between gap-2 mb-3">
            <p className="cust-modal-section-label !mb-0">Address</p>
            <div className="flex items-center gap-2 flex-wrap">
              {(mapsProvider === 'geoapify' ? geoConfigured : Boolean(mapsKey)) ? (
                <span className="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[11px] font-semibold bg-emerald-50 text-emerald-700 border border-emerald-200 dark:bg-emerald-950/50 dark:text-emerald-300 dark:border-emerald-800/60">
                  <CheckCircle2 className="w-3 h-3" />
                  <span>
                    {billMapFilled
                      ? `Auto-filled via ${mapsProvider === 'geoapify' ? 'Geoapify' : 'Google Maps'}`
                      : `${mapsProvider === 'geoapify' ? 'Geoapify' : 'Google Maps'} Linked`}
                  </span>
                </span>
              ) : mapsConfigLoaded ? (
                <span className="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[11px] font-medium bg-amber-50 text-amber-700 border border-amber-200 dark:bg-amber-950/50 dark:text-amber-300 dark:border-amber-800/60">
                  <span>Address lookup key not set</span>
                </span>
              ) : null}

              {isAdmin && mapsConfigLoaded && (
                <button
                  type="button"
                  onClick={() => {
                    setMapsProviderDraft(mapsProvider);
                    setMapsKeyDraft(mapsProvider === 'google' ? googleKeyCache : geoKeyCache);
                    setMapsKeyEditorOpen((prev) => !prev);
                  }}
                  className="cust-btn cust-btn--ghost cust-btn--sm"
                >
                  <KeyRound className="w-3 h-3" />
                  <span>{(mapsProvider === 'geoapify' ? geoConfigured : Boolean(mapsKey)) ? 'API Key' : 'Configure Key'}</span>
                </button>
              )}
            </div>
          </div>

          {mapsKeyEditorOpen && isAdmin && (
            <div className="cust-note mb-3 space-y-2.5">
              <div className="flex flex-wrap items-center justify-between gap-2">
                <label className="cust-label !mb-0">
                  <KeyRound className="w-3.5 h-3.5 text-indigo-500 dark:text-indigo-400 shrink-0" />
                  <span>Address Autocomplete Provider &amp; API Key</span>
                </label>
                <div className="cust-tabs">
                  {(['geoapify', 'google'] as const).map((prov) => (
                    <button
                      key={prov}
                      type="button"
                      onClick={() => {
                        setMapsProviderDraft(prov);
                        setMapsKeyDraft(prov === 'google' ? googleKeyCache : geoKeyCache);
                      }}
                      className={`cust-tab ${mapsProviderDraft === prov ? 'cust-tab--active' : ''}`}
                    >
                      {prov === 'geoapify' ? 'Geoapify' : 'Google Maps'}
                    </button>
                  ))}
                </div>
              </div>
              <div className="flex flex-wrap sm:flex-nowrap items-center gap-2">
                <input
                  type="password"
                  placeholder={
                    mapsProviderDraft === 'geoapify'
                      ? 'Paste your Geoapify API key...'
                      : 'Paste AIza... Google Maps API key...'
                  }
                  value={mapsKeyDraft}
                  onChange={(e) => {
                    const nextVal = e.target.value;
                    setMapsKeyDraft(nextVal);
                    if (nextVal.trim().startsWith('AIza')) {
                      setMapsProviderDraft('google');
                    }
                  }}
                  className="cust-input cust-input--sm flex-1 min-w-[200px]"
                />
                <button
                  type="button"
                  disabled={savingMapsKey}
                  onClick={handleSaveMapsKey}
                  className="cust-btn cust-btn--primary cust-btn--sm"
                >
                  {savingMapsKey ? 'Saving...' : 'Save Key'}
                </button>
              </div>
              <p className="m-0 text-[11px] text-slate-500 dark:text-slate-400">
                {mapsProviderDraft === 'geoapify'
                  ? 'Uses Geoapify Address Autocomplete API (/v1/geocode/autocomplete). Paste your Geoapify project API key.'
                  : 'Enable Maps JavaScript API and Places API (New) on your Google Cloud project.'}
              </p>
            </div>
          )}

          <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div className="sm:col-span-2">
              <div className="flex items-center justify-between gap-2">
                <label className="cust-label">
                  <MapPin className="w-3.5 h-3.5 text-indigo-500 dark:text-indigo-400 shrink-0" />
                  <span>
                    Billing Address <span className="cust-req">*</span>
                  </span>
                </label>
                {billMapsPreviewUrl && (
                  <a
                    href={billMapsPreviewUrl}
                    target="_blank"
                    rel="noreferrer"
                    className="inline-flex items-center gap-1 text-[11px] font-semibold text-indigo-600 dark:text-indigo-300 hover:underline mb-1"
                  >
                    <span>Open in Google Maps</span>
                    <ExternalLink className="w-3 h-3" />
                  </a>
                )}
              </div>
              <GoogleAddressInput
                value={billStreet}
                onChange={(val) => {
                  setBillStreet(val);
                  setBillMapFilled(false);
                }}
                onPlaceSelected={handleBillPlaceSelected}
                apiKey={mapsKey}
                provider={mapsProvider}
                placeholder={
                  mapsKey
                    ? `Search ${mapsProvider === 'geoapify' ? 'address' : 'Google Maps'} or enter street address *`
                    : 'Billing street address *'
                }
                ariaLabel="Billing Address"
              />
            </div>

            <div className="sm:col-span-2">
              <label className="cust-label">
                <span>
                  Line 2 <span className="text-[11px] font-normal text-slate-400">(optional)</span>
                </span>
              </label>
              <input
                type="text"
                placeholder="Suite, Unit, Floor, Building (optional)"
                value={billLine2}
                onChange={(e) => setBillLine2(e.target.value)}
                className="cust-input"
              />
            </div>

            <div className="sm:col-span-2 grid grid-cols-1 sm:grid-cols-3 gap-3">
              <div>
                <label className="cust-label">
                  <span>
                    City <span className="cust-req">*</span>
                  </span>
                </label>
                <input
                  type="text"
                  placeholder="City *"
                  value={billCity}
                  onChange={(e) => setBillCity(e.target.value)}
                  className="cust-input"
                />
              </div>
              <div>
                <label className="cust-label">
                  <span>
                    State <span className="cust-req">*</span>
                  </span>
                </label>
                <input
                  type="text"
                  placeholder="State *"
                  value={billState}
                  onChange={(e) => setBillState(e.target.value)}
                  className="cust-input"
                />
              </div>
              <div>
                <label className="cust-label">
                  <span>
                    Postal / Zip Code <span className="text-[11px] font-normal text-slate-400">(optional)</span>
                  </span>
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

            <div>
              <label className="cust-label">
                <span>Country</span>
              </label>
              <input
                type="text"
                placeholder="United States"
                value={billCountry}
                onChange={(e) => setBillCountry(e.target.value)}
                className="cust-input"
              />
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
                  <div className="flex items-center justify-between gap-2">
                    <label className="cust-label">
                      <Truck className="w-3.5 h-3.5 text-indigo-500 dark:text-indigo-400 shrink-0" />
                      <span>
                        Delivery Street Address <span className="cust-req">*</span>
                      </span>
                    </label>
                    {shipMapFilled && (
                      <span className="text-[11px] font-semibold text-emerald-600 dark:text-emerald-400 mb-1">
                        Auto-filled via {mapsProvider === 'geoapify' ? 'Geoapify' : 'Google Maps'}
                      </span>
                    )}
                  </div>
                  <GoogleAddressInput
                    value={shipStreet}
                    onChange={(val) => {
                      setShipStreet(val);
                      setShipMapFilled(false);
                    }}
                    onPlaceSelected={handleShipPlaceSelected}
                    apiKey={mapsKey}
                    provider={mapsProvider}
                    placeholder={
                      mapsKey
                        ? `Search ${mapsProvider === 'geoapify' ? 'address' : 'Google Maps'} or enter delivery street *`
                        : 'Delivery street address *'
                    }
                    ariaLabel="Delivery Street Address"
                  />
                </div>
                <div className="sm:col-span-2">
                  <label className="cust-label">
                    <span>
                      Delivery Line 2 <span className="text-[11px] font-normal text-slate-400">(optional)</span>
                    </span>
                  </label>
                  <input
                    type="text"
                    placeholder="Delivery Line 2 (optional)"
                    value={shipLine2}
                    onChange={(e) => setShipLine2(e.target.value)}
                    className="cust-input"
                  />
                </div>
                <div className="sm:col-span-2 grid grid-cols-1 sm:grid-cols-3 gap-3">
                  <div>
                    <label className="cust-label">
                      <span>
                        City <span className="cust-req">*</span>
                      </span>
                    </label>
                    <input
                      type="text"
                      placeholder="City *"
                      value={shipCity}
                      onChange={(e) => setShipCity(e.target.value)}
                      className="cust-input"
                    />
                  </div>
                  <div>
                    <label className="cust-label">
                      <span>
                        State <span className="cust-req">*</span>
                      </span>
                    </label>
                    <input
                      type="text"
                      placeholder="State *"
                      value={shipState}
                      onChange={(e) => setShipState(e.target.value)}
                      className="cust-input"
                    />
                  </div>
                  <div>
                    <label className="cust-label">
                      <span>
                        Postal / Zip Code <span className="text-[11px] font-normal text-slate-400">(optional)</span>
                      </span>
                    </label>
                    <input
                      type="text"
                      placeholder="Postal / Zip Code"
                      value={shipZip}
                      onChange={(e) => setShipZip(e.target.value)}
                      className="cust-input"
                    />
                  </div>
                </div>
                <div>
                  <label className="cust-label">
                    <span>Delivery Country</span>
                  </label>
                  <input
                    type="text"
                    placeholder="United States"
                    value={shipCountry}
                    onChange={(e) => setShipCountry(e.target.value)}
                    className="cust-input"
                  />
                </div>
              </div>
            </div>
          )}
        </div>

        <div className="cust-modal-panel">
          <div className="flex flex-wrap items-center justify-between gap-2 mb-3">
            <div>
              <p className="cust-modal-section-label !mb-0">
                Contacts <span className="cust-req">*</span>
              </p>
              <p className="m-0 mt-0.5 text-[11px] text-slate-500 dark:text-slate-400">
                At least one contact person is required. Add more contacts if needed.
              </p>
            </div>
            <button
              type="button"
              onClick={() =>
                setContacts([
                  ...contacts,
                  { contact_name: '', role_title: '', email: '', phone: '', is_primary: 0 },
                ])
              }
              className="cust-btn cust-btn--ghost cust-btn--sm"
            >
              <Plus />
              <span>Add Another Contact</span>
            </button>
          </div>

          <div className="cust-table-scroll">
            <table className="cust-table">
              <thead>
                <tr className="cust-col-row">
                  <th>
                    Contact Name <span className="cust-req">*</span>
                  </th>
                  <th>Role</th>
                  <th>Email</th>
                  <th>Phone</th>
                  <th className="cust-center">Primary</th>
                  <th className="cust-center"></th>
                </tr>
              </thead>
              <tbody>
                {contacts.map((c, idx) => (
                  <tr key={idx}>
                    <td className="!px-2 !py-2">
                      <input
                        type="text"
                        placeholder="Contact Name *"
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
                          name="erp_cust_primary_contact"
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
                        disabled={contacts.length <= 1}
                        onClick={() => handleRemoveContact(idx)}
                        className="cust-icon-btn cust-icon-btn--danger disabled:opacity-35 disabled:cursor-not-allowed"
                        title={contacts.length <= 1 ? 'At least one contact is required' : 'Remove contact'}
                        aria-label="Remove contact"
                      >
                        <Trash2 />
                      </button>
                    </td>
                  </tr>
                ))}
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

// ---------------- Product Picker Modal ----------------
export const ErpProductPickerModal: React.FC<{
  open: boolean;
  canCreateProduct?: boolean;
  onClose: () => void;
  onSelect: (p: ErpProduct) => void;
  onSelectMultiple?: (products: ErpProduct[]) => void;
  onOpenNewProduct: () => void;
}> = ({ open, canCreateProduct = true, onClose, onSelect, onSelectMultiple, onOpenNewProduct }) => {
  const [q, setQ] = useState('');
  const [category, setCategory] = useState('All');
  const [categories, setCategories] = useState<string[]>([]);
  const [rows, setRows] = useState<ErpProduct[]>([]);
  const [loading, setLoading] = useState(false);
  const [reloadTick, setReloadTick] = useState(0);
  const [selectedMap, setSelectedMap] = useState<Record<number, ErpProduct>>({});
  const [viewMode, setViewMode] = useState<'all' | 'selected'>('all');

  useEffect(() => {
    if (!open) return;
    setSelectedMap({});
    setViewMode('all');
    setQ('');
    setCategory('All');
    erpService.listProductCategories()
      .then((res) => setCategories(mergeProductCategories(res?.data || [])))
      .catch(() => setCategories(mergeProductCategories([])));
  }, [open]);

  useEffect(() => {
    if (!open) return;
    setLoading(true);
    const t = window.setTimeout(() => {
      erpService.listProducts(q, category)
        .then((res) => {
          const list = res?.data || [];
          setRows(list);
          if (category === 'All' && !q.trim() && list.length > 0) {
            const foundCats = list
              .map((p) => String(p.collection || '').trim())
              .filter(Boolean);
            if (foundCats.length) {
              setCategories((prev) => mergeProductCategories([...prev, ...foundCats]));
            }
          }
        })
        .catch(() => setRows([]))
        .finally(() => setLoading(false));
    }, 150);
    return () => window.clearTimeout(t);
  }, [open, q, category, reloadTick]);

  const selectedList = Object.values(selectedMap);
  const selectedCount = selectedList.length;
  const selectedTotalValue = selectedList.reduce((acc, p) => acc + (Number(p.final_price) || 0), 0);
  const activeViewMode: 'all' | 'selected' = selectedCount === 0 ? 'all' : viewMode;
  const displayedRows = activeViewMode === 'selected'
    ? selectedList.filter((p) => {
        if (category !== 'All' && String(p.collection || 'GENERAL').toUpperCase() !== category.toUpperCase()) {
          return false;
        }
        const term = q.trim().toLowerCase();
        if (!term) return true;
        return `${p.name || ''} ${p.sku || ''} ${p.description || ''} ${p.collection || ''}`.toLowerCase().includes(term);
      })
    : rows;
  const visibleSelectedCount = displayedRows.filter((p) => Boolean(selectedMap[p.id])).length;
  const allVisibleSelected = displayedRows.length > 0 && visibleSelectedCount === displayedRows.length;
  const someVisibleSelected = visibleSelectedCount > 0 && !allVisibleSelected;
  const hasActiveFilter = q.trim().length > 0 || category !== 'All';
  const INLINE_CHIP_LIMIT = 4;
  const previewChips = selectedCount <= INLINE_CHIP_LIMIT ? selectedList : selectedList.slice(0, 3);
  const hiddenChipCount = selectedCount - previewChips.length;

  const toggleProduct = (p: ErpProduct) => {
    setSelectedMap((prev) => {
      const next = { ...prev };
      if (next[p.id]) delete next[p.id];
      else next[p.id] = p;
      return next;
    });
  };

  const toggleSelectAllVisible = () => {
    setSelectedMap((prev) => {
      const next = { ...prev };
      if (allVisibleSelected) {
        displayedRows.forEach((p) => {
          delete next[p.id];
        });
      } else {
        displayedRows.forEach((p) => {
          next[p.id] = p;
        });
      }
      return next;
    });
  };

  const handleConfirmBulk = () => {
    if (!selectedList.length) return;
    if (onSelectMultiple) {
      onSelectMultiple(selectedList);
    } else {
      selectedList.forEach((p) => onSelect(p));
    }
    setSelectedMap({});
    onClose();
  };

  return (
    <Modal
      open={open}
      onClose={onClose}
      title="Select Products or Services"
      subtitle="Search or filter by category — check multiple items for bulk add, or click Add for a single item"
      icon={<ShoppingCart />}
      tone="pink"
      size="2xl"
      footer={
        <div className="flex flex-wrap items-center justify-between gap-3 w-full">
          <div className="flex flex-wrap items-center gap-3">
            <span className={`cust-count-pill ${selectedCount > 0 ? 'cust-count-pill--teal' : ''}`}>
              {selectedCount} selected
            </span>
            {selectedCount > 0 && (
              <>
                <span className="text-xs font-semibold text-slate-600 dark:text-slate-300">
                  Est. subtotal:{' '}
                  <span className="text-slate-900 dark:text-slate-100 tabular-nums">
                    {fmtMoney(selectedTotalValue)}
                  </span>
                </span>
                <button
                  type="button"
                  onClick={() => setSelectedMap({})}
                  className="cust-btn cust-btn--ghost cust-btn--sm"
                >
                  Clear all
                </button>
              </>
            )}
          </div>
          <div className="flex items-center gap-2.5">
            <button type="button" onClick={onClose} className="cust-btn cust-btn--secondary">
              Close
            </button>
            <button
              type="button"
              disabled={selectedCount === 0}
              onClick={handleConfirmBulk}
              className="cust-btn cust-btn--primary"
            >
              <CheckSquare />
              <span>{selectedCount > 0 ? `Add Selected (${selectedCount})` : 'Add Selected'}</span>
            </button>
          </div>
        </div>
      }
    >
      <div className="space-y-3.5">
        {/* Clean single-row toolbar on desktop */}
        <div className="rounded-2xl border border-slate-200/80 dark:border-slate-700/70 bg-slate-50/80 dark:bg-slate-800/40 p-3.5 space-y-3">
          <div className="flex flex-col lg:flex-row lg:items-center gap-2.5">
            <div className="flex flex-col sm:flex-row items-stretch sm:items-center gap-2.5 flex-1 min-w-0">
              <div className="cust-search flex-1 !min-w-0 !max-w-none">
                <Search />
                <input
                  type="text"
                  value={q}
                  onChange={(e) => setQ(e.target.value)}
                  placeholder="Search by product name, description, or SKU..."
                  className="cust-input"
                  autoFocus
                />
              </div>
              <select
                value={category}
                onChange={(e) => setCategory(e.target.value)}
                className="cust-select sm:w-52 shrink-0"
                aria-label="Filter products by category"
              >
                <option value="All">All Categories</option>
                {categories.map((cat) => (
                  <option key={cat} value={cat}>
                    {cat}
                  </option>
                ))}
              </select>
              {hasActiveFilter && (
                <button
                  type="button"
                  onClick={() => {
                    setQ('');
                    setCategory('All');
                  }}
                  className="cust-btn cust-btn--ghost cust-btn--sm shrink-0"
                >
                  Clear filters
                </button>
              )}
            </div>

            <div className="flex flex-wrap items-center gap-2 shrink-0 lg:pl-2 lg:border-l lg:border-slate-200 dark:lg:border-slate-700">
              <span className="text-xs font-semibold text-slate-500 dark:text-slate-400 tabular-nums px-1">
                {loading && activeViewMode === 'all'
                  ? 'Loading...'
                  : `${displayedRows.length} ${displayedRows.length === 1 ? 'item' : 'items'}`}
              </span>
              {displayedRows.length > 0 && (
                <button
                  type="button"
                  onClick={toggleSelectAllVisible}
                  className="cust-btn cust-btn--secondary cust-btn--sm"
                >
                  {allVisibleSelected ? <Square /> : <CheckSquare />}
                  <span>{allVisibleSelected ? 'Unselect All' : 'Select All'}</span>
                </button>
              )}
              <button
                type="button"
                onClick={() => setReloadTick((n) => n + 1)}
                disabled={loading}
                className="cust-btn cust-btn--secondary cust-btn--sm"
                title="Refresh product list"
              >
                <RefreshCw className={loading ? 'animate-spin' : ''} />
                <span>Refresh</span>
              </button>
              {canCreateProduct && (
                <button
                  type="button"
                  onClick={onOpenNewProduct}
                  className="cust-btn cust-btn--primary cust-btn--sm"
                  title="Open Products catalog to create a new product"
                >
                  <Plus />
                  <span>New Product</span>
                </button>
              )}
            </div>
          </div>

          {/* Compact single-line selection summary bar (no chip overflow or mid-row clipping) */}
          {selectedCount > 0 && (
            <div className="pt-2.5 border-t border-slate-200/80 dark:border-slate-700/70 flex flex-wrap items-center justify-between gap-2.5">
              <div className="flex items-center gap-2 min-w-0 flex-1 overflow-hidden">
                <div className="inline-flex items-center rounded-full p-0.5 bg-slate-200/75 dark:bg-slate-700/70 shrink-0">
                  <button
                    type="button"
                    onClick={() => setViewMode('all')}
                    className={`px-2.5 py-1 rounded-full text-xs font-semibold transition-all whitespace-nowrap ${
                      activeViewMode === 'all'
                        ? 'bg-white dark:bg-slate-900 text-slate-900 dark:text-slate-100 shadow-sm'
                        : 'text-slate-600 dark:text-slate-300 hover:text-slate-900 dark:hover:text-white'
                    }`}
                  >
                    Catalog ({rows.length})
                  </button>
                  <button
                    type="button"
                    onClick={() => setViewMode('selected')}
                    className={`px-2.5 py-1 rounded-full text-xs font-semibold transition-all whitespace-nowrap ${
                      activeViewMode === 'selected'
                        ? 'bg-teal-600 text-white shadow-sm'
                        : 'text-teal-700 dark:text-teal-300 hover:text-teal-900 dark:hover:text-teal-200'
                    }`}
                  >
                    Selected ({selectedCount})
                  </button>
                </div>

                <div className="hidden xl:flex items-center gap-1.5 min-w-0 overflow-hidden">
                  {previewChips.map((p) => (
                    <span
                      key={`sel-${p.id}`}
                      title={p.sku ? `${p.sku} — ${p.name}` : p.name}
                      className="inline-flex items-center gap-1 pl-2.5 pr-1 py-0.5 rounded-full text-[11px] font-medium bg-teal-50 text-teal-800 border border-teal-200 dark:bg-teal-950/60 dark:text-teal-200 dark:border-teal-800/70 max-w-[190px] shrink-0"
                    >
                      <span className="truncate">{p.sku || p.name}</span>
                      <button
                        type="button"
                        onClick={() => toggleProduct(p)}
                        className="p-0.5 rounded-full hover:bg-teal-200/70 dark:hover:bg-teal-800/70 transition-colors shrink-0"
                        aria-label={`Remove ${p.name}`}
                      >
                        <X className="w-3 h-3" />
                      </button>
                    </span>
                  ))}
                  {hiddenChipCount > 0 && (
                    <button
                      type="button"
                      onClick={() => setViewMode('selected')}
                      className="px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-slate-100 hover:bg-slate-200/80 text-slate-700 dark:bg-slate-800 dark:hover:bg-slate-700 dark:text-slate-200 border border-slate-200 dark:border-slate-700 whitespace-nowrap shrink-0 transition-colors"
                    >
                      +{hiddenChipCount} more
                    </button>
                  )}
                </div>
              </div>

              <div className="flex items-center gap-3 shrink-0">
                <span className="text-xs font-medium text-slate-500 dark:text-slate-400 whitespace-nowrap">
                  Est. subtotal:{' '}
                  <strong className="text-slate-900 dark:text-slate-100 tabular-nums">
                    {fmtMoney(selectedTotalValue)}
                  </strong>
                </span>
                <button
                  type="button"
                  onClick={() => {
                    setSelectedMap({});
                    setViewMode('all');
                  }}
                  className="text-xs font-semibold text-rose-600 hover:text-rose-700 dark:text-rose-400 dark:hover:text-rose-300 hover:underline whitespace-nowrap"
                >
                  Clear all
                </button>
              </div>
            </div>
          )}
        </div>

        {/* Spacious, unclipped product table */}
        <div className="rounded-2xl border border-slate-200/90 dark:border-slate-700/80 bg-white dark:bg-slate-900 overflow-hidden shadow-sm">
          <div className="overflow-x-auto overflow-y-auto max-h-[54vh] erp-scroll-thin">
            <table className="cust-table w-full min-w-[780px] table-fixed">
              <colgroup>
                <col className="w-12" />
                <col className="w-[155px]" />
                <col />
                <col className="w-[140px]" />
                <col className="w-[115px]" />
                <col className="w-[82px]" />
                <col className="w-[106px]" />
              </colgroup>
              <thead className="sticky top-0 z-10">
                <tr className="bg-gradient-to-r from-indigo-50 via-slate-50 to-violet-50 dark:from-slate-800 dark:via-slate-800 dark:to-indigo-950/80 border-b border-slate-200 dark:border-slate-700">
                  <th className="py-3 px-3 text-center">
                    <input
                      type="checkbox"
                      checked={allVisibleSelected}
                      ref={(el) => {
                        if (el) el.indeterminate = someVisibleSelected;
                      }}
                      onChange={toggleSelectAllVisible}
                      disabled={!displayedRows.length}
                      aria-label="Select all visible products"
                      className="w-4 h-4 rounded accent-indigo-600 cursor-pointer"
                    />
                  </th>
                  <th className="py-3 px-3 text-left text-xs font-semibold text-slate-600 dark:text-slate-300 whitespace-nowrap">
                    SKU
                  </th>
                  <th className="py-3 px-3 text-left text-xs font-semibold text-slate-600 dark:text-slate-300">
                    Product
                  </th>
                  <th className="py-3 px-3 text-left text-xs font-semibold text-slate-600 dark:text-slate-300 whitespace-nowrap">
                    Category
                  </th>
                  <th className="py-3 px-3 text-right text-xs font-semibold text-slate-600 dark:text-slate-300 whitespace-nowrap">
                    Price
                  </th>
                  <th className="py-3 px-3 text-right text-xs font-semibold text-slate-600 dark:text-slate-300 whitespace-nowrap">
                    Stock
                  </th>
                  <th className="py-3 px-3 text-right text-xs font-semibold text-slate-600 dark:text-slate-300 whitespace-nowrap">
                    Quick Add
                  </th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100 dark:divide-slate-800/80">
                {loading && activeViewMode === 'all' ? (
                  <tr>
                    <td colSpan={7} className="cust-empty-cell py-12">
                      <div className="cust-empty-box">Searching catalog...</div>
                    </td>
                  </tr>
                ) : !displayedRows.length ? (
                  <tr>
                    <td colSpan={7} className="cust-empty-cell py-12">
                      <div className="cust-empty-box space-y-2">
                        <div>
                          {activeViewMode === 'selected'
                            ? 'No selected products match your current search or category filter.'
                            : 'No products match your search or category filter.'}
                        </div>
                        {hasActiveFilter && (
                          <button
                            type="button"
                            onClick={() => {
                              setQ('');
                              setCategory('All');
                            }}
                            className="cust-btn cust-btn--secondary cust-btn--sm"
                          >
                            Reset filters
                          </button>
                        )}
                      </div>
                    </td>
                  </tr>
                ) : (
                  displayedRows.map((p) => {
                    const isChecked = Boolean(selectedMap[p.id]);
                    const stockQty = Number(p.stock_qty) || 0;
                    return (
                      <tr
                        key={p.id}
                        onClick={() => toggleProduct(p)}
                        className={`cursor-pointer transition-colors ${
                          isChecked
                            ? 'bg-emerald-50/75 hover:bg-emerald-50 dark:bg-emerald-950/35 dark:hover:bg-emerald-950/50'
                            : 'hover:bg-indigo-50/45 dark:hover:bg-slate-800/60'
                        }`}
                      >
                        <td className="py-3 px-3 text-center align-middle" onClick={(e) => e.stopPropagation()}>
                          <input
                            type="checkbox"
                            checked={isChecked}
                            onChange={() => toggleProduct(p)}
                            aria-label={`Select ${p.name}`}
                            className="w-4 h-4 rounded accent-indigo-600 cursor-pointer"
                          />
                        </td>
                        <td className="py-3 px-3 align-middle">
                          {p.sku ? (
                            <span className="cust-no-chip cust-mono whitespace-nowrap inline-block max-w-full truncate">
                              {p.sku}
                            </span>
                          ) : (
                            <span className="cust-empty-dash">—</span>
                          )}
                        </td>
                        <td className="py-3 px-3 align-middle min-w-0">
                          <div className="font-semibold text-[13px] leading-snug text-slate-900 dark:text-slate-100 break-words">
                            {p.name}
                          </div>
                          {p.description && p.description !== p.name && (
                            <div
                              className="text-xs text-slate-500 dark:text-slate-400 mt-0.5 line-clamp-2 break-words"
                              title={p.description}
                            >
                              {p.description}
                            </div>
                          )}
                        </td>
                        <td className="py-3 px-3 align-middle">
                          <span className="cust-status-pill cust-status-pill--violet whitespace-nowrap inline-flex max-w-full truncate">
                            {p.collection || 'GENERAL'}
                          </span>
                        </td>
                        <td className="py-3 px-3 text-right align-middle font-semibold text-slate-900 dark:text-slate-100 tabular-nums whitespace-nowrap">
                          {fmtMoney(p.final_price)}
                        </td>
                        <td className="py-3 px-3 text-right align-middle tabular-nums whitespace-nowrap">
                          <span
                            className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-semibold ${
                              stockQty > 0
                                ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-950/60 dark:text-emerald-300'
                                : 'bg-slate-100 text-slate-500 dark:bg-slate-800 dark:text-slate-400'
                            }`}
                          >
                            {stockQty}
                          </span>
                        </td>
                        <td className="py-3 px-3 text-right align-middle whitespace-nowrap" onClick={(e) => e.stopPropagation()}>
                          <button
                            type="button"
                            onClick={() => {
                              onSelect(p);
                              onClose();
                            }}
                            className="cust-btn cust-btn--teal cust-btn--sm whitespace-nowrap"
                          >
                            <Plus />
                            <span>Add</span>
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
  const [creditPlans, setCreditPlans] = useState<Record<number, SoCreditPlan>>({});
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
      const list = res?.data || [];
      setRows(list);
      setSelectedIds([]);
      const seeded: Record<number, SoCreditPlan> = {};
      list.forEach((r: any) => {
        const soId = Number(r.so_header_id);
        const totalAvail = Number(r.total_available_credit || 0);
        const soTot = Number(r.total_amount || 0);
        const rawPlan = r.credit_plan || {};
        const mode = r.credit_choice === 'use' || rawPlan.mode === 'use'
          ? 'use'
          : (r.credit_choice === 'none' || rawPlan.mode === 'none' ? 'none' : 'decide_later');
        const cap = round2(Math.min(soTot, totalAvail));
        const reqAmt = round2(Math.min(cap, Math.max(0, Number(rawPlan.requested_amount ?? r.planned_credit_amount ?? 0))));
        seeded[soId] = {
          mode: mode === 'use' && totalAvail > 0.004 && reqAmt > 0.004 ? 'use' : (mode === 'use' ? 'decide_later' : mode),
          allocation: rawPlan.allocation === 'manual' ? 'manual' : 'auto',
          requested_amount: reqAmt,
          items: Array.isArray(rawPlan.items) ? rawPlan.items : [],
        };
      });
      setCreditPlans(seeded);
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
    const plansPayload: Record<string, SoCreditPlan> = {};
    selectedIds.forEach((soId) => {
      if (creditPlans[soId]) {
        plansPayload[String(soId)] = creditPlans[soId];
      }
    });
    setSubmitting(true);
    try {
      const res = await erpService.convertSalesOrders(selectedIds, convDate || todayYmd(), plansPayload);
      if (res?.success) {
        const appliedCount = Array.isArray(res?.data?.applied_credits) ? res.data.applied_credits.length : 0;
        const appliedTotal = (res?.data?.applied_credits || []).reduce(
          (s: number, a: any) => s + Number(a.applied_total || 0),
          0
        );
        const warnings: string[] = Array.isArray(res?.data?.warnings) ? res.data.warnings : [];
        if (appliedCount > 0) {
          notify(
            `Converted ${selectedIds.length} Sales Order(s) and applied ${fmtMoney(appliedTotal)} in Store Credit.`,
            'success'
          );
        } else {
          notify(res.message || 'Sales Orders converted to Invoices.', 'success');
        }
        warnings.forEach((w) => notify(w, 'warning'));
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
                <th>Store Credit</th>
                <th className="cust-right">Total</th>
              </tr>
            </thead>
            <tbody>
              {loading ? (
                <tr>
                  <td colSpan={7} className="cust-empty-cell">
                    <div className="cust-empty-box">Loading verified Sales Orders...</div>
                  </td>
                </tr>
              ) : !rows.length ? (
                <tr>
                  <td colSpan={7} className="cust-empty-cell">
                    <div className="cust-empty-box">No verified Sales Orders match filters.</div>
                  </td>
                </tr>
              ) : (
                rows.map((r) => {
                  const soId = Number(r.so_header_id);
                  const checked = selectedIds.includes(soId);
                  const availTotal = Number(r.total_available_credit || 0);
                  const plan = creditPlans[soId] || { mode: 'decide_later', allocation: 'auto', requested_amount: 0, items: [] };
                  const preview = computeCreditPlanPreview(r.available_store_credits || [], Number(r.total_amount || 0), plan);
                  return (
                    <tr
                      key={r.so_header_id}
                      onClick={() => toggleId(soId)}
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
                      <td>
                        {availTotal > 0.004 ? (
                          preview.appliedAmount > 0.004 ? (
                            <span className="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-semibold bg-emerald-100 text-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300">
                              Apply -{fmtMoney(preview.appliedAmount)} (of {fmtMoney(availTotal)})
                            </span>
                          ) : r.credit_choice === 'none' ? (
                            <span className="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-medium bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300">
                              Saved CM ({fmtMoney(availTotal)})
                            </span>
                          ) : (
                            <span className="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-semibold bg-amber-100 text-amber-800 dark:bg-amber-950/60 dark:text-amber-300">
                              Avail: {fmtMoney(availTotal)}
                            </span>
                          )
                        ) : (
                          <span className="cust-empty-dash">—</span>
                        )}
                      </td>
                      <td className="cust-right cust-num">{fmtMoney(r.total_amount)}</td>
                    </tr>
                  );
                })
              )}
            </tbody>
          </table>
        </div>

        {rows.some((r) => selectedIds.includes(Number(r.so_header_id)) && Number(r.total_available_credit || 0) > 0.004) && (
          <div className="cust-modal-panel !mt-0 space-y-3 max-h-80 overflow-y-auto erp-scroll-thin">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <p className="cust-modal-section-label !mb-0">Store Credit Choices for Selected Orders</p>
              <span className="text-xs text-slate-500 dark:text-slate-400">
                Choose whether to apply Credit Memos now or hold them for future orders
              </span>
            </div>
            {rows
              .filter((r) => selectedIds.includes(Number(r.so_header_id)) && Number(r.total_available_credit || 0) > 0.004)
              .map((r) => {
                const soId = Number(r.so_header_id);
                const availCredits = r.available_store_credits || [];
                const totalAvail = Number(r.total_available_credit || 0);
                const orderTot = Number(r.total_amount || 0);
                const plan = creditPlans[soId] || { mode: 'decide_later', allocation: 'auto', requested_amount: 0, items: [] };
                const applyChecked = plan.mode === 'use';
                return (
                  <div key={soId} className="rounded-xl border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-900 p-3 space-y-2.5">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                      <div className="flex flex-wrap items-center gap-2 text-xs">
                        <span className="cust-no-chip cust-mono">{r.so_code}</span>
                        <span className="font-semibold text-slate-800 dark:text-slate-100">{r.customer_name}</span>
                        <span className="text-slate-500 dark:text-slate-400">Order Total: {fmtMoney(orderTot)}</span>
                        {r.credit_choice === 'use' && (
                          <span className="px-2 py-0.5 rounded bg-emerald-50 dark:bg-emerald-950/40 text-emerald-700 dark:text-emerald-300 font-medium">
                            Customer requested CM on SO ({fmtMoney(r.planned_credit_amount)})
                          </span>
                        )}
                        {r.credit_choice === 'none' && (
                          <span className="px-2 py-0.5 rounded bg-slate-100 dark:bg-slate-800 text-slate-600 dark:text-slate-300 font-medium">
                            Customer opted to save CM for later
                          </span>
                        )}
                      </div>

                      <label className="inline-flex items-center gap-2 text-xs font-semibold cursor-pointer text-slate-800 dark:text-slate-100">
                        <input
                          type="checkbox"
                          checked={applyChecked}
                          onChange={(e) => {
                            const nextChecked = e.target.checked;
                            setCreditPlans((prev) => ({
                              ...prev,
                              [soId]: nextChecked
                                ? {
                                    mode: 'use',
                                    allocation: plan.allocation || 'auto',
                                    requested_amount:
                                      plan.requested_amount > 0
                                        ? Math.min(round2(Math.min(orderTot, totalAvail)), plan.requested_amount)
                                        : round2(Math.min(orderTot, totalAvail)),
                                    items: plan.items || [],
                                  }
                                : { mode: 'none', allocation: 'auto', requested_amount: 0, items: [] },
                            }));
                          }}
                          className="w-4 h-4 rounded"
                        />
                        <span>Apply Store Credit on Conversion</span>
                      </label>
                    </div>

                    {applyChecked && (
                      <ErpCreditPlanSelector
                        credits={availCredits}
                        orderTotal={orderTot}
                        plan={plan}
                        modeVariant="apply"
                        reservations={r.other_so_reservations || []}
                        compact
                        onChange={(nextPlan) => setCreditPlans((prev) => ({ ...prev, [soId]: nextPlan }))}
                      />
                    )}
                  </div>
                );
              })}
          </div>
        )}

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

// ---------------- View / Select Vendor Picker Modal ----------------
export const ErpVendorPickerModal: React.FC<{
  open: boolean;
  selectedVendorId?: number | '';
  initialVendors?: ErpVendor[];
  onClose: () => void;
  onSelect: (v: ErpVendor) => void;
  onCreateVendor?: () => void;
}> = ({ open, selectedVendorId = '', initialVendors = [], onClose, onSelect, onCreateVendor }) => {
  const [q, setQ] = useState('');
  const [rows, setRows] = useState<ErpVendor[]>(initialVendors);
  const [loading, setLoading] = useState(false);

  useEffect(() => {
    if (!open) return;
    setQ('');
    if (initialVendors.length) {
      setRows(initialVendors);
    }
  }, [open, initialVendors]);

  useEffect(() => {
    if (!open) return;
    setLoading(true);
    const t = window.setTimeout(() => {
      erpService.listVendors(q)
        .then((res) => setRows(res?.data || []))
        .catch(() => {
          const clean = q.trim().toLowerCase();
          setRows(
            !clean
              ? initialVendors
              : initialVendors.filter((v) =>
                  `${v.vendor_name} ${v.vendor_code} ${v.contact_person || ''} ${v.email || ''}`
                    .toLowerCase()
                    .includes(clean)
                )
          );
        })
        .finally(() => setLoading(false));
    }, 120);
    return () => window.clearTimeout(t);
  }, [open, q, initialVendors]);

  return (
    <Modal
      open={open}
      onClose={onClose}
      title="View Vendors"
      subtitle="Select a vendor to fill Purchase Order vendor, address, recipient, and terms"
      icon={<Building2 />}
      tone="teal"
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
            <div className="cust-search flex-1 min-w-[220px]">
              <Search />
              <input
                type="text"
                value={q}
                onChange={(e) => setQ(e.target.value)}
                placeholder="Search this list..."
                aria-label="Search vendors"
                className="cust-input"
                autoFocus
              />
            </div>
            {onCreateVendor && (
              <button
                type="button"
                onClick={() => {
                  onClose();
                  onCreateVendor();
                }}
                className="cust-btn cust-btn--primary cust-btn--sm"
              >
                <Plus />
                <span>Create Vendor</span>
              </button>
            )}
          </div>
        </div>

        <div className="cust-table-scroll max-h-96 overflow-y-auto erp-scroll-thin">
          <table className="cust-table">
            <thead className="sticky top-0 z-10">
              <tr className="cust-col-row">
                <th>Name</th>
                <th>Contact</th>
                <th>Terms</th>
                <th>Vendor Number</th>
              </tr>
            </thead>
            <tbody>
              {loading && !rows.length ? (
                <tr>
                  <td colSpan={4} className="cust-empty-cell">
                    <div className="cust-empty-box">Loading vendors...</div>
                  </td>
                </tr>
              ) : !rows.length ? (
                <tr>
                  <td colSpan={4} className="cust-empty-cell">
                    <div className="cust-empty-box">No vendors found.</div>
                  </td>
                </tr>
              ) : (
                rows.map((v) => {
                  const selected = Number(selectedVendorId) > 0 && Number(selectedVendorId) === Number(v.vendor_id);
                  return (
                    <tr
                      key={v.vendor_id}
                      tabIndex={0}
                      onClick={() => {
                        onSelect(v);
                        onClose();
                      }}
                      onKeyDown={(e) => {
                        if (e.key === 'Enter' || e.key === ' ') {
                          e.preventDefault();
                          onSelect(v);
                          onClose();
                        }
                      }}
                      className={`cursor-pointer transition-colors ${
                        selected
                          ? '!bg-blue-600 hover:!bg-blue-700 !text-white'
                          : 'hover:!bg-blue-50 dark:hover:!bg-blue-950/40'
                      }`}
                    >
                      <td>
                        <div className={`font-semibold ${selected ? '!text-white' : 'cust-pharm-name'}`}>
                          {v.vendor_name}
                        </div>
                        {v.billing_address && (
                          <div className={`text-xs truncate max-w-[260px] ${selected ? 'text-blue-100' : 'cust-sub'}`}>
                            {v.billing_address}
                          </div>
                        )}
                      </td>
                      <td className={selected ? '!text-white' : 'cust-plain'}>
                        {v.contact_person || '—'}
                      </td>
                      <td className={selected ? '!text-blue-100' : 'cust-plain'}>
                        {v.payment_terms_label || 'Due on receipt'}
                      </td>
                      <td>
                        <span
                          className={`cust-no-chip cust-mono ${
                            selected ? '!bg-blue-500/40 !text-white !border-blue-300/40' : ''
                          }`}
                        >
                          {v.vendor_code}
                        </span>
                      </td>
                    </tr>
                  );
                })
              )}
            </tbody>
          </table>
        </div>
      </div>
    </Modal>
  );
};

// ---------------- View / Select Customer & Lead Picker Modal ----------------
export const ErpCustomerPickerModal: React.FC<{
  open: boolean;
  selectedCustomerId?: number | '';
  initialCustomers?: CustomerRow[];
  onClose: () => void;
  onSelect: (c: CustomerRow) => void;
  onCreateCustomer?: () => void;
}> = ({ open, selectedCustomerId = '', initialCustomers = [], onClose, onSelect, onCreateCustomer }) => {
  const [q, setQ] = useState('');
  const [stage, setStage] = useState<'All' | 'CUSTOMER' | 'LEAD'>('All');
  const [rows, setRows] = useState<CustomerRow[]>(initialCustomers);
  const [loading, setLoading] = useState(false);

  useEffect(() => {
    if (!open) return;
    setQ('');
    setStage('All');
    if (initialCustomers.length) {
      setRows(initialCustomers);
    }
  }, [open, initialCustomers]);

  useEffect(() => {
    if (!open) return;
    setLoading(true);
    const t = window.setTimeout(() => {
      erpService.listCustomers(q, stage)
        .then((res) => setRows(res?.data || []))
        .catch(() => {
          const clean = q.trim().toLowerCase();
          setRows(
            initialCustomers.filter((c) => {
              const cStage = String(c.customer_stage || 'CUSTOMER').toUpperCase();
              if (stage !== 'All' && cStage !== stage) return false;
              if (!clean) return true;
              return `${c.customer_name} ${c.customer_no} ${c.customer_contact || ''} ${c.customer_email || ''} ${c.dba || ''}`
                .toLowerCase()
                .includes(clean);
            })
          );
        })
        .finally(() => setLoading(false));
    }, 120);
    return () => window.clearTimeout(t);
  }, [open, q, stage, initialCustomers]);

  return (
    <Modal
      open={open}
      onClose={onClose}
      title="View Leads and Customers"
      subtitle="Select a customer or lead to fill recipient, delivery address, and billing terms"
      icon={<Users />}
      tone="indigo"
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
            <div className="cust-search flex-1 min-w-[220px]">
              <Search />
              <input
                type="text"
                value={q}
                onChange={(e) => setQ(e.target.value)}
                placeholder="Search this list..."
                aria-label="Search leads and customers"
                className="cust-input"
                autoFocus
              />
            </div>
            <div className="flex flex-wrap items-center gap-2">
              <div className="cust-tabs">
                {(['All', 'CUSTOMER', 'LEAD'] as const).map((st) => (
                  <button
                    key={st}
                    type="button"
                    onClick={() => setStage(st)}
                    className={`cust-tab ${stage === st ? 'is-active' : ''}`}
                  >
                    {st === 'All' ? 'All' : st === 'CUSTOMER' ? 'Customers' : 'Leads'}
                  </button>
                ))}
              </div>
              {onCreateCustomer && (
                <button
                  type="button"
                  onClick={() => {
                    onClose();
                    onCreateCustomer();
                  }}
                  className="cust-btn cust-btn--primary cust-btn--sm"
                >
                  <Plus />
                  <span>Create Customer / Lead</span>
                </button>
              )}
            </div>
          </div>
        </div>

        <div className="cust-table-scroll max-h-96 overflow-y-auto erp-scroll-thin">
          <table className="cust-table">
            <thead className="sticky top-0 z-10">
              <tr className="cust-col-row">
                <th>Name</th>
                <th>Type</th>
                <th>Contact</th>
                <th>Customer Number</th>
              </tr>
            </thead>
            <tbody>
              {loading && !rows.length ? (
                <tr>
                  <td colSpan={4} className="cust-empty-cell">
                    <div className="cust-empty-box">Loading leads and customers...</div>
                  </td>
                </tr>
              ) : !rows.length ? (
                <tr>
                  <td colSpan={4} className="cust-empty-cell">
                    <div className="cust-empty-box">No leads or customers found.</div>
                  </td>
                </tr>
              ) : (
                rows.map((c) => {
                  const selected = Number(selectedCustomerId) > 0 && Number(selectedCustomerId) === Number(c.customer_id);
                  const isLead = String(c.customer_stage || 'CUSTOMER').toUpperCase() === 'LEAD';
                  const addrPreview = c.shipping_address || c.billing_address || '';
                  return (
                    <tr
                      key={c.customer_id}
                      tabIndex={0}
                      onClick={() => {
                        onSelect(c);
                        onClose();
                      }}
                      onKeyDown={(e) => {
                        if (e.key === 'Enter' || e.key === ' ') {
                          e.preventDefault();
                          onSelect(c);
                          onClose();
                        }
                      }}
                      className={`cursor-pointer transition-colors ${
                        selected
                          ? '!bg-blue-600 hover:!bg-blue-700 !text-white'
                          : 'hover:!bg-blue-50 dark:hover:!bg-blue-950/40'
                      }`}
                    >
                      <td>
                        <div className={`font-semibold ${selected ? '!text-white' : 'cust-pharm-name'}`}>
                          {c.customer_name}
                        </div>
                        {addrPreview && (
                          <div className={`text-xs truncate max-w-[280px] ${selected ? 'text-blue-100' : 'cust-sub'}`}>
                            {addrPreview}
                          </div>
                        )}
                      </td>
                      <td>
                        <span
                          className={`cust-status-pill ${
                            selected
                              ? '!bg-blue-500/40 !text-white !border-blue-300/40'
                              : isLead
                                ? 'cust-status-pill--pending'
                                : 'cust-status-pill--info'
                          }`}
                        >
                          {isLead ? 'Lead' : 'Customer'}
                        </span>
                      </td>
                      <td className={selected ? '!text-white' : 'cust-plain'}>
                        {c.customer_contact || '—'}
                      </td>
                      <td>
                        <span
                          className={`cust-no-chip cust-mono ${
                            selected ? '!bg-blue-500/40 !text-white !border-blue-300/40' : ''
                          }`}
                        >
                          {c.customer_no}
                        </span>
                      </td>
                    </tr>
                  );
                })
              )}
            </tbody>
          </table>
        </div>
      </div>
    </Modal>
  );
};

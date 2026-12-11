import React, { useCallback, useEffect, useMemo, useState } from 'react';
import {
  AlertTriangle,
  Boxes,
  MapPin,
  Package,
  Pencil,
  Plus,
  Search,
} from 'lucide-react';
import { erpService } from '../../services';
import { useToast } from '../../context/ToastContext';
import { fmtMoney } from '../../lib/format';
import { Modal } from '../../components/Modal';
import { Pagination } from '../../components/Pagination';
import type { ErpProduct } from '../../types';

const PAGE_SIZE = 20;

function getInitials(name?: string | null): string {
  const clean = String(name || '').trim();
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

export const InventoryPage: React.FC = () => {
  const { notify } = useToast();
  const [items, setItems] = useState<ErpProduct[]>([]);
  const [loading, setLoading] = useState(true);
  const [q, setQ] = useState('');
  const [page, setPage] = useState(1);
  const [modal, setModal] = useState<{ open: boolean; item: ErpProduct | null }>({ open: false, item: null });

  const loadItems = useCallback(async (query = q) => {
    setLoading(true);
    try {
      const res = await erpService.listInventoryItems(query);
      if (res?.success) setItems(res.data || []);
    } catch (err: any) {
      notify(err?.message || 'Unable to load inventory items.', 'error');
    } finally {
      setLoading(false);
    }
  }, [notify, q]);

  useEffect(() => {
    loadItems('');
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  const filtered = useMemo(() => {
    const term = q.trim().toLowerCase();
    if (!term) return items;
    return items.filter((p) =>
      [p.sku, p.name, p.description, p.collection, p.default_location]
        .filter(Boolean)
        .some((v) => String(v).toLowerCase().includes(term))
    );
  }, [items, q]);

  const totalPages = Math.max(1, Math.ceil(filtered.length / PAGE_SIZE));
  const safePage = Math.min(Math.max(1, page), totalPages);
  const pageItems = filtered.slice((safePage - 1) * PAGE_SIZE, safePage * PAGE_SIZE);

  const stats = useMemo(() => {
    const totalUnits = items.reduce((acc, p) => acc + (Number(p.stock_qty) || 0), 0);
    const lowStock = items.filter((p) => (Number(p.stock_qty) || 0) <= 5).length;
    return { totalUnits, lowStock };
  }, [items]);

  return (
    <div className="cust-page">
      <div className="cust-inner">
        <header className="cust-header">
          <div className="cust-header__titles">
            <h1 className="cust-title">Inventory</h1>
            <p className="cust-subtitle">Manage stocked items, SKUs, pricing, quantities &amp; warehouse locations</p>
          </div>
          <div className="cust-header__actions">
            <button
              type="button"
              onClick={() => setModal({ open: true, item: null })}
              className="cust-btn cust-btn--primary"
            >
              <Plus /> New Item
            </button>
          </div>
        </header>

        <section className="cust-card">
          <div className="cust-stat-grid">
            <div className="cust-stat cust-stat--blue">
              <span className="cust-stat__icon"><Boxes /></span>
              <div className="min-w-0">
                <div className="cust-stat__label">Catalog Items</div>
                <div className="cust-stat__value">{items.length}</div>
                <div className="cust-stat__hint">Active SKUs in inventory</div>
              </div>
            </div>
            <div className="cust-stat cust-stat--teal">
              <span className="cust-stat__icon"><Package /></span>
              <div className="min-w-0">
                <div className="cust-stat__label">Units On Hand</div>
                <div className="cust-stat__value">{stats.totalUnits}</div>
                <div className="cust-stat__hint">Total stock quantity</div>
              </div>
            </div>
            <div className="cust-stat cust-stat--amber">
              <span className="cust-stat__icon"><AlertTriangle /></span>
              <div className="min-w-0">
                <div className="cust-stat__label">Low Stock</div>
                <div className="cust-stat__value">{stats.lowStock}</div>
                <div className="cust-stat__hint">Items at 5 units or less</div>
              </div>
            </div>
          </div>
        </section>

        <section className="cust-card">
          <div className="cust-card-head">
            <div className="cust-card-head__left">
              <span className="cust-card-icon cust-card-icon--teal"><Boxes /></span>
              <div>
                <h2 className="cust-card-title">Inventory Items</h2>
                <p className="cust-card-sub">Stocked products available for sales orders, quotes &amp; purchasing</p>
              </div>
              <span className="cust-count-pill cust-count-pill--teal">{filtered.length} items</span>
            </div>
          </div>

          <div className="cust-toolbar">
            <div className="cust-search">
              <Search />
              <input
                type="text"
                placeholder="Search SKU, item name, collection or location..."
                value={q}
                onChange={(e) => {
                  setQ(e.target.value);
                  setPage(1);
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
                  <th>Item</th>
                  <th>Collection</th>
                  <th className="cust-right">Unit Price</th>
                  <th className="cust-right">Stock</th>
                  <th>Location</th>
                  <th className="cust-right">Actions</th>
                </tr>
              </thead>
              <tbody>
                {loading ? (
                  <tr>
                    <td colSpan={7} className="cust-empty-cell">
                      <div className="cust-empty-box">Loading inventory...</div>
                    </td>
                  </tr>
                ) : !pageItems.length ? (
                  <tr>
                    <td colSpan={7} className="cust-empty-cell">
                      <div className="cust-empty-box">No inventory items found.</div>
                    </td>
                  </tr>
                ) : (
                  pageItems.map((p, idx) => {
                    const stock = Number(p.stock_qty) || 0;
                    const low = stock <= 5;
                    return (
                      <tr key={p.id ?? idx}>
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
                        <td className="cust-right cust-num">{fmtMoney(Number(p.final_price) || 0)}</td>
                        <td className="cust-right cust-num">
                          <span className={low ? 'cust-status-pill cust-status-pill--pending' : undefined}>{stock}</span>
                        </td>
                        <td>
                          <span className="cust-plain">
                            <MapPin className="w-3.5 h-3.5 inline-block mr-1 align-text-bottom" />
                            {p.default_location || 'MAIN WAREHOUSE'}
                          </span>
                        </td>
                        <td className="cust-right">
                          <button
                            type="button"
                            onClick={() => setModal({ open: true, item: p })}
                            className="cust-btn cust-btn--secondary cust-btn--sm"
                          >
                            <Pencil /> Edit
                          </button>
                        </td>
                      </tr>
                    );
                  })
                )}
              </tbody>
            </table>
          </div>
          <Pagination page={safePage} limit={PAGE_SIZE} total={filtered.length} onPageChange={setPage} />
        </section>
      </div>

      <InventoryItemModal
        open={modal.open}
        item={modal.item}
        onClose={() => setModal({ open: false, item: null })}
        onSaved={() => {
          setModal({ open: false, item: null });
          loadItems(q);
        }}
      />
    </div>
  );
};

const InventoryItemModal: React.FC<{
  open: boolean;
  item: ErpProduct | null;
  onClose: () => void;
  onSaved: () => void;
}> = ({ open, item, onClose, onSaved }) => {
  const { notify } = useToast();
  const [busy, setBusy] = useState(false);
  const [name, setName] = useState('');
  const [sku, setSku] = useState('');
  const [price, setPrice] = useState('0.00');
  const [stock, setStock] = useState('0');
  const [loc, setLoc] = useState('MAIN WAREHOUSE');
  const [collection, setCollection] = useState('GENERAL');
  const [desc, setDesc] = useState('');

  useEffect(() => {
    if (!open) return;
    setName(item?.name || '');
    setSku(item?.sku || '');
    setPrice(String(item?.final_price ?? '0.00'));
    setStock(String(item?.stock_qty ?? 0));
    setLoc(item?.default_location || 'MAIN WAREHOUSE');
    setCollection(item?.collection || 'GENERAL');
    setDesc(item?.description || '');
  }, [open, item]);

  const handleSave = async () => {
    if (!name.trim()) {
      notify('Item name is required.', 'warning');
      return;
    }
    setBusy(true);
    try {
      const res = await erpService.saveInventoryItem({
        id: item?.id ?? 0,
        name: name.trim(),
        sku: sku.trim(),
        final_price: parseFloat(price) || 0,
        stock_qty: parseInt(stock, 10) || 0,
        default_location: loc.trim() || 'MAIN WAREHOUSE',
        collection: collection.trim() || 'GENERAL',
        description: desc.trim(),
      });
      if (res?.success) {
        notify(res.message || 'Inventory item saved.', 'success');
        onSaved();
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to save inventory item.', 'error');
    } finally {
      setBusy(false);
    }
  };

  return (
    <Modal
      open={open}
      onClose={onClose}
      title={item ? `Edit ${item.name}` : 'New Inventory Item'}
      subtitle="Item catalog details, unit pricing, stock quantity & warehouse location"
      icon={<Boxes />}
      tone="teal"
      size="md"
      footer={
        <>
          <button type="button" onClick={onClose} className="cust-btn cust-btn--secondary">
            Cancel
          </button>
          <button type="button" disabled={busy} onClick={handleSave} className="cust-btn cust-btn--primary">
            <Plus />
            <span>{busy ? 'Saving...' : item ? 'Save Changes' : 'Add Item'}</span>
          </button>
        </>
      }
    >
      <div>
        <p className="cust-modal-section-label">Item details</p>
        <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <div className="sm:col-span-2">
            <label className="cust-label">
              <Package className="w-3.5 h-3.5 text-indigo-500 dark:text-indigo-400 shrink-0" />
              <span>
                Item Name <span className="cust-req">*</span>
              </span>
            </label>
            <input
              type="text"
              value={name}
              onChange={(e) => setName(e.target.value)}
              placeholder="Enter item name"
              className="cust-input"
            />
          </div>

          <div>
            <label className="cust-label">SKU</label>
            <input
              type="text"
              value={sku}
              onChange={(e) => setSku(e.target.value)}
              placeholder="Auto-generated if blank"
              className="cust-input"
            />
          </div>

          <div>
            <label className="cust-label">Collection</label>
            <input
              type="text"
              value={collection}
              onChange={(e) => setCollection(e.target.value)}
              placeholder="GENERAL"
              className="cust-input"
            />
          </div>

          <div>
            <label className="cust-label">Unit Price (USD)</label>
            <input
              type="number"
              min="0"
              step="0.01"
              value={price}
              onChange={(e) => setPrice(e.target.value)}
              className="cust-input"
            />
          </div>

          <div>
            <label className="cust-label">Stock Quantity</label>
            <input
              type="number"
              min="0"
              step="1"
              value={stock}
              onChange={(e) => setStock(e.target.value)}
              className="cust-input"
            />
          </div>

          <div className="sm:col-span-2">
            <label className="cust-label">
              <MapPin className="w-3.5 h-3.5 text-indigo-500 dark:text-indigo-400 shrink-0" />
              <span>Warehouse Location</span>
            </label>
            <input
              type="text"
              value={loc}
              onChange={(e) => setLoc(e.target.value)}
              placeholder="MAIN WAREHOUSE"
              className="cust-input"
            />
          </div>

          <div className="sm:col-span-2">
            <label className="cust-label">Description</label>
            <textarea
              rows={2}
              value={desc}
              onChange={(e) => setDesc(e.target.value)}
              placeholder="Optional item description"
              className="cust-input"
            />
          </div>
        </div>
      </div>
    </Modal>
  );
};

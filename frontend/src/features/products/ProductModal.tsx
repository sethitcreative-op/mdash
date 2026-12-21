import React, { useEffect, useState } from 'react';
import {
  Check,
  DollarSign,
  FileText,
  Hash,
  Layers,
  MapPin,
  Package,
  Tag,
} from 'lucide-react';
import { Modal } from '../../components/Modal';
import { erpService } from '../../services';
import { useAuth } from '../../context/AuthContext';
import { useToast } from '../../context/ToastContext';
import type { ErpProduct } from '../../types';

export const ErpProductModal: React.FC<{
  open: boolean;
  product?: ErpProduct | null;
  onClose: () => void;
  onSaved: (p: ErpProduct) => void;
}> = ({ open, product, onClose, onSaved }) => {
  const { user } = useAuth();
  const canManageInventory = user?.role === 'ADMIN' || user?.role === 'ACCOUNTING';
  const { notify } = useToast();
  const [busy, setBusy] = useState(false);
  const [name, setName] = useState('');
  const [sku, setSku] = useState('');
  const [collection, setCollection] = useState('GENERAL');
  const [price, setPrice] = useState('0.00');
  const [unitCost, setUnitCost] = useState('0.00');
  const [stock, setStock] = useState('0');
  const [loc, setLoc] = useState('MAIN WAREHOUSE');
  const [desc, setDesc] = useState('');

  useEffect(() => {
    if (!open) return;
    if (product) {
      setName(product.name || '');
      setSku(product.sku || '');
      setCollection(product.collection || 'GENERAL');
      setPrice(String(product.final_price ?? '0.00'));
      setUnitCost(String(product.unit_cost ?? '0.00'));
      setStock(String(product.stock_qty ?? '0'));
      setLoc(product.default_location || 'MAIN WAREHOUSE');
      setDesc(product.description || '');
    } else {
      setName('');
      setSku('');
      setCollection('GENERAL');
      setPrice('0.00');
      setUnitCost('0.00');
      setStock('0');
      setLoc('MAIN WAREHOUSE');
      setDesc('');
    }
  }, [open, product]);

  const handleSave = async () => {
    if (!name.trim()) {
      notify('Product name is required.', 'warning');
      return;
    }
    setBusy(true);
    try {
      const res = await erpService.saveProduct({
        id: product?.id || 0,
        name: name.trim(),
        sku: sku.trim(),
        collection: collection.trim() || 'GENERAL',
        final_price: parseFloat(price) || 0,
        unit_cost: parseFloat(unitCost) || 0,
        stock_qty: parseInt(stock, 10) || 0,
        default_location: loc.trim() || 'MAIN WAREHOUSE',
        description: desc.trim(),
      });
      if (res?.success && res.data) {
        notify(res.message || (product ? 'Product updated.' : 'Product added.'), 'success');
        onSaved(res.data);
        onClose();
      } else {
        notify(res?.message || 'Unable to save product.', 'error');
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
      onClose={() => !busy && onClose()}
      title={product ? `Edit Product (${product.sku || product.name})` : 'New Product or Service'}
      subtitle="Manage catalog pricing, collection, unit cost (COGS / Inventory Valuation), and warehouse stock"
      icon={<Package />}
      tone="amber"
      size="md"
      footer={
        <>
          <button type="button" onClick={onClose} className="cust-btn cust-btn--secondary">
            Cancel
          </button>
          <button type="button" disabled={busy} onClick={handleSave} className="cust-btn cust-btn--primary">
            <Check />
            <span>{busy ? 'Saving...' : product ? 'Save Product' : 'Add Product'}</span>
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
              <Tag className="w-3.5 h-3.5 text-indigo-500 dark:text-indigo-400 shrink-0" />
              <span>Collection</span>
            </label>
            <input
              type="text"
              value={collection}
              onChange={(e) => setCollection(e.target.value)}
              placeholder="GENERAL"
              className="cust-input"
            />
          </div>

          <div>
            <label className="cust-label">
              <DollarSign className="w-3.5 h-3.5 text-indigo-500 dark:text-indigo-400 shrink-0" />
              <span>Selling Price (USD)</span>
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

          {canManageInventory && (
            <div>
              <label className="cust-label">
                <DollarSign className="w-3.5 h-3.5 text-amber-500 dark:text-amber-400 shrink-0" />
                <span>Unit Cost (COGS / USD)</span>
              </label>
              <div className="cust-input-group">
                <span className="cust-input-group__text" aria-hidden="true">
                  $
                </span>
                <input
                  type="number"
                  step="0.01"
                  min="0"
                  value={unitCost}
                  onChange={(e) => setUnitCost(e.target.value)}
                  className="cust-input"
                />
              </div>
            </div>
          )}
        </div>

        <div className="cust-modal-panel">
          <p className="cust-modal-section-label">Inventory &amp; description</p>
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
            {canManageInventory && (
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
            )}

            {canManageInventory && (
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
            )}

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

import React from 'react';
import { AlertTriangle, Plus, Search, Trash2 } from 'lucide-react';
import { fmtMoney } from '../../lib/format';
import type { ErpLineItem } from '../../types';

interface ErpLineItemsEditorProps {
  items: ErpLineItem[];
  onChange: (next: ErpLineItem[]) => void;
  readOnly?: boolean;
  onOpenPicker: () => void;
  addPickerLabel?: string;
  emptyText?: string;
  warnZeroPrice?: boolean;
}

export const ErpLineItemsEditor: React.FC<ErpLineItemsEditorProps> = ({
  items,
  onChange,
  readOnly = false,
  onOpenPicker,
  addPickerLabel = 'Add Product or Service',
  emptyText = 'No items added yet. Click "+ Add Product or Service".',
  warnZeroPrice = false,
}) => {
  const zeroPriceCount = warnZeroPrice
    ? items.filter((it) => it.description.trim() !== '' && (Number(it.unit_price) || 0) <= 0).length
    : 0;
  const updateRow = (idx: number, patch: Partial<ErpLineItem>) => {
    onChange(items.map((r, j) => (j === idx ? { ...r, ...patch } : r)));
  };

  return (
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
                {!readOnly && <th className="cust-center" style={{ width: 52 }} />}
              </tr>
            </thead>
            <tbody>
              {!items.length ? (
                <tr>
                  <td colSpan={readOnly ? 7 : 8} className="cust-empty-cell">
                    <div className="cust-empty-box">{emptyText}</div>
                  </td>
                </tr>
              ) : (
                items.map((it, idx) => {
                  const lineTot = Math.round(it.qty * it.unit_price * (1 - (it.discount_pct || 0) / 100) * 100) / 100;
                  return (
                    <tr key={idx}>
                      <td>
                        <input
                          type="text"
                          disabled={readOnly}
                          value={it.description}
                          onChange={(e) => updateRow(idx, { description: e.target.value })}
                          className="cust-input cust-input--sm"
                        />
                      </td>
                      <td>
                        <input
                          type="number"
                          min="0.01"
                          step="0.01"
                          disabled={readOnly}
                          value={it.pack_qty}
                          onChange={(e) => updateRow(idx, { pack_qty: Math.max(0.01, parseFloat(e.target.value) || 1) })}
                          className="cust-input cust-input--sm cust-right"
                        />
                      </td>
                      <td>
                        <input
                          type="number"
                          min="0"
                          step="0.01"
                          disabled={readOnly}
                          value={it.qty}
                          onChange={(e) => updateRow(idx, { qty: Math.max(0, parseFloat(e.target.value) || 0) })}
                          className="cust-input cust-input--sm cust-right"
                        />
                      </td>
                      <td>
                        <input
                          type="number"
                          min="0"
                          step="0.01"
                          disabled={readOnly}
                          value={it.unit_price}
                          onChange={(e) => updateRow(idx, { unit_price: Math.max(0, parseFloat(e.target.value) || 0) })}
                          title={
                            warnZeroPrice && it.description.trim() !== '' && (Number(it.unit_price) || 0) <= 0
                              ? 'Unit price is $0.00 — enter negotiated customer price if not free'
                              : undefined
                          }
                          className={`cust-input cust-input--sm cust-right${
                            warnZeroPrice && it.description.trim() !== '' && (Number(it.unit_price) || 0) <= 0
                              ? ' erp-price-zero'
                              : ''
                          }`}
                        />
                      </td>
                      <td>
                        <input
                          type="number"
                          min="0"
                          max="100"
                          step="0.01"
                          disabled={readOnly}
                          value={it.discount_pct}
                          onChange={(e) => updateRow(idx, { discount_pct: Math.min(100, Math.max(0, parseFloat(e.target.value) || 0)) })}
                          className="cust-input cust-input--sm cust-right"
                        />
                      </td>
                      <td className="cust-right cust-num">{fmtMoney(lineTot)}</td>
                      <td>
                        <input
                          type="text"
                          disabled={readOnly}
                          value={it.location || ''}
                          onChange={(e) => updateRow(idx, { location: e.target.value })}
                          className="cust-input cust-input--sm"
                        />
                      </td>
                      {zeroPriceCount > 0 && (
        <div className="cust-info-banner erp-zero-price-banner" role="status">
          <AlertTriangle className="w-4 h-4 shrink-0 mt-0.5" />
          <div>
            <strong>
              {zeroPriceCount} line {zeroPriceCount === 1 ? 'item has' : 'items have'} a $0.00 unit price.
            </strong>{' '}
            Enter the customer’s negotiated price and discount if applicable, or confirm before submitting for verification.
          </div>
        </div>
      )}

      {!readOnly && (
                        <td className="cust-center">
                          <button
                            type="button"
                            onClick={() => onChange(items.filter((_, j) => j !== idx))}
                            className="cust-icon-btn cust-icon-btn--danger"
                            title="Remove item"
                            aria-label="Remove item"
                          >
                            <Trash2 />
                          </button>
                        </td>
                      )}
                    </tr>
                  );
                })
              )}
            </tbody>
          </table>
        </div>
      </div>

      {zeroPriceCount > 0 && (
        <div className="cust-info-banner erp-zero-price-banner" role="status">
          <AlertTriangle className="w-4 h-4 shrink-0 mt-0.5" />
          <div>
            <strong>
              {zeroPriceCount} line {zeroPriceCount === 1 ? 'item has' : 'items have'} a $0.00 unit price.
            </strong>{' '}
            Enter the customer’s negotiated price and discount if applicable, or confirm before submitting for verification.
          </div>
        </div>
      )}

      {!readOnly && (
        <div className="erp-line-actions">
          <button
            type="button"
            onClick={onOpenPicker}
            className="cust-btn cust-btn--secondary cust-btn--sm"
          >
            <Search /> {addPickerLabel}
          </button>
          <button
            type="button"
            onClick={() =>
              onChange([
                ...items,
                { description: '', pack_qty: 1, qty: 1, unit_price: 0, discount_pct: 0, location: 'MAIN WAREHOUSE' },
              ])
            }
            className="cust-btn cust-btn--ghost cust-btn--sm"
          >
            <Plus /> Add Blank Row
          </button>
        </div>
      )}
    </div>
  );
};

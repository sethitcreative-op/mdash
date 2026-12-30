import React from 'react';
import { AlertTriangle, CheckCircle2, Plus, Trash2 } from 'lucide-react';
import { fmtMoney } from '../../lib/format';
import type { ErpLineItem, LegacyInvoiceParseResult } from '../../types';

export interface LegacyImportDraft {
  invoice_date: string;
  payment_terms: string;
  source_so_code: string;
  document_note: string;
  status: 'Paid' | 'Unpaid';
  items: ErpLineItem[];
}

export function computeDraftLineTotal(it: ErpLineItem): number {
  const qty = Math.max(0, Number(it.qty) || 0);
  const price = Math.max(0, Number(it.unit_price) || 0);
  const disc = Math.min(100, Math.max(0, Number(it.discount_pct) || 0));
  return Math.round(qty * price * (1 - disc / 100) * 100) / 100;
}

export const LegacyInvoiceImportPanel: React.FC<{
  parseMeta: LegacyInvoiceParseResult;
  draft: LegacyImportDraft;
  saving: boolean;
  onChange: (next: LegacyImportDraft) => void;
}> = ({ parseMeta, draft, saving, onChange }) => {
  const editedTotal = Math.round(
    draft.items.reduce((sum, it) => sum + computeDraftLineTotal(it), 0) * 100
  ) / 100;
  const erpTotal = Math.round((Number(parseMeta.erp_total) || 0) * 100) / 100;
  const diff = Math.round((editedTotal - erpTotal) * 100) / 100;
  const isMatched = Math.abs(diff) <= 0.05;

  const updateItem = (idx: number, patch: Partial<ErpLineItem>) => {
    const nextItems = draft.items.map((it, i) => (i === idx ? { ...it, ...patch } : it));
    onChange({ ...draft, items: nextItems });
  };

  const addItem = () => {
    onChange({
      ...draft,
      items: [
        ...draft.items,
        {
          product_id: null,
          sku: '',
          description: '',
          pack_qty: 1,
          qty: 1,
          unit_price: 0,
          discount_pct: 0,
          location: 'MAIN WAREHOUSE',
        },
      ],
    });
  };

  const removeItem = (idx: number) => {
    onChange({
      ...draft,
      items: draft.items.filter((_, i) => i !== idx),
    });
  };

  return (
    <div className="space-y-4">
      <div className="rounded-lg border border-blue-200 dark:border-blue-800/70 bg-blue-50/70 dark:bg-blue-950/30 p-3 text-xs text-blue-900 dark:text-blue-200 leading-relaxed">
        Review and edit the line items extracted from the original legacy PDF (<strong>{parseMeta.invoice_no}</strong>).
        The original uploaded PDF is always kept intact for audit reference, and invoice status stays synced with Main Tracker and Accounting.
      </div>

      {parseMeta.warnings.length > 0 && (
        <div className="rounded-lg border border-amber-200 dark:border-amber-800/70 bg-amber-50 dark:bg-amber-950/30 p-3 text-xs text-amber-900 dark:text-amber-200 space-y-1">
          <div className="flex items-center gap-1.5 font-bold">
            <AlertTriangle className="w-3.5 h-3.5 shrink-0" />
            <span>Please verify before saving</span>
          </div>
          <ul className="list-disc pl-5 space-y-0.5">
            {parseMeta.warnings.map((w, i) => (
              <li key={i}>{w}</li>
            ))}
          </ul>
        </div>
      )}

      <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
        <div>
          <label className="cust-label">Invoice Date</label>
          <input
            type="date"
            disabled={saving}
            value={draft.invoice_date}
            onChange={(e) => onChange({ ...draft, invoice_date: e.target.value })}
            className="cust-input !text-xs"
          />
        </div>
        <div>
          <label className="cust-label">Payment Terms</label>
          <input
            type="text"
            disabled={saving}
            value={draft.payment_terms}
            onChange={(e) => onChange({ ...draft, payment_terms: e.target.value })}
            placeholder="Due on receipt / NET 30"
            className="cust-input !text-xs"
          />
        </div>
        <div>
          <label className="cust-label">Source Sales Order</label>
          <input
            type="text"
            disabled={saving}
            value={draft.source_so_code}
            onChange={(e) => onChange({ ...draft, source_so_code: e.target.value })}
            placeholder="CORD-11721"
            className="cust-input cust-mono !text-xs"
          />
        </div>
        <div>
          <label className="cust-label">Invoice Status (Synced)</label>
          {parseMeta.can_verify_paid && parseMeta.erp_status !== 'Cancelled' ? (
            <select
              disabled={saving}
              value={draft.status}
              onChange={(e) => onChange({ ...draft, status: e.target.value as 'Paid' | 'Unpaid' })}
              className="cust-select !text-xs w-full"
            >
              <option value="Unpaid">Pending / Unpaid</option>
              <option value="Paid">Paid</option>
            </select>
          ) : (
            <div className="cust-input !text-xs bg-slate-100 dark:bg-slate-800 text-slate-600 dark:text-slate-300 flex items-center justify-between">
              <span>{draft.status === 'Paid' ? 'Paid' : parseMeta.erp_status || 'Pending / Unpaid'}</span>
              {!parseMeta.can_verify_paid && (
                <span className="text-[10px] text-slate-400">Accounting/Admin only</span>
              )}
            </div>
          )}
        </div>
      </div>

      <div className="border border-slate-200 dark:border-slate-700 rounded-lg overflow-hidden">
        <div className="flex items-center justify-between px-3 py-2 bg-slate-50 dark:bg-slate-800/80 border-b border-slate-200 dark:border-slate-700">
          <span className="text-xs font-bold text-slate-700 dark:text-slate-200">
            Line Items ({draft.items.length})
          </span>
          <button
            type="button"
            disabled={saving}
            onClick={addItem}
            className="cust-btn cust-btn--secondary cust-btn--sm"
          >
            <Plus className="w-3.5 h-3.5" />
            <span>Add Item</span>
          </button>
        </div>

        <div className="overflow-x-auto">
          <table className="w-full text-xs border-collapse min-w-[680px]">
            <thead>
              <tr className="bg-slate-100/80 dark:bg-slate-800/40 text-left text-slate-600 dark:text-slate-300 border-b border-slate-200 dark:border-slate-700">
                <th className="p-2 font-semibold w-[36%]">Description</th>
                <th className="p-2 font-semibold w-[14%]">SKU</th>
                <th className="p-2 font-semibold w-[10%] text-right">Qty</th>
                <th className="p-2 font-semibold w-[14%] text-right">Unit Price</th>
                <th className="p-2 font-semibold w-[10%] text-right">Disc %</th>
                <th className="p-2 font-semibold w-[12%] text-right">Amount</th>
                <th className="p-2 w-[4%]" />
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-200 dark:divide-slate-700">
              {draft.items.length === 0 ? (
                <tr>
                  <td colSpan={7} className="p-6 text-center text-slate-500 dark:text-slate-400">
                    No line items yet. Click <strong>Add Item</strong> to enter items manually.
                  </td>
                </tr>
              ) : (
                draft.items.map((it, idx) => (
                  <tr key={idx} className="bg-white dark:bg-slate-900">
                    <td className="p-1.5">
                      <input
                        type="text"
                        disabled={saving}
                        value={it.description}
                        onChange={(e) => updateItem(idx, { description: e.target.value })}
                        placeholder="Item name & description"
                        className="cust-input !py-1 !text-xs"
                      />
                    </td>
                    <td className="p-1.5">
                      <input
                        type="text"
                        disabled={saving}
                        value={it.sku || ''}
                        onChange={(e) => updateItem(idx, { sku: e.target.value })}
                        placeholder="SKU"
                        className="cust-input cust-mono !py-1 !text-xs"
                      />
                    </td>
                    <td className="p-1.5">
                      <input
                        type="number"
                        step="any"
                        min={0}
                        disabled={saving}
                        value={it.qty}
                        onChange={(e) => updateItem(idx, { qty: Number(e.target.value) })}
                        className="cust-input !py-1 !text-xs text-right"
                      />
                    </td>
                    <td className="p-1.5">
                      <input
                        type="number"
                        step="any"
                        min={0}
                        disabled={saving}
                        value={it.unit_price}
                        onChange={(e) => updateItem(idx, { unit_price: Number(e.target.value) })}
                        className="cust-input !py-1 !text-xs text-right"
                      />
                    </td>
                    <td className="p-1.5">
                      <input
                        type="number"
                        step="any"
                        min={0}
                        max={100}
                        disabled={saving}
                        value={it.discount_pct || 0}
                        onChange={(e) => updateItem(idx, { discount_pct: Number(e.target.value) })}
                        className="cust-input !py-1 !text-xs text-right"
                      />
                    </td>
                    <td className="p-2 text-right font-semibold cust-mono text-slate-800 dark:text-slate-100 whitespace-nowrap">
                      {fmtMoney(computeDraftLineTotal(it))}
                    </td>
                    <td className="p-1.5 text-center">
                      <button
                        type="button"
                        disabled={saving}
                        onClick={() => removeItem(idx)}
                        className="p-1 rounded text-slate-400 hover:text-rose-600 hover:bg-rose-50 dark:hover:bg-rose-950/40"
                        title="Remove item"
                        aria-label="Remove item"
                      >
                        <Trash2 className="w-3.5 h-3.5" />
                      </button>
                    </td>
                  </tr>
                ))
              )}
            </tbody>
          </table>
        </div>

        <div className="px-3 py-2.5 bg-slate-50 dark:bg-slate-800/80 border-t border-slate-200 dark:border-slate-700 flex flex-wrap items-center justify-between gap-2 text-xs">
          <div className="flex items-center gap-2">
            {isMatched ? (
              <span className="inline-flex items-center gap-1 text-emerald-700 dark:text-emerald-300 font-semibold">
                <CheckCircle2 className="w-4 h-4" />
                Totals match current invoice record ({fmtMoney(erpTotal)})
              </span>
            ) : (
              <span className="inline-flex items-center gap-1 text-amber-700 dark:text-amber-300 font-semibold">
                <AlertTriangle className="w-4 h-4" />
                Difference vs invoice record ({fmtMoney(erpTotal)}): {diff > 0 ? '+' : ''}
                {fmtMoney(diff)}
              </span>
            )}
          </div>
          <div className="text-right">
            <span className="text-slate-500 dark:text-slate-400 mr-2">Edited Total:</span>
            <span className="text-sm font-bold text-slate-900 dark:text-white cust-mono">{fmtMoney(editedTotal)}</span>
          </div>
        </div>
      </div>

      <div>
        <label className="cust-label">Document Note (Optional)</label>
        <textarea
          rows={2}
          disabled={saving}
          value={draft.document_note}
          onChange={(e) => onChange({ ...draft, document_note: e.target.value })}
          placeholder="Optional note displayed on the invoice PDF..."
          className="cust-input erp-textarea !text-xs"
        />
      </div>
    </div>
  );
};


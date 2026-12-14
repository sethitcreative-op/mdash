import React from 'react';
import { AlertTriangle, CheckCircle2, Coins, Layers, ListChecks, Wallet } from 'lucide-react';
import { fmtMoney } from '../../lib/format';
import type { SoCreditMode, SoCreditPlan, SoCreditPlanItem } from '../../types';

export interface AvailableCreditRow {
  creditmemo_id: number;
  credit_no: string;
  date?: string;
  reason?: string;
  source_invoice_no?: string;
  remaining_credit: number;
  balance_credit?: number;
}

export interface SoCreditReservationRow {
  so_header_id: number;
  so_code: string;
  order_date?: string;
  total_amount?: number;
  status?: string;
  planned_credit_amount: number;
}

export function round2(v: number): number {
  return Math.round((v + Number.EPSILON) * 100) / 100;
}

export function computeCreditPlanPreview(
  credits: AvailableCreditRow[],
  orderTotal: number,
  plan: SoCreditPlan
): {
  totalAvailable: number;
  maxApplicable: number;
  appliedAmount: number;
  remainingCreditAfter: number;
  estimatedBalanceDue: number;
} {
  const totalAvailable = round2(
    credits.reduce((s, c) => s + Math.max(0, Number(c.remaining_credit || 0)), 0)
  );
  const safeOrderTotal = Math.max(0, round2(Number(orderTotal || 0)));
  const maxApplicable = safeOrderTotal > 0 ? round2(Math.min(safeOrderTotal, totalAvailable)) : totalAvailable;

  if (plan.mode !== 'use' || totalAvailable <= 0.004) {
    return {
      totalAvailable,
      maxApplicable,
      appliedAmount: 0,
      remainingCreditAfter: totalAvailable,
      estimatedBalanceDue: safeOrderTotal,
    };
  }

  let applied = 0;
  if (plan.allocation === 'manual') {
    const byId = new Map<number, number>();
    credits.forEach((c) => byId.set(Number(c.creditmemo_id), Math.max(0, Number(c.remaining_credit || 0))));
    let capLeft = safeOrderTotal > 0 ? safeOrderTotal : totalAvailable;
    for (const it of plan.items || []) {
      const rem = byId.get(Number(it.creditmemo_id)) || 0;
      const want = Math.max(0, round2(Number(it.amount || 0)));
      const take = round2(Math.min(want, rem, capLeft));
      if (take > 0.004) {
        applied = round2(applied + take);
        capLeft = round2(capLeft - take);
      }
    }
  } else {
    const req = round2(Math.max(0, Number(plan.requested_amount || 0)));
    applied = round2(Math.min(maxApplicable, req));
  }

  return {
    totalAvailable,
    maxApplicable,
    appliedAmount: applied,
    remainingCreditAfter: round2(Math.max(0, totalAvailable - applied)),
    estimatedBalanceDue: round2(Math.max(0, safeOrderTotal - applied)),
  };
}

export const ErpCreditPlanSelector: React.FC<{
  credits: AvailableCreditRow[];
  orderTotal: number;
  plan: SoCreditPlan;
  onChange: (next: SoCreditPlan) => void;
  readOnly?: boolean;
  modeVariant?: 'so' | 'apply';
  reservations?: SoCreditReservationRow[];
  compact?: boolean;
}> = ({
  credits,
  orderTotal,
  plan,
  onChange,
  readOnly = false,
  modeVariant = 'so',
  reservations = [],
  compact = false,
}) => {
  const preview = computeCreditPlanPreview(credits, orderTotal, plan);
  const totalReservedElsewhere = round2(
    reservations.reduce((s, r) => s + Math.max(0, Number(r.planned_credit_amount || 0)), 0)
  );

  const setMode = (mode: SoCreditMode) => {
    if (readOnly) return;
    if (mode === 'use') {
      const defaultAmt = plan.requested_amount > 0 ? Math.min(preview.maxApplicable || preview.totalAvailable, plan.requested_amount) : (preview.maxApplicable || preview.totalAvailable);
      onChange({
        mode: 'use',
        allocation: plan.allocation || 'auto',
        requested_amount: round2(defaultAmt),
        items: plan.items || [],
      });
    } else {
      onChange({
        mode,
        allocation: 'auto',
        requested_amount: 0,
        items: [],
      });
    }
  };

  const setAllocation = (allocation: 'auto' | 'manual') => {
    if (readOnly) return;
    if (allocation === 'manual') {
      let seeded: SoCreditPlanItem[] = (plan.items || []).filter((x) => Number(x.amount || 0) > 0);
      if (seeded.length === 0 && credits.length > 0) {
        let need = plan.requested_amount > 0 ? Math.min(preview.maxApplicable || preview.totalAvailable, plan.requested_amount) : (preview.maxApplicable || preview.totalAvailable);
        seeded = [];
        for (const cm of credits) {
          if (need <= 0.004) break;
          const take = round2(Math.min(need, Number(cm.remaining_credit || 0)));
          if (take > 0.004) {
            seeded.push({ creditmemo_id: Number(cm.creditmemo_id), credit_no: cm.credit_no, amount: take });
            need = round2(need - take);
          }
        }
      }
      const sum = round2(seeded.reduce((s, it) => s + Number(it.amount || 0), 0));
      onChange({
        mode: 'use',
        allocation: 'manual',
        requested_amount: sum,
        items: seeded,
      });
    } else {
      const currentAmt = preview.appliedAmount > 0 ? preview.appliedAmount : (preview.maxApplicable || preview.totalAvailable);
      onChange({
        mode: 'use',
        allocation: 'auto',
        requested_amount: round2(currentAmt),
        items: [],
      });
    }
  };

  const toggleManualCm = (cm: AvailableCreditRow, checked: boolean) => {
    if (readOnly) return;
    const cmId = Number(cm.creditmemo_id);
    const others = (plan.items || []).filter((x) => Number(x.creditmemo_id) !== cmId);
    let nextItems = others;
    if (checked) {
      const usedOther = others.reduce((s, x) => s + Number(x.amount || 0), 0);
      const room = orderTotal > 0 ? Math.max(0, round2(orderTotal - usedOther)) : Number(cm.remaining_credit || 0);
      const take = round2(Math.min(Number(cm.remaining_credit || 0), room > 0 ? room : Number(cm.remaining_credit || 0)));
      nextItems = [...others, { creditmemo_id: cmId, credit_no: cm.credit_no, amount: take }];
    }
    const sum = round2(nextItems.reduce((s, x) => s + Number(x.amount || 0), 0));
    onChange({
      mode: 'use',
      allocation: 'manual',
      requested_amount: sum,
      items: nextItems,
    });
  };

  const setManualCmAmt = (cm: AvailableCreditRow, rawVal: string) => {
    if (readOnly) return;
    const cmId = Number(cm.creditmemo_id);
    const val = Math.max(0, Math.min(Number(cm.remaining_credit || 0), parseFloat(rawVal) || 0));
    const others = (plan.items || []).filter((x) => Number(x.creditmemo_id) !== cmId);
    const nextItems = val > 0 ? [...others, { creditmemo_id: cmId, credit_no: cm.credit_no, amount: round2(val) }] : others;
    const sum = round2(nextItems.reduce((s, x) => s + Number(x.amount || 0), 0));
    onChange({
      mode: 'use',
      allocation: 'manual',
      requested_amount: sum,
      items: nextItems,
    });
  };

  if (credits.length === 0 && plan.mode !== 'use') {
    return null;
  }

  return (
    <div
      className={`rounded-xl border border-amber-300/80 dark:border-amber-700/60 bg-amber-50/70 dark:bg-amber-950/25 ${
        compact ? 'p-3 space-y-2.5' : 'p-4 space-y-3'
      }`}
    >
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div className="flex items-center gap-2 text-sm font-semibold text-amber-950 dark:text-amber-200">
          <Wallet className="w-4 h-4 text-amber-600 dark:text-amber-400 shrink-0" />
          <span>
            Available Store Credit: <strong>{fmtMoney(preview.totalAvailable)}</strong>{' '}
            <span className="font-normal opacity-80">
              ({credits.length} open Credit Memo{credits.length === 1 ? '' : 's'})
            </span>
          </span>
        </div>

        <div className="flex flex-wrap gap-1.5 text-xs">
          {credits.map((cm) => (
            <span
              key={cm.creditmemo_id}
              className="px-2 py-0.5 rounded-md bg-white/90 dark:bg-slate-800 border border-amber-200 dark:border-amber-800/70 text-slate-700 dark:text-slate-200 font-medium"
              title={`${cm.reason || 'Credit Memo'}${cm.date ? ` · ${cm.date}` : ''}`}
            >
              {cm.credit_no}: <strong>{fmtMoney(cm.remaining_credit)}</strong>
            </span>
          ))}
        </div>
      </div>

      {reservations.length > 0 && (
        <div className="flex items-start gap-2 text-xs rounded-lg bg-white/80 dark:bg-slate-900/70 border border-amber-200 dark:border-amber-800/60 px-3 py-2 text-amber-900 dark:text-amber-300">
          <AlertTriangle className="w-3.5 h-3.5 shrink-0 mt-0.5 text-amber-600" />
          <span>
            Soft notice: {fmtMoney(totalReservedElsewhere)} is already requested on open Sales Order(s){' '}
            {reservations.map((r) => `${r.so_code} (${fmtMoney(r.planned_credit_amount)})`).join(', ')}. Live credit balance is verified at Invoice conversion.
          </span>
        </div>
      )}

      {modeVariant === 'so' && (
        <div className="space-y-1.5">
          <div className="text-xs font-semibold text-slate-700 dark:text-slate-300">
            Does the customer want to apply their Credit Memo(s) to this Sales Order?
          </div>
          <div className="grid grid-cols-1 sm:grid-cols-3 gap-2">
            {[
              {
                key: 'use' as SoCreditMode,
                title: 'Use Store Credit',
                sub: 'Apply full or partial CM upon invoicing',
              },
              {
                key: 'none' as SoCreditMode,
                title: 'No, Save Credit for Later',
                sub: 'Customer prefers not to use CM on this order',
              },
              {
                key: 'decide_later' as SoCreditMode,
                title: 'Decide at Invoicing',
                sub: 'Leave choice open until conversion',
              },
            ].map((opt) => {
              const active = plan.mode === opt.key;
              return (
                <button
                  key={opt.key}
                  type="button"
                  disabled={readOnly}
                  onClick={() => setMode(opt.key)}
                  className={`text-left rounded-lg border px-3 py-2 transition-all ${
                    active
                      ? opt.key === 'use'
                        ? 'border-emerald-500 bg-emerald-50 dark:bg-emerald-950/50 text-emerald-950 dark:text-emerald-100 ring-2 ring-emerald-500/20'
                        : 'border-indigo-500 bg-indigo-50 dark:bg-indigo-950/50 text-indigo-950 dark:text-indigo-100 ring-2 ring-indigo-500/20'
                      : 'border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-900 text-slate-700 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-slate-800/70'
                  } ${readOnly ? 'opacity-75 cursor-not-allowed' : 'cursor-pointer'}`}
                >
                  <div className="text-xs font-bold flex items-center gap-1.5">
                    {active && <CheckCircle2 className="w-3.5 h-3.5 shrink-0" />}
                    <span>{opt.title}</span>
                  </div>
                  <div className="text-[11px] opacity-75 mt-0.5">{opt.sub}</div>
                </button>
              );
            })}
          </div>
        </div>
      )}

      {plan.mode === 'use' && credits.length > 0 && (
        <div className="rounded-lg border border-emerald-200 dark:border-emerald-800/70 bg-white dark:bg-slate-900 p-3 space-y-3">
          <div className="flex flex-wrap items-center justify-between gap-2">
            <div className="inline-flex rounded-lg border border-slate-200 dark:border-slate-700 p-0.5 bg-slate-100 dark:bg-slate-800 text-xs">
              <button
                type="button"
                disabled={readOnly}
                onClick={() => setAllocation('auto')}
                className={`px-2.5 py-1 rounded-md font-semibold flex items-center gap-1 transition-colors ${
                  plan.allocation !== 'manual'
                    ? 'bg-white dark:bg-slate-900 text-slate-900 dark:text-white shadow-sm'
                    : 'text-slate-600 dark:text-slate-300'
                }`}
              >
                <Layers className="w-3.5 h-3.5" />
                <span>Combined Total (Oldest First)</span>
              </button>
              <button
                type="button"
                disabled={readOnly}
                onClick={() => setAllocation('manual')}
                className={`px-2.5 py-1 rounded-md font-semibold flex items-center gap-1 transition-colors ${
                  plan.allocation === 'manual'
                    ? 'bg-white dark:bg-slate-900 text-slate-900 dark:text-white shadow-sm'
                    : 'text-slate-600 dark:text-slate-300'
                }`}
              >
                <ListChecks className="w-3.5 h-3.5" />
                <span>Pick Specific CM(s)</span>
              </button>
            </div>

            {plan.allocation !== 'manual' && !readOnly && (
              <div className="flex flex-wrap items-center gap-1.5">
                <button
                  type="button"
                  onClick={() =>
                    onChange({
                      ...plan,
                      mode: 'use',
                      allocation: 'auto',
                      requested_amount: round2(preview.maxApplicable || preview.totalAvailable),
                      items: [],
                    })
                  }
                  className="cust-btn cust-btn--secondary cust-btn--sm"
                >
                  <Coins />
                  <span>Use Max ({fmtMoney(preview.maxApplicable || preview.totalAvailable)})</span>
                </button>
              </div>
            )}
          </div>

          {plan.allocation !== 'manual' ? (
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 items-end">
              <div>
                <label className="cust-label">
                  Amount of Store Credit to Use (Max: {fmtMoney(preview.maxApplicable || preview.totalAvailable)})
                </label>
                <input
                  type="number"
                  disabled={readOnly}
                  step="0.01"
                  min="0"
                  max={preview.maxApplicable || preview.totalAvailable}
                  value={plan.requested_amount || ''}
                  onChange={(e) => {
                    const num = parseFloat(e.target.value);
                    const cap = preview.maxApplicable || preview.totalAvailable;
                    const clamped = Number.isFinite(num) ? round2(Math.max(0, Math.min(cap, num))) : 0;
                    onChange({
                      ...plan,
                      mode: 'use',
                      allocation: 'auto',
                      requested_amount: clamped,
                      items: [],
                    });
                  }}
                  placeholder="Enter partial or full amount..."
                  className="cust-input"
                />
              </div>
              <div className="text-xs text-slate-600 dark:text-slate-400">
                Uses available Credit Memos automatically (oldest first) up to the amount entered. You can edit this later on the Invoice if the customer changes their mind.
              </div>
            </div>
          ) : (
            <div className="space-y-2">
              {credits.map((cm) => {
                const match = (plan.items || []).find((x) => Number(x.creditmemo_id) === Number(cm.creditmemo_id));
                const checked = Boolean(match);
                return (
                  <div
                    key={cm.creditmemo_id}
                    className={`flex flex-wrap items-center justify-between gap-3 rounded-lg border px-3 py-2 text-xs ${
                      checked
                        ? 'border-emerald-300 dark:border-emerald-700 bg-emerald-50/50 dark:bg-emerald-950/30'
                        : 'border-slate-200 dark:border-slate-700'
                    }`}
                  >
                    <label className="flex items-center gap-2 cursor-pointer font-medium text-slate-800 dark:text-slate-200">
                      <input
                        type="checkbox"
                        disabled={readOnly}
                        checked={checked}
                        onChange={(e) => toggleManualCm(cm, e.target.checked)}
                        className="w-4 h-4 rounded"
                      />
                      <span className="cust-no-chip cust-mono">{cm.credit_no}</span>
                      <span>Available: {fmtMoney(cm.remaining_credit)}</span>
                      {cm.reason && <span className="opacity-70">({cm.reason})</span>}
                    </label>
                    {checked && (
                      <div className="flex items-center gap-2">
                        <span className="text-slate-500 dark:text-slate-400">Use Amount:</span>
                        <input
                          type="number"
                          disabled={readOnly}
                          step="0.01"
                          min="0.01"
                          max={cm.remaining_credit}
                          value={match?.amount ?? ''}
                          onChange={(e) => setManualCmAmt(cm, e.target.value)}
                          className="cust-input cust-input--sm w-28 text-right"
                        />
                      </div>
                    )}
                  </div>
                );
              })}
            </div>
          )}

          <div className="grid grid-cols-2 sm:grid-cols-4 gap-2 pt-1 border-t border-slate-200 dark:border-slate-800 text-xs">
            <div className="rounded-md bg-slate-50 dark:bg-slate-800/60 px-2.5 py-1.5">
              <div className="text-[11px] text-slate-500 dark:text-slate-400">Order / Inv Total</div>
              <div className="font-bold text-slate-900 dark:text-white">{fmtMoney(orderTotal)}</div>
            </div>
            <div className="rounded-md bg-emerald-50 dark:bg-emerald-950/40 px-2.5 py-1.5">
              <div className="text-[11px] text-emerald-700 dark:text-emerald-300">Credit to Apply</div>
              <div className="font-bold text-emerald-700 dark:text-emerald-300">-{fmtMoney(preview.appliedAmount)}</div>
            </div>
            <div className="rounded-md bg-indigo-50 dark:bg-indigo-950/40 px-2.5 py-1.5">
              <div className="text-[11px] text-indigo-700 dark:text-indigo-300">Est. Balance Due</div>
              <div className="font-bold text-indigo-700 dark:text-indigo-300">{fmtMoney(preview.estimatedBalanceDue)}</div>
            </div>
            <div className="rounded-md bg-amber-50 dark:bg-amber-950/40 px-2.5 py-1.5">
              <div className="text-[11px] text-amber-800 dark:text-amber-300">CM Credit Left After</div>
              <div className="font-bold text-amber-800 dark:text-amber-300">{fmtMoney(preview.remainingCreditAfter)}</div>
            </div>
          </div>
        </div>
      )}
    </div>
  );
};

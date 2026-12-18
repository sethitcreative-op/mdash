import React, { useEffect, useState } from 'react';
import { CheckCircle2, ShieldCheck } from 'lucide-react';
import { Modal } from '../../../components/Modal';
import { useToast } from '../../../context/ToastContext';
import { paymentService } from '../../../services';
import type { CardValidatorConfig } from '../../../types';
import { triggerPaymentGateLockEvent } from '../PaymentSecurityGate';

interface CardValidatorSettingsModalProps {
  open: boolean;
  onClose: () => void;
}

export const CardValidatorSettingsModal: React.FC<CardValidatorSettingsModalProps> = ({
  open,
  onClose,
}) => {
  const { notify } = useToast();
  const [loading, setLoading] = useState(false);
  const [saving, setSaving] = useState(false);
  const [config, setConfig] = useState<CardValidatorConfig | null>(null);
  const [blockTestCards, setBlockTestCards] = useState(false);

  useEffect(() => {
    if (!open) return;
    setLoading(true);
    paymentService
      .getValidatorConfig()
      .then((res) => {
        if (res?.success && res.data) {
          setConfig(res.data);
          setBlockTestCards(Boolean(res.data.block_test_cards));
        }
      })
      .catch((err: any) => {
        if (err?.status === 423) {
          triggerPaymentGateLockEvent();
          return;
        }
        notify(err?.message || 'Unable to load Card Validator settings.', 'error');
      })
      .finally(() => setLoading(false));
  }, [open, notify]);

  const handleSave = async (e: React.FormEvent) => {
    e.preventDefault();
    setSaving(true);
    try {
      const res = await paymentService.saveValidatorConfig({
        block_test_cards: blockTestCards,
      });
      if (res?.success && res.data) {
        setConfig(res.data);
        notify(res.message || 'Card Validator policy saved.', 'success');
        onClose();
      }
    } catch (err: any) {
      if (err?.status === 423) {
        triggerPaymentGateLockEvent();
        return;
      }
      notify(err?.message || 'Unable to save Card Validator settings.', 'error');
    } finally {
      setSaving(false);
    }
  };

  return (
    <Modal
      open={open}
      onClose={onClose}
      title="Card Validator Policy"
      subtitle="Local open-source card validation rules across all credit card payment flows"
      icon={<ShieldCheck />}
      tone="indigo"
      size="md"
      footer={
        <>
          <button type="button" onClick={onClose} disabled={saving} className="cust-btn cust-btn--secondary">
            Cancel
          </button>
          <button
            type="submit"
            form="card-validator-cfg-form"
            disabled={saving || loading}
            className="cust-btn cust-btn--primary"
          >
            <CheckCircle2 />
            <span>{saving ? 'Saving...' : 'Save Validator Policy'}</span>
          </button>
        </>
      }
    >
      <form id="card-validator-cfg-form" onSubmit={handleSave} className="space-y-4">
        <div className="rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-900/50 p-3.5 space-y-2 text-xs">
          <div className="flex flex-wrap items-center justify-between gap-2">
            <span className="font-semibold text-slate-700 dark:text-slate-200 inline-flex items-center gap-1.5">
              <ShieldCheck className="w-4 h-4 text-emerald-500" />
              Engine Status
            </span>
            {loading ? (
              <span className="text-slate-500">Checking...</span>
            ) : (
              <span className="inline-flex items-center gap-1.5 rounded-full bg-emerald-50 dark:bg-emerald-950/50 border border-emerald-200 dark:border-emerald-800 px-2.5 py-0.5 font-bold text-emerald-700 dark:text-emerald-300">
                Active · Local Open-Source ({config?.engine === 'local' ? '$0 / Unlimited' : 'Ready'})
              </span>
            )}
          </div>
          <ul className="list-disc pl-4 space-y-1 text-[11px] text-slate-600 dark:text-slate-300">
            <li>Luhn Modulus-10 checksum verification (rejects typos &amp; invalid numbers)</li>
            <li>Card network IIN/BIN prefix &amp; valid length rules (Visa, Mastercard, Amex, Discover, Diners, JCB, UnionPay, Maestro)</li>
            <li>Expiration date verification (MM/YY, MM/YYYY, YYYY-MM) &amp; known processor test-card detection</li>
            <li>100% server-side in PHP — zero external API calls, no rate limits, and CVV is never stored or transmitted</li>
          </ul>
        </div>

        <div className="cust-modal-panel !mt-0 space-y-2.5">
          <div className="cust-modal-section-label !mb-1">Enforcement Policy</div>
          <label className="flex items-start gap-2.5 text-xs cursor-pointer text-slate-700 dark:text-slate-200">
            <input
              type="checkbox"
              checked={blockTestCards}
              onChange={(e) => setBlockTestCards(e.target.checked)}
              className="mt-0.5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
            />
            <span>
              <strong>Reject Known Processor Test Cards</strong>
              <span className="block text-[11px] text-slate-500 dark:text-slate-400">
                Block saving, importing, or charging published sandbox test numbers (e.g. 4111..., 4242..., 5555...). When unchecked, test cards display an amber warning badge instead.
              </span>
            </span>
          </label>
        </div>
      </form>
    </Modal>
  );
};

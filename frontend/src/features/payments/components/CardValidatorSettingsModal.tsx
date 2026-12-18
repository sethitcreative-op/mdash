import React, { useEffect, useState } from 'react';
import { CheckCircle2, Eye, EyeOff, KeyRound, ShieldCheck } from 'lucide-react';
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
  const [apiKeyInput, setApiKeyInput] = useState('');
  const [showKey, setShowKey] = useState(false);
  const [blockTestCards, setBlockTestCards] = useState(false);
  const [blockHighRisk, setBlockHighRisk] = useState(false);

  useEffect(() => {
    if (!open) return;
    setLoading(true);
    setApiKeyInput('');
    setShowKey(false);
    paymentService
      .getValidatorConfig()
      .then((res) => {
        if (res?.success && res.data) {
          setConfig(res.data);
          setBlockTestCards(Boolean(res.data.block_test_cards));
          setBlockHighRisk(Boolean(res.data.block_high_risk));
        }
      })
      .catch((err: any) => {
        if (err?.status === 423) {
          triggerPaymentGateLockEvent();
          return;
        }
        notify(err?.message || 'Unable to load Card Validator configuration.', 'error');
      })
      .finally(() => setLoading(false));
  }, [open, notify]);

  const handleSave = async (e: React.FormEvent) => {
    e.preventDefault();
    setSaving(true);
    try {
      const payload: {
        api_key?: string;
        block_test_cards: boolean;
        block_high_risk: boolean;
      } = {
        block_test_cards: blockTestCards,
        block_high_risk: blockHighRisk,
      };
      if (apiKeyInput.trim() !== '') {
        payload.api_key = apiKeyInput.trim();
      }
      const res = await paymentService.saveValidatorConfig(payload);
      if (res?.success && res.data) {
        setConfig(res.data);
        setApiKeyInput('');
        notify(res.message || 'Card Validator settings saved.', 'success');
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

  const handleClearDbKey = async () => {
    setSaving(true);
    try {
      const res = await paymentService.saveValidatorConfig({ api_key: '' });
      if (res?.success && res.data) {
        setConfig(res.data);
        setApiKeyInput('');
        notify('Database API key override cleared.', 'info');
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to clear API key override.', 'error');
    } finally {
      setSaving(false);
    }
  };

  return (
    <Modal
      open={open}
      onClose={onClose}
      title="Card Validator API Configuration"
      subtitle="APIVerve Card Validator key and validation policies for all credit card payment flows"
      icon={<KeyRound />}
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
            <span>{saving ? 'Saving...' : 'Save Validator Settings'}</span>
          </button>
        </>
      }
    >
      <form id="card-validator-cfg-form" onSubmit={handleSave} className="space-y-4">
        <div className="rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-900/50 p-3.5 space-y-2 text-xs">
          <div className="flex flex-wrap items-center justify-between gap-2">
            <span className="font-semibold text-slate-700 dark:text-slate-200 inline-flex items-center gap-1.5">
              <ShieldCheck className="w-4 h-4 text-indigo-500" />
              Status
            </span>
            {loading ? (
              <span className="text-slate-500">Checking...</span>
            ) : config?.configured ? (
              <span className="inline-flex items-center gap-1.5 rounded-full bg-emerald-50 dark:bg-emerald-950/50 border border-emerald-200 dark:border-emerald-800 px-2.5 py-0.5 font-bold text-emerald-700 dark:text-emerald-300">
                Active ({config.source === 'database' ? 'Database Override' : 'Server config.php'})
              </span>
            ) : (
              <span className="inline-flex items-center gap-1.5 rounded-full bg-rose-50 dark:bg-rose-950/50 border border-rose-200 dark:border-rose-800 px-2.5 py-0.5 font-bold text-rose-700 dark:text-rose-300">
                Not Configured
              </span>
            )}
          </div>
          {config?.masked_key && (
            <div className="flex items-center justify-between gap-2 text-slate-600 dark:text-slate-300">
              <span>Current Key:</span>
              <span className="cust-mono font-semibold">{config.masked_key}</span>
            </div>
          )}
          <div className="flex items-center justify-between gap-2 text-slate-500 dark:text-slate-400">
            <span>Endpoint:</span>
            <span className="cust-mono text-[11px] truncate max-w-[280px]">{config?.endpoint || 'https://api.apiverve.com/v1/cardvalidator'}</span>
          </div>
        </div>

        <div>
          <label className="cust-label" htmlFor="cv-api-key">
            APIVerve Card Validator API Key
          </label>
          <div className="flex items-center gap-2">
            <div className="relative flex-1">
              <input
                id="cv-api-key"
                type={showKey ? 'text' : 'password'}
                value={apiKeyInput}
                onChange={(e) => setApiKeyInput(e.target.value)}
                placeholder={config?.configured ? 'Leave blank to keep current key, or paste new apv_... key' : 'Paste apv_... API key'}
                className="cust-input cust-mono pr-9"
              />
              <button
                type="button"
                onClick={() => setShowKey((v) => !v)}
                className="absolute right-2.5 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 dark:hover:text-slate-200"
                aria-label={showKey ? 'Hide API key' : 'Show API key'}
              >
                {showKey ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
              </button>
            </div>
            {config?.source === 'database' && (
              <button
                type="button"
                onClick={handleClearDbKey}
                disabled={saving}
                className="cust-btn cust-btn--secondary cust-btn--sm shrink-0"
                title="Remove database override and fall back to server config.php"
              >
                Use Server Config
              </button>
            )}
          </div>
          <p className="mt-1 text-[11px] text-slate-500 dark:text-slate-400">
            Validations run strictly server-side using <code className="cust-mono">x-api-key</code>. CVV is never transmitted.
          </p>
        </div>

        <div className="cust-modal-panel !mt-0 space-y-2.5">
          <div className="cust-modal-section-label !mb-1">Validation Enforcement Policies</div>
          <label className="flex items-start gap-2.5 text-xs cursor-pointer text-slate-700 dark:text-slate-200">
            <input
              type="checkbox"
              checked={blockTestCards}
              onChange={(e) => setBlockTestCards(e.target.checked)}
              className="mt-0.5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
            />
            <span>
              <strong>Reject Test Cards</strong>
              <span className="block text-[11px] text-slate-500 dark:text-slate-400">
                Block saving, importing, or charging known processor test card numbers (when disabled, test cards show a warning badge).
              </span>
            </span>
          </label>
          <label className="flex items-start gap-2.5 text-xs cursor-pointer text-slate-700 dark:text-slate-200">
            <input
              type="checkbox"
              checked={blockHighRisk}
              onChange={(e) => setBlockHighRisk(e.target.checked)}
              className="mt-0.5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
            />
            <span>
              <strong>Block High-Risk Cards</strong>
              <span className="block text-[11px] text-slate-500 dark:text-slate-400">
                Automatically reject cards flagged with <code className="cust-mono">riskLevel: high</code> by the validator.
              </span>
            </span>
          </label>
        </div>
      </form>
    </Modal>
  );
};

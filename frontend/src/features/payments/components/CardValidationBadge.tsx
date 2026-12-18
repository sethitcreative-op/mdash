import React from 'react';
import {
  AlertTriangle,
  CheckCircle2,
  RefreshCw,
  ShieldAlert,
  ShieldCheck,
  XCircle,
} from 'lucide-react';
import type { CardValidationResult } from '../../../types';

interface CardValidationPillProps {
  brand?: string | null;
  isValid?: boolean | null;
  isTest?: boolean;
  riskLevel?: string | null;
  cardType?: string | null;
}

/** Compact inline badge for tables and payment lists showing Card Validator status. */
export const CardValidationPill: React.FC<CardValidationPillProps> = ({
  brand,
  isValid,
  isTest,
  riskLevel,
  cardType,
}) => {
  if (isValid === null || isValid === undefined) {
    if (!brand) return null;
  }

  const riskNorm = String(riskLevel || '').toLowerCase();
  const isHighRisk = riskNorm === 'high';
  const invalid = isValid === false;

  const toneClass = invalid
    ? 'bg-rose-50 text-rose-700 border-rose-200 dark:bg-rose-950/50 dark:text-rose-300 dark:border-rose-800/70'
    : isHighRisk || isTest
      ? 'bg-amber-50 text-amber-800 border-amber-200 dark:bg-amber-950/50 dark:text-amber-300 dark:border-amber-800/70'
      : 'bg-emerald-50 text-emerald-700 border-emerald-200 dark:bg-emerald-950/50 dark:text-emerald-300 dark:border-emerald-800/70';

  const Icon = invalid ? XCircle : isHighRisk || isTest ? AlertTriangle : ShieldCheck;
  const parts = [brand || (invalid ? 'Invalid Card' : 'Verified')];
  if (cardType) parts.push(cardType);
  if (isTest) parts.push('Test Card');
  else if (isHighRisk) parts.push('High Risk');

  return (
    <span
      className={`inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-[10px] font-bold tracking-tight ${toneClass}`}
      title={
        invalid
          ? 'Card failed validation'
          : `Card Validator: ${parts.join(' · ')}${riskNorm ? ` (Risk: ${riskNorm})` : ''}`
      }
    >
      <Icon className="w-3 h-3 shrink-0" />
      <span>{parts.join(' · ')}</span>
    </span>
  );
};

interface CardValidationCardProps {
  result: CardValidationResult | null;
  loading?: boolean;
  onRevalidate?: () => void;
  revalidateLabel?: string;
  compact?: boolean;
}

/** Detailed Card Validator summary box for forms, Manual Auth, and Payment Vault. */
export const CardValidationCard: React.FC<CardValidationCardProps> = ({
  result,
  loading = false,
  onRevalidate,
  revalidateLabel = 'Validate Card',
  compact = false,
}) => {
  if (!result && !loading) {
    return null;
  }

  if (loading && !result) {
    return (
      <div className="rounded-xl border border-indigo-200 dark:border-indigo-800/60 bg-indigo-50/70 dark:bg-indigo-950/30 px-3.5 py-2.5 text-xs text-indigo-700 dark:text-indigo-200 flex items-center gap-2">
        <RefreshCw className="w-3.5 h-3.5 animate-spin shrink-0" />
        <span>Validating card number...</span>
      </div>
    );
  }

  if (!result) return null;

  const isInvalid = !result.is_valid || result.expired === true || result.expiry_valid === false;
  const riskNorm = String(result.risk_level || '').toLowerCase();
  const hasCaution = !isInvalid && (Boolean(result.is_test_card) || riskNorm === 'high' || riskNorm === 'medium');

  const containerCls = isInvalid
    ? 'border-rose-200 dark:border-rose-800/70 bg-rose-50/80 dark:bg-rose-950/30 text-rose-900 dark:text-rose-100'
    : hasCaution
      ? 'border-amber-200 dark:border-amber-800/70 bg-amber-50/80 dark:bg-amber-950/30 text-amber-900 dark:text-amber-100'
      : 'border-emerald-200 dark:border-emerald-800/70 bg-emerald-50/75 dark:bg-emerald-950/30 text-emerald-900 dark:text-emerald-100';

  const statusText = !result.is_valid
    ? (result.error || 'Invalid card number')
    : result.expired === true || result.expiry_valid === false
      ? 'Card expiration is invalid or expired'
      : result.is_test_card
        ? 'Valid Luhn format — Test card detected'
        : 'Card validated (Luhn + Network Check)';

  const brandParts = [result.brand, result.card_type, result.level].filter(Boolean);
  const issuerText = [result.issuer_name, result.issuer_country_code || result.issuer_country]
    .filter(Boolean)
    .join(' · ');

  return (
    <div className={`rounded-xl border px-3.5 py-2.5 text-xs space-y-1.5 ${containerCls}`}>
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div className="flex items-center gap-1.5 font-bold">
          {isInvalid ? (
            <ShieldAlert className="w-4 h-4 text-rose-600 dark:text-rose-400 shrink-0" />
          ) : hasCaution ? (
            <AlertTriangle className="w-4 h-4 text-amber-600 dark:text-amber-400 shrink-0" />
          ) : (
            <CheckCircle2 className="w-4 h-4 text-emerald-600 dark:text-emerald-400 shrink-0" />
          )}
          <span>{statusText}</span>
        </div>

        <div className="flex items-center gap-1.5 flex-wrap">
          {brandParts.length > 0 && (
            <span className="rounded-md bg-white/80 dark:bg-slate-900/70 border border-current/15 px-2 py-0.5 text-[11px] font-semibold">
              {brandParts.join(' · ')}
            </span>
          )}
          {result.code_name && result.code_size && (
            <span className="rounded-md bg-white/80 dark:bg-slate-900/70 border border-current/15 px-2 py-0.5 text-[11px] font-semibold">
              {result.code_name} ({result.code_size})
            </span>
          )}
          {riskNorm && result.risk_score !== null && result.risk_score !== undefined && (
            <span className="rounded-md bg-white/80 dark:bg-slate-900/70 border border-current/15 px-2 py-0.5 text-[11px] font-semibold uppercase">
              Risk: {riskNorm} ({result.risk_score})
            </span>
          )}
          {onRevalidate && (
            <button
              type="button"
              onClick={onRevalidate}
              disabled={loading}
              className="inline-flex items-center gap-1 rounded-md bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 px-2 py-0.5 text-[11px] font-semibold text-slate-700 dark:text-slate-200 hover:bg-slate-100 dark:hover:bg-slate-800 transition-colors"
            >
              <RefreshCw className={`w-3 h-3 ${loading ? 'animate-spin' : ''}`} />
              <span>{loading ? 'Checking...' : revalidateLabel}</span>
            </button>
          )}
        </div>
      </div>

      {!compact && (issuerText || result.bin || result.last4 || result.expiry_valid !== null && result.expiry_valid !== undefined) && (
        <div className="flex flex-wrap items-center gap-x-3 gap-y-1 text-[11px] opacity-90">
          {issuerText && (
            <span>
              <strong>Issuer:</strong> {issuerText}
            </span>
          )}
          {result.bin && (
            <span className="cust-mono">
              <strong>BIN:</strong> {result.bin}
            </span>
          )}
          {result.last4 && (
            <span className="cust-mono">
              <strong>Last 4:</strong> •••• {result.last4}
            </span>
          )}
          {result.expiry_valid !== null && result.expiry_valid !== undefined && (
            <span>
              <strong>Expiry:</strong> {result.expired ? 'Expired' : result.expiry_valid ? 'Valid' : 'Invalid'}
            </span>
          )}
          {result.is_prepaid && <span>· Prepaid</span>}
          {result.is_commercial && <span>· Commercial</span>}
        </div>
      )}
    </div>
  );
};

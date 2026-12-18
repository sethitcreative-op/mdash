import React from 'react';
import { CreditCard, Landmark, Wallet } from 'lucide-react';
import type { CardValidationResult, PaymentRow } from '../../types';

export const BULK_STEPS: ReadonlyArray<{ step: 1 | 2 | 3 | 4; label: string }> = [
  { step: 1, label: 'Send OTP' },
  { step: 2, label: 'Verify OTP' },
  { step: 3, label: 'Account' },
  { step: 4, label: 'Reset' },
];

export const PAYMENT_MOP_OPTIONS = [
  'CREDIT CARD',
  'ACH',
  'CHEQUE',
  'ACH CHEQUE',
  'COD',
] as const;

export const PAYMENT_TERMS_OPTIONS = [
  'NET 30',
  'NET 15',
  'NET 10',
  'NET 7',
  'NET 60',
  'AUTOPAY ON DUE',
  'AUTOPAY COD',
  'CC',
  'ACH',
  'COD',
  'PREPAID',
] as const;

export const PAYMENT_STATUS_OPTIONS = [
  'AVAILABLE',
  'ON-HOLD',
  'TEMPORARY',
  'ONE-TIME PAYMENT',
  'CANCELLED',
  'EXPIRED',
  'DECLINED',
  'INACTIVE',
] as const;

/** Build two-letter uppercase initials for avatar chips. */
export function getInitials(name?: string, fallback = '?'): string {
  const parts = String(name || '')
    .trim()
    .split(/\s+/)
    .filter(Boolean);
  if (!parts.length) return fallback;
  if (parts.length === 1) return parts[0].slice(0, 2).toUpperCase();
  return (parts[0][0] + parts[1][0]).toUpperCase();
}

/** Resolve badge styling and icon for a payment method label. */
export function getMopMeta(mopRaw?: string): { variant: 'ach' | 'cc' | 'neutral'; icon: React.ReactNode } {
  const upper = String(mopRaw || '').trim().toUpperCase();
  if (upper === 'ACH' || upper.includes('ACH')) {
    return { variant: 'ach', icon: <Landmark aria-hidden="true" /> };
  }
  if (upper === 'CREDIT CARD') {
    return { variant: 'cc', icon: <CreditCard aria-hidden="true" /> };
  }
  return { variant: 'neutral', icon: <Wallet aria-hidden="true" /> };
}

/** Format raw digits into groups of 4 (e.g. "4111 1111 1111 1111", up to 19 digits). */
export function formatCardNumberGroups(raw: string): string {
  const digits = String(raw || '').replace(/\D+/g, '').slice(0, 19);
  return digits.replace(/(\d{4})(?=\d)/g, '$1 ');
}

/** Format numeric input into MM/YY (digits only, auto-inserts slash). */
export function formatExpMmYyInput(raw: string): string {
  const digits = String(raw || '').replace(/\D+/g, '').slice(0, 4);
  if (digits.length <= 2) return digits;
  return `${digits.slice(0, 2)}/${digits.slice(2)}`;
}

/** Convert YYYY-MM (or YYYY-MM-DD / MM/YYYY / MM/YY) to MM/YY for display/editing. */
export function ymToMmYy(raw?: string | null): string {
  const s = String(raw || '').trim();
  if (!s) return '';
  let m = s.match(/^(\d{4})-(\d{2})(?:-\d{2})?$/);
  if (m) return `${m[2]}/${m[1].slice(-2)}`;
  m = s.match(/^(\d{1,2})\/(\d{4})$/);
  if (m) return `${m[1].padStart(2, '0')}/${m[2].slice(-2)}`;
  m = s.match(/^(\d{1,2})\/(\d{2})$/);
  if (m) return `${m[1].padStart(2, '0')}/${m[2]}`;
  return s;
}

/** Parse MM/YY or YYYY-MM into { ym, month, year } or null if malformed. */
export function parseExpirationMmYy(raw: string): { ym: string; month: number; year: number } | null {
  const s = String(raw || '').trim();
  let month = 0;
  let year = 0;

  let m = s.match(/^(0[1-9]|1[0-2])\/(\d{2})$/);
  if (m) {
    month = Number(m[1]);
    year = 2000 + Number(m[2]);
  } else {
    m = s.match(/^(\d{4})-(0[1-9]|1[0-2])(?:-\d{2})?$/);
    if (m) {
      year = Number(m[1]);
      month = Number(m[2]);
    } else {
      m = s.match(/^(0[1-9]|1[0-2])\/(\d{4})$/);
      if (m) {
        month = Number(m[1]);
        year = Number(m[2]);
      }
    }
  }

  if (!month || !year || month < 1 || month > 12) return null;
  return { ym: `${year}-${String(month).padStart(2, '0')}`, month, year };
}

/** Check whether a parsed expiration (year, month) is strictly in the past (America/New_York). */
export function isExpirationInPast(year: number, month: number): boolean {
  const nowParts = new Intl.DateTimeFormat('en-US', {
    timeZone: 'America/New_York',
    year: 'numeric',
    month: 'numeric',
  }).formatToParts(new Date());
  const curY = Number(nowParts.find((p) => p.type === 'year')?.value || new Date().getFullYear());
  const curM = Number(nowParts.find((p) => p.type === 'month')?.value || new Date().getMonth() + 1);
  return year < curY || (year === curY && month < curM);
}

/** Validate 9-digit US ABA routing number checksum. */
export function isValidAbaRouting(raw: string): boolean {
  const d = String(raw || '').replace(/\D+/g, '');
  if (d.length !== 9) return false;
  const nums = d.split('').map(Number);
  const sum =
    3 * (nums[0] + nums[3] + nums[6]) +
    7 * (nums[1] + nums[4] + nums[7]) +
    (nums[2] + nums[5] + nums[8]);
  return sum > 0 && sum % 10 === 0;
}

/** Built-in US ABA routing directory for major banks (supports instant auto-fill with manual fallback). */
const COMMON_ABA_BANKS: Record<string, string> = {
  // JPMorgan Chase
  '021000021': 'JPMORGAN CHASE BANK',
  '021202337': 'JPMORGAN CHASE BANK',
  '028000024': 'JPMORGAN CHASE BANK',
  '044000037': 'JPMORGAN CHASE BANK',
  '065400137': 'JPMORGAN CHASE BANK',
  '071000013': 'JPMORGAN CHASE BANK',
  '072000326': 'JPMORGAN CHASE BANK',
  '074000010': 'JPMORGAN CHASE BANK',
  '083000137': 'JPMORGAN CHASE BANK',
  '102001017': 'JPMORGAN CHASE BANK',
  '103000648': 'JPMORGAN CHASE BANK',
  '111000614': 'JPMORGAN CHASE BANK',
  '122100024': 'JPMORGAN CHASE BANK',
  '124001545': 'JPMORGAN CHASE BANK',
  '267084131': 'JPMORGAN CHASE BANK',
  '322271627': 'JPMORGAN CHASE BANK',
  '325070760': 'JPMORGAN CHASE BANK',
  // Bank of America
  '011000138': 'BANK OF AMERICA',
  '011200365': 'BANK OF AMERICA',
  '011500010': 'BANK OF AMERICA',
  '011900254': 'BANK OF AMERICA',
  '021000322': 'BANK OF AMERICA',
  '021200339': 'BANK OF AMERICA',
  '026009593': 'BANK OF AMERICA',
  '031202084': 'BANK OF AMERICA',
  '051000017': 'BANK OF AMERICA',
  '052001633': 'BANK OF AMERICA',
  '053000196': 'BANK OF AMERICA',
  '053904483': 'BANK OF AMERICA',
  '054001204': 'BANK OF AMERICA',
  '061000052': 'BANK OF AMERICA',
  '063100277': 'BANK OF AMERICA',
  '071000039': 'BANK OF AMERICA',
  '081000032': 'BANK OF AMERICA',
  '111000025': 'BANK OF AMERICA',
  '121000358': 'BANK OF AMERICA',
  '122101706': 'BANK OF AMERICA',
  '123000848': 'BANK OF AMERICA',
  '125000024': 'BANK OF AMERICA',
  // Wells Fargo
  '021000248': 'WELLS FARGO BANK',
  '021200025': 'WELLS FARGO BANK',
  '031000503': 'WELLS FARGO BANK',
  '041215537': 'WELLS FARGO BANK',
  '051400549': 'WELLS FARGO BANK',
  '053000219': 'WELLS FARGO BANK',
  '061000227': 'WELLS FARGO BANK',
  '062000080': 'WELLS FARGO BANK',
  '063107513': 'WELLS FARGO BANK',
  '071101307': 'WELLS FARGO BANK',
  '073000228': 'WELLS FARGO BANK',
  '075911988': 'WELLS FARGO BANK',
  '091000019': 'WELLS FARGO BANK',
  '102000076': 'WELLS FARGO BANK',
  '107002192': 'WELLS FARGO BANK',
  '111900659': 'WELLS FARGO BANK',
  '121000248': 'WELLS FARGO BANK',
  '121042882': 'WELLS FARGO BANK',
  '122105278': 'WELLS FARGO BANK',
  '124002971': 'WELLS FARGO BANK',
  '125008547': 'WELLS FARGO BANK',
  // Citibank
  '021000089': 'CITIBANK',
  '021272655': 'CITIBANK',
  '031100209': 'CITIBANK',
  '052002166': 'CITIBANK',
  '071004200': 'CITIBANK',
  '122233645': 'CITIBANK',
  '254070116': 'CITIBANK',
  '266086554': 'CITIBANK',
  '271070801': 'CITIBANK',
  '321171184': 'CITIBANK',
  '322271724': 'CITIBANK',
  // U.S. Bank
  '042000013': 'U.S. BANK',
  '071904779': 'U.S. BANK',
  '075000022': 'U.S. BANK',
  '081000210': 'U.S. BANK',
  '091000022': 'U.S. BANK',
  '102000021': 'U.S. BANK',
  '121122676': 'U.S. BANK',
  '122105155': 'U.S. BANK',
  '122235821': 'U.S. BANK',
  '123000220': 'U.S. BANK',
  '125000105': 'U.S. BANK',
  // PNC Bank
  '021200083': 'PNC BANK',
  '031000053': 'PNC BANK',
  '031207607': 'PNC BANK',
  '041000124': 'PNC BANK',
  '043000096': 'PNC BANK',
  '054000030': 'PNC BANK',
  '063092110': 'PNC BANK',
  '071921891': 'PNC BANK',
  '083000108': 'PNC BANK',
  '267084199': 'PNC BANK',
  // TD Bank
  '011103093': 'TD BANK',
  '011200608': 'TD BANK',
  '011400071': 'TD BANK',
  '011600033': 'TD BANK',
  '021101108': 'TD BANK',
  '026013673': 'TD BANK',
  '031101266': 'TD BANK',
  '031201360': 'TD BANK',
  '036001808': 'TD BANK',
  '054001725': 'TD BANK',
  '067014822': 'TD BANK',
  // Capital One
  '031176110': 'CAPITAL ONE',
  '051405515': 'CAPITAL ONE',
  '055002707': 'CAPITAL ONE',
  '056073502': 'CAPITAL ONE',
  '065000090': 'CAPITAL ONE',
  '111901014': 'CAPITAL ONE',
  // Truist (BB&T / SunTrust)
  '051000033': 'TRUIST BANK',
  '052201465': 'TRUIST BANK',
  '053101121': 'TRUIST BANK',
  '055002299': 'TRUIST BANK',
  '061000104': 'TRUIST BANK',
  '063102152': 'TRUIST BANK',
  // Regions / Fifth Third / Huntington / Citizens / KeyBank / M&T / BMO
  '062000019': 'REGIONS BANK',
  '062005690': 'REGIONS BANK',
  '063104668': 'REGIONS BANK',
  '064000017': 'REGIONS BANK',
  '042000314': 'FIFTH THIRD BANK',
  '071923909': 'FIFTH THIRD BANK',
  '072400052': 'FIFTH THIRD BANK',
  '044000024': 'HUNTINGTON NATIONAL BANK',
  '072403473': 'HUNTINGTON NATIONAL BANK',
  '011500120': 'CITIZENS BANK',
  '036076150': 'CITIZENS BANK',
  '041001039': 'KEYBANK',
  '021300077': 'KEYBANK',
  '022000046': 'M&T BANK',
  '052000113': 'M&T BANK',
  '071000288': 'BMO BANK',
  '075000051': 'BMO BANK',
  // Online / National / Business Banks
  '124003116': 'ALLY BANK',
  '121202211': 'CHARLES SCHWAB BANK',
  '021001088': 'HSBC BANK USA',
  '121000374': 'CITY NATIONAL BANK',
  '122201696': 'EAST WEST BANK',
  '114000093': 'FROST BANK',
  '111000753': 'COMERICA BANK',
  '072000096': 'COMERICA BANK',
  '124000054': 'ZIONS BANK',
  '021201383': 'VALLEY NATIONAL BANK',
  '267090594': 'BANKUNITED',
  '021502011': 'POPULAR BANK',
  '084000026': 'FIRST HORIZON BANK',
  '011000028': 'SANTANDER BANK',
  '231372691': 'SANTANDER BANK',
  '021407912': 'FLAGSTAR BANK',
  '031100649': 'DISCOVER BANK',
  '124085066': 'AMERICAN EXPRESS NATIONAL BANK',
  '124303120': 'SOFI BANK',
  '021313103': 'MERCURY / CHOICE FINANCIAL',
  '091311229': 'BELL BANK',
  '103100195': 'UMB BANK',
  '101000695': 'UMB BANK',
  '081000605': 'COMMERCE BANK',
  '101000019': 'COMMERCE BANK',
  '211170101': 'WEBSTER BANK',
  '053100465': 'FIRST CITIZENS BANK',
};

/** Look up bank name from a 9-digit US ABA routing number if present in the built-in directory. */
export function lookupBankNameByRouting(rawRouting: string): string {
  const digits = String(rawRouting || '').replace(/\D+/g, '');
  if (!digits) return '';
  if (digits.length === 9 && COMMON_ABA_BANKS[digits]) {
    return COMMON_ABA_BANKS[digits];
  }
  // Handle common copy-paste where leading zero was dropped (8 digits)
  if (digits.length === 8) {
    const padded = `0${digits}`;
    if (COMMON_ABA_BANKS[padded]) {
      return COMMON_ABA_BANKS[padded];
    }
  }
  return '';
}

/** Instant client-side Luhn check (no API credits spent while typing). */
export function passesLuhnCheck(raw: string): boolean {
  const digits = String(raw || '').replace(/\D+/g, '');
  if (digits.length < 12 || digits.length > 19) return false;
  let sum = 0;
  let alt = false;
  for (let i = digits.length - 1; i >= 0; i--) {
    let n = Number(digits[i]);
    if (alt) {
      n *= 2;
      if (n > 9) n -= 9;
    }
    sum += n;
    alt = !alt;
  }
  return sum % 10 === 0;
}

/** Lightweight client-side card network hint while typing before server validation runs. */
export function detectCardBrandHint(raw: string): string {
  const d = String(raw || '').replace(/\D+/g, '');
  if (!d) return '';
  if (/^493698/.test(d)) return 'Maestro';
  if (/^4/.test(d)) return 'Visa';
  if (/^(?:5[1-5]|222[1-9]|22[3-9]\d|2[3-6]\d{2}|27[01]\d|2720)/.test(d)) return 'Mastercard';
  if (/^3[47]/.test(d)) return 'American Express';
  if (/^(?:6011|65|64[4-9])/.test(d)) return 'Discover';
  if (/^(?:2131|1800|35(?:2[89]|[3-8]\d))/.test(d)) return 'JCB';
  if (/^(?:30[0-5]|3[689])/.test(d)) return 'Diners Club';
  if (/^(?:62|81[0-7])/.test(d)) return 'UnionPay';
  if (/^220[0-4]/.test(d)) return 'Mir';
  if (/^(?:50|5[6-9]|6[37]|6)/.test(d)) return 'Maestro';
  return '';
}

/** Map stored PaymentRow validation columns into a CardValidationResult preview if available. */
export function paymentRowToValidationPreview(pay?: PaymentRow | null): CardValidationResult | null {
  if (!pay) return null;
  if (
    pay.card_is_valid === null ||
    pay.card_is_valid === undefined
  ) {
    if (!pay.card_validated_at && !pay.card_brand) return null;
  }
  return {
    is_valid: pay.card_is_valid !== false,
    brand: pay.card_brand || '',
    bin: pay.card_bin || '',
    last4: pay.customer_cc_last4 || '',
    is_test_card: Boolean(pay.card_is_test),
    risk_level: pay.card_risk_level || '',
    risk_score: pay.card_risk_score ?? null,
    issuer_name: pay.card_issuer || '',
    issuer_country_code: pay.card_country || '',
    card_type: pay.card_type || '',
    level: pay.card_level || '',
    validated_at: pay.card_validated_at || undefined,
  };
}

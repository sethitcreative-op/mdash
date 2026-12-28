export function fmtMoney(val: unknown): string {
  const num = Number(val ?? 0);
  const clean = Number.isFinite(num) ? num : 0;
  return (clean < 0 ? '-$' : '$') + Math.abs(clean).toLocaleString('en-US', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  });
}

export function fmtDate(val: string | null | undefined): string {
  if (!val || val === '0000-00-00') return '—';
  return String(val).slice(0, 10);
}

function easternParts(): { year: string; month: string; day: string } {
  const parts = new Intl.DateTimeFormat('en-US', {
    timeZone: 'America/New_York',
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
  }).formatToParts(new Date());
  const pick = (type: string) => parts.find((p) => p.type === type)?.value || '';
  return {
    year: pick('year') || String(new Date().getFullYear()),
    month: pick('month') || String(new Date().getMonth() + 1).padStart(2, '0'),
    day: pick('day') || String(new Date().getDate()).padStart(2, '0'),
  };
}

export function todayYmd(): string {
  const { year, month, day } = easternParts();
  return `${year}-${month}-${day}`;
}

export function todayMdy(): string {
  const { year, month, day } = easternParts();
  return `${month}/${day}/${year}`;
}

export function currentMonthYm(): string {
  const { year, month } = easternParts();
  return `${year}-${month}`;
}

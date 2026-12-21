/**
 * Escape a CSV cell value and prefix leading spreadsheet formula characters
 * (=, +, -, @, tab, CR) so Excel / LibreOffice / Google Sheets treat it as literal text.
 */
export function csvCell(val: unknown): string {
  const raw = String(val ?? '');
  const trimmedLeading = raw.replace(/^[\x00\x0B]+/, '');
  const safe = /^[=+\-@\t\r]/.test(trimmedLeading) ? `'${raw}` : raw;
  if (/[",\n\r]/.test(safe)) {
    return `"${safe.replace(/"/g, '""')}"`;
  }
  return safe;
}

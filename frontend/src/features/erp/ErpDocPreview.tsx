import React from 'react';
import { Modal } from '../../components/Modal';
import { useCompanySettings } from '../../context/CompanySettingsContext';
import { fmtMoney } from '../../lib/format';
import type { ErpDocCustomization, ErpDocKind, ErpLineItem } from '../../types';

export interface ErpDocBlock {
  label: string;
  name: string;
  recipient?: string;
  address?: string;
}

export interface ErpDocPaymentTx {
  id: number;
  date: string;
  amount: number;
  method?: string;
  trans_number?: string;
  status?: string;
}

export interface ErpDocSheetProps {
  docType?: ErpDocKind;
  docTitle: string;
  docNumber: string;
  date: string;
  terms?: string;
  partyLabel?: string;
  partyName?: string;
  recipient?: string;
  address?: string;
  blocks?: ErpDocBlock[];
  refLabel?: string;
  refValue?: string;
  items: ErpLineItem[];
  subtotal: number;
  discRate: number;
  discAmt: number;
  total: number;
  totalDue?: number;
  amountDueLabel?: string;
  creditApplied?: number;
  plannedCredit?: number;
  amountPaid?: number;
  balanceDue?: number;
  paymentTransactions?: ErpDocPaymentTx[];
  creditIssued?: number;
  creditUsed?: number;
  creditRemaining?: number;
  note?: string;
  isPaid?: boolean;
  stampText?: string;
  custom?: Partial<ErpDocCustomization>;
}

export interface ErpDocPreviewProps extends ErpDocSheetProps {
  open: boolean;
  onClose: () => void;
}

function isDarkHexColor(hex: string): boolean {
  const m = /^#?([0-9a-fA-F]{6})$/.exec(hex.trim());
  if (!m) return false;
  const r = parseInt(m[1].slice(0, 2), 16);
  const g = parseInt(m[1].slice(2, 4), 16);
  const b = parseInt(m[1].slice(4, 6), 16);
  return 0.299 * r + 0.587 * g + 0.114 * b < 140;
}

const FONT_FAMILY_MAP: Record<string, string> = {
  Arial: 'Arial, Helvetica, sans-serif',
  Times: '"Times New Roman", Times, serif',
  Courier: '"Courier New", Courier, monospace',
};

const FONT_SIZE_MAP: Record<string, number> = {
  Small: 11,
  Medium: 12,
  Large: 13.5,
};

export const ErpDocumentSheet: React.FC<ErpDocSheetProps> = (p) => {
  const { settings: siteCompany } = useCompanySettings();
  const c = p.custom || {};
  const scheme = /^#[0-9a-fA-F]{6}$/.test(c.colorScheme || '') ? (c.colorScheme as string) : '#EEEEEE';
  const schemeFg = isDarkHexColor(scheme) ? '#FFFFFF' : '#111111';
  const fontColor = /^#[0-9a-fA-F]{6}$/.test(c.fontColor || '') ? (c.fontColor as string) : '#111111';
  const fontFamily = FONT_FAMILY_MAP[c.font || 'Arial'] || FONT_FAMILY_MAP.Arial;
  const basePx = FONT_SIZE_MAP[c.fontSize || 'Medium'] || 12;

  const logoPlacement = c.logoPlacement === 'Left' ? 'Left' : 'Above';
  const logoW = Math.max(40, Math.min(220, Number(c.logoWidth ?? 160)));
  const logoH = Math.max(30, Math.min(160, Number(c.logoHeight ?? 110)));

  const defaultCompanyName = (siteCompany.company_name || 'Medical General Products, LLC').trim();
  const defaultCompanyAddress =
    siteCompany.formatted_address ||
    '7211 Austin Street\nForest Hills NY 11375\nPhone : (888) 803-6975\nFax : (917) 512-6124\nWebsite : www.mgpwholesale.com';
  const defaultPaymentAddr = [
    defaultCompanyName,
    siteCompany.address_line1,
    siteCompany.address_line2,
    siteCompany.address_line3,
    [siteCompany.city, siteCompany.state, siteCompany.zip_code].filter(Boolean).join(', '),
  ]
    .filter(Boolean)
    .join('\n');
  const defaultFooterText =
    p.docType === 'cm'
      ? `Store Credit Memo issued by ${defaultPaymentAddr || defaultCompanyName}\nAvailable credit may be applied toward open or future invoices.`
      : `PLEASE SEND ALL PAYMENTS TO:\n${defaultPaymentAddr || defaultCompanyName}\n\nWe also accept Master Card, Visa, Discover and American Express.`;

  const showCompanyName = c.showCompanyName !== false;
  const showCompanyAddress = c.showCompanyAddress !== false;
  const companyName = (c.companyName || defaultCompanyName).trim();
  const companyAddress = c.companyAddress ?? defaultCompanyAddress;
  const showFooter = c.showFooter !== false;
  const footerText = c.footerText ?? defaultFooterText;

  const displayTitle = (c.docTitle || p.docTitle || 'DOCUMENT').trim();
  const showTerms = c.showTerms !== false && Boolean(p.terms);
  const showAmountDue = c.showAmountDue !== false;
  const showPaidStamp = c.showPaidStamp !== false && Boolean(p.isPaid);

  const colDescLabel = c.colDescLabel || 'Item name & description';
  const colUnitLabel = c.colUnitLabel || 'Unit';
  const showMeasureUnit = Boolean(c.showMeasurementUnit);
  const colQtyLabel = c.colQtyLabel || 'Qty.';
  const showQty = c.showQty !== false;
  const colPriceLabel = c.colPriceLabel || 'Unit price';
  const showUnitPrice = c.showUnitPrice !== false;
  const showProductNumber = c.showProductNumber !== false;
  const colAmountLabel = c.colAmountLabel || 'Amount';
  const globalDocNotes = (c.globalDocNotes || '').trim();

  const blocks: ErpDocBlock[] = p.blocks?.length
    ? p.blocks
    : [
        {
          label: p.partyLabel === 'Vendor' ? 'Vendor' : 'Billing address',
          name: p.partyName || '—',
          recipient: p.recipient,
          address: p.address,
        },
        ...(p.partyLabel !== 'Vendor'
          ? [{ label: 'Shipping address', name: p.partyName || '—', address: p.address }]
          : []),
      ];

  const rows = p.items.filter((it) => (it.description || '').trim() !== '');
  const lineAmt = (it: ErpLineItem) => {
    const qty = Math.max(0, Number(it.qty) || 0);
    const price = Math.max(0, Number(it.unit_price) || 0);
    const d = Math.min(100, Math.max(0, Number(it.discount_pct) || 0));
    return Math.round(qty * price * (1 - d / 100) * 100) / 100;
  };
  const colCount = 2 + (showMeasureUnit ? 1 : 0) + (showQty ? 1 : 0) + (showUnitPrice ? 1 : 0);
  const cleanDocNo = String(p.docNumber || '').replace(/^[#\s]+/, '');

  const isDefaultMgpCompany =
    /medical general/i.test(companyName) || /\bmgp\b/i.test(companyName);

  const logoSvg = siteCompany.has_custom_logo && siteCompany.logo_url ? (
    <img
      src={siteCompany.logo_url}
      alt={companyName}
      style={{
        maxWidth: logoW,
        maxHeight: logoH,
        width: 'auto',
        height: 'auto',
        objectFit: 'contain',
        display: 'block',
        flexShrink: 0,
      }}
    />
  ) : isDefaultMgpCompany ? (
    <svg
      width={logoW}
      height={logoH}
      viewBox="0 0 170 130"
      role="img"
      aria-label="MGP - Medical General Products"
      style={{ display: 'block', flexShrink: 0 }}
    >
      <path
        d="M52 8 C70 2 88 10 86 24 C80 20 70 22 64 32 L48 76 L36 76 L50 38 C40 52 30 66 22 80 L8 80 C22 58 34 34 52 8 Z"
        fill="#e31b23"
      />
      <path d="M78 24 C96 30 98 52 86 70 L74 100 L62 100 L76 64 C82 52 80 40 70 34 Z" fill="#e31b23" />
      <path d="M96 20 C108 24 118 18 124 6 C122 24 108 34 94 30 Z" fill="#e31b23" />
      <text x="8" y="116" fontFamily="Arial Black, Arial, sans-serif" fontWeight="900" fontSize="34" fill="#e31b23">
        MGP
      </text>
      <text x="8" y="127" fontFamily="Arial, sans-serif" fontSize="7" fill="#333">
        MEDICAL GENERAL PRODUCTS
      </text>
    </svg>
  ) : null;

  const companyBlock = (showCompanyName || (showCompanyAddress && companyAddress.trim())) && (
    <div>
      {showCompanyName && (
        <div style={{ fontSize: Math.round(basePx * 1.45), fontWeight: 700, marginBottom: 2 }}>{companyName}</div>
      )}
      {showCompanyAddress && companyAddress.trim() && (
        <div style={{ lineHeight: 1.45, whiteSpace: 'pre-line' }}>{companyAddress}</div>
      )}
    </div>
  );

  return (
      <div style={{ overflowX: 'auto', WebkitOverflowScrolling: 'touch', maxWidth: '100%' }}>
        <div
          style={{
            background: '#fff',
            color: fontColor,
            fontFamily,
            fontSize: basePx,
            padding: '28px 34px',
            maxWidth: 780,
            minWidth: 520,
            margin: '0 auto',
            boxShadow: '0 2px 12px rgba(0,0,0,.35)',
            position: 'relative',
          }}
        >
          <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'flex-start', flexWrap: 'wrap', gap: 16, position: 'relative' }}>
        <div style={{ display: 'flex', gap: 14, alignItems: 'flex-start', flex: 1, minWidth: 0 }}>
          {logoSvg}
          {logoPlacement === 'Left' && <div style={{ paddingTop: 2 }}>{companyBlock}</div>}
        </div>

        {showPaidStamp && (
          <div
            aria-label={p.stampText || 'PAID'}
            style={{
              position: logoPlacement === 'Left' ? 'static' : 'absolute',
              left: '48%',
              top: 22,
              transform: logoPlacement === 'Left' ? 'rotate(-20deg)' : 'translateX(-50%) rotate(-23deg)',
              border: '3px solid #be1e2d',
              borderRadius: 8,
              padding: 3,
              pointerEvents: 'none',
              alignSelf: 'center',
              marginRight: logoPlacement === 'Left' ? 8 : 0,
            }}
          >
            <div
              style={{
                border: '1.5px solid #be1e2d',
                borderRadius: 5,
                padding: '4px 16px',
                color: '#be1e2d',
                fontWeight: 900,
                fontSize: 21,
                letterSpacing: 2,
                lineHeight: 1,
              }}
            >
              {(p.stampText || 'PAID').toUpperCase()}
            </div>
          </div>
        )}

        <div style={{ textAlign: 'right', flexShrink: 0 }}>
          <div style={{ fontSize: Math.round(basePx * 2.15), fontWeight: 700, lineHeight: 1.1 }}>{displayTitle}</div>
          <div style={{ marginTop: 4 }}># {cleanDocNo}</div>
          <div>{p.date}</div>
          {showTerms && <div style={{ fontWeight: 700, marginTop: 6 }}>{p.terms}</div>}
          {showAmountDue && (
            <div style={{ marginTop: 4 }}>
              {p.amountDueLabel || (p.docType === 'cm' ? 'Credit Remaining:' : 'Amount due:')}{' '}
              <b>{fmtMoney(p.totalDue ?? p.total)}</b>
            </div>
          )}
        </div>
      </div>

      {logoPlacement === 'Above' && companyBlock && <div style={{ marginTop: 10 }}>{companyBlock}</div>}

      <div style={{ display: 'flex', flexWrap: 'wrap', gap: 24, marginTop: 18 }}>
        {blocks.map((b, i) => (
          <div key={i} style={{ flex: '1 1 200px', minWidth: 0 }}>
            <div style={{ textDecoration: 'underline', opacity: 0.78 }}>{b.label}</div>
            <div style={{ fontWeight: 700, marginTop: 2 }}>{b.name || '—'}</div>
            {b.recipient ? <div>{b.recipient}</div> : null}
            <div style={{ whiteSpace: 'pre-line' }}>{b.address}</div>
          </div>
        ))}
      </div>

      {p.refValue ? (
        <div style={{ textAlign: 'right', fontSize: Math.max(9.5, basePx - 1.5), fontWeight: 700, marginTop: 14 }}>
          {p.refLabel}: {p.refValue}
        </div>
      ) : null}

      <table style={{ width: '100%', borderCollapse: 'collapse', marginTop: 6 }}>
        <thead>
          <tr style={{ background: scheme, color: schemeFg, textAlign: 'right', borderBottom: '1px solid #111' }}>
            <th style={{ textAlign: 'left', padding: 8 }}>{colDescLabel}</th>
            {showMeasureUnit && <th style={{ padding: 8 }}>{colUnitLabel}</th>}
            {showQty && <th style={{ padding: 8 }}>{colQtyLabel}</th>}
            {showUnitPrice && <th style={{ padding: 8 }}>{colPriceLabel}</th>}
            <th style={{ padding: 8 }}>{colAmountLabel}</th>
          </tr>
        </thead>
        <tbody>
          {rows.length === 0 && (
            <tr>
              <td colSpan={colCount} style={{ padding: 16, textAlign: 'center', color: '#888' }}>
                No line items added yet.
              </td>
            </tr>
          )}
          {rows.map((it, i) => {
            const d = Number(it.discount_pct) || 0;
            const pk = Number(it.pack_qty ?? 1);
            const lineTotal = it.amount ?? it.line_total ?? lineAmt(it);
            return (
              <tr key={i} style={{ borderBottom: '1px solid #ddd', verticalAlign: 'top' }}>
                <td style={{ padding: 8 }}>
                  <b>{it.description}</b>
                  {d > 0 ? ` (${d}% off)` : ''}
                  {showProductNumber && it.sku ? <div style={{ fontSize: Math.max(10, basePx - 1), opacity: 0.72 }}>{it.sku}</div> : null}
                </td>
                {showMeasureUnit && <td style={{ padding: 8, textAlign: 'right' }}>{pk} pk</td>}
                {showQty && <td style={{ padding: 8, textAlign: 'right' }}>{it.qty}</td>}
                {showUnitPrice && <td style={{ padding: 8, textAlign: 'right' }}>{fmtMoney(Number(it.unit_price) || 0)}</td>}
                <td style={{ padding: 8, textAlign: 'right' }}>{fmtMoney(Number(lineTotal) || 0)}</td>
              </tr>
            );
          })}
        </tbody>
      </table>

      {p.note ? (
        <div style={{ marginTop: 12, whiteSpace: 'pre-line' }}>
          <b>Note:</b>
          {'\n'}
          {p.note}
        </div>
      ) : null}

      {globalDocNotes ? <div style={{ marginTop: 8, whiteSpace: 'pre-line' }}>{globalDocNotes}</div> : null}

      <div style={{ width: (p.paymentTransactions?.some((t) => Number(t.amount) > 0.004) ? 350 : 290), marginLeft: 'auto', marginTop: 18, border: '1px solid #d1d5db' }}>
        {p.docType !== 'cm' && (
          <div style={{ display: 'flex', justifyContent: 'space-between', padding: '5px 8px' }}>
            <span>Subtotal</span>
            <span>{fmtMoney(p.subtotal)}</span>
          </div>
        )}
        {p.docType !== 'cm' && p.discAmt > 0 && (
          <div style={{ display: 'flex', justifyContent: 'space-between', padding: '5px 8px' }}>
            <span>Discount ({p.discRate}%)</span>
            <span>-{fmtMoney(p.discAmt)}</span>
          </div>
        )}
        {(() => {
          if (p.docType === 'cm') {
            const creditIssued = Number(p.creditIssued ?? p.total ?? 0);
            const creditUsed = Number(p.creditUsed ?? 0);
            const creditRemaining = p.creditRemaining !== undefined
              ? Math.max(0, Number(p.creditRemaining))
              : Math.max(0, creditIssued - creditUsed);
            const showSub = p.discAmt > 0 || Math.abs(Number(p.subtotal || 0) - creditIssued) > 0.004;
            return (
              <>
                {showSub && (
                  <>
                    <div style={{ display: 'flex', justifyContent: 'space-between', padding: '5px 8px' }}>
                      <span>Subtotal</span>
                      <span>{fmtMoney(p.subtotal)}</span>
                    </div>
                    {p.discAmt > 0 && (
                      <div style={{ display: 'flex', justifyContent: 'space-between', padding: '5px 8px' }}>
                        <span>Discount ({p.discRate}%)</span>
                        <span>-{fmtMoney(p.discAmt)}</span>
                      </div>
                    )}
                  </>
                )}
                <div style={{ display: 'flex', justifyContent: 'space-between', padding: '5px 8px' }}>
                  <span>Total Credit Issued</span>
                  <span>{fmtMoney(creditIssued)}</span>
                </div>
                {creditUsed > 0.004 && (
                  <div style={{ display: 'flex', justifyContent: 'space-between', padding: '5px 8px', color: '#047857' }}>
                    <span>Less: Applied to Invoices</span>
                    <span>-{fmtMoney(creditUsed)}</span>
                  </div>
                )}
                <div
                  style={{
                    display: 'flex',
                    justifyContent: 'space-between',
                    fontWeight: 700,
                    fontSize: Math.round(basePx * 1.2),
                    background: scheme,
                    color: schemeFg,
                    padding: '6px 8px',
                  }}
                >
                  <span>Credit Remaining</span>
                  <span>{fmtMoney(creditRemaining)}</span>
                </div>
              </>
            );
          }
          const creditApplied = Number(p.creditApplied || 0);
          const plannedCredit = Number(p.plannedCredit || 0);
          const amountPaid = Number(p.amountPaid || 0);
          const paymentTxs = (p.paymentTransactions || []).filter((tx) => Number(tx.amount) > 0.004);
          const txSum = Math.round(paymentTxs.reduce((acc, tx) => acc + Number(tx.amount || 0), 0) * 100) / 100;
          const unitemizedPaid = Math.round((amountPaid - txSum) * 100) / 100;
          const hasSettlement = creditApplied > 0.004 || amountPaid > 0.004 || paymentTxs.length > 0;
          const hasPlanned = plannedCredit > 0.004 && !hasSettlement;
          const balDue = p.balanceDue !== undefined
            ? Math.max(0, Number(p.balanceDue))
            : Math.max(0, Number(p.total || 0) - creditApplied - amountPaid);
          const estBal = Math.max(0, Number(p.total || 0) - plannedCredit);
          const formatPaymentTxLabel = (tx: ErpDocPaymentTx) => {
            const detailParts: string[] = [];
            if (tx.date && tx.date !== '--') detailParts.push(tx.date);
            const refParts: string[] = [];
            if (tx.method) refParts.push(tx.method);
            if (tx.trans_number) refParts.push(`#${tx.trans_number}`);
            if (refParts.length > 0) detailParts.push(refParts.join(' '));
            return `Payment${detailParts.length > 0 ? ` (${detailParts.join(' - ')})` : ''}`;
          };
          if (hasSettlement) {
            return (
              <>
                <div style={{ display: 'flex', justifyContent: 'space-between', padding: '5px 8px' }}>
                  <span>Invoice Total</span>
                  <span>{fmtMoney(p.total)}</span>
                </div>
                {creditApplied > 0.004 && (
                  <div style={{ display: 'flex', justifyContent: 'space-between', gap: 12, padding: '5px 8px', color: '#047857' }}>
                    <span>Less: Store Credit Applied</span>
                    <span style={{ whiteSpace: 'nowrap' }}>-{fmtMoney(creditApplied)}</span>
                  </div>
                )}
                {paymentTxs.length > 0 ? (
                  <>
                    {paymentTxs.map((tx, idx) => (
                      <div
                        key={tx.id || `${tx.date}-${tx.trans_number || idx}`}
                        style={{ display: 'flex', justifyContent: 'space-between', gap: 12, padding: '5px 8px', color: '#047857' }}
                      >
                        <span>{formatPaymentTxLabel(tx)}</span>
                        <span style={{ whiteSpace: 'nowrap' }}>-{fmtMoney(Number(tx.amount))}</span>
                      </div>
                    ))}
                    {unitemizedPaid > 0.004 && (
                      <div style={{ display: 'flex', justifyContent: 'space-between', gap: 12, padding: '5px 8px', color: '#047857' }}>
                        <span>Other Payment Applied</span>
                        <span style={{ whiteSpace: 'nowrap' }}>-{fmtMoney(unitemizedPaid)}</span>
                      </div>
                    )}
                  </>
                ) : (
                  amountPaid > 0.004 && (
                    <div style={{ display: 'flex', justifyContent: 'space-between', gap: 12, padding: '5px 8px', color: '#047857' }}>
                      <span>Payments Applied</span>
                      <span style={{ whiteSpace: 'nowrap' }}>-{fmtMoney(amountPaid)}</span>
                    </div>
                  )
                )}
                <div
                  style={{
                    display: 'flex',
                    justifyContent: 'space-between',
                    fontWeight: 700,
                    fontSize: Math.round(basePx * 1.2),
                    background: scheme,
                    color: schemeFg,
                    padding: '6px 8px',
                  }}
                >
                  <span>Balance Due</span>
                  <span>{fmtMoney(balDue)}</span>
                </div>
              </>
            );
          }
          if (hasPlanned) {
            return (
              <>
                <div style={{ display: 'flex', justifyContent: 'space-between', padding: '5px 8px' }}>
                  <span>Order Total</span>
                  <span>{fmtMoney(p.total)}</span>
                </div>
                <div style={{ display: 'flex', justifyContent: 'space-between', padding: '5px 8px', color: '#047857' }}>
                  <span>Less: Planned Store Credit</span>
                  <span>-{fmtMoney(plannedCredit)}</span>
                </div>
                <div
                  style={{
                    display: 'flex',
                    justifyContent: 'space-between',
                    fontWeight: 700,
                    fontSize: Math.round(basePx * 1.2),
                    background: scheme,
                    color: schemeFg,
                    padding: '6px 8px',
                  }}
                >
                  <span>Est. Balance Due</span>
                  <span>{fmtMoney(estBal)}</span>
                </div>
              </>
            );
          }
          return (
            <div
              style={{
                display: 'flex',
                justifyContent: 'space-between',
                fontWeight: 700,
                fontSize: Math.round(basePx * 1.2),
                background: scheme,
                color: schemeFg,
                padding: '6px 8px',
              }}
            >
              <span>Total</span>
              <span>{fmtMoney(p.total)}</span>
            </div>
          );
        })()}
      </div>

      {showFooter && footerText.trim() && (
        <div style={{ textAlign: 'center', fontSize: Math.max(9.5, basePx - 2), opacity: 0.72, marginTop: 26, borderTop: '1px solid #d1d5db', paddingTop: 10, whiteSpace: 'pre-line' }}>
          {footerText}
        </div>
      )}
      </div>
    </div>
  );
};

export const ErpDocPreview: React.FC<ErpDocPreviewProps> = (p) => {
  return (
    <Modal open={p.open} onClose={p.onClose} title={`${p.docTitle} Preview`} subtitle="Preview of the PDF layout using the current form data" size="xl">
      <div style={{ background: '#6b7280', padding: 16, overflow: 'auto', maxHeight: '72vh' }}>
        <ErpDocumentSheet {...p} />
      </div>
    </Modal>
  );
};

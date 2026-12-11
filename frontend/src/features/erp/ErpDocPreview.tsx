import React from 'react';
import { Modal } from '../../components/Modal';
import { fmtMoney } from '../../lib/format';
import type { ErpLineItem } from '../../types';

export interface ErpDocPreviewProps {
  open: boolean;
  onClose: () => void;
  docTitle: string; // INVOICE, SALES ORDER, PURCHASE ORDER, QUOTE
  docNumber: string;
  date: string;
  terms?: string;
  partyLabel: string; // Customer / Vendor
  partyName: string;
  recipient?: string;
  address?: string;
  refLabel?: string;
  refValue?: string;
  items: ErpLineItem[];
  subtotal: number;
  discRate: number;
  discAmt: number;
  total: number;
  note?: string;
  isPaid?: boolean;
}

const page: React.CSSProperties = {
  background: '#fff',
  color: '#111',
  fontFamily: 'Arial, Helvetica, sans-serif',
  fontSize: 12,
  padding: '28px 36px',
  maxWidth: 780,
  margin: '0 auto',
  boxShadow: '0 2px 12px rgba(0,0,0,.35)',
};

export const ErpDocPreview: React.FC<ErpDocPreviewProps> = (p) => {
  const rows = p.items.filter((it) => (it.description || '').trim() !== '');
  const lineAmt = (it: ErpLineItem) => {
    const qty = Math.max(0, Number(it.qty) || 0);
    const price = Math.max(0, Number(it.unit_price) || 0);
    const d = Math.min(100, Math.max(0, Number(it.discount_pct) || 0));
    return Math.round(qty * price * (1 - d / 100) * 100) / 100;
  };

  return (
    <Modal open={p.open} onClose={p.onClose} title={`${p.docTitle} Preview`} subtitle="Preview of the PDF layout using the current form data" size="xl">
      <div style={{ background: '#6b7280', padding: 16, overflow: 'auto', maxHeight: '70vh' }}>
        <div style={page}>
          <div style={{ display: 'flex', justifyContent: 'space-between', position: 'relative' }}>
            <svg width="170" height="130" viewBox="0 0 170 130" role="img" aria-label="MGP - Medical General Products">
              <path d="M52 8 C70 2 88 10 86 24 C80 20 70 22 64 32 L48 76 L36 76 L50 38 C40 52 30 66 22 80 L8 80 C22 58 34 34 52 8 Z" fill="#e31b23" />
              <path d="M78 24 C96 30 98 52 86 70 L74 100 L62 100 L76 64 C82 52 80 40 70 34 Z" fill="#e31b23" />
              <path d="M96 20 C108 24 118 18 124 6 C122 24 108 34 94 30 Z" fill="#e31b23" />
              <text x="8" y="116" fontFamily="Arial Black, Arial, sans-serif" fontWeight="900" fontSize="34" fill="#e31b23">MGP</text>
              <text x="8" y="127" fontFamily="Arial, sans-serif" fontSize="7" fill="#333">MEDICAL GENERAL PRODUCTS</text>
            </svg>
            {p.isPaid && (
              <div
                aria-label="PAID"
                style={{
                  position: 'absolute',
                  left: '46%',
                  top: 22,
                  transform: 'translateX(-50%) rotate(-23deg)',
                  border: '3px solid #be1e2d',
                  borderRadius: 8,
                  padding: 3,
                  pointerEvents: 'none',
                }}
              >
                <div
                  style={{
                    border: '1.5px solid #be1e2d',
                    borderRadius: 5,
                    padding: '4px 16px',
                    color: '#be1e2d',
                    fontWeight: 900,
                    fontSize: 22,
                    letterSpacing: 2,
                    lineHeight: 1,
                  }}
                >
                  PAID
                </div>
              </div>
            )}
            <div style={{ textAlign: 'right' }}>
              <div style={{ fontSize: 26, fontWeight: 700 }}>{p.docTitle}</div>
              <div># {p.docNumber}</div>
              <div>{p.date}</div>
              {p.terms ? <div style={{ fontWeight: 700, marginTop: 6 }}>{p.terms}</div> : null}
              <div>Amount due: <b>{fmtMoney(p.total)}</b></div>
            </div>
          </div>

          <div style={{ marginTop: 10, fontSize: 18, fontWeight: 700 }}>Medical General Products, LLC</div>
          <div style={{ lineHeight: 1.4 }}>
            7211 Austin Street<br />Forest Hills NY 11375<br />
            Phone : (888) 803-6975<br />Fax : (917) 512-6124<br />Website : www.mgpwholesale.com
          </div>

          <div style={{ display: 'flex', gap: 40, marginTop: 18 }}>
            <div style={{ flex: 1 }}>
              <div style={{ textDecoration: 'underline', color: '#555' }}>{p.partyLabel === 'Vendor' ? 'Vendor' : 'Billing address'}</div>
              <div style={{ fontWeight: 700 }}>{p.partyName || '—'}</div>
              {p.recipient ? <div>{p.recipient}</div> : null}
              <div style={{ whiteSpace: 'pre-line' }}>{p.address}</div>
            </div>
            {p.partyLabel !== 'Vendor' && (
              <div style={{ flex: 1 }}>
                <div style={{ textDecoration: 'underline', color: '#555' }}>Shipping address</div>
                <div style={{ fontWeight: 700 }}>{p.partyName || '—'}</div>
                <div style={{ whiteSpace: 'pre-line' }}>{p.address}</div>
              </div>
            )}
          </div>

          {p.refValue ? (
            <div style={{ textAlign: 'right', fontSize: 10, fontWeight: 700, marginTop: 14 }}>
              {p.refLabel}: {p.refValue}
            </div>
          ) : null}

          <table style={{ width: '100%', borderCollapse: 'collapse', marginTop: 6 }}>
            <thead>
              <tr style={{ background: '#eee', textAlign: 'right' }}>
                <th style={{ textAlign: 'left', padding: 8 }}>Item name &amp; description</th>
                <th style={{ padding: 8 }}>Qty.</th>
                <th style={{ padding: 8 }}>Unit price</th>
                <th style={{ padding: 8 }}>Amount</th>
              </tr>
            </thead>
            <tbody>
              {rows.length === 0 && (
                <tr><td colSpan={4} style={{ padding: 16, textAlign: 'center', color: '#888' }}>No line items added yet.</td></tr>
              )}
              {rows.map((it, i) => {
                const d = Number(it.discount_pct) || 0;
                return (
                  <tr key={i} style={{ borderBottom: '1px solid #ddd', verticalAlign: 'top' }}>
                    <td style={{ padding: 8 }}>
                      <b>{it.description}</b>{d > 0 ? ` (${d}% off)` : ''}
                      {it.sku ? <div style={{ fontSize: 11 }}>{it.sku}</div> : null}
                    </td>
                    <td style={{ padding: 8, textAlign: 'right' }}>{it.qty}</td>
                    <td style={{ padding: 8, textAlign: 'right' }}>{fmtMoney(Number(it.unit_price) || 0)}</td>
                    <td style={{ padding: 8, textAlign: 'right' }}>{fmtMoney(lineAmt(it))}</td>
                  </tr>
                );
              })}
            </tbody>
          </table>

          {p.note ? <div style={{ marginTop: 12, whiteSpace: 'pre-line' }}><b>Note:</b> {p.note}</div> : null}

          <div style={{ width: 260, marginLeft: 'auto', marginTop: 18 }}>
            <div style={{ display: 'flex', justifyContent: 'space-between', fontWeight: 700, padding: '4px 8px' }}>
              <span>Subtotal</span><span>{fmtMoney(p.subtotal)}</span>
            </div>
            {p.discAmt > 0 && (
              <div style={{ display: 'flex', justifyContent: 'space-between', padding: '4px 8px' }}>
                <span>Discount ({p.discRate}%)</span><span>-{fmtMoney(p.discAmt)}</span>
              </div>
            )}
            <div style={{ display: 'flex', justifyContent: 'space-between', fontWeight: 700, fontSize: 15, background: '#eee', padding: '6px 8px' }}>
              <span>Total</span><span>{fmtMoney(p.total)}</span>
            </div>
          </div>

          <div style={{ textAlign: 'center', fontSize: 10, marginTop: 28 }}>
            PLEASE SEND ALL PAYMENTS TO:<br />
            Medical General Products, LLC<br />72-11 Austin Street - #140<br />Forest Hills, NY 11375
            <div style={{ marginTop: 8 }}>We also accept Master Card, Visa, Discover and American Express.</div>
          </div>
        </div>
      </div>
    </Modal>
  );
};

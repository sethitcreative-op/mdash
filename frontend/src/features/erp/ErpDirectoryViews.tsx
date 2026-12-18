import React from 'react';
import { Building2, Pencil, Plus, Receipt, Search } from 'lucide-react';
import { Pagination } from '../../components/Pagination';
import { StatusBadge } from '../../components/StatusBadge';
import type { ErpVendor } from '../../types';
import { ERP_PAGE_SIZE, avatarToneClass, getInitials, paginateItems } from './erpHelpers';

interface ErpVendorsViewProps {
  vendors: ErpVendor[];
  vndQ: string;
  vndPage: number;
  onVndQChange: (val: string) => void;
  onVndPageChange: (page: number) => void;
  onNewVendor: () => void;
  onEditVendor: (vendor: ErpVendor) => void;
  onNewPurchaseOrder: (vendorId: number) => void;
}

export const ErpVendorsView: React.FC<ErpVendorsViewProps> = ({
  vendors,
  vndQ,
  vndPage,
  onVndQChange,
  onVndPageChange,
  onNewVendor,
  onEditVendor,
  onNewPurchaseOrder,
}) => {
  const vndPaged = paginateItems(vendors, vndPage);

  return (
    <section className="cust-card">
      <div className="cust-card-head">
        <div className="cust-card-head__left">
          <span className="cust-card-icon cust-card-icon--sky">
            <Building2 />
          </span>
          <div>
            <h2 className="cust-card-title">Vendors Directory</h2>
            <p className="cust-card-sub">Supplier accounts, primary contacts, terms &amp; purchase order shortcuts</p>
          </div>
          <span className="cust-count-pill">{vendors.length} vendors</span>
        </div>
        <div className="cust-card-head__right">
          <button type="button" onClick={onNewVendor} className="cust-btn cust-btn--primary">
            <Plus /> New Vendor
          </button>
        </div>
      </div>

      <div className="cust-toolbar">
        <div className="cust-search">
          <Search />
          <input
            type="text"
            placeholder="Search vendor..."
            value={vndQ}
            onChange={(e) => {
              onVndQChange(e.target.value);
              onVndPageChange(1);
            }}
            className="cust-input"
          />
        </div>
      </div>

      <div className="cust-table-scroll">
        <table className="cust-table">
          <thead>
            <tr className="cust-col-row">
              <th>Code</th>
              <th>Vendor Name</th>
              <th>Contact</th>
              <th>Email</th>
              <th>Phone</th>
              <th>Terms</th>
              <th className="cust-right">Actions</th>
            </tr>
          </thead>
          <tbody>
            {!vndPaged.pageItems.length ? (
              <tr>
                <td colSpan={7} className="cust-empty-cell">
                  <div className="cust-empty-box">No vendors found.</div>
                </td>
              </tr>
            ) : (
              vndPaged.pageItems.map((v, idx) => (
                <tr key={v.vendor_id}>
                  <td>
                    <span className="cust-no-chip">{v.vendor_code}</span>
                  </td>
                  <td>
                    <div className="cust-pharm-cell">
                      <span className={`cust-avatar ${avatarToneClass(v.vendor_id ?? idx)}`}>
                        {getInitials(v.vendor_name)}
                      </span>
                      <span className="cust-pharm-name">{v.vendor_name}</span>
                    </div>
                  </td>
                  <td>
                    {v.contact_person ? (
                      <span className="cust-contact">{v.contact_person}</span>
                    ) : (
                      <span className="cust-empty-dash">—</span>
                    )}
                  </td>
                  <td>
                    {v.email ? <span className="cust-email">{v.email}</span> : <span className="cust-empty-dash">—</span>}
                  </td>
                  <td>
                    {v.phone ? <span className="cust-plain">{v.phone}</span> : <span className="cust-empty-dash">—</span>}
                  </td>
                  <td>
                    <StatusBadge status={v.payment_terms_label || 'Due on receipt'} />
                  </td>
                  <td className="cust-right">
                    <div className="cust-row-actions">
                      <button
                        type="button"
                        onClick={() => onEditVendor(v)}
                        className="cust-icon-btn"
                        title="Edit Vendor"
                        aria-label="Edit"
                      >
                        <Pencil />
                      </button>
                      <button
                        type="button"
                        onClick={() => onNewPurchaseOrder(v.vendor_id)}
                        className="cust-icon-btn cust-icon-btn--teal erp-icon-btn--teal-rest"
                        title="New Purchase Order (+ PO)"
                        aria-label="+ PO"
                      >
                        <Receipt />
                      </button>
                    </div>
                  </td>
                </tr>
              ))
            )}
          </tbody>
        </table>
      </div>
      <Pagination page={vndPaged.safePage} limit={ERP_PAGE_SIZE} total={vendors.length} onPageChange={onVndPageChange} />
    </section>
  );
};

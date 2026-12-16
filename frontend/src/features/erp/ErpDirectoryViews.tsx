import React from 'react';
import { BookOpen, Building2, FilePlus2, Pencil, Plus, Receipt, Search, Users } from 'lucide-react';
import { Pagination } from '../../components/Pagination';
import { StatusBadge } from '../../components/StatusBadge';
import type { CustomerRow, ErpVendor } from '../../types';
import { ERP_PAGE_SIZE, avatarToneClass, getInitials, paginateItems } from './erpHelpers';

interface ErpCustomersViewProps {
  customers: CustomerRow[];
  custQ: string;
  custStageFilter: string;
  custPage: number;
  onCustQChange: (val: string) => void;
  onCustStageFilterChange: (val: string) => void;
  onCustPageChange: (page: number) => void;
  onOpenNewCustomer: () => void;
  onEditCustomer: (customerId: number) => void;
  onNewSalesOrder: (customerId: number) => void;
  onViewStatement: (customerId: number) => void;
}

export const ErpCustomersView: React.FC<ErpCustomersViewProps> = ({
  customers,
  custQ,
  custStageFilter,
  custPage,
  onCustQChange,
  onCustStageFilterChange,
  onCustPageChange,
  onOpenNewCustomer,
  onEditCustomer,
  onNewSalesOrder,
  onViewStatement,
}) => {
  const custPaged = paginateItems(customers, custPage);

  return (
    <section className="cust-card">
      <div className="cust-card-head">
        <div className="cust-card-head__left">
          <span className="cust-card-icon">
            <Users />
          </span>
          <div>
            <h2 className="cust-card-title">Leads &amp; Customers</h2>
            <p className="cust-card-sub">Manage ERP customer contacts, lead prospects, terms &amp; quick sales orders</p>
          </div>
          <span className="cust-count-pill">{customers.length} accounts</span>
        </div>
        <div className="cust-card-head__right">
          <button type="button" onClick={onOpenNewCustomer} className="cust-btn cust-btn--primary">
            <Plus /> New Customer / Lead
          </button>
        </div>
      </div>

      <div className="cust-toolbar">
        <div className="cust-search">
          <Search />
          <input
            type="text"
            placeholder="Search customer or lead..."
            value={custQ}
            onChange={(e) => {
              onCustQChange(e.target.value);
              onCustPageChange(1);
            }}
            className="cust-input"
          />
        </div>
        <select
          value={custStageFilter}
          onChange={(e) => {
            onCustStageFilterChange(e.target.value);
            onCustPageChange(1);
          }}
          className="cust-select"
        >
          <option value="All">All Stages</option>
          <option value="CUSTOMER">Active Customers</option>
          <option value="LEAD">Lead Customers</option>
        </select>
      </div>

      <div className="cust-table-scroll">
        <table className="cust-table">
          <thead>
            <tr className="cust-col-row">
              <th>Code</th>
              <th>Customer Name</th>
              <th>Email</th>
              <th>Phone</th>
              <th>Address</th>
              <th>Terms</th>
              <th className="cust-right">Actions</th>
            </tr>
          </thead>
          <tbody>
            {!custPaged.pageItems.length ? (
              <tr>
                <td colSpan={7} className="cust-empty-cell">
                  <div className="cust-empty-box">No customers found.</div>
                </td>
              </tr>
            ) : (
              custPaged.pageItems.map((c, idx) => (
                <tr key={c.customer_id}>
                  <td>
                    <span className="cust-no-chip">{c.customer_no}</span>
                  </td>
                  <td>
                    <div className="cust-pharm-cell">
                      <span className={`cust-avatar ${avatarToneClass(c.customer_id ?? idx)}`}>
                        {getInitials(c.customer_name)}
                      </span>
                      <div className="min-w-0">
                        <div className="flex items-center gap-2 flex-wrap">
                          <span className="cust-pharm-name">{c.customer_name}</span>
                          <StatusBadge status={c.customer_stage || 'CUSTOMER'} />
                        </div>
                        {c.dba && <span className="cust-sub">DBA: {c.dba}</span>}
                      </div>
                    </div>
                  </td>
                  <td>
                    {c.customer_email ? (
                      <span className="cust-email">{c.customer_email}</span>
                    ) : (
                      <span className="cust-empty-dash">—</span>
                    )}
                  </td>
                  <td>
                    {c.customer_phone ? (
                      <span className="cust-plain">{c.customer_phone}</span>
                    ) : (
                      <span className="cust-empty-dash">—</span>
                    )}
                  </td>
                  <td>
                    {c.billing_address || c.shipping_address ? (
                      <span className="erp-addr-cell">{c.billing_address || c.shipping_address}</span>
                    ) : (
                      <span className="cust-empty-dash">—</span>
                    )}
                  </td>
                  <td>
                    <StatusBadge status={c.payment_terms_label || 'NET 30'} />
                  </td>
                  <td className="cust-right">
                    <div className="cust-row-actions">
                      <button
                        type="button"
                        onClick={() => onEditCustomer(c.customer_id)}
                        className="cust-icon-btn"
                        title="Edit Customer"
                        aria-label="Edit"
                      >
                        <Pencil />
                      </button>
                      <button
                        type="button"
                        onClick={() => onNewSalesOrder(c.customer_id)}
                        className="cust-icon-btn cust-icon-btn--teal erp-icon-btn--teal-rest"
                        title="New Sales Order (+ SO)"
                        aria-label="+ SO"
                      >
                        <FilePlus2 />
                      </button>
                      <button
                        type="button"
                        onClick={() => onViewStatement(c.customer_id)}
                        className="cust-icon-btn"
                        title="View Customer Statement"
                        aria-label="Statement"
                      >
                        <BookOpen />
                      </button>
                    </div>
                  </td>
                </tr>
              ))
            )}
          </tbody>
        </table>
      </div>
      <Pagination page={custPaged.safePage} limit={ERP_PAGE_SIZE} total={customers.length} onPageChange={onCustPageChange} />
    </section>
  );
};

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

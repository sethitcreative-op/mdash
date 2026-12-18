import React from 'react';
import {
  BookOpen,
  CreditCard,
  DollarSign,
  FileSpreadsheet,
  FileText,
  LayoutGrid,
  MessageSquare,
  Package,
  PieChart,
  Plus,
  Receipt,
  RefreshCw,
  Users,
} from 'lucide-react';
import type { ErpView } from '../../types';

interface ErpHubViewProps {
  summary: any;
  isAgent: boolean;
  canEditQuotes: boolean;
  canPurchasing: boolean;
  canConvert: boolean;
  canAccounting: boolean;
  onSetView: (next: ErpView) => void;
  onNavigateAging: () => void;
  onOpenNewVendor: () => void;
  onOpenNewProduct: () => void;
  onOpenConvertSo: () => void;
  onOpenNewCustomer: () => void;
  onOpenNewQuote: () => void;
  onOpenNewSalesOrder: () => void;
  onOpenNewPurchaseOrder: () => void;
}

export const ErpHubView: React.FC<ErpHubViewProps> = ({
  summary,
  isAgent,
  canEditQuotes,
  canPurchasing,
  canConvert,
  canAccounting,
  onSetView,
  onNavigateAging,
  onOpenNewVendor,
  onOpenNewProduct,
  onOpenConvertSo,
  onOpenNewCustomer,
  onOpenNewQuote,
  onOpenNewSalesOrder,
  onOpenNewPurchaseOrder,
}) => {
  return (
    <div className="erp-hub-stack">
      {/* Live Pipeline KPI Tiles */}
      <div className="cust-stat-grid erp-kpi-grid">
        <button
          type="button"
          onClick={() => onSetView('customers')}
          className="cust-stat cust-stat--teal erp-stat-btn"
        >
          <span className="cust-stat__icon">
            <Users />
          </span>
          <div className="min-w-0">
            <div className="cust-stat__label">Customers &amp; Leads</div>
            <div className="cust-stat__value">{summary?.customers_count ?? 0}</div>
            <div className="cust-stat__hint">Active directory &amp; lead accounts</div>
          </div>
        </button>

        <button
          type="button"
          onClick={() => onSetView('quotes')}
          className="cust-stat cust-stat--blue erp-stat-btn"
        >
          <span className="cust-stat__icon">
            <FileText />
          </span>
          <div className="min-w-0">
            <div className="cust-stat__label">Open Quotes</div>
            <div className="cust-stat__value">{summary?.open_quotes_count ?? 0}</div>
            <div className="cust-stat__hint">{canEditQuotes ? 'Draft & sent quotes' : 'View customer quotes'}</div>
          </div>
        </button>

        <button
          type="button"
          onClick={() => onSetView('sales_orders')}
          className="cust-stat cust-stat--blue erp-stat-btn"
        >
          <span className="cust-stat__icon">
            <FileSpreadsheet />
          </span>
          <div className="min-w-0">
            <div className="cust-stat__label">Open Sales Orders</div>
            <div className="cust-stat__value">{summary?.open_so_count ?? 0}</div>
            <div className="cust-stat__hint">
              {(summary?.pending_verification_count ?? 0) > 0
                ? `${summary.pending_verification_count} pending verification`
                : 'Open, submitted & verified orders'}
            </div>
          </div>
        </button>

        {canPurchasing && (
          <button
            type="button"
            onClick={() => onSetView('purchase_orders')}
            className="cust-stat cust-stat--amber erp-stat-btn"
          >
            <span className="cust-stat__icon">
              <Receipt />
            </span>
            <div className="min-w-0">
              <div className="cust-stat__label">Open Purchase Orders</div>
              <div className="cust-stat__value">{summary?.open_po_count ?? 0}</div>
              <div className="cust-stat__hint">Awaiting vendor delivery</div>
            </div>
          </button>
        )}

        {canPurchasing && (
          <button
            type="button"
            onClick={() => onSetView('receiving_notes')}
            className="cust-stat cust-stat--rose erp-stat-btn"
          >
            <span className="cust-stat__icon">
              <Package />
            </span>
            <div className="min-w-0">
              <div className="cust-stat__label">Pending Receiving</div>
              <div className="cust-stat__value">{summary?.pending_rn_count ?? 0}</div>
              <div className="cust-stat__hint">Receiving notes to bill</div>
            </div>
          </button>
        )}

        <button
          type="button"
          onClick={() => onSetView('invoices')}
          className="cust-stat cust-stat--violet erp-stat-btn"
        >
          <span className="cust-stat__icon">
            <PieChart />
          </span>
          <div className="min-w-0">
            <div className="cust-stat__label">{isAgent ? 'Verified Invoices' : 'Unpaid Invoices'}</div>
            <div className="cust-stat__value">{summary?.unpaid_inv_count ?? 0}</div>
            <div className="cust-stat__hint">{isAgent ? 'Verified customer invoices' : 'Accounting receivables'}</div>
          </div>
        </button>
      </div>

      {/* Unified ERP Modules & Quick Actions Card */}
      <section className="cust-card">
        <div className="cust-card-head">
          <div className="cust-card-head__left">
            <span className="cust-card-icon cust-card-icon--pink">
              <LayoutGrid />
            </span>
            <div>
              <h2 className="cust-card-title">ERP Modules &amp; Quick Actions</h2>
              <p className="cust-card-sub">Open a core ERP workspace or jump straight to creating a record</p>
            </div>
          </div>
          <div className="cust-card-head__right">
            {canPurchasing && (
              <>
                <button
                  type="button"
                  onClick={onOpenNewVendor}
                  className="cust-btn cust-btn--secondary cust-btn--sm"
                >
                  <Plus />
                  <span>New Vendor</span>
                </button>
                <button
                  type="button"
                  onClick={onOpenNewProduct}
                  className="cust-btn cust-btn--secondary cust-btn--sm"
                >
                  <Plus />
                  <span>New Product</span>
                </button>
              </>
            )}
            {canConvert && (
              <button
                type="button"
                onClick={onOpenConvertSo}
                className="cust-btn cust-btn--secondary cust-btn--sm"
              >
                <RefreshCw />
                <span>Convert SO</span>
              </button>
            )}
            <span className="cust-count-pill cust-count-pill--teal">{canPurchasing ? '9 Modules' : '5 Modules'}</span>
          </div>
        </div>

        <div className="cust-card-body">
          <div className="erp-apps-grid">
            <div className="erp-app-tile erp-app-tile--green">
              <button type="button" onClick={() => onSetView('customers')} className="erp-app-tile__main">
                <div className="erp-app-tile__top">
                  <span className="erp-app-tile__icon">
                    <MessageSquare />
                  </span>
                  <span className="erp-app-tile__badge">{summary?.customers_count ?? 0}</span>
                </div>
                <div className="erp-app-tile__body">
                  <h3 className="erp-app-tile__title">Customers &amp; Leads</h3>
                  <p className="erp-app-tile__desc">Unified Customer 360, terms &amp; accounts</p>
                </div>
              </button>
              <div className="erp-app-tile__footer">
                <span className="erp-app-tile__open">Open /customers →</span>
                <button type="button" onClick={onOpenNewCustomer} className="erp-app-tile__quick">
                  <Plus /> New Customer
                </button>
              </div>
            </div>

            <div className="erp-app-tile erp-app-tile--teal">
              <button type="button" onClick={() => onSetView('quotes')} className="erp-app-tile__main">
                <div className="erp-app-tile__top">
                  <span className="erp-app-tile__icon">
                    <FileText />
                  </span>
                  <span className="erp-app-tile__badge">{summary?.open_quotes_count ?? 0}</span>
                </div>
                <div className="erp-app-tile__body">
                  <h3 className="erp-app-tile__title">Quotes</h3>
                  <p className="erp-app-tile__desc">
                    {canEditQuotes ? 'Create, edit & convert customer quotes' : 'Read-only customer price quotes'}
                  </p>
                </div>
              </button>
              <div className="erp-app-tile__footer">
                <span className="erp-app-tile__open">Open quotes →</span>
                {canEditQuotes && (
                  <button type="button" onClick={onOpenNewQuote} className="erp-app-tile__quick">
                    <Plus /> New Quote
                  </button>
                )}
              </div>
            </div>

            <div className="erp-app-tile erp-app-tile--sky">
              <button type="button" onClick={() => onSetView('sales_orders')} className="erp-app-tile__main">
                <div className="erp-app-tile__top">
                  <span className="erp-app-tile__icon">
                    <FileSpreadsheet />
                  </span>
                  <span className="erp-app-tile__badge">{summary?.open_so_count ?? 0}</span>
                </div>
                <div className="erp-app-tile__body">
                  <h3 className="erp-app-tile__title">Sales Orders</h3>
                  <p className="erp-app-tile__desc">Sales orders, verification &amp; PDF export</p>
                </div>
              </button>
              <div className="erp-app-tile__footer">
                <span className="erp-app-tile__open">Open orders →</span>
                <button type="button" onClick={onOpenNewSalesOrder} className="erp-app-tile__quick">
                  <Plus /> New SO
                </button>
              </div>
            </div>

            {canPurchasing && (
              <div className="erp-app-tile erp-app-tile--amber">
                <button type="button" onClick={() => onSetView('purchase_orders')} className="erp-app-tile__main">
                  <div className="erp-app-tile__top">
                    <span className="erp-app-tile__icon">
                      <Receipt />
                    </span>
                    <span className="erp-app-tile__badge">{summary?.open_po_count ?? 0}</span>
                  </div>
                  <div className="erp-app-tile__body">
                    <h3 className="erp-app-tile__title">Purchasing</h3>
                    <p className="erp-app-tile__desc">Vendor purchase orders &amp; zone pricing</p>
                  </div>
                </button>
                <div className="erp-app-tile__footer">
                  <span className="erp-app-tile__open">Open POs →</span>
                  <button type="button" onClick={onOpenNewPurchaseOrder} className="erp-app-tile__quick">
                    <Plus /> New PO
                  </button>
                </div>
              </div>
            )}

            {canPurchasing && (
              <div className="erp-app-tile erp-app-tile--amber">
                <button type="button" onClick={() => onSetView('receiving_notes')} className="erp-app-tile__main">
                  <div className="erp-app-tile__top">
                    <span className="erp-app-tile__icon">
                      <Package />
                    </span>
                    <span className="erp-app-tile__badge">{summary?.pending_rn_count ?? 0}</span>
                  </div>
                  <div className="erp-app-tile__body">
                    <h3 className="erp-app-tile__title">Inventory</h3>
                    <p className="erp-app-tile__desc">Receiving notes &amp; supplier billing</p>
                  </div>
                </button>
                <div className="erp-app-tile__footer">
                  <span className="erp-app-tile__open">Open receiving →</span>
                  <button type="button" onClick={() => onSetView('vendors')} className="erp-app-tile__quick">
                    Vendors
                  </button>
                </div>
              </div>
            )}

            <div className="erp-app-tile erp-app-tile--violet">
              <button type="button" onClick={() => onSetView('invoices')} className="erp-app-tile__main">
                <div className="erp-app-tile__top">
                  <span className="erp-app-tile__icon">
                    <PieChart />
                  </span>
                  <span className="erp-app-tile__badge">{summary?.unpaid_inv_count ?? 0}</span>
                </div>
                <div className="erp-app-tile__body">
                  <h3 className="erp-app-tile__title">Accounting</h3>
                  <p className="erp-app-tile__desc">
                    {isAgent ? 'Verified customer invoices (read-only)' : 'Customer invoices & SO conversions'}
                  </p>
                </div>
              </button>
              <div className="erp-app-tile__footer">
                <span className="erp-app-tile__open">Open invoices →</span>
                {canConvert && (
                  <button type="button" onClick={onOpenConvertSo} className="erp-app-tile__quick">
                    <RefreshCw /> Convert SO
                  </button>
                )}
              </div>
            </div>

            <div className="erp-app-tile erp-app-tile--rose">
              <button type="button" onClick={onNavigateAging} className="erp-app-tile__main">
                <div className="erp-app-tile__top">
                  <span className="erp-app-tile__icon">
                    <BookOpen />
                  </span>
                </div>
                <div className="erp-app-tile__body">
                  <h3 className="erp-app-tile__title">Sales — Aging Report</h3>
                  <p className="erp-app-tile__desc">Unified AR aging buckets &amp; period close</p>
                </div>
              </button>
              <div className="erp-app-tile__footer">
                <span className="erp-app-tile__open">Open Aging Report →</span>
              </div>
            </div>

            {canAccounting && (
              <div className="erp-app-tile erp-app-tile--teal">
                <button type="button" onClick={() => onSetView('payment_breakdown')} className="erp-app-tile__main">
                  <div className="erp-app-tile__top">
                    <span className="erp-app-tile__icon">
                      <CreditCard />
                    </span>
                  </div>
                  <div className="erp-app-tile__body">
                    <h3 className="erp-app-tile__title">Accounting Reports</h3>
                    <p className="erp-app-tile__desc">Payment &amp; Income breakdowns, P&amp;L, Cash Flow &amp; Balance Sheet</p>
                  </div>
                </button>
                <div className="erp-app-tile__footer">
                  <span className="erp-app-tile__open">Open financial reports →</span>
                </div>
              </div>
            )}

            {canPurchasing && (
              <div className="erp-app-tile erp-app-tile--violet">
                <button type="button" onClick={() => onSetView('payable_report')} className="erp-app-tile__main">
                  <div className="erp-app-tile__top">
                    <span className="erp-app-tile__icon">
                      <DollarSign />
                    </span>
                    <span className="erp-app-tile__badge">{summary?.unpaid_payables_count ?? 0}</span>
                  </div>
                  <div className="erp-app-tile__body">
                    <h3 className="erp-app-tile__title">Purchasing — Payable Report</h3>
                    <p className="erp-app-tile__desc">Vendor bills, due dates, AP aging &amp; paid status</p>
                  </div>
                </button>
                <div className="erp-app-tile__footer">
                  <span className="erp-app-tile__open">Open payable report →</span>
                </div>
              </div>
            )}
          </div>
        </div>
      </section>
    </div>
  );
};

import React, { useCallback, useEffect, useRef, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { ChevronDown, FileSpreadsheet, Loader2, Pencil, Plus, RotateCcw, Search, Tag, Upload } from 'lucide-react';
import { useAuth } from '../../context/AuthContext';
import { useToast } from '../../context/ToastContext';
import { erpService } from '../../services';
import { canManagePurchasing } from '../../types';
import type { ErpProduct } from '../../types';
import { fmtMoney } from '../../lib/format';
import { Pagination } from '../../components/Pagination';
import { ErpProductModal } from './ProductModal';
import { ImportProductsModal } from './ImportProductsModal';
import { mergeProductCategories } from './productCategories';

const PAGE_SIZE = 20;

function getInitials(name?: string | null): string {
  const clean = String(name || '').trim();
  if (!clean) return '?';
  const parts = clean.split(/\s+/).filter(Boolean);
  if (parts.length === 1) return parts[0].slice(0, 2).toUpperCase();
  return `${parts[0][0] || ''}${parts[1][0] || ''}`.toUpperCase();
}

function avatarToneClass(seed: number | string): string {
  const n = typeof seed === 'number'
    ? Math.abs(seed)
    : Array.from(String(seed)).reduce((acc, ch) => acc + ch.charCodeAt(0), 0);
  return `cust-avatar--${n % 7}`;
}

export const ProductsPage: React.FC = () => {
  const { user } = useAuth();
  const { notify } = useToast();
  const [searchParams, setSearchParams] = useSearchParams();
  const canPurchasing = canManagePurchasing(user?.role || 'EMPLOYEE');
  const [products, setProducts] = useState<ErpProduct[]>([]);
  const [errorMsg, setErrorMsg] = useState('');
  const [categories, setCategories] = useState<string[]>(() => mergeProductCategories([]));
  const [categoryFilter, setCategoryFilter] = useState('All');
  const [q, setQ] = useState('');
  const [page, setPage] = useState(1);
  const [prodModalOpen, setProdModalOpen] = useState(false);
  const [importModalOpen, setImportModalOpen] = useState(false);
  const [editingProduct, setEditingProduct] = useState<ErpProduct | null>(null);
  const [exporting, setExporting] = useState(false);
  const [exportMenuOpen, setExportMenuOpen] = useState(false);
  const exportMenuRef = useRef<HTMLDivElement | null>(null);

  useEffect(() => {
    const act = searchParams.get('action');
    if (act === 'new' || act === 'import') {
      if (canPurchasing) {
        if (act === 'import') {
          setImportModalOpen(true);
        } else {
          setEditingProduct(null);
          setProdModalOpen(true);
        }
      }
      const next = new URLSearchParams(searchParams);
      next.delete('action');
      setSearchParams(next, { replace: true });
    }
  }, [searchParams, canPurchasing, setSearchParams]);

  const loadCategories = useCallback(() => {
    erpService.listProductCategories()
      .then((res) => setCategories(mergeProductCategories(res?.data || [])))
      .catch(() => setCategories((prev) => mergeProductCategories(prev)));
  }, []);

  useEffect(() => {
    loadCategories();
  }, [loadCategories]);

  const loadProducts = useCallback((qVal = q, catVal = categoryFilter) => {
    setErrorMsg('');
    erpService.listProducts(qVal, catVal, 5000)
      .then((res) => {
        const list = res?.data || [];
        setProducts(list);
        if (catVal === 'All' && !qVal.trim() && list.length > 0) {
          const foundCats = list
            .map((p) => String(p.collection || '').trim())
            .filter(Boolean);
          if (foundCats.length) {
            setCategories((prev) => mergeProductCategories([...prev, ...foundCats]));
          }
        }
      })
      .catch((err: any) => {
        const msg = err?.message || 'Unable to load products catalog. Please retry.';
        setErrorMsg(msg);
        notify(msg, 'error');
      });
  }, [q, categoryFilter, notify]);

  useEffect(() => {
    const t = window.setTimeout(() => loadProducts(q, categoryFilter), 250);
    return () => window.clearTimeout(t);
  }, [q, categoryFilter, loadProducts]);

  const hasFilters = q.trim().length > 0 || categoryFilter !== 'All';

  useEffect(() => {
    if (!exportMenuOpen) return;
    const onMouseDown = (e: MouseEvent) => {
      if (exportMenuRef.current && !exportMenuRef.current.contains(e.target as Node)) {
        setExportMenuOpen(false);
      }
    };
    const onKeyDown = (e: KeyboardEvent) => {
      if (e.key === 'Escape') {
        setExportMenuOpen(false);
      }
    };
    document.addEventListener('mousedown', onMouseDown);
    document.addEventListener('keydown', onKeyDown);
    return () => {
      document.removeEventListener('mousedown', onMouseDown);
      document.removeEventListener('keydown', onKeyDown);
    };
  }, [exportMenuOpen]);

  const handleExportProducts = async (format: 'xlsx' | 'xls' | 'csv', useCurrentFilters = false) => {
    if (exporting) return;
    setExportMenuOpen(false);
    setExporting(true);
    try {
      const { filename } = await erpService.downloadProductsExport({
        format,
        q: useCurrentFilters ? q : '',
        category: useCurrentFilters ? categoryFilter : 'All',
      });
      notify(`Exported ${filename}`, 'success');
    } catch (err: any) {
      notify(err?.message || 'Unable to export products list.', 'error');
    } finally {
      setExporting(false);
    }
  };

  const totalPages = Math.max(1, Math.ceil(products.length / PAGE_SIZE));
  const safePage = Math.min(Math.max(1, page), totalPages);
  const pageItems = products.slice((safePage - 1) * PAGE_SIZE, safePage * PAGE_SIZE);

  return (
    <div className="cust-page">
      <div className="cust-inner">
        <header className="cust-header">
          <div className="cust-header__titles">
            <h1 className="cust-title">Products</h1>
            <p className="cust-subtitle">Catalog SKUs, collections, unit pricing, stock quantities &amp; warehouse locations</p>
          </div>
          <div className="cust-header__actions">
            <div className="cust-split-btn" ref={exportMenuRef}>
              <button
                type="button"
                onClick={() => handleExportProducts('xlsx', false)}
                disabled={exporting}
                className="cust-btn cust-btn--export cust-split-btn__main"
                title="Export all products to a formatted Excel workbook (.xlsx)"
              >
                {exporting ? <Loader2 className="animate-spin" /> : <FileSpreadsheet />}
                <span>{exporting ? 'Exporting...' : 'Export Excel'}</span>
              </button>
              <button
                type="button"
                onClick={() => setExportMenuOpen((prev) => !prev)}
                disabled={exporting}
                className="cust-btn cust-btn--export cust-split-btn__caret"
                aria-haspopup="menu"
                aria-expanded={exportMenuOpen}
                aria-label="Export options"
                title="Choose Excel (.xlsx / .xls) or CSV format"
              >
                <ChevronDown />
              </button>

              {exportMenuOpen && (
                <div className="cust-dropdown-menu" role="menu">
                  <div className="cust-dropdown-menu__label">Export All Products</div>
                  <button
                    type="button"
                    role="menuitem"
                    className="cust-dropdown-menu__item"
                    onClick={() => handleExportProducts('xlsx', false)}
                  >
                    <span>Excel Workbook (.xlsx)</span>
                    <span className="cust-dropdown-menu__badge">Recommended</span>
                  </button>
                  <button
                    type="button"
                    role="menuitem"
                    className="cust-dropdown-menu__item"
                    onClick={() => handleExportProducts('xls', false)}
                  >
                    <span>Legacy Excel (.xls)</span>
                    <span className="cust-dropdown-menu__hint">Styled XML</span>
                  </button>
                  <button
                    type="button"
                    role="menuitem"
                    className="cust-dropdown-menu__item"
                    onClick={() => handleExportProducts('csv', false)}
                  >
                    <span>CSV File (.csv)</span>
                    <span className="cust-dropdown-menu__hint">Plain data</span>
                  </button>

                  {hasFilters && (
                    <>
                      <div className="cust-dropdown-menu__divider" />
                      <div className="cust-dropdown-menu__label">
                        Filtered Results ({products.length.toLocaleString()})
                      </div>
                      <button
                        type="button"
                        role="menuitem"
                        className="cust-dropdown-menu__item"
                        onClick={() => handleExportProducts('xlsx', true)}
                      >
                        <span>Filtered Excel (.xlsx)</span>
                      </button>
                      <button
                        type="button"
                        role="menuitem"
                        className="cust-dropdown-menu__item"
                        onClick={() => handleExportProducts('xls', true)}
                      >
                        <span>Filtered Legacy Excel (.xls)</span>
                      </button>
                      <button
                        type="button"
                        role="menuitem"
                        className="cust-dropdown-menu__item"
                        onClick={() => handleExportProducts('csv', true)}
                      >
                        <span>Filtered CSV (.csv)</span>
                      </button>
                    </>
                  )}
                </div>
              )}
            </div>

            {canPurchasing && (
              <>
                <button
                  type="button"
                  onClick={() => setImportModalOpen(true)}
                  className="cust-btn cust-btn--secondary"
                >
                  <Upload /> Import XLS / PDF
                </button>
                <button
                  type="button"
                  onClick={() => { setEditingProduct(null); setProdModalOpen(true); }}
                  className="cust-btn cust-btn--primary"
                >
                  <Plus /> New Product
                </button>
              </>
            )}
          </div>
        </header>

        <section className="cust-card">
          <div className="cust-card-head">
            <div className="cust-card-head__left">
              <span className="cust-card-icon cust-card-icon--pink"><Tag /></span>
              <div>
                <h2 className="cust-card-title">Products Catalog</h2>
                <p className="cust-card-sub">Search inventory, compare cost vs. price, and manage warehouse stock</p>
              </div>
              <span className="cust-count-pill">{products.length} products</span>
            </div>
          </div>

          {errorMsg && (
            <div className="cust-error-banner mx-5 mt-3" role="alert">
              <span>{errorMsg}</span>
              <button type="button" onClick={() => loadProducts(q, categoryFilter)} className="cust-btn cust-btn--secondary cust-btn--sm ml-auto">
                Retry
              </button>
            </div>
          )}

          <div className="cust-toolbar">
            <div className="cust-search">
              <Search />
              <input
                type="text"
                placeholder="Search SKU or Product..."
                value={q}
                onChange={(e) => {
                  setQ(e.target.value);
                  setPage(1);
                }}
                className="cust-input"
              />
            </div>
            <select
              value={categoryFilter}
              onChange={(e) => {
                setCategoryFilter(e.target.value);
                setPage(1);
              }}
              className="cust-select"
              aria-label="Filter products by category"
            >
              <option value="All">By Category: All</option>
              {categories.map((cat) => (
                <option key={cat} value={cat}>
                  {cat}
                </option>
              ))}
            </select>
            {hasFilters && (
              <button
                type="button"
                onClick={() => {
                  setQ('');
                  setCategoryFilter('All');
                  setPage(1);
                }}
                className="cust-btn cust-btn--ghost cust-btn--sm"
              >
                <RotateCcw />
                <span>Clear</span>
              </button>
            )}
          </div>

          <div className="cust-table-scroll">
            <table className="cust-table">
              <thead>
                <tr className="cust-col-row">
                  <th>SKU</th>
                  <th>Product Name</th>
                  <th>Collection</th>
                  <th className="cust-right">Price</th>
                  {canPurchasing && <th className="cust-right">Unit Cost</th>}
                  <th className="cust-right">Stock</th>
                  <th>Location</th>
                  {canPurchasing && <th className="cust-right">Action</th>}
                </tr>
              </thead>
              <tbody>
                {!pageItems.length ? (
                  <tr>
                    <td colSpan={canPurchasing ? 8 : 6} className="cust-empty-cell">
                      <div className="cust-empty-box">No products found.</div>
                    </td>
                  </tr>
                ) : (
                  pageItems.map((p, idx) => (
                    <tr key={p.id}>
                      <td>{p.sku ? <span className="cust-no-chip">{p.sku}</span> : <span className="cust-empty-dash">—</span>}</td>
                      <td>
                        <div className="cust-pharm-cell">
                          <span className={`cust-avatar ${avatarToneClass(p.id ?? idx)}`}>
                            {getInitials(p.name)}
                          </span>
                          <div className="min-w-0">
                            <span className="cust-pharm-name">{p.name}</span>
                            {p.description && p.description !== p.name && (
                              <span className="cust-sub">{p.description}</span>
                            )}
                          </div>
                        </div>
                      </td>
                      <td>
                        <span className="cust-status-pill cust-status-pill--violet">
                          {p.collection || 'GENERAL'}
                        </span>
                      </td>
                      <td className="cust-right cust-num">{fmtMoney(p.final_price)}</td>
                      {canPurchasing && <td className="cust-right cust-num">{fmtMoney(p.unit_cost || 0)}</td>}
                      <td className="cust-right cust-num">{p.stock_qty}</td>
                      <td><span className="cust-plain">{p.default_location || 'MAIN WAREHOUSE'}</span></td>
                      {canPurchasing && (
                        <td className="cust-right">
                          <button
                            type="button"
                            onClick={() => { setEditingProduct(p); setProdModalOpen(true); }}
                            className="cust-icon-btn"
                            title="Edit Product / Unit Cost"
                          >
                            <Pencil />
                          </button>
                        </td>
                      )}
                    </tr>
                  ))
                )}
              </tbody>
            </table>
          </div>
          <Pagination page={safePage} limit={PAGE_SIZE} total={products.length} onPageChange={setPage} />
        </section>
      </div>

      {canPurchasing && (
        <>
          <ErpProductModal
            open={prodModalOpen}
            product={editingProduct}
            onClose={() => { setProdModalOpen(false); setEditingProduct(null); }}
            onSaved={() => {
              loadCategories();
              loadProducts(q, categoryFilter);
            }}
          />
          <ImportProductsModal
            open={importModalOpen}
            onClose={() => setImportModalOpen(false)}
            onImported={() => {
              loadCategories();
              loadProducts(q, categoryFilter);
            }}
          />
        </>
      )}
    </div>
  );
};

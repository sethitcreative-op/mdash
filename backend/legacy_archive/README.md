# Legacy Procedural Scripts Archive (`public/table_settings/*`)

This directory stores 50 unreferenced legacy PHP scripts archived from `public/table_settings/` during Phase **M7** of the MDash optimization roadmap.

- **Access Protection**: Protected by `backend/.htaccess` (`Require all denied`) and kept outside `public/` so none of these scripts are directly web-accessible.
- **Safety Guarantee**: Zero references to any of these 50 scripts exist across `frontend/src/`, `backend/`, `public/api/`, `public/index.php`, `public/.htaccess`, or `public/access/`. All active endpoints remain routed through `/api/*` and thin controller shims in `public/table_settings/`.
- **Rollback**: To restore any script, copy `backend/legacy_archive/table_settings/<script>.php` back into `public/table_settings/<script>.php`.
- **Database Note**: No database tables (`chat`, `ticket`, `customer_payment`, etc.) were altered or dropped.

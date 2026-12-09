# MDash & OneUp ERP

Merged React + Pure-PHP architecture.

## Directory Structure

- `backend/` — Pure PHP backend (deployed inside the web root at `public_html/backend/`, blocked from direct HTTP access by its own `.htaccess`)
  - `bootstrap/` — Configuration loader (`config.php`) and PSR-style autoloader (`app.php`)
  - `database/` — MySQLi connection (`Connection.php`, `connect.php`) and SQL migrations (`migrations/`)
  - `access/` — Session bootstrap, Auth/Role/CSRF/Upload guards, AES-256-GCM crypto, text normalizer, and role-scoped access backends (`roles/AdminAccess.php`, `ReceivableAccess.php`, `OperationsAccess.php`, `AccAccess.php`, `MemAccess.php`)
  - `services/` — Domain business & SQL services (`AuthService`, `DashboardService`, `CustomerService`, `PaymentService`, `TrackerService`, `AgingReportService`, `LogsService`, `NotificationService`, `AdminOpsService`, `ErpService`, `PdfGeneratorService`)
  - `controllers/` — Thin pure-PHP HTTP controllers (`AuthController`, `DashboardController`, `CustomerController`, `PaymentController`, `TrackerController`, `AdminOpsController`, `RoleAccessController`, `NotificationController`, `ErpController`)
  - `storage/` — Protected upload storage
  - `vendor/` — PHP Composer dependencies (`smalot/pdfparser`)
- `frontend/` — React 18 + TypeScript + Vite + Tailwind CSS source
  - `src/config/` — Central API endpoint registry
  - `src/services/` — Compiled domain API services (`services/index.ts`)
  - `src/features/` — Feature-organized UI modules (`auth`, `dashboard`, `erp`, `customers`, `payments`, `trackers`, `aging`, `credit-memos`, `training`, `logs`, `users`, `junk-files`)
  - `src/components/` — Shared UI components (`AppShell`, `Modal`, `Pagination`, `StatusBadge`, `ChangePasswordModal`)
  - `src/types/` — Domain-split TypeScript types
  - `dist/` — Compiled React production bundle (`npm run build`)
- `public/` — Unified HTTP web root (also serves `frontend/dist/` assets/entry or uploaded `dist/` files)
  - `api/` — API entrypoints & front-controller router
  - `access/` — Role-scoped PHP backend endpoints (`admin`, `receivable`, `operations`, `acc`, `mem`)
  - `table_settings/` — Endpoint shims delegating to `backend/`
  - `login.php` & `index.php`

## Setup

1. Copy `config.php.example` to `config.php` (or `config.ini.example` to `config.ini`) one directory above the web root and set database, encryption/app key, and SMTP credentials.
2. Run `backend/database/migrations/001_audit_and_oneup_erp.sql` against MySQL if ERP/audit tables are not yet created.
3. Build frontend: `cd frontend && npm install && npm run build`.
4. Point Apache/Nginx document root to `public/`.

## Hostinger Deployment

1. Upload the contents of `public/` into `domains/<yourdomain>/public_html/` (including `.htaccess`).
2. Upload the contents of `frontend/dist/` (`index.html` and `assets/`) into `domains/<yourdomain>/public_html/` (or inside `public_html/dist/`).
3. Upload `backend/` into `domains/<yourdomain>/public_html/backend/` (so it sits inside the web root next to `api/`, `table_settings/`, etc.). Its `.htaccess` denies all direct web access; endpoints include it via PHP filesystem paths. The endpoint `require` lines also fall back to a sibling `../backend` layout for local development.
4. Create `domains/<yourdomain>/config.php` (from `config.php.example`) or `config.ini` (from `config.ini.example`) with your Hostinger MySQL `host` (`localhost` or the MySQL host in hPanel), `port` (`3306`), `user` (`uXXXXXXXXX_...`), `pass`, `name` (`uXXXXXXXXX_...`), `app_key` (or 64-hex-char `encryption_key`), `cors.allowed_origin`, and optional `email` SMTP credentials.
5. Import your base SQL schema and `backend/database/migrations/001_audit_and_oneup_erp.sql` in Hostinger phpMyAdmin.
6. Ensure `backend/storage/` is writable (`755`) and install PHP Composer packages (`smalot/pdfparser` and `phpmailer/phpmailer`) inside `backend/` if PDF parsing or SMTP emails are used.

# MDash & OneUp ERP — Client Demonstration & Discussion Notes

**Meeting Date:** December 17, 2026  
**Reference Document:** `MDashReact_Feedback_Explanation_12172026.pdf` (Response to Client Feedback `MDashReact 12162026`)  
**Scope:** Live walkthrough of updated modules, clarifications on client questions (#1–#26), and confirmation of pending workflow/UI decisions.

---

## 1. Meeting Objectives

1. **Demonstrate newly completed & redesigned features** (Restricted Payment Vault, Redesigned Payments table, Full CC/ACH PDF Export, PCI CVV removal, OneUp ERP Credit Memo workflow, Company Settings).
2. **Walk through answers to client questions** from `MDashReact 12162026` across Dashboard, Customers, Payments, Trackers, Aging Report, Credit Memos, and System Logs.
3. **Lock in client workflow decisions** (especially Aging Credit Memo auto vs. manual deduction, Customer form required fields, tab naming, and Payment Notes edit/delete policy).
4. **Confirm acknowledged bugs & deployment fixes** currently being resolved on the test site.

---

## 2. Pre-Demo Preparation Checklist

Run through these quick checks before sharing screen so there are no surprises during the live demo:

- [ ] **Check Test Site Server Health (Known Issues to Address/Avoid Live):**
  - **Aging Report (`/aging`):** Confirm whether the test-site `"A server error occurred while processing the request"` issue (following the recent modularization of `AgingReportService` into `aging_calculator.php`) is patched on the demo host, or prepare to explain it transparently as a known test-site issue being fixed.
  - **Invoice Email PDF Attachment:** Confirm whether the test-site `Class "Mdash\Services\ErpQuoteSalesService" not found` error is deployed/fixed before demoing Manual Charge email delivery.
- [ ] **Verify Test vs. Live Database Isolation:** Confirm on the server config that the test site database is completely isolated from Live before demonstrating **Set All Vault Passwords**.
- [ ] **Prepare Clean Test Data:**
  - Use a **newly created / valid encrypted card or ACH record** when demonstrating **Reveal Payment Vault** (avoid `RX MASTERS`, which is a legacy test record without a stored encrypted card number and displays `"Verified"`).
  - Prepare a **valid text-based PDF, CSV, or Excel template** to demonstrate the **Import CC / ACH** preview table and auto-matching (do not use a scanned image PDF).

---

## 3. Recommended Demo Flow & Talking Points

### Part 1 — Dashboard (`/dashboard`)
> *Goal: Clarify period filter behavior and explain how Dashboard recovery % differs from the Aging Report.*

- **Demo Actions:**
  - Toggle between **Today**, **Week**, **Month**, and **Year** period filters.
  - Show the **Month** selector date picker and highlight the recovery KPI (`Collections ÷ Total Sales`).
- **Talking Points (Feedback #1 & #2):**
  - **Period Filters:** Only **Month** has a date picker to choose a specific month. **Today** (current day), **Week** (Monday through today), and **Year** (Jan 1 through today) automatically track the active period.
  - **"7.2% of period sales recovered":** Calculated strictly **month-to-month**:
    `Recovery % = Collections received in selected month ÷ Total Sales in the same month`
  - Collections include **all payments received during that month**—even if they pay off an invoice from a prior month.
  - **Why Payment Terms aren't applied here:** Dashboard is designed as a fast **monthly cash-flow snapshot**, while **Aging Report** handles payment terms (`NET 15`, `NET 30`), due dates, and carry-over balances.

---

### Part 2 — Customers & Company Settings (`/customers`, `/company-settings`)
> *Goal: Show Customer 360 profile, explain tab structure, and confirm upcoming Customer form & Archive updates.*

- **Demo Actions:**
  - Open **Customers** (`/customers`) → click **Add Customer** (or Edit) to show the current form layout.
  - Open a customer's **Customer 360 modal** and switch between **Overview**, **Notes**, **Orders**, **Invoices**, **Payments**, and **Transactions**.
  - *(Optional Bonus)* Briefly show **Company Settings** (`/company-settings`) where Admin can update company name, logo, addresses, EIN/tax #, and editable support/admin emails (no longer hardcoded).
- **Talking Points (Feedback #4, #5, #6):**
  - **New Customer Form Update (Planned):** Acknowledge that **Billing Address** is currently on top and required, while Phone, Sales Rep, and ZIP are optional and Fax is missing. We will update the form so **Shipping Address** is primary for the pharmacy/delivery address (Billing Address used for banking/payment info), make the requested fields required, and add **Fax Number**. *(Confirm required fields in Section 4.)*
  - **Customer 360 Tab Confusion (Planned Rename):** Explain what each tab shows today:
    - **Payments tab** = Saved card / ACH payment profiles on file (with quick link to Customer Payment Page).
    - **Transactions tab** = Actual incoming payment transactions.
    - *Fix:* Rename these labels (e.g., **Payment Info** and **Payments**) so staff don't mix them up.
  - **Archived Customers:** Currently archiving hides the customer from the active list. Propose adding an **"Archived" filter** on the Customers page (with ability to view and restore).

---

### Part 3 — Payments, Restricted Payment Vault & PCI Security (`/payments`)
> *Goal: Showcase the Dec 16 redesign, Security Vault, Full PDF Export, and PCI compliance.*

- **Demo Actions:**
  1. Show the redesigned **Payments Directory** (`/payments`) with KPIs, **Column Filters**, **Export CSV** (masked), and compact MOP/Terms pills.
  2. Show **Add Payment Method** modal: point out that **CVV is intentionally removed** with the PCI notice.
  3. Click the **Eye (Reveal)** icon on a valid test card/ACH record → enter Vault Password → land in the **Restricted Payment Vault** (`/payments/vault/:payId`).
  4. Inside the Vault:
     - Show the **Visual Decrypted Card/Bank Card**, one-click **Copy** buttons, and structured credential fields.
     - Click **`Export Full CC/ACH Form PDF`** (unlocked full card/account number; compare with the masked `**** 4123` download available outside the vault).
     - Briefly show the **Card Charges**, **Import ACH/CC Form**, and **Audit Logs** tabs inside the Vault.
  5. Open **Customer Payment Page** (`/payments/customer/:customerId`) → show **Saved CC / ACH**, **Manual Authorization** (charging saved card/bank against open invoices or standalone), and **Charge History & Audit Logs**.
  6. Show **Set All Vault Passwords** (4-step Admin OTP + Login Password wizard) and **Payment Notes** modal.

- **Talking Points (Feedback #7–#18):**
  - **Navigation Shortcut (#7 — Planned):** Inside Customer Payment Page, the top button currently says **All Payments**; we will add a direct shortcut button back to **Customers**.
  - **"Verified" on `RX MASTERS` (#8):** Legacy/test records without a stored encrypted card number show `"Verified"`. Valid encrypted records reveal the full card or account number (demo this live with a valid record).
  - **Card Status Badge (#9 — Planned):** Right now status (`AVAILABLE` / `EXPIRED`, etc.) is in the main table column and Vault banner; we will also surface **Available / Expired** directly inside the card summary box.
  - **Eye Icon & Lockout Rules (#10 & #11):**
    - Lockout triggers after **5 failed attempts** and locks for **15 minutes** (countdown ticks down in real time, which is why the screenshot showed 12 mins).
    - **Show/Hide eye icon** will be added to the Vault Password box and Step 4 of **Set All Vault Passwords**.
    - **Test vs. Live:** Set All Vault Passwords only updates the connected database; we are double-checking server config so Test never touches Live.
  - **Payment Notes (#12 — Decision Needed):** Currently add-only to protect the audit trail (who wrote what and when). Ask if Admin edit/delete is needed.
  - **Full PDF & PCI CVV (#13 — Already Live):**
    - Regular download = masked (`**** 4123`).
    - After Vault unlock = **`Export Full CC/ACH Form PDF`** exports the full card/account number.
    - **CVV is never stored** per PCI security standards, so CVV is absent from both the form and the full PDF.
  - **Form Formatting & Auto Bank Lookup (#14 & #15 — Planned):** Adding 4-digit auto-spacing, numbers-only validation, expired date blocking, `"same as shipping"` Billing Address option, and checking routing-number auto **Bank Name** lookup for ACH.
  - **Import CC/ACH PDF (#16):** System parses the file into a preview table **before** showing the Import button. If a PDF is a scanned image or unrecognized layout, parsing fails and the Import button won't appear; valid text PDFs, CSVs, and Excel templates load the preview table and Import button.
  - **Manual Charge (#17):** Not a duplicate—this is how staff charge a saved card/bank (against an open invoice or standalone). It automatically logs to **Process Tracker** & **Transactions**, updates invoice status, and emails **Receipt + Invoice PDF**.
  - **`ErpQuoteSalesService` Error (#18 — Bug Fix):** Confirmed server/deployment class issue during invoice PDF email generation; fix in progress.

---

### Part 4 — OneUp ERP, Trackers & Credit Memos (`/erp`, `/trackers`, `/credit-memos`)
> *Goal: Clarify how Invoices, Process Tracker, Main Tracker, Transactions, and Credit Memos connect.*

- **Demo Actions:**
  - Open **OneUp ERP** (`/erp`): walk briefly through the pipeline KPIs (**Quotes → Sales Orders → Invoices → Credit Memos**), showing where **Create Credit Memo** and **Apply to Unpaid Invoices** live (`/erp?view=credit_memos`), plus **Verify Paid** permission controls.
  - Open **Trackers** (`/trackers`): click across **Main Tracker**, **Open Invoices**, **Processed Invoices**, **Process Tracker**, **Legacy Sales Orders**, and **Transactions**.
  - Open **Credit Memos** (`/credit-memos`): point out the right-side PDF icons and explain upload vs. creation.
- **Talking Points (Feedback #20, #21, #22, #24, #25):**
  - **Verify Paid vs. Process Tracker (#20):**
    - **Verify Paid** is an Accounting/Admin shortcut for external payments (bank transfers, checks).
    - **Process Tracker** is synced with Invoices: charging or marking Paid with a matching invoice # automatically sets the invoice to **Paid** and records a **Transactions** entry.
  - **6 Trackers Tabs Explained (#21):**
    - **Main Tracker:** Master list of all orders/invoices (avoid manual edits unless correcting errors).
    - **Open Invoices:** Filtered view of Main Tracker (unpaid only).
    - **Processed Invoices:** Filtered view of Main Tracker (paid invoices — rows move here automatically when settled in Process Tracker).
    - **Process Tracker:** Queue of payments to process or already processed (card/ACH/paylink/website).
    - **Legacy Sales Orders:** Pre-OneUp ERP historical orders (kept separate).
    - **Transactions vs. Processed Invoices:** **Processed Invoices** = 1 row per paid invoice; **Transactions** = 1 row per payment/charge (e.g., 2 partial payments on 1 invoice = 2 rows in Transactions, 1 row in Processed Invoices).
  - **CSV Download Bug on Open Invoices (#22 — Confirmed Bug):** Confirmed that Main Tracker, Open Invoices, and Processed Invoices currently share one export URL; will fix so each tab downloads only its own filtered records.
  - **Credit Memos Icons & Shortcut (#24 & #25):**
    - Clarify icons: Paper-with-lines = View auto-generated CM PDF; Arrow-down = Download auto-generated CM PDF; Arrow-up = Download Uploaded CM PDF *(will replace confusing arrow-up icon)*.
    - **Creating CMs:** `/credit-memos` is for uploading existing PDFs; creating & applying CMs directly in MDash is live in **OneUp ERP → Credit Memos**. *(Ask if they want a shortcut button on `/credit-memos`.)*
    - **PDF Filename (#25 — Planned):** Updating filename format from `018568.pdf` to include Pharmacy Name (e.g., `PHARMACY_NAME_CM_018568.pdf`).

---

### Part 5 — Aging Report (`/aging`)
> *Goal: Explain Credit Memo deduction logic, show Needs Review & Month Close features, and get client decision on CM application.*

- **Demo Actions:**
  - *(If test server error is resolved)* Show the **Aging Report** monthly selector, pharmacy breakdown modal (Invoices vs. Credit Memos vs. Net After CM), **Needs Review** modal, and **Close / Reopen Month**.
  - *(If still showing test server error)* Acknowledge it upfront as item #23 and explain the intended behavior.
- **Talking Points (Feedback #3 & #23):**
  - **Credit Memo Deduction (#3):**
    - When a CM is **already applied** to a specific invoice, it reduces that invoice's balance directly.
    - When a CM is **unapplied** (sitting as available pharmacy credit), it reduces the pharmacy summary (`Credit Memos -$221.00 / Net After CM $193.70`) while individual invoice balances stay whole.
  - **Server Error (#23 — Confirmed Bug):** Confirmed test-site server error when opening Aging Report; checking server logs/deployment to fix immediately.
  - **Expenses & Cash (#19):** Confirm that **Expenses & Cash / Accounting breakdowns** remain **on hold** pending more test data.

---

### Part 6 — System Logs (`/logs`)
> *Goal: Give staff a quick cheat sheet for the 5 audit tabs.*

- **Talking Points (Feedback #26):**
  - **Activity Trail:** General system activity (logins, OTP, add/edit/delete customers, invoices, payments, security actions).
  - **Card Access:** Security audit log for accounting/banking (vault unlocks, full card/bank reveals, failed password attempts, CC/ACH form exports).
  - **Aging Audits:** Aging Report actions (close/reopen month, payment terms edits, due date overrides, resolving reviews).
  - **Main Tracker:** Audit log of additions, edits, and deletions in Main Tracker.
  - **Process Tracker:** Audit log of edits, reversals/cancellations, and charges in Process Tracker.

---

## 4. Client Discussion & Decisions Needed

Use this checklist during the discussion to record the client's final answers:

| # | Module | Question for Client | Options to Decide | Client Decision |
|---|---|---|---|---|
| 1 | **Aging Report** (#3) | How should **unapplied Credit Memos** reduce invoice balances? | **Option A:** Auto-deduct from oldest open invoice (FIFO)<br>**Option B:** Keep manual selection per invoice | _[Record answer]_ |
| 2 | **Customers** (#4) | Confirm required fields for **New Customer** form (after moving **Shipping Address** to top as primary). | Require Phone, Sales Rep, ZIP? Is **Fax Number** optional or required? | _[Record answer]_ |
| 3 | **Customers** (#5) | Confirm preferred labels for the two Customer 360 tabs. | e.g., **Payment Info** (saved cards/ACH) & **Payments** (actual payments received) | _[Record answer]_ |
| 4 | **Customers** (#6) | How do you want to view/restore **archived customers**? | Confirm **"Archived" filter** on `/customers` + Restore button | _[Record answer]_ |
| 5 | **Payments** (#12) | Should **Payment Notes** allow editing/deleting? | **Option A:** Keep strictly add-only (audit trail)<br>**Option B:** Allow Edit/Delete for **Admin only** | _[Record answer]_ |
| 6 | **Credit Memos** (#24) | Would a shortcut button to **Create CM** (`OneUp ERP → Credit Memos`) on `/credit-memos` be helpful? | Yes (add shortcut button) / No (keep separate) | _[Record answer]_ |
| 7 | **Dashboard** (#1) | Are **Today / Week / Year** auto-periods + **Month** date picker sufficient for now? | Sufficient for now / Need custom date range later | _[Record answer]_ |

---

## 5. Summary Status Tracker

- **Already Live & Ready to Demo Today:**
  - Dashboard period filters & cash-flow recovery view
  - Restricted Payment Vault (`/payments/vault/:payId`) + Redesigned Payments table
  - Full CC/ACH Form PDF Export after Vault reveal + Masked PDF download outside Vault
  - PCI compliance: CVV storage & input removed
  - 4-step Admin **Set All Vault Passwords** wizard + 5-attempt / 15-min lockout protection
  - Manual Charge & Charge History syncing to Process Tracker & Transactions
  - Invoice `Verify Paid` permission guard & Process Tracker → Invoice sync
  - Create & apply Credit Memos in **OneUp ERP → Credit Memos**
  - Company Settings & Branding (editable company emails/logo)
  - 5-tab System Logs

- **Confirmed Bugs / Deployment Fixes Underway:**
  - Aging Report test-site server error (#23)
  - `Class "Mdash\Services\ErpQuoteSalesService" not found` on invoice PDF email attachment (#18)
  - CSV Download on Open Invoices / Processed Invoices exporting all of Main Tracker (#22)
  - Verify Test vs. Live DB isolation on server (#11)

- **Planned UI / Form Enhancements (Pending Confirmation Above):**
  - Customer Form: Shipping-first layout, required fields, Fax Number (#4)
  - Customer 360 tab rename (#5) & Archived Customers filter (#6)
  - Back to Customers shortcut from Payment Vault (#7)
  - Available/Expired status inside card box (#9)
  - Show/Hide eye icons on Vault Password & Bulk Reset Step 4 (#10, #11)
  - Card 4-digit spacing, expiry block, "same as shipping" Billing Address, ACH auto Bank Name lookup (#14, #15)
  - Credit Memo clearer download icon (#24) & `PHARMACY_NAME_CM_018568.pdf` filename (#25)

- **On Hold:**
  - **Expenses & Cash** (#19) — awaiting more test data.

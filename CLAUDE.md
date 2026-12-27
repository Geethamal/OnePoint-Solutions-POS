# Print Shop POS

An online point-of-sale system for the owner's printing shop: invoices, quotations, inventory and weekly and monthly sales reports.
The owner is not a programmer (cybersecurity background), and Claude writes the code. So:
- Explain changes in plain language, give step-by-step instructions for anything the owner must do, and keep code simple and readable.
- Plan first, then implement, one feature per session. Run the tests after every money-related change.
- Security is a first-class requirement (see "Security rules"). The owner can review against them.

Project folder: `C:\xampp\htdocs\print-pos` (moved here from `C:\Users\HP\projects\print-pos`).
It sits inside XAMPP's web folder, so the root `.htaccess` blocks all Apache access to it. Development does not use Apache.

## Status (2026-12-05)

Version 1 is built and tested locally. It is **not yet in daily use and not yet online**. Code is on GitHub: https://github.com/Geethamal/OnePoint-Solutions-POS (branch `main`, first commit 2026-12-05).

| Area | State |
|---|---|
| Invoices | Done: create, print A4 and 80 mm receipt, part payments, record later payment, void (admin) |
| Quotations | Done: create, print A4, convert to invoice at the quoted prices. Edit (admin, open quotations only, 2026-12-27): "Edit" on the quotation page → `/quotations/edit?id=` → `PUT /quotations/{id}`. Lines already on it are sent as `{kind:"keep", line_id, quantity}` and keep their quoted price (typed totals keep the total); new lines use today's prices. Number and date stay. Audit `quotation_edited` keeps the old lines/total/discount/customer. No DB change |
| Download PDF | Done (2026-12-27): "Download PDF" on invoice/quotation pages opens the print window with a hint to choose "Save as PDF"; the page title is set to `INV-00127 - Customer` / `QUO-00109 - Customer` while printing, so the PDF gets that name (also for Print A4 / Print receipt) |
| Customers | Done (2026-12-27): `customers` table (one per phone number, `phone_key` = last 9 digits of the first number), bills link via `documents.customer_id` and keep their own copy of name/phone/`customer_address`. New invoice/quotation: phone first (looked up as typed, fills empty name/address), "Choose customer" search, summary box (orders, unpaid, notes; spent for admin) to help decide a manual discount. Only a new bill made today updates the saved details; old bills and conversions only link. Customers tab (admin only): list sorted by spent/orders/last order, customer page with totals, history, notes, edit, "New invoice for this customer". "Find customers in existing bills" = preview then link, all-or-nothing. Cashiers: lookup/search only (max 20 results). Address prints on A4 and receipt. Live DB needs `007_customers.sql` **before** the code is deployed |
| Price calculators | Done: photocopy/printout, leaflets, business cards, lamination, stock items, typed items |
| Inventory | Done: items, stock in, corrections with reason, auto-deduct on sale, restore on void, history, low-stock warning. Category is a dropdown; admins add new ones with "+" (saved in the `settings` row `stock_categories`, merged with categories already used by items; no DB migration) |
| Excel/CSV import | Done (admin only): Expenses and Inventory "Import from Excel". Template download (.xlsx, with a "How to fill" sheet), column check, row-by-row check with Excel row numbers, preview, then all-or-nothing import. Inventory rows matching an existing item (by Code, else by name ignoring case/spaces) are restocks (`purchase` movement); others are new items. Prices of existing items change only if "Also update prices" is ticked. Expenses already saved (same date+item+amount) are warned about |
| Reports | Done: weekly, monthly or custom range; totals, money received by method, by category, by day (chart and table), top items, voids, discounts, quotations converted |
| Expenses | Done: sidebar page modelled on the owner's paper sheet; several lines per date (item, category, qty, optional unit price, amount paid, description, paid by); grouped by day with daily and monthly totals; printable; admin can void with reason; reports show expenses, expenses by category and sales minus expenses |
| Old bills | Done (2026-12-13): admin enters old paper/PDF invoices and quotations ("Enter old …" on the lists); live DB needs `005_old_documents.sql`. CSV import (2026-12-13): Invoices/Quotations → "Import CSV" (`/import`, `app/lib/import.php`): template download, check (dry run) then import all-or-nothing |
| Settings | Done: shop details (printed on documents), price list, next invoice/quotation number, staff accounts |
| Local database | Created: `print_pos` on XAMPP MariaDB, with app account `pos_app` (data rights only) |
| First admin | Created: username **`geethamal`** (login is case-insensitive) |
| Branding | Done: logo at `frontend/public/logo.png` (trimmed, 640 px) shown on login page, menu, browser tab and A4 documents; app name "OnePoint Solutions" in `frontend/lib/brand.ts`; shop details saved in Settings |
| Owner setup in Settings | Not done yet: real prices, numbering (118 / 109) |
| Online (cPanel) | Live since 2026-12-10 at onepointsolutionspos.vortexdigitallabs.org (website folder `~/onepointsolutionspos.vortexdigitallabs.org`, PHP in `~/pos-app`). Admin `geethamal` added by SQL. Auto-deploy: `.github/workflows/deploy.yml` (FTPS, two folder-limited FTP accounts, GitHub secrets); needs the one-time setup in `docs/DEPLOY.md` |

Verified (after combining with the GitHub changes, 2026-12-27): see the test counts in the latest commit message. Pricing, sheet-import and end-to-end API tests (expenses, leaflets, typed totals, old bills, CSV import of old bills, paid status, quotation links, Excel/CSV import of expenses and stock) all pass; API tests run on the test database `print_pos_test`. The frontend type-check, lint and production build are clean. The A4 invoice and quotation print on one page.

## Stack (decided by the owner; do not change or re-argue)

| Layer | Choice |
|---|---|
| Frontend | Next.js 16 (React, TypeScript, Tailwind v4) as a **static export**: plain files in `public_html` |
| Business logic | **Plain PHP 8.5, no framework (owner said no Laravel)**. JSON API under `/api/` |
| Database | MySQL / MariaDB via PDO |
| Hosting | cPanel shared hosting, latest PHP, one domain (site at `/`, API at `/api/`) |
| Local dev | PHP 8.5 built-in server on :8000 (`C:\xampp\php\php.exe`), XAMPP MariaDB 10.11 on :3306 (root has no password; local only), Next dev server on :3000 proxying `/api` to :8000 |

There is no Node server in production, so there are no Next.js server features: no SSR, API routes, middleware, proxy or server actions. All logic lives in PHP.
This Next.js version differs from older ones. Read `frontend/node_modules/next/dist/docs/` before using unfamiliar APIs. `cacheComponents` and `partialPrefetching` must stay off (static export).
Tailwind v4: shared classes (`btn-primary`, `input`, `card`, …) are declared with `@utility` in `frontend/app/globals.css`. `@layer components` + `@apply` of a custom class fails.

## Folder layout

```
print-pos/
  CLAUDE.md            this file
  .htaccess            blocks Apache access (folder is inside htdocs)
  frontend/            Next.js app → build output (out/) goes to public_html/
    app/(pos)/         logged-in pages: invoices, quotations, inventory, reports, settings
    components/        DocumentEditor, LineBuilder, DocumentView, PrintA4, PrintReceipt, DocTable, DocList
    lib/               api.ts (fetch + CSRF), format.ts (money/dates), types.ts, auth.tsx
    public/            .htaccess for the live site (HTTPS, security headers, CSP); logo.png goes here
  api/                 index.php + .htaccess → public_html/api/ (the only PHP in the web folder)
  app/                 all PHP logic and config → ~/pos-app/ on cPanel, OUTSIDE public_html
    router.php         every endpoint and who may call it
    lib/pricing.php    ALL price maths (pure functions, unit-tested)
    lib/documents.php  invoices, quotations, payments, void, numbering
    lib/stock.php      inventory and stock movements
    lib/reports.php    sales report queries
    lib/import.php     CSV import of old bills (one row per line; uses check_old_document/save_old_document)
    lib/auth.php       sessions, login lockout, CSRF, roles
    cli/create-user.php  create a staff account from the command line
    config.php         SECRET, git-ignored (config.example.php is the template)
  database/001_schema.sql   all tables; 002_expenses.sql adds expenses; 003_leaflets.sql adds the leaflet line type;
                            004_total_price.sql adds price_by + show_unit_price to lines; 005_old_documents.sql adds documents.entered_at;
                            006_payment_undo.sql adds payments.undone_at/undone_by/undo_reason
                            007_customers.sql adds customers + documents.customer_address/customer_id
                            (+ local-setup.sql: SECRET, git-ignored). New DB changes = new numbered file, applied in order.
  tests/               pricing_test.php (money logic), sheet_import_test.php (Excel/CSV import rules), customer_test.php (phone matching), api_test.php (end-to-end; TEST DATABASE ONLY)
  scripts/             start-dev.ps1, build-deploy.ps1 (makes dist/public_html.zip + dist/pos-app.zip),
                       fix-prefetch-files.php (Next.js Windows bug: nested __next.* folders → flat names, else 404),
                       make-password-sql.php (SQL to set a password in phpMyAdmin when there is no Terminal)
  .github/workflows/   deploy.yml: on push to main → tests, build, FTPS upload (never config.php/logs/sessions)
  docs/DEPLOY.md       cPanel setup, step by step
```

## Commands (run in the project folder)

- Start for testing: `powershell -ExecutionPolicy Bypass -File scripts\start-dev.ps1`, then open http://localhost:3000 (start MySQL in XAMPP Control Panel first)
- Money tests: `C:\xampp\php\php.exe tests\pricing_test.php`; import rules: `C:\xampp\php\php.exe tests\sheet_import_test.php`; phone matching: `tests\customer_test.php` (all run by build-deploy.ps1)
- API tests: ONLY against a separate test server on port **8001**, started with `POS_CONFIG_FILE` pointing to a test-database config. The script refuses any other port; the real system uses 8000. Test database: `print_pos_test` on the same local MariaDB, account `pos_test@127.0.0.1` with rights on that database only (config file kept in the session scratchpad; if it is gone, recreate the DB from database/*.sql, a new pos_test password, and users admin/admin-password-1 and cashier/cashier-pass-1 via create-user.php with POS_CONFIG_FILE set). (On 2026-12-05 a run accidentally hit the real system on 8000 and left 3 failed-login log entries for `admin`/`cashier`; nothing else changed.)
- Frontend checks (in `frontend\`): `npx tsc --noEmit`, `npx eslint .`, `npm run build`
- Package for cPanel (manual fallback): `powershell -ExecutionPolicy Bypass -File scripts\build-deploy.ps1`
- Deploy normally: push to `main` (GitHub Actions). New `database/*.sql` files must be imported in phpMyAdmin first.
- Add a staff account: `C:\xampp\php\php.exe app\cli\create-user.php <username> <admin|cashier>`

## Key decisions

**Business**
- Currency LKR, no tax.
- Invoice and quotation numbers are 5 digits (`00118`), with separate counters. An admin sets the next number to continue the paper bill books (last paper ones were invoice 00117 and quotation 00108, so the next numbers are 118 and 109). Numbers can't go back to one already used.
- Most bill lines are **typed descriptions with a unit price** (as in the owner's samples). Calculators exist for:
  - Photocopy/printout: price per copy = paper size price (A4/A3/A5/Legal) + print price (B&W or colour, one or both sides).
  - Business cards: price per card = base + both sides + full or half colour + matt or transparent lamination + corner cut.
  - Leaflets: A5 or A4 → price per leaflet from the price list (size × B&W/colour × one/both sides, 8 prices). Custom size → cashier types the size and price per leaflet (logged as a typed price). Category "Leaflets".
  - Lamination: price per piece by size (A3, A4, 4R, ID).
  - Typed prices (Typed item, custom-size leaflets) can be entered **per unit or as a line total** ("Price by" switch). With a total: the total is kept exactly, unit = total ÷ qty rounded to the cent (information only), changing qty keeps the total, and "Show unit price on printed bill" (unticked by default) prints `-` in the unit price column instead. Saved per line (`price_by`, `show_unit_price`) and carried over when a quotation is converted. Price-list lines ignore a sent total.
  - Stock items: price from inventory, reduces stock.
- All prices are set by an admin in Settings, never in code. The example prices show a warning until saved. When a new price group is added later (e.g. leaflets), a saved price list gets the example values for it until the admin saves again (`get_prices()` merges defaults).
- Roles: **admin** does everything. **Cashier** makes invoices and quotations, takes payments, gives discounts (logged) and views stock. Only admins void invoices, change prices or settings, manage stock and users, and see reports.
- Paid status (admin, 2026-12-13): payments can be dated earlier (not before the invoice date, not future; cashiers always today); "Mark as paid" = record the balance; "Mark as unpaid" / per-payment "Undo" need a reason, keep the payment row (undone_at) and recalculate paid_cents (`refresh_paid`). Reports ignore undone payments. Live DB needs `006_payment_undo.sql`.
- Quotations (admin): "Link to existing invoice" marks an open quotation converted and links an existing, unlinked, non-void invoice; "Convert" can use the paper bill's invoice number/date (same number rules as old bills, date not before the quotation, no stock change).
- Part payment is allowed: the invoice stays "unpaid" with a balance due, and payments can be recorded later. Card and bank payments cannot exceed the amount due. Change is only given for cash.
- Expenses: amount = what was actually paid (unit price optional, auto-fills amount); categories are free text with suggestions; cashiers and admins can add, only admins void; no future dates.
- Converting a quotation keeps the **quoted** prices, not today's prices.
- Old bills (entered later, admin only, `POST /invoices/old`, `/quotations/old`): own number and date (no future dates), typed lines only, no stock change. `created_at` = the bill's date (00:00), `entered_at` = when typed in (NULL for normal bills). Payment is dated on the bill date, so reports count it then. A used number is refused; a number at or past the next number moves numbering to number + 1; lower unused numbers fill gaps. Audit: `old_invoice_entered` / `old_quotation_entered`.
- CSV import (admin, `POST /documents/import` {csv, dry_run}): columns as in the template (type, number, date, customer_name, customer_details with `|` between lines, description, category, quantity, unit_price or line_total, show_unit_price, discount, amount_paid, payment_method, notes, valid_until). Dates day-first (10.12.2026). Comma or semicolon, UTF-8. Every bill gets the same checks as "Enter old invoice"; any problem → nothing saved. `*.csv` and `samples/` are git-ignored (public repo).
- Excel/CSV import of expenses and stock (admin): the browser reads the file (`frontend/lib/sheet.ts`, fflate + DOMParser, cell values only, formulas never run, size limits) and sends only headers + cell text; ALL checks are in PHP (`app/lib/sheet_import.php`, separate from the old-bills `import.php`). Max 500 rows. No database change.
- Selling more than is in stock is refused. A void puts stock back.
- Printed A4 design copies the owner's bill book: blue and yellow corner shapes, spaced title, ISSUED TO (name plus several phone lines), number and date (DD.MM.YYYY), table, totals, bank details bottom-left, phone/email/social bottom-right. Quotations show the subtotal only (plus discount/total if there is a discount). Logo = `frontend/public/logo.png`.

**Money and data rules**
- Money is stored as **integer cents** (LKR × 100). Never use floats for money.
- Prices and totals are calculated **only in PHP** (`app/lib/pricing.php`). The browser shows server-calculated previews, and any total it sends is ignored.
- An invoice, its stock changes and its payment are saved in one transaction. A failed sale changes nothing, not even the number.
- Financial records are never deleted; invoices are voided with a reason.
- Audit log covers logins, failed logins, discounts, typed prices, voids, payments, price/shop/numbering changes, stock changes and user changes.
- Times are in Asia/Colombo.

## Security rules (mandatory)

- **SQL:** PDO prepared statements only, never user input in SQL strings.
- **Passwords:** `password_hash()` / `password_verify()`, at least 10 characters. Unknown usernames take the same time as wrong passwords.
- **Sessions:** cookie `HttpOnly`, `Secure` (live), `SameSite=Strict`; new session ID on login; 2-hour idle timeout; private session folder on cPanel.
- **CSRF:** token required in the `X-CSRF-Token` header on every request that changes data, including login.
- **Authorization:** `require_login()` / `require_admin()` on every endpoint in `app/router.php`. Hiding UI is not security.
- **Validation:** all input is checked in PHP (`app/lib/validate.php`). Errors are shown as plain messages.
- **Output:** JSON only. React escapes text; never use `dangerouslySetInnerHTML`.
- **Secrets:** `app/config.php` lives outside `public_html` and is never committed or packaged (`build-deploy.ps1` checks this).
- **Database account:** the app's user has SELECT/INSERT/UPDATE/DELETE only, with no DROP/ALTER.
- **Login lockout:** 5 failures per username or 20 per IP within 15 minutes → refused for 15 minutes.
- **Errors:** never displayed on the live site; logged to `app/logs/` (web access denied).
- **Transport and headers:** HTTPS forced, HSTS, CSP, nosniff and frame-deny in `frontend/public/.htaccess`.
- **CSP inline scripts:** no `'unsafe-inline'` for scripts. `build-deploy.ps1` runs `scripts/csp-hashes.php`, which fills the `__SCRIPT_HASHES__` placeholder with SHA-256 hashes of every inline script in the build (49 across 18 pages on 2026-12-13) and stops the build on inline event handlers (`on...=`) or `javascript:` links. Always deploy from `build-deploy.ps1`, never a plain `npm run build`. Styles keep `'unsafe-inline'`. Verified in Chrome: all pages work and an injected script is refused.

## Known limits

- The A4 sheet is a flex column: the items area stretches to fill the page, so bills fit on one page up to about 13 lines (measured with discount, paid, balance, two phone lines and a note). Longer bills continue onto a second page, with the bank details only at the end. Print CSS sets `@page { size: A4; margin: 0 }` so Ctrl+P / Save as PDF also fits; the "Print receipt" button overrides it with 80 mm.
- The owner plans to replace the logo later: overwrite `frontend/public/logo.png`.
- Local MariaDB root has no password. That's fine on this laptop alone, but set one before using shared networks. The live database is separate.
- The receipt layout is untested on a real thermal printer.
- One login per browser; there is no "switch user" yet.

## Next steps

**Owner (now)**
1. Log in at http://localhost:3000 as `geethamal`. **Change the password** before going online, because it was written in a chat (Settings → Staff accounts → Reset password).
2. In Settings, enter real prices and numbering 118 / 109. Check the shop details (tagline spelled "Stationery").
3. Make a few test invoices and quotations, and print on the real A4 printer and the receipt printer.
4. After each change, ask Claude to commit and push to GitHub.

**Going online**
5. Follow `docs/DEPLOY.md`: PHP version, AutoSSL, database and user (data rights only), import the schema, `config.php` in `~/pos-app`, upload the two zips, create the admin from cPanel Terminal.
6. Turn on regular database backups and test a restore once.
7. Use the system alongside the paper bill book for 1–2 weeks before relying on it.

**Open questions (owner deferred these; current simple formulas stay until answered)**
- Does the colour or B&W print price differ by paper size (e.g. A3 colour vs A4 colour)?
- Are business cards priced per card or per box (e.g. per 100)?
- How many staff will use it? What is the receipt printer model?

**Version 2 ideas (not started)**
Job tracking (received → design → proof → print → ready → delivered), customer list with credit accounts and monthly statements, advance-payment receipts, cash drawer open/close with counted cash, an audit-log viewer screen, sending invoices by WhatsApp/email, customer file uploads.

## Working conventions

- Commit to Git after each working feature (and push when the owner asks), without committing secrets (`config.php`, `local-setup.sql`). Scan staged files for passwords before committing.
- If a push fails with "curl 55 Connection was reset", retry with `git -c http.version=HTTP/1.1 push`.
- Add or extend tests in `tests/pricing_test.php` for any money logic change.
- Never run `tests/api_test.php` against the real database.
- Keep this file updated when decisions change.

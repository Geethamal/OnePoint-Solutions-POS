<?php
// Every API address, who may use it, and what it does.
// Each route: [HTTP method, path pattern, handler]. {id} matches a number.
declare(strict_types=1);

function routes(): array
{
    return [
        // --- Login ---
        ['GET',  '/auth/me', fn () => ['user' => current_user(), 'csrf' => csrf_token()]],
        ['POST', '/auth/login', function () {
            $in = body();
            $user = login(v_str($in['username'] ?? null, 'Username', 1, 50), (string) ($in['password'] ?? ''));
            return ['user' => $user, 'csrf' => csrf_token()];
        }],
        ['POST', '/auth/logout', function () { logout(); return ['ok' => true, 'csrf' => csrf_token()]; }],

        // --- Settings (prices, shop details, numbering) ---
        ['GET', '/settings', function () {
            $user = require_login();
            return [
                'prices'              => get_prices(),
                'prices_are_examples' => prices_are_examples(),
                'shop'                => get_shop(),
                'custom_categories'   => CUSTOM_CATEGORIES,
                'sequences'           => $user['role'] === 'admin' ? get_sequences() : null,
            ];
        }],
        ['PUT', '/settings/prices', function () {
            $user = require_admin();
            $before = get_prices();
            $prices = validate_prices(body());
            save_setting('prices', $prices, (int) $user['id']);
            audit('prices_changed', 'settings', null, ['from' => $before, 'to' => $prices]);
            return ['prices' => $prices];
        }],
        ['PUT', '/settings/shop', function () {
            $user = require_admin();
            $shop = validate_shop(body());
            save_setting('shop', $shop, (int) $user['id']);
            audit('shop_details_changed', 'settings', null, $shop);
            return ['shop' => $shop];
        }],
        ['PUT', '/settings/numbering', fn () => set_sequences(body(), require_admin())],

        // --- Invoices & quotations ---
        ['POST', '/documents/import', fn () => import_old_documents(body(), require_admin())],
        ['POST', '/documents/preview', function () { require_login(); $in = body(); return preview_document($in, kept_lines_for($in)); }],

        ['GET',  '/invoices', function () { require_login(); return list_documents('invoice'); }],
        ['POST', '/invoices', fn () => create_invoice(body(), require_login())],
        ['POST', '/invoices/old', fn () => enter_old_document('invoice', body(), require_admin())],
        ['GET',  '/invoices/{id}', function (int $id) { require_login(); return get_document('invoice', $id); }],
        ['POST', '/invoices/{id}/payments', fn (int $id) => add_payment($id, body(), require_login())],
        ['POST', '/invoices/{id}/unpaid', fn (int $id) => mark_unpaid($id, body(), require_admin())],
        ['POST', '/payments/{id}/undo', fn (int $id) => undo_payment($id, body(), require_admin())],
        ['POST', '/invoices/{id}/void', fn (int $id) => void_invoice($id, body(), require_admin())],

        ['GET',  '/quotations', function () { require_login(); return list_documents('quotation'); }],
        ['POST', '/quotations', fn () => create_quotation(body(), require_login())],
        ['POST', '/quotations/old', fn () => enter_old_document('quotation', body(), require_admin())],
        ['GET',  '/quotations/{id}', function (int $id) { require_login(); return get_document('quotation', $id); }],
        ['PUT',  '/quotations/{id}', fn (int $id) => update_quotation($id, body(), require_admin())],
        ['POST', '/quotations/{id}/link', fn (int $id) => link_quotation($id, body(), require_admin())],
        ['POST', '/quotations/{id}/convert', fn (int $id) => convert_quotation($id, body(), require_login())],

        // --- Customers (lookup/search: anyone making a bill; the rest: admin) ---
        ['GET',  '/customers/lookup', fn () => lookup_customer(require_login())],
        ['GET',  '/customers/search', fn () => search_customers(require_login())],
        ['GET',  '/customers', function () { require_admin(); return list_customers(); }],
        ['POST', '/customers/find-in-bills', fn () => find_customers_in_bills(body(), require_admin())],
        ['GET',  '/customers/{id}', function (int $id) { require_admin(); return get_customer($id); }],
        ['PUT',  '/customers/{id}', fn (int $id) => update_customer($id, body(), require_admin())],

        // --- Inventory ---
        ['GET',  '/stock', function () {
            $user = require_login();
            return list_stock($user['role'] === 'admin' && query_param('all') === '1');
        }],
        ['POST', '/stock', fn () => create_stock_item(body(), require_admin())],
        ['GET',  '/stock/categories', function () { require_login(); return stock_categories(); }],
        ['POST', '/stock/categories', fn () => add_stock_category(body(), require_admin())],
        ['POST', '/stock/import', fn () => import_stock(body(), require_admin())],
        ['PUT',  '/stock/{id}', fn (int $id) => update_stock_item($id, body(), require_admin())],
        ['POST', '/stock/{id}/adjust', fn (int $id) => adjust_stock($id, body(), require_admin())],
        ['GET',  '/stock/{id}/movements', function (int $id) { require_admin(); return stock_movements($id); }],

        // --- Expenses ---
        ['GET',  '/expenses', function () { require_login(); return list_expenses(); }],
        ['POST', '/expenses', fn () => create_expenses(body(), require_login())],
        ['POST', '/expenses/import', fn () => import_expenses(body(), require_admin())],
        ['POST', '/expenses/{id}/void', fn (int $id) => void_expense($id, body(), require_admin())],

        // --- Reports ---
        ['GET', '/reports/sales', function () { require_admin(); return sales_report(); }],

        // --- Staff accounts ---
        ['GET',  '/users', function () { require_admin(); return list_users(); }],
        ['POST', '/users', fn () => create_user(body(), require_admin())],
        ['PUT',  '/users/{id}', fn (int $id) => update_user($id, body(), require_admin())],
    ];
}

/** Handle one API request from start to finish. */
function handle_request(): never
{
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
    header('Cache-Control: no-store');

    try {
        start_session();
        check_csrf();

        // "/api/invoices/12" -> "/invoices/12"
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        $path = preg_replace('#^.*?/api(?=/|$)#', '', $path, 1);
        $path = '/' . trim($path, '/');
        $method = request_method();

        $pathMatched = false;
        foreach (routes() as [$routeMethod, $pattern, $handler]) {
            $regex = '#^' . str_replace('{id}', '([1-9]\d{0,9})', $pattern) . '$#';
            if (!preg_match($regex, $path, $m)) {
                continue;
            }
            $pathMatched = true;
            if ($routeMethod !== $method) {
                continue;
            }
            $args = array_map('intval', array_slice($m, 1));
            respond($handler(...$args));
        }
        throw new ApiError($pathMatched ? 405 : 404, $pathMatched ? 'Method not allowed.' : 'Not found.');
    } catch (ApiError $e) {
        respond(['error' => $e->getMessage(), 'fields' => (object) $e->fields], $e->status);
    } catch (Throwable $e) {
        error_log(sprintf('[%s] %s in %s:%d', get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()));
        $message = config('debug') ? $e->getMessage() : 'Something went wrong on the server. It has been logged.';
        respond(['error' => $message], 500);
    }
}

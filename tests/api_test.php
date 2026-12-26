<?php
// End-to-end API test: security checks and money flows against a running server.
// ONLY run against a test database: it creates users' sales, stock items, and changes settings.
// Usage: php tests/api_test.php http://127.0.0.1:8000 <admin-user> <admin-pass> <cashier-user> <cashier-pass>
declare(strict_types=1);

[$_, $base, $adminUser, $adminPass, $cashUser, $cashPass] = $argv + array_fill(0, 6, null);
if (!$cashPass) {
    exit("Usage: php tests/api_test.php <base-url> <admin-user> <admin-pass> <cashier-user> <cashier-pass>\n");
}
// Safety: the real system runs on port 8000. Tests must use a separate test server on port 8001,
// started with POS_CONFIG_FILE pointing at a TEST database config.
if ((int) parse_url($base, PHP_URL_PORT) !== 8001) {
    exit("Refusing to run: point this at the TEST server on port 8001 (the real system uses 8000).\n");
}

/** A tiny HTTP client with its own cookie (one per simulated browser). */
final class Client
{
    private string $cookie = '';
    public string $csrf = '';
    public function __construct(private string $base) {}

    public function call(string $method, string $path, ?array $body = null, bool $sendCsrf = true): array
    {
        $headers = ['Accept: application/json'];
        if ($this->cookie) $headers[] = 'Cookie: ' . $this->cookie;
        if ($body !== null) $headers[] = 'Content-Type: application/json';
        if ($sendCsrf && $method !== 'GET') $headers[] = 'X-CSRF-Token: ' . $this->csrf;
        $ctx = stream_context_create(['http' => [
            'method' => $method, 'header' => implode("\r\n", $headers),
            'content' => $body === null ? '' : json_encode($body), 'ignore_errors' => true,
        ]]);
        $raw = file_get_contents($this->base . '/api' . $path, false, $ctx);
        $status = (int) explode(' ', $http_response_header[0])[1];
        foreach ($http_response_header as $h) {
            if (preg_match('/^Set-Cookie:\s*(POSSESSID=[^;]+)/i', $h, $m)) $this->cookie = $m[1];
        }
        $data = json_decode((string) $raw, true);
        if (is_array($data) && isset($data['csrf'])) $this->csrf = $data['csrf'];
        return [$status, $data];
    }

    public function login(string $u, string $p): array
    {
        $this->call('GET', '/auth/me');
        return $this->call('POST', '/auth/login', ['username' => $u, 'password' => $p]);
    }
}

$fails = 0;
function check(string $name, bool $ok, mixed $info = null): void
{
    global $fails;
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . ($ok || $info === null ? '' : ' -> ' . json_encode($info)) . "\n";
    if (!$ok) $fails++;
}

date_default_timezone_set('Asia/Colombo'); // the shop's time zone, same as the server config
$today = date('Y-m-d');

echo "Security\n";
$anon = new Client($base);
[$s] = $anon->call('GET', '/invoices');
check('not logged in: invoices refused (401)', $s === 401);
$anon->call('GET', '/auth/me');
[$s] = $anon->call('POST', '/auth/login', ['username' => $adminUser, 'password' => $adminPass], false);
check('login without CSRF token refused (403)', $s === 403);
[$s] = $anon->call('POST', '/auth/login', ['username' => $adminUser, 'password' => 'wrong-password']);
check('wrong password refused (401)', $s === 401);

$cash = new Client($base);
[$s, $d] = $cash->login($cashUser, $cashPass);
check('cashier can log in', $s === 200 && $d['user']['role'] === 'cashier', $d);
[$s] = $cash->call('PUT', '/settings/prices', ['print' => []]);
check('cashier cannot change prices (403)', $s === 403);
[$s] = $cash->call('GET', "/reports/sales?from=$today&to=$today");
check('cashier cannot see reports (403)', $s === 403);
[$s] = $cash->call('POST', '/stock', ['name' => 'x', 'category' => 'x', 'price_cents' => 1]);
check('cashier cannot add stock (403)', $s === 403);
[$s] = $cash->call('GET', '/users');
check('cashier cannot list users (403)', $s === 403);

$admin = new Client($base);
[$s] = $admin->login($adminUser, $adminPass);
check('admin can log in', $s === 200);

echo "Inventory\n";
[$s, $item] = $admin->call('POST', '/stock', ['name' => 'Test A4 ream ' . uniqid(), 'category' => 'Paper', 'unit' => 'ream',
    'price_cents' => 150000, 'cost_cents' => 120000, 'low_stock_level' => 2, 'quantity' => 10]);
check('admin adds stock item with 10 in stock', $s === 200 && $item['quantity'] === 10, $item);
$itemId = $item['id'];

echo "Invoices\n";
[$s, $p] = $cash->call('POST', '/documents/preview', ['lines' => [
    ['kind' => 'custom', 'description' => 'A4 B/W Bill book with numbering', 'category' => 'Bill books', 'unit_price_cents' => 60000, 'quantity' => 12],
]]);
check('preview: 600.00 x 12 = 7,200.00', $s === 200 && $p['total_cents'] === 720000, $p);

[$s, $inv] = $cash->call('POST', '/invoices', [
    'lines' => [
        ['kind' => 'item', 'stock_item_id' => $itemId, 'quantity' => 3],
        ['kind' => 'custom', 'description' => '<script>alert(1)</script> Banner', 'category' => 'Banners', 'unit_price_cents' => 250000, 'quantity' => 1],
    ],
    'total_cents' => 1, 'subtotal_cents' => 1, // a tampered browser trying to set its own total: must be ignored
    'customer_name' => 'Samantha Kumara', 'customer_phone' => "0701631555\n0779498412 (wtsapp)",
    'paid_cents' => 800000, 'payment_method' => 'cash',
]);
check('invoice saved', $s === 200, $inv);
check('server ignores total sent by browser (3x1500 + 2500 = 7,000.00)', ($inv['total_cents'] ?? 0) === 700000, $inv['total_cents'] ?? null);
check('cash 8,000 -> change 1,000.00, status paid', ($inv['change_cents'] ?? 0) === 100000 && ($inv['status'] ?? '') === 'paid');
check('two phone lines kept', ($inv['customer_phone'] ?? '') === "0701631555\n0779498412 (wtsapp)");
check('description stored as plain text', str_contains($inv['lines'][1]['description'] ?? '', '<script>'));
[$s, $stock] = $admin->call('GET', '/stock');
$row = current(array_filter($stock, fn ($r) => $r['id'] === $itemId));
check('stock reduced 10 -> 7', $row['quantity'] === 7, $row);

[$s, $seqBefore] = $admin->call('GET', '/settings');
[$s, $d] = $cash->call('POST', '/invoices', ['lines' => [['kind' => 'item', 'stock_item_id' => $itemId, 'quantity' => 100]]]);
check('selling more than in stock refused (422)', $s === 422 && str_contains($d['error'], 'Not enough stock'), $d);
[$s, $seqAfter] = $admin->call('GET', '/settings');
check('failed sale used no invoice number (rolled back)', $seqBefore['sequences']['invoice'] === $seqAfter['sequences']['invoice']);

[$s, $d] = $cash->call('POST', '/invoices', ['lines' => [['kind' => 'lamination', 'size' => 'A4', 'quantity' => 1]], 'discount_cents' => 999999]);
check('discount bigger than subtotal refused (422)', $s === 422, $d);
[$s, $d] = $cash->call('POST', '/invoices', ['lines' => [['kind' => 'lamination', 'size' => 'A4', 'quantity' => 1]], 'paid_cents' => 99999999, 'payment_method' => 'card']);
check('card payment above total refused (422)', $s === 422, $d);
[$s, $d] = $cash->call('POST', '/invoices', ['lines' => [
    ['kind' => 'leaflet', 'size' => 'A4', 'sides' => 'double', 'colour' => 'colour', 'quantity' => 100],
    ['kind' => 'leaflet', 'size' => 'Custom', 'custom_size' => 'DL 99x210mm', 'sides' => 'single', 'colour' => 'bw', 'unit_price_cents' => 450, 'quantity' => 200],
]]);
check('leaflet invoice saved: A4 from price list + custom typed price', $s === 200 && $d['lines'][0]['line_total_cents'] === 600000
    && $d['lines'][1]['description'] === 'Leaflet (DL 99x210mm), B&W, one side' && $d['total_cents'] === 690000, $d);
[$s, $d] = $cash->call('GET', '/invoices?q=' . urlencode("' OR 1=1 -- "));
check('SQL injection in search is harmless (200, no rows)', $s === 200 && $d === [], $d);

echo "Typed total price\n";
[$s, $tq] = $cash->call('POST', '/quotations', ['lines' => [
    ['kind' => 'custom', 'description' => 'Bill books', 'category' => 'Bill books', 'price_by' => 'total', 'total_cents' => 100000, 'quantity' => 3],
]]);
$tl = $tq['lines'][0] ?? [];
check('quotation keeps typed total 1,000.00, unit 333.33 hidden', $s === 200 && $tl['line_total_cents'] === 100000
    && $tl['unit_price_cents'] === 33333 && $tl['price_by'] === 'total' && $tl['show_unit_price'] === false, $tq);
[$s, $tc] = $cash->call('POST', "/quotations/{$tq['id']}/convert", []);
$tl = $tc['lines'][0] ?? [];
check('converted invoice keeps typed total and hidden unit price', $s === 200 && $tc['total_cents'] === 100000
    && $tl['price_by'] === 'total' && $tl['show_unit_price'] === false, $tc);

echo "Quotations\n";
[$s, $q] = $cash->call('POST', '/quotations', [
    'customer_name' => 'Mr. Sasindu',
    'lines' => [
        ['kind' => 'custom', 'description' => 'Laminated ID Card with Clip', 'category' => 'ID cards', 'unit_price_cents' => 7000, 'quantity' => 200],
        ['kind' => 'custom', 'description' => 'A4-size Photo', 'category' => 'Photos', 'unit_price_cents' => 50000, 'quantity' => 20],
    ],
]);
check('quotation saved with subtotal 24,000.00', $s === 200 && $q['subtotal_cents'] === 2400000 && $q['status'] === 'open', $q);
[$s, $conv] = $cash->call('POST', "/quotations/{$q['id']}/convert", ['paid_cents' => 1000000, 'payment_method' => 'bank']);
check('converted to invoice, 10,000 advance -> unpaid, balance 14,000', $s === 200 && $conv['status'] === 'unpaid' && $conv['balance_cents'] === 1400000, $conv);
[$s] = $cash->call('POST', "/quotations/{$q['id']}/convert", []);
check('cannot convert the same quotation twice (409)', $s === 409);
[$s, $paid] = $cash->call('POST', "/invoices/{$conv['id']}/payments", ['amount_cents' => 1500000, 'payment_method' => 'cash']);
check('balance paid in cash: paid, change 1,000', $s === 200 && $paid['status'] === 'paid' && $paid['change_due_cents'] === 100000, $paid);

echo "Void\n";
[$s] = $cash->call('POST', "/invoices/{$inv['id']}/void", ['reason' => 'Customer cancelled']);
check('cashier cannot void (403)', $s === 403);
[$s, $v] = $admin->call('POST', "/invoices/{$inv['id']}/void", ['reason' => 'Customer cancelled']);
check('admin voids invoice', $s === 200 && $v['status'] === 'void', $v);
[$s, $stock] = $admin->call('GET', '/stock');
$row = current(array_filter($stock, fn ($r) => $r['id'] === $itemId));
check('voiding put stock back 7 -> 10', $row['quantity'] === 10, $row);

echo "Numbering\n";
[$s, $d] = $admin->call('PUT', '/settings/numbering', ['invoice' => 1]);
check('cannot reuse an already-used number (422)', $s === 422, $d);
$next = (int) $seqAfter['sequences']['invoice'] + 500;
[$s] = $admin->call('PUT', '/settings/numbering', ['invoice' => $next]);
[$s, $inv2] = $cash->call('POST', '/invoices', ['lines' => [['kind' => 'lamination', 'size' => 'ID', 'quantity' => 2]]]);
check('numbering continues from the number set (' . str_pad((string) $next, 5, '0', STR_PAD_LEFT) . ')', ($inv2['number'] ?? '') === str_pad((string) $next, 5, '0', STR_PAD_LEFT), $inv2['number'] ?? $inv2);

echo "Reports\n";
[$s, $r] = $admin->call('GET', "/reports/sales?from=$today&to=$today");
check('report loads', $s === 200, $r);
check('voided invoice counted separately', $r['voids']['count'] >= 1);

echo "Expenses\n";
[$s, $before] = $admin->call('GET', "/expenses?from=$today&to=$today");
$baseTotal = $before['total_cents'] ?? 0;
[$s, $d] = $cash->call('POST', '/expenses', ['expense_date' => $today, 'payment_method' => 'cash', 'lines' => [
    ['item' => 'Concreat Nail - 1"', 'category' => 'Hardware', 'quantity' => 20, 'amount_cents' => 3434],
    ['item' => 'AP Cot', 'category' => 'Paint & repairs', 'quantity' => '1', 'unit_price_cents' => 70000, 'amount_cents' => 70000, 'description' => '1L'],
    ['item' => 'Paint thinner', 'category' => 'Paint & repairs', 'quantity' => '0.5', 'amount_cents' => 45000],
]]);
check('cashier records 3 expense lines', $s === 200 && $d['created'] === 3, $d);
[$s, $d] = $cash->call('POST', '/expenses', ['expense_date' => date('Y-m-d', strtotime('+3 days')), 'lines' => [['item' => 'x', 'category' => 'Other', 'amount_cents' => 100]]]);
check('future date refused (422)', $s === 422, $d);
[$s, $d] = $cash->call('POST', '/expenses', ['expense_date' => $today, 'lines' => [['item' => 'x', 'category' => 'Other', 'amount_cents' => 0]]]);
check('zero amount refused (422)', $s === 422, $d);
[$s, $d] = $cash->call('POST', '/expenses', ['expense_date' => $today, 'lines' => [['item' => 'x', 'category' => 'Other', 'quantity' => 'abc', 'amount_cents' => 100]]]);
check('bad quantity refused (422)', $s === 422, $d);
[$s, $list] = $admin->call('GET', "/expenses?from=$today&to=$today");
check('expense total adds up (+1,184.34)', ($list['total_cents'] ?? 0) === $baseTotal + 118434, $list['total_cents'] ?? $list);
$nail = current(array_filter($list['rows'], fn ($e) => $e['item'] === 'Concreat Nail - 1"' && $e['status'] === 'active'));
[$s] = $cash->call('POST', "/expenses/{$nail['id']}/void", ['reason' => 'Entered twice']);
check('cashier cannot void an expense (403)', $s === 403);
[$s] = $admin->call('POST', "/expenses/{$nail['id']}/void", ['reason' => 'Entered twice']);
[$s, $list] = $admin->call('GET', "/expenses?from=$today&to=$today");
check('voided expense no longer counted', ($list['total_cents'] ?? 0) === $baseTotal + 115000, $list['total_cents'] ?? $list);
[$s, $r] = $admin->call('GET', "/reports/sales?from=$today&to=$today");
check('sales report includes expenses', $s === 200 && $r['expenses']['total_cents'] === $list['total_cents'], $r['expenses'] ?? $r);

echo "Import from Excel\n";
$expHead = ['Date', 'Item', 'Category', 'Quantity', 'Unit price', 'Amount', 'Description', 'Paid by'];
$expRows = [
    ['20.09.2026', 'Import socket', 'Electrical', '4', '', '2,580', '', 'Cash'],
    [],
    ['21.09.2026', 'Import paint', 'Paint & repairs', '1.5', '700', '', '1L', 'bank transfer'],
];
[$s, $d] = $cash->call('POST', '/expenses/import', ['file_name' => 'x.xlsx', 'headers' => $expHead, 'rows' => $expRows]);
check('cashier cannot import expenses (403)', $s === 403);
[$s, $d] = $admin->call('POST', '/expenses/import', ['file_name' => 'x.xlsx', 'headers' => ['Date', 'Item'], 'rows' => $expRows]);
check('missing columns reported, not ok', $s === 200 && $d['ok'] === false && $d['missing_columns'] === ['Category', 'Amount'], $d);
$bad = $expRows;
$bad[] = ['31.02.2026', '', 'X', '1', '', 'abc', '', 'cheque'];
[$s, $d] = $admin->call('POST', '/expenses/import', ['file_name' => 'x.xlsx', 'headers' => $expHead, 'rows' => $bad]);
$last = end($d['rows']);
check('bad row: row number 5 and 4 errors, file not ok', $s === 200 && !$d['ok'] && $last['row'] === 5 && count($last['errors']) === 4, $d);
check('empty row skipped, Excel row numbers kept (2, 4, 5)', array_column($d['rows'], 'row') === [2, 4, 5], array_column($d['rows'], 'row'));
[$s, $d] = $admin->call('POST', '/expenses/import', ['file_name' => 'x.xlsx', 'headers' => $expHead, 'rows' => $bad, 'commit' => true]);
check('import with errors refused (422), nothing saved', $s === 422);
[$s, $d] = $admin->call('POST', '/expenses/import', ['file_name' => 'x.xlsx', 'headers' => $expHead, 'rows' => $expRows]);
check('good file: preview ok, 2 rows, total 2,580 + 1,050 = 3,630.00', $s === 200 && $d['ok'] && $d['summary']['count'] === 2 && $d['summary']['total_cents'] === 363000, $d);
[$s, $d] = $admin->call('POST', '/expenses/import', ['file_name' => 'x.xlsx', 'headers' => $expHead, 'rows' => $expRows, 'commit' => true]);
check('good file imported (2)', $s === 200 && ($d['imported'] ?? 0) === 2, $d);
[$s, $d] = $admin->call('POST', '/expenses/import', ['file_name' => 'x.xlsx', 'headers' => $expHead, 'rows' => $expRows]);
check('same file again: warned as already saved', $s === 200 && str_contains(implode(' ', $d['rows'][0]['warnings']), 'already saved'), $d);

$nm = '  ' . strtoupper($item['name']) . ' ';   // existing item, typed in capitals with extra spaces
$glue = 'IMP-' . substr(uniqid(), -6);
$stHead = ['Code', 'Name', 'Category', 'Unit', 'Cost price', 'Selling price', 'Quantity', 'Low stock level'];
[$s, $d] = $admin->call('POST', '/stock/import', ['file_name' => 's.csv', 'headers' => $stHead, 'rows' => [
    ['', $nm, '', '', '', '18.00', '5', ''],
    [$glue, "Imported glue $glue", 'Stationery', 'pcs', '80', '120', '30', '5'],
    ['', 'No price item', 'Stationery', '', '', '', '3', ''],
]]);
$r = $d['rows'] ?? [];
check('stock preview: restock matched by name (capitals/spaces ignored), 10 -> 15', ($r[0]['action'] ?? '') === 'restock' && $r[0]['before'] === 10 && $r[0]['after'] === 15, $r[0] ?? null);
check('price difference flagged (kept by default)', str_contains(implode(' ', $r[0]['warnings'] ?? []), '(kept)'), $r[0] ?? null);
check('new item planned', ($r[1]['action'] ?? '') === 'new' && $r[1]['errors'] === [], $r[1] ?? null);
check('new item without selling price is an error', in_array('Selling price is required for a new item.', $r[2]['errors'] ?? [], true), $r[2] ?? null);
$stRows = [['', $nm, '', '', '', '18.00', '5', ''], [$glue, "Imported glue $glue", 'Stationery', 'pcs', '80', '120', '30', '5']];
[$s, $d] = $admin->call('POST', '/stock/import', ['file_name' => 's.csv', 'headers' => $stHead, 'rows' => [...$stRows, $stRows[0]]]);
check('same item twice in a file is an error', !$d['ok'] && str_contains(implode(' ', $d['rows'][2]['errors']), 'Same item as row 2'), $d['rows'][2] ?? null);
[$s, $d] = $admin->call('POST', '/stock/import', ['file_name' => 's.csv', 'headers' => $stHead, 'rows' => $stRows, 'commit' => true, 'update_prices' => true]);
check('stock import saved: 1 new + 1 restock', $s === 200 && $d['summary']['new_items'] === 1 && $d['summary']['restocks'] === 1, $d);
$all = $admin->call('GET', '/stock')[1];
$a = array_values(array_filter($all, fn ($x) => $x['id'] === $item['id']))[0] ?? [];
$g = array_values(array_filter($all, fn ($x) => $x['sku'] === $glue))[0] ?? [];
check('restocked 10 -> 15 and price updated to 18.00 (box ticked)', ($a['quantity'] ?? 0) === 15 && ($a['price_cents'] ?? 0) === 1800, $a);
check('new item created with opening stock 30', ($g['quantity'] ?? 0) === 30 && ($g['price_cents'] ?? 0) === 12000, $g);
[$s, $mv] = $admin->call('GET', "/stock/{$item['id']}/movements");
check('restock recorded in item history as purchase from the file', ($mv[0]['reason'] ?? '') === 'purchase' && str_contains($mv[0]['note'] ?? '', 's.csv'), $mv[0] ?? null);
[$s, $d] = $admin->call('POST', '/stock/import', ['file_name' => 's.csv', 'headers' => $stHead, 'rows' => [['NEW-' . $glue, "imported GLUE $glue", 'Stationery', '', '', '99', '1', '']]]);
check('a new code with an existing name is refused (no duplicate items)', !$d['ok'] && str_contains(implode(' ', $d['rows'][0]['errors']), 'already exists'), $d['rows'][0] ?? null);

echo "Logout and lockout\n";
$cash->call('POST', '/auth/logout');
[$s] = $cash->call('GET', '/invoices');
check('after logout: refused (401)', $s === 401);
$brute = new Client($base);
$brute->call('GET', '/auth/me');
$user = 'nobody' . uniqid();
for ($i = 0; $i < 5; $i++) $brute->call('POST', '/auth/login', ['username' => $user, 'password' => 'guess' . $i]);
[$s] = $brute->call('POST', '/auth/login', ['username' => $user, 'password' => 'guess-again']);
check('6th wrong password in a row is locked out (429)', $s === 429);

echo $fails === 0 ? "\nAll API tests passed.\n" : "\n$fails API test(s) FAILED.\n";
exit($fails === 0 ? 0 : 1);

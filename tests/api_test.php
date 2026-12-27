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
// Stock categories ("+" button)
$cat = 'Test category ' . uniqid();
[$s] = $cash->call('POST', '/stock/categories', ['name' => $cat]);
check('cashier cannot add a category (403)', $s === 403);
[$s] = $admin->call('POST', '/stock/categories', ['name' => '   ']);
check('empty category name refused (422)', $s === 422);
[$s, $d] = $admin->call('POST', '/stock/categories', ['name' => $cat]);
check('admin adds a category', $s === 200 && $d['name'] === $cat && in_array($cat, $d['categories'], true), $d);
[$s, $d] = $admin->call('POST', '/stock/categories', ['name' => strtoupper($cat)]);
check('same category in capitals is not added twice', $s === 200 && $d['name'] === $cat
    && count(array_filter($d['categories'], fn ($c) => strcasecmp($c, $cat) === 0)) === 1, $d);
[$s, $d] = $cash->call('GET', '/stock/categories');
check('cashier can read the category list', $s === 200 && in_array($cat, $d, true), $d);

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

echo "Old bills entered later\n";
$oldLine = ['kind' => 'custom', 'description' => 'Ticket book 100 pages', 'category' => 'Printing',
            'price_by' => 'total', 'total_cents' => 250000, 'show_unit_price' => false, 'quantity' => 1];
$d3 = date('Y-m-d', strtotime('-3 days'));
$d5 = date('Y-m-d', strtotime('-5 days'));
[$s, $set] = $admin->call('GET', '/settings');
$nextInv = (int) $set['sequences']['invoice'];
$nextQuo = (int) $set['sequences']['quotation'];
$high = $nextInv + 50;

$bankOn = fn (array $rep) => (int) (array_values(array_filter($rep['payments'] ?? [], fn ($p) => $p['method'] === 'bank'))[0]['total_cents'] ?? 0);
[$s, $rBefore] = $admin->call('GET', "/reports/sales?from=$d3&to=$d3");
[$s] = $cash->call('POST', '/invoices/old', ['number' => $high, 'date' => $d3, 'lines' => [$oldLine]]);
check('cashier cannot enter old invoices (403)', $s === 403);

[$s, $old] = $admin->call('POST', '/invoices/old', ['number' => $high, 'date' => $d3, 'lines' => [$oldLine],
    'customer_name' => 'Old customer', 'paid_cents' => 125000, 'payment_method' => 'bank']);
check('admin enters old invoice with its own number and date', $s === 200
    && $old['number'] === str_pad((string) $high, 5, '0', STR_PAD_LEFT)
    && str_starts_with($old['created_at'], $d3) && $old['entered_at'] !== null, $old);
check('old invoice: part paid -> unpaid, balance 1,250.00, payment dated on the bill date',
    ($old['status'] ?? '') === 'unpaid' && $old['balance_cents'] === 125000
    && str_starts_with($old['payments'][0]['created_at'] ?? '', $d3), $old);
[$s, $set] = $admin->call('GET', '/settings');
check('numbering moves on past the old number', (int) $set['sequences']['invoice'] === $high + 1, $set['sequences']);

[$s] = $admin->call('POST', '/invoices/old', ['number' => $high, 'date' => $d3, 'lines' => [$oldLine]]);
check('same old number twice is refused (422)', $s === 422);
[$s] = $admin->call('POST', '/invoices/old', ['number' => $high + 5, 'date' => date('Y-m-d', strtotime('+1 day')), 'lines' => [$oldLine]]);
check('future date is refused (422)', $s === 422);
[$s] = $admin->call('POST', '/invoices/old', ['number' => $high + 6, 'date' => $d3,
    'lines' => [['kind' => 'lamination', 'size' => 'A4', 'quantity' => 1]]]);
check('price-list lines are refused on old bills (422)', $s === 422);
[$s, $set2] = $admin->call('GET', '/settings');
check('refused old bills do not move numbering', (int) $set2['sequences']['invoice'] === $high + 1, $set2['sequences']);

[$s, $gap] = $admin->call('POST', '/invoices/old', ['number' => $nextInv + 10, 'date' => $d5, 'lines' => [$oldLine],
    'paid_cents' => 250000, 'payment_method' => 'cash']);
check('a lower unused number (gap) can be filled in, paid in full', $s === 200 && $gap['status'] === 'paid', $gap);
[$s, $set] = $admin->call('GET', '/settings');
check('filling a gap does not change numbering', (int) $set['sequences']['invoice'] === $high + 1, $set['sequences']);

[$s, $r] = $admin->call('GET', "/reports/sales?from=$d3&to=$d3");
check('report on the bill date counts the old invoice and its payment', $s === 200
    && $r['summary']['total_cents'] - $rBefore['summary']['total_cents'] === 250000
    && $bankOn($r) - $bankOn($rBefore) === 125000, [$r['summary'], $rBefore['summary']]);

[$s, $newInv] = $cash->call('POST', '/invoices', ['lines' => [['kind' => 'lamination', 'size' => 'A4', 'quantity' => 1]]]);
check('next normal invoice continues after the old number', $s === 200
    && $newInv['number'] === str_pad((string) ($high + 1), 5, '0', STR_PAD_LEFT) && $newInv['entered_at'] === null, $newInv);

[$s, $oq] = $admin->call('POST', '/quotations/old', ['number' => $nextQuo + 3, 'date' => $d5, 'lines' => [$oldLine]]);
check('admin enters old quotation; valid 14 days from its date', $s === 200 && $oq['status'] === 'open'
    && $oq['valid_until'] === date('Y-m-d', strtotime("$d5 +14 days")) && str_starts_with($oq['created_at'], $d5), $oq);

echo "CSV import of old bills\n";
$dmy = fn (string $ymd) => date('d.m.Y', strtotime($ymd));
$i1 = $high + 100;
$i2 = $high + 101;
$q1 = $nextQuo + 50;
$head = "type,number,date,customer_name,customer_details,description,category,quantity,unit_price,line_total,show_unit_price,discount,amount_paid,payment_method,notes,valid_until\n";
$good = $head
    . "invoice,$i1,{$dmy($d3)},CSV Customer,\"12, Main Road | 0771234567\",Ticket book,Printing,1,,\"2,500.00\",no,,1250,bank,Advance note,\n"
    . "invoice,$i2,{$dmy($d5)},ABC Stores,0112345678,A4 colour printouts,Printing,50,25.00,,,,,,,\n"
    . "invoice,$i2,,,,Spiral binding,binding,2,150,,,,,,,\n"
    . "quotation,$q1,{$dmy($d5)},XYZ School,,Bill books,Bill books,10,,15000,no,500,,,,\n";

[$s, $set] = $admin->call('GET', '/settings');
$seqBeforeImport = (int) $set['sequences']['invoice'];
[$s] = $cash->call('POST', '/documents/import', ['csv' => $good, 'dry_run' => true]);
check('cashier cannot import (403)', $s === 403);

[$s, $chk] = $admin->call('POST', '/documents/import', ['csv' => $good, 'dry_run' => true]);
$totals = array_column($chk['bills'] ?? [], 'total_cents');
check('check: 3 bills, no problems, nothing saved yet', $s === 200 && $chk['bill_count'] === 3 && $chk['error_count'] === 0
    && $chk['imported'] === false, $chk);
check('check: totals 2,500.00 / 1,550.00 (2 lines) / 14,500.00 (after discount)', $totals === [250000, 155000, 1450000], $totals);
[$s, $set] = $admin->call('GET', '/settings');
check('check alone does not move numbering', (int) $set['sequences']['invoice'] === $seqBeforeImport, $set['sequences']);

$bad = $head
    . "invoice,$i1,{$dmy(date('Y-m-d', strtotime('+2 days')))},A,,X,Printing,1,100,,,,,,,\n"   // future date
    . "invoice,$high,{$dmy($d3)},B,,X,Printing,1,100,,,,,,,\n"                                    // already in system
    . "invoice,$i2,{$dmy($d3)},C,,X,Posters,1,100,,,,,,,\n"                                       // unknown category
    . "invoice,$i2,{$dmy($d5)},C,,Y,Printing,1,100,,,,,,,\n"                                      // date differs within bill
    . "quotation,$q1,{$dmy($d3)},D,,X,Printing,1,100,,,,50,cash,,\n";                             // paid on a quotation
[$s, $chk] = $admin->call('POST', '/documents/import', ['csv' => $bad, 'dry_run' => true]);
check('check finds every problem bill (4 of 4)', $s === 200 && $chk['error_count'] === 4, $chk);
[$s] = $admin->call('POST', '/documents/import', ['csv' => $bad, 'dry_run' => false]);
[$s2, $set] = $admin->call('GET', '/settings');
check('import with problems is refused and saves nothing', $s === 422 && (int) $set['sequences']['invoice'] === $seqBeforeImport, [$s, $set['sequences']]);

[$s, $imp] = $admin->call('POST', '/documents/import', ['csv' => $good, 'dry_run' => false]);
check('import saves all 3 bills', $s === 200 && $imp['imported'] === true && $imp['bill_count'] === 3, $imp);
[$s, $found] = $admin->call('GET', '/invoices?q=' . str_pad((string) $i2, 5, '0', STR_PAD_LEFT));
[$s, $doc] = $admin->call('GET', '/invoices/' . ($found[0]['id'] ?? 0));
check('imported invoice: 2 lines, dated on its date, entered later', count($doc['lines'] ?? []) === 2
    && str_starts_with($doc['created_at'] ?? '', $d5) && $doc['entered_at'] !== null && $doc['lines'][1]['category'] === 'Binding', $doc);
[$s, $found] = $admin->call('GET', '/invoices?q=' . str_pad((string) $i1, 5, '0', STR_PAD_LEFT));
[$s, $doc] = $admin->call('GET', '/invoices/' . ($found[0]['id'] ?? 0));
check('imported invoice: address and phone on separate lines, part paid by bank on its date',
    ($doc['customer_phone'] ?? '') === "12, Main Road\n0771234567" && $doc['status'] === 'unpaid'
    && $doc['payments'][0]['method'] === 'bank' && str_starts_with($doc['payments'][0]['created_at'], $d3), $doc);
[$s, $set] = $admin->call('GET', '/settings');
check('numbering continues after the highest imported number', (int) $set['sequences']['invoice'] === $i2 + 1
    && (int) $set['sequences']['quotation'] === $q1 + 1, $set['sequences']);
[$s, $chk] = $admin->call('POST', '/documents/import', ['csv' => $good, 'dry_run' => true]);
check('the same file again: every bill already in the system', $s === 200 && $chk['error_count'] === 3, $chk);
[$s, $chk] = $admin->call('POST', '/documents/import', ['csv' => str_replace(',', ';', "type,number,date,description,quantity,unit_price\ninvoice,"
    . ($i2 + 5) . ",{$dmy($d3)},Copies,2,10\n"), 'dry_run' => true]);
check('semicolon CSV (Excel regional) is read', $s === 200 && $chk['error_count'] === 0 && $chk['bills'][0]['total_cents'] === 2000, $chk);
[$s] = $admin->call('POST', '/documents/import', ['csv' => "type,number,colour\ninvoice,1,red\n", 'dry_run' => true]);
check('unknown columns refused (422)', $s === 422);

echo "Paid status (admin)\n";
$yesterday = date('Y-m-d', strtotime('-1 day'));
[$s, $rMid] = $admin->call('GET', "/reports/sales?from=$d3&to=$d3");   // includes the old invoice's 1,250.00 bank payment
[$s] = $cash->call('POST', "/invoices/{$old['id']}/payments", ['amount_cents' => 125000, 'payment_method' => 'cash', 'paid_on' => $yesterday]);
check('cashier cannot record a payment on an earlier date (403)', $s === 403);
[$s] = $admin->call('POST', "/invoices/{$old['id']}/payments", ['amount_cents' => 125000, 'payment_method' => 'cash', 'paid_on' => $d5]);
check('payment before the invoice date is refused (422)', $s === 422);
[$s, $mp] = $admin->call('POST', "/invoices/{$old['id']}/payments", ['amount_cents' => 125000, 'payment_method' => 'cash', 'paid_on' => $yesterday]);
$lastPay = end($mp['payments']);
check('mark as paid on a past date: paid, payment dated that day', $s === 200 && $mp['status'] === 'paid'
    && str_starts_with($lastPay['created_at'] ?? '', $yesterday), $mp);
[$s] = $cash->call('POST', "/invoices/{$old['id']}/unpaid", ['reason' => 'Mistake']);
check('cashier cannot mark as unpaid (403)', $s === 403);
[$s] = $admin->call('POST', "/invoices/{$old['id']}/unpaid", ['reason' => '']);
check('mark as unpaid needs a reason (422)', $s === 422);
[$s, $un] = $admin->call('POST', "/invoices/{$old['id']}/unpaid", ['reason' => 'Recorded by mistake']);
check('mark as unpaid: unpaid, nothing paid, payments kept but undone', $s === 200 && $un['status'] === 'unpaid'
    && $un['paid_cents'] === 0 && count($un['payments']) === 2
    && count(array_filter($un['payments'], fn ($p) => $p['undone_at'] !== null)) === 2, $un);
[$s] = $admin->call('POST', "/invoices/{$old['id']}/unpaid", ['reason' => 'Again']);
check('mark as unpaid with no payments left is refused (409)', $s === 409);
[$s, $r] = $admin->call('GET', "/reports/sales?from=$d3&to=$d3");
check('undone payments no longer count in the report', $s === 200 && $bankOn($rMid) - $bankOn($r) === 125000, [$r['payments'] ?? $r, $rMid['payments'] ?? null]);
[$s, $pd] = $admin->call('POST', "/invoices/{$old['id']}/payments", ['amount_cents' => 250000, 'payment_method' => 'card']);
$payId = end($pd['payments'])['id'] ?? 0;
[$s] = $cash->call('POST', "/payments/$payId/undo", ['reason' => 'Wrong card']);
check('cashier cannot undo a payment (403)', $s === 403);
[$s, $ud] = $admin->call('POST', "/payments/$payId/undo", ['reason' => 'Wrong card']);
check('undo one payment: back to unpaid, balance 2,500.00', $s === 200 && $ud['status'] === 'unpaid' && $ud['balance_cents'] === 250000, $ud);
[$s] = $admin->call('POST', "/payments/$payId/undo", ['reason' => 'Twice']);
check('the same payment cannot be undone twice (409)', $s === 409);

echo "Quotation to invoice (admin)\n";
[$s, $cq] = $cash->call('POST', '/quotations', ['lines' => [$oldLine]]);
[$s, $ci] = $cash->call('POST', "/quotations/{$cq['id']}/convert", []);
check('cashier converts a quotation (next number, today)', $s === 200 && $ci['quotation_id'] === $cq['id']
    && $ci['entered_at'] === null, $ci);
[$s, $cq2] = $cash->call('POST', '/quotations', ['lines' => [$oldLine]]);
[$s] = $cash->call('POST', "/quotations/{$cq2['id']}/convert", ['number' => $high + 200, 'date' => $today]);
check('cashier cannot choose the invoice number (403)', $s === 403);
[$s] = $admin->call('POST', "/quotations/{$oq['id']}/convert", ['number' => $high, 'date' => $d3]);
check('convert with a number already used is refused (422)', $s === 422);
[$s] = $admin->call('POST', "/quotations/{$oq['id']}/convert", ['number' => $high + 200, 'date' => date('Y-m-d', strtotime("$d5 -1 day"))]);
check('invoice date before the quotation date is refused (422)', $s === 422);
[$s, $oc] = $admin->call('POST', "/quotations/{$oq['id']}/convert", ['number' => $high + 200, 'date' => $d3,
    'paid_cents' => 250000, 'payment_method' => 'cash']);
check('admin converts an old quotation with the paper bill number and date', $s === 200
    && $oc['number'] === str_pad((string) ($high + 200), 5, '0', STR_PAD_LEFT) && str_starts_with($oc['created_at'], $d3)
    && $oc['entered_at'] !== null && $oc['status'] === 'paid' && str_starts_with($oc['payments'][0]['created_at'], $d3), $oc);

[$s, $qs] = $admin->call('GET', '/quotations?q=' . str_pad((string) $q1, 5, '0', STR_PAD_LEFT));
$q1Id = $qs[0]['id'] ?? 0;
[$s] = $cash->call('POST', "/quotations/$q1Id/link", ['invoice_number' => $i1]);
check('cashier cannot link a quotation (403)', $s === 403);
[$s] = $admin->call('POST', "/quotations/$q1Id/link", ['invoice_number' => 9_999_999]);
check('link to an invoice that is not in the system is refused (422)', $s === 422);
[$s] = $admin->call('POST', "/quotations/$q1Id/link", ['invoice_number' => (int) $ci['number']]);
check('link to an invoice already linked to another quotation is refused (422)', $s === 422);
[$s, $lk] = $admin->call('POST', "/quotations/$q1Id/link", ['invoice_number' => $i1]);
check('admin links an old quotation to its old invoice', $s === 200 && $lk['status'] === 'converted'
    && $lk['invoice_number'] === str_pad((string) $i1, 5, '0', STR_PAD_LEFT), $lk);
[$s] = $admin->call('POST', "/quotations/$q1Id/link", ['invoice_number' => $i1]);
check('a linked quotation cannot be linked again (409)', $s === 409);

echo "Customers\n";
$digits = (string) random_int(10_000_000, 99_999_999);
$ph = "07$digits";                                            // e.g. 0712345678
$spaced = substr($ph, 0, 3) . ' ' . substr($ph, 3, 3) . ' ' . substr($ph, 6);
$plus = '+94 ' . substr($ph, 1);
$line = ['kind' => 'custom', 'description' => 'Customer test', 'category' => 'Printing', 'unit_price_cents' => 10000, 'quantity' => 2];
$cash->login($cashUser, $cashPass);

[$s, $c1] = $cash->call('POST', '/invoices', ['lines' => [$line], 'customer_name' => 'Test Cust', 'customer_phone' => $spaced,
    'customer_address' => "1 Main St\nKandy", 'paid_cents' => 20000, 'payment_method' => 'cash']);
check('invoice with a new phone adds a customer and keeps the address', $s === 200 && $c1['customer_id'] !== null
    && $c1['customer_address'] === "1 Main St\nKandy", $c1);
$custId = (int) $c1['customer_id'];
[$s, $lk] = $cash->call('GET', '/customers/lookup?phone=' . urlencode($plus));
check('cashier lookup by +94 form finds them (name, address, 1 order)', $s === 200 && ($lk['id'] ?? 0) === $custId
    && $lk['name'] === 'Test Cust' && $lk['address'] === "1 Main St\nKandy" && $lk['orders'] === 1, $lk);
check('cashier lookup does not show money spent', is_array($lk) && !array_key_exists('spent_cents', $lk), $lk);
[$s, $lk] = $admin->call('GET', "/customers/lookup?phone=$ph");
check('admin lookup shows money spent', $s === 200 && ($lk['spent_cents'] ?? null) === 20000, $lk);
[$s, $lk] = $cash->call('GET', '/customers/lookup?phone=0700000');
check('lookup of a short number = no customer', $s === 200 && $lk === null, $lk);

[$s, $cq] = $cash->call('POST', '/quotations', ['lines' => [$line], 'customer_name' => 'Test Cust Ltd', 'customer_phone' => $ph]);
check('quotation with the same number (other format) links to the same customer', $s === 200 && (int) $cq['customer_id'] === $custId, $cq);
[$s, $lk] = $cash->call('GET', "/customers/lookup?phone=$ph");
check('new bill updates the saved name; empty address does not wipe it', ($lk['name'] ?? '') === 'Test Cust Ltd'
    && $lk['address'] === "1 Main St\nKandy", $lk);

[$s, $c2] = $cash->call('POST', '/invoices', ['lines' => [$line], 'customer_name' => 'Test Cust Ltd', 'customer_phone' => $ph]);
[$s, $lk] = $cash->call('GET', "/customers/lookup?phone=$ph");
check('unpaid invoice shows in the customer unpaid amount', ($lk['unpaid_cents'] ?? 0) === 20000 && $lk['orders'] === 2, $lk);

[$s, $old] = $admin->call('POST', '/invoices/old', ['number' => random_int(5_000_000, 5_999_999), 'date' => '2025-01-15',
    'lines' => [$line], 'customer_name' => 'Old Name', 'customer_phone' => $ph]);
[$s2, $lk] = $cash->call('GET', "/customers/lookup?phone=$ph");
check('old bill entered later links to the customer but does not change their name', $s === 200
    && (int) $old['customer_id'] === $custId && ($lk['name'] ?? '') === 'Test Cust Ltd', [$old['customer_id'] ?? null, $lk]);

[$s, $conv] = $cash->call('POST', "/quotations/{$cq['id']}/convert", []);
check('converted quotation: invoice keeps the customer', $s === 200 && (int) $conv['customer_id'] === $custId, $conv);

[$s, $walk] = $cash->call('POST', '/invoices', ['lines' => [$line], 'customer_name' => 'Walk in', 'customer_phone' => '12345']);
check('short phone number = walk-in, no customer', $s === 200 && $walk['customer_id'] === null, $walk);
[$s] = $cash->call('POST', '/invoices', ['lines' => [$line], 'customer_address' => str_repeat('a', 251)]);
check('address longer than 250 characters refused (422)', $s === 422);

[$s, $found] = $cash->call('GET', '/customers/search?q=' . urlencode('cust ltd'));
check('cashier search by part of the name finds them', $s === 200 && in_array($custId, array_column($found, 'id'), true), $found);
[$s, $found] = $cash->call('GET', '/customers/search?q=' . substr($ph, 3, 5));
check('search by part of the number finds them', $s === 200 && in_array($custId, array_column($found, 'id'), true), $found);
[$s] = $cash->call('GET', '/customers/search?q=a');
check('search needs at least 2 characters (422)', $s === 422);

[$s] = $cash->call('GET', '/customers');
check('cashier cannot open the customer list (403)', $s === 403);
[$s] = $cash->call('GET', "/customers/$custId");
check('cashier cannot open a customer page (403)', $s === 403);
[$s] = $cash->call('PUT', "/customers/$custId", ['phone' => $ph, 'name' => 'x']);
check('cashier cannot edit a customer (403)', $s === 403);
[$s] = $cash->call('POST', '/customers/find-in-bills', ['commit' => false]);
check('cashier cannot run find-in-bills (403)', $s === 403);

[$s, $list] = $admin->call('GET', '/customers?sort=spent&q=' . $ph);
$row = $list[0] ?? [];
check('admin list: orders, spent and unpaid', $s === 200 && ($row['id'] ?? 0) === $custId && $row['orders'] === 4
    && $row['spent_cents'] === 20000 && $row['unpaid_cents'] === 60000, $row);
[$s, $cd] = $admin->call('GET', "/customers/$custId");
check('admin customer page: history of 5 bills and totals', $s === 200 && count($cd['documents']) === 5
    && $cd['totals']['quotations_converted'] === 1 && $cd['totals']['average_cents'] === 20000 && $cd['totals']['first_order'] === '2025-01-15 00:00:00', $cd['totals'] ?? $cd);
[$s] = $admin->call('GET', '/customers?sort=nonsense');
check('bad sort refused (422)', $s === 422);

$ph2 = '07' . random_int(10_000_000, 99_999_999);
$cash->call('POST', '/invoices', ['lines' => [$line], 'customer_name' => 'Second Cust', 'customer_phone' => $ph2]);
[$s] = $admin->call('PUT', "/customers/$custId", ['name' => 'Test Cust Ltd', 'phone' => $ph2]);
check('editing to another customer\'s phone number is refused (422)', $s === 422);
[$s] = $admin->call('PUT', "/customers/$custId", ['name' => 'Test Cust Ltd', 'phone' => '123']);
check('editing to a phone without 9 digits is refused (422)', $s === 422);
[$s, $cd] = $admin->call('PUT', "/customers/$custId", ['name' => 'Test Cust Ltd', 'phone' => "$ph\n0112345678 (office)",
    'address' => '2 New Rd', 'notes' => 'Regular - 5% on bulk']);
check('admin edits details and notes', $s === 200 && $cd['notes'] === 'Regular - 5% on bulk' && $cd['address'] === '2 New Rd', $cd);
[$s, $doc] = $admin->call('GET', "/invoices/{$c1['id']}");
check('editing a customer does not change their old bill', $doc['customer_address'] === "1 Main St\nKandy"
    && $doc['customer_name'] === 'Test Cust', $doc);
[$s, $lk] = $cash->call('GET', "/customers/lookup?phone=$ph");
check('cashier sees the note while making a bill', ($lk['notes'] ?? '') === 'Regular - 5% on bulk', $lk);

[$s, $pre] = $admin->call('POST', '/customers/find-in-bills', ['commit' => false]);
check('find-in-bills preview changes nothing', $s === 200 && $pre['committed'] === false, $pre);
[$s, $done] = $admin->call('POST', '/customers/find-in-bills', ['commit' => true]);
check('find-in-bills commit links every old bill', $s === 200 && $done['committed'] === true
    && $done['bills_linked'] === $pre['bills_linked'], [$pre, $done]);
[$s, $again] = $admin->call('POST', '/customers/find-in-bills', ['commit' => false]);
check('running it again finds nothing more to do', $s === 200 && $again['bills_linked'] === 0, $again);
[$s, $q] = $admin->call('GET', '/invoices?q=' . urlencode('1 Main St'));
check('invoice search also searches the address', $s === 200 && in_array($c1['id'], array_column($q, 'id'), true));

echo "Edit quotation (admin)\n";
[$s, $eq] = $cash->call('POST', '/quotations', ['customer_name' => 'Edit Me', 'notes' => 'first', 'lines' => [
    ['kind' => 'lamination', 'size' => 'A4', 'quantity' => 2],
    ['kind' => 'custom', 'description' => 'Banner', 'category' => 'Banners', 'price_by' => 'total', 'total_cents' => 100000, 'quantity' => 3],
]]);
$lamUnit = $eq['lines'][0]['unit_price_cents'] ?? 0;
[$l1, $l2] = [$eq['lines'][0]['id'] ?? 0, $eq['lines'][1]['id'] ?? 0];
[, $set] = $admin->call('GET', '/settings');
$prices = $set['prices'];
$newPrices = $prices;
$newPrices['lamination']['A4'] += 5000;   // the price list goes up after the quotation was made
[$s] = $admin->call('PUT', '/settings/prices', $newPrices);
check('price list changed for the edit test', $s === 200);
$editBody = ['customer_name' => 'Edited Ltd', 'notes' => 'second', 'valid_until' => date('Y-m-d', strtotime('+30 days')),
    'discount_cents' => 1000, 'lines' => [
        ['kind' => 'keep', 'line_id' => $l1, 'quantity' => 4],
        ['kind' => 'keep', 'line_id' => $l2, 'quantity' => 4],
        ['kind' => 'lamination', 'size' => 'A4', 'quantity' => 1],
    ]];
[$s] = $cash->call('PUT', "/quotations/{$eq['id']}", $editBody);
check('cashier cannot edit a quotation (403)', $s === 403);
[$s, $pv] = $admin->call('POST', '/documents/preview', $editBody + ['quotation_id' => $eq['id']]);
check('preview of an edit prices kept lines at the quoted price', $s === 200
    && $pv['lines'][0]['unit_price_cents'] === $lamUnit && $pv['lines'][2]['unit_price_cents'] === $lamUnit + 5000, $pv);
[$s, $ed] = $admin->call('PUT', "/quotations/{$eq['id']}", $editBody);
$el = $ed['lines'] ?? [];
check('admin edits: kept line at quoted price, new line at today\'s price', $s === 200
    && $el[0]['unit_price_cents'] === $lamUnit && $el[0]['line_total_cents'] === $lamUnit * 4
    && $el[2]['unit_price_cents'] === $lamUnit + 5000, $ed);
check('typed total kept when quantity changes (1,000.00 for 4)', ($el[1]['line_total_cents'] ?? 0) === 100000
    && $el[1]['unit_price_cents'] === 25000 && $el[1]['description'] === 'Banner', $el);
check('edit keeps number, changes customer/notes/discount/total', $ed['number'] === $eq['number']
    && $ed['customer_name'] === 'Edited Ltd' && $ed['notes'] === 'second' && $ed['discount_cents'] === 1000
    && $ed['total_cents'] === $lamUnit * 5 + 5000 + 100000 - 1000 && $ed['status'] === 'open', $ed);
$admin->call('PUT', '/settings/prices', $prices);
[$s] = $admin->call('PUT', "/quotations/{$eq['id']}", ['lines' => [['kind' => 'keep', 'line_id' => $l1, 'quantity' => 1]]]);
check('old line ids are gone after an edit (422)', $s === 422);
[$s] = $cash->call('POST', '/quotations', ['lines' => [['kind' => 'keep', 'line_id' => $el[0]['id'] ?? 0, 'quantity' => 1]]]);
check('a "keep" line on a new quotation is refused (422)', $s === 422);
[$s] = $cash->call('POST', '/invoices', ['lines' => [['kind' => 'keep', 'line_id' => $el[0]['id'] ?? 0, 'quantity' => 1]]]);
check('a "keep" line on an invoice is refused (422)', $s === 422);
[$s, $ec] = $cash->call('POST', "/quotations/{$eq['id']}/convert", []);
check('edited quotation converts at the edited prices', $s === 200 && $ec['total_cents'] === $ed['total_cents'], $ec);
[$s] = $admin->call('PUT', "/quotations/{$eq['id']}", $editBody);
check('a converted quotation cannot be edited (409)', $s === 409);
[$s] = $admin->call('PUT', "/quotations/{$ec['id']}", $editBody);
check('an invoice cannot be edited through the quotation route (404)', $s === 404);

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

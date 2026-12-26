<?php
// Checks the Excel/CSV import rules (column matching, money, dates, expense rows). Run:  php tests/import_test.php
declare(strict_types=1);

date_default_timezone_set('Asia/Colombo');
require __DIR__ . '/../app/lib/http.php';
require __DIR__ . '/../app/lib/validate.php';
require __DIR__ . '/../app/lib/expenses.php';
require __DIR__ . '/../app/lib/import.php';

$failures = 0;
function check(string $name, mixed $actual, mixed $expected): void
{
    global $failures;
    if ($actual === $expected) {
        echo "  ok   $name\n";
    } else {
        $failures++;
        echo "  FAIL $name: expected " . var_export($expected, true) . ', got ' . var_export($actual, true) . "\n";
    }
}
function check_error(string $name, callable $fn, string $contains): void
{
    try {
        $fn();
        check($name, 'no error', "error containing '$contains'");
    } catch (ApiError $e) {
        check($name, str_contains($e->getMessage(), $contains), true);
    }
}

echo "Columns\n";
$m = import_map_columns(['Date', ' item ', 'CATEGORY', 'Qty', 'Unit Price', 'Amount (Rs)', 'Notes', 'Paid by', 'Colour'], EXPENSE_IMPORT_COLUMNS);
check('headers matched ignoring case/spaces/aliases', [$m['map']['date'], $m['map']['item'], $m['map']['quantity'], $m['map']['unit_price']], [0, 1, 3, 4]);
check('"Amount (Rs)" is not a known name, so Amount is missing', $m['missing'], ['Amount']);
check('unknown columns are listed as ignored', $m['ignored'], ['Amount (Rs)', 'Colour']);
$m = import_map_columns(['Date', 'Item', 'Category', 'Amount', 'amount'], EXPENSE_IMPORT_COLUMNS);
check('the same column twice is an error', $m['errors'], ['The column "Amount" appears twice.']);
$m = import_map_columns(['Item name', 'Qty'], STOCK_IMPORT_COLUMNS);
check('stock: Name and Quantity are enough', [$m['missing'], $m['map']], [[], ['name' => 0, 'quantity' => 1]]);
$m = import_map_columns(['Code', 'Category'], STOCK_IMPORT_COLUMNS);
check('stock: missing Name and Quantity reported', $m['missing'], ['Name', 'Quantity']);

echo "Money\n";
check('plain number', import_money('1250', 'Amount'), 125000);
check('commas and cents', import_money('1,250.50', 'Amount'), 125050);
check('Rs. prefix', import_money('Rs. 700', 'Amount'), 70000);
check('LKR prefix', import_money('LKR 15494.29', 'Amount'), 1549429);
check('Excel float noise rounded', import_money('15494.290000000001', 'Amount'), 1549429);
check('one decimal', import_money('0.5', 'Amount'), 50);
check('empty is null', import_money('', 'Amount'), null);
check_error('negative refused', fn () => import_money('-50', 'Amount'), 'Amount must be an amount');
check_error('three decimals refused', fn () => import_money('12.345', 'Amount'), 'Amount must be an amount');
check_error('text refused', fn () => import_money('free', 'Amount'), 'Amount must be an amount');
check_error('formula text refused', fn () => import_money('=SUM(A1:A3)', 'Amount'), 'Amount must be an amount');

echo "Dates\n";
check('25.09.2026', import_date('25.09.2026', 'Date'), '2026-09-25');
check('5/9/2026', import_date('5/9/2026', 'Date'), '2026-09-05');
check('2026-09-25', import_date('2026-09-25', 'Date'), '2026-09-25');
check('Excel day number 46290', import_date('46290', 'Date'), '2026-09-25');
check_error('31.02.2026 is not a real date', fn () => import_date('31.02.2026', 'Date'), 'not a real date');
check_error('words refused', fn () => import_date('last Monday', 'Date'), 'must be a date');

echo "Whole numbers\n";
check('5', import_int('5', 'Quantity', 0, 100, 0), 5);
check('Excel "5.0"', import_int('5.0', 'Quantity', 0, 100, 0), 5);
check('empty gives default', import_int('', 'Quantity', 0, 100, 0), 0);
check_error('2.5 refused', fn () => import_int('2.5', 'Quantity', 0, 100, 0), 'whole number');
check_error('negative refused', fn () => import_int('-1', 'Quantity', 0, 100, 0), 'between 0 and 100');
check_error('huge number refused', fn () => import_int('99999999999999999999', 'Quantity', 0, 100, 0), 'whole number');

echo "Expense rows\n";
$ok = ['date' => '20.09.2026', 'item' => 'ORG CA 13A Socket', 'category' => 'Electrical', 'quantity' => '4',
       'unit_price' => '', 'amount' => '2,580', 'description' => '', 'paid_by' => 'cash'];
$r = import_expense_row($ok);
check('good row has no errors', $r['errors'], []);
check('good row values', [$r['data']['expense_date'], $r['data']['amount_cents'], $r['data']['quantity'], $r['data']['payment_method']],
      ['2026-09-20', 258000, '4', 'cash']);
$r = import_expense_row(['amount' => ''] + ['unit_price' => '700', 'quantity' => '1.5'] + $ok);
check('empty amount = quantity x unit price (1.5 x 700 = 1,050)', $r['data']['amount_cents'] ?? null, 105000);
$r = import_expense_row(['quantity' => ''] + $ok);
check('empty quantity = 1', $r['data']['quantity'] ?? null, '1');
$r = import_expense_row(['paid_by' => 'Bank transfer'] + $ok);
check('"Bank transfer" = bank', $r['data']['payment_method'] ?? null, 'bank');
$r = import_expense_row(['date' => '01.01.2099', 'item' => '', 'amount' => 'abc', 'paid_by' => 'cheque'] + $ok);
check('every problem in a row is reported', count($r['errors']), 4);
check('row with errors gives no data', $r['data'], null);
$r = import_expense_row(['amount' => '0'] + $ok);
check('zero amount refused', $r['errors'], ['Amount must be more than 0.']);
$r = import_expense_row(['amount' => '', 'unit_price' => ''] + $ok);
check('no amount and no unit price refused', $r['errors'], ['Amount is required (or give Quantity and Unit price).']);

echo $failures === 0 ? "\nAll tests passed.\n" : "\n$failures test(s) FAILED.\n";
exit($failures === 0 ? 0 : 1);

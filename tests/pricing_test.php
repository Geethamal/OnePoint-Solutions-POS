<?php
// Checks the money maths. Run:  php tests/pricing_test.php
declare(strict_types=1);

require __DIR__ . '/../app/lib/http.php';
require __DIR__ . '/../app/lib/validate.php';
require __DIR__ . '/../app/lib/settings.php';
require __DIR__ . '/../app/lib/pricing.php';
require __DIR__ . '/../app/lib/documents.php';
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

$prices = default_prices();
$noStock = fn (int $id) => null;
$stock = fn (int $id) => $id === 7
    ? ['id' => 7, 'name' => 'Pen (blue)', 'category' => 'Stationery', 'price_cents' => 3500, 'is_active' => true]
    : null;

echo "Photocopy / printout\n";
// A4 paper Rs 2.00 + B&W double Rs 8.00 = Rs 10.00 per copy, x 25 = Rs 250.00
$l = price_line(['kind' => 'print', 'service' => 'photocopy', 'size' => 'A4', 'sides' => 'double', 'colour' => 'bw', 'quantity' => 25], $prices, $noStock);
check('A4 B&W double unit', $l['unit_price_cents'], 1000);
check('A4 B&W double total', $l['line_total_cents'], 25000);
check('category', $l['category'], 'Photocopies');
check('description', $l['description'], 'Photocopy A4, B&W, both sides');
// A3 Rs 4.00 + colour single Rs 30.00 = Rs 34.00
$l = price_line(['kind' => 'print', 'service' => 'printout', 'size' => 'A3', 'sides' => 'single', 'colour' => 'colour', 'quantity' => '3'], $prices, $noStock);
check('A3 colour single unit', $l['unit_price_cents'], 3400);
check('quantity given as text "3"', $l['line_total_cents'], 10200);
check_error('unknown paper size refused', fn () => price_line(['kind' => 'print', 'service' => 'printout', 'size' => 'B5', 'sides' => 'single', 'colour' => 'bw', 'quantity' => 1], $prices, $noStock), 'Paper size');

echo "Business cards\n";
// base 10.00 + double 5.00 + full colour 15.00 + matt 5.00 + corner 2.00 = 37.00
$l = price_line(['kind' => 'card', 'sides' => 'double', 'colour' => 'full', 'lamination' => 'matt', 'corner_cut' => true, 'quantity' => 100], $prices, $noStock);
check('all options unit', $l['unit_price_cents'], 3700);
check('all options total', $l['line_total_cents'], 370000);
// base 10.00 + single 0 + half 8.00 + none 0 + no corner 0 = 18.00
$l = price_line(['kind' => 'card', 'sides' => 'single', 'colour' => 'half', 'lamination' => 'none', 'corner_cut' => false, 'quantity' => 1], $prices, $noStock);
check('no options unit', $l['unit_price_cents'], 1800);
check_error('corner_cut must be true/false', fn () => price_line(['kind' => 'card', 'sides' => 'single', 'colour' => 'half', 'lamination' => 'none', 'corner_cut' => 'yes', 'quantity' => 1], $prices, $noStock), 'Corner cut');

echo "Lamination\n";
$l = price_line(['kind' => 'lamination', 'size' => 'ID', 'quantity' => 200], $prices, $noStock);
check('ID x 200', $l['line_total_cents'], 800000);

echo "Leaflets
";
$l = price_line(['kind' => 'leaflet', 'size' => 'A4', 'sides' => 'double', 'colour' => 'colour', 'quantity' => 500], $prices, $noStock);
check('A4 colour both sides: unit from price list', $l['unit_price_cents'], 6000);
check('A4 colour both sides x 500', $l['line_total_cents'], 3000000);
check('leaflet category', $l['category'], 'Leaflets');
check('leaflet description', $l['description'], 'Leaflet A4, Colour, both sides');
$l = price_line(['kind' => 'leaflet', 'size' => 'A5', 'sides' => 'single', 'colour' => 'bw', 'quantity' => 1000, 'unit_price_cents' => 1], $prices, $noStock);
check('A5 ignores a typed price', $l['unit_price_cents'], 500);
$l = price_line(['kind' => 'leaflet', 'size' => 'Custom', 'custom_size' => 'DL 99x210mm', 'sides' => 'single', 'colour' => 'bw', 'unit_price_cents' => 450, 'quantity' => 200], $prices, $noStock);
check('custom size uses typed price', $l['line_total_cents'], 90000);
check('custom size in description', $l['description'], 'Leaflet (DL 99x210mm), B&W, one side');
check_error('custom size needs the size', fn () => price_line(['kind' => 'leaflet', 'size' => 'Custom', 'sides' => 'single', 'colour' => 'bw', 'unit_price_cents' => 450, 'quantity' => 1], $prices, $noStock), 'Leaflet size');
check_error('custom size needs a price', fn () => price_line(['kind' => 'leaflet', 'size' => 'Custom', 'custom_size' => 'DL', 'sides' => 'single', 'colour' => 'bw', 'quantity' => 1], $prices, $noStock), 'Price per leaflet');
check_error('A3 leaflet refused', fn () => price_line(['kind' => 'leaflet', 'size' => 'A3', 'sides' => 'single', 'colour' => 'bw', 'quantity' => 1], $prices, $noStock), 'Leaflet size');

echo "Typed total price\n";
$l = price_line(['kind' => 'custom', 'description' => 'Bill books', 'category' => 'Bill books', 'price_by' => 'total', 'total_cents' => 100000, 'quantity' => 3], $prices, $noStock);
check('typed total kept exactly (1,000.00 for 3)', $l['line_total_cents'], 100000);
check('price each worked out and rounded (333.33)', $l['unit_price_cents'], 33333);
check('marked as priced by total', $l['price_by'], 'total');
check('unit price hidden on print by default', $l['show_unit_price'], false);
$l = price_line(['kind' => 'custom', 'description' => 'X', 'category' => 'Other', 'price_by' => 'total', 'total_cents' => 200, 'show_unit_price' => true, 'quantity' => 3], $prices, $noStock);
check('2.00 for 3 rounds to 0.67 each', $l['unit_price_cents'], 67);
check('can choose to show unit price', $l['show_unit_price'], true);
$l = price_line(['kind' => 'custom', 'description' => 'X', 'category' => 'Other', 'price_by' => 'total', 'total_cents' => 100000, 'unit_price_cents' => 1, 'quantity' => 4], $prices, $noStock);
check('typed total ignores a unit price sent with it', [$l['unit_price_cents'], $l['line_total_cents']], [25000, 100000]);
$l = price_line(['kind' => 'custom', 'description' => 'X', 'category' => 'Other', 'unit_price_cents' => 60000, 'quantity' => 2], $prices, $noStock);
check('unit price mode unchanged, unit shown', [$l['line_total_cents'], $l['price_by'], $l['show_unit_price']], [120000, 'unit', true]);
$l = price_line(['kind' => 'leaflet', 'size' => 'Custom', 'custom_size' => 'DL', 'sides' => 'single', 'colour' => 'bw', 'price_by' => 'total', 'total_cents' => 500000, 'quantity' => 1000], $prices, $noStock);
check('custom leaflet by total', [$l['unit_price_cents'], $l['line_total_cents']], [500, 500000]);
$l = price_line(['kind' => 'leaflet', 'size' => 'A4', 'sides' => 'single', 'colour' => 'bw', 'price_by' => 'total', 'total_cents' => 1, 'quantity' => 10], $prices, $noStock);
check('price-list leaflet ignores a typed total', $l['line_total_cents'], 8000);
$l = price_line(['kind' => 'print', 'service' => 'photocopy', 'size' => 'A4', 'sides' => 'single', 'colour' => 'bw', 'price_by' => 'total', 'total_cents' => 1, 'quantity' => 10], $prices, $noStock);
check('photocopy ignores a typed total', $l['line_total_cents'], 7000);
check_error('typed total needs a total', fn () => price_line(['kind' => 'custom', 'description' => 'X', 'category' => 'Other', 'price_by' => 'total', 'quantity' => 1], $prices, $noStock), 'Total price');
check_error('bad price_by refused', fn () => price_line(['kind' => 'custom', 'description' => 'X', 'category' => 'Other', 'price_by' => 'free', 'unit_price_cents' => 1, 'quantity' => 1], $prices, $noStock), 'Price by');
check_error('show_unit_price must be true/false', fn () => price_line(['kind' => 'custom', 'description' => 'X', 'category' => 'Other', 'price_by' => 'total', 'total_cents' => 5, 'show_unit_price' => 'no', 'quantity' => 1], $prices, $noStock), 'Show unit price');

echo "Stock item and typed item\n";
$l = price_line(['kind' => 'item', 'stock_item_id' => 7, 'quantity' => 4], $prices, $stock);
check('stock item price from inventory', $l['line_total_cents'], 14000);
check('stock item id kept', $l['stock_item_id'], 7);
check_error('missing stock item refused', fn () => price_line(['kind' => 'item', 'stock_item_id' => 99, 'quantity' => 1], $prices, $stock), 'does not exist');
$l = price_line(['kind' => 'custom', 'description' => 'A4 B/W Bill book with numbering', 'unit_price_cents' => 60000, 'category' => 'Bill books', 'quantity' => 12], $prices, $noStock);
check('bill book 600.00 x 12 = 7200.00', $l['line_total_cents'], 720000);

echo "Quantity limits\n";
foreach ([0, -1, 1.5, '2a', 100001, true] as $bad) {
    check_error('quantity ' . var_export($bad, true) . ' refused', fn () => price_line(['kind' => 'lamination', 'size' => 'A4', 'quantity' => $bad], $prices, $noStock), 'Quantity');
}

echo "Whole document\n";
$doc = price_document([
    ['kind' => 'custom', 'description' => 'Laminated ID Card with Clip', 'unit_price_cents' => 7000, 'category' => 'ID cards', 'quantity' => 200],
    ['kind' => 'custom', 'description' => 'A4-size Photo', 'unit_price_cents' => 50000, 'category' => 'Photos', 'quantity' => 20],
], 150000, $prices, $noStock);
check('subtotal 24,000.00', $doc['subtotal_cents'], 2400000);
check('discount', $doc['discount_cents'], 150000);
check('total after discount', $doc['total_cents'], 2250000);
check_error('discount above subtotal refused', fn () => price_document([['kind' => 'lamination', 'size' => 'A4', 'quantity' => 1]], 10001, $prices, $noStock), 'Discount');
check_error('empty bill refused', fn () => price_document([], 0, $prices, $noStock), 'at least one');
check_error('error names the line', fn () => price_document([['kind' => 'lamination', 'size' => 'A4', 'quantity' => 1], ['kind' => 'lamination', 'size' => 'XX', 'quantity' => 1]], 0, $prices, $noStock), 'Line 2');

echo "Payments and change\n";
$p = apply_payment(720000, 1000000, 'cash');
check('cash 10,000 for 7,200: applied', $p['applied'], 720000);
check('cash 10,000 for 7,200: change 2,800', $p['change'], 280000);
$p = apply_payment(720000, 300000, 'bank');
check('part payment applied', $p['applied'], 300000);
check('no change on part payment', $p['change'], 0);
check_error('card cannot exceed amount due', fn () => apply_payment(720000, 800000, 'card'), 'cannot be more');
check_error('method required when paying', fn () => apply_payment(720000, 100, null), 'Payment method');
check('nothing paid', apply_payment(720000, 0, null)['applied'], 0);

echo "Numbering\n";
check('5-digit number', format_number(118), '00118');

echo "CSV import amounts and dates\n";
check('2500 -> 250000 cents', import_money('2500'), 250000);
check('2,500.00 -> 250000 cents', import_money('2,500.00'), 250000);
check('Rs. 1,234.5 -> 123450 cents', import_money('Rs. 1,234.5'), 123450);
check('0.07 -> 7 cents (no float rounding)', import_money('0.07'), 7);
check('empty amount -> 0', import_money(''), 0);
check('three decimals refused', import_money('10.005'), null);
check('negative refused', import_money('-50'), null);
check('text refused', import_money('abc'), null);
check('10.12.2026 is 10 December', import_date('10.12.2026'), '2026-12-10');
check('10/12/2026 is 10 December', import_date('10/12/2026'), '2026-12-10');
check('2026-12-10 kept', import_date('2026-12-10'), '2026-12-10');
check('31.02.2026 refused', import_date('31.02.2026'), null);
check('12/31/2026 (US order) refused', import_date('12/31/2026'), null);
$errs = [];
check('typed total line kept exactly', import_line(['description' => 'Ticket book', 'quantity' => '3', 'line_total' => '1,000.00'], 2, $errs),
      ['kind' => 'custom', 'description' => 'Ticket book', 'category' => 'Other', 'quantity' => 3,
       'price_by' => 'total', 'total_cents' => 100000, 'show_unit_price' => false]);
check('unit price line', import_line(['description' => 'Copies', 'quantity' => '50', 'unit_price' => '25', 'category' => 'printing'], 3, $errs),
      ['kind' => 'custom', 'description' => 'Copies', 'category' => 'Printing', 'quantity' => 50, 'price_by' => 'unit', 'unit_price_cents' => 2500]);
check('no errors so far', $errs, []);
import_line(['description' => 'X', 'quantity' => '2', 'unit_price' => '100', 'line_total' => '150'], 4, $errs);
check('unit x qty must match total', count($errs) === 1 && str_contains($errs[0], 'Row 4'), true);

echo $failures === 0 ? "\nAll tests passed.\n" : "\n$failures test(s) FAILED.\n";
exit($failures === 0 ? 0 : 1);

<?php
// Turns what the cashier picked into priced invoice/quotation lines.
// This is the ONLY place prices are calculated: the browser just shows the results.
// The functions here don't touch the database, so tests/pricing_test.php can check them directly.
declare(strict_types=1);

const MAX_QUANTITY     = 100_000;
const MAX_LINES        = 200;
const CUSTOM_CATEGORIES = ['Printing', 'Photos', 'ID cards', 'Banners', 'Binding', 'Bill books', 'IT services', 'Stationery', 'Other'];

/**
 * Price one line.
 *
 * @param array    $in        what the browser sent, e.g. ['kind' => 'print', 'service' => 'photocopy', 'size' => 'A4', ...]
 * @param array    $prices    the price list (see default_prices())
 * @param callable $findStock fn(int $id): ?array  returns a stock item row, or null
 * @return array a normalised line: kind, category, description, options, quantity, unit_price_cents, line_total_cents, stock_item_id
 */
function price_line(array $in, array $prices, callable $findStock): array
{
    $kind = v_enum($in['kind'] ?? null, 'Line type', ['print', 'card', 'lamination', 'leaflet', 'item', 'custom']);
    $qty  = v_int($in['quantity'] ?? null, 'Quantity', 1, MAX_QUANTITY);
    $stockItemId = null;
    $total = null;                         // set only when staff typed the line total
    $priceBy = 'unit';
    $showUnitPrice = true;

    switch ($kind) {
        case 'print':
            // Price per copy = paper size price + print price (B&W/colour, one/two sides)
            $service = v_enum($in['service'] ?? null, 'Service', ['photocopy', 'printout']);
            $size    = v_enum($in['size'] ?? null, 'Paper size', PAPER_SIZES);
            $sides   = v_enum($in['sides'] ?? null, 'Sides', ['single', 'double']);
            $colour  = v_enum($in['colour'] ?? null, 'Colour', ['bw', 'colour']);
            $unit = $prices['print']['paper'][$size] + $prices['print']['rates']["{$colour}_{$sides}"];
            $category = $service === 'photocopy' ? 'Photocopies' : 'Printouts';
            $description = sprintf(
                '%s %s, %s, %s',
                $service === 'photocopy' ? 'Photocopy' : 'Printout',
                $size,
                $colour === 'bw' ? 'B&W' : 'Colour',
                $sides === 'single' ? 'one side' : 'both sides'
            );
            $options = compact('service', 'size', 'sides', 'colour');
            break;

        case 'card':
            // Price per card = base + each chosen option
            $sides      = v_enum($in['sides'] ?? null, 'Sides', ['single', 'double']);
            $colour     = v_enum($in['colour'] ?? null, 'Colour', ['full', 'half']);
            $lamination = v_enum($in['lamination'] ?? null, 'Lamination', ['none', 'matt', 'transparent']);
            $cornerCut  = v_bool($in['corner_cut'] ?? null, 'Corner cut');
            $p = $prices['card'];
            $unit = $p['base']
                + ($sides === 'double' ? $p['double_side'] : 0)
                + ($colour === 'full' ? $p['full_colour'] : $p['half_colour'])
                + match ($lamination) { 'matt' => $p['lam_matt'], 'transparent' => $p['lam_transparent'], default => 0 }
                + ($cornerCut ? $p['corner_cut'] : 0);
            $category = 'Business cards';
            $parts = [
                $sides === 'single' ? 'one side' : 'both sides',
                $colour === 'full' ? 'full colour' : 'half colour',
            ];
            if ($lamination !== 'none') {
                $parts[] = "$lamination lamination";
            }
            if ($cornerCut) {
                $parts[] = 'corner cut';
            }
            $description = 'Business cards (' . implode(', ', $parts) . ')';
            $options = ['sides' => $sides, 'colour' => $colour, 'lamination' => $lamination, 'corner_cut' => $cornerCut];
            break;

        case 'lamination':
            $size = v_enum($in['size'] ?? null, 'Lamination size', LAMINATION_SIZES);
            $unit = $prices['lamination'][$size];
            $category = 'Lamination';
            $description = "Lamination $size";
            $options = ['size' => $size];
            break;

        case 'leaflet':
            // A5/A4: price per leaflet from the price list. Custom size: staff type the size and price (logged by the caller).
            $size   = v_enum($in['size'] ?? null, 'Leaflet size', [...LEAFLET_SIZES, 'Custom']);
            $sides  = v_enum($in['sides'] ?? null, 'Sides', ['single', 'double']);
            $colour = v_enum($in['colour'] ?? null, 'Colour', ['bw', 'colour']);
            if ($size === 'Custom') {
                $customSize = v_str($in['custom_size'] ?? null, 'Leaflet size', 1, 50);
                [$unit, $total, $priceBy, $showUnitPrice] = typed_price($in, $qty, 'Price per leaflet');
                $sizeText = "($customSize)";
            } else {
                $customSize = null;
                $unit = $prices['leaflet'][$size]["{$colour}_{$sides}"];
                $sizeText = $size;
            }
            $category = 'Leaflets';
            $description = sprintf(
                'Leaflet %s, %s, %s',
                $sizeText,
                $colour === 'bw' ? 'B&W' : 'Colour',
                $sides === 'single' ? 'one side' : 'both sides'
            );
            $options = ['size' => $size, 'custom_size' => $customSize, 'sides' => $sides, 'colour' => $colour];
            break;

        case 'item':
            $id = v_int($in['stock_item_id'] ?? null, 'Stock item', 1, PHP_INT_MAX);
            $item = $findStock($id);
            if ($item === null || !$item['is_active']) {
                invalid('Stock item', 'That stock item does not exist.');
            }
            $unit = (int) $item['price_cents'];
            $category = $item['category'];
            $description = $item['name'];
            $options = null;
            $stockItemId = $id;
            break;

        case 'custom':
            // Banners, binding, IT services... priced by staff. Logged by the caller.
            $description = v_str($in['description'] ?? null, 'Description', 1, 200);
            [$unit, $total, $priceBy, $showUnitPrice] = typed_price($in, $qty, 'Price');
            $category = v_enum($in['category'] ?? null, 'Category', CUSTOM_CATEGORIES);
            $options = null;
            break;
    }

    return [
        'kind'             => $kind,
        'category'         => $category,
        'description'      => $description,
        'options'          => $options,
        'quantity'         => $qty,
        'unit_price_cents' => $unit,
        'price_by'         => $priceBy,
        'show_unit_price'  => $showUnitPrice,
        'line_total_cents' => $total ?? $unit * $qty,
        'stock_item_id'    => $stockItemId,
    ];
}

/**
 * A price typed by staff: either the price each, or the total for the whole line.
 * With a typed total the total is kept exactly; the price each is total ÷ quantity, rounded to the cent,
 * and is only for information (staff can hide it on the printed bill).
 * @return array [unit cents, total cents or null, 'unit'|'total', show unit price on print]
 */
function typed_price(array $in, int $qty, string $label): array
{
    $priceBy = v_enum($in['price_by'] ?? 'unit', 'Price by', ['unit', 'total']);
    if ($priceBy === 'unit') {
        return [v_money($in['unit_price_cents'] ?? null, $label), null, 'unit', true];
    }
    $total = v_money($in['total_cents'] ?? null, 'Total price');
    $unit  = intdiv(2 * $total + $qty, 2 * $qty);   // total ÷ qty, rounded half up
    $show  = v_bool($in['show_unit_price'] ?? false, 'Show unit price');
    return [$unit, $total, 'total', $show];
}

/**
 * A saved quotation line kept while editing: same description and price as quoted, only the quantity may change.
 * Unit price lines: total = unit x quantity. Lines typed as a total keep that total (unit = total / quantity).
 * @param array $kept the quotation's saved lines, by line id
 */
function keep_line(array $in, array $kept): array
{
    $id = v_int($in['line_id'] ?? null, 'Line', 1, PHP_INT_MAX);
    $saved = $kept[$id] ?? invalid('Lines', 'This line is not on the quotation being edited. Reload the page.');
    $qty = v_int($in['quantity'] ?? null, 'Quantity', 1, MAX_QUANTITY);
    if ($saved['price_by'] === 'total') {
        $total = (int) $saved['line_total_cents'];
        $unit = intdiv(2 * $total + $qty, 2 * $qty);   // total / qty, rounded half up
    } else {
        $unit = (int) $saved['unit_price_cents'];
        $total = $unit * $qty;
    }
    return [
        'kind'             => $saved['kind'],
        'category'         => $saved['category'],
        'description'      => $saved['description'],
        'options'          => is_string($saved['options']) ? json_decode($saved['options'], true) : $saved['options'],
        'quantity'         => $qty,
        'unit_price_cents' => $unit,
        'price_by'         => $saved['price_by'],
        'show_unit_price'  => (bool) $saved['show_unit_price'],
        'line_total_cents' => $total,
        'stock_item_id'    => $saved['stock_item_id'] === null ? null : (int) $saved['stock_item_id'],
        'kept'             => true,
    ];
}

/**
 * Price a whole invoice/quotation.
 * @return array ['lines' => [...], 'subtotal_cents', 'discount_cents', 'total_cents']
 */
function price_document(array $lines, mixed $discount, array $prices, callable $findStock, array $kept = []): array
{
    if (!array_is_list($lines) || count($lines) === 0) {
        invalid('Lines', 'Add at least one item.');
    }
    if (count($lines) > MAX_LINES) {
        invalid('Lines', 'Too many lines (maximum ' . MAX_LINES . ').');
    }

    $priced = [];
    $subtotal = 0;
    foreach ($lines as $i => $line) {
        if (!is_array($line)) {
            invalid('Lines', 'Line ' . ($i + 1) . ' is not valid.');
        }
        try {
            // "keep" = a line already on the quotation being edited: copied at its quoted price.
            $p = ($line['kind'] ?? null) === 'keep' ? keep_line($line, $kept) : price_line($line, $prices, $findStock);
        } catch (ApiError $e) {
            // Say which line has the problem.
            throw new ApiError($e->status, 'Line ' . ($i + 1) . ': ' . $e->getMessage(), $e->fields);
        }
        $priced[] = $p;
        $subtotal += $p['line_total_cents'];
    }

    $discount = v_money($discount ?? 0, 'Discount');
    if ($discount > $subtotal) {
        invalid('Discount', 'Discount cannot be more than the subtotal.');
    }

    return [
        'lines'          => $priced,
        'subtotal_cents' => $subtotal,
        'discount_cents' => $discount,
        'total_cents'    => $subtotal - $discount,
    ];
}

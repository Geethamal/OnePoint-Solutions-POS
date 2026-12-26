<?php
// Importing many expenses or stock items at once from an Excel/CSV sheet.
// (Old invoices/quotations have their own CSV import in import.php.)
//
// The browser reads the file and sends only the header row and the cell values as plain text
// ({file_name, headers: [...], rows: [[...], ...]}). Everything is checked HERE, with the same rules
// as the normal forms: column names, every cell, duplicates. A preview (commit=false) returns a
// report row by row; the import itself (commit=true) checks everything again and saves all rows
// in one transaction, or nothing if any row has an error. Admin only.
declare(strict_types=1);

const SHEET_MAX_ROWS    = 500;
const SHEET_MAX_COLUMNS = 40;
const SHEET_MAX_CELL    = 1000;

/** Column definitions. Header names are matched ignoring case, spaces and punctuation. */
const EXPENSE_IMPORT_COLUMNS = [
    'date'        => ['label' => 'Date', 'required' => true, 'aliases' => ['date', 'expensedate']],
    'item'        => ['label' => 'Item', 'required' => true, 'aliases' => ['item', 'itemname', 'expense']],
    'category'    => ['label' => 'Category', 'required' => true, 'aliases' => ['category']],
    'quantity'    => ['label' => 'Quantity', 'required' => false, 'aliases' => ['quantity', 'qty']],
    'unit_price'  => ['label' => 'Unit price', 'required' => false, 'aliases' => ['unitprice', 'price', 'priceeach']],
    'amount'      => ['label' => 'Amount', 'required' => true, 'aliases' => ['amount', 'amountpaid', 'total', 'paid']],
    'description' => ['label' => 'Description', 'required' => false, 'aliases' => ['description', 'notes', 'note', 'details']],
    'paid_by'     => ['label' => 'Paid by', 'required' => false, 'aliases' => ['paidby', 'paymentmethod', 'payment', 'method']],
];

const STOCK_IMPORT_COLUMNS = [
    'sku'       => ['label' => 'Code', 'required' => false, 'aliases' => ['code', 'sku', 'codesku', 'itemcode']],
    'name'      => ['label' => 'Name', 'required' => true, 'aliases' => ['name', 'item', 'itemname']],
    'category'  => ['label' => 'Category', 'required' => false, 'aliases' => ['category']],
    'unit'      => ['label' => 'Unit', 'required' => false, 'aliases' => ['unit']],
    'cost'      => ['label' => 'Cost price', 'required' => false, 'aliases' => ['costprice', 'cost', 'buyingprice']],
    'price'     => ['label' => 'Selling price', 'required' => false, 'aliases' => ['sellingprice', 'price', 'sellprice', 'saleprice']],
    'quantity'  => ['label' => 'Quantity', 'required' => true, 'aliases' => ['quantity', 'qty', 'openingquantity', 'quantityreceived']],
    'low_stock' => ['label' => 'Low stock level', 'required' => false, 'aliases' => ['lowstocklevel', 'lowstock', 'reorderlevel']],
];

// ---------------------------------------------------------------- pure helpers (unit-tested)

function import_header_key(string $header): string
{
    return preg_replace('/[^a-z0-9]/', '', strtolower($header));
}

/**
 * Match the sheet's header row to the known columns.
 * @return array ['map' => [field => column index], 'missing' => [labels], 'ignored' => [headers], 'errors' => [messages]]
 */
function import_map_columns(array $headers, array $columns): array
{
    $map = [];
    $ignored = [];
    $errors = [];
    foreach ($headers as $i => $header) {
        $header = trim((string) $header);
        if ($header === '') {
            continue;
        }
        $key = import_header_key($header);
        $field = null;
        foreach ($columns as $f => $def) {
            if (in_array($key, $def['aliases'], true)) {
                $field = $f;
                break;
            }
        }
        if ($field === null) {
            $ignored[] = $header;
        } elseif (isset($map[$field])) {
            $errors[] = "The column \"{$columns[$field]['label']}\" appears twice.";
        } else {
            $map[$field] = $i;
        }
    }
    $missing = [];
    foreach ($columns as $f => $def) {
        if ($def['required'] && !isset($map[$f])) {
            $missing[] = $def['label'];
        }
    }
    return ['map' => $map, 'missing' => $missing, 'ignored' => $ignored, 'errors' => $errors];
}

/** The cells of one row as field => trimmed text ('' when empty). */
function import_cells(array $row, array $map): array
{
    $out = [];
    foreach ($map as $field => $i) {
        $v = $row[$i] ?? '';
        $out[$field] = is_string($v) || is_int($v) || is_float($v) ? trim((string) $v) : '';
    }
    return $out;
}

/** Money typed in a sheet: 1250, 1,250.50, Rs. 1250 or LKR 1250. Empty gives null. Returns cents. */
function sheet_money(string $text, string $field): ?int
{
    $t = preg_replace('/^(rs\.?|lkr)\s*/i', '', trim($text));
    $t = str_replace([',', ' '], '', $t);
    if ($t === '') {
        return null;
    }
    // Excel sometimes stores 15494.29 as 15494.290000000001: accept tiny float noise, round to the cent.
    if (preg_match('/^\d+\.\d{3,}$/', $t) && abs(round((float) $t, 2) - (float) $t) < 0.000001) {
        $t = number_format(round((float) $t, 2), 2, '.', '');
    }
    if (!preg_match('/^(\d{1,10})(?:\.(\d{1,2}))?$/', $t, $m)) {
        invalid($field, "$field must be an amount like 1250 or 1250.50.");
    }
    return v_money((int) $m[1] * 100 + (int) str_pad($m[2] ?? '0', 2, '0'), $field);
}

/** A date: 25.09.2026, 25/09/2026, 25-09-2026, 2026-09-25, or an Excel date number. Returns Y-m-d. */
function sheet_date(string $text, string $field): string
{
    $t = trim($text);
    if (preg_match('/^\d{5}(\.0+)?$/', $t) && (int) $t >= 20000 && (int) $t <= 80000) {
        // Excel day number: days since 30.12.1899
        return (new DateTimeImmutable('1899-12-30'))->modify('+' . (int) $t . ' days')->format('Y-m-d');
    }
    if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $t, $m)) {
        [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
    } elseif (preg_match('#^(\d{1,2})[./-](\d{1,2})[./-](\d{4})$#', $t, $m)) {
        [$d, $mo, $y] = [(int) $m[1], (int) $m[2], (int) $m[3]];
    } else {
        invalid($field, "$field must be a date like 25.09.2026.");
    }
    if (!checkdate($mo, $d, $y)) {
        invalid($field, "$field is not a real date.");
    }
    return sprintf('%04d-%02d-%02d', $y, $mo, $d);
}

/** A whole number from a sheet cell (Excel may send 5 as "5.0"). Empty gives $default. */
function import_int(string $text, string $field, int $min, int $max, ?int $default): ?int
{
    $t = str_replace(',', '', trim($text));
    if ($t === '') {
        return $default;
    }
    if (!preg_match('/^-?\d{1,12}(\.0+)?$/', $t)) {
        invalid($field, "$field must be a whole number.");
    }
    return v_int((int) $t, $field, $min, $max);
}

/** Runs one check; on failure records its message instead of stopping. */
function import_check(callable $check, array &$errors): mixed
{
    try {
        return $check();
    } catch (ApiError $e) {
        $errors[] = $e->getMessage();
        return null;
    }
}

/** Same name check used for matching stock items: ignores case and extra spaces. */
function import_name_key(string $name): string
{
    return mb_strtolower(preg_replace('/\s+/u', ' ', trim($name)));
}

/**
 * Check one expense row.
 * @return array ['data' => clean values or null, 'errors' => [...]]
 */
function import_expense_row(array $c): array
{
    $e = [];
    $date = import_check(fn () => sheet_date($c['date'] ?? '', 'Date'), $e);
    if ($date !== null && $date > date('Y-m-d')) {
        $e[] = 'Date cannot be in the future.';
    }
    $item = import_check(fn () => v_str($c['item'] ?? '', 'Item', 1, 150), $e);
    $category = import_check(fn () => v_str($c['category'] ?? '', 'Category', 1, 50), $e);
    $qtyText = $c['quantity'] ?? '';
    $qty = import_check(fn () => v_quantity($qtyText === '' ? '1' : str_replace(',', '', $qtyText), 'Quantity'), $e);
    $unit = import_check(fn () => sheet_money($c['unit_price'] ?? '', 'Unit price'), $e);
    $amount = import_check(fn () => sheet_money($c['amount'] ?? '', 'Amount'), $e);
    if ($amount === null && ($c['amount'] ?? '') === '' && $unit !== null && $qty !== null) {
        // Amount left empty: work it out as quantity × unit price (like the form does), rounded to the cent.
        [$whole, $frac] = array_pad(explode('.', $qty), 2, '');
        $qtyHundredths = (int) $whole * 100 + (int) str_pad($frac, 2, '0');
        $amount = intdiv($unit * $qtyHundredths + 50, 100);
    }
    if ($amount === null && ($c['amount'] ?? '') === '') {
        $e[] = 'Amount is required (or give Quantity and Unit price).';
    } elseif ($amount === 0) {
        $e[] = 'Amount must be more than 0.';
    }
    $desc = import_check(fn () => v_str_opt($c['description'] ?? '', 'Description', 255), $e);
    $paid = strtolower(trim($c['paid_by'] ?? ''));
    $method = match ($paid) {
        '' => null, 'cash' => 'cash', 'card' => 'card', 'bank', 'bank transfer', 'transfer' => 'bank',
        default => false,
    };
    if ($method === false) {
        $e[] = 'Paid by must be Cash, Card or Bank (or empty).';
    }
    if ($e) {
        return ['data' => null, 'errors' => $e];
    }
    return ['data' => [
        'expense_date' => $date, 'item' => $item, 'category' => $category, 'quantity' => $qty,
        'unit_price_cents' => $unit, 'amount_cents' => $amount, 'description' => $desc, 'payment_method' => $method,
    ], 'errors' => []];
}

// ---------------------------------------------------------------- shared input handling

/** Validate the request shape and map the columns. Returns [file name, mapping, rows]. */
function import_input(array $in, array $columns): array
{
    $file = v_str($in['file_name'] ?? 'file', 'File name', 1, 200);
    $headers = $in['headers'] ?? null;
    $rows = $in['rows'] ?? null;
    if (!is_array($headers) || !array_is_list($headers) || count($headers) > SHEET_MAX_COLUMNS) {
        invalid('File', 'The first row of the sheet must hold the column names.');
    }
    if (!is_array($rows) || !array_is_list($rows)) {
        invalid('File', 'The file has no rows.');
    }
    $clean = [];
    foreach ($rows as $i => $row) {
        if (!is_array($row) || !array_is_list($row) || count($row) > SHEET_MAX_COLUMNS) {
            invalid('File', 'Row ' . ($i + 2) . ' is not valid.');
        }
        foreach ($row as $cell) {
            if (!(is_string($cell) || is_int($cell) || is_float($cell) || $cell === null)
                || (is_string($cell) && mb_strlen($cell) > SHEET_MAX_CELL)) {
                invalid('File', 'Row ' . ($i + 2) . ' has a cell that is too long or not plain text.');
            }
        }
        // Skip completely empty rows; keep the sheet's own row number (row 1 = column names).
        if (implode('', array_map(fn ($c) => trim((string) $c), $row)) !== '') {
            $clean[] = ['row' => $i + 2, 'cells' => $row];
        }
    }
    if (count($clean) > SHEET_MAX_ROWS) {
        invalid('File', 'Too many rows: the most is ' . SHEET_MAX_ROWS . ' at a time. Split the file.');
    }
    return [$file, import_map_columns($headers, $columns), $clean];
}

function import_report(array $mapping, array $rows, array $summary): array
{
    $columnsOk = !$mapping['missing'] && !$mapping['errors'];
    $rowsOk = $rows !== [] && !array_filter($rows, fn ($r) => $r['errors'] !== []);
    return [
        'ok'              => $columnsOk && $rowsOk,
        'missing_columns' => $mapping['missing'],
        'column_errors'   => $mapping['errors'],
        'ignored_columns' => $mapping['ignored'],
        'rows'            => $rows,
        'summary'         => $summary,
    ];
}

function import_refuse(array $report): never
{
    throw new ApiError(422, 'The file has problems, so nothing was imported. Check the preview, fix the file and try again.');
}

// ---------------------------------------------------------------- expenses

function import_expenses(array $in, array $user): array
{
    $commit = ($in['commit'] ?? false) === true;
    [$file, $mapping, $rows] = import_input($in, EXPENSE_IMPORT_COLUMNS);

    $report = [];
    $clean = [];
    $seen = [];
    if (!$mapping['missing'] && !$mapping['errors']) {
        $dup = db()->prepare(
            "SELECT COUNT(*) FROM expenses WHERE status = 'active' AND expense_date = ? AND item = ? AND amount_cents = ?"
        );
        foreach ($rows as $r) {
            $cells = import_cells($r['cells'], $mapping['map']);
            $res = import_expense_row($cells);
            $warnings = [];
            $d = $res['data'];
            if ($d) {
                $dup->execute([$d['expense_date'], $d['item'], $d['amount_cents']]);
                if ((int) $dup->fetchColumn() > 0) {
                    $warnings[] = 'Looks already saved: an expense with the same date, item and amount exists.';
                }
                $key = $d['expense_date'] . '|' . import_name_key($d['item']) . '|' . $d['amount_cents'];
                if (isset($seen[$key])) {
                    $warnings[] = "Same date, item and amount as row {$seen[$key]}.";
                }
                $seen[$key] ??= $r['row'];
                $clean[] = $d;
            }
            // 'typed' = what the sheet says, so a row with errors can still be found in the file.
            $report[] = ['row' => $r['row'], 'errors' => $res['errors'], 'warnings' => $warnings, 'data' => $d,
                         'typed' => $d ? null : array_map(fn ($v) => mb_substr($v, 0, 100), $cells)];
        }
    }
    if ($rows === []) {
        $mapping['errors'][] = 'The file has no expense rows under the column names.';
    }
    $dates = array_column($clean, 'expense_date');
    $result = import_report($mapping, $report, [
        'count'       => count($clean),
        'total_cents' => array_sum(array_column($clean, 'amount_cents')),
        'from'        => $dates ? min($dates) : null,
        'to'          => $dates ? max($dates) : null,
    ]);
    if (!$commit) {
        return $result;
    }
    if (!$result['ok']) {
        import_refuse($result);
    }

    transaction(function (PDO $pdo) use ($clean, $user, $file) {
        $stmt = $pdo->prepare(
            'INSERT INTO expenses (expense_date, item, category, quantity, unit_price_cents, amount_cents, description, payment_method, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $first = null;
        foreach ($clean as $d) {
            $stmt->execute([$d['expense_date'], $d['item'], $d['category'], $d['quantity'], $d['unit_price_cents'],
                            $d['amount_cents'], $d['description'], $d['payment_method'], $user['id']]);
            $first ??= (int) $pdo->lastInsertId();
        }
        audit('expenses_imported', 'expense', $first, [
            'file' => $file, 'lines' => count($clean), 'total_cents' => array_sum(array_column($clean, 'amount_cents')),
        ]);
    });
    return $result + ['imported' => count($clean)];
}

// ---------------------------------------------------------------- stock

function import_stock(array $in, array $user): array
{
    $commit = ($in['commit'] ?? false) === true;
    $updatePrices = ($in['update_prices'] ?? false) === true;
    [$file, $mapping, $rows] = import_input($in, STOCK_IMPORT_COLUMNS);

    $items = db()->query('SELECT id, sku, name, category, unit, cost_cents, price_cents, quantity, is_active FROM stock_items')->fetchAll();
    $bySku = [];
    $byName = [];
    foreach ($items as $it) {
        if ($it['sku'] !== null) {
            $bySku[mb_strtolower($it['sku'])] = $it;
        }
        if ($it['is_active']) {
            $byName[import_name_key($it['name'])][] = $it;
        }
    }

    $report = [];
    $plan = [];
    $usedItems = [];   // existing item id => row
    $newKeys = [];     // name/code of new items => row
    $priceChanges = 0;
    if (!$mapping['missing'] && !$mapping['errors']) {
        foreach ($rows as $r) {
            $c = import_cells($r['cells'], $mapping['map']);
            $e = [];
            $w = [];
            $name = import_check(fn () => v_str($c['name'] ?? '', 'Name', 1, 150), $e);
            $sku = import_check(fn () => v_str_opt($c['sku'] ?? '', 'Code', 50), $e);
            $qty = import_check(fn () => import_int($c['quantity'] ?? '', 'Quantity', 0, 1_000_000, 0), $e);
            $cost = import_check(fn () => sheet_money($c['cost'] ?? '', 'Cost price'), $e);
            $price = import_check(fn () => sheet_money($c['price'] ?? '', 'Selling price'), $e);
            $low = import_check(fn () => import_int($c['low_stock'] ?? '', 'Low stock level', 0, 1_000_000, null), $e);
            $category = import_check(fn () => v_str_opt($c['category'] ?? '', 'Category', 50), $e);
            $unit = import_check(fn () => v_str_opt($c['unit'] ?? '', 'Unit', 20), $e);

            // Which item is this? By code first, otherwise by name.
            $match = null;
            if ($name !== null && $sku !== null) {
                $match = $bySku[mb_strtolower($sku)] ?? null;
                if ($match && !$match['is_active']) {
                    $e[] = "Code \"$sku\" belongs to an item that is no longer active. Make it active again first, or use another code.";
                    $match = null;
                } elseif ($match && import_name_key($match['name']) !== import_name_key($name)) {
                    $w[] = "Matched by code to \"{$match['name']}\" (the name in the file is different).";
                } elseif (!$match && isset($byName[import_name_key($name)])) {
                    $other = $byName[import_name_key($name)][0];
                    $e[] = "An item called \"{$other['name']}\" already exists"
                        . ($other['sku'] !== null ? " with code \"{$other['sku']}\"" : ' without a code')
                        . '. Use its code, or leave Code empty to add stock to it.';
                }
            } elseif ($name !== null) {
                $found = $byName[import_name_key($name)] ?? [];
                if (count($found) > 1) {
                    $e[] = "More than one item is called \"$name\". Add the Code to say which one.";
                } elseif (count($found) === 1) {
                    $match = $found[0];
                }
            }

            $action = null;
            $row = ['row' => $r['row'], 'name' => $name, 'sku' => $sku, 'quantity' => $qty];
            if ($match) {
                $action = 'restock';
                if (isset($usedItems[$match['id']])) {
                    $e[] = "Same item as row {$usedItems[$match['id']]}. Put it on one row.";
                }
                $usedItems[$match['id']] ??= $r['row'];
                if ($qty !== null && $qty < 1) {
                    $e[] = 'Quantity must be at least 1 to add stock to an existing item.';
                }
                $changes = [];
                if ($price !== null && $price !== (int) $match['price_cents']) {
                    $changes['price_cents'] = $price;
                    $w[] = 'Selling price in system ' . number_format($match['price_cents'] / 100, 2)
                        . ', in file ' . number_format($price / 100, 2) . ($updatePrices ? ' (will be updated)' : ' (kept)');
                }
                if ($cost !== null && $cost !== (int) $match['cost_cents']) {
                    $changes['cost_cents'] = $cost;
                    $w[] = 'Cost price in system ' . number_format($match['cost_cents'] / 100, 2)
                        . ', in file ' . number_format($cost / 100, 2) . ($updatePrices ? ' (will be updated)' : ' (kept)');
                }
                if ($changes) {
                    $priceChanges++;
                }
                $row += ['action' => 'restock', 'item_id' => (int) $match['id'], 'system_name' => $match['name'],
                         'before' => (int) $match['quantity'], 'after' => (int) $match['quantity'] + (int) $qty,
                         'unit' => $match['unit'], 'changes' => $changes];
            } elseif ($name !== null && !$e) {
                $action = 'new';
                $key = 'n:' . import_name_key($name);
                $skuKey = $sku !== null ? 's:' . mb_strtolower($sku) : null;
                foreach (array_filter([$key, $skuKey]) as $k) {
                    if (isset($newKeys[$k])) {
                        $e[] = "Same new item as row {$newKeys[$k]}. Put it on one row.";
                        break;
                    }
                }
                $newKeys[$key] ??= $r['row'];
                if ($skuKey) {
                    $newKeys[$skuKey] ??= $r['row'];
                }
                if ($category === null) {
                    $e[] = 'Category is required for a new item.';
                }
                if ($price === null) {
                    $e[] = 'Selling price is required for a new item.';
                }
                $row += ['action' => 'new', 'category' => $category, 'unit' => $unit ?? 'pcs', 'cost_cents' => $cost ?? 0,
                         'price_cents' => $price, 'low_stock_level' => $low ?? 0, 'before' => 0, 'after' => (int) $qty];
            }
            $row['errors'] = $e;
            $row['warnings'] = $w;
            $report[] = $row;
            if (!$e && $action) {
                $plan[] = $row;
            }
        }
    }
    if ($rows === []) {
        $mapping['errors'][] = 'The file has no item rows under the column names.';
    }
    $new = array_filter($plan, fn ($p) => $p['action'] === 'new');
    $restock = array_filter($plan, fn ($p) => $p['action'] === 'restock');
    $result = import_report($mapping, $report, [
        'new_items'     => count($new),
        'restocks'      => count($restock),
        'units_added'   => array_sum(array_column($plan, 'quantity')),
        'price_changes' => $priceChanges,
    ]);
    if (!$commit) {
        return $result;
    }
    if (!$result['ok']) {
        import_refuse($result);
    }

    transaction(function (PDO $pdo) use ($plan, $user, $file, $updatePrices, $new, $restock) {
        $insert = $pdo->prepare(
            'INSERT INTO stock_items (sku, name, category, unit, cost_cents, price_cents, low_stock_level, quantity)
             VALUES (?, ?, ?, ?, ?, ?, ?, 0)'
        );
        $updated = 0;
        $note = mb_substr("Imported from $file", 0, 255);
        foreach ($plan as $p) {
            if ($p['action'] === 'new') {
                try {
                    $insert->execute([$p['sku'], $p['name'], $p['category'], $p['unit'], $p['cost_cents'],
                                      $p['price_cents'], $p['low_stock_level']]);
                } catch (PDOException $ex) {
                    if ($ex->getCode() === '23000') {
                        throw new ApiError(409, "Row {$p['row']}: another item already uses the code \"{$p['sku']}\".");
                    }
                    throw $ex;
                }
                $id = (int) $pdo->lastInsertId();
                if ($p['quantity'] > 0) {
                    change_stock($id, $p['quantity'], 'adjustment', null, (int) $user['id'], 'Opening stock (' . $note . ')');
                }
            } else {
                change_stock($p['item_id'], $p['quantity'], 'purchase', null, (int) $user['id'], $note);
                if ($updatePrices && $p['changes']) {
                    $sets = implode(', ', array_map(fn ($col) => "$col = ?", array_keys($p['changes']))); // fixed column names
                    $pdo->prepare("UPDATE stock_items SET $sets, updated_at = NOW() WHERE id = ?")
                        ->execute([...array_values($p['changes']), $p['item_id']]);
                    $updated++;
                }
            }
        }
        audit('stock_imported', 'stock_item', null, [
            'file' => $file, 'new_items' => count($new), 'restocks' => count($restock),
            'units_added' => array_sum(array_column($plan, 'quantity')), 'prices_updated' => $updated,
        ]);
    });
    return $result + ['imported' => count($plan)];
}

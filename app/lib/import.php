<?php
// Import old invoices and quotations from a CSV file (admin only).
//
// One row per bill line. Rows with the same type + number make one bill; the bill details (date, customer,
// discount, payment, notes) are read from its first row and may be left empty on the others.
// Step 1 ("check", dry_run) reports every bill with its problems; nothing is saved.
// Step 2 (import) saves ALL bills in one transaction, or none if anything is wrong.
// Each bill goes through exactly the same checks as "Enter old invoice" (check_old_document/save_old_document).
declare(strict_types=1);

const IMPORT_MAX_BYTES = 900_000;
const IMPORT_MAX_ROWS  = 5000;
const IMPORT_MAX_BILLS = 1000;

/** Columns of the template, in order. Header names are matched without caring about case or spaces. */
const IMPORT_COLUMNS = [
    'type', 'number', 'date', 'customer_name', 'customer_details', 'description', 'category', 'quantity',
    'unit_price', 'line_total', 'show_unit_price', 'discount', 'amount_paid', 'payment_method', 'notes', 'valid_until',
];
const IMPORT_REQUIRED = ['type', 'number', 'date', 'description', 'quantity'];
/** Bill details: taken from the bill's first row; another row may repeat them but not contradict them. */
const IMPORT_BILL_FIELDS = ['date', 'customer_name', 'customer_details', 'discount', 'amount_paid', 'payment_method',
                            'notes', 'valid_until'];

function import_old_documents(array $in, array $user): array
{
    $csv = $in['csv'] ?? null;
    if (!is_string($csv) || trim($csv) === '') {
        invalid('File', 'Choose a CSV file.');
    }
    if (strlen($csv) > IMPORT_MAX_BYTES) {
        invalid('File', 'The file is too big. Split it into smaller files (at most ' . IMPORT_MAX_BILLS . ' bills each).');
    }
    $dryRun = ($in['dry_run'] ?? true) !== false;

    $bills = import_group_rows(import_parse_csv($csv));

    // Check every bill, collecting all problems so the admin can fix the whole file in one go.
    $report = [];
    $checked = [];
    $seen = [];
    foreach ($bills as $b) {
        $errors = $b['errors'];
        if ($b['type'] === 'quotation' && ($b['input']['paid_cents'] ?? 0) > 0) {
            $errors[] = "Row {$b['first_row']}: a quotation can't have amount_paid. Leave it empty.";
        }
        $result = null;
        if ($errors === []) {
            try {
                $result = check_old_document($b['type'], $b['input']);
            } catch (ApiError $e) {
                $errors[] = $e->getMessage();
            }
        }
        if ($result !== null) {
            $key = $b['type'] . ':' . $result['number'];
            if (isset($seen[$key])) {
                $errors[] = 'The same number is also used by the bill starting on row ' . $seen[$key] . '.';
            } elseif (document_number_used($b['type'], $result['number'])) {
                $errors[] = ucfirst($b['type']) . ' ' . format_number($result['number']) . ' is already in the system.';
            }
            $seen[$key] = $b['first_row'];
        }
        $report[] = [
            'row'           => $b['first_row'],
            'type'          => $b['type'],
            'number'        => $result !== null ? format_number($result['number']) : $b['number_text'],
            'date'          => $result['date'] ?? null,
            'customer_name' => $result['meta']['customer_name'] ?? null,
            'line_count'    => count($b['input']['lines']),
            'total_cents'   => $result['priced']['total_cents'] ?? null,
            'paid_cents'    => $result['payment']['applied'] ?? 0,
            'errors'        => $errors,
        ];
        if ($errors === []) {
            $checked[] = $result;
        }
    }

    $errorCount = count(array_filter($report, fn ($r) => $r['errors'] !== []));
    $summary = ['bills' => $report, 'bill_count' => count($report), 'error_count' => $errorCount, 'imported' => false];
    if ($dryRun) {
        return $summary;
    }
    if ($errorCount > 0) {
        throw new ApiError(422, "Nothing was imported: $errorCount bill(s) have problems. Fix them in the file and check it again.");
    }

    transaction(function () use ($checked, $user) {
        foreach ($checked as $bill) {
            save_old_document($bill, $user);
        }
        audit('old_bills_imported', 'document', null, [
            'invoices'   => count(array_filter($checked, fn ($b) => $b['type'] === 'invoice')),
            'quotations' => count(array_filter($checked, fn ($b) => $b['type'] === 'quotation')),
        ]);
    });
    return ['imported' => true] + $summary;
}

/**
 * Read the CSV into rows of [column => text], keyed by the spreadsheet row number (header = row 1).
 * Accepts comma or semicolon (Excel in some regions) and a UTF-8 BOM.
 */
function import_parse_csv(string $csv): array
{
    $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv) ?? $csv;
    if (!mb_check_encoding($csv, 'UTF-8')) {
        invalid('File', 'Save the file as "CSV UTF-8" and try again.');
    }
    $firstLine = strtok($csv, "\r\n") ?: '';
    $delimiter = substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';

    $fh = fopen('php://memory', 'r+');
    fwrite($fh, $csv);
    rewind($fh);

    $header = fgetcsv($fh, null, $delimiter, '"', '');
    if (!is_array($header)) {
        invalid('File', 'The file is empty.');
    }
    $columns = array_map(fn ($h) => strtolower(str_replace(' ', '_', trim((string) $h))), $header);
    $unknown = array_diff(array_filter($columns, fn ($c) => $c !== ''), IMPORT_COLUMNS);
    if ($unknown !== []) {
        invalid('File', 'Unknown column(s): ' . implode(', ', $unknown) . '. Use the column names from the template.');
    }
    $missing = array_diff(IMPORT_REQUIRED, $columns);
    if ($missing !== []) {
        invalid('File', 'Missing column(s): ' . implode(', ', $missing) . '. Use the template.');
    }
    if (!in_array('unit_price', $columns, true) && !in_array('line_total', $columns, true)) {
        invalid('File', 'The file needs a unit_price or a line_total column.');
    }

    $rows = [];
    $rowNo = 1;
    while (($cells = fgetcsv($fh, null, $delimiter, '"', '')) !== false) {
        $rowNo++;
        if ($cells === [null] || implode('', array_map('trim', array_map('strval', $cells))) === '') {
            continue; // blank line
        }
        if (count($rows) >= IMPORT_MAX_ROWS) {
            invalid('File', 'Too many rows (at most ' . IMPORT_MAX_ROWS . '). Split the file.');
        }
        $row = [];
        foreach ($columns as $i => $col) {
            if ($col !== '') {
                $row[$col] = trim((string) ($cells[$i] ?? ''));
            }
        }
        $rows[$rowNo] = $row;
    }
    fclose($fh);
    if ($rows === []) {
        invalid('File', 'The file has no bill rows under the header.');
    }
    return $rows;
}

/** Group rows into bills and turn each into the same input the "Enter old invoice" screen sends. */
function import_group_rows(array $rows): array
{
    $bills = [];
    foreach ($rows as $rowNo => $r) {
        $type = match (strtolower($r['type'] ?? '')) {
            'invoice', 'inv', 'i' => 'invoice',
            'quotation', 'quote', 'quo', 'q' => 'quotation',
            default => null,
        };
        $numberText = ltrim($r['number'] ?? '', '0') ?: ($r['number'] ?? '');
        $key = ($type ?? 'bad') . ':' . ($type === null ? $rowNo : $numberText);

        if (!isset($bills[$key])) {
            $bills[$key] = [
                'type'        => $type ?? 'invoice',
                'first_row'   => $rowNo,
                'number_text' => $r['number'] ?? '',
                'errors'      => $type === null ? ["Row $rowNo: type must be invoice or quotation."] : [],
                'first'       => $r,
                'input'       => ['lines' => []],
            ];
            $b = &$bills[$key];
            $b['input'] += import_bill_fields($r, $rowNo, $b['errors']);
            $b['input']['number'] = preg_match('/^\d{1,7}$/', $numberText) ? (int) $numberText : $r['number'] ?? '';
        } else {
            $b = &$bills[$key];
            foreach (IMPORT_BILL_FIELDS as $f) {
                $value = $r[$f] ?? '';
                if ($value !== '' && $value !== ($b['first'][$f] ?? '')) {
                    $b['errors'][] = "Row $rowNo: $f differs from row {$b['first_row']} of the same bill.";
                }
            }
        }
        $line = import_line($r, $rowNo, $b['errors']);
        if ($line !== null) {
            $b['input']['lines'][] = $line;
        }
        unset($b);
    }
    if (count($bills) > IMPORT_MAX_BILLS) {
        invalid('File', 'Too many bills (at most ' . IMPORT_MAX_BILLS . '). Split the file.');
    }
    return array_values($bills);
}

/** The bill details from a bill's first row. */
function import_bill_fields(array $r, int $rowNo, array &$errors): array
{
    $out = [
        'customer_name'  => $r['customer_name'] ?? '',
        // "602, High Level Road | 075 740 9513" -> one line each, like the phone box on screen
        'customer_phone' => implode("\n", array_filter(array_map('trim', preg_split('/\s*\|\s*|\R/', $r['customer_details'] ?? '') ?: []))),
        'notes'          => $r['notes'] ?? '',
    ];
    $date = import_date($r['date'] ?? '');
    if ($date === null) {
        $errors[] = "Row $rowNo: date must be like 10.12.2026.";
    }
    $out['date'] = $date ?? '';
    if (($r['valid_until'] ?? '') !== '') {
        $valid = import_date($r['valid_until']);
        if ($valid === null) {
            $errors[] = "Row $rowNo: valid_until must be like 24.12.2026.";
        }
        $out['valid_until'] = $valid ?? '';
    }
    foreach (['discount' => 'discount_cents', 'amount_paid' => 'paid_cents'] as $col => $key) {
        $cents = import_money($r[$col] ?? '');
        if ($cents === null) {
            $errors[] = "Row $rowNo: $col must be an amount like 2500 or 2,500.00.";
        }
        $out[$key] = $cents ?? 0;
    }
    if ($out['paid_cents'] > 0) {
        $method = strtolower($r['payment_method'] ?? '');
        $out['payment_method'] = match ($method) {
            '', 'cash' => 'cash',
            'card' => 'card',
            'bank', 'bank transfer', 'transfer' => 'bank',
            default => null,
        };
        if ($out['payment_method'] === null) {
            $errors[] = "Row $rowNo: payment_method must be cash, card or bank.";
        }
    }
    return $out;
}

/** One typed line from a row, or null (with an error) if its prices are unreadable. */
function import_line(array $r, int $rowNo, array &$errors): ?array
{
    $qty = $r['quantity'] ?? '';
    if (!preg_match('/^\d{1,6}$/', $qty) || (int) $qty < 1) {
        $errors[] = "Row $rowNo: quantity must be a whole number like 1 or 25.";
        return null;
    }
    $qty = (int) $qty;
    $unit = import_money($r['unit_price'] ?? '');
    $total = import_money($r['line_total'] ?? '');
    if ($unit === null || $total === null) {
        $errors[] = "Row $rowNo: unit_price and line_total must be amounts like 2500 or 2,500.00.";
        return null;
    }
    $hasUnit = ($r['unit_price'] ?? '') !== '';
    $hasTotal = ($r['line_total'] ?? '') !== '';
    if (!$hasUnit && !$hasTotal) {
        $errors[] = "Row $rowNo: fill in unit_price or line_total.";
        return null;
    }
    if ($hasUnit && $hasTotal && $unit * $qty !== $total) {
        $errors[] = "Row $rowNo: unit_price × quantity does not equal line_total. Fill in only one of them, or fix the amount.";
        return null;
    }

    $category = 'Other';
    if (($r['category'] ?? '') !== '') {
        $match = array_values(array_filter(CUSTOM_CATEGORIES, fn ($c) => strcasecmp($c, $r['category']) === 0));
        if ($match === []) {
            $errors[] = "Row $rowNo: category must be one of: " . implode(', ', CUSTOM_CATEGORIES) . '.';
            return null;
        }
        $category = $match[0];
    }

    $line = ['kind' => 'custom', 'description' => $r['description'] ?? '', 'category' => $category, 'quantity' => $qty];
    if ($hasUnit) {
        return $line + ['price_by' => 'unit', 'unit_price_cents' => $unit];
    }
    $show = in_array(strtolower($r['show_unit_price'] ?? ''), ['yes', 'y', 'true', '1'], true);
    return $line + ['price_by' => 'total', 'total_cents' => $total, 'show_unit_price' => $show];
}

/** "10.12.2026", "10/12/2026", "10-12-2026" (day first, as in Sri Lanka) or "2026-12-10" -> "2026-12-10". */
function import_date(string $text): ?string
{
    if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $text, $m)) {
        [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
    } elseif (preg_match('#^(\d{1,2})[./-](\d{1,2})[./-](\d{4})$#', $text, $m)) {
        [$d, $mo, $y] = [(int) $m[1], (int) $m[2], (int) $m[3]];
    } else {
        return null;
    }
    return checkdate($mo, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : null;
}

/** "2,500.00", "Rs. 2500", "2500.5" -> cents (integer, no floats). Empty -> 0. Unreadable -> null. */
function import_money(string $text): ?int
{
    $t = preg_replace('/^(rs\.?|lkr)\s*/i', '', trim($text)) ?? '';
    $t = str_replace([',', ' '], '', $t);
    if ($t === '') {
        return 0;
    }
    if (!preg_match('/^(\d{1,9})(?:\.(\d{1,2}))?$/', $t, $m)) {
        return null;
    }
    return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '0', 2, '0');
}

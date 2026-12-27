<?php
// Invoices and quotations.
// Rules: totals come from pricing.php only; invoices are never deleted, only voided;
// saving an invoice, its stock changes and its payment happen together or not at all.
declare(strict_types=1);

const PAYMENT_METHODS   = ['cash', 'card', 'bank'];
const QUOTE_VALID_DAYS  = 14;

/** Next running number, e.g. 00118. Locks the counter so two tills never get the same number. */
function next_number(string $type): string
{
    $pdo = db();
    $stmt = $pdo->prepare('SELECT next_value FROM sequences WHERE name = ? FOR UPDATE');
    $stmt->execute([$type]);
    $n = (int) $stmt->fetchColumn();
    $pdo->prepare('UPDATE sequences SET next_value = next_value + 1 WHERE name = ?')->execute([$type]);
    return format_number($n);
}

function format_number(int $n): string
{
    return str_pad((string) $n, 5, '0', STR_PAD_LEFT);
}

/** The numbers the next invoice and quotation will get. */
function get_sequences(): array
{
    $rows = db()->query('SELECT name, next_value FROM sequences')->fetchAll(PDO::FETCH_KEY_PAIR);
    return ['invoice' => (int) ($rows['invoice'] ?? 1), 'quotation' => (int) ($rows['quotation'] ?? 1)];
}

/**
 * Admin only: set where numbering continues from (e.g. carry on from the paper bill book).
 * Can't go back to a number that has already been used.
 */
function set_sequences(array $in, array $user): array
{
    transaction(function (PDO $pdo) use ($in) {
        foreach (['invoice' => 'Next invoice number', 'quotation' => 'Next quotation number'] as $type => $label) {
            if (!array_key_exists($type, $in)) {
                continue;
            }
            $next = v_int($in[$type], $label, 1, 9_999_999);
            $stmt = $pdo->prepare('SELECT MAX(CAST(number AS UNSIGNED)) FROM documents WHERE type = ?');
            $stmt->execute([$type]);
            $highest = (int) $stmt->fetchColumn();
            if ($next <= $highest) {
                invalid($label, "$label must be higher than " . format_number($highest) . ', which is already used.');
            }
            $pdo->prepare('UPDATE sequences SET next_value = ? WHERE name = ?')->execute([$next, $type]);
            audit('numbering_changed', 'sequence', null, ['type' => $type, 'next' => $next]);
        }
    });
    return get_sequences();
}

/**
 * Price lines without saving anything: used to show totals while the cashier builds a bill.
 * $kept: the lines of a quotation being edited (see kept_lines_for), so "keep" lines can be priced.
 */
function preview_document(array $in, array $kept = []): array
{
    return price_document($in['lines'] ?? [], $in['discount_cents'] ?? 0, get_prices(), 'find_stock', $kept);
}

/** The saved lines of the open quotation named by $in['quotation_id'] (by line id), or [] if none is named. */
function kept_lines_for(array $in): array
{
    if (!isset($in['quotation_id'])) {
        return [];
    }
    $id = v_int($in['quotation_id'], 'Quotation', 1, PHP_INT_MAX);
    $stmt = db()->prepare("SELECT status FROM documents WHERE id = ? AND type = 'quotation'");
    $stmt->execute([$id]);
    $status = $stmt->fetchColumn();
    if ($status === false) {
        throw new ApiError(404, 'Quotation not found.');
    }
    if ($status !== 'open') {
        throw new ApiError(409, 'This quotation has been converted to an invoice and can no longer be edited.');
    }
    $kept = [];
    foreach (fetch_lines($id) as $l) {
        $kept[(int) $l['id']] = $l;
    }
    return $kept;
}

/**
 * Admin only: change an open quotation (lines, discount, customer, notes, valid until). Number and date stay.
 * Lines already on it keep their quoted price ("keep" lines); new lines use today's price list.
 * The old version is written to the audit log.
 */
function update_quotation(int $id, array $in, array $user): array
{
    $meta = customer_fields($in);
    transaction(function (PDO $pdo) use ($id, $in, $meta, $user) {
        $stmt = $pdo->prepare("SELECT * FROM documents WHERE id = ? AND type = 'quotation' FOR UPDATE");
        $stmt->execute([$id]);
        $quote = $stmt->fetch() ?: throw new ApiError(404, 'Quotation not found.');
        if ($quote['status'] !== 'open') {
            throw new ApiError(409, 'This quotation has been converted to an invoice and can no longer be edited.');
        }
        $oldLines = fetch_lines($id);
        $kept = [];
        foreach ($oldLines as $l) {
            $kept[(int) $l['id']] = $l;
        }
        $priced = preview_document($in, $kept);
        $validUntil = isset($in['valid_until']) && $in['valid_until'] !== ''
            ? v_date($in['valid_until'], 'Valid until')
            : $quote['valid_until'];
        // Same rule as new bills: only a quotation made today (not an old bill) updates the customer's saved details.
        $madeToday = $quote['entered_at'] === null && substr((string) $quote['created_at'], 0, 10) === date('Y-m-d');
        $customerId = link_customer($meta, (int) $user['id'], $madeToday);

        $pdo->prepare('UPDATE documents SET customer_name = ?, customer_phone = ?, customer_address = ?, customer_id = ?,
                           notes = ?, subtotal_cents = ?, discount_cents = ?, total_cents = ?, valid_until = ?
                       WHERE id = ?')
            ->execute([$meta['customer_name'], $meta['customer_phone'], $meta['customer_address'] ?? null, $customerId,
                       $meta['notes'], $priced['subtotal_cents'], $priced['discount_cents'], $priced['total_cents'],
                       $validUntil, $id]);
        // Quotation lines are replaced; the previous lines are kept in the audit log below.
        $pdo->prepare('DELETE FROM document_lines WHERE document_id = ?')->execute([$id]);
        insert_lines($id, $priced['lines']);

        audit('quotation_edited', 'document', $id, [
            'number'          => $quote['number'],
            'old_total_cents' => (int) $quote['total_cents'],
            'new_total_cents' => $priced['total_cents'],
            'old_discount_cents' => (int) $quote['discount_cents'],
            'old_customer'    => $quote['customer_name'],
            'old_lines'       => array_map(fn ($l) => [$l['description'], (int) $l['quantity'], (int) $l['line_total_cents']], $oldLines),
        ]);
        // New typed prices and discounts are logged like on a new bill (kept lines were logged when first added).
        $new = $priced;
        $new['lines'] = array_values(array_filter($priced['lines'], fn ($l) => empty($l['kept'])));
        if ((int) $quote['discount_cents'] === $priced['discount_cents']) {
            $new['discount_cents'] = 0;
        }
        audit_sensitive_lines($id, $quote['number'], $new);
    });
    return get_document('quotation', $id);
}

function customer_fields(array $in): array
{
    return [
        'customer_name'  => v_str_opt($in['customer_name'] ?? null, 'Customer name', 100),
        'customer_phone' => v_text_opt($in['customer_phone'] ?? null, 'Customer phone', 100),
        'customer_address' => v_text_opt($in['customer_address'] ?? null, 'Customer address', 250),
        'notes'          => v_text_opt($in['notes'] ?? null, 'Notes', 500),
    ];
}

/**
 * Work out how much of the money handed over goes to the bill, and the change.
 * Only cash can be more than what is owed (card/bank are charged the exact amount).
 */
function apply_payment(int $owedCents, mixed $tendered, mixed $method): array
{
    $tendered = v_money($tendered ?? 0, 'Amount paid');
    if ($tendered === 0) {
        return ['applied' => 0, 'tendered' => 0, 'change' => 0, 'method' => null];
    }
    $method = v_enum($method, 'Payment method', PAYMENT_METHODS);
    if ($method !== 'cash' && $tendered > $owedCents) {
        invalid('Amount paid', 'Card and bank payments cannot be more than the amount due.');
    }
    $applied = min($tendered, $owedCents);
    return ['applied' => $applied, 'tendered' => $tendered, 'change' => $tendered - $applied, 'method' => $method];
}

function create_invoice(array $in, array $user): array
{
    $priced = preview_document($in);
    $meta = customer_fields($in);
    $payment = apply_payment($priced['total_cents'], $in['paid_cents'] ?? 0, $in['payment_method'] ?? null);

    $id = transaction(fn () => insert_invoice($priced, $meta, $payment, $user));
    return get_document('invoice', $id);
}

/**
 * Saves an invoice. Must run inside a transaction.
 * $old = ['number' => '00127', 'date' => '2026-12-10'] for an old bill entered later (see enter_old_document);
 * null for a normal new invoice (next number, today's date).
 */
function insert_invoice(array $priced, array $meta, array $payment, array $user, ?int $quotationId = null,
                        ?array $old = null): int
{
    $pdo = db();
    $number = $old['number'] ?? next_number('invoice');
    $status = $payment['applied'] >= $priced['total_cents'] ? 'paid' : 'unpaid';
    $billDate = $old === null ? null : $old['date'] . ' 00:00:00';
    // Only a new bill made today updates the customer's saved details; old bills and conversions just link.
    $customerId = link_customer($meta, (int) $user['id'], $old === null && $quotationId === null);

    $pdo->prepare(
        'INSERT INTO documents (type, number, status, customer_name, customer_phone, customer_address, customer_id, notes,
            subtotal_cents, discount_cents,
            total_cents, paid_cents, tendered_cents, change_cents, quotation_id, created_by, created_at, entered_at)
         VALUES (\'invoice\', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, COALESCE(?, CURRENT_TIMESTAMP),
                 IF(? IS NULL, NULL, CURRENT_TIMESTAMP))'
    )->execute([$number, $status, $meta['customer_name'], $meta['customer_phone'], $meta['customer_address'] ?? null,
                $customerId, $meta['notes'],
                $priced['subtotal_cents'], $priced['discount_cents'], $priced['total_cents'],
                $payment['applied'], $payment['tendered'], $payment['change'], $quotationId, $user['id'],
                $billDate, $billDate]);
    $id = (int) $pdo->lastInsertId();

    insert_lines($id, $priced['lines']);

    foreach ($old === null ? $priced['lines'] : [] as $line) {
        if ($line['stock_item_id'] !== null) {
            change_stock($line['stock_item_id'], -$line['quantity'], 'sale', $id, (int) $user['id']);
        }
    }

    if ($payment['applied'] > 0) {
        // An old bill's payment is dated on the bill's date, so reports show the money in the right week.
        $pdo->prepare('INSERT INTO payments (document_id, amount_cents, method, user_id, created_at)
                       VALUES (?, ?, ?, ?, COALESCE(?, CURRENT_TIMESTAMP))')
            ->execute([$id, $payment['applied'], $payment['method'], $user['id'], $billDate]);
    }

    audit($old === null ? 'invoice_created' : 'old_invoice_entered', 'document', $id,
          ['number' => $number, 'total_cents' => $priced['total_cents']] + ($old === null ? [] : ['date' => $old['date']]));
    audit_sensitive_lines($id, $number, $priced);
    return $id;
}

/** Discounts and hand-typed prices are where mistakes and fraud happen, so log them separately. */
function audit_sensitive_lines(int $id, string $number, array $priced): void
{
    if ($priced['discount_cents'] > 0) {
        audit('discount_given', 'document', $id, ['number' => $number, 'discount_cents' => $priced['discount_cents'],
              'subtotal_cents' => $priced['subtotal_cents']]);
    }
    foreach ($priced['lines'] as $line) {
        $typedPrice = $line['kind'] === 'custom'
            || ($line['kind'] === 'leaflet' && $line['options']['size'] === 'Custom');
        if ($typedPrice) {
            audit('manual_price', 'document', $id, ['number' => $number, 'description' => $line['description'],
                  'unit_price_cents' => $line['unit_price_cents'], 'quantity' => $line['quantity'],
                  'price_by' => $line['price_by'], 'line_total_cents' => $line['line_total_cents']]);
        }
    }
}

function insert_lines(int $documentId, array $lines): void
{
    $stmt = db()->prepare(
        'INSERT INTO document_lines (document_id, line_no, kind, category, description, options, quantity,
            unit_price_cents, price_by, show_unit_price, line_total_cents, stock_item_id)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    foreach ($lines as $i => $l) {
        $stmt->execute([$documentId, $i + 1, $l['kind'], $l['category'], $l['description'],
                        $l['options'] === null ? null : json_encode($l['options']),
                        $l['quantity'], $l['unit_price_cents'], $l['price_by'], $l['show_unit_price'] ? 1 : 0,
                        $l['line_total_cents'], $l['stock_item_id']]);
    }
}

function create_quotation(array $in, array $user): array
{
    $priced = preview_document($in);
    $meta = customer_fields($in);
    $validUntil = isset($in['valid_until']) && $in['valid_until'] !== ''
        ? v_date($in['valid_until'], 'Valid until')
        : date('Y-m-d', strtotime('+' . QUOTE_VALID_DAYS . ' days'));

    $id = transaction(fn () => insert_quotation($priced, $meta, $validUntil, $user));
    return get_document('quotation', $id);
}

/** Saves a quotation. Must run inside a transaction. $old: see insert_invoice. */
function insert_quotation(array $priced, array $meta, string $validUntil, array $user, ?array $old = null): int
{
    $pdo = db();
    $number = $old['number'] ?? next_number('quotation');
    $billDate = $old === null ? null : $old['date'] . ' 00:00:00';
    $customerId = link_customer($meta, (int) $user['id'], $old === null);
    $pdo->prepare(
        'INSERT INTO documents (type, number, status, customer_name, customer_phone, customer_address, customer_id, notes,
            subtotal_cents, discount_cents, total_cents, valid_until, created_by, created_at, entered_at)
         VALUES (\'quotation\', ?, \'open\', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, COALESCE(?, CURRENT_TIMESTAMP),
                 IF(? IS NULL, NULL, CURRENT_TIMESTAMP))'
    )->execute([$number, $meta['customer_name'], $meta['customer_phone'], $meta['customer_address'] ?? null,
                $customerId, $meta['notes'],
                $priced['subtotal_cents'], $priced['discount_cents'], $priced['total_cents'], $validUntil, $user['id'],
                $billDate, $billDate]);
    $id = (int) $pdo->lastInsertId();
    insert_lines($id, $priced['lines']);
    audit($old === null ? 'quotation_created' : 'old_quotation_entered', 'document', $id,
          ['number' => $number, 'total_cents' => $priced['total_cents']] + ($old === null ? [] : ['date' => $old['date']]));
    return $id;
}

/**
 * Admin only: enter an old paper/PDF invoice or quotation with its original number and date.
 * - Typed lines only (old prices are typed exactly; today's price list and stock are not used).
 * - The number must not be in the system yet. If it is at or past the next number, numbering moves on after it.
 * - The date can't be in the future. Reports count the bill (and its payment) on that date.
 */
function enter_old_document(string $type, array $in, array $user): array
{
    $bill = check_old_document($type, $in);
    $id = transaction(fn () => save_old_document($bill, $user));
    return get_document($type, $id);
}

/**
 * Step 1 for an old bill: check everything that doesn't need the database (number, date, typed lines, prices,
 * customer, payment). Throws ApiError with a plain message on the first problem. Also used by the CSV import.
 */
function check_old_document(string $type, array $in): array
{
    $label = $type === 'invoice' ? 'Invoice' : 'Quotation';
    $number = v_int($in['number'] ?? null, "$label number", 1, 9_999_999);
    $date = v_date($in['date'] ?? null, 'Date');
    if ($date > date('Y-m-d')) {
        invalid('Date', 'The date cannot be in the future.');
    }
    if ($date < '2000-01-01') {
        invalid('Date', 'Please check the date.');
    }
    $lines = $in['lines'] ?? null;
    if (!is_array($lines) || $lines === []) {
        invalid('Lines', 'Add at least one line.');
    }
    foreach ($lines as $line) {
        if (!is_array($line) || ($line['kind'] ?? null) !== 'custom') {
            invalid('Lines', 'Old bills can only have typed items, with the price exactly as on the paper bill.');
        }
    }

    $priced = preview_document($in);
    $meta = customer_fields($in);
    $payment = null;
    $validUntil = '';
    if ($type === 'invoice') {
        $payment = apply_payment($priced['total_cents'], $in['paid_cents'] ?? 0, $in['payment_method'] ?? null);
    } else {
        $validUntil = isset($in['valid_until']) && $in['valid_until'] !== ''
            ? v_date($in['valid_until'], 'Valid until')
            : date('Y-m-d', strtotime($date . ' +' . QUOTE_VALID_DAYS . ' days'));
    }
    return compact('type', 'label', 'number', 'date', 'priced', 'meta', 'payment', 'validUntil');
}

/** True if this invoice/quotation number is already in the system. */
function document_number_used(string $type, int $number): bool
{
    $stmt = db()->prepare('SELECT COUNT(*) FROM documents WHERE type = ? AND CAST(number AS UNSIGNED) = ?');
    $stmt->execute([$type, $number]);
    return (int) $stmt->fetchColumn() > 0;
}

/**
 * Step 2 for an old bill (from check_old_document): save it. Must run inside a transaction.
 * Refuses a used number; moves numbering on if the number is at or past the next one.
 */
function save_old_document(array $bill, array $user): int
{
    $old = ['number' => claim_old_number($bill['type'], $bill['number']), 'date' => $bill['date']];
    return $bill['type'] === 'invoice'
        ? insert_invoice($bill['priced'], $bill['meta'], $bill['payment'], $user, null, $old)
        : insert_quotation($bill['priced'], $bill['meta'], $bill['validUntil'], $user, $old);
}

/**
 * Reserve a hand-typed (old) number. Must run inside a transaction.
 * Refuses a used number; moves numbering on if the number is at or past the next one.
 * @return string the number as printed, e.g. "00127"
 */
function claim_old_number(string $type, int $number): string
{
    $pdo = db();
    $label = $type === 'invoice' ? 'Invoice' : 'Quotation';
    // Lock the counter so a new bill being saved at the same moment can't take this number.
    $stmt = $pdo->prepare('SELECT next_value FROM sequences WHERE name = ? FOR UPDATE');
    $stmt->execute([$type]);
    $next = (int) $stmt->fetchColumn();

    if (document_number_used($type, $number)) {
        invalid("$label number", "$label " . format_number($number) . ' is already in the system.');
    }
    if ($number >= $next) {
        $pdo->prepare('UPDATE sequences SET next_value = ? WHERE name = ?')->execute([$number + 1, $type]);
        audit('numbering_changed', 'sequence', null,
              ['type' => $type, 'next' => $number + 1, 'reason' => 'old ' . $type . ' ' . format_number($number) . ' entered']);
    }
    return format_number($number);
}

/** Turn a quotation into an invoice at the quoted prices. */
function convert_quotation(int $id, array $in, array $user): array
{
    // Optional (admin): the invoice number and date from the paper/PDF bill, instead of the next number and today.
    $oldNumber = null;
    $oldDate = null;
    if (($in['number'] ?? '') !== '' && ($in['number'] ?? null) !== null) {
        if (($user['role'] ?? '') !== 'admin') {
            throw new ApiError(403, 'Only an admin can choose the invoice number and date.');
        }
        $oldNumber = v_int($in['number'], 'Invoice number', 1, 9_999_999);
        $oldDate = v_date($in['date'] ?? null, 'Invoice date');
        if ($oldDate > date('Y-m-d')) {
            invalid('Invoice date', 'The invoice date cannot be in the future.');
        }
    }

    $invoiceId = transaction(function (PDO $pdo) use ($id, $in, $user, $oldNumber, $oldDate) {
        $stmt = $pdo->prepare("SELECT * FROM documents WHERE id = ? AND type = 'quotation' FOR UPDATE");
        $stmt->execute([$id]);
        $quote = $stmt->fetch() ?: throw new ApiError(404, 'Quotation not found.');
        if ($quote['status'] !== 'open') {
            throw new ApiError(409, 'This quotation has already been converted to an invoice.');
        }

        $lines = array_map(fn ($l) => [
            'kind'             => $l['kind'],
            'category'         => $l['category'],
            'description'      => $l['description'],
            'options'          => $l['options'] === null ? null : json_decode($l['options'], true),
            'quantity'         => (int) $l['quantity'],
            'unit_price_cents' => (int) $l['unit_price_cents'],
            'price_by'         => $l['price_by'],
            'show_unit_price'  => (bool) $l['show_unit_price'],
            'line_total_cents' => (int) $l['line_total_cents'],
            'stock_item_id'    => $l['stock_item_id'] === null ? null : (int) $l['stock_item_id'],
        ], fetch_lines($id));

        $priced = [
            'lines'          => $lines,
            'subtotal_cents' => (int) $quote['subtotal_cents'],
            'discount_cents' => (int) $quote['discount_cents'],
            'total_cents'    => (int) $quote['total_cents'],
        ];
        $meta = [
            'customer_name'  => $quote['customer_name'],
            'customer_phone' => $quote['customer_phone'],
            'customer_address' => $quote['customer_address'],
            'notes'          => $quote['notes'],
        ];
        $payment = apply_payment($priced['total_cents'], $in['paid_cents'] ?? 0, $in['payment_method'] ?? null);

        $old = null;
        if ($oldNumber !== null) {
            if ($oldDate < substr($quote['created_at'], 0, 10)) {
                invalid('Invoice date', 'The invoice date cannot be before the quotation date ('
                    . date('d.m.Y', strtotime($quote['created_at'])) . ').');
            }
            $old = ['number' => claim_old_number('invoice', $oldNumber), 'date' => $oldDate];
        }
        $invoiceId = insert_invoice($priced, $meta, $payment, $user, $id, $old);
        $pdo->prepare("UPDATE documents SET status = 'converted', invoice_id = ? WHERE id = ?")->execute([$invoiceId, $id]);
        audit('quotation_converted', 'document', $id, ['number' => $quote['number'], 'invoice_id' => $invoiceId]);
        return $invoiceId;
    });
    return get_document('invoice', $invoiceId);
}

/**
 * Admin only: the quotation was already turned into an invoice outside the system (e.g. both are old bills).
 * Marks the quotation converted and links the two, without creating anything new.
 */
function link_quotation(int $id, array $in, array $user): array
{
    $number = v_int($in['invoice_number'] ?? null, 'Invoice number', 1, 9_999_999);
    transaction(function (PDO $pdo) use ($id, $number) {
        $stmt = $pdo->prepare("SELECT id, number, status FROM documents WHERE id = ? AND type = 'quotation' FOR UPDATE");
        $stmt->execute([$id]);
        $quote = $stmt->fetch() ?: throw new ApiError(404, 'Quotation not found.');
        if ($quote['status'] !== 'open') {
            throw new ApiError(409, 'This quotation has already been converted to an invoice.');
        }
        $stmt = $pdo->prepare("SELECT id, number, status, quotation_id FROM documents
                               WHERE type = 'invoice' AND CAST(number AS UNSIGNED) = ? FOR UPDATE");
        $stmt->execute([$number]);
        $inv = $stmt->fetch() ?: invalid('Invoice number', 'Invoice ' . format_number($number) . ' is not in the system. Enter or import it first.');
        if ($inv['status'] === 'void') {
            invalid('Invoice number', 'Invoice ' . $inv['number'] . ' is void.');
        }
        if ($inv['quotation_id'] !== null) {
            invalid('Invoice number', 'Invoice ' . $inv['number'] . ' is already linked to another quotation.');
        }
        $pdo->prepare("UPDATE documents SET status = 'converted', invoice_id = ? WHERE id = ?")->execute([$inv['id'], $id]);
        $pdo->prepare('UPDATE documents SET quotation_id = ? WHERE id = ?')->execute([$id, $inv['id']]);
        audit('quotation_linked', 'document', $id, ['number' => $quote['number'], 'invoice_number' => $inv['number']]);
    });
    return get_document('quotation', $id);
}

/** Admin only. Marks an invoice void, puts sold stock back, and records who and why. */
function void_invoice(int $id, array $in, array $user): array
{
    $reason = v_str($in['reason'] ?? null, 'Reason', 3, 255);
    transaction(function (PDO $pdo) use ($id, $reason, $user) {
        $stmt = $pdo->prepare("SELECT id, number, status, total_cents FROM documents WHERE id = ? AND type = 'invoice' FOR UPDATE");
        $stmt->execute([$id]);
        $doc = $stmt->fetch() ?: throw new ApiError(404, 'Invoice not found.');
        if ($doc['status'] === 'void') {
            throw new ApiError(409, 'This invoice is already void.');
        }
        foreach (fetch_lines($id) as $line) {
            if ($line['stock_item_id'] !== null) {
                change_stock((int) $line['stock_item_id'], (int) $line['quantity'], 'void', $id, (int) $user['id']);
            }
        }
        $pdo->prepare("UPDATE documents SET status = 'void', void_reason = ?, voided_by = ?, voided_at = NOW() WHERE id = ?")
            ->execute([$reason, $user['id'], $id]);
        audit('invoice_voided', 'document', $id, ['number' => $doc['number'], 'total_cents' => (int) $doc['total_cents'], 'reason' => $reason]);
    });
    return get_document('invoice', $id);
}

/** Take payment of the remaining balance on an unpaid invoice. */
function add_payment(int $id, array $in, array $user): array
{
    $change = transaction(function (PDO $pdo) use ($id, $in, $user) {
        $stmt = $pdo->prepare("SELECT id, number, status, total_cents, paid_cents, created_at FROM documents WHERE id = ? AND type = 'invoice' FOR UPDATE");
        $stmt->execute([$id]);
        $doc = $stmt->fetch() ?: throw new ApiError(404, 'Invoice not found.');
        $paidAt = payment_date($in['paid_on'] ?? null, substr($doc['created_at'], 0, 10), $user);
        if ($doc['status'] === 'void') {
            throw new ApiError(409, 'This invoice is void.');
        }
        $balance = (int) $doc['total_cents'] - (int) $doc['paid_cents'];
        if ($balance <= 0) {
            throw new ApiError(409, 'This invoice is already fully paid.');
        }
        $payment = apply_payment($balance, $in['amount_cents'] ?? null, $in['payment_method'] ?? null);
        if ($payment['applied'] === 0) {
            invalid('Amount paid', 'Enter the amount received.');
        }
        $paid = (int) $doc['paid_cents'] + $payment['applied'];
        $pdo->prepare('UPDATE documents SET paid_cents = ?, status = ? WHERE id = ?')
            ->execute([$paid, $paid >= (int) $doc['total_cents'] ? 'paid' : 'unpaid', $id]);
        $pdo->prepare('INSERT INTO payments (document_id, amount_cents, method, user_id, created_at)
                       VALUES (?, ?, ?, ?, COALESCE(?, CURRENT_TIMESTAMP))')
            ->execute([$id, $payment['applied'], $payment['method'], $user['id'], $paidAt]);
        audit('payment_received', 'document', $id, ['number' => $doc['number'], 'amount_cents' => $payment['applied'],
              'method' => $payment['method']] + ($paidAt === null ? [] : ['paid_on' => substr($paidAt, 0, 10)]));
        return $payment['change'];
    });
    return get_document('invoice', $id) + ['change_due_cents' => $change];
}

/**
 * When a payment was received. Empty or today = now. An earlier date (e.g. an old bill that was paid back then)
 * is admin only, and can't be before the invoice's own date or in the future.
 * @return string|null "Y-m-d 00:00:00" for an earlier date, null for now
 */
function payment_date(mixed $paidOn, string $invoiceDate, array $user): ?string
{
    if ($paidOn === null || $paidOn === '' || $paidOn === date('Y-m-d')) {
        return null;
    }
    if (($user['role'] ?? '') !== 'admin') {
        throw new ApiError(403, 'Only an admin can record a payment on an earlier date.');
    }
    $date = v_date($paidOn, 'Paid on');
    if ($date > date('Y-m-d')) {
        invalid('Paid on', 'The payment date cannot be in the future.');
    }
    if ($date < $invoiceDate) {
        invalid('Paid on', 'The payment date cannot be before the invoice date (' . date('d.m.Y', strtotime($invoiceDate)) . ').');
    }
    return $date . ' 00:00:00';
}

/** Recalculate an invoice's paid amount and status from its payments that are not undone. In a transaction. */
function refresh_paid(int $invoiceId): void
{
    $pdo = db();
    $stmt = $pdo->prepare('SELECT COALESCE(SUM(amount_cents), 0) FROM payments WHERE document_id = ? AND undone_at IS NULL');
    $stmt->execute([$invoiceId]);
    $paid = (int) $stmt->fetchColumn();
    $pdo->prepare("UPDATE documents SET paid_cents = ?, status = IF(? >= total_cents, 'paid', 'unpaid') WHERE id = ?")
        ->execute([$paid, $paid, $invoiceId]);
}

/** Lock an invoice that payments may be undone on. */
function lock_invoice_for_undo(int $id): array
{
    $stmt = db()->prepare("SELECT id, number, status FROM documents WHERE id = ? AND type = 'invoice' FOR UPDATE");
    $stmt->execute([$id]);
    $doc = $stmt->fetch() ?: throw new ApiError(404, 'Invoice not found.');
    if ($doc['status'] === 'void') {
        throw new ApiError(409, 'This invoice is void.');
    }
    return $doc;
}

/** Admin only: undo one payment recorded by mistake. It is kept, crossed out, and no longer counts. */
function undo_payment(int $paymentId, array $in, array $user): array
{
    $reason = v_str($in['reason'] ?? null, 'Reason', 3, 255);
    $invoiceId = transaction(function (PDO $pdo) use ($paymentId, $reason, $user) {
        $stmt = $pdo->prepare('SELECT id, document_id, amount_cents, method, undone_at FROM payments WHERE id = ?');
        $stmt->execute([$paymentId]);
        $p = $stmt->fetch() ?: throw new ApiError(404, 'Payment not found.');
        $doc = lock_invoice_for_undo((int) $p['document_id']);
        $stmt = $pdo->prepare('SELECT undone_at FROM payments WHERE id = ? FOR UPDATE');
        $stmt->execute([$paymentId]);
        if ($stmt->fetchColumn() !== null) {
            throw new ApiError(409, 'This payment has already been undone.');
        }
        $pdo->prepare('UPDATE payments SET undone_at = CURRENT_TIMESTAMP, undone_by = ?, undo_reason = ? WHERE id = ?')
            ->execute([$user['id'], $reason, $paymentId]);
        refresh_paid((int) $doc['id']);
        audit('payment_undone', 'document', (int) $doc['id'], ['number' => $doc['number'], 'payment_id' => $paymentId,
              'amount_cents' => (int) $p['amount_cents'], 'method' => $p['method'], 'reason' => $reason]);
        return (int) $doc['id'];
    });
    return get_document('invoice', $invoiceId);
}

/** Admin only: "mark as unpaid" = undo every payment of the invoice, with one reason. */
function mark_unpaid(int $id, array $in, array $user): array
{
    $reason = v_str($in['reason'] ?? null, 'Reason', 3, 255);
    transaction(function (PDO $pdo) use ($id, $reason, $user) {
        $doc = lock_invoice_for_undo($id);
        $stmt = $pdo->prepare('SELECT id, amount_cents FROM payments WHERE document_id = ? AND undone_at IS NULL FOR UPDATE');
        $stmt->execute([$id]);
        $payments = $stmt->fetchAll();
        if ($payments === []) {
            throw new ApiError(409, 'This invoice has no payments to undo.');
        }
        $pdo->prepare('UPDATE payments SET undone_at = CURRENT_TIMESTAMP, undone_by = ?, undo_reason = ?
                       WHERE document_id = ? AND undone_at IS NULL')
            ->execute([$user['id'], $reason, $id]);
        refresh_paid($id);
        audit('marked_unpaid', 'document', $id, ['number' => $doc['number'], 'reason' => $reason,
              'amount_cents' => array_sum(array_map(fn ($p) => (int) $p['amount_cents'], $payments))]);
    });
    return get_document('invoice', $id);
}

function fetch_lines(int $documentId): array
{
    $stmt = db()->prepare('SELECT * FROM document_lines WHERE document_id = ? ORDER BY line_no');
    $stmt->execute([$documentId]);
    return $stmt->fetchAll();
}

function get_document(string $type, int $id): array
{
    $stmt = db()->prepare(
        'SELECT d.*, u.full_name AS created_by_name, v.full_name AS voided_by_name,
                q.number AS quotation_number, i.number AS invoice_number
         FROM documents d
         JOIN users u ON u.id = d.created_by
         LEFT JOIN users v ON v.id = d.voided_by
         LEFT JOIN documents q ON q.id = d.quotation_id
         LEFT JOIN documents i ON i.id = d.invoice_id
         WHERE d.id = ? AND d.type = ?'
    );
    $stmt->execute([$id, $type]);
    $doc = $stmt->fetch() ?: throw new ApiError(404, ucfirst($type) . ' not found.');

    $doc['lines'] = array_map(function ($l) {
        $l['options'] = $l['options'] === null ? null : json_decode($l['options'], true);
        $l['show_unit_price'] = (bool) $l['show_unit_price'];
        return $l;
    }, fetch_lines($id));

    $stmt = db()->prepare(
        'SELECT p.id, p.amount_cents, p.method, p.created_at, u.full_name AS user_name,
                p.undone_at, p.undo_reason, x.full_name AS undone_by_name
         FROM payments p JOIN users u ON u.id = p.user_id LEFT JOIN users x ON x.id = p.undone_by
         WHERE p.document_id = ? ORDER BY p.id'
    );
    $stmt->execute([$id]);
    $doc['payments'] = $stmt->fetchAll();
    $doc['balance_cents'] = $doc['status'] === 'void' ? 0 : max(0, (int) $doc['total_cents'] - (int) $doc['paid_cents']);
    return $doc;
}

function list_documents(string $type): array
{
    $where = ['d.type = ?'];
    $params = [$type];

    if ($from = query_param('from')) {
        $where[] = 'd.created_at >= ?';
        $params[] = v_date($from, 'From') . ' 00:00:00';
    }
    if ($to = query_param('to')) {
        $where[] = 'd.created_at < ? + INTERVAL 1 DAY';
        $params[] = v_date($to, 'To');
    }
    if ($status = query_param('status')) {
        $where[] = 'd.status = ?';
        $params[] = v_enum($status, 'Status', ['paid', 'unpaid', 'void', 'open', 'converted']);
    }
    if ($q = query_param('q')) {
        $q = v_str($q, 'Search', 1, 100);
        $where[] = '(d.number LIKE ? OR d.customer_name LIKE ? OR d.customer_phone LIKE ? OR d.customer_address LIKE ?)';
        $like = '%' . addcslashes($q, '%_\\') . '%';
        array_push($params, $like, $like, $like, $like);
    }

    $stmt = db()->prepare(
        'SELECT d.id, d.number, d.status, d.customer_name, d.customer_phone, d.total_cents, d.paid_cents,
                d.valid_until, d.created_at, d.entered_at, u.full_name AS created_by_name
         FROM documents d JOIN users u ON u.id = d.created_by
         WHERE ' . implode(' AND ', $where) . ' ORDER BY d.id DESC LIMIT 300'
    );
    $stmt->execute($params);
    return $stmt->fetchAll();
}

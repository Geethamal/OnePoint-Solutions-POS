<?php
// Expenses: money the shop spends (supplies, repairs, bills...).
// Amount = what was actually paid for the line. Unit price is optional and only for reference.
// Never deleted: an admin voids a mistaken line with a reason.
declare(strict_types=1);

const MAX_EXPENSE_LINES = 50;
const EXPENSE_CATEGORY_SUGGESTIONS = [
    'Electrical', 'Paint & repairs', 'Hardware', 'Paper & ink', 'Stationery', 'Rent', 'Electricity & water',
    'Internet & phone', 'Salaries', 'Transport', 'Equipment', 'Other',
];

/** Quantity like 2, 1.5 or "0.25" (up to 2 decimals). Returned as a string for the DECIMAL column. */
function v_quantity(mixed $value, string $field): string
{
    if (is_int($value)) {
        $value = (string) $value;
    } elseif (is_float($value)) {
        $value = rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
    if (!is_string($value) || !preg_match('/^\d{1,7}(\.\d{1,2})?$/', trim($value)) || (float) $value <= 0) {
        invalid($field, "$field must be a number above 0, like 2 or 1.5.");
    }
    return trim($value);
}

/** Validate one expense line. */
function validate_expense_line(array $in): array
{
    $unit = $in['unit_price_cents'] ?? null;
    return [
        'item'             => v_str($in['item'] ?? null, 'Item', 1, 150),
        'category'         => v_str($in['category'] ?? null, 'Category', 1, 50),
        'quantity'         => v_quantity($in['quantity'] ?? 1, 'Quantity'),
        'unit_price_cents' => $unit === null || $unit === '' ? null : v_money($unit, 'Unit price'),
        'amount_cents'     => v_money($in['amount_cents'] ?? null, 'Amount'),
        'description'      => v_str_opt($in['description'] ?? null, 'Description', 255),
    ];
}

/** Save several expense lines for one date in one go. */
function create_expenses(array $in, array $user): array
{
    $date = v_date($in['expense_date'] ?? null, 'Date');
    if ($date > date('Y-m-d')) {
        invalid('Date', 'The date cannot be in the future.');
    }
    $method = ($in['payment_method'] ?? null) === null || $in['payment_method'] === ''
        ? null
        : v_enum($in['payment_method'], 'Paid by', ['cash', 'card', 'bank']);

    $lines = $in['lines'] ?? null;
    if (!is_array($lines) || !array_is_list($lines) || count($lines) === 0) {
        invalid('Lines', 'Add at least one expense line.');
    }
    if (count($lines) > MAX_EXPENSE_LINES) {
        invalid('Lines', 'Too many lines (maximum ' . MAX_EXPENSE_LINES . ').');
    }
    $clean = [];
    foreach ($lines as $i => $line) {
        try {
            $l = validate_expense_line(is_array($line) ? $line : []);
        } catch (ApiError $e) {
            throw new ApiError($e->status, 'Line ' . ($i + 1) . ': ' . $e->getMessage(), $e->fields);
        }
        if ($l['amount_cents'] === 0) {
            invalid('Amount', 'Line ' . ($i + 1) . ': Amount must be more than 0.');
        }
        $clean[] = $l;
    }

    $ids = transaction(function (PDO $pdo) use ($clean, $date, $method, $user) {
        $stmt = $pdo->prepare(
            'INSERT INTO expenses (expense_date, item, category, quantity, unit_price_cents, amount_cents, description, payment_method, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $ids = [];
        foreach ($clean as $l) {
            $stmt->execute([$date, $l['item'], $l['category'], $l['quantity'], $l['unit_price_cents'],
                            $l['amount_cents'], $l['description'], $method, $user['id']]);
            $ids[] = (int) $pdo->lastInsertId();
        }
        audit('expenses_added', 'expense', $ids[0], [
            'date' => $date, 'lines' => count($clean),
            'total_cents' => array_sum(array_column($clean, 'amount_cents')),
        ]);
        return $ids;
    });
    return ['created' => count($ids)];
}

/** Admin only. */
function void_expense(int $id, array $in, array $user): array
{
    $reason = v_str($in['reason'] ?? null, 'Reason', 3, 255);
    transaction(function (PDO $pdo) use ($id, $reason, $user) {
        $stmt = $pdo->prepare('SELECT id, item, amount_cents, expense_date, status FROM expenses WHERE id = ? FOR UPDATE');
        $stmt->execute([$id]);
        $row = $stmt->fetch() ?: throw new ApiError(404, 'Expense not found.');
        if ($row['status'] === 'void') {
            throw new ApiError(409, 'This expense is already void.');
        }
        $pdo->prepare("UPDATE expenses SET status = 'void', void_reason = ?, voided_by = ?, voided_at = NOW() WHERE id = ?")
            ->execute([$reason, $user['id'], $id]);
        audit('expense_voided', 'expense', $id, ['item' => $row['item'], 'amount_cents' => (int) $row['amount_cents'],
              'date' => $row['expense_date'], 'reason' => $reason]);
    });
    return ['ok' => true];
}

/** Expenses in a date range (default: this month), newest date first, with totals. */
function list_expenses(): array
{
    $from = query_param('from') ? v_date(query_param('from'), 'From') : date('Y-m-01');
    $to   = query_param('to') ? v_date(query_param('to'), 'To') : date('Y-m-t');
    $where = ['e.expense_date BETWEEN ? AND ?'];
    $params = [$from, $to];
    if ($q = query_param('q')) {
        $like = '%' . addcslashes(v_str($q, 'Search', 1, 100), '%_\\') . '%';
        $where[] = '(e.item LIKE ? OR e.category LIKE ? OR e.description LIKE ?)';
        array_push($params, $like, $like, $like);
    }
    $stmt = db()->prepare(
        'SELECT e.id, e.expense_date, e.item, e.category, e.quantity, e.unit_price_cents, e.amount_cents, e.description,
                e.payment_method, e.status, e.void_reason, e.created_at, u.full_name AS created_by_name, v.full_name AS voided_by_name
         FROM expenses e JOIN users u ON u.id = e.created_by LEFT JOIN users v ON v.id = e.voided_by
         WHERE ' . implode(' AND ', $where) . ' ORDER BY e.expense_date DESC, e.id ASC LIMIT 1000'
    );
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    $total = 0;
    foreach ($rows as $r) {
        if ($r['status'] === 'active') {
            $total += (int) $r['amount_cents'];
        }
    }
    $cats = db()->query('SELECT DISTINCT category FROM expenses ORDER BY category')->fetchAll(PDO::FETCH_COLUMN);

    return [
        'from'       => $from,
        'to'         => $to,
        'rows'       => $rows,
        'total_cents' => $total,
        'categories' => array_values(array_unique(array_merge(EXPENSE_CATEGORY_SUGGESTIONS, $cats))),
    ];
}

/** Totals for the sales report. */
function expense_summary(string $from, string $to): array
{
    $stmt = db()->prepare(
        "SELECT category, COUNT(*) AS count, SUM(amount_cents) AS total_cents
         FROM expenses WHERE status = 'active' AND expense_date BETWEEN ? AND ?
         GROUP BY category ORDER BY total_cents DESC"
    );
    $stmt->execute([$from, $to]);
    $byCategory = $stmt->fetchAll();
    return [
        'total_cents' => array_sum(array_map(fn ($r) => (int) $r['total_cents'], $byCategory)),
        'by_category' => $byCategory,
    ];
}

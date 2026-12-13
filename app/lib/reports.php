<?php
// Sales reports for any date range (the screen offers "this week" and "this month" shortcuts).
declare(strict_types=1);

function sales_report(): array
{
    $from = v_date(query_param('from'), 'From');
    $to   = v_date(query_param('to'), 'To');
    if ($to < $from) {
        invalid('To', 'The end date must be on or after the start date.');
    }
    if ((new DateTime($from))->diff(new DateTime($to))->days > 400) {
        invalid('To', 'Please choose a range of at most 400 days.');
    }

    $pdo = db();
    $range = 'd.created_at >= ? AND d.created_at < ? + INTERVAL 1 DAY';
    $p = [$from . ' 00:00:00', $to];
    $run = function (string $sql, array $params) use ($pdo): array {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    };

    // Sales = invoices issued in the range (void ones left out).
    $summary = $run(
        "SELECT COUNT(*) AS invoice_count,
                COALESCE(SUM(d.subtotal_cents), 0) AS subtotal_cents,
                COALESCE(SUM(d.discount_cents), 0) AS discount_cents,
                COALESCE(SUM(d.total_cents), 0)    AS total_cents,
                COALESCE(SUM(d.total_cents - d.paid_cents), 0) AS outstanding_cents
         FROM documents d WHERE d.type = 'invoice' AND d.status <> 'void' AND $range",
        $p
    )[0];

    $voids = $run(
        "SELECT COUNT(*) AS count, COALESCE(SUM(d.total_cents), 0) AS total_cents
         FROM documents d WHERE d.type = 'invoice' AND d.status = 'void' AND $range",
        $p
    )[0];

    $byDay = $run(
        "SELECT DATE(d.created_at) AS day, COUNT(*) AS invoice_count, SUM(d.total_cents) AS total_cents
         FROM documents d WHERE d.type = 'invoice' AND d.status <> 'void' AND $range
         GROUP BY DATE(d.created_at) ORDER BY day",
        $p
    );

    // Category totals are before invoice discounts.
    $byCategory = $run(
        "SELECT l.category, SUM(l.quantity) AS quantity, SUM(l.line_total_cents) AS total_cents
         FROM document_lines l JOIN documents d ON d.id = l.document_id
         WHERE d.type = 'invoice' AND d.status <> 'void' AND $range
         GROUP BY l.category ORDER BY total_cents DESC",
        $p
    );

    $topItems = $run(
        "SELECT l.description, SUM(l.quantity) AS quantity, SUM(l.line_total_cents) AS total_cents
         FROM document_lines l JOIN documents d ON d.id = l.document_id
         WHERE d.type = 'invoice' AND d.status <> 'void' AND $range
         GROUP BY l.description ORDER BY total_cents DESC LIMIT 10",
        $p
    );

    // Money received in the range (by when it was paid), for cash-up.
    $byMethod = $run(
        "SELECT pm.method, COUNT(*) AS count, SUM(pm.amount_cents) AS total_cents
         FROM payments pm JOIN documents d ON d.id = pm.document_id
         WHERE d.status <> 'void' AND pm.undone_at IS NULL AND pm.created_at >= ? AND pm.created_at < ? + INTERVAL 1 DAY
         GROUP BY pm.method ORDER BY pm.method",
        $p
    );

    $quotes = $run(
        "SELECT COUNT(*) AS count, COALESCE(SUM(status = 'converted'), 0) AS converted,
                COALESCE(SUM(total_cents), 0) AS total_cents
         FROM documents d WHERE d.type = 'quotation' AND $range",
        $p
    );

    return [
        'from'        => $from,
        'to'          => $to,
        'summary'     => array_map('intval', $summary),
        'voids'       => array_map('intval', $voids),
        'by_day'      => $byDay,
        'by_category' => $byCategory,
        'top_items'   => $topItems,
        'payments'    => $byMethod,
        'quotations'  => array_map('intval', $quotes[0]),
        'expenses'    => expense_summary($from, $to),
    ];
}

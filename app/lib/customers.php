<?php
// Customers: one per phone number. Bills link to a customer when saved; each bill keeps its own copy of the
// name, phone and address it was printed with, so editing a customer never changes an old bill.
// Cashiers may look a customer up while making a bill; the Customers tab (totals, edit, history) is admin only.
declare(strict_types=1);

const CUSTOMER_SEARCH_LIMIT = 20;
const CUSTOMER_SORTS = ['spent', 'orders', 'last', 'name'];

/**
 * The phone numbers in a phone box, as 9-digit keys (the number without its leading 0 or +94).
 * "077 123 4567", "0771234567" and "+94 77 123 4567" all give 771234567. Two numbers in one box give two keys.
 * Pieces with fewer than 9 digits are ignored.
 */
function phone_keys(?string $text): array
{
    $keys = [];
    preg_match_all('/\+?\d[\d\s\-.()]*\d/', (string) $text, $m);
    foreach ($m[0] as $run) {
        $digits = preg_replace('/\D/', '', $run);
        while (strlen($digits) >= 9) {
            $take = match (true) {
                str_starts_with($digits, '94') && strlen($digits) >= 11 => 11,
                str_starts_with($digits, '0') && strlen($digits) >= 10  => 10,
                default                                                 => min(strlen($digits), 10),
            };
            $keys[] = substr(substr($digits, 0, $take), -9);
            $digits = substr($digits, $take);
        }
    }
    return array_values(array_unique($keys));
}

/** The key of the first phone number in a phone box, or null if there is none. */
function phone_key(?string $text): ?string
{
    return phone_keys($text)[0] ?? null;
}

/**
 * Link a bill being saved to its customer (by the first phone number), adding the customer if new.
 * $update = true for a new bill made today: the customer's name/address/phone become the ones typed on it
 * (empty boxes never wipe saved details). Old bills and conversions only link, they never change a customer.
 * Must run inside a transaction. Returns the customer id, or null for a walk-in (no usable phone number).
 */
function link_customer(array $meta, int $userId, bool $update): ?int
{
    $key = phone_key($meta['customer_phone'] ?? null);
    if ($key === null) {
        return null;
    }
    $pdo = db();
    $stmt = $pdo->prepare('SELECT * FROM customers WHERE phone_key = ? FOR UPDATE');
    $stmt->execute([$key]);
    $c = $stmt->fetch();

    if (!$c) {
        $pdo->prepare('INSERT INTO customers (phone_key, phone, name, address, created_by) VALUES (?, ?, ?, ?, ?)')
            ->execute([$key, trim($meta['customer_phone']), $meta['customer_name'] ?? null,
                       $meta['customer_address'] ?? null, $userId]);
        $id = (int) $pdo->lastInsertId();
        audit('customer_added', 'customer', $id, ['name' => $meta['customer_name'] ?? null, 'phone' => trim($meta['customer_phone'])]);
        return $id;
    }

    if ($update) {
        $new = [
            'name'    => $meta['customer_name'] ?? null,
            'phone'   => trim($meta['customer_phone']),
            'address' => $meta['customer_address'] ?? null,
        ];
        save_customer_changes($c, array_filter($new, fn ($v) => $v !== null && $v !== ''), 'from a new bill');
    }
    return (int) $c['id'];
}

/** Write the fields that really changed and log old -> new. $c = the customer row (locked). */
function save_customer_changes(array $c, array $new, string $why): void
{
    $changes = [];
    foreach ($new as $field => $value) {
        if ((string) ($c[$field] ?? '') !== (string) ($value ?? '')) {
            $changes[$field] = ['from' => $c[$field], 'to' => $value];
        }
    }
    if ($changes === []) {
        return;
    }
    $sets = implode(', ', array_map(fn ($f) => "$f = ?", array_keys($changes)));
    db()->prepare("UPDATE customers SET $sets, updated_at = NOW() WHERE id = ?")
        ->execute([...array_map(fn ($ch) => $ch['to'], array_values($changes)), $c['id']]);
    audit('customer_updated', 'customer', (int) $c['id'], ['changes' => $changes, 'why' => $why]);
}

/** Order totals for one customer. Void invoices don't count. */
function customer_totals(int $id): array
{
    $stmt = db()->prepare(
        "SELECT
            COALESCE(SUM(type = 'invoice' AND status <> 'void'), 0)                                   AS orders,
            COALESCE(SUM(IF(type = 'invoice' AND status <> 'void', paid_cents, 0)), 0)                AS spent_cents,
            COALESCE(SUM(IF(type = 'invoice' AND status <> 'void', total_cents, 0)), 0)               AS billed_cents,
            COALESCE(SUM(IF(type = 'invoice' AND status = 'unpaid', total_cents - paid_cents, 0)), 0) AS unpaid_cents,
            COALESCE(SUM(type = 'quotation'), 0)                                                      AS quotations,
            COALESCE(SUM(type = 'quotation' AND status = 'converted'), 0)                             AS quotations_converted,
            MIN(IF(type = 'invoice' AND status <> 'void', created_at, NULL))                          AS first_order,
            MAX(IF(type = 'invoice' AND status <> 'void', created_at, NULL))                          AS last_order
         FROM documents WHERE customer_id = ?"
    );
    $stmt->execute([$id]);
    $t = $stmt->fetch();
    foreach (['orders', 'spent_cents', 'billed_cents', 'unpaid_cents', 'quotations', 'quotations_converted'] as $k) {
        $t[$k] = (int) $t[$k];
    }
    // Average bill size (what was billed, paid or not).
    $t['average_cents'] = $t['orders'] > 0 ? intdiv($t['billed_cents'], $t['orders']) : 0;
    unset($t['billed_cents']);
    return $t;
}

/**
 * While making a bill: the saved customer for a typed phone number, or null.
 * Cashiers get what they need at the till (details, notes, order count, unpaid); admins also get money spent.
 */
function lookup_customer(array $user): ?array
{
    $key = phone_key(v_str(query_param('phone') ?? '', 'Phone', 1, 100));
    if ($key === null) {
        return null;
    }
    $stmt = db()->prepare('SELECT id, name, phone, address, notes FROM customers WHERE phone_key = ?');
    $stmt->execute([$key]);
    $c = $stmt->fetch();
    return $c ? customer_for_till($c, $user) : null;
}

function customer_for_till(array $c, array $user): array
{
    $t = customer_totals((int) $c['id']);
    $c['id'] = (int) $c['id'];
    $c += ['orders' => $t['orders'], 'unpaid_cents' => $t['unpaid_cents'], 'last_order' => $t['last_order']];
    if ($user['role'] === 'admin') {
        $c['spent_cents'] = $t['spent_cents'];
    }
    return $c;
}

/** "Choose customer" search box: by part of a name or a phone number. At most 20 results, never the whole list. */
function search_customers(array $user): array
{
    $q = v_str(query_param('q') ?? '', 'Search', 2, 50);
    $like = '%' . addcslashes($q, '%_\\') . '%';
    $where = 'name LIKE ? OR phone LIKE ?';
    $params = [$like, $like];
    $digits = preg_replace('/\D/', '', $q);
    if (strlen($digits) >= 3) {
        if (str_starts_with($digits, '94') && strlen($digits) > 9) {
            $digits = substr($digits, 2);
        }
        $where .= ' OR phone_key LIKE ?';
        $params[] = '%' . ltrim($digits, '0') . '%';
    }
    $stmt = db()->prepare("SELECT id, name, phone, address, notes FROM customers WHERE $where
                           ORDER BY name IS NULL, name, id LIMIT " . CUSTOMER_SEARCH_LIMIT);
    $stmt->execute($params);
    return array_map(fn ($c) => customer_for_till($c, $user), $stmt->fetchAll());
}

/** Admin: the Customers tab list with order totals. */
function list_customers(): array
{
    $sort = query_param('sort') ?? 'spent';
    $sort = v_enum($sort, 'Sort', CUSTOMER_SORTS);
    $where = '';
    $params = [];
    if (($q = query_param('q')) !== null && $q !== '') {
        $q = v_str($q, 'Search', 1, 100);
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $where = 'WHERE c.name LIKE ? OR c.phone LIKE ? OR c.address LIKE ?';
        $params = [$like, $like, $like];
    }
    $order = [
        'spent'  => 'spent_cents DESC, orders DESC',
        'orders' => 'orders DESC, spent_cents DESC',
        'last'   => 'last_order IS NULL, last_order DESC',
        'name'   => 'c.name IS NULL, c.name',
    ][$sort];
    $stmt = db()->prepare(
        "SELECT c.id, c.name, c.phone, c.address,
                COALESCE(SUM(d.type = 'invoice' AND d.status <> 'void'), 0)                                     AS orders,
                COALESCE(SUM(IF(d.type = 'invoice' AND d.status <> 'void', d.paid_cents, 0)), 0)                AS spent_cents,
                COALESCE(SUM(IF(d.type = 'invoice' AND d.status = 'unpaid', d.total_cents - d.paid_cents, 0)), 0) AS unpaid_cents,
                MAX(IF(d.type = 'invoice' AND d.status <> 'void', d.created_at, NULL))                          AS last_order
         FROM customers c LEFT JOIN documents d ON d.customer_id = c.id
         $where
         GROUP BY c.id ORDER BY $order, c.id LIMIT 500"
    );
    $stmt->execute($params);
    return array_map(function ($r) {
        foreach (['id', 'orders', 'spent_cents', 'unpaid_cents'] as $k) {
            $r[$k] = (int) $r[$k];
        }
        return $r;
    }, $stmt->fetchAll());
}

/** Admin: one customer with totals and every invoice and quotation. */
function get_customer(int $id): array
{
    $stmt = db()->prepare(
        'SELECT c.*, u.full_name AS created_by_name FROM customers c JOIN users u ON u.id = c.created_by WHERE c.id = ?'
    );
    $stmt->execute([$id]);
    $c = $stmt->fetch() ?: throw new ApiError(404, 'Customer not found.');
    unset($c['phone_key']);
    $c['totals'] = customer_totals($id);
    $stmt = db()->prepare(
        'SELECT id, type, number, status, total_cents, paid_cents, created_at, entered_at
         FROM documents WHERE customer_id = ? ORDER BY created_at DESC, id DESC LIMIT 500'
    );
    $stmt->execute([$id]);
    $c['documents'] = $stmt->fetchAll();
    return $c;
}

/** Admin: edit a customer. Their old bills keep what was printed on them. */
function update_customer(int $id, array $in, array $user): array
{
    $new = [
        'name'    => v_str_opt($in['name'] ?? null, 'Name', 100),
        'phone'   => v_text_opt($in['phone'] ?? null, 'Phone', 100) ?? invalid('Phone', 'Enter a phone number.'),
        'address' => v_text_opt($in['address'] ?? null, 'Address', 250),
        'notes'   => v_text_opt($in['notes'] ?? null, 'Notes', 500),
    ];
    $key = phone_key($new['phone']) ?? invalid('Phone', 'Enter a phone number with at least 9 digits, e.g. 0771234567.');
    transaction(function (PDO $pdo) use ($id, $new, $key) {
        $stmt = $pdo->prepare('SELECT * FROM customers WHERE id = ? FOR UPDATE');
        $stmt->execute([$id]);
        $c = $stmt->fetch() ?: throw new ApiError(404, 'Customer not found.');
        if ($key !== $c['phone_key']) {
            $stmt = $pdo->prepare('SELECT name, phone FROM customers WHERE phone_key = ? AND id <> ?');
            $stmt->execute([$key, $id]);
            if ($other = $stmt->fetch()) {
                invalid('Phone', 'Another customer (' . ($other['name'] ?? $other['phone']) . ') already has this phone number.');
            }
            $pdo->prepare('UPDATE customers SET phone_key = ? WHERE id = ?')->execute([$key, $id]);
        }
        save_customer_changes($c, $new, 'edited');
    });
    return get_customer($id);
}

/**
 * Admin, one time: make customers from bills saved before the customer list existed.
 * Groups unlinked bills by their first phone number; uses the newest bill's name/address for a new customer.
 * Preview (commit = false) changes nothing. Commit adds the customers and links the bills, all or nothing.
 * Never changes what a bill says.
 */
function find_customers_in_bills(array $in, array $user): array
{
    $commit = v_bool($in['commit'] ?? false, 'Commit');
    $run = function () use ($commit, $user) {
        $pdo = db();
        $docs = $pdo->query(
            'SELECT id, customer_name, customer_phone, customer_address FROM documents
             WHERE customer_id IS NULL AND customer_phone IS NOT NULL AND customer_phone <> \'\'
             ORDER BY created_at, id' . ($commit ? ' FOR UPDATE' : '')
        )->fetchAll();

        $groups = [];
        $noNumber = 0;
        foreach ($docs as $d) {
            $key = phone_key($d['customer_phone']);
            if ($key === null) {
                $noNumber++;
                continue;
            }
            $g = &$groups[$key];
            $g['ids'][] = (int) $d['id'];
            $g['phone'] = trim($d['customer_phone']);             // newest bill wins (sorted oldest first)
            if (($d['customer_name'] ?? '') !== '') {
                $g['name'] = $d['customer_name'];
            }
            if (($d['customer_address'] ?? '') !== '') {
                $g['address'] = $d['customer_address'];
            }
            unset($g);
        }

        $existing = [];
        if ($groups !== []) {
            $keys = array_map('strval', array_keys($groups));
            $stmt = $pdo->prepare('SELECT phone_key, id, name FROM customers WHERE phone_key IN ('
                . implode(',', array_fill(0, count($keys), '?')) . ')' . ($commit ? ' FOR UPDATE' : ''));
            $stmt->execute($keys);
            foreach ($stmt->fetchAll() as $r) {
                $existing[$r['phone_key']] = $r;
            }
        }

        $new = [];
        $linkedToExisting = 0;
        foreach ($groups as $key => $g) {
            $key = (string) $key;
            if (isset($existing[$key])) {
                $linkedToExisting += count($g['ids']);
                $customerId = (int) $existing[$key]['id'];
            } else {
                $new[] = ['name' => $g['name'] ?? null, 'phone' => $g['phone'], 'bills' => count($g['ids'])];
                $customerId = null;
                if ($commit) {
                    $pdo->prepare('INSERT INTO customers (phone_key, phone, name, address, created_by) VALUES (?, ?, ?, ?, ?)')
                        ->execute([$key, $g['phone'], $g['name'] ?? null, $g['address'] ?? null, $user['id']]);
                    $customerId = (int) $pdo->lastInsertId();
                }
            }
            if ($commit) {
                $ids = $g['ids'];
                $pdo->prepare('UPDATE documents SET customer_id = ? WHERE customer_id IS NULL AND id IN ('
                    . implode(',', array_fill(0, count($ids), '?')) . ')')->execute([$customerId, ...$ids]);
            }
        }

        $report = [
            'bills_linked'          => array_sum(array_map(fn ($g) => count($g['ids']), $groups)),
            'new_customers'         => $new,
            'bills_to_existing'     => $linkedToExisting,
            'bills_without_number'  => $noNumber,
            'committed'             => $commit,
        ];
        if ($commit && $groups !== []) {
            audit('customers_found_in_bills', 'customer', null,
                  ['customers_added' => count($new), 'bills_linked' => $report['bills_linked']]);
        }
        return $report;
    };
    return $commit ? transaction($run) : $run();
}

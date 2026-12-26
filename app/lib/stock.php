<?php
// Inventory: stock items and every change to their quantity.
declare(strict_types=1);

function list_stock(bool $includeInactive = false): array
{
    $sql = 'SELECT id, sku, name, category, unit, cost_cents, price_cents, quantity, low_stock_level, is_active,
                   (quantity <= low_stock_level) AS is_low
            FROM stock_items' . ($includeInactive ? '' : ' WHERE is_active = 1') . ' ORDER BY category, name';
    return array_map('cast_stock_row', db()->query($sql)->fetchAll());
}

function find_stock(int $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM stock_items WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ? cast_stock_row($row) : null;
}

function cast_stock_row(array $row): array
{
    foreach (['is_active', 'is_low'] as $k) {
        if (array_key_exists($k, $row)) {
            $row[$k] = (bool) $row[$k];
        }
    }
    return $row;
}

function validate_stock_input(array $in): array
{
    $sku = v_str_opt($in['sku'] ?? null, 'SKU / code', 50);
    return [
        'sku'             => $sku,
        'name'            => v_str($in['name'] ?? null, 'Name', 1, 150),
        'category'        => v_str($in['category'] ?? null, 'Category', 1, 50),
        'unit'            => v_str($in['unit'] ?? 'pcs', 'Unit', 1, 20),
        'cost_cents'      => v_money($in['cost_cents'] ?? 0, 'Cost price'),
        'price_cents'     => v_money($in['price_cents'] ?? null, 'Selling price'),
        'low_stock_level' => v_int($in['low_stock_level'] ?? 0, 'Low stock level', 0, 1_000_000),
    ];
}

function create_stock_item(array $in, array $user): array
{
    $data = validate_stock_input($in);
    $opening = v_int($in['quantity'] ?? 0, 'Opening quantity', 0, 1_000_000);

    $id = transaction(function (PDO $pdo) use ($data, $opening, $user) {
        try {
            $pdo->prepare(
                'INSERT INTO stock_items (sku, name, category, unit, cost_cents, price_cents, low_stock_level, quantity)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 0)'
            )->execute([$data['sku'], $data['name'], $data['category'], $data['unit'],
                        $data['cost_cents'], $data['price_cents'], $data['low_stock_level']]);
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                throw new ApiError(409, 'Another item already uses that SKU / code.');
            }
            throw $e;
        }
        $id = (int) $pdo->lastInsertId();
        if ($opening > 0) {
            change_stock($id, $opening, 'adjustment', null, (int) $user['id'], 'Opening stock');
        }
        audit('stock_item_created', 'stock_item', $id, $data + ['opening_quantity' => $opening]);
        return $id;
    });
    return find_stock($id);
}

function update_stock_item(int $id, array $in, array $user): array
{
    $before = find_stock($id) ?? throw new ApiError(404, 'Stock item not found.');
    $data = validate_stock_input($in);
    $data['is_active'] = array_key_exists('is_active', $in) ? v_bool($in['is_active'], 'Active') : $before['is_active'];

    try {
        db()->prepare(
            'UPDATE stock_items SET sku = ?, name = ?, category = ?, unit = ?, cost_cents = ?, price_cents = ?,
             low_stock_level = ?, is_active = ?, updated_at = NOW() WHERE id = ?'
        )->execute([$data['sku'], $data['name'], $data['category'], $data['unit'], $data['cost_cents'],
                    $data['price_cents'], $data['low_stock_level'], (int) $data['is_active'], $id]);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') {
            throw new ApiError(409, 'Another item already uses that SKU / code.');
        }
        throw $e;
    }

    // Log only what changed, with old and new values.
    $changes = [];
    foreach ($data as $k => $v) {
        if ($before[$k] != $v) {
            $changes[$k] = ['from' => $before[$k], 'to' => $v];
        }
    }
    if ($changes) {
        audit('stock_item_updated', 'stock_item', $id, $changes);
    }
    return find_stock($id);
}

/** Manual stock change by an admin: a purchase (stock in) or a correction. */
function adjust_stock(int $id, array $in, array $user): array
{
    find_stock($id) ?? throw new ApiError(404, 'Stock item not found.');
    $reason = v_enum($in['reason'] ?? null, 'Reason', ['purchase', 'adjustment']);
    $change = v_int($in['change'] ?? null, 'Quantity change', -1_000_000, 1_000_000);
    if ($change === 0) {
        invalid('Quantity change', 'Quantity change cannot be zero.');
    }
    if ($reason === 'purchase' && $change < 0) {
        invalid('Quantity change', 'A purchase must add stock.');
    }
    $note = v_str_opt($in['note'] ?? null, 'Note', 255);
    if ($reason === 'adjustment' && $note === null) {
        invalid('Note', 'Please give a reason for the adjustment.');
    }

    transaction(function () use ($id, $change, $reason, $note, $user) {
        $after = change_stock($id, $change, $reason, null, (int) $user['id'], $note);
        audit('stock_adjusted', 'stock_item', $id, ['change' => $change, 'reason' => $reason, 'note' => $note, 'quantity_after' => $after]);
    });
    return find_stock($id);
}

/**
 * Change an item's quantity and record the movement. Must be called inside a transaction.
 * Locks the item row so two sales at the same moment can't both take the last unit.
 * Returns the new quantity.
 */
function change_stock(int $itemId, int $change, string $reason, ?int $documentId, int $userId, ?string $note = null): int
{
    $pdo = db();
    $stmt = $pdo->prepare('SELECT name, quantity, unit FROM stock_items WHERE id = ? FOR UPDATE');
    $stmt->execute([$itemId]);
    $item = $stmt->fetch() ?: throw new ApiError(404, 'Stock item not found.');

    $after = (int) $item['quantity'] + $change;
    if ($after < 0) {
        throw new ApiError(422, sprintf('Not enough stock of "%s": only %d %s left.', $item['name'], $item['quantity'], $item['unit']));
    }

    $pdo->prepare('UPDATE stock_items SET quantity = ?, updated_at = NOW() WHERE id = ?')->execute([$after, $itemId]);
    $pdo->prepare(
        'INSERT INTO stock_movements (stock_item_id, change_qty, quantity_after, reason, note, document_id, user_id)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    )->execute([$itemId, $change, $after, $reason, $note, $documentId, $userId]);
    return $after;
}

function stock_movements(int $id): array
{
    $stmt = db()->prepare(
        'SELECT m.id, m.change_qty, m.quantity_after, m.reason, m.note, m.created_at,
                d.number AS document_number, u.full_name AS user_name
         FROM stock_movements m
         JOIN users u ON u.id = m.user_id
         LEFT JOIN documents d ON d.id = m.document_id
         WHERE m.stock_item_id = ? ORDER BY m.id DESC LIMIT 200'
    );
    $stmt->execute([$id]);
    return $stmt->fetchAll();
}

/**
 * Stock categories: the ones added with the "+" button (kept in settings) plus any
 * already used by stock items, without repeats (case ignored), sorted.
 */
function stock_categories(): array
{
    $used = db()->query('SELECT DISTINCT category FROM stock_items')->fetchAll(PDO::FETCH_COLUMN);
    $all = [];
    foreach (array_merge(get_setting('stock_categories') ?? [], $used) as $c) {
        $c = trim((string) $c);
        if ($c !== '' && !isset($all[mb_strtolower($c)])) {
            $all[mb_strtolower($c)] = $c;
        }
    }
    natcasesort($all);
    return array_values($all);
}

function add_stock_category(array $in, array $user): array
{
    $name = v_str($in['name'] ?? null, 'Category', 1, 50);
    $existing = array_filter(stock_categories(), fn ($c) => mb_strtolower($c) === mb_strtolower($name));
    if ($existing) {
        // Already there: just hand back the existing spelling.
        return ['name' => array_values($existing)[0], 'categories' => stock_categories()];
    }
    $saved = get_setting('stock_categories') ?? [];
    if (count($saved) >= 200) {
        invalid('name', 'There are too many categories. Remove some unused ones first.');
    }
    $saved[] = $name;
    save_setting('stock_categories', $saved, (int) $user['id']);
    audit('stock_category_added', 'setting', null, ['name' => $name]);
    return ['name' => $name, 'categories' => stock_categories()];
}

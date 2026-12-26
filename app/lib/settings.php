<?php
// Admin-editable settings: the price list and the shop details printed on invoices.
declare(strict_types=1);

const PAPER_SIZES      = ['A4', 'A3', 'A5', 'Legal'];
const LAMINATION_SIZES = ['A3', 'A4', '4R', 'ID'];
const PRINT_RATE_KEYS  = ['bw_single', 'bw_double', 'colour_single', 'colour_double'];
const LEAFLET_SIZES    = ['A5', 'A4'];
const CARD_OPTION_KEYS = ['base', 'double_side', 'full_colour', 'half_colour', 'lam_matt', 'lam_transparent', 'corner_cut'];

/** Example prices (in cents) used until the admin saves real ones. */
function default_prices(): array
{
    return [
        'print' => [
            'paper' => ['A4' => 200, 'A3' => 400, 'A5' => 100, 'Legal' => 300],
            'rates' => ['bw_single' => 500, 'bw_double' => 800, 'colour_single' => 3000, 'colour_double' => 5500],
        ],
        'card' => [
            'base' => 1000, 'double_side' => 500, 'full_colour' => 1500, 'half_colour' => 800,
            'lam_matt' => 500, 'lam_transparent' => 400, 'corner_cut' => 200,
        ],
        'lamination' => ['A3' => 20000, 'A4' => 10000, '4R' => 6000, 'ID' => 4000],
        // Price per leaflet by size; same four rate keys as printing.
        'leaflet' => [
            'A5' => ['bw_single' => 500, 'bw_double' => 800, 'colour_single' => 2000, 'colour_double' => 3500],
            'A4' => ['bw_single' => 800, 'bw_double' => 1300, 'colour_single' => 3500, 'colour_double' => 6000],
        ],
    ];
}

function default_shop(): array
{
    return ['name' => 'My Print Shop', 'tagline' => '', 'address' => '', 'phone' => '', 'email' => '',
            'social' => '', 'bank_details' => '', 'invoice_footer' => '',
            'quotation_message' => 'A 50% advance payment is required to confirm the work'];
}

function get_setting(string $name): ?array
{
    $stmt = db()->prepare('SELECT value FROM settings WHERE name = ?');
    $stmt->execute([$name]);
    $value = $stmt->fetchColumn();
    return $value === false ? null : json_decode($value, true);
}

function save_setting(string $name, array $value, int $userId): void
{
    db()->prepare(
        'INSERT INTO settings (name, value, updated_at, updated_by) VALUES (?, ?, NOW(), ?)
         ON DUPLICATE KEY UPDATE value = VALUES(value), updated_at = NOW(), updated_by = VALUES(updated_by)'
    )->execute([$name, json_encode($value, JSON_UNESCAPED_UNICODE), $userId]);
}

function get_prices(): array
{
    // Fill in example prices for anything added after the list was saved (e.g. leaflets).
    return array_replace_recursive(default_prices(), get_setting('prices') ?? []);
}

/** True until an admin has saved the price list at least once. */
function prices_are_examples(): bool
{
    return get_setting('prices') === null;
}

function get_shop(): array
{
    return array_merge(default_shop(), get_setting('shop') ?? []);
}

/** Check a submitted price list: every price must be present and a valid amount in cents. */
function validate_prices(array $in): array
{
    $out = ['print' => ['paper' => [], 'rates' => []], 'card' => [], 'lamination' => [], 'leaflet' => []];
    foreach (PAPER_SIZES as $size) {
        $out['print']['paper'][$size] = v_money($in['print']['paper'][$size] ?? null, "Paper price $size");
    }
    foreach (PRINT_RATE_KEYS as $key) {
        $out['print']['rates'][$key] = v_money($in['print']['rates'][$key] ?? null, "Print price $key");
    }
    foreach (CARD_OPTION_KEYS as $key) {
        $out['card'][$key] = v_money($in['card'][$key] ?? null, "Business card price $key");
    }
    foreach (LAMINATION_SIZES as $size) {
        $out['lamination'][$size] = v_money($in['lamination'][$size] ?? null, "Lamination price $size");
    }
    foreach (LEAFLET_SIZES as $size) {
        foreach (PRINT_RATE_KEYS as $key) {
            $out['leaflet'][$size][$key] = v_money($in['leaflet'][$size][$key] ?? null, "Leaflet price $size $key");
        }
    }
    return $out;
}

function validate_shop(array $in): array
{
    return [
        'name'           => v_str($in['name'] ?? '', 'Shop name', 1, 100),
        'tagline'        => v_str($in['tagline'] ?? '', 'Tagline', 0, 100),
        'address'        => v_str($in['address'] ?? '', 'Address', 0, 250),
        'phone'          => v_str($in['phone'] ?? '', 'Phone', 0, 50),
        'email'          => v_str($in['email'] ?? '', 'Email', 0, 100),
        'social'         => v_str($in['social'] ?? '', 'Social media handle', 0, 100),
        'bank_details'   => v_text_opt($in['bank_details'] ?? '', 'Bank details', 300) ?? '',
        'invoice_footer' => v_str($in['invoice_footer'] ?? '', 'Invoice footer', 0, 250),
        'quotation_message' => v_str($in['quotation_message'] ?? '', 'Quotation message', 0, 250),
    ];
}

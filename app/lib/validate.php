<?php
// Input checks. Each function returns a clean value or throws a 422 error naming the field.
declare(strict_types=1);

function invalid(string $field, string $message): never
{
    throw new ApiError(422, $message, [$field => $message]);
}

/** Whole number within [min, max]. Accepts 5 or "5", rejects 5.5, "5a", true. */
function v_int(mixed $value, string $field, int $min, int $max): int
{
    if (is_string($value) && preg_match('/^-?\d{1,15}$/', trim($value))) {
        $value = (int) trim($value);
    }
    if (!is_int($value)) {
        invalid($field, "$field must be a whole number.");
    }
    if ($value < $min || $value > $max) {
        invalid($field, "$field must be between $min and $max.");
    }
    return $value;
}

/** Money in cents: 0 up to Rs. 10,000,000. */
function v_money(mixed $value, string $field): int
{
    return v_int($value, $field, 0, 1_000_000_000);
}

/** Text, trimmed, with control characters removed. */
function v_str(mixed $value, string $field, int $min, int $max): string
{
    if ($value === null) {
        $value = '';
    }
    if (!is_string($value)) {
        invalid($field, "$field must be text.");
    }
    $value = trim(preg_replace('/[\x00-\x1F\x7F]/u', ' ', $value) ?? '');
    $len = mb_strlen($value);
    if ($len < $min) {
        invalid($field, $min === 1 ? "$field is required." : "$field must be at least $min characters.");
    }
    if ($len > $max) {
        invalid($field, "$field must be at most $max characters.");
    }
    return $value;
}

/** Optional text: returns null when empty. */
function v_str_opt(mixed $value, string $field, int $max): ?string
{
    $s = v_str($value, $field, 0, $max);
    return $s === '' ? null : $s;
}

/** Optional text that may span several lines (e.g. two phone numbers, bank details). */
function v_text_opt(mixed $value, string $field, int $max): ?string
{
    if ($value === null) {
        return null;
    }
    if (!is_string($value)) {
        invalid($field, "$field must be text.");
    }
    // Keep line breaks, drop other control characters, trim each line, max 10 lines.
    $value = str_replace(["\r\n", "\r"], "\n", $value);
    $value = preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/u', ' ', $value) ?? '';
    $lines = array_slice(array_map('trim', explode("\n", $value)), 0, 10);
    $value = trim(implode("\n", $lines));
    if (mb_strlen($value) > $max) {
        invalid($field, "$field must be at most $max characters.");
    }
    return $value === '' ? null : $value;
}

function v_enum(mixed $value, string $field, array $allowed): string
{
    if (!is_string($value) || !in_array($value, $allowed, true)) {
        invalid($field, "$field must be one of: " . implode(', ', $allowed) . '.');
    }
    return $value;
}

function v_bool(mixed $value, string $field): bool
{
    if (!is_bool($value)) {
        invalid($field, "$field must be true or false.");
    }
    return $value;
}

/** Date as YYYY-MM-DD. */
function v_date(mixed $value, string $field): string
{
    if (!is_string($value)) {
        invalid($field, "$field must be a date (YYYY-MM-DD).");
    }
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    if (!$d || $d->format('Y-m-d') !== $value) {
        invalid($field, "$field must be a date (YYYY-MM-DD).");
    }
    return $value;
}

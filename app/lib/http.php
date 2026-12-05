<?php
declare(strict_types=1);

/**
 * An error that is safe to show to the user (bad input, not allowed, not found...).
 * Anything else that goes wrong is logged and shown only as a generic message.
 */
class ApiError extends RuntimeException
{
    public function __construct(public readonly int $status, string $message, public readonly array $fields = [])
    {
        parent::__construct($message);
    }
}

function respond(mixed $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

function request_method(): string
{
    return strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
}

/** The JSON body of a POST/PUT request, as an array. */
function body(): array
{
    static $parsed = null;
    if ($parsed !== null) {
        return $parsed;
    }
    $type = $_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? '';
    if (!str_starts_with(strtolower($type), 'application/json')) {
        throw new ApiError(415, 'Requests must be sent as JSON.');
    }
    $raw = file_get_contents('php://input', false, null, 0, 1_000_001);
    if ($raw === false || strlen($raw) > 1_000_000) {
        throw new ApiError(413, 'Request is too large.');
    }
    try {
        $data = $raw === '' ? [] : json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new ApiError(400, 'Request body is not valid JSON.');
    }
    if (!is_array($data)) {
        throw new ApiError(400, 'Request body must be a JSON object.');
    }
    return $parsed = $data;
}

function query_param(string $name): ?string
{
    $value = $_GET[$name] ?? null;
    return is_string($value) && $value !== '' ? $value : null;
}

function client_ip(): string
{
    // REMOTE_ADDR only: X-Forwarded-For can be faked by anyone.
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}

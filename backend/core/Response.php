<?php
/** JSON responses using the uniform CampusHub envelope. */
final class Response
{
    public static function json(mixed $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => true, 'data' => $data], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    public static function error(string $code, string $message, int $status = 400, array $fields = []): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        $err = ['code' => $code, 'message' => $message];
        if ($fields) $err['fields'] = $fields;
        echo json_encode(['ok' => false, 'error' => $err], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    public static function fromHttpError(HttpError $e): never
    {
        self::error($e->errorCode, $e->getMessage(), $e->status, $e->fields);
    }
}

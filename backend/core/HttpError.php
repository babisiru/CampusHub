<?php
/** HTTP exception carrying a status code + machine-readable error code. */
class HttpError extends RuntimeException
{
    public function __construct(
        public int $status,
        public string $errorCode,
        string $message,
        public array $fields = []
    ) {
        parent::__construct($message);
    }

    public static function badRequest(string $code, string $message, array $fields = []): self
    { return new self(400, $code, $message, $fields); }

    public static function unauthorized(string $message = 'Authentication required.', string $code = 'UNAUTHENTICATED'): self
    { return new self(401, $code, $message); }

    public static function forbidden(string $message = 'You do not have access to this resource.', string $code = 'FORBIDDEN'): self
    { return new self(403, $code, $message); }

    public static function notFound(string $message = 'Not found.', string $code = 'NOT_FOUND'): self
    { return new self(404, $code, $message); }

    public static function conflict(string $code, string $message, array $fields = []): self
    { return new self(409, $code, $message, $fields); }

    public static function unprocessable(string $code, string $message, array $fields = []): self
    { return new self(422, $code, $message, $fields); }

    public static function tooMany(string $message = 'Too many requests. Please try again later.', string $code = 'RATE_LIMITED'): self
    { return new self(429, $code, $message); }

    public static function unsupportedMediaType(string $code, string $message): self
    { return new self(415, $code, $message); }
}

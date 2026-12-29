<?php
/** Server-side validation helper → structured field errors. */
final class Validator
{
    private array $errors = [];
    private array $fields = [];

    public static function make(): self { return new self(); }

    public function __construct()
    {
        $this->v = [];
    }

    private array $v;

    public function input(array $data): self
    {
        $this->v = $data;
        return $this;
    }

    public function required(string $key, ?string $label = null): self
    {
        $val = $this->v[$key] ?? null;
        if ($val === null || (is_string($val) && trim($val) === '')) {
            $this->fail($key, ($label ?? $key) . ' is required.');
        }
        return $this;
    }

    public function string(string $key, int $min = 0, int $max = 255, ?string $label = null): self
    {
        $val = $this->v[$key] ?? null;
        if ($val === null || $val === '') return $this;
        if (!is_string($val)) {
            $this->fail($key, ($label ?? $key) . ' is invalid.');
            return $this;
        }
        $len = mb_strlen(trim($val));
        if ($len < $min) $this->fail($key, ($label ?? $key) . " must be at least $min characters.");
        elseif ($len > $max) $this->fail($key, ($label ?? $key) . " must be at most $max characters.");
        return $this;
    }

    public function email(string $key, ?string $label = null): self
    {
        $val = trim((string) ($this->v[$key] ?? ''));
        if ($val === '') return $this;
        if (!filter_var($val, FILTER_VALIDATE_EMAIL)) {
            $this->fail($key, ($label ?? $key) . ' must be a valid email address.');
        }
        return $this;
    }

    public function pattern(string $key, string $regex, string $message, ?string $label = null): self
    {
        $val = $this->v[$key] ?? null;
        if ($val === null || $val === '') return $this;
        if (!is_string($val) || !preg_match($regex, $val)) {
            $this->fail($key, $message);
        }
        return $this;
    }

    public function oneOf(string $key, array $allowed, ?string $label = null): self
    {
        $val = $this->v[$key] ?? null;
        if ($val === null || $val === '') return $this;
        if (!in_array($val, $allowed, true)) {
            $this->fail($key, ($label ?? $key) . ' has an invalid value.');
        }
        return $this;
    }

    public function datetime(string $key, ?string $label = null): self
    {
        $val = $this->v[$key] ?? null;
        if ($val === null || $val === '') return $this;
        $ts = strtotime((string) $val);
        if ($ts === false) {
            $this->fail($key, ($label ?? $key) . ' must be a valid date/time.');
        }
        return $this;
    }

    public function intRange(string $key, int $min, int $max, ?string $label = null): self
    {
        $val = $this->v[$key] ?? null;
        if ($val === null || $val === '') return $this;
        if (!is_numeric($val) || (int) $val < $min || (int) $val > $max) {
            $this->fail($key, ($label ?? $key) . " must be between $min and $max.");
        }
        return $this;
    }

    private function fail(string $key, string $message): void
    {
        $this->errors[] = $message;
        $this->fields[$key] = $message;
    }

    public function passes(): bool { return $this->errors === []; }

    /** Throws 422 with field errors when validation failed. */
    public function check(): void
    {
        if ($this->errors) {
            throw new HttpError(422, 'VALIDATION_FAILED', $this->errors[0], $this->fields);
        }
    }

    public function errors(): array { return $this->fields; }
}

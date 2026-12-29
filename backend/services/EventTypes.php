<?php
/** Calendar display categories backed by the existing event_categories table. */
final class EventTypes
{
    public const LABELS = [
        'official_exam' => 'Official exam', 'assignment' => 'Assignment', 'deadline' => 'Deadline',
        'seminar' => 'Seminar', 'workshop' => 'Workshop', 'competition' => 'Competition',
        'meeting' => 'Meeting', 'reminder' => 'Informal reminder'
    ];

    public static function kindForName(?string $name): string
    {
        $name = strtolower(trim((string) $name));
        foreach (self::LABELS as $kind => $label) {
            if ($name === strtolower($label) || $name === $kind || $name === str_replace('_', ' ', $kind)) return $kind;
        }
        return match (true) {
            str_contains($name, 'exam'), str_contains($name, 'quiz') => 'official_exam',
            str_contains($name, 'assignment') => 'assignment',
            str_contains($name, 'deadline') => 'deadline',
            str_contains($name, 'seminar') => 'seminar',
            str_contains($name, 'workshop'), str_contains($name, 'lab') => 'workshop',
            str_contains($name, 'competition'), str_contains($name, 'contest') => 'competition',
            str_contains($name, 'meeting'), str_contains($name, 'council') => 'meeting',
            str_contains($name, 'reminder'), str_contains($name, 'study group') => 'reminder',
            default => 'event'
        };
    }

    public static function categoryId(string $kind): int
    {
        if (!isset(self::LABELS[$kind])) throw HttpError::unprocessable('INVALID_EVENT_TYPE', 'Select a valid event type.');
        $name = self::LABELS[$kind];
        Database::exec('INSERT IGNORE INTO event_categories (name) VALUES (?)', 's', [$name]);
        return (int) Database::value('SELECT id FROM event_categories WHERE name = ? LIMIT 1', 's', [$name]);
    }
}

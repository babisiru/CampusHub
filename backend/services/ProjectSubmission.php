<?php
/** Store the files and publish a new project in one submission. */
final class ProjectSubmission
{
    public static function publish(Request $req, int $studentId): int
    {
        $stored = [];
        try {
            foreach (['project_file' => 'file', 'cover_image' => 'cover'] as $field => $kind) {
                $upload = $req->file($field);
                if ($upload === null) continue;
                $file = Files::storeUpload($upload, 'projects', $kind === 'file' ? ['zip'] : []);
                $stored[$kind] = $file;
                if ($kind === 'cover' && !in_array($file['mime'], ['image/jpeg', 'image/png'], true)) {
                    throw HttpError::unprocessable('INVALID_COVER', 'The cover must be a JPG or PNG image.');
                }
            }
            return Database::tx(function () use ($req, $studentId, $stored) {
                Database::exec(
                    "INSERT INTO student_projects
                     (student_id, title, description, category_id, demo_url, repo_url, status, privacy, submitted_at, decided_at)
                     VALUES (?, ?, ?, ?, ?, ?, 'published', ?, NOW(), NOW())",
                    'ississs',
                    [$studentId, trim($req->str('title')), trim($req->str('description')), $req->int('category_id'),
                     trim($req->str('demo_url')) ?: null, trim($req->str('repo_url')) ?: null, $req->str('privacy', 'public')]
                );
                $id = Database::insertId();
                $tech = $req->input('technologies', []);
                if (is_array($tech)) {
                    foreach (array_unique($tech) as $name) {
                        if (!is_string($name)) continue;
                        $name = trim($name);
                        if ($name !== '' && mb_strlen($name) <= 40) {
                            Database::exec('INSERT INTO project_technologies (project_id, name) VALUES (?, ?)', 'is', [$id, $name]);
                        }
                    }
                }
                foreach ($stored as $kind => $file) {
                    Database::exec(
                        'INSERT INTO project_files (project_id, kind, original_filename, stored_path, mime, size_bytes)
                         VALUES (?, ?, ?, ?, ?, ?)', 'issssi',
                        [$id, $kind, $file['original'], $file['path'], $file['mime'], (int) $file['size']]
                    );
                }
                // Use the same approved snapshot format as the existing publish flow.
                ShowcaseController::writeSnapshot($id);
                return $id;
            });
        } catch (Throwable $e) {
            foreach ($stored as $file) Files::deleteStored($file['path']);
            throw $e;
        }
    }
}

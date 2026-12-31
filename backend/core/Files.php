<?php
/**
 * Upload validation & storage (spec §12, §16 defaults):
 * allowed: PDF, DOCX, PPTX, PNG, JPG · max 7 MB (configurable) ·
 * generated filenames · stored OUTSIDE the web root · never auto-extract.
 */
final class Files
{
    /** extension => acceptable real MIME types (server-side finfo check) */
    private const MIME_MAP = [
        'pdf'  => ['application/pdf'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                   'application/zip',
                   'application/octet-stream'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation',
                   'application/zip',
                   'application/octet-stream'],
        'png'  => ['image/png'],
        'jpg'  => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'zip'  => ['application/zip', 'application/x-zip-compressed', 'application/octet-stream'],
    ];

    private const BLOCKED_MIMES = [
        'application/x-executable', 'application/x-dosexec', 'application/x-msdos-program',
        'application/x-sh', 'application/x-php', 'text/x-php', 'application/x-httpd-php',
        'application/x-elf', 'application/java-archive', 'text/html', 'application/javascript',
        'text/x-perl', 'text/x-python', 'application/x-msdownload',
    ];

    public static function allowedExtensions(): array
    {
        $raw = App::setting('file_allowed_types', 'pdf,docx,pptx,png,jpg') ?? 'pdf,docx,pptx,png,jpg';
        return array_values(array_filter(array_map('strtolower', array_map('trim', explode(',', $raw)))));
    }

    public static function maxBytes(): int
    {
        return (int) (App::setting('file_max_bytes', '7340032') ?? 7340032);
    }

    /**
     * Validate a $_FILES entry and store it.
     * @param array $file one entry of $_FILES
     * @param string $subdir e.g. 'materials', 'assignments/submissions'
     * @return array{original:string, path:string, mime:string, size:int}
     * @throws HttpError 413/415/400
     */
    public static function storeUpload(array $file, string $subdir, array $extraExtensions = []): array
    {
        $err = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err !== UPLOAD_ERR_OK) {
            if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
                throw new HttpError(413, 'FILE_TOO_LARGE', 'File is too large.');
            }
            throw new HttpError(400, 'UPLOAD_FAILED', 'Upload failed. Please try again.');
        }

        $size = (int) ($file['size'] ?? 0);
        $max = self::maxBytes();
        if ($size <= 0) throw new HttpError(400, 'UPLOAD_EMPTY', 'Uploaded file is empty.');
        if ($size > $max) {
            $mb = round($max / 1048576, 1);
            throw new HttpError(413, 'FILE_TOO_LARGE', "File exceeds the $mb MB limit.");
        }

        $original = self::sanitizeName((string) ($file['name'] ?? 'file'));
        $ext = strtolower(pathinfo($original, PATHINFO_EXTENSION));
        $allowed = array_values(array_unique(array_merge(
            self::allowedExtensions(),
            array_map('strtolower', $extraExtensions)
        )));
        if (!in_array($ext, $allowed, true)) {
            throw new HttpError(415, 'FILE_TYPE_NOT_ALLOWED',
                'File type not allowed. Allowed: ' . strtoupper(implode(', ', $allowed)) . '.');
        }

        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            throw new HttpError(400, 'UPLOAD_FAILED', 'Upload failed. Please try again.');
        }

        // real content check — never trust the extension
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = (string) $finfo->file($tmp);
        if (in_array($mime, self::BLOCKED_MIMES, true)) {
            throw new HttpError(415, 'FILE_TYPE_NOT_ALLOWED', 'This file type is not allowed.');
        }
        $okMimes = self::MIME_MAP[$ext] ?? [];
        // jpg files sometimes sniff as image/png-like pjpeg
        if ($ext === 'jpg' && $mime === 'image/pjpeg') $mime = 'image/jpeg';
        if ($okMimes && !in_array($mime, $okMimes, true)) {
            throw new HttpError(415, 'FILE_TYPE_NOT_ALLOWED',
                'File content does not match its extension.');
        }

        $dir = App::storagePath('uploads/' . $subdir);
        if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new HttpError(500, 'STORAGE_ERROR', 'Storage is unavailable.');
        }
        $storedName = bin2hex(random_bytes(16)) . '.' . $ext;
        $dest = $dir . '/' . $storedName;
        if (!move_uploaded_file($tmp, $dest)) {
            throw new HttpError(500, 'STORAGE_ERROR', 'Could not store the uploaded file.');
        }
        @chmod($dest, 0640);

        return [
            'original' => mb_substr($original, 0, 200),
            'path' => 'uploads/' . $subdir . '/' . $storedName,
            'mime' => $mime,
            'size' => $size,
        ];
    }

    /** Absolute path from a stored relative path — refuses traversal. */
    public static function absolute(string $relative): string
    {
        $base = realpath(App::storagePath());
        $full = realpath(App::storagePath(ltrim($relative, '/')));
        if ($base === false || $full === false || !str_starts_with($full, $base . DIRECTORY_SEPARATOR)) {
            throw new HttpError(404, 'FILE_NOT_FOUND', 'File not found.');
        }
        return $full;
    }

    /** Stream a stored file after the caller has authorized access. */
    public static function stream(string $relative, string $downloadName, string $mime, bool $inline = false): never
    {
        $path = self::absolute($relative);
        if (!is_file($path)) {
            throw new HttpError(404, 'FILE_NOT_FOUND', 'File not found.');
        }
        $safe = str_replace(['"', "\r", "\n"], '', $downloadName);
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . filesize($path));
        $disposition = $inline && in_array($mime, ['image/jpeg', 'image/png'], true) ? 'inline' : 'attachment';
        header('Content-Disposition: ' . $disposition . '; filename="' . $safe . '"');
        header('X-Content-Type-Options: nosniff');
        readfile($path);
        exit;
    }

    public static function deleteStored(string $relative): void
    {
        try {
            $path = self::absolute($relative);
            @unlink($path);
        } catch (HttpError) {
            // already gone
        }
    }

    private static function sanitizeName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[^\w.\- ]+/u', '_', $name) ?? 'file';
        return trim(preg_replace('/\s+/', ' ', $name)) ?: 'file';
    }
}

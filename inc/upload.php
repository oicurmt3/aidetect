<?php
declare(strict_types=1);

/**
 * Read a pasted-text file upload without writing it to disk.
 *
 * Supports plain text and Markdown only. Extension is checked for the user's
 * benefit; the content is still validated as UTF-8 and size-limited.
 */
function read_text_upload(array $file, int $maxChars = 60000): array
{
    $name = basename((string) ($file['name'] ?? 'upload'));
    $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);

    if ($error !== UPLOAD_ERR_OK) {
        $messages = [
            UPLOAD_ERR_INI_SIZE => 'That file is larger than this server accepts.',
            UPLOAD_ERR_FORM_SIZE => 'That file is larger than this form accepts.',
            UPLOAD_ERR_PARTIAL => 'The upload was interrupted. Try again.',
            UPLOAD_ERR_NO_FILE => 'Choose a file to upload.',
            UPLOAD_ERR_NO_TMP_DIR => 'The server has no temporary upload folder.',
            UPLOAD_ERR_CANT_WRITE => 'The server could not read the upload.',
            UPLOAD_ERR_EXTENSION => 'A server extension stopped the upload.',
        ];
        return ['ok' => false, 'error' => $messages[$error] ?? 'The file upload failed.'];
    }

    if ((int) ($file['size'] ?? 0) > 512 * 1024) {
        return ['ok' => false, 'error' => 'Upload a file smaller than 512 KB.'];
    }

    $tmp = (string) ($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        return ['ok' => false, 'error' => 'The upload could not be read.'];
    }

    $extension = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));
    if (!in_array($extension, ['txt', 'md', 'markdown'], true)) {
        return ['ok' => false, 'error' => 'Only .txt, .md or .markdown files can be uploaded.'];
    }

    $raw = file_get_contents($tmp);
    if (!is_string($raw)) {
        return ['ok' => false, 'error' => 'The uploaded file could not be read.'];
    }
    if (str_contains($raw, "\0")) {
        return ['ok' => false, 'error' => 'That does not look like a plain text file.'];
    }
    if (!mb_check_encoding($raw, 'UTF-8')) {
        return ['ok' => false, 'error' => 'The file must be UTF-8 text.'];
    }

    $raw = preg_replace('~^\xEF\xBB\xBF~', '', $raw) ?? $raw;
    $raw = str_replace(["\r\n", "\r"], "\n", $raw);
    if (trim($raw) === '') {
        return ['ok' => false, 'error' => 'That file is empty.'];
    }
    if (chars($raw) > $maxChars) {
        return ['ok' => false, 'error' => 'That file is longer than this tool handles (' . number_format($maxChars) . ' characters).'];
    }

    return ['ok' => true, 'text' => $raw, 'name' => $name];
}

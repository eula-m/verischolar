<?php
declare(strict_types=1);

/**
 * Validates one uploaded file against the format OSAS configured ($fileType = 'image' | 'pdf'),
 * checks size, extension and the real MIME type, then stores it under a random name.
 * Throws RuntimeException with a user-friendly message on failure.
 */
function store_upload(array $file, string $label, string $fileType): array
{
    $cfg = FILE_TYPES[$fileType] ?? null;
    if ($cfg === null) {
        throw new RuntimeException("\"$label\" has an invalid file type setting. Please tell OSAS.");
    }
    $err = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($err === UPLOAD_ERR_NO_FILE) {
        throw new RuntimeException("Please upload a file for \"$label\".");
    }
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
        throw new RuntimeException("\"$label\" is larger than " . (MAX_UPLOAD_BYTES / 1048576) . " MB.");
    }
    if ($err !== UPLOAD_ERR_OK || !is_uploaded_file((string)$file['tmp_name'])) {
        throw new RuntimeException("Upload failed for \"$label\". Please try again.");
    }
    if ((int)$file['size'] > MAX_UPLOAD_BYTES) {
        throw new RuntimeException("\"$label\" is larger than " . (MAX_UPLOAD_BYTES / 1048576) . " MB.");
    }
    if ((int)$file['size'] === 0) {
        throw new RuntimeException("\"$label\" is an empty file.");
    }

    $ext   = strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION));
    $mime  = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']) ?: '';
    $wrong = "\"$label\" must be a " . $cfg['label'] . ' file.';
    if (!in_array($ext, $cfg['ext'], true) || !in_array($mime, $cfg['mime'], true)) {
        throw new RuntimeException($wrong);
    }
    if ($fileType === 'image' && @getimagesize($file['tmp_name']) === false) {
        throw new RuntimeException($wrong);
    }

    if (!is_dir(UPLOAD_DIR)) {
        mkdir(UPLOAD_DIR, 0775, true);
    }
    $stored = bin2hex(random_bytes(16)) . '.' . ($ext === 'jpeg' ? 'jpg' : $ext);
    if (!move_uploaded_file($file['tmp_name'], UPLOAD_DIR . $stored)) {
        throw new RuntimeException("Could not save the file for \"$label\".");
    }
    return [
        'original' => mb_substr(basename((string)$file['name']), 0, 255),
        'stored'   => $stored,
        'mime'     => $mime,
        'size'     => (int)$file['size'],
    ];
}

function delete_upload(string $stored): void
{
    $path = UPLOAD_DIR . basename($stored);
    if (is_file($path)) {
        @unlink($path);
    }
    // also remove the pictures made for the applicant record (XLSX)
    foreach (glob(UPLOAD_DIR . 'previews/' . pathinfo($path, PATHINFO_FILENAME) . '[-.]*') ?: [] as $preview) {
        @unlink($preview);
    }
}

/** Extracts one entry from a multi-file input such as name="doc[12]". */
function uploaded_entry(?array $files, $key): array
{
    return [
        'name'     => $files['name'][$key]     ?? '',
        'tmp_name' => $files['tmp_name'][$key] ?? '',
        'error'    => $files['error'][$key]    ?? UPLOAD_ERR_NO_FILE,
        'size'     => $files['size'][$key]     ?? 0,
    ];
}


/**
 * Guesses the surname from a full name.
 *  - "Dela Cruz, Juan P."  -> "Dela Cruz"   (comma = "Surname, Given names")
 *  - "Juan P. Dela Cruz"   -> "Dela Cruz"   (surname particles such as De, Dela, Del, San are kept)
 *  - "Maria Santos"        -> "Santos"
 */
function student_surname(string $fullName): string
{
    $fullName = trim(preg_replace('/\s+/u', ' ', $fullName) ?? $fullName);
    if ($fullName === '') {
        return 'Student';
    }
    if (str_contains($fullName, ',')) {
        $sur = trim(explode(',', $fullName, 2)[0]);
        return $sur !== '' ? $sur : $fullName;
    }
    $parts = explode(' ', $fullName);
    if (count($parts) === 1) {
        return $parts[0];
    }
    $particles = ['de', 'del', 'dela', 'delos', 'delas', 'di', 'da', 'van', 'von', 'san', 'santa', 'sta', 'sta.', 'la', 'las', 'los', 'mac', 'mc'];
    $i = count($parts) - 1;                       // last word is always part of the surname
    while ($i > 1 && in_array(mb_strtolower(rtrim($parts[$i - 1], '.')), array_map(fn($p) => rtrim($p, '.'), $particles), true)) {
        $i--;                                     // pull in particles that come right before it
    }
    return implode(' ', array_slice($parts, $i));
}

/** Removes characters that are not allowed in file names. */
function safe_file_label(string $text): string
{
    $text = preg_replace('/[\\\\\/:*?"<>|\x00-\x1F]+/u', ' ', $text) ?? $text;
    $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text, " .");
    return $text !== '' ? $text : 'Document';
}

/**
 * Automatic file name for a submitted requirement:  "<Surname>_<Requirement name>.<ext>"
 * e.g. cor.png  ->  "Dela Cruz_Certificate of Registration.png"
 */
function renamed_upload_name(string $fullName, string $requirement, string $originalName): string
{
    $ext  = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    $ext  = $ext === 'jpeg' ? 'jpg' : $ext;
    $base = safe_file_label(student_surname($fullName)) . '_' . safe_file_label($requirement);
    return mb_substr($base, 0, 200) . ($ext !== '' ? '.' . $ext : '');
}

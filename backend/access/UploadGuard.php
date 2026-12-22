<?php
/**
 * Safe Upload & Path Validation Helpers
 */

if (!function_exists('mdash_validate_image_upload')) {
    function mdash_validate_image_upload(array $file, int $maxBytes = 5242880): array
    {
        if (!isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) {
            return ['ok' => false, 'error' => 'Upload failed. Please try again.'];
        }
        if (empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
            return ['ok' => false, 'error' => 'Invalid uploaded file.'];
        }
        $size = (int)($file['size'] ?? 0);
        if ($size <= 0 || $size > $maxBytes) {
            return ['ok' => false, 'error' => 'Image file size exceeds the allowed limit (5 MB).'];
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $detectedMime = (string)$finfo->file($file['tmp_name']);
        $mimeToExt = [
            'image/jpeg' => 'jpg',
            'image/png'  => 'png',
            'image/gif'  => 'gif',
            'image/webp' => 'webp',
        ];

        if (!isset($mimeToExt[$detectedMime])) {
            return ['ok' => false, 'error' => 'Invalid image format. Allowed: JPG, PNG, GIF, WEBP.'];
        }

        $imgInfo = @getimagesize($file['tmp_name']);
        if ($imgInfo === false) {
            return ['ok' => false, 'error' => 'Uploaded file is not a valid image.'];
        }

        return [
            'ok'   => true,
            'ext'  => $mimeToExt[$detectedMime],
            'mime' => $detectedMime,
        ];
    }
}

if (!function_exists('mdash_validate_pdf_upload')) {
    function mdash_validate_pdf_upload(array $file, int $maxBytes = 20971520): array
    {
        if (!isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) {
            return ['ok' => false, 'error' => 'File upload error.'];
        }
        if (empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
            return ['ok' => false, 'error' => 'Invalid uploaded file.'];
        }
        $size = (int)($file['size'] ?? 0);
        if ($size <= 0 || $size > $maxBytes) {
            return ['ok' => false, 'error' => 'PDF file exceeds the maximum allowed size.'];
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $detectedMime = (string)$finfo->file($file['tmp_name']);
        $allowedMimes = ['application/pdf', 'application/x-pdf'];
        if (!in_array($detectedMime, $allowedMimes, true)) {
            return ['ok' => false, 'error' => 'Only valid PDF files are allowed.'];
        }

        $fh = @fopen($file['tmp_name'], 'rb');
        $header = $fh ? (string)fread($fh, 5) : '';
        if ($fh) {
            fclose($fh);
        }
        if (strpos($header, '%PDF-') !== 0) {
            return ['ok' => false, 'error' => 'Uploaded file is not a valid PDF document.'];
        }

        return ['ok' => true, 'ext' => 'pdf', 'mime' => 'application/pdf'];
    }
}

if (!function_exists('mdash_recording_mime_map')) {
    function mdash_recording_mime_map(): array
    {
        return [
            // Audio recording formats
            'mp3'  => ['audio/mpeg', 'audio/mp3', 'audio/mpeg3', 'audio/x-mpeg-3', 'application/octet-stream'],
            'wav'  => ['audio/wav', 'audio/x-wav', 'audio/wave', 'audio/vnd.wave', 'application/octet-stream'],
            'm4a'  => ['audio/mp4', 'audio/x-m4a', 'audio/m4a', 'audio/aac', 'video/mp4', 'application/octet-stream'],
            'aac'  => ['audio/aac', 'audio/x-aac', 'audio/mp4', 'application/octet-stream'],
            'ogg'  => ['audio/ogg', 'video/ogg', 'application/ogg', 'application/octet-stream'],
            'oga'  => ['audio/ogg', 'application/ogg', 'application/octet-stream'],
            'opus' => ['audio/opus', 'audio/ogg', 'audio/webm', 'application/ogg', 'application/octet-stream'],
            'flac' => ['audio/flac', 'audio/x-flac', 'application/octet-stream'],
            'wma'  => ['audio/x-ms-wma', 'video/x-ms-asf', 'application/vnd.ms-asf', 'application/octet-stream'],
            'amr'  => ['audio/amr', 'audio/3gpp', 'application/octet-stream'],
            '3gp'  => ['audio/3gpp', 'video/3gpp', 'application/octet-stream'],
            '3g2'  => ['audio/3gpp2', 'video/3gpp2', 'application/octet-stream'],
            'weba' => ['audio/webm', 'video/webm', 'application/octet-stream'],
            'aiff' => ['audio/aiff', 'audio/x-aiff', 'application/octet-stream'],
            'aif'  => ['audio/aiff', 'audio/x-aiff', 'application/octet-stream'],
            'caf'  => ['audio/x-caf', 'audio/caf', 'application/octet-stream'],
            'ac3'  => ['audio/ac3', 'application/octet-stream'],
            'mid'  => ['audio/midi', 'audio/x-midi', 'application/octet-stream'],
            'midi' => ['audio/midi', 'audio/x-midi', 'application/octet-stream'],
            'mka'  => ['audio/x-matroska', 'video/x-matroska', 'application/octet-stream'],
            'wv'   => ['audio/wavpack', 'audio/x-wavpack', 'application/octet-stream'],
            'spx'  => ['audio/ogg', 'audio/speex', 'application/ogg', 'application/octet-stream'],
            'gsm'  => ['audio/x-gsm', 'audio/gsm', 'application/octet-stream'],
            // Video / screen / call recording formats
            'mp4'  => ['video/mp4', 'audio/mp4', 'application/mp4', 'application/octet-stream'],
            'webm' => ['video/webm', 'audio/webm', 'application/octet-stream'],
            'mov'  => ['video/quicktime', 'video/mp4', 'application/octet-stream'],
            'mkv'  => ['video/x-matroska', 'application/octet-stream'],
            'avi'  => ['video/x-msvideo', 'video/avi', 'video/msvideo', 'application/octet-stream'],
            'm4v'  => ['video/x-m4v', 'video/mp4', 'application/octet-stream'],
            'wmv'  => ['video/x-ms-wmv', 'video/x-ms-asf', 'application/vnd.ms-asf', 'application/octet-stream'],
            'mpeg' => ['video/mpeg', 'audio/mpeg', 'application/octet-stream'],
            'mpg'  => ['video/mpeg', 'audio/mpeg', 'application/octet-stream'],
            'ogv'  => ['video/ogg', 'application/ogg', 'application/octet-stream'],
            'flv'  => ['video/x-flv', 'application/octet-stream'],
            'ts'   => ['video/mp2t', 'video/mpeg', 'application/octet-stream'],
            'mts'  => ['video/mp2t', 'application/octet-stream'],
        ];
    }
}

if (!function_exists('mdash_validate_recording_upload')) {
    function mdash_validate_recording_upload(array $file, int $maxBytes = 104857600): array
    {
        if (!isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) {
            $errCode = (int)($file['error'] ?? -1);
            if ($errCode === UPLOAD_ERR_INI_SIZE || $errCode === UPLOAD_ERR_FORM_SIZE) {
                return ['ok' => false, 'error' => 'Recording file exceeds the server upload size limit.'];
            }
            return ['ok' => false, 'error' => 'Recording upload failed. Please try again.'];
        }
        if (empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
            return ['ok' => false, 'error' => 'Invalid uploaded recording file.'];
        }
        $size = (int)($file['size'] ?? 0);
        if ($size <= 0 || $size > $maxBytes) {
            $mb = (int)round($maxBytes / (1024 * 1024));
            return ['ok' => false, 'error' => "Recording file size exceeds the allowed limit ({$mb} MB)."];
        }

        $ext = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
        $map = mdash_recording_mime_map();
        if ($ext === '' || !isset($map[$ext])) {
            return ['ok' => false, 'error' => 'Unsupported recording format.'];
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $detectedMime = strtolower(trim((string)$finfo->file($file['tmp_name'])));

        // Reject active script/document MIME types explicitly
        $blockedMimes = [
            'text/x-php',
            'application/x-php',
            'application/x-httpd-php',
            'text/html',
            'application/xhtml+xml',
            'application/javascript',
            'text/javascript',
            'image/svg+xml',
            'application/x-sh',
            'application/x-executable',
            'application/x-dosexec',
        ];
        if (in_array($detectedMime, $blockedMimes, true)) {
            return ['ok' => false, 'error' => 'File content does not match a valid recording format.'];
        }

        $allowedForExt = $map[$ext];
        $isMediaMime = strpos($detectedMime, 'audio/') === 0 || strpos($detectedMime, 'video/') === 0;
        if (!in_array($detectedMime, $allowedForExt, true) && !$isMediaMime) {
            return ['ok' => false, 'error' => "Invalid MIME type ({$detectedMime}) for .{$ext} recording."];
        }

        return [
            'ok'   => true,
            'ext'  => $ext,
            'mime' => $detectedMime !== '' ? $detectedMime : $allowedForExt[0],
        ];
    }
}

if (!function_exists('mdash_validate_attachment_upload')) {
    function mdash_validate_attachment_upload(array $file, int $maxBytes = 10485760, bool $allowMedia = false, int $maxMediaBytes = 104857600): array
    {
        if (!isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) {
            $errCode = (int)($file['error'] ?? -1);
            if ($errCode === UPLOAD_ERR_INI_SIZE || $errCode === UPLOAD_ERR_FORM_SIZE) {
                return ['ok' => false, 'error' => 'Uploaded file exceeds the server upload size limit.'];
            }
            return ['ok' => false, 'error' => 'Attachment upload failed.'];
        }
        if (empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
            return ['ok' => false, 'error' => 'Invalid uploaded file.'];
        }
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $detectedMime = strtolower(trim((string)$finfo->file($file['tmp_name'])));
        if (in_array($detectedMime, ['application/pdf', 'application/x-pdf'], true)) {
            return mdash_validate_pdf_upload($file, $maxBytes);
        }
        if (strpos($detectedMime, 'image/') === 0) {
            return mdash_validate_image_upload($file, $maxBytes);
        }
        if ($allowMedia) {
            $ext = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
            $recMap = mdash_recording_mime_map();
            if (isset($recMap[$ext]) || strpos($detectedMime, 'audio/') === 0 || strpos($detectedMime, 'video/') === 0) {
                return mdash_validate_recording_upload($file, $maxMediaBytes);
            }
        }
        return mdash_validate_image_upload($file, $maxBytes);
    }
}

if (!function_exists('mdash_validate_tabular_upload')) {
    function mdash_validate_tabular_upload(array $file, int $maxBytes = 10485760, int $maxUncompressedBytes = 20971520): array
    {
        if (!isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) {
            return ['ok' => false, 'error' => 'File upload error.'];
        }
        if (empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
            return ['ok' => false, 'error' => 'Invalid uploaded file.'];
        }
        $size = (int)($file['size'] ?? 0);
        if ($size <= 0 || $size > $maxBytes) {
            return ['ok' => false, 'error' => 'Spreadsheet/CSV file exceeds the maximum allowed size (10 MB).'];
        }

        $ext = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
        if (!in_array($ext, ['csv', 'txt', 'xlsx'], true)) {
            return ['ok' => false, 'error' => 'Unsupported tabular file format. Upload CSV or XLSX.'];
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $detectedMime = strtolower(trim((string)$finfo->file($file['tmp_name'])));

        if ($ext === 'xlsx') {
            $allowedXlsxMimes = [
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'application/zip',
                'application/x-zip-compressed',
                'application/octet-stream',
            ];
            if (!in_array($detectedMime, $allowedXlsxMimes, true)) {
                return ['ok' => false, 'error' => 'Invalid XLSX spreadsheet MIME type.'];
            }
            if (!class_exists(\ZipArchive::class)) {
                return ['ok' => false, 'error' => 'PHP ZipArchive extension is required to read .xlsx files.'];
            }
            $zip = new \ZipArchive();
            if ($zip->open($file['tmp_name']) !== true) {
                return ['ok' => false, 'error' => 'Uploaded file is not a valid XLSX archive.'];
            }
            $totalUncompressed = 0;
            $maxEntries = 150;
            if ($zip->numFiles <= 0 || $zip->numFiles > $maxEntries) {
                $zip->close();
                return ['ok' => false, 'error' => 'XLSX archive exceeds safe entry limits.'];
            }
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if (!is_array($stat)) {
                    continue;
                }
                $entrySize = (int)($stat['size'] ?? 0);
                if ($entrySize < 0 || $entrySize > $maxUncompressedBytes) {
                    $zip->close();
                    return ['ok' => false, 'error' => 'XLSX entry exceeds maximum safe decompressed size.'];
                }
                $totalUncompressed += $entrySize;
                if ($totalUncompressed > $maxUncompressedBytes) {
                    $zip->close();
                    return ['ok' => false, 'error' => 'XLSX decompressed content exceeds safe size limit (potential ZIP bomb).'];
                }
            }
            $zip->close();
            return ['ok' => true, 'ext' => 'xlsx', 'mime' => $detectedMime];
        }

        $allowedCsvMimes = ['text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel', 'application/octet-stream'];
        if (!in_array($detectedMime, $allowedCsvMimes, true)) {
            return ['ok' => false, 'error' => 'Invalid CSV/text file MIME type.'];
        }
        return ['ok' => true, 'ext' => $ext, 'mime' => $detectedMime];
    }
}

if (!function_exists('mdash_validate_product_import_upload')) {
    /**
     * Validates bulk product import uploads (.xls, .xlsx, .csv, .tsv, .txt, .pdf)
     * with MIME/magic-byte sniffing, active-script rejection, and ZIP-bomb checks.
     */
    function mdash_validate_product_import_upload(array $file, int $maxBytes = 15728640, int $maxUncompressedBytes = 31457280): array
    {
        if (!isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) {
            $errCode = (int)($file['error'] ?? -1);
            if ($errCode === UPLOAD_ERR_INI_SIZE || $errCode === UPLOAD_ERR_FORM_SIZE) {
                return ['ok' => false, 'error' => 'Uploaded file exceeds the server upload size limit.'];
            }
            return ['ok' => false, 'error' => 'File upload failed. Please try again.'];
        }
        if (empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
            return ['ok' => false, 'error' => 'Invalid uploaded file.'];
        }

        $size = (int)($file['size'] ?? 0);
        if ($size <= 0 || $size > $maxBytes) {
            $mb = (int)round($maxBytes / (1024 * 1024));
            return ['ok' => false, 'error' => "File size exceeds the maximum allowed limit ({$mb} MB)."];
        }

        $ext = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
        if ($ext === 'pdf') {
            return mdash_validate_pdf_upload($file, $maxBytes);
        }

        if ($ext === 'xlsx') {
            return mdash_validate_tabular_upload($file, $maxBytes, $maxUncompressedBytes);
        }

        if (in_array($ext, ['csv', 'tsv', 'txt'], true)) {
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $detectedMime = strtolower(trim((string)$finfo->file($file['tmp_name'])));
            $blockedMimes = [
                'text/x-php',
                'application/x-php',
                'application/x-httpd-php',
                'application/javascript',
                'text/javascript',
                'application/x-sh',
                'application/x-executable',
                'application/x-dosexec',
            ];
            if (in_array($detectedMime, $blockedMimes, true)) {
                return ['ok' => false, 'error' => 'Invalid CSV/text file content.'];
            }
            $head = (string)@file_get_contents($file['tmp_name'], false, null, 0, 1024);
            if (strpos($head, "\0") !== false) {
                return ['ok' => false, 'error' => 'Uploaded CSV/text file appears to contain binary data.'];
            }
            return ['ok' => true, 'ext' => $ext, 'mime' => $detectedMime ?: 'text/csv'];
        }

        if ($ext === 'xls') {
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $detectedMime = strtolower(trim((string)$finfo->file($file['tmp_name'])));
            $blockedMimes = [
                'text/x-php',
                'application/x-php',
                'application/x-httpd-php',
                'application/javascript',
                'text/javascript',
                'application/x-sh',
                'application/x-executable',
                'application/x-dosexec',
            ];
            if (in_array($detectedMime, $blockedMimes, true)) {
                return ['ok' => false, 'error' => 'Uploaded .xls file contains an unsupported or unsafe format.'];
            }

            $head = (string)@file_get_contents($file['tmp_name'], false, null, 0, 16);
            // ZIP container disguised with .xls extension (.xlsx saved as .xls)
            if (strpos($head, "PK\x03\x04") === 0) {
                if (!class_exists(\ZipArchive::class)) {
                    return ['ok' => false, 'error' => 'PHP ZipArchive extension is required to read zipped Excel files.'];
                }
                $zip = new \ZipArchive();
                if ($zip->open($file['tmp_name']) !== true) {
                    return ['ok' => false, 'error' => 'Uploaded Excel archive is corrupted or invalid.'];
                }
                $totalUncompressed = 0;
                $maxEntries = 150;
                if ($zip->numFiles <= 0 || $zip->numFiles > $maxEntries) {
                    $zip->close();
                    return ['ok' => false, 'error' => 'Excel archive exceeds safe entry limits.'];
                }
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $stat = $zip->statIndex($i);
                    if (!is_array($stat)) {
                        continue;
                    }
                    $entrySize = (int)($stat['size'] ?? 0);
                    if ($entrySize < 0 || $entrySize > $maxUncompressedBytes) {
                        $zip->close();
                        return ['ok' => false, 'error' => 'Excel entry exceeds maximum safe decompressed size.'];
                    }
                    $totalUncompressed += $entrySize;
                    if ($totalUncompressed > $maxUncompressedBytes) {
                        $zip->close();
                        return ['ok' => false, 'error' => 'Excel decompressed content exceeds safe size limit.'];
                    }
                }
                $zip->close();
                return ['ok' => true, 'ext' => 'xls', 'mime' => $detectedMime];
            }

            // Binary OLE2 Compound Document (.xls BIFF8/BIFF5)
            if (substr($head, 0, 8) === "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1") {
                return ['ok' => true, 'ext' => 'xls', 'mime' => $detectedMime ?: 'application/vnd.ms-excel'];
            }

            // SpreadsheetML 2003 XML, HTML-table XLS export, or CSV/TSV saved as .xls
            $sample = (string)@file_get_contents($file['tmp_name'], false, null, 0, 4096);
            $trimmed = ltrim(preg_replace('/^\xEF\xBB\xBF/', '', $sample) ?? $sample);
            if (
                stripos($trimmed, '<workbook') !== false ||
                stripos($trimmed, '<?xml') === 0 ||
                stripos($trimmed, '<html') !== false ||
                stripos($trimmed, '<table') !== false ||
                strpos($sample, "\0") === false
            ) {
                return ['ok' => true, 'ext' => 'xls', 'mime' => $detectedMime ?: 'application/vnd.ms-excel'];
            }

            return ['ok' => false, 'error' => 'Uploaded .xls file format is not recognized as a valid Excel spreadsheet.'];
        }

        return ['ok' => false, 'error' => 'Unsupported file format. Upload XLS, XLSX, CSV, or PDF.'];
    }
}

if (!function_exists('mdash_safe_load_xml')) {
    function mdash_safe_load_xml(string $xmlContent): ?\SimpleXMLElement
    {
        if ($xmlContent === '' || preg_match('/<!(?:DOCTYPE|ENTITY)\b/i', $xmlContent)) {
            return null;
        }
        $prevErrors = libxml_use_internal_errors(true);
        try {
            $flags = LIBXML_NONET | LIBXML_NOCDATA;
            $el = @simplexml_load_string($xmlContent, 'SimpleXMLElement', $flags);
            return ($el instanceof \SimpleXMLElement) ? $el : null;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prevErrors);
        }
    }
}

if (!function_exists('mdash_resolve_safe_path')) {
    function mdash_resolve_safe_path(string $baseDir, string $fileName): ?string
    {
        if (
            $fileName === '' ||
            strpos($fileName, "\0") !== false ||
            strpos($fileName, '..') !== false ||
            strpos($fileName, '/') !== false ||
            strpos($fileName, '\\') !== false
        ) {
            return null;
        }
        $realBase = realpath($baseDir);
        if ($realBase === false) {
            return null;
        }
        $cleanName = basename($fileName);
        if ($cleanName === '' || $cleanName === '.' || $cleanName === '..') {
            return null;
        }
        $candidate = $realBase . DIRECTORY_SEPARATOR . $cleanName;
        $realFile = realpath($candidate);
        if ($realFile === false || !is_file($realFile)) {
            return null;
        }
        $prefix = rtrim($realBase, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (strpos($realFile, $prefix) !== 0) {
            return null;
        }
        return $realFile;
    }
}

if (!function_exists('mdash_resolve_storage_file')) {
    /**
     * Resolve a stored document inside the primary backend/storage subdirectory,
     * falling back safely to legacy upload directories under public/ or project root.
     */
    function mdash_resolve_storage_file(string $primarySubDir, string $fileName, array $legacyRelDirs = []): ?string
    {
        if (strpos($fileName, "\0") !== false || strpos($fileName, '..') !== false) {
            return null;
        }
        $cleanName = basename(str_replace('\\', '/', trim($fileName)));
        if ($cleanName === '' || $cleanName === '.' || $cleanName === '..' || strpos($cleanName, '.') === 0) {
            return null;
        }

        $candidateDirs = [];
        if (function_exists('mdash_storage_path')) {
            $candidateDirs[] = mdash_storage_path($primarySubDir);
        }

        $roots = [];
        if (defined('MDASH_PUBLIC_ROOT')) {
            $roots[] = MDASH_PUBLIC_ROOT;
        }
        if (defined('MDASH_ROOT')) {
            $roots[] = MDASH_ROOT;
        }

        foreach ($legacyRelDirs as $relDir) {
            $cleanRel = trim(str_replace(['\\', '..'], ['/', ''], (string)$relDir), '/');
            if ($cleanRel === '') {
                continue;
            }
            $osRel = str_replace('/', DIRECTORY_SEPARATOR, $cleanRel);
            foreach ($roots as $root) {
                $candidateDirs[] = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $osRel;
            }
        }

        $seen = [];
        foreach ($candidateDirs as $dir) {
            $realDir = realpath($dir);
            if ($realDir === false || !is_dir($realDir) || isset($seen[$realDir])) {
                continue;
            }
            $seen[$realDir] = true;
            $resolved = mdash_resolve_safe_path($realDir, $cleanName);
            if ($resolved !== null) {
                return $resolved;
            }
        }

        return null;
    }
}

if (!function_exists('mdash_detect_stream_mime')) {
    /**
     * Detect MIME type for safe document streaming, falling back to magic bytes
     * when finfo reports generic octet-stream for valid PDFs or images.
     */
    function mdash_detect_stream_mime(string $filePath): string
    {
        $mime = '';
        if (class_exists('\finfo')) {
            $finfo = @new \finfo(FILEINFO_MIME_TYPE);
            if ($finfo) {
                $detected = @$finfo->file($filePath);
                if (is_string($detected)) {
                    $mime = strtolower(trim(explode(';', $detected)[0]));
                }
            }
        }

        $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        $isGeneric = ($mime === '' || in_array($mime, ['application/octet-stream', 'binary/octet-stream', 'text/plain'], true));

        if ($ext === 'pdf' && ($mime === 'application/pdf' || $mime === 'application/x-pdf' || $isGeneric)) {
            $fh = @fopen($filePath, 'rb');
            $head = $fh ? (string)fread($fh, 16) : '';
            if ($fh) {
                fclose($fh);
            }
            if (strpos(ltrim($head), '%PDF-') === 0) {
                return 'application/pdf';
            }
        }

        if ($isGeneric && in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) {
            $imgInfo = @getimagesize($filePath);
            if (is_array($imgInfo) && !empty($imgInfo['mime'])) {
                return strtolower((string)$imgInfo['mime']);
            }
        }

        $extFallbackMime = [
            'mp3'  => 'audio/mpeg',
            'wav'  => 'audio/wav',
            'm4a'  => 'audio/mp4',
            'aac'  => 'audio/aac',
            'ogg'  => 'audio/ogg',
            'oga'  => 'audio/ogg',
            'opus' => 'audio/ogg',
            'flac' => 'audio/flac',
            'wma'  => 'audio/x-ms-wma',
            'amr'  => 'audio/amr',
            '3gp'  => 'video/3gpp',
            '3g2'  => 'video/3gpp2',
            'weba' => 'audio/webm',
            'aiff' => 'audio/aiff',
            'aif'  => 'audio/aiff',
            'caf'  => 'audio/x-caf',
            'ac3'  => 'audio/ac3',
            'mid'  => 'audio/midi',
            'midi' => 'audio/midi',
            'mka'  => 'audio/x-matroska',
            'mp4'  => 'video/mp4',
            'webm' => 'video/webm',
            'mov'  => 'video/quicktime',
            'mkv'  => 'video/x-matroska',
            'avi'  => 'video/x-msvideo',
            'm4v'  => 'video/mp4',
            'wmv'  => 'video/x-ms-wmv',
            'mpeg' => 'video/mpeg',
            'mpg'  => 'video/mpeg',
            'ogv'  => 'video/ogg',
        ];
        if ($isGeneric && isset($extFallbackMime[$ext])) {
            return $extFallbackMime[$ext];
        }

        if ($mime === 'application/x-pdf') {
            return 'application/pdf';
        }

        return $mime !== '' ? $mime : 'application/octet-stream';
    }
}

if (!function_exists('mdash_stream_safe_file')) {
    /**
     * Stream an existing file safely after cleaning active output buffers.
     * Supports HTTP Range requests so browser audio/video players can seek recordings.
     */
    function mdash_stream_safe_file(string $filePath, string $downloadName = '', bool $inline = false): void
    {
        $mime = mdash_detect_stream_mime($filePath);
        $allowedInline = [
            'application/pdf',
            'image/jpeg',
            'image/png',
            'image/gif',
            'image/webp',
            'audio/mpeg',
            'audio/mp3',
            'audio/wav',
            'audio/x-wav',
            'audio/wave',
            'audio/mp4',
            'audio/x-m4a',
            'audio/m4a',
            'audio/aac',
            'audio/x-aac',
            'audio/ogg',
            'audio/opus',
            'audio/flac',
            'audio/x-flac',
            'audio/webm',
            'audio/aiff',
            'audio/x-aiff',
            'audio/x-caf',
            'audio/amr',
            'audio/3gpp',
            'audio/3gpp2',
            'video/mp4',
            'video/webm',
            'video/ogg',
            'video/quicktime',
            'video/3gpp',
            'video/3gpp2',
            'application/ogg',
        ];
        if (!in_array($mime, $allowedInline, true)) {
            $mime = 'application/octet-stream';
            $inline = false;
        }

        $baseName = $downloadName !== '' ? $downloadName : basename($filePath);
        $safeDownloadName = preg_replace('/[^a-zA-Z0-9._-]/', '_', basename($baseName));
        if ($safeDownloadName === '' || $safeDownloadName === '.' || $safeDownloadName === '..') {
            $safeDownloadName = 'document';
        }
        $disposition = $inline ? 'inline' : 'attachment';
        $fileSize = (int)filesize($filePath);

        while (ob_get_level() > 0) {
            @ob_end_clean();
        }

        header('X-Content-Type-Options: nosniff');
        header('Content-Type: ' . $mime);
        header('Content-Disposition: ' . $disposition . '; filename="' . $safeDownloadName . '"');
        header('Accept-Ranges: bytes');
        header('Cache-Control: private, no-store, max-age=0');

        $isMedia = $inline && (strpos($mime, 'audio/') === 0 || strpos($mime, 'video/') === 0 || $mime === 'application/ogg');
        $rangeHeader = isset($_SERVER['HTTP_RANGE']) ? trim((string)$_SERVER['HTTP_RANGE']) : '';
        if ($isMedia && $fileSize > 0 && preg_match('/^bytes=(\d*)-(\d*)$/', $rangeHeader, $matches)) {
            $start = $matches[1] !== '' ? (int)$matches[1] : 0;
            $end = $matches[2] !== '' ? (int)$matches[2] : ($fileSize - 1);
            if ($matches[1] === '' && $matches[2] !== '') {
                $suffixLen = (int)$matches[2];
                $start = max(0, $fileSize - $suffixLen);
                $end = $fileSize - 1;
            }
            if ($start >= $fileSize || $end < $start) {
                http_response_code(416);
                header("Content-Range: bytes */{$fileSize}");
                return;
            }
            $end = min($end, $fileSize - 1);
            $length = $end - $start + 1;

            http_response_code(206);
            header("Content-Range: bytes {$start}-{$end}/{$fileSize}");
            header('Content-Length: ' . (string)$length);

            $fp = @fopen($filePath, 'rb');
            if ($fp !== false) {
                fseek($fp, $start);
                $remaining = $length;
                while ($remaining > 0 && !feof($fp)) {
                    $chunk = fread($fp, min(8192, $remaining));
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    echo $chunk;
                    $remaining -= strlen($chunk);
                }
                fclose($fp);
            }
            return;
        }

        header('Content-Length: ' . (string)$fileSize);
        readfile($filePath);
    }
}

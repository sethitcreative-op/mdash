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

if (!function_exists('mdash_validate_attachment_upload')) {
    function mdash_validate_attachment_upload(array $file, int $maxBytes = 10485760): array
    {
        if (!isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) {
            return ['ok' => false, 'error' => 'Attachment upload failed.'];
        }
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $detectedMime = (string)$finfo->file($file['tmp_name']);
        if (in_array($detectedMime, ['application/pdf', 'application/x-pdf'], true)) {
            return mdash_validate_pdf_upload($file, $maxBytes);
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

        if ($mime === 'application/x-pdf') {
            return 'application/pdf';
        }

        return $mime !== '' ? $mime : 'application/octet-stream';
    }
}

if (!function_exists('mdash_stream_safe_file')) {
    /**
     * Stream an existing file safely after cleaning active output buffers.
     */
    function mdash_stream_safe_file(string $filePath, string $downloadName = '', bool $inline = false): void
    {
        $mime = mdash_detect_stream_mime($filePath);
        $allowedInline = ['application/pdf', 'image/jpeg', 'image/png', 'image/gif', 'image/webp'];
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

        while (ob_get_level() > 0) {
            @ob_end_clean();
        }

        header('X-Content-Type-Options: nosniff');
        header('Content-Type: ' . $mime);
        header('Content-Disposition: ' . $disposition . '; filename="' . $safeDownloadName . '"');
        header('Content-Length: ' . (string)filesize($filePath));
        header('Cache-Control: private, no-store, max-age=0');

        readfile($filePath);
    }
}

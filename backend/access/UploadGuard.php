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

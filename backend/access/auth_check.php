<?php
/**
 * Procedural Authentication Guard Bridge
 */
require_once dirname(__DIR__) . '/bootstrap/app.php';
\Mdash\Access\AuthGuard::requireAuth();

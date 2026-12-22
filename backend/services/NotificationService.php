<?php

namespace Mdash\Services;

use DateTime;
use DateTimeZone;
use Mdash\Database\Connection;
use mysqli;

/**
 * Pure-PHP Notifications Service
 */
class NotificationService
{
    public static function getNotifications(
        mysqli $conn,
        int $userId,
        int $limit = 50,
        bool $badgeOnly = false,
        int $offset = 0
    ): array {
        $limit = max(1, min(200, $limit));
        $offset = max(0, $offset);

        $countRow = Connection::fetchOne(
            $conn,
            'SELECT COUNT(*) AS unread_count FROM notifications WHERE user_id = ? AND is_read = 0',
            'i',
            [$userId]
        );
        $unreadCount = (int)($countRow['unread_count'] ?? 0);

        if ($badgeOnly) {
            return [
                'success'      => true,
                'unread_count' => $unreadCount,
            ];
        }

        $totalRow = Connection::fetchOne(
            $conn,
            'SELECT COUNT(*) AS total_count FROM notifications WHERE user_id = ?',
            'i',
            [$userId]
        );
        $totalCount = (int)($totalRow['total_count'] ?? 0);

        $rows = Connection::fetchAll(
            $conn,
            'SELECT notif_id, type, title, message, link, is_read, date, created_by
             FROM notifications
             WHERE user_id = ?
             ORDER BY date DESC, notif_id DESC
             LIMIT ?, ?',
            'iii',
            [$userId, $offset, $limit]
        );

        foreach ($rows as &$row) {
            try {
                $date = new DateTime((string)$row['date'], new DateTimeZone('UTC'));
                $date->setTimezone(new DateTimeZone('America/New_York'));
                $row['formatted_us_time'] = $date->format('M j, Y h:i A');
            } catch (\Throwable $e) {
                $row['formatted_us_time'] = (string)$row['date'];
            }
            $row['link'] = self::resolveNotificationLink($row);
        }
        unset($row);

        return [
            'success'       => true,
            'unread_count'  => $unreadCount,
            'total_count'   => $totalCount,
            'has_more'      => ($offset + count($rows)) < $totalCount,
            'notifications' => $rows,
        ];
    }

    public static function markRead(mysqli $conn, int $userId, int $notifId = 0): int
    {
        if ($notifId <= 0) {
            return Connection::execute(
                $conn,
                'UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0',
                'i',
                [$userId]
            );
        }
        return Connection::execute(
            $conn,
            'UPDATE notifications SET is_read = 1 WHERE notif_id = ? AND user_id = ?',
            'ii',
            [$notifId, $userId]
        );
    }

    /**
     * Build a length-safe notification link capped to the notifications.link VARCHAR(255) limit.
     */
    public static function buildSafeLink(string $basePath, array $params = []): string
    {
        $filtered = [];
        foreach ($params as $k => $v) {
            if ($v !== null && (string)$v !== '') {
                $filtered[$k] = (string)$v;
            }
        }
        if (empty($filtered)) {
            return mb_substr($basePath, 0, 255);
        }
        $qs = http_build_query($filtered, '', '&', PHP_QUERY_RFC3986);
        $full = $basePath . '?' . $qs;
        if (strlen($full) <= 255) {
            return $full;
        }
        // Trim optional descriptive query params first while preserving IDs
        foreach (['pharmacy', 'highlight_q', 'q'] as $trimKey) {
            if (isset($filtered[$trimKey])) {
                unset($filtered[$trimKey]);
                $qs = http_build_query($filtered, '', '&', PHP_QUERY_RFC3986);
                $full = $qs !== '' ? ($basePath . '?' . $qs) : $basePath;
                if (strlen($full) <= 255) {
                    return $full;
                }
            }
        }
        return substr($full, 0, 255);
    }

    /**
     * Normalizes legacy / empty notification links and enriches older rows with
     * entity highlight query parameters extracted from title/message.
     */
    public static function resolveNotificationLink(array $row): string
    {
        $rawLink = trim((string)($row['link'] ?? ''));
        $type = strtolower(trim((string)($row['type'] ?? '')));
        $title = trim((string)($row['title'] ?? ''));
        $message = trim((string)($row['message'] ?? ''));
        $haystack = trim($title . ' ' . $message);

        // 1. Normalize legacy PHP paths
        if ($rawLink !== '' && str_starts_with($rawLink, '/access/')) {
            $parsed = parse_url($rawLink);
            $pathLower = strtolower((string)($parsed['path'] ?? ''));
            $qStr = isset($parsed['query']) && $parsed['query'] !== '' ? ('?' . $parsed['query']) : '';
            if (str_contains($pathLower, 'aging_report')) {
                $rawLink = '/aging' . $qStr;
            } elseif (str_contains($pathLower, 'credit_memo')) {
                $rawLink = '/credit-memos' . $qStr;
            } elseif (str_contains($pathLower, 'mgp_maintracker') || str_contains($pathLower, 'tracker')) {
                $rawLink = '/trackers' . $qStr;
            } elseif (str_contains($pathLower, 'customer')) {
                $rawLink = '/customers' . $qStr;
            } else {
                $rawLink = '/dashboard';
            }
        }

        // 2. Fallback when link is empty or external/invalid
        if ($rawLink === '' || !str_starts_with($rawLink, '/') || str_starts_with($rawLink, '//')) {
            if (
                $type === 'security_alert' ||
                stripos($haystack, 'security') !== false ||
                stripos($haystack, 'otp') !== false ||
                stripos($haystack, 'password reset') !== false
            ) {
                $cat = preg_match('/\b(failed|lockout|locked out|error|incorrect|unauthorized)\b/i', $haystack)
                    ? 'failed'
                    : 'security';
                $hq = self::inferSecurityHighlightQuery($haystack);
                return self::buildSafeLink('/logs', [
                    'source'      => 'activity',
                    'category'    => $cat,
                    'highlight_q' => $hq,
                ]);
            }

            if (str_contains($type, 'sales_order') || str_starts_with($type, 'so_')) {
                $rawLink = '/erp?view=sales_orders';
            } elseif (str_contains($type, 'invoice')) {
                $rawLink = '/erp?view=invoices';
            } elseif (str_contains($type, 'credit_memo')) {
                $rawLink = '/credit-memos';
            } elseif (str_contains($type, 'aging')) {
                $rawLink = '/aging';
            } elseif (str_contains($type, 'payment') || str_contains($type, 'tracker')) {
                $rawLink = '/trackers?tab=process';
            } elseif (str_contains($type, 'customer')) {
                $rawLink = '/customers';
            } else {
                return '/dashboard';
            }
        }

        $parsed = parse_url($rawLink);
        $path = (string)($parsed['path'] ?? '/dashboard');
        $params = [];
        if (!empty($parsed['query'])) {
            parse_str((string)$parsed['query'], $params);
        }

        // 3. Enrich existing links missing specific record highlight params
        if ($path === '/erp') {
            $view = strtolower(trim((string)($params['view'] ?? '')));
            if ($view === 'sales_orders' && empty($params['highlight_so']) && empty($params['so_code'])) {
                if (preg_match('/\b(CORD-\d+|SORD-?\d+)\b/i', $haystack, $m)) {
                    $params['so_code'] = strtoupper($m[1]);
                } elseif (preg_match('/Sales Order\s+#?([A-Za-z0-9-]+)/i', $haystack, $m)) {
                    $cand = trim($m[1]);
                    if (!in_array(strtolower($cand), ['submitted', 'verified', 'changes', 'ready', 'for', 'is', 'was'], true)) {
                        $params['so_code'] = $cand;
                    }
                }
            } elseif ($view === 'invoices' && empty($params['highlight_invoice']) && empty($params['invoice_no'])) {
                if (preg_match('/\b(CINV-\d+)\b/i', $haystack, $m)) {
                    $params['invoice_no'] = strtoupper($m[1]);
                } elseif (preg_match('/\bInvoice\s+#?([A-Za-z0-9-]+)/i', $haystack, $m)) {
                    $cand = trim($m[1]);
                    if (!in_array(strtolower($cand), ['ready', 'to', 'view', 'cancelled', 'is'], true)) {
                        $params['invoice_no'] = $cand;
                    }
                } elseif (preg_match('/\bcancelled\s+([A-Za-z0-9-]+)\s*\(/i', $message, $m)) {
                    $params['invoice_no'] = trim($m[1]);
                }
            }
        } elseif ($path === '/credit-memos') {
            if (empty($params['highlight_cm']) && empty($params['credit_no'])) {
                if (preg_match('/(?:Credit\s+Memo(?:\s+Pending\s+Approval|\s+Approved|\s+Rejected)?\s*#|credit\s+memo\s*#)\s*([A-Za-z0-9_-]+)/i', $haystack, $m)) {
                    $params['credit_no'] = trim($m[1]);
                } elseif (preg_match('/\b(CM-[A-Za-z0-9-]+)\b/i', $haystack, $m)) {
                    $params['credit_no'] = strtoupper(trim($m[1]));
                } elseif (empty($params['q']) && preg_match('/credit memo\s+for\s+([^.]+?)(?:\.|\s+Amount:)/i', $message, $m)) {
                    $params['q'] = trim($m[1]);
                }
            }
        } elseif ($path === '/trackers') {
            if (empty($params['tab'])) {
                $params['tab'] = str_contains($type, 'payment') ? 'process' : 'orders';
            }
            if (empty($params['highlight_pt']) && empty($params['highlight_mt']) && empty($params['highlight_inv']) && empty($params['inv_no'])) {
                if (preg_match('/Payment Reverted to [^:]+:\s*([A-Za-z0-9#-]+)/i', $title, $m)) {
                    $params['inv_no'] = ltrim(trim($m[1]), '#');
                } elseif (preg_match('/\binvoice\s+#?([A-Za-z0-9-]+)(?:\s+from|\s+for|\s|$)/i', $message, $m)) {
                    $params['inv_no'] = trim($m[1]);
                }
            }
        } elseif ($path === '/aging') {
            if (empty($params['highlight_tracker']) && empty($params['pharmacy'])) {
                if (preg_match('/unreadable upload\s+#(\d+):\s*([^(]+?)\s*\(([^,)]+)/i', $message, $m)) {
                    $params['highlight_tracker'] = (int)$m[1];
                    $params['pharmacy'] = trim($m[2]);
                    $params['inv_no'] = trim($m[3]);
                }
            }
        } elseif ($path === '/customers') {
            if (empty($params['highlight_customer']) && empty($params['customer_id']) && empty($params['q'])) {
                if (preg_match('/\bfor\s+([^.]+?)(?:\.|\s+Amount:)/i', $message, $m)) {
                    $params['q'] = trim($m[1]);
                }
            }
        }

        return self::buildSafeLink($path, $params);
    }

    private static function inferSecurityHighlightQuery(string $haystack): string
    {
        if (stripos($haystack, 'Unauthorized Access Attempt') !== false) {
            return 'bulk payment password reset';
        }
        if (stripos($haystack, 'requested an authorization code') !== false) {
            return 'requested an OTP';
        }
        if (stripos($haystack, 'locked out') !== false) {
            return 'LOCKED OUT';
        }
        if (stripos($haystack, 'incorrect OTP') !== false) {
            return 'failed bulk-reset OTP';
        }
        if (stripos($haystack, 'failed login password confirmation') !== false) {
            return 'failed login verification';
        }
        if (stripos($haystack, 'have been updated') !== false) {
            return 'bulk password reset';
        }
        if (stripos($haystack, 'failed to update payment passwords') !== false) {
            return 'failed final bulk payment';
        }
        return '';
    }
}

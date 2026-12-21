<?php

namespace Mdash\Access\Roles;

use Mdash\Access\AuthGuard;
use Mdash\Access\RoleGuard;
use Mdash\Database\Connection;
use mysqli;

/**
 * MEM / Member Access Backend (extracted from api/access/mem/*)
 * Handles general staff/member ticket submission, ticket list, and customer directory lookup.
 */
class MemAccess
{
    public static function guard(): void
    {
        AuthGuard::requireAuth(true);
        RoleGuard::requireRole(['EMPLOYEE', 'ADMIN_SALES', 'ACCOUNTING', 'ADMIN'], true);
    }

    public static function getDashboard(mysqli $conn): array
    {
        self::guard();
        $tickets = self::listTickets($conn);
        return [
            'role'          => 'MEM',
            'ticket_count'  => count($tickets),
            'recent_tickets'=> array_slice($tickets, 0, 10),
        ];
    }

    public static function listTickets(mysqli $conn): array
    {
        self::guard();
        if (!Connection::tableExists($conn, 'ticket')) {
            return [];
        }
        return Connection::fetchAll($conn, 'SELECT ticket_id, ticket_note, ticket_status, ticket_stamp FROM ticket ORDER BY ticket_id DESC');
    }

    public static function createTicket(mysqli $conn, string $ticketNote): int
    {
        self::guard();
        $clean = trim($ticketNote);
        if ($clean === '') {
            throw new \InvalidArgumentException('Ticket note cannot be empty.');
        }
        if (!Connection::tableExists($conn, 'ticket')) {
            throw new \RuntimeException('Ticket submission is not yet enabled in this database.');
        }

        $clean = mb_substr($clean, 0, 330);
        $status = 'Pending';
        $stmt = $conn->prepare('INSERT INTO ticket (ticket_note, ticket_status, ticket_stamp) VALUES (?, ?, NOW())');
        if (!$stmt) {
            throw new \RuntimeException('Unable to create ticket right now.');
        }
        $stmt->bind_param('ss', $clean, $status);
        if (!$stmt->execute()) {
            $stmt->close();
            throw new \RuntimeException('Unable to create ticket right now.');
        }
        $id = (int)$conn->insert_id;
        $stmt->close();
        return $id;
    }

    public static function getCustomerDirectory(mysqli $conn, string $search = ''): array
    {
        self::guard();
        $like = '%' . trim($search) . '%';
        if (trim($search) === '') {
            return Connection::fetchAll(
                $conn,
                'SELECT customer_id, customer_no, customer_name, customer_phone, customer_email, shipping_address, customer_contact, pharmacy_status
                 FROM customer
                 WHERE (is_deleted = 0 OR is_deleted IS NULL)
                 ORDER BY customer_name ASC
                 LIMIT 250'
            );
        }
        return Connection::fetchAll(
            $conn,
            'SELECT customer_id, customer_no, customer_name, customer_phone, customer_email, shipping_address, customer_contact, pharmacy_status
             FROM customer
             WHERE (is_deleted = 0 OR is_deleted IS NULL)
               AND (customer_name LIKE ? OR customer_no LIKE ? OR customer_email LIKE ? OR customer_phone LIKE ?)
             ORDER BY customer_name ASC
             LIMIT 250',
            'ssss',
            [$like, $like, $like, $like]
        );
    }
}

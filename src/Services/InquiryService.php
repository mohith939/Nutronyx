<?php
declare(strict_types=1);

namespace Nutronyx\Services;

use Nutronyx\Database;
use Nutronyx\Context;
use PDO;

class InquiryService
{
    /**
     * Target notification recipient email
     */
    public const NOTIFICATION_EMAIL = EmailNotificationService::NOTIFICATION_EMAIL;

    /**
     * Ensure database schema exists
     */
    public static function ensureTables(): void
    {
        $db = Database::getConnection();

        $db->exec("
            CREATE TABLE IF NOT EXISTS customer_inquiries (
                id VARCHAR(40) PRIMARY KEY,
                website_id VARCHAR(36) NOT NULL,
                type VARCHAR(30) NOT NULL DEFAULT 'CONTACT', -- 'CONTACT' or 'PARTNERSHIP'
                name VARCHAR(150) NOT NULL,
                email VARCHAR(150) NOT NULL,
                phone VARCHAR(50),
                company VARCHAR(150),
                category VARCHAR(120),
                message TEXT NOT NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'NEW', -- 'NEW', 'CONTACTED', 'RESOLVED', 'ARCHIVED'
                admin_notes TEXT,
                ip_address VARCHAR(45),
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
            );
            CREATE INDEX IF NOT EXISTS idx_inq_wid_type ON customer_inquiries(website_id, type);
            CREATE INDEX IF NOT EXISTS idx_inq_status ON customer_inquiries(status);
            CREATE INDEX IF NOT EXISTS idx_inq_created ON customer_inquiries(created_at);
        ");
    }

    /**
     * Save a new inquiry (Contact or Partnership) and dispatch email notification
     */
    public static function createInquiry(array $data): array
    {
        self::ensureTables();
        $db = Database::getConnection();
        $websiteId = Context::getWebsiteId() ?: 'web_default_01';

        $id = 'inq_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4));
        $type = strtoupper(trim((string)($data['type'] ?? 'CONTACT')));
        if (!in_array($type, ['CONTACT', 'PARTNERSHIP'], true)) {
            $type = 'CONTACT';
        }

        $name = trim(strip_tags((string)($data['name'] ?? '')));
        $email = trim(strip_tags((string)($data['email'] ?? '')));
        $phone = trim(strip_tags((string)($data['phone'] ?? '')));
        $company = trim(strip_tags((string)($data['company'] ?? '')));
        $category = trim(strip_tags((string)($data['category'] ?? '')));
        $message = trim((string)($data['message'] ?? ''));
        $ipAddress = substr((string)($data['ip_address'] ?? ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1')), 0, 45);

        $stmt = $db->prepare("
            INSERT INTO customer_inquiries 
            (id, website_id, type, name, email, phone, company, category, message, status, admin_notes, ip_address, created_at, updated_at)
            VALUES 
            (:id, :website_id, :type, :name, :email, :phone, :company, :category, :message, 'NEW', NULL, :ip_address, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
        ");

        $stmt->execute([
            ':id'         => $id,
            ':website_id' => $websiteId,
            ':type'       => $type,
            ':name'       => $name,
            ':email'      => $email,
            ':phone'      => $phone ?: null,
            ':company'    => $company ?: null,
            ':category'   => $category ?: null,
            ':message'    => $message,
            ':ip_address' => $ipAddress,
        ]);

        $record = [
            'id'         => $id,
            'website_id' => $websiteId,
            'type'       => $type,
            'name'       => $name,
            'email'      => $email,
            'phone'      => $phone,
            'company'    => $company,
            'category'   => $category,
            'message'    => $message,
            'status'     => 'NEW',
            'created_at' => date('Y-m-d H:i:s')
        ];

        // Send email to support@nutronyx.in
        self::sendNotificationEmail($record);

        return $record;
    }

    /**
     * Dispatch notification email to support@nutronyx.in and confirmation to customer
     */
    public static function sendNotificationEmail(array $inquiry): bool
    {
        if (strtoupper((string)($inquiry['type'] ?? '')) === 'PARTNERSHIP') {
            $adminSent = EmailNotificationService::notifyPartnershipApplication($inquiry);
        } else {
            $adminSent = EmailNotificationService::notifyContactInquiry($inquiry);
        }

        try {
            EmailNotificationService::sendCustomerInquiryConfirmation($inquiry);
        } catch (\Throwable $e) {
            error_log('[InquiryService] Customer confirmation email error: ' . $e->getMessage());
        }

        return $adminSent;
    }

    /**
     * Retrieve inquiries with filtering, search, and pagination
     */
    public static function getInquiries(array $filters = []): array
    {
        self::ensureTables();
        $db = Database::getConnection();
        $websiteId = Context::getWebsiteId() ?: 'web_default_01';

        $type = strtoupper((string)($filters['type'] ?? 'ALL'));
        $excludeWelcome = !empty($filters['exclude_welcome']);
        if ($excludeWelcome && $type === 'WELCOME_OFFER') {
            $type = 'ALL';
        }
        $status = strtoupper((string)($filters['status'] ?? 'ALL'));
        $search = trim((string)($filters['search'] ?? ''));
        $page = max(1, (int)($filters['page'] ?? 1));
        $perPage = max(5, min(100, (int)($filters['per_page'] ?? 15)));
        $offset = ($page - 1) * $perPage;

        $where = ['website_id = :wid'];
        $params = [':wid' => $websiteId];

        if ($type !== 'ALL') {
            $where[] = 'type = :type';
            $params[':type'] = $type;
        } elseif ($excludeWelcome) {
            $where[] = "type IN ('CONTACT', 'PARTNERSHIP')";
        }

        if ($status !== 'ALL') {
            $where[] = 'status = :status';
            $params[':status'] = $status;
        }

        if ($search !== '') {
            $where[] = '(name LIKE :q OR email LIKE :q OR phone LIKE :q OR company LIKE :q OR category LIKE :q OR message LIKE :q)';
            $params[':q'] = "%{$search}%";
        }

        $whereSql = implode(' AND ', $where);

        // Count total matching
        $countStmt = $db->prepare("SELECT COUNT(*) FROM customer_inquiries WHERE {$whereSql}");
        $countStmt->execute($params);
        $total = (int)$countStmt->fetchColumn();

        // Fetch paginated results
        $selectStmt = $db->prepare("
            SELECT * FROM customer_inquiries 
            WHERE {$whereSql} 
            ORDER BY created_at DESC 
            LIMIT :limit OFFSET :offset
        ");

        foreach ($params as $k => $v) {
            $selectStmt->bindValue($k, $v);
        }
        $selectStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $selectStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $selectStmt->execute();
        $inquiries = $selectStmt->fetchAll(PDO::FETCH_ASSOC);

        // Analytics counters
        $statsWhere = $excludeWelcome ? "website_id = :wid AND type IN ('CONTACT', 'PARTNERSHIP')" : "website_id = :wid";
        $statsStmt = $db->prepare("
            SELECT 
                COUNT(*) as total,
                SUM(CASE WHEN status = 'NEW' THEN 1 ELSE 0 END) as new_count,
                SUM(CASE WHEN type = 'CONTACT' THEN 1 ELSE 0 END) as contact_count,
                SUM(CASE WHEN type = 'PARTNERSHIP' THEN 1 ELSE 0 END) as partnership_count,
                SUM(CASE WHEN type = 'WELCOME_OFFER' THEN 1 ELSE 0 END) as welcome_count
            FROM customer_inquiries 
            WHERE {$statsWhere}
        ");
        $statsStmt->execute([':wid' => $websiteId]);
        $stats = $statsStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        return [
            'inquiries'   => $inquiries,
            'total'       => $total,
            'page'        => $page,
            'per_page'    => $perPage,
            'total_pages' => max(1, (int)ceil($total / $perPage)),
            'stats'       => [
                'total'             => (int)($stats['total'] ?? 0),
                'new'               => (int)($stats['new_count'] ?? 0),
                'contact'           => (int)($stats['contact_count'] ?? 0),
                'partnership'       => (int)($stats['partnership_count'] ?? 0),
                'welcome'           => (int)($stats['welcome_count'] ?? 0),
            ]
        ];
    }

    /**
     * Get a single inquiry by ID
     */
    public static function getInquiryById(string $id): ?array
    {
        self::ensureTables();
        $db = Database::getConnection();
        $stmt = $db->prepare("SELECT * FROM customer_inquiries WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * Update inquiry status and admin notes
     */
    public static function updateStatus(string $id, string $status, ?string $adminNotes = null): bool
    {
        self::ensureTables();
        $db = Database::getConnection();
        $status = strtoupper(trim($status));
        $allowed = ['NEW', 'CONTACTED', 'RESOLVED', 'ARCHIVED'];
        if (!in_array($status, $allowed, true)) {
            $status = 'CONTACTED';
        }

        $sql = "UPDATE customer_inquiries SET status = :status, updated_at = CURRENT_TIMESTAMP";
        $params = [':id' => $id, ':status' => $status];

        if ($adminNotes !== null) {
            $sql .= ", admin_notes = :notes";
            $params[':notes'] = $adminNotes;
        }

        $sql .= " WHERE id = :id";
        $stmt = $db->prepare($sql);
        return $stmt->execute($params);
    }

    /**
     * Delete an inquiry
     */
    public static function deleteInquiry(string $id): bool
    {
        self::ensureTables();
        $db = Database::getConnection();
        $stmt = $db->prepare("DELETE FROM customer_inquiries WHERE id = :id");
        return $stmt->execute([':id' => $id]);
    }

    /**
     * Get count of new unread inquiries
     */
    public static function getUnreadCount(): int
    {
        self::ensureTables();
        $db = Database::getConnection();
        $websiteId = Context::getWebsiteId() ?: 'web_default_01';
        $stmt = $db->prepare("SELECT COUNT(*) FROM customer_inquiries WHERE website_id = :wid AND status = 'NEW' AND type != 'WELCOME_OFFER'");
        $stmt->execute([':wid' => $websiteId]);
        return (int)$stmt->fetchColumn();
    }
}

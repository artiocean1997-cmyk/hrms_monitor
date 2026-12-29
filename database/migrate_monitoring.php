<?php
/**
 * Migration: Employee Desktop Screenshot Monitoring System
 * Creates:
 *   - employee_monitoring_devices
 *   - employee_monitoring_sessions
 *   - employee_screenshots
 *   - employee_monitoring_consents
 */

require_once __DIR__ . '/../app/bootstrap.php';

use App\Core\Database;

$pdo = Database::connect();

$statements = [
    "CREATE TABLE IF NOT EXISTS employee_monitoring_devices (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        company_id INT UNSIGNED NOT NULL DEFAULT 1,
        employee_id INT UNSIGNED NOT NULL,
        device_uuid VARCHAR(100) NOT NULL,
        device_name VARCHAR(150) NOT NULL,
        platform ENUM('win32','darwin','linux','other') NOT NULL DEFAULT 'other',
        os_version VARCHAR(120) NULL,
        app_version VARCHAR(40) NULL,
        token_hash CHAR(64) NOT NULL,
        pairing_code VARCHAR(16) NULL,
        pairing_expires_at DATETIME NULL,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        revoked_at DATETIME NULL,
        last_seen_at DATETIME NULL,
        last_ip VARCHAR(45) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_device_uuid (employee_id, device_uuid),
        UNIQUE KEY uniq_token_hash (token_hash),
        INDEX idx_company_emp (company_id, employee_id),
        FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS employee_monitoring_sessions (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        company_id INT UNSIGNED NOT NULL DEFAULT 1,
        employee_id INT UNSIGNED NOT NULL,
        attendance_id INT UNSIGNED NOT NULL,
        device_id INT UNSIGNED NULL,
        status ENUM('active','paused','stopped','revoked') NOT NULL DEFAULT 'active',
        interval_minutes INT UNSIGNED NOT NULL DEFAULT 5,
        started_at DATETIME NOT NULL,
        first_capture_due_at DATETIME NOT NULL,
        ended_at DATETIME NULL,
        last_heartbeat_at DATETIME NULL,
        last_activity_percent TINYINT UNSIGNED NULL,
        screenshots_count INT UNSIGNED NOT NULL DEFAULT 0,
        stop_reason VARCHAR(120) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_emp_status (employee_id, status),
        INDEX idx_att_id (attendance_id),
        INDEX idx_company_date (company_id, started_at),
        FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
        FOREIGN KEY (attendance_id) REFERENCES attendance(id) ON DELETE CASCADE,
        FOREIGN KEY (device_id) REFERENCES employee_monitoring_devices(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS employee_screenshots (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        company_id INT UNSIGNED NOT NULL DEFAULT 1,
        employee_id INT UNSIGNED NOT NULL,
        attendance_id INT UNSIGNED NOT NULL,
        session_id INT UNSIGNED NOT NULL,
        device_id INT UNSIGNED NOT NULL,
        file_path VARCHAR(500) NOT NULL,
        file_size INT UNSIGNED NOT NULL DEFAULT 0,
        mime_type VARCHAR(60) NOT NULL DEFAULT 'image/webp',
        monitor_index TINYINT UNSIGNED NOT NULL DEFAULT 0,
        monitor_label VARCHAR(100) NULL,
        screen_width SMALLINT UNSIGNED NULL,
        screen_height SMALLINT UNSIGNED NULL,
        activity_percent TINYINT UNSIGNED NULL,
        captured_at DATETIME NOT NULL,
        uploaded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        sha256_hash CHAR(64) NULL,
        is_deleted TINYINT(1) NOT NULL DEFAULT 0,
        deleted_at DATETIME NULL,
        INDEX idx_emp_captured (employee_id, captured_at),
        INDEX idx_session_id (session_id),
        INDEX idx_att_id (attendance_id),
        INDEX idx_company_date (company_id, captured_at),
        FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
        FOREIGN KEY (attendance_id) REFERENCES attendance(id) ON DELETE CASCADE,
        FOREIGN KEY (session_id) REFERENCES employee_monitoring_sessions(id) ON DELETE CASCADE,
        FOREIGN KEY (device_id) REFERENCES employee_monitoring_devices(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS employee_monitoring_consents (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        company_id INT UNSIGNED NOT NULL DEFAULT 1,
        employee_id INT UNSIGNED NOT NULL,
        device_id INT UNSIGNED NULL,
        consent_version VARCHAR(20) NOT NULL DEFAULT '1.0',
        accepted TINYINT(1) NOT NULL DEFAULT 1,
        accepted_at DATETIME NOT NULL,
        revoked_at DATETIME NULL,
        ip_address VARCHAR(45) NULL,
        user_agent VARCHAR(255) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_emp_consent (employee_id, accepted),
        FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
        FOREIGN KEY (device_id) REFERENCES employee_monitoring_devices(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
];

foreach ($statements as $sql) {
    $pdo->exec($sql);
}

echo "Monitoring tables migrated successfully.\n";

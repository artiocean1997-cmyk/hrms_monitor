<?php

namespace App\Services;

use App\Core\Database;

class MonitoringService
{
    public const DEFAULT_INTERVAL_MINUTES = 5;

    public static function getCaptureIntervalMinutes(): int
    {
        $val = Database::value("SELECT setting_value FROM settings WHERE setting_key = 'screenshot_capture_timing'");
        $minutes = (int) $val;
        return $minutes > 0 ? $minutes : self::DEFAULT_INTERVAL_MINUTES;
    }

    public static function startSession(int $employeeId, int $attendanceId, int $companyId = 1): array
    {
        $interval = self::getCaptureIntervalMinutes();
        $now = date('Y-m-d H:i:s');
        $firstDue = date('Y-m-d H:i:s', time() + ($interval * 60));

        // Close any lingering active/paused sessions for this employee
        Database::run(
            "UPDATE employee_monitoring_sessions SET status = 'stopped', ended_at = ?, stop_reason = 'superseded' WHERE employee_id = ? AND status IN ('active', 'paused')",
            [$now, $employeeId]
        );

        $deviceId = Database::value(
            "SELECT id FROM employee_monitoring_devices WHERE employee_id = ? AND is_active = 1 AND revoked_at IS NULL ORDER BY COALESCE(last_seen_at, created_at) DESC LIMIT 1",
            [$employeeId]
        );

        Database::run(
            "INSERT INTO employee_monitoring_sessions (company_id, employee_id, attendance_id, device_id, status, interval_minutes, started_at, first_capture_due_at, created_at)
             VALUES (?, ?, ?, ?, 'active', ?, ?, ?, ?)",
            [$companyId, $employeeId, $attendanceId, $deviceId ?: null, $interval, $now, $firstDue, $now]
        );

        $sessionId = (int) Database::connect()->lastInsertId();
        activity_log('monitoring', 'session_started', $sessionId, null, ['employee_id' => $employeeId, 'attendance_id' => $attendanceId]);

        return [
            'id' => $sessionId,
            'interval_minutes' => $interval,
            'started_at' => $now,
            'first_capture_due_at' => $firstDue,
        ];
    }

    public static function stopSession(int $employeeId, string $reason = 'punch_out'): void
    {
        $now = date('Y-m-d H:i:s');
        Database::run(
            "UPDATE employee_monitoring_sessions SET status = 'stopped', ended_at = ?, stop_reason = ? WHERE employee_id = ? AND status IN ('active', 'paused')",
            [$now, $reason, $employeeId]
        );
        activity_log('monitoring', 'session_stopped', $employeeId, null, ['reason' => $reason]);
    }

    public static function pauseSession(int $employeeId, string $reason = 'on_break'): void
    {
        Database::run(
            "UPDATE employee_monitoring_sessions SET status = 'paused', stop_reason = ? WHERE employee_id = ? AND status = 'active'",
            [$reason, $employeeId]
        );
    }

    public static function resumeSession(int $employeeId): void
    {
        Database::run(
            "UPDATE employee_monitoring_sessions SET status = 'active', stop_reason = NULL WHERE employee_id = ? AND status = 'paused'",
            [$employeeId]
        );
    }

    public static function getActiveSession(int $employeeId): ?array
    {
        $today = date('Y-m-d');
        $att = Database::first(
            "SELECT id, punch_in, punch_out FROM attendance WHERE employee_id = ? AND attendance_date = ? LIMIT 1",
            [$employeeId, $today]
        );

        if (!$att || empty($att['punch_in']) || !empty($att['punch_out'])) {
            // Ensure any active session is stopped if attendance is already punched out
            self::stopSession($employeeId, 'attendance_closed');
            return null;
        }

        $session = Database::first(
            "SELECT * FROM employee_monitoring_sessions WHERE employee_id = ? AND attendance_id = ? AND status IN ('active', 'paused') ORDER BY id DESC LIMIT 1",
            [$employeeId, $att['id']]
        );

        if (!$session) {
            // Employee punched in before monitoring was enabled; auto-create session now
            $started = self::startSession($employeeId, (int) $att['id']);
            $session = Database::first(
                "SELECT * FROM employee_monitoring_sessions WHERE id = ? LIMIT 1",
                [$started['id']]
            );
            if (!$session) {
                return null;
            }
        }

        $session['punch_in'] = $att['punch_in'];
        $session['punch_out'] = $att['punch_out'];
        return $session;
    }

    public static function hasConsent(int $employeeId): bool
    {
        $row = Database::first(
            "SELECT accepted, revoked_at FROM employee_monitoring_consents WHERE employee_id = ? ORDER BY id DESC LIMIT 1",
            [$employeeId]
        );
        return $row && (int) $row['accepted'] === 1 && empty($row['revoked_at']);
    }

    /** Record consent when the employee connects the desktop monitor with their login. */
    public static function ensureConsent(int $employeeId, ?int $deviceId = null, int $companyId = 1): bool
    {
        if (self::hasConsent($employeeId)) {
            return true;
        }

        $row = Database::first(
            "SELECT accepted, revoked_at FROM employee_monitoring_consents WHERE employee_id = ? ORDER BY id DESC LIMIT 1",
            [$employeeId]
        );
        // Do not override an explicit decline.
        if ($row && (int) $row['accepted'] === 0 && empty($row['revoked_at'])) {
            return false;
        }

        Database::run(
            "INSERT INTO employee_monitoring_consents (company_id, employee_id, device_id, consent_version, accepted, accepted_at, ip_address, user_agent)
             VALUES (?, ?, ?, '1.0', 1, NOW(), ?, 'Electron-Pair')",
            [$companyId, $employeeId, $deviceId, client_ip()]
        );
        return true;
    }

    public static function purgeExpiredScreenshots(int $retentionDays = 90): int
    {
        $cutoff = date('Y-m-d H:i:s', time() - ($retentionDays * 86400));
        $rows = Database::all(
            "SELECT id, file_path FROM employee_screenshots WHERE is_deleted = 0 AND captured_at < ? LIMIT 500",
            [$cutoff]
        );
        $count = 0;
        $baseDir = dirname(__DIR__, 2) . '/storage/app/private/employee-screenshots/';
        foreach ($rows as $r) {
            $fullPath = $baseDir . ltrim($r['file_path'], '/');
            if (is_file($fullPath)) {
                @unlink($fullPath);
            }
            Database::run(
                "UPDATE employee_screenshots SET is_deleted = 1, deleted_at = NOW() WHERE id = ?",
                [$r['id']]
            );
            $count++;
        }
        return $count;
    }
}

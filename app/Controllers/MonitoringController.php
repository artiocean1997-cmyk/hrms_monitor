<?php

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Database;

class MonitoringController extends Controller
{
    private function authorizeAdmin(): void
    {
        if (Auth::isEmployeePortal() || (!can('attendance.view') && !can('settings.manage') && !can('*'))) {
            $this->flash('error', 'Permission denied.');
            $this->redirect('dashboard');
        }
    }

    public function screenshots(): void
    {
        $this->authorizeAdmin();

        $rawDate = (string) $this->input('date', '');
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawDate) ? $rawDate : date('Y-m-d');
        $empId = (int) $this->input('employee_id', 0);
        $sessionId = (int) $this->input('session_id', 0);

        $employees = Database::all(
            "SELECT id, employee_code, first_name, last_name FROM employees WHERE status = 'active' ORDER BY first_name, last_name"
        );

        $sessionParams = [$date];
        $sessionSql = "SELECT s.*, e.employee_code, e.first_name, e.last_name,
                              a.attendance_date, a.punch_in, a.punch_out,
                              d.device_name, d.platform, d.os_version
                       FROM employee_monitoring_sessions s
                       JOIN employees e ON e.id = s.employee_id
                       JOIN attendance a ON a.id = s.attendance_id
                       LEFT JOIN employee_monitoring_devices d ON d.id = s.device_id
                       WHERE a.attendance_date = ?";
        if ($empId > 0) {
            $sessionSql .= " AND s.employee_id = ?";
            $sessionParams[] = $empId;
        }
        $sessionSql .= " ORDER BY s.started_at DESC";
        $sessions = Database::all($sessionSql, $sessionParams);

        $shotParams = [$date];
        $shotWhere = "WHERE sc.is_deleted = 0 AND DATE(sc.captured_at) = ?";
        if ($empId > 0) {
            $shotWhere .= " AND sc.employee_id = ?";
            $shotParams[] = $empId;
        }
        if ($sessionId > 0) {
            $shotWhere .= " AND sc.session_id = ?";
            $shotParams[] = $sessionId;
        }

        $perPage = 24;
        $currentPage = max(1, (int) $this->input('p', 1));
        $totalRow = Database::first("SELECT COUNT(*) AS cnt FROM employee_screenshots sc {$shotWhere}", $shotParams);
        $totalShots = (int) ($totalRow['cnt'] ?? 0);
        $totalPages = max(1, (int) ceil($totalShots / $perPage));
        $currentPage = min($currentPage, $totalPages);
        $offset = ($currentPage - 1) * $perPage;

        $shotSql = "SELECT sc.*, e.employee_code, e.first_name, e.last_name,
                           d.device_name, d.platform, s.status AS session_status
                    FROM employee_screenshots sc
                    JOIN employees e ON e.id = sc.employee_id
                    JOIN employee_monitoring_sessions s ON s.id = sc.session_id
                    LEFT JOIN employee_monitoring_devices d ON d.id = sc.device_id
                    {$shotWhere}
                    ORDER BY sc.captured_at DESC
                    LIMIT {$perPage} OFFSET {$offset}";
        $screenshots = Database::all($shotSql, $shotParams);

        $this->view('hr/monitoring/screenshots', [
            'title' => 'Screenshot Monitoring',
            'page' => 'monitoring-screenshots',
            'date' => $date,
            'empId' => $empId,
            'sessionId' => $sessionId,
            'employees' => $employees,
            'sessions' => $sessions,
            'screenshots' => $screenshots,
            'currentPage' => $currentPage,
            'totalPages' => $totalPages,
            'totalShots' => $totalShots,
        ]);
    }

    public function activityLevels(): void
    {
        $this->authorizeAdmin();
        $rawDate = (string) $this->input('date', '');
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawDate) ? $rawDate : date('Y-m-d');
        $empId = (int) $this->input('employee_id', 0);
        $userId = (int) $this->input('user_id', 0);

        $employees = Database::all(
            "SELECT id, employee_code, first_name, last_name FROM employees WHERE status = 'active' ORDER BY first_name, last_name"
        );

        $activityUsers = Database::all(
            "SELECT u.id AS user_id, u.name, u.email, u.username,
                    e.id AS employee_id, e.employee_code, e.first_name, e.last_name
             FROM users u
             LEFT JOIN employees e ON e.user_id = u.id
             WHERE u.status = 1
             ORDER BY (e.id IS NULL) DESC, COALESCE(e.first_name, u.name), e.last_name"
        );

        $appParams = [$date];
        $appWhere = "WHERE DATE(aa.started_at) = ?";
        if ($empId > 0) {
            $appWhere .= " AND aa.employee_id = ?";
            $appParams[] = $empId;
        } elseif ($userId > 0) {
            $appWhere .= " AND e.user_id = ?";
            $appParams[] = $userId;
        }

        $perPage = 25;
        $currentPage = max(1, (int) $this->input('p', 1));
        $totalAppRow = Database::first(
            "SELECT COUNT(*) AS cnt FROM employee_app_activities aa JOIN employees e ON e.id = aa.employee_id {$appWhere}",
            $appParams
        );
        $totalApps = (int) ($totalAppRow['cnt'] ?? 0);
        $totalPages = max(1, (int) ceil($totalApps / $perPage));
        $currentPage = min($currentPage, $totalPages);
        $offset = ($currentPage - 1) * $perPage;

        $appSql = "SELECT aa.*, e.employee_code, e.first_name, e.last_name
                   FROM employee_app_activities aa
                   JOIN employees e ON e.id = aa.employee_id
                   {$appWhere}
                   ORDER BY aa.started_at DESC
                   LIMIT {$perPage} OFFSET {$offset}";
        $appActivities = Database::all($appSql, $appParams);

        $this->view('hr/monitoring/activity-levels', [
            'title' => 'Activity Levels',
            'page' => 'monitoring-activity',
            'date' => $date,
            'empId' => $empId,
            'userId' => $userId,
            'employees' => $employees,
            'activityUsers' => $activityUsers,
            'rows' => $rows,
            'activityLogs' => $activityLogs,
            'appActivities' => $appActivities,
            'currentPage' => $currentPage,
            'totalPages' => $totalPages,
            'totalApps' => $totalApps,
        ]);
    }

    public function viewScreenshot(string $id): void
    {
        $this->authorizeAdmin();
        $shot = Database::first(
            "SELECT * FROM employee_screenshots WHERE id = ? AND is_deleted = 0 LIMIT 1",
            [(int) $id]
        );
        if (!$shot) {
            http_response_code(404);
            exit('Screenshot not found.');
        }

        $baseDir = dirname(__DIR__, 2) . '/storage/app/private/employee-screenshots/';
        $fullPath = realpath($baseDir . ltrim($shot['file_path'], '/'));
        $realBase = realpath($baseDir);

        if (!$fullPath || !$realBase || !str_starts_with($fullPath, $realBase) || !is_file($fullPath)) {
            http_response_code(404);
            exit('File not found.');
        }

        header('Content-Type: ' . ($shot['mime_type'] ?: 'image/png'));
        header('Content-Length: ' . filesize($fullPath));
        header('Cache-Control: private, max-age=3600');
        readfile($fullPath);
        exit;
    }

    public function revokeDevice(string $id): void
    {
        $this->authorizeAdmin();
        $this->requireCsrf('monitoring/screenshots');
        $deviceId = (int) $id;
        Database::run(
            "UPDATE employee_monitoring_devices SET is_active = 0, revoked_at = NOW() WHERE id = ?",
            [$deviceId]
        );
        Database::run(
            "UPDATE employee_monitoring_sessions SET status = 'revoked', ended_at = NOW(), stop_reason = 'device_revoked' WHERE device_id = ? AND status IN ('active', 'paused')",
            [$deviceId]
        );
        $this->flash('success', 'Device revoked and active monitoring stopped.');
        $this->redirect('monitoring/screenshots');
    }
}

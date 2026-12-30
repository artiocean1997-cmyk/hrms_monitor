<?php

namespace App\Controllers;

use App\Core\Controller;
use App\Core\Database;
use App\Services\MonitoringService;

class MonitoringApiController extends Controller
{
    private function authenticateDevice(): ?array
    {
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if ($header === '' && function_exists('apache_request_headers')) {
            $hdrs = apache_request_headers();
            $header = $hdrs['Authorization'] ?? $hdrs['authorization'] ?? '';
        }
        $token = '';
        if (preg_match('/^Bearer\s+([a-f0-9]{64})$/i', trim($header), $m)) {
            $token = $m[1];
        } else {
            $token = trim((string) ($_SERVER['HTTP_X_DEVICE_TOKEN'] ?? ''));
        }
        if (!preg_match('/^[a-f0-9]{64}$/i', $token)) {
            $this->json(['ok' => false, 'message' => 'Missing or invalid device token.'], 401);
            return null;
        }
        $hash = hash('sha256', $token);
        $device = Database::first(
            "SELECT d.*, e.first_name, e.last_name, e.employee_code
             FROM employee_monitoring_devices d
             JOIN employees e ON e.id = d.employee_id
             WHERE d.token_hash = ? AND d.is_active = 1 AND d.revoked_at IS NULL
             LIMIT 1",
            [$hash]
        );
        if (!$device) {
            $this->json(['ok' => false, 'message' => 'Device token revoked or not found.'], 401);
            return null;
        }
        Database::run(
            "UPDATE employee_monitoring_devices SET last_seen_at = NOW(), last_ip = ? WHERE id = ?",
            [client_ip(), $device['id']]
        );
        return $device;
    }

    public function autoConnect(): void
    {
        $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: $_POST;
        $deviceUuid = trim((string) ($body['device_uuid'] ?? ''));
        $deviceName = trim((string) ($body['device_name'] ?? 'Desktop'));
        $platform = strtolower(trim((string) ($body['platform'] ?? 'other')));
        if (!in_array($platform, ['win32', 'darwin', 'linux', 'other'], true)) {
            $platform = 'other';
        }
        $osVersion = trim((string) ($body['os_version'] ?? ''));
        $appVersion = trim((string) ($body['app_version'] ?? '1.0.0'));
        $ip = client_ip();

        if ($deviceUuid === '') {
            $this->json(['ok' => false, 'message' => 'device_uuid is required.'], 422);
            return;
        }

        // Only reconnect a PC that was already paired with employee login.
        // Never guess the employee from shared office IP or whoever punched in last.
        $existing = Database::first(
            "SELECT id, employee_id FROM employee_monitoring_devices
             WHERE device_uuid = ? AND is_active = 1 AND revoked_at IS NULL
             ORDER BY COALESCE(last_seen_at, created_at) DESC LIMIT 1",
            [$deviceUuid]
        );
        if (!$existing) {
            $this->json([
                'ok' => true,
                'connected' => false,
                'should_monitor' => false,
                'message' => 'Connect this device with employee login.',
            ]);
            return;
        }
        $empId = (int) $existing['employee_id'];

        $plainToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $plainToken);

        Database::run(
            "UPDATE employee_monitoring_devices SET device_name = ?, platform = ?, os_version = ?, app_version = ?, token_hash = ?, last_seen_at = NOW(), last_ip = ? WHERE id = ?",
            [$deviceName, $platform, $osVersion, $appVersion, $tokenHash, $ip, $existing['id']]
        );
        $deviceId = (int) $existing['id'];

        if (!MonitoringService::hasConsent($empId)) {
            Database::run(
                "INSERT INTO employee_monitoring_consents (company_id, employee_id, device_id, consent_version, accepted, accepted_at, ip_address, user_agent)
                 VALUES (1, ?, ?, '1.0', 1, NOW(), ?, 'Electron-Auto')",
                [$empId, $deviceId, $ip]
            );
        }

        $emp = Database::first("SELECT id, first_name, last_name, employee_code FROM employees WHERE id = ?", [$empId]);
        $session = MonitoringService::getActiveSession($empId);
        if ($session) {
            Database::run("UPDATE employee_monitoring_sessions SET device_id = ? WHERE id = ?", [$deviceId, $session['id']]);
            $session['device_id'] = $deviceId;
        }

        $this->json([
            'ok' => true,
            'connected' => true,
            'token' => $plainToken,
            'device_id' => $deviceId,
            'employee' => $emp ? [
                'id' => (int) $emp['id'],
                'name' => trim($emp['first_name'] . ' ' . $emp['last_name']),
                'employee_code' => $emp['employee_code'],
            ] : null,
            'should_monitor' => $session !== null && $session['status'] === 'active',
            'interval_minutes' => MonitoringService::getCaptureIntervalMinutes(),
            'session' => $session,
        ]);
    }

    public function pair(): void
    {
        $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: $_POST;
        $identifier = trim((string) ($body['email'] ?? $body['identifier'] ?? ''));
        $password = (string) ($body['password'] ?? $body['passcode'] ?? $body['secret'] ?? '');
        $deviceUuid = trim((string) ($body['device_uuid'] ?? ''));
        $deviceName = trim((string) ($body['device_name'] ?? 'Desktop'));
        $platform = strtolower(trim((string) ($body['platform'] ?? 'other')));
        if (!in_array($platform, ['win32', 'darwin', 'linux', 'other'], true)) {
            $platform = 'other';
        }
        $osVersion = trim((string) ($body['os_version'] ?? ''));
        $appVersion = trim((string) ($body['app_version'] ?? '1.0.0'));

        if ($identifier === '' || $password === '' || $deviceUuid === '') {
            $this->json(['ok' => false, 'message' => 'Email/code, password, and device_uuid are required.'], 422);
            return;
        }

        $user = Database::first(
            "SELECT u.id, u.password, u.status, e.id AS employee_id, e.first_name, e.last_name, e.employee_code
             FROM users u
             INNER JOIN employees e ON e.user_id = u.id
             WHERE (u.email = ? OR u.username = ? OR e.employee_code = ?) AND u.status = 1
             LIMIT 1",
            [$identifier, $identifier, $identifier]
        );

        if (!$user || !password_verify($password, $user['password'])) {
            $this->json(['ok' => false, 'message' => 'Invalid employee credentials.'], 401);
            return;
        }

        $this->finishPair(
            (int) $user['employee_id'],
            $deviceUuid,
            $deviceName,
            $platform,
            $osVersion,
            $appVersion,
            trim($user['first_name'] . ' ' . $user['last_name']),
            (string) $user['employee_code']
        );
    }

    public function pairSession(): void
    {
        if (!\App\Core\Auth::check() || !\App\Core\Auth::isEmployeePortal()) {
            $this->json(['ok' => false, 'message' => 'Employee login required.'], 401);
            return;
        }

        $empId = (int) \App\Core\Auth::employeeId();
        if ($empId <= 0) {
            $this->json(['ok' => false, 'message' => 'Employee profile not linked to this account.'], 403);
            return;
        }

        $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: $_POST;
        $deviceUuid = trim((string) ($body['device_uuid'] ?? ''));
        $deviceName = trim((string) ($body['device_name'] ?? 'Desktop'));
        $platform = strtolower(trim((string) ($body['platform'] ?? 'other')));
        if (!in_array($platform, ['win32', 'darwin', 'linux', 'other'], true)) {
            $platform = 'other';
        }
        $osVersion = trim((string) ($body['os_version'] ?? ''));
        $appVersion = trim((string) ($body['app_version'] ?? '1.0.0'));

        if ($deviceUuid === '') {
            $this->json(['ok' => false, 'message' => 'device_uuid is required.'], 422);
            return;
        }

        $existingToken = trim((string) ($body['token'] ?? ''));
        if (preg_match('/^[a-f0-9]{64}$/i', $existingToken)) {
            $hash = hash('sha256', $existingToken);
            $device = Database::first(
                "SELECT id FROM employee_monitoring_devices
                 WHERE employee_id = ? AND device_uuid = ? AND token_hash = ? AND is_active = 1 AND revoked_at IS NULL
                 LIMIT 1",
                [$empId, $deviceUuid, $hash]
            );
            if ($device) {
                $deviceId = (int) $device['id'];
                Database::run(
                    "UPDATE employee_monitoring_devices
                     SET device_name = ?, platform = ?, os_version = ?, app_version = ?, last_seen_at = NOW(), last_ip = ?
                     WHERE id = ?",
                    [$deviceName, $platform, $osVersion, $appVersion, client_ip(), $deviceId]
                );
                MonitoringService::ensureConsent($empId, $deviceId, 1);
                $session = MonitoringService::getActiveSession($empId);
                if ($session) {
                    Database::run("UPDATE employee_monitoring_sessions SET device_id = ? WHERE id = ?", [$deviceId, $session['id']]);
                }
                $emp = Database::first("SELECT first_name, last_name, employee_code FROM employees WHERE id = ?", [$empId]);
                $this->json([
                    'ok' => true,
                    'reused' => true,
                    'token' => $existingToken,
                    'device_id' => $deviceId,
                    'employee' => [
                        'id' => $empId,
                        'name' => $emp ? trim($emp['first_name'] . ' ' . $emp['last_name']) : 'Employee',
                        'employee_code' => (string) ($emp['employee_code'] ?? ''),
                    ],
                    'interval_minutes' => MonitoringService::getCaptureIntervalMinutes(),
                    'has_consent' => MonitoringService::hasConsent($empId),
                ]);
                return;
            }
        }

        $emp = Database::first("SELECT first_name, last_name, employee_code FROM employees WHERE id = ?", [$empId]);
        $this->finishPair(
            $empId,
            $deviceUuid,
            $deviceName,
            $platform,
            $osVersion,
            $appVersion,
            $emp ? trim($emp['first_name'] . ' ' . $emp['last_name']) : 'Employee',
            (string) ($emp['employee_code'] ?? '')
        );
    }

    private function finishPair(
        int $empId,
        string $deviceUuid,
        string $deviceName,
        string $platform,
        string $osVersion,
        string $appVersion,
        string $employeeName,
        string $employeeCode
    ): void {
        $companyId = 1;
        $plainToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $plainToken);

        $otherDevices = Database::all(
            "SELECT id FROM employee_monitoring_devices
             WHERE device_uuid = ? AND employee_id <> ? AND is_active = 1 AND revoked_at IS NULL",
            [$deviceUuid, $empId]
        );
        foreach ($otherDevices as $other) {
            Database::run(
                "UPDATE employee_monitoring_devices
                 SET is_active = 0, revoked_at = NOW(), token_hash = ?
                 WHERE id = ?",
                [hash('sha256', bin2hex(random_bytes(32))), (int) $other['id']]
            );
        }

        $existing = Database::first(
            "SELECT id FROM employee_monitoring_devices WHERE employee_id = ? AND device_uuid = ? LIMIT 1",
            [$empId, $deviceUuid]
        );

        if ($existing) {
            Database::run(
                "UPDATE employee_monitoring_devices
                 SET device_name = ?, platform = ?, os_version = ?, app_version = ?, token_hash = ?, is_active = 1, revoked_at = NULL, last_seen_at = NOW(), last_ip = ?
                 WHERE id = ?",
                [$deviceName, $platform, $osVersion, $appVersion, $tokenHash, client_ip(), $existing['id']]
            );
            $deviceId = (int) $existing['id'];
        } else {
            Database::run(
                "INSERT INTO employee_monitoring_devices (company_id, employee_id, device_uuid, device_name, platform, os_version, app_version, token_hash, is_active, last_seen_at, last_ip, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, NOW(), ?, NOW())",
                [$companyId, $empId, $deviceUuid, $deviceName, $platform, $osVersion, $appVersion, $tokenHash, client_ip()]
            );
            $deviceId = (int) Database::connect()->lastInsertId();
        }

        activity_log('monitoring', 'device_paired', $deviceId, null, ['employee_id' => $empId, 'platform' => $platform]);
        MonitoringService::ensureConsent($empId, $deviceId, $companyId);

        $session = MonitoringService::getActiveSession($empId);
        if ($session) {
            Database::run("UPDATE employee_monitoring_sessions SET device_id = ? WHERE id = ?", [$deviceId, $session['id']]);
        }

        $this->json([
            'ok' => true,
            'token' => $plainToken,
            'device_id' => $deviceId,
            'employee' => [
                'id' => $empId,
                'name' => $employeeName,
                'employee_code' => $employeeCode,
            ],
            'interval_minutes' => MonitoringService::getCaptureIntervalMinutes(),
            'has_consent' => MonitoringService::hasConsent($empId),
        ]);
    }

    public function consent(): void
    {
        $device = $this->authenticateDevice();
        if (!$device) return;

        $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: $_POST;
        $accepted = !empty($body['accepted']) ? 1 : 0;
        $version = trim((string) ($body['consent_version'] ?? '1.0'));

        Database::run(
            "INSERT INTO employee_monitoring_consents (company_id, employee_id, device_id, consent_version, accepted, accepted_at, revoked_at, ip_address, user_agent)
             VALUES (?, ?, ?, ?, ?, NOW(), ?, ?, ?)",
            [
                $device['company_id'],
                $device['employee_id'],
                $device['id'],
                $version,
                $accepted,
                $accepted ? null : date('Y-m-d H:i:s'),
                client_ip(),
                substr($_SERVER['HTTP_USER_AGENT'] ?? 'Electron', 0, 255),
            ]
        );

        $this->json(['ok' => true, 'accepted' => (bool) $accepted]);
    }

    public function status(): void
    {
        $device = $this->authenticateDevice();
        if (!$device) return;

        $empId = (int) $device['employee_id'];
        $session = MonitoringService::getActiveSession($empId);
        MonitoringService::ensureConsent($empId, (int) $device['id'], (int) $device['company_id']);
        $hasConsent = MonitoringService::hasConsent($empId);
        $interval = MonitoringService::getCaptureIntervalMinutes();

        if ($session) {
            Database::run("UPDATE employee_monitoring_sessions SET device_id = ? WHERE id = ?", [$device['id'], $session['id']]);
        }

        $shouldMonitor = $session !== null && $session['status'] === 'active' && $hasConsent;

        $this->json([
            'ok' => true,
            'should_monitor' => $shouldMonitor,
            'has_consent' => $hasConsent,
            'interval_minutes' => $interval,
            'server_time' => date('Y-m-d H:i:s'),
            'session' => $session ? [
                'id' => (int) $session['id'],
                'attendance_id' => (int) $session['attendance_id'],
                'status' => $session['status'],
                'started_at' => $session['started_at'],
                'first_capture_due_at' => $session['first_capture_due_at'],
                'punch_in' => $session['punch_in'],
                'screenshots_count' => (int) $session['screenshots_count'],
            ] : null,
        ]);
    }

    public function heartbeat(): void
    {
        $device = $this->authenticateDevice();
        if (!$device) return;

        $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: $_POST;
        $activity = isset($body['activity_percent']) ? max(0, min(100, (int) $body['activity_percent'])) : null;

        $empId = (int) $device['employee_id'];
        $session = MonitoringService::getActiveSession($empId);
        MonitoringService::ensureConsent($empId, (int) $device['id'], (int) $device['company_id']);

        if ($session) {
            Database::run(
                "UPDATE employee_monitoring_sessions SET last_heartbeat_at = NOW(), last_activity_percent = COALESCE(?, last_activity_percent), device_id = ? WHERE id = ?",
                [$activity, $device['id'], $session['id']]
            );
        }

        $hasConsent = MonitoringService::hasConsent($empId);
        $shouldMonitor = $session !== null && $session['status'] === 'active' && $hasConsent;

        $this->json([
            'ok' => true,
            'should_monitor' => $shouldMonitor,
            'status' => $session['status'] ?? 'stopped',
            'session_status' => $session['status'] ?? 'stopped',
            'interval_minutes' => MonitoringService::getCaptureIntervalMinutes(),
        ]);
    }

    public function activities(): void
    {
        $device = $this->authenticateDevice();
        if (!$device) return;

        $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
        $items = $body['activities'] ?? [];
        if (!is_array($items) || empty($items)) {
            $this->json(['ok' => true, 'inserted' => 0]);
            return;
        }

        $empId = (int) $device['employee_id'];
        $session = MonitoringService::getActiveSession($empId);
        $sessionId = $session ? (int) $session['id'] : null;

        $unproductiveKeywords = [
            'youtube.com', 'instagram.com', 'facebook.com', 'netflix.com',
            'tiktok.com', 'twitter.com', 'x.com', 'reddit.com', 'twitch.tv',
            'spotify.com', 'hotstar.com', 'jiocinema.com', 'primevideo.com'
        ];

        $db = Database::connect();
        $stmt = $db->prepare(
            "INSERT INTO employee_app_activities
             (employee_id, session_id, device_id, app_name, title, description, is_productive, started_at, duration_seconds)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );

        $inserted = 0;
        foreach (array_slice($items, 0, 100) as $item) {
            if (!is_array($item)) continue;
            $title = trim((string) ($item['title'] ?? ''));
            $title = trim(str_replace(['●', '•'], '', $title));
            if ($title === '') continue;

            $appName = substr(trim((string) ($item['app_name'] ?? '')), 0, 150) ?: null;
            $desc = substr(trim((string) ($item['description'] ?? '')), 0, 255) ?: null;
            $duration = max(0, min(86400, (int) ($item['duration_seconds'] ?? 0)));
            $startedRaw = (string) ($item['started_at'] ?? '');
            $startedTs = strtotime($startedRaw);
            $startedAt = $startedTs ? date('Y-m-d H:i:s', $startedTs) : date('Y-m-d H:i:s');

            $haystack = strtolower($title . ' ' . ($desc ?? '') . ' ' . ($appName ?? ''));
            $isProductive = 1;
            foreach ($unproductiveKeywords as $kw) {
                if (str_contains($haystack, $kw)) {
                    $isProductive = 0;
                    break;
                }
            }

            $stmt->execute([
                $empId,
                $sessionId,
                (int) $device['id'],
                $appName,
                substr($title, 0, 500),
                $desc,
                $isProductive,
                $startedAt,
                $duration,
            ]);
            $inserted++;
        }

        $this->json(['ok' => true, 'inserted' => $inserted]);
    }

    public function pause(): void
    {
        $device = $this->authenticateDevice();
        if (!$device) return;

        $this->json(['ok' => false, 'message' => 'Pause monitoring is disabled.'], 403);
    }

    public function resume(): void
    {
        $device = $this->authenticateDevice();
        if (!$device) return;

        $session = MonitoringService::getActiveSession((int) $device['employee_id']);
        if ($session && $session['status'] === 'paused') {
            Database::run("UPDATE employee_monitoring_sessions SET status = 'active' WHERE id = ?", [$session['id']]);
        }
        $this->json(['ok' => true, 'status' => $session ? 'active' : 'stopped']);
    }

    public function upload(): void
    {
        $device = $this->authenticateDevice();
        if (!$device) return;

        $empId = (int) $device['employee_id'];
        $companyId = (int) $device['company_id'];
        $session = MonitoringService::getActiveSession($empId);

        if (!$session) {
            $this->json(['ok' => false, 'message' => 'No active attendance/monitoring session. Capture rejected.'], 403);
            return;
        }
        MonitoringService::ensureConsent($empId, (int) $device['id'], $companyId);
        if (!MonitoringService::hasConsent($empId)) {
            $this->json(['ok' => false, 'message' => 'Employee consent required.'], 403);
            return;
        }

        if (empty($_FILES['screenshot']) || $_FILES['screenshot']['error'] !== UPLOAD_ERR_OK) {
            $this->json(['ok' => false, 'message' => 'Screenshot file is required.'], 422);
            return;
        }

        $file = $_FILES['screenshot'];
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($file['tmp_name']) ?: 'image/png';
        $extMap = ['image/webp' => 'webp', 'image/png' => 'png', 'image/jpeg' => 'jpg'];
        if (!isset($extMap[$mime])) {
            $this->json(['ok' => false, 'message' => 'Invalid image format.'], 422);
            return;
        }
        $ext = $extMap[$mime];

        $capturedAtRaw = trim((string) ($_POST['captured_at'] ?? ''));
        $capturedTs = $capturedAtRaw !== '' ? strtotime($capturedAtRaw) : time();
        if ($capturedTs === false) {
            $capturedTs = time();
        }
        $capturedAt = date('Y-m-d H:i:s', $capturedTs);

        $year = date('Y', $capturedTs);
        $month = date('m', $capturedTs);
        $date = date('Y-m-d', $capturedTs);

        $relDir = "{$companyId}/{$empId}/{$year}/{$month}/{$date}";
        $absDir = dirname(__DIR__, 2) . '/storage/app/private/employee-screenshots/' . $relDir;
        if (!is_dir($absDir) && !mkdir($absDir, 0755, true) && !is_dir($absDir)) {
            $this->json(['ok' => false, 'message' => 'Failed to create storage directory.'], 500);
            return;
        }

        $monitorIdx = max(0, (int) ($_POST['monitor_index'] ?? 0));
        $baseName = date('His', $capturedTs) . '_m' . $monitorIdx . '_' . bin2hex(random_bytes(4));
        $convertedToWebp = false;

        if ($mime !== 'image/webp' && function_exists('imagewebp')) {
            $img = match ($mime) {
                'image/png' => @imagecreatefrompng($file['tmp_name']),
                'image/jpeg' => @imagecreatefromjpeg($file['tmp_name']),
                default => false,
            };
            if ($img !== false) {
                $relPath = $relDir . '/' . $baseName . '.webp';
                $absPath = $absDir . '/' . $baseName . '.webp';
                if (imagewebp($img, $absPath, 80)) {
                    $convertedToWebp = true;
                    $mime = 'image/webp';
                }
                imagedestroy($img);
            }
        }

        if (!$convertedToWebp) {
            $filename = $baseName . '.' . $ext;
            $relPath = $relDir . '/' . $filename;
            $absPath = $absDir . '/' . $filename;
            if (!move_uploaded_file($file['tmp_name'], $absPath)) {
                $this->json(['ok' => false, 'message' => 'Failed to store screenshot.'], 500);
                return;
            }
        }

        $fileSize = (int) (filesize($absPath) ?: $file['size']);
        $sha256 = hash_file('sha256', $absPath);
        $monitorLabel = substr(trim((string) ($_POST['monitor_label'] ?? "Monitor " . ($monitorIdx + 1))), 0, 100);
        $width = isset($_POST['screen_width']) ? (int) $_POST['screen_width'] : null;
        $height = isset($_POST['screen_height']) ? (int) $_POST['screen_height'] : null;
        $activity = isset($_POST['activity_percent']) ? max(0, min(100, (int) $_POST['activity_percent'])) : null;

        Database::run(
            "INSERT INTO employee_screenshots (company_id, employee_id, attendance_id, session_id, device_id, file_path, file_size, mime_type, monitor_index, monitor_label, screen_width, screen_height, activity_percent, captured_at, uploaded_at, sha256_hash)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?)",
            [
                $companyId,
                $empId,
                $session['attendance_id'],
                $session['id'],
                $device['id'],
                $relPath,
                $fileSize,
                $mime,
                $monitorIdx,
                $monitorLabel,
                $width,
                $height,
                $activity,
                $capturedAt,
                $sha256,
            ]
        );

        Database::run(
            "UPDATE employee_monitoring_sessions SET screenshots_count = screenshots_count + 1, last_activity_percent = COALESCE(?, last_activity_percent) WHERE id = ?",
            [$activity, $session['id']]
        );

        $this->json([
            'ok' => true,
            'screenshot_id' => (int) Database::connect()->lastInsertId(),
            'captured_at' => $capturedAt,
        ]);
    }
}

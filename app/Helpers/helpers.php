<?php

use App\Core\Auth;
use App\Core\CSRF;
use App\Core\Database;
use App\Core\View;

function asset(string $path): string
{
    return View::asset($path);
}

function brand_default_logo_path(): string
{
    $app = require BASE_PATH . '/app/Config/app.php';
    return ltrim((string) $app['brand']['logo'], '/');
}

function brand_file_path(string $settingKey, string $fallback): string
{
    $custom = ltrim(trim((string) setting($settingKey, '')), '/');
    if ($custom !== '' && is_file(BASE_PATH . '/public/' . $custom)) {
        return $custom;
    }
    return $fallback;
}

function brand_logo_path(): string
{
    return brand_file_path('company_logo', brand_default_logo_path());
}

function brand_default_favicon_path(): string
{
    $favicon = 'assets/uploads/logo/company-default-favicon.png';
    if (is_file(BASE_PATH . '/public/' . $favicon)) {
        return $favicon;
    }
    return brand_default_logo_path();
}

function brand_favicon_path(): string
{
    return brand_file_path('company_favicon', brand_default_favicon_path());
}

function brand_asset_url(string $relative): string
{
    $url = asset($relative);
    $file = BASE_PATH . '/public/' . ltrim($relative, '/');
    $ver = is_file($file) ? (string) filemtime($file) : (string) time();
    return $url . '?v=' . $ver;
}

function brand_logo(): string
{
    return brand_asset_url(brand_logo_path());
}

function brand_favicon(): string
{
    return brand_asset_url(brand_favicon_path());
}

function brand_theme_defaults(): array
{
    return [
        'primary' => '#F5A01B',
        'deep'    => '#d4890f',
        'soft'    => '#fff4e5',
        'hover'   => '#fff8ec',
        'rgb'     => '245, 160, 27',
    ];
}

function brand_theme(bool $refresh = false): array
{
    static $theme = null;
    if ($theme !== null && !$refresh) {
        return $theme;
    }

    $logo = brand_logo_path();
    if ($logo === brand_default_logo_path()) {
        return $theme = brand_theme_defaults();
    }

    $file = BASE_PATH . '/public/' . $logo;
    $source = $logo . '|' . (is_file($file) ? (string) filemtime($file) : '0');
    if (
        !$refresh
        && setting('company_theme_source') === $source
        && preg_match('/^#[0-9a-fA-F]{6}$/', (string) setting('company_theme_primary', ''))
    ) {
        return $theme = [
            'primary' => (string) setting('company_theme_primary'),
            'deep'    => (string) setting('company_theme_deep', brand_theme_defaults()['deep']),
            'soft'    => (string) setting('company_theme_soft', brand_theme_defaults()['soft']),
            'hover'   => (string) setting('company_theme_hover', brand_theme_defaults()['hover']),
            'rgb'     => (string) setting('company_theme_rgb', brand_theme_defaults()['rgb']),
        ];
    }

    $extracted = brand_extract_theme($file);
    if ($extracted) {
        brand_store_theme($extracted, $source);
        return $theme = $extracted;
    }
    return $theme = brand_theme_defaults();
}

function brand_theme_refresh(): array
{
    settings_all(true);
    return brand_theme(true);
}

function brand_extract_theme(string $file): ?array
{
    if (!is_file($file) || !function_exists('imagecreatetruecolor')) {
        return null;
    }
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    $im = match ($ext) {
        'png' => @imagecreatefrompng($file),
        'jpg', 'jpeg' => @imagecreatefromjpeg($file),
        'gif' => @imagecreatefromgif($file),
        'webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($file) : false,
        default => false,
    };
    if (!$im) {
        return null;
    }

    $w = imagesx($im);
    $h = imagesy($im);
    $maxSide = 420;
    if (max($w, $h) > $maxSide && function_exists('imagecreatetruecolor')) {
        $scale = $maxSide / max($w, $h);
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));
        $small = imagecreatetruecolor($nw, $nh);
        if ($small) {
            imagealphablending($small, false);
            imagesavealpha($small, true);
            $transparent = imagecolorallocatealpha($small, 0, 0, 0, 127);
            imagefilledrectangle($small, 0, 0, $nw, $nh, $transparent);
            imagecopyresampled($small, $im, 0, 0, 0, 0, $nw, $nh, $w, $h);
            imagedestroy($im);
            $im = $small;
            $w = $nw;
            $h = $nh;
        }
    }
    $step = max(1, (int) floor(max($w, $h) / 280));
    $bins = [];
    for ($y = 0; $y < $h; $y += $step) {
        for ($x = 0; $x < $w; $x += $step) {
            $rgb = imagecolorat($im, $x, $y);
            $a = ($rgb & 0x7F000000) >> 24;
            if ($a > 90) {
                continue;
            }
            $r = ($rgb >> 16) & 255;
            $g = ($rgb >> 8) & 255;
            $b = $rgb & 255;
            $max = max($r, $g, $b);
            $min = min($r, $g, $b);
            $sat = $max === 0 ? 0 : ($max - $min) / $max;
            $val = $max / 255;
            if ($sat < 0.22 || $val < 0.28 || $val > 0.96) {
                continue;
            }
            $hue = brand_rgb_hue($r, $g, $b);
            $bin = (int) floor($hue / 20);
            if (!isset($bins[$bin])) {
                $bins[$bin] = ['n' => 0, 'sat' => 0, 'px' => []];
            }
            $bins[$bin]['n']++;
            $bins[$bin]['sat'] += $sat;
            $bins[$bin]['px'][] = [$r, $g, $b, $sat, $val];
        }
    }
    imagedestroy($im);
    if (!$bins) {
        return null;
    }

    uasort($bins, function ($a, $b) {
        return ($b['n'] * ($b['sat'] / max(1, $b['n']))) <=> ($a['n'] * ($a['sat'] / max(1, $a['n'])));
    });
    $best = reset($bins);
    $pixels = $best['px'];
    $bright = array_values(array_filter($pixels, static fn($px) => $px[4] >= 0.45 && $px[3] >= 0.28));
    if (count($bright) >= 8) {
        $pixels = $bright;
    }
    usort($pixels, static fn($a, $b) => ($b[3] * $b[4]) <=> ($a[3] * $a[4]));
    $take = max(1, (int) ceil(count($pixels) * 0.4));
    $r = $g = $b = 0;
    for ($i = 0; $i < $take; $i++) {
        $r += $pixels[$i][0];
        $g += $pixels[$i][1];
        $b += $pixels[$i][2];
    }
    $r = (int) round($r / $take);
    $g = (int) round($g / $take);
    $b = (int) round($b / $take);

    return [
        'primary' => brand_rgb_hex($r, $g, $b),
        'deep'    => brand_rgb_hex(...brand_adjust_rgb($r, $g, $b, 0.78)),
        'soft'    => brand_rgb_hex(...brand_mix_white($r, $g, $b, 0.88)),
        'hover'   => brand_rgb_hex(...brand_mix_white($r, $g, $b, 0.93)),
        'rgb'     => $r . ', ' . $g . ', ' . $b,
    ];
}

function brand_store_theme(array $theme, string $source): void
{
    try {
        $db = Database::connect();
        $stmt = $db->prepare(
            'INSERT INTO settings (setting_key, setting_value, updated_at) VALUES (?, ?, NOW())
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()'
        );
        foreach ([
            'company_theme_primary' => $theme['primary'],
            'company_theme_deep'    => $theme['deep'],
            'company_theme_soft'    => $theme['soft'],
            'company_theme_hover'   => $theme['hover'],
            'company_theme_rgb'     => $theme['rgb'],
            'company_theme_source'  => $source,
        ] as $key => $value) {
            $stmt->execute([$key, $value]);
        }
        settings_all(true);
    } catch (Throwable $e) {
        // Theme still works for this request even if settings cannot be saved.
    }
}

function brand_rgb_hue(int $r, int $g, int $b): float
{
    $r /= 255;
    $g /= 255;
    $b /= 255;
    $max = max($r, $g, $b);
    $min = min($r, $g, $b);
    $d = $max - $min;
    if ($d == 0.0) {
        return 0.0;
    }
    if ($max === $r) {
        $h = fmod((($g - $b) / $d), 6);
    } elseif ($max === $g) {
        $h = (($b - $r) / $d) + 2;
    } else {
        $h = (($r - $g) / $d) + 4;
    }
    $h *= 60;
    return $h < 0 ? $h + 360 : $h;
}

function brand_adjust_rgb(int $r, int $g, int $b, float $factor): array
{
    return [
        max(0, min(255, (int) round($r * $factor))),
        max(0, min(255, (int) round($g * $factor))),
        max(0, min(255, (int) round($b * $factor))),
    ];
}

function brand_mix_white(int $r, int $g, int $b, float $white): array
{
    return [
        (int) round($r + (255 - $r) * $white),
        (int) round($g + (255 - $g) * $white),
        (int) round($b + (255 - $b) * $white),
    ];
}

function brand_rgb_hex(int $r, int $g, int $b): string
{
    return sprintf('#%02x%02x%02x', $r, $g, $b);
}

function url(string $path = ''): string
{
    return View::url($path);
}

function e(?string $value): string
{
    return View::e($value);
}

function csrf_field(): string
{
    return CSRF::field();
}

function csrf_token(): string
{
    return CSRF::token();
}

function auth_user(): ?array
{
    return Auth::user();
}

function can(string $permission): bool
{
    return Auth::hasPermission($permission);
}

function old(string $key, mixed $default = ''): mixed
{
    $value = $_SESSION['_old'][$key] ?? $default;
    return is_string($value) ? e($value) : $value;
}

function set_old(array $data): void
{
    $_SESSION['_old'] = $data;
}

function clear_old(): void
{
    unset($_SESSION['_old']);
}

function activity_log(string $module, string $action, ?int $recordId = null, mixed $old = null, mixed $new = null): void
{
    try {
        $db = Database::connect();
        $stmt = $db->prepare(
            'INSERT INTO activity_logs (user_id, module, action, record_id, old_value, new_value, ip_address, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, NOW())'
        );
        $stmt->execute([
            Auth::id(),
            $module,
            $action,
            $recordId,
            $old !== null ? json_encode($old) : null,
            $new !== null ? json_encode($new) : null,
            $_SERVER['REMOTE_ADDR'] ?? null,
        ]);
    } catch (Throwable $e) {
        // silent fail for logging
    }
}

function notify(int $userId, string $title, string $message, ?string $link = null): void
{
    try {
        $db = Database::connect();
        $stmt = $db->prepare(
            'INSERT INTO notifications (user_id, title, message, link, is_read, created_at)
             VALUES (?, ?, ?, ?, 0, NOW())'
        );
        $stmt->execute([$userId, $title, $message, $link]);
    } catch (Throwable $e) {
        // silent
    }
}

/** Notifies every active HR / admin user. */
function notify_hr(string $title, string $message, ?string $link = null): void
{
    try {
        $users = Database::all(
            "SELECT DISTINCT u.id FROM users u
             INNER JOIN user_roles ur ON ur.user_id = u.id
             INNER JOIN roles r ON r.id = ur.role_id
             WHERE u.status = 1 AND r.slug IN ('super_admin','hr_head','hr_executive')"
        );
        foreach ($users as $u) {
            notify((int) $u['id'], $title, $message, $link);
        }
    } catch (Throwable $e) {
        // silent
    }
}

/** Notifies active employee-portal users (optional department filter). */
function notify_employees(string $title, string $message, ?string $link = null, ?int $departmentId = null): void
{
    try {
        $sql = "SELECT DISTINCT u.id
                FROM users u
                INNER JOIN employees e ON e.user_id = u.id
                WHERE u.status = 1
                  AND e.status NOT IN ('inactive','resigned','draft')";
        $params = [];
        if ($departmentId) {
            $sql .= ' AND e.department_id = ?';
            $params[] = $departmentId;
        }
        foreach (Database::all($sql, $params) as $u) {
            notify((int) $u['id'], $title, $message, $link);
        }
    } catch (Throwable $e) {
        // silent
    }
}

/** Minutes as "8h 05m". */
function hm(int|float|null $minutes, string $empty = '—'): string
{
    $m = (int) round((float) $minutes);
    if ($m <= 0) return $empty;
    return intdiv($m, 60) . 'h ' . str_pad((string) ($m % 60), 2, '0', STR_PAD_LEFT) . 'm';
}

/** Renders a '|'-separated break list ("09:10 AM – 09:25 AM|…") as one chip per break. */
function break_chips(?string $list): string
{
    if (!$list) return '<span class="text-muted">—</span>';
    return implode('', array_map(
        fn($b) => '<span class="break-chip' . (str_contains($b, 'on break') ? ' live' : '') . '">' . e($b) . '</span>',
        explode('|', $list)
    ));
}

function time_ago(?string $datetime): string
{
    if (!$datetime) return '';
    $s = time() - strtotime($datetime);
    if ($s < 60) return 'just now';
    if ($s < 3600) return intdiv($s, 60) . ' min ago';
    if ($s < 86400) return intdiv($s, 3600) . ' hr ago';
    if ($s < 172800) return 'yesterday';
    return date('d M, h:i A', strtotime($datetime));
}

function format_time(?string $datetime, string $empty = '—'): string
{
    return $datetime ? date('h:i A', strtotime($datetime)) : $empty;
}

function format_date(?string $date, string $format = 'd M Y'): string
{
    if (!$date) {
        return '—';
    }
    return date($format, strtotime($date));
}

function money(float|int|string|null $amount): string
{
    return '₹' . number_format((float) $amount, 2);
}

/** Indian digit grouping without symbol, e.g. 420000 -> "4,20,000". */
function inr(float|int|string|null $amount): string
{
    $n = (string) (int) round(abs((float) $amount));
    $last3 = substr($n, -3);
    $rest = substr($n, 0, -3);
    $grouped = $rest !== '' ? preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest) . ',' . $last3 : $last3;
    return ((float) $amount < 0 ? '-' : '') . $grouped;
}

/** Rupee amount in words using the Indian system, e.g. "Forty Thousand Rupees Only". */
function amount_in_words(float|int|string $amount): string
{
    $ones = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve',
        'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
    $tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];
    $words = function (int $n) use (&$words, $ones, $tens): string {
        if ($n < 20) return $ones[$n];
        if ($n < 100) return trim($tens[intdiv($n, 10)] . ' ' . $ones[$n % 10]);
        foreach ([[10000000, 'Crore'], [100000, 'Lakh'], [1000, 'Thousand'], [100, 'Hundred']] as [$unit, $label]) {
            if ($n >= $unit) return trim($words(intdiv($n, $unit)) . ' ' . $label . ' ' . $words($n % $unit));
        }
        return '';
    };
    $n = (int) round((float) $amount);
    return ($n === 0 ? 'Zero' : $words($n)) . ' Rupees Only';
}

/**
 * Validate and move an uploaded file. Returns the path relative to BASE_PATH,
 * null when no file was sent, or throws RuntimeException with a user-facing message.
 */
function store_upload(?array $file, string $relativeDir, array $allowedMimes, string $prefix = 'file_', ?int $maxBytes = null): ?string
{
    if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        throw new RuntimeException('File upload failed. Please try again.');
    }
    $app = require BASE_PATH . '/app/Config/app.php';
    $maxBytes ??= $app['upload_max'];
    if ($file['size'] > $maxBytes) {
        throw new RuntimeException('File exceeds ' . round($maxBytes / 1048576) . 'MB limit.');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']) ?: '';
    // Some hosts/finfo return octet-stream for valid PDF/DOC — sniff magic + extension
    $ext = strtolower(pathinfo($file['name'] ?? '', PATHINFO_EXTENSION));
    if (in_array($mime, ['application/octet-stream', 'application/x-empty', 'text/plain', ''], true)) {
        $head = (string) @file_get_contents($file['tmp_name'], false, null, 0, 8);
        if (str_starts_with($head, '%PDF') || $ext === 'pdf') {
            $mime = 'application/pdf';
        } elseif ($ext === 'docx' || str_starts_with($head, 'PK')) {
            $mime = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
        } elseif ($ext === 'doc') {
            $mime = 'application/msword';
        } elseif (str_starts_with($head, "\xFF\xD8\xFF")) {
            $mime = 'image/jpeg';
        } elseif (str_starts_with($head, "\x89PNG")) {
            $mime = 'image/png';
        } elseif ($ext === 'ico' || str_starts_with($head, "\x00\x00\x01\x00")) {
            $mime = 'image/x-icon';
        }
    }
    // octet-stream is never accepted directly — only remapped types above
    $allowed = array_values(array_filter($allowedMimes, fn($m) => $m !== 'application/octet-stream'));
    if (!in_array($mime, $allowed, true)) {
        throw new RuntimeException('Invalid file type: ' . $file['name']);
    }
    $extMap = [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif',
        'image/x-icon' => 'ico', 'image/vnd.microsoft.icon' => 'ico',
        'application/pdf' => 'pdf', 'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
    ];
    $dir = BASE_PATH . '/' . trim($relativeDir, '/');
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    $name = $prefix . bin2hex(random_bytes(8)) . '.' . ($extMap[$mime] ?? 'bin');
    if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $name)) {
        throw new RuntimeException('Could not save uploaded file.');
    }
    return trim($relativeDir, '/') . '/' . $name;
}

function settings_all(bool $refresh = false): array
{
    static $cache = null;
    if ($cache === null || $refresh) {
        $cache = [];
        try {
            foreach (Database::connect()->query('SELECT setting_key, setting_value FROM settings') as $row) {
                $cache[$row['setting_key']] = $row['setting_value'];
            }
        } catch (Throwable $e) {
            // settings table unavailable
        }
    }
    return $cache;
}

function setting(string $key, mixed $default = null): mixed
{
    $value = settings_all()[$key] ?? null;
    return ($value === null || $value === '') ? $default : $value;
}

/** Best-effort client IP, including common proxy headers used on live hosting. */
function client_ip(): ?string
{
    foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP'] as $key) {
        $value = trim((string) ($_SERVER[$key] ?? ''));
        if ($value !== '' && filter_var($value, FILTER_VALIDATE_IP)) {
            return $value;
        }
    }
    $forwarded = trim((string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
    if ($forwarded !== '') {
        $first = trim(explode(',', $forwarded)[0]);
        if (filter_var($first, FILTER_VALIDATE_IP)) {
            return $first;
        }
    }
    $ip = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    return $ip !== '' ? $ip : null;
}

function greeting(): string
{
    $h = (int) date('G');
    if ($h < 12) return 'Good Morning';
    if ($h < 17) return 'Good Afternoon';
    return 'Good Evening';
}

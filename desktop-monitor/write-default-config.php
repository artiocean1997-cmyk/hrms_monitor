<?php

ini_set('memory_limit', '512M');

$root = dirname(__DIR__);
require $root . '/app/bootstrap.php';

$envFile = $root . '/app/Config/env.php';
if (!is_file($envFile)) {
    fwrite(STDERR, "env.php not found: {$envFile}\n");
    exit(1);
}

$env = require $envFile;
$cliUrl = '';
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--url=')) {
        $cliUrl = substr($arg, 6);
        break;
    }
    if (preg_match('#^https?://#i', $arg)) {
        $cliUrl = $arg;
        break;
    }
}
$url = rtrim(trim($cliUrl !== '' ? $cliUrl : (string) ($env['url'] ?? '')), '/');
if ($url === '') {
    fwrite(STDERR, "env.php is missing a url value.\n");
    exit(1);
}

$companyName = trim((string) setting('company_name', 'AONExperts'));
if ($companyName === '') {
    $companyName = 'AONExperts';
}

$logoRel = brand_logo_path();
$logoFile = $root . '/public/' . ltrim($logoRel, '/');
$faviconRel = brand_favicon_path();
$faviconFile = $root . '/public/' . ltrim($faviconRel, '/');

if (!is_file($logoFile)) {
    fwrite(STDERR, "Company logo not found: {$logoFile}\n");
    exit(1);
}

if (!writeBrandPng($logoFile, __DIR__ . '/logo.png', false)) {
    fwrite(STDERR, "Could not write company logo.png\n");
    exit(1);
}

$iconSource = is_file($faviconFile) ? $faviconFile : $logoFile;
if (!writeBrandPng($iconSource, __DIR__ . '/icon.png', true)) {
    fwrite(STDERR, "Could not write company icon.png\n");
    exit(1);
}

$out = __DIR__ . '/default-config.json';
$json = json_encode([
    'serverUrl' => $url,
    'companyName' => $companyName,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
if (file_put_contents($out, $json) === false) {
    fwrite(STDERR, "Could not write {$out}\n");
    exit(1);
}

brandHtmlFile(__DIR__ . '/offline.template.html', __DIR__ . '/offline.html', $companyName);
brandHtmlFile(__DIR__ . '/renderer.template.html', __DIR__ . '/renderer.html', $companyName);

echo "Wrote {$out} with serverUrl {$url} and companyName {$companyName}\n";
echo "Branded logo.png and icon.png from company settings\n";

function brandHtmlFile(string $template, string $file, string $companyName): void
{
    if (!is_file($template)) {
        return;
    }
    $html = file_get_contents($template);
    if ($html === false) {
        return;
    }
    $safe = htmlspecialchars($companyName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $html = str_replace('{{COMPANY_NAME}}', $safe, $html);
    file_put_contents($file, $html);
}

function writeBrandPng(string $source, string $dest, bool $squareIcon): bool
{
    if (!function_exists('imagecreatetruecolor')) {
        return copy($source, $dest);
    }

    $image = loadBrandImage($source);
    if (!$image) {
        return copy($source, $dest);
    }

    $srcW = imagesx($image);
    $srcH = imagesy($image);
    if ($srcW < 1 || $srcH < 1) {
        imagedestroy($image);
        return false;
    }

    if (!$squareIcon) {
        $maxW = 1200;
        if ($srcW > $maxW) {
            $dstW = $maxW;
            $dstH = max(1, (int) round($srcH * ($maxW / $srcW)));
            $resized = imagecreatetruecolor($dstW, $dstH);
            imagealphablending($resized, false);
            imagesavealpha($resized, true);
            $transparent = imagecolorallocatealpha($resized, 0, 0, 0, 127);
            imagefilledrectangle($resized, 0, 0, $dstW, $dstH, $transparent);
            imagealphablending($resized, true);
            imagecopyresampled($resized, $image, 0, 0, 0, 0, $dstW, $dstH, $srcW, $srcH);
            imagedestroy($image);
            $image = $resized;
        }
        $ok = imagepng($image, $dest);
        imagedestroy($image);
        return $ok;
    }

    $size = 512;
    $canvas = imagecreatetruecolor($size, $size);
    imagealphablending($canvas, false);
    imagesavealpha($canvas, true);
    $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
    imagefilledrectangle($canvas, 0, 0, $size, $size, $transparent);
    imagealphablending($canvas, true);

    $scale = min($size / $srcW, $size / $srcH);
    $dstW = max(1, (int) round($srcW * $scale));
    $dstH = max(1, (int) round($srcH * $scale));
    $dstX = (int) floor(($size - $dstW) / 2);
    $dstY = (int) floor(($size - $dstH) / 2);
    imagecopyresampled($canvas, $image, $dstX, $dstY, 0, 0, $dstW, $dstH, $srcW, $srcH);

    $ok = imagepng($canvas, $dest);
    imagedestroy($canvas);
    imagedestroy($image);
    return $ok;
}

function loadBrandImage(string $file)
{
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    return match ($ext) {
        'png' => @imagecreatefrompng($file),
        'jpg', 'jpeg' => @imagecreatefromjpeg($file),
        'gif' => @imagecreatefromgif($file),
        'webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($file) : false,
        default => @imagecreatefromstring((string) file_get_contents($file)),
    };
}

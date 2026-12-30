<?php
$favicon = brand_favicon();
$ext = strtolower(pathinfo(brand_favicon_path(), PATHINFO_EXTENSION));
$type = match ($ext) {
    'ico' => 'image/x-icon',
    'jpg', 'jpeg' => 'image/jpeg',
    'webp' => 'image/webp',
    'gif' => 'image/gif',
    default => 'image/png',
};
?>
<link rel="icon" href="<?= e($favicon) ?>" type="<?= e($type) ?>">
<link rel="apple-touch-icon" href="<?= e($favicon) ?>">

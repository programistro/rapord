<?php
/** @var string $title */
/** @var string $content */
/** @var string|null $csrf */
?><!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= \Rapord\Core\Support::html($title ?? 'rapord') ?></title>
    <link rel="stylesheet" href="/assets/app.css?v=<?= (int) (filemtime(__DIR__ . '/../../../public/assets/app.css') ?: 0) ?>">
</head>
<body>
<?= $content ?>
</body>
</html>

<?php
/** @var string $title */
/** @var string $content */
/** @var string $csrf */
/** @var array<string, mixed> $flash */
/** @var string|null $error */
?><!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= \Rapord\Core\Support::html((string) ($title ?? 'Панель администратора')) ?> · rapord</title>
    <link rel="stylesheet" href="/assets/app.css">
</head>
<body class="admin">
<header class="topbar">
    <a class="brand" href="/admin">rapord <span>admin</span></a>
    <nav>
        <a href="/admin">Чаты и документы</a>
        <form method="post" action="/admin/logout" class="inline">
            <input type="hidden" name="_token" value="<?= \Rapord\Core\Support::html($csrf) ?>">
            <button class="link-button" type="submit">Выйти</button>
        </form>
    </nav>
</header>
<main class="container">
    <?php if (!empty($flash['message'])): ?>
        <div class="alert success"><?= \Rapord\Core\Support::html((string) $flash['message']) ?></div>
    <?php endif; ?>
    <?php if (!empty($flash['error']) || !empty($error)): ?>
        <div class="alert error"><?= \Rapord\Core\Support::html((string) ($flash['error'] ?? $error)) ?></div>
    <?php endif; ?>
    <?= $content ?>
</main>
<script src="/assets/admin.js" defer></script>
</body>
</html>

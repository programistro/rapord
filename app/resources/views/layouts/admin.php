<?php
/** @var string $title */
/** @var string $content */
/** @var string $csrf */
/** @var array<string, mixed> $flash */
/** @var string|null $error */
?><!doctype html>
<html lang="ru" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= \Rapord\Core\Support::html((string) ($title ?? 'Панель администратора')) ?> · rapord</title>
    <link rel="stylesheet" href="/assets/app.css?v=<?= (int) (filemtime(__DIR__ . '/../../../public/assets/app.css') ?: 0) ?>">
    <script>
        // Apply the saved theme before first paint to avoid a flash of the wrong theme.
        (function () {
            try {
                var t = localStorage.getItem('rapord-theme');
                if (t === 'light' || t === 'dark') {
                    document.documentElement.setAttribute('data-theme', t);
                }
            } catch (e) {}
        })();
    </script>
</head>
<body class="admin">
<header class="topbar">
    <a class="brand" href="/admin">rapord <span>admin</span></a>
    <nav>
        <a href="/admin">Чаты и документы</a>
        <button type="button" class="link-button theme-toggle" id="theme-toggle" title="Сменить тему">Тема</button>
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
<script src="/assets/admin.js?v=<?= (int) (filemtime(__DIR__ . '/../../../public/assets/admin.js') ?: 0) ?>" defer></script>
</body>
</html>

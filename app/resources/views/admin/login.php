<?php /** @var string $csrf */ /** @var string|null $error */ /** @var bool $configured */ ?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Вход · rapord</title>
    <link rel="stylesheet" href="/assets/app.css">
</head>
<body class="admin auth">
<main class="card">
    <h1>rapord <span>admin</span></h1>
    <?php if (!$configured): ?>
        <div class="alert error">
            Не задан ADMIN_PASSWORD_HASH. Стартуйте командой <code>APP_ADMIN_PASSWORD=... make start</code>
            или выполните <code>bin/console admin:hash ваш-пароль</code> и впишите значение в <code>.env</code>.
        </div>
    <?php endif; ?>
    <?php if (!empty($error)): ?>
        <div class="alert error"><?= \Rapord\Core\Support::html((string) $error) ?></div>
    <?php endif; ?>
    <form method="post" action="/admin/login" class="stack">
        <input type="hidden" name="_token" value="<?= \Rapord\Core\Support::html($csrf) ?>">
        <label>Пароль администратора
            <input type="password" name="password" autocomplete="current-password" required autofocus>
        </label>
        <button type="submit" class="primary">Войти</button>
    </form>
</main>
</body>
</html>

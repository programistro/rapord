<?php /** @var string $title */ /** @var string $message */ ?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= \Rapord\Core\Support::html($title) ?> · rapord</title>
    <link rel="stylesheet" href="/assets/app.css">
</head>
<body class="chat">
<main class="card centered">
    <h1><?= \Rapord\Core\Support::html($title) ?></h1>
    <p class="muted"><?= \Rapord\Core\Support::html($message) ?></p>
</main>
</body>
</html>

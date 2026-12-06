<?php

declare(strict_types=1);

require_once __DIR__ . '/services/PublicAssets.php';

require_once __DIR__ . '/app.php';
require_once __DIR__ . '/services/ConsentService.php';

$title = 'Согласие на передачу данных SpaceWeb | Vega Studio';

?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= appEscape($title) ?></title>
    <link rel="stylesheet" href="<?= vegaAssetUrl('styles.css') ?>">
    <link rel="icon" type="image/png" sizes="32x32" href="<?= vegaAssetUrl('assets/images/favicon-32x32.png') ?>">
</head>
<body>
<?php require __DIR__ . '/analytics.php'; ?>
<main class="cart-page">
    <section class="cart-products legal-document">
        <h1>Согласие на передачу персональных данных SpaceWeb</h1>
        <p><strong>Проект редакции от 4 декабря 2026 года. Версия <?= appEscape(ConsentService::CONSENT_VERSION) ?>.</strong></p>
        <p><strong>Проект для подготовки к публикации.</strong> До начала сбора реальных данных необходимо завершить проверку договорных условий хостинга и фактического порядка обработки, описанного в политике.</p>
        <p>Ниже приведён текст отдельного согласия на передачу данных SpaceWeb для обработки и хранения. Необходимые действия оператора по инициативной заявке и договору имеют самостоятельное основание. Согласие на необязательную аналитику оформляется отдельно.</p>
        <?php foreach (ConsentService::CONSENT_SECTIONS as [$heading, $paragraph]): ?>
            <h2><?= appEscape($heading) ?></h2>
            <p><?= appEscape($paragraph) ?></p>
        <?php endforeach; ?>

        <p><a href="privacy.php">Политика обработки персональных данных</a></p>
        <a href="index.php" class="cart-back-button">На главную</a>
    </section>
</main>
<footer class="analytics-settings-footer"><a class="analytics-settings-link" data-analytics-settings href="privacy.php#analytics-cookies" aria-controls="analytics-preferences" aria-expanded="false">Настройки cookie</a></footer>
</body>
</html>

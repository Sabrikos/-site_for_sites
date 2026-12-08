<?php

declare(strict_types=1);

require_once __DIR__ . '/services/PublicAssets.php';
require_once __DIR__ . '/app.php';
require_once __DIR__ . '/services/AnalyticsConsentService.php';

$title = 'Cookie и аналитика | Vega Studio';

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
        <h1>Cookie и аналитика</h1>
        <p>Полные условия обработки данных приведены в <a href="privacy.php#analytics-cookies">разделе 7 политики обработки персональных данных</a>.</p>
        <p>Технические cookie и локальное хранилище браузера обеспечивают работу сайта, защиту форм и сохранение выбранных услуг и настроек. Аналитические cookie используются Яндекс Метрикой только с согласия посетителя. Отказ от аналитики не ограничивает основные функции сайта и оформление заявок.</p>

        <h2>Согласие на аналитику</h2>
        <p><strong>Редакция от 07.12.2026.</strong></p>
        <p><?= appEscape(AnalyticsConsentService::TEXT) ?></p>
        <p>Предоставить или отозвать согласие можно через ссылку «Настройки cookie» внизу страницы. Просмотр этой страницы сам по себе не означает согласия на аналитику.</p>
        <p><a href="privacy.php#analytics-cookies">Сроки хранения и условия удаления данных</a> · <a href="https://yandex.ru/legal/confidential/" target="_blank" rel="noopener noreferrer">Условия обработки данных Яндексом</a></p>
        <a href="index.php" class="cart-back-button">На главную</a>
    </section>
</main>
<footer class="analytics-settings-footer"><a class="analytics-settings-link" data-analytics-settings href="privacy.php#analytics-cookies" aria-controls="analytics-preferences" aria-expanded="false">Настройки cookie</a></footer>
</body>
</html>

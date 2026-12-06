<?php
require_once __DIR__ . '/services/PublicAssets.php';
http_response_code(404);
header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html>
<html lang="ru">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex">
  <title>Страница не найдена — Vega Studio</title>
  <link rel="icon" href="<?= vegaAssetUrl('/assets/images/favicon-32x32.png') ?>">
  <link rel="stylesheet" href="<?= vegaAssetUrl('/error-page.css') ?>">
</head>
<body>
<?php require __DIR__ . '/analytics.php'; ?>
<main class="error-page">
  <div class="scene-frame">
    <img class="error-page__scene" src="<?= vegaAssetUrl('/assets/images/404-space-scene.webp') ?>" width="1672" height="941" alt="" aria-hidden="true" draggable="false" fetchpriority="high">
  <section class="error-copy" aria-labelledby="error-heading">
    <div class="error-code">404</div>
    <h1 id="error-heading">Упс, мы потеряли сигнал этой страницы.</h1>
    <p>Давайте вернёмся туда, где всё работает.</p>
    <div class="error-actions">
      <a class="button button-primary" href="/index.php#top">На главную</a>
      <a class="button button-secondary" href="/index.php#application">Обсудить проект</a>
    </div>
  </section>


  </div>
</main>
<footer class="analytics-settings-footer"><a class="analytics-settings-link" data-analytics-settings href="/privacy.php#analytics-cookies" aria-controls="analytics-preferences" aria-expanded="false">Настройки cookie</a></footer>
</body>
</html>

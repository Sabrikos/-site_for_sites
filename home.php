<?php

require_once __DIR__ . '/bd.php';
require_once __DIR__ . '/services/OrderService.php';
require_once __DIR__ . '/services/SupportRelay.php';
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/services/ServiceCatalog.php';

appStartSession();
$homeCsrf = appCsrfToken('home_lead_csrf');
if (empty($_SESSION['home_lead_request_token'])) {
    $_SESSION['home_lead_request_token'] = bin2hex(random_bytes(32));
}
$title = 'Vega Studio';
$subtitle = 'Продвигаем ваш бизнес в сети';
$customerName = '';
$customerPhone = '';
$contactMethod = 'phone';
$telegramUsername = '';
$projectType = '';
$projectTheme = '';
$projectUrgency = 'standard';
$selectedService = null;
$errors = [];
$successOrderId = null;

$catalog = new ServiceCatalog($pdo);
$services = $catalog->categories();



if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!appSpamTrapValid($_POST)) {
        http_response_code(422);
        exit('Не удалось отправить заявку.');
    }
    foreach (['customer_name', 'customer_phone', 'project_type', 'project_theme', 'project_urgency', 'contact_method', 'telegram_username'] as $field) {
        if (isset($_POST[$field]) && !is_string($_POST[$field])) $errors[] = 'Проверьте данные формы.';
    }
    $customerName = trim(is_string($_POST['customer_name'] ?? null) ? $_POST['customer_name'] : '');
    $customerPhone = trim(is_string($_POST['customer_phone'] ?? null) ? $_POST['customer_phone'] : '');
    $contactMethod = is_string($_POST['contact_method'] ?? null) ? $_POST['contact_method'] : 'phone';
    $telegramUsername = trim(is_string($_POST['telegram_username'] ?? null) ? $_POST['telegram_username'] : '');
    $projectType = trim(is_string($_POST['project_type'] ?? null) ? $_POST['project_type'] : '');
    $projectTheme = trim(is_string($_POST['project_theme'] ?? null) ? $_POST['project_theme'] : '');
    $projectUrgency = is_string($_POST['project_urgency'] ?? null) ? $_POST['project_urgency'] : 'standard';
    $urgencyLabels = ['standard' => 'Обычные сроки', 'urgent' => 'Срочно', 'discuss' => 'Сроки обсудим'];
    if (!isset($urgencyLabels[$projectUrgency])) { $errors[] = 'Выберите срок выполнения из списка.'; }
    $spacewebConsent = ConsentService::hostingChoice($_POST);

    if (!appCsrfValid('home_lead_csrf', is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : null)) {
        $errors[] = 'Форма устарела. Обновите страницу и повторите отправку.';
    }
    [$customerErrors, $customer] = OrderService::validateCustomer([
        'customer_name' => $customerName,
        'customer_phone' => $customerPhone,
        'contact_method' => $contactMethod,
        'telegram_username' => $telegramUsername,
        'project_comment' => trim($projectTheme . (isset($urgencyLabels[$projectUrgency]) ? "\nСроки: " . $urgencyLabels[$projectUrgency] : '')),
    ]);
    $errors = array_merge($errors, $customerErrors);

    $serviceId = null;
    if ($projectType === '') {
        // Check the visitor's text, not the automatically appended urgency label.
        if ($projectTheme === '') $errors[] = 'Выберите услугу или расскажите о проекте.';
    } elseif (isset(OrderService::LEAD_TOPICS[$projectType])) {
        $serviceId = $projectType;
    } else {
        $serviceId = filter_var($projectType, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($serviceId === false) $errors[] = 'Выберите услугу из списка.';
    }

    if (!$spacewebConsent) {
        $errors[] = 'Подтвердите согласие на передачу данных SpaceWeb для обработки и хранения';
    }

    $requestToken = is_string($_POST['request_token'] ?? null) ? $_POST['request_token'] : '';
    if (!OrderService::validRequestToken($requestToken) || !hash_equals($_SESSION['home_lead_request_token'], $requestToken)) {
        $errors[] = 'Форма устарела. Обновите страницу и повторите отправку.';
    }

    if ($errors === []) {
        if (!appPersistentRateLimit($pdo, 'order:' . appClientIp(), 6, 600)) {
            $errors[] = 'Слишком много заявок с этого адреса. Попробуйте позже.';
        }
    }

    if ($errors === []) {
        try {
            $consent = ConsentService::evidence('website_lead', $requestToken);
            $result = (new OrderService($pdo))->createLead($customer, $serviceId, $requestToken, $consent);
            $successOrderId = $result['id'];
            appRotateCsrf('home_lead_csrf');
            $_SESSION['home_lead_request_token'] = bin2hex(random_bytes(32));
            if ($result['created'] && !supportNotifyWebsiteOrder()) {
                appLog('Website order notification was not delivered');
            }

        } catch (DomainException $error) {
            $errors[] = $error->getMessage();
        } catch (Throwable $error) {
            appLog('Lead create failed', ['type' => get_class($error)]);
            $errors[] = 'Не удалось сохранить заявку. Попробуйте ещё раз.';
        }
    }
}

?>


<!DOCTYPE html>
<html lang="ru">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $title ?></title>
    <link rel="stylesheet" href="<?= vegaAssetUrl('styles.css') ?>">
    <link rel="stylesheet" href="<?= vegaAssetUrl('home-services.css') ?>">
    <link rel="stylesheet" href="<?= vegaAssetUrl('contact-desktop.css') ?>">
    <!-- Critical font must be ready before the Hero's first paint. -->
    <script src="<?= vegaAssetUrl('assets/fonts/hero-critical.js') ?>"></script>

    <script src="<?= vegaAssetUrl('assets/vendor/gsap.min.js') ?>" defer></script>
    <script src="<?= vegaAssetUrl('assets/vendor/ScrollTrigger.min.js') ?>" defer></script>
    <script src="<?= vegaAssetUrl('assets/vendor/lenis.min.js') ?>" defer></script>
    <script src="<?= vegaAssetUrl('assets/vendor/motion.js') ?>" defer></script>
    <script src="<?= vegaAssetUrl('animation-runtime.js') ?>" defer></script>

    <link rel="icon" type="image/png" sizes="32x32" href="<?= vegaAssetUrl('assets/images/favicon-32x32.png') ?>">
    <link rel="icon" type="image/png" sizes="16x16" href="<?= vegaAssetUrl('assets/images/favicon-16x16.png') ?>">
    <link rel="apple-touch-icon" href="<?= vegaAssetUrl('assets/images/favicon-512.png') ?>">
</head>

<body class="home-page">
    <?php renderHeader(); ?>

    <section class="hero-section">

        <svg class="hero-background-lines" viewBox="0 0 1440 720" preserveAspectRatio="none" aria-hidden="true" focusable="false">
            <path class="hero-bg-line hero-bg-line-main" d="M-120 196 C110 104 260 250 440 168 C650 72 770 244 960 158 C1138 78 1268 148 1560 92" />
            <path class="hero-bg-line hero-bg-line-soft" d="M-90 328 C116 252 316 374 500 288 C684 204 816 330 1010 256 C1168 196 1308 268 1530 220" />
            <path class="hero-bg-line hero-bg-line-low" d="M-130 508 C126 406 312 574 548 462 C754 364 902 524 1110 430 C1270 356 1380 452 1534 386" />
            <path class="hero-bg-line hero-bg-line-orbit hero-bg-line-orbit-one" d="M820 360 C930 262 1110 248 1236 320 C1364 394 1286 500 1108 502 C926 506 770 458 820 360" />
            <path class="hero-bg-line hero-bg-line-orbit hero-bg-line-orbit-two" d="M908 240 C1018 198 1166 204 1278 272 C1376 332 1332 420 1190 438 C1038 456 878 398 852 318 C838 276 864 256 908 240" />
        </svg>

        <div class="hero-content">

            <span class="hero-label">
                Веб-студия для бизнеса
            </span>

            <h1 class="hero-title">
                <span class="hero-title-mobile">Создаём сайты<br>для <span class="hero-title-accent">роста бизнеса</span></span>
                <span class="hero-title-desktop">
                <span class="hero-title-line">Разрабатываем</span>
                <span class="hero-title-line">сайты, которые</span>
                <span class="hero-title-line"><span class="hero-title-accent">помогают</span> продавать</span>
                </span>
            </h1>

            <p>
                Продумываем дизайн, функционал и путь клиента с фокусом на результат.
            </p>

            <div class="hero-buttons">

                <a
                    href="#application"
                    class="hero-main-button">
                    Обсудить проект
                </a>

                <a
                    href="tariffs.php"
                    class="hero-secondary-button">
                    Смотреть тарифы
                </a>

            </div>

        </div>

        <div class="hero-visual" aria-hidden="true">
            <div class="hero-orbit hero-orbit-one"></div>
            <div class="hero-orbit hero-orbit-two"></div>

            <div class="hero-planet">
                <svg class="sphere-code-map" viewBox="0 0 260 260" aria-hidden="true" focusable="false">
                    <defs>
                        <path id="sphere-code-path-1" d="M18 20 C76 38 184 38 242 20" />
                        <path id="sphere-code-path-2" d="M10 36 C72 60 188 60 250 36" />
                        <path id="sphere-code-path-3" d="M6 54 C70 84 190 84 254 54" />
                        <path id="sphere-code-path-4" d="M4 76 C68 110 192 110 256 76" />
                        <path id="sphere-code-path-5" d="M2 100 C66 136 194 136 258 100" />
                        <path id="sphere-code-path-6" d="M0 126 C65 164 195 164 260 126" />
                        <path id="sphere-code-path-7" d="M2 150 C66 186 194 186 258 150" />
                        <path id="sphere-code-path-8" d="M4 174 C68 208 192 208 256 174" />
                        <path id="sphere-code-path-9" d="M6 196 C70 226 190 226 254 196" />
                        <path id="sphere-code-path-10" d="M10 216 C72 240 188 240 250 216" />
                        <path id="sphere-code-path-11" d="M18 236 C76 252 184 252 242 236" />
                    </defs>

                    <g class="sphere-code-lines">
                        <text>
                            <textPath href="#sphere-code-path-1" startOffset="0">deploy(); require_once 'layout.php'; renderHeader();</textPath>
                        </text>
                        <text>
                            <textPath href="#sphere-code-path-2" startOffset="0">const page = createLanding(); validateForm(); sendRequest();</textPath>
                        </text>
                        <text>
                            <textPath href="#sphere-code-path-3" startOffset="0">function buildSite($service, $tariff){ return $orderId; }</textPath>
                        </text>
                        <text>
                            <textPath href="#sphere-code-path-4" startOffset="0">SELECT name, price FROM tariffs WHERE active = 1;</textPath>
                        </text>
                        <text>
                            <textPath href="#sphere-code-path-5" startOffset="0">if ($errors === []) { createOrder($customer, $project); }</textPath>
                        </text>
                        <text>
                            <textPath href="#sphere-code-path-6" startOffset="0">$pdo-&gt;prepare($sql); $stmt-&gt;execute(); fetchAll();</textPath>
                        </text>
                        <text>
                            <textPath href="#sphere-code-path-7" startOffset="0">class WebStartProject { public function launch(): bool {} }</textPath>
                        </text>
                        <text>
                            <textPath href="#sphere-code-path-8" startOffset="0">addToCart(serviceId); localStorage.setItem('webstartCart', cart);</textPath>
                        </text>
                        <text>
                            <textPath href="#sphere-code-path-9" startOffset="0">try { connectDatabase(); } catch (PDOException $error) {}</textPath>
                        </text>
                        <text>
                            <textPath href="#sphere-code-path-10" startOffset="0">foreach ($services as $service) { renderCard($service); }</textPath>
                        </text>
                        <text>
                            <textPath href="#sphere-code-path-11" startOffset="0">git commit -m 'ship feature'; git push origin Kseha;</textPath>
                        </text>
                    </g>
                </svg>
            </div>
            <div class="hero-rocket">
                🚀
            </div>

            <div class="hero-tech hero-tech-html">HTML</div>
            <div class="hero-tech hero-tech-css">CSS</div>
            <div class="hero-tech hero-tech-php">PHP</div>
            <div class="hero-tech hero-tech-js">JS</div>
            <div class="hero-tech hero-tech-cpp">C++</div>
            <div class="hero-tech hero-tech-ts">TypeScript</div>

        </div>

    </section>

    <main>
        <div class="studio-sphere-wrap">
            <div class="studio-sphere-backdrop" aria-hidden="true"><div class="about-studio__planet studio-sphere-continuation"></div><svg class="studio-planet-arcs studio-planet-arcs--back" viewBox="0 0 670 670" fill="none" aria-hidden="true"><path d="M805 230 C876 150 732 62 562 110 C392 158 -15 300 -55 400"/><path d="M805 260 C876 180 732 92 562 140 C392 188 -15 330 -55 430"/><path d="M805 291 C876 211 732 123 562 171 C392 219 -15 361 -55 461"/></svg><svg class="studio-planet-arcs studio-planet-arcs--front" viewBox="0 0 670 670" fill="none" aria-hidden="true"><path d="M-55 400 C-95 500 200 510 400 445 C480 419 480 345 550 315 C620 285 734 310 805 230"/><path d="M-55 430 C-95 530 200 540 400 475 C480 449 480 375 550 345 C620 315 734 340 805 260"/><path d="M-55 461 C-95 561 200 571 400 506 C480 480 480 406 550 376 C620 346 734 371 805 291"/><defs><linearGradient id="studio-ring-light" gradientUnits="userSpaceOnUse" x1="300" y1="0" x2="820" y2="0"><stop offset="0" stop-color="#61559f"/><stop offset="0.22" stop-color="#9983ed"/><stop offset="0.43" stop-color="#ddd0ff"/><stop offset="0.55" stop-color="#b7a2ff"/><stop offset="0.72" stop-color="#63558f"/><stop offset="0.84" stop-color="#8671bf"/><stop offset="1" stop-color="#c1b0ff"/></linearGradient><linearGradient id="studio-ring-shadow" gradientUnits="userSpaceOnUse" x1="500" y1="100" x2="840" y2="200"><stop stop-color="#49416e"/><stop offset="0.45" stop-color="#8872bd"/><stop offset="1" stop-color="#393052"/></linearGradient></defs></svg></div>
        <section class="about-studio" id="about" aria-labelledby="about-title">
            <div class="about-studio__space" aria-hidden="true"><div class="about-studio__planet"></div></div>

            <div class="about-studio__content">
                <h2 id="about-title">О <span>студии</span></h2>
                <p class="about-studio__description"><span class="about-studio__description-desktop">Мы разрабатываем информационные сайты, интернет-магазины и страницы для продвижения услуг. Помогаем бизнесу расти в онлайн-пространстве, создаём современные и эффективные решения.</span><span class="about-studio__description-mobile">Создаём сайты и интернет-магазины для бизнеса. Продумываем дизайн и функциональность под ваши задачи — от первого знакомства до заявки.</span></p>
                <ul class="about-studio__benefits">
                    <li><span class="about-studio__icon"><svg viewBox="0 0 32 32" fill="none" aria-hidden="true"><path d="M18 22H5a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2h19a2 2 0 0 1 2 2v4M3 17h15M11 22v5m-4 0h11"/><rect x="21" y="12" width="8" height="16" rx="2"/><path d="M24 25h2"/></svg></span><span>Удобно на любом<br>устройстве</span></li>
                    <li><span class="about-studio__icon"><svg viewBox="0 0 32 32" fill="none" aria-hidden="true"><rect x="4" y="4" width="24" height="24" rx="4"/><path d="m10 20 2-6 9-7 4 4-9 7-6 2Zm2-6 4 4M19 9l4 4M10 24h12"/></svg></span><span>Дизайн под<br>ваш бренд</span></li>
                    <li><span class="about-studio__icon"><svg viewBox="0 0 32 32" fill="none" aria-hidden="true"><circle cx="6" cy="23" r="3"/><path d="M9 23h6a4 4 0 0 0 0-8h-3a4 4 0 0 1 0-8h6m-3-3 3 3-3 3"/><rect x="21" y="15" width="9" height="12" rx="2"/><path d="m23 21 2 2 3-4"/></svg></span><span>Понятный путь<br>до заявки</span></li>
                </ul>
            </div>
            <div class="about-studio__note">
                <span>Идеи становятся<br>сайтами</span>
                <i aria-hidden="true"></i>
                <p>Ваши задачи.<br>Наши решения.<br>Больше возможностей.</p>
            </div>
        </section>
        </div>

        <!-- услуги -->

        <section id="services" class="studio-services" aria-labelledby="services-title">

            <div class="studio-services__heading">
                <div><h2 id="services-title">Наши <span>услуги</span></h2></div>
            </div>

            <div class='services-grid'>

                <?php foreach ($services as $service): ?>
                    <article class='service-card'>
                        <div class="service-card__intro">
                            <span class="service-card__icon" aria-hidden="true">
                                <svg viewBox="0 0 32 32" fill="none">
                                <?php switch ($service['icon_key'] ?: $service['slug']): case 'landing': ?>
                                    <rect x="4" y="5" width="24" height="22" rx="2"/><path d="M4 11h24M8 8h1m3 0h1"/>
                                <?php break; case 'shop': ?>
                                    <path d="M3 5h4l4 17h14l4-12H9"/><circle cx="13" cy="27" r="1.5"/><circle cx="24" cy="27" r="1.5"/>
                                <?php break; case 'revision': ?>
                                    <path d="M19 5a8 8 0 0 0-9 10L3 23a4 4 0 0 0 6 6l8-8a8 8 0 0 0 10-10l-6 6-6-6 4-6Z"/>
                                <?php break; case 'ai': ?>
                                    <rect x="8" y="8" width="16" height="16" rx="4"/><path d="M12 3v5m8-5v5M12 24v5m8-5v5M3 12h5m-5 8h5m16-8h5m-5 8h5M12 16h8m-4-4v8"/>
                                <?php break; default: ?>
                                    <circle cx="7" cy="16" r="2"/><circle cx="16" cy="16" r="2"/><circle cx="25" cy="16" r="2"/>
                                <?php endswitch; ?>
                                </svg>
                            </span>
                            <div><h3><?= htmlspecialchars($service['name']) ?></h3><p class="service-card__description"><?= htmlspecialchars($service['description'] ?? '') ?></p></div>
                        </div>
                        <div class="service-card__bottom">
                            <?php if ($service['slug'] === 'other'): ?>
                            <div class="service-card__detail service-card__detail--combined"><span class="service-card__mini-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="M12 3a8 8 0 1 0 9 9M5 9h5a2 2 0 0 1 0 4H7m0-4v9m-2-3h6"/><circle cx="17" cy="7" r="5"/><path d="M17 4v3l2 1"/></svg></span><span><small>Цена и срок:</small>по договорённости</span></div>
                            <?php else: ?>
                            <div class="service-card__detail"><span class="service-card__mini-icon" aria-hidden="true">₽</span><span><small>Цена:</small>от <?= number_format((int) $service['price'], 0, '', ' ') ?> ₽</span></div>
                            <div class="service-card__detail"><span class="service-card__mini-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><circle cx="12" cy="12" r="8"/><path d="M12 7v5l3 2"/></svg></span><span><small>Срок:</small><?= htmlspecialchars($service['deadline'] ?: 'По договорённости') ?></span></div>
                            <?php endif; ?>
                            <a class="button service-button" href="tariffs.php#<?= htmlspecialchars($service['slug']) ?>" aria-label="Узнать подробнее: <?= htmlspecialchars($service['name']) ?>"><span class="service-button__desktop">Подробнее</span><span class="service-button__mobile">Узнать подробнее</span><span aria-hidden="true">↗</span></a>
                        </div>
                    </article>
                <?php endforeach; ?>
                <div class="studio-services__message"><h3>Не знаете, что выбрать?</h3><p>Поможем определить формат под вашу задачу.</p><a href="#application">Обсудить проект <span aria-hidden="true">↗</span></a></div>
            </div>
        </section>

        <!-- Временно скрыт блок «Автоматизация бизнеса». Для возвращения уберите обрамляющий HTML-комментарий.
        <section class="work-solutions" aria-labelledby="work-solutions-title">
            <div class="work-solutions__heading">
                <h2 id="work-solutions-title">Автоматизация <span>бизнеса</span></h2>
                <p>Меньше ручной работы — больше времени на главное. Подберём инструмент под ваши процессы.</p>
            </div>
            <div class="work-solutions__grid">
                <article class="work-solution-card">
                    <div class="work-solution-card__heading"><span class="service-card__icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="M13 3 5 14h6l-1 7 9-12h-6l1-6Z"/></svg></span><h3>Автоматизация задач</h3></div>
                    <p>Поможем сократить ручной ввод, собрать данные и настроить повторяющиеся процессы.</p>
                    <a class="work-solution-card__link" href="#application" data-lead-service="automation" aria-label="Обсудить: Автоматизация задач">Обсудить <span aria-hidden="true">↗</span></a>
                </article>
                <article class="work-solution-card">
                    <div class="work-solution-card__heading"><span class="service-card__icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><rect x="3" y="4" width="18" height="16" rx="3"/><path d="M3 9h18M9 9v11m5-7h3m-3 4h3"/></svg></span><h3>Таблицы и отчёты</h3></div>
                    <p>Приведём данные в порядок, настроим расчёты и понятные отчёты для ежедневной работы.</p>
                    <a class="work-solution-card__link" href="#application" data-lead-service="automation" aria-label="Обсудить: Таблицы и отчёты">Обсудить <span aria-hidden="true">↗</span></a>
                </article>
                <article class="work-solution-card">
                    <div class="work-solution-card__heading"><span class="service-card__icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><rect x="4" y="7" width="16" height="13" rx="4"/><path d="M12 3v4M2 12v4m20-4v4M9 16h6"/><circle cx="9" cy="12" r=".8"/><circle cx="15" cy="12" r=".8"/></svg></span><h3>Боты и заявки</h3></div>
                    <p>Создадим Telegram-бота или форму для обращений, уведомлений и типовых вопросов.</p>
                    <a class="work-solution-card__link" href="#application" data-lead-service="automation" aria-label="Обсудить: Боты и заявки">Обсудить <span aria-hidden="true">↗</span></a>
                </article>
                <article class="work-solution-card">
                    <div class="work-solution-card__heading"><span class="service-card__icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><rect x="3" y="4" width="18" height="16" rx="3"/><path d="M3 9h18M9 9v11m4-7h4m-4 4h4M6 6.5h.01"/></svg></span><h3>Внутренние инструменты</h3></div>
                    <p>Разработаем небольшую панель, каталог или личный кабинет для задач вашей команды.</p>
                    <a class="work-solution-card__link" href="#application" data-lead-service="automation" aria-label="Обсудить: Внутренние инструменты">Обсудить <span aria-hidden="true">↗</span></a>
                </article>
                <article class="work-solution-card">
                    <div class="work-solution-card__heading"><span class="service-card__icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><rect x="2" y="8" width="7" height="8" rx="2"/><rect x="15" y="8" width="7" height="8" rx="2"/><path d="M9 10h6m-6 4h6m-3-7 3 3-3 3"/></svg></span><h3>Связь между сервисами</h3></div>
                    <p>Поможем передавать данные между сайтом, таблицами и другими системами при наличии доступа.</p>
                    <a class="work-solution-card__link" href="#application" data-lead-service="automation" aria-label="Обсудить: Связь между сервисами">Обсудить <span aria-hidden="true">↗</span></a>
                </article>
                <article class="work-solutions__cta"><h3>Что отнимает ваше время?</h3><p>Расскажите о задаче — предложим решение и оценим объём работ.</p><a href="#application" data-lead-service="automation">Обсудить задачу</a></article>
            </div>
        </section>

        -->

        <!-- наши технологии -->

        <section class="technologies-section studio-stack" id="technologies" aria-labelledby="stack-title">

            <div class="studio-stack__circuit" aria-hidden="true">
                <svg viewBox="0 0 440 200" fill="none">
                    <g stroke="currentColor" stroke-width="1">
                        <path d="M184 70H135L100 35H25M184 90H110L80 60H0M184 110H90L60 140H10M184 130H140L95 185H30M250 70H290L335 20H420M250 90H320L350 60H440M250 110H300L345 155H430M250 130H275L320 195H405M204 55V30L180 5M230 55V15M205 145V180L180 200M230 145V200"/>
                        <rect x="179" y="53" width="78" height="96" rx="14"/>
                    </g>
                    <rect x="185" y="59" width="66" height="84" rx="11" fill="#242066" stroke="#8d7cff"/>
                    <path d="m208 86-12 15 12 15m20-30 12 15-12 15m-6-34-8 38" stroke="#c9bcff" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/>
                    <g fill="#9785ff"><circle cx="100" cy="35" r="3"/><circle cx="60" cy="140" r="3"/><circle cx="335" cy="20" r="3"/><circle cx="345" cy="155" r="3"/><circle cx="320" cy="90" r="3"/><circle cx="110" cy="90" r="3"/></g>
                </svg>
            </div>

            <div class="section-heading">

                <h2 id="stack-title">
                    Наш <span class="stack-title__desktop">технологический стек</span><span class="stack-title__mobile">стек технологий</span>
                </h2>

                <p>
                    Используем современные инструменты для создания
                    быстрых, удобных и масштабируемых проектов.
                </p>

            </div>


            <div class="technology-groups">


                <div class="technology-group">

                    <div class="studio-stack__intro">
                        <span class="studio-stack__icon" aria-hidden="true"><svg viewBox="0 0 32 32" fill="none"><rect x="3" y="5" width="26" height="18" rx="2"/><path d="M11 28h10M16 23v5M7 19h18"/></svg></span>
                        <div><h3>Frontend</h3><p>Современный и интерактивный интерфейс</p></div>
                    </div>

                    <div class="technology-list">

                        <span class="technology-item">HTML5</span>

                        <span class="technology-item">CSS3</span>

                        <span class="technology-item">JavaScript</span>

                        <span class="technology-item">React</span>

                        <span class="technology-item">TypeScript</span>

                    </div>

                </div>


                <div class="technology-group">

                    <div class="studio-stack__intro">
                        <span class="studio-stack__icon" aria-hidden="true"><svg viewBox="0 0 32 32" fill="none"><rect x="4" y="3" width="24" height="7" rx="2"/><rect x="4" y="13" width="24" height="7" rx="2"/><rect x="4" y="23" width="24" height="7" rx="2"/><path d="M8 6.5h2m3 0h1M8 16.5h2m3 0h1M8 26.5h2m3 0h1"/></svg></span>
                        <div><h3>Backend</h3><p>Надёжная серверная часть и работа с данными</p></div>
                    </div>

                    <div class="technology-list">

                        <span class="technology-item">PHP</span>

                        <span class="technology-item">Laravel</span>

                        <span class="technology-item">Python</span>

                        <span class="technology-item">Node.js</span>

                        <span class="technology-item">MySQL</span>

                    </div>

                </div>


                <div class="technology-group">

                    <div class="studio-stack__intro">
                        <span class="studio-stack__icon" aria-hidden="true"><svg viewBox="0 0 32 32" fill="none"><path d="M16 7c-1-6-9-4-9 1-5 0-6 7-3 9-3 5 1 10 5 9 2 5 7 3 7-1V7Zm0 0c1-6 9-4 9 1 5 0 6 7 3 9 3 5-1 10-5 9-2 5-7 3-7-1M7 8l3 3m-6 6h5m0 9v-5m16-14-3 4m6 5h-5m0 10v-5"/></svg></span>
                        <div><h3>AI и интеграции</h3><p>Искусственный интеллект и внешние сервисы</p></div>
                    </div>

                    <div class="technology-list">

                        <span class="technology-item">OpenAI API</span>

                        <span class="technology-item">GigaChat</span>

                        <span class="technology-item">Telegram API</span>

                        <span class="technology-item">AI-ассистенты</span>

                    </div>

                </div>


            </div>

        </section>

        <!-- блок cms -->
        <script src="<?= vegaAssetUrl('technology-stack.js') ?>"></script>

        <div class="planet-panels">
        <div class="planet-panels__backdrop" aria-hidden="true"><canvas class="planet-panels__orb"></canvas></div>
        <section class="cms-section planet-panel">

            <div class="section-heading">

                <h2>
                    Работаем с <span class="cms-title__desktop">популярными CMS</span><span class="cms-title__mobile">CMS</span>
                </h2>

                <p>
                    Подбираем платформу под задачи проекта,
                    бюджет и дальнейшее развитие сайта.
                </p>

            </div>


            <div class="cms-grid">


                <article class="cms-card">

                    <div class="cms-logo">
                        <svg class="cms-logo__icon" viewBox="0 0 32 32" fill="none" aria-hidden="true">
                            <rect x="4.5" y="5" width="23" height="22" rx="4"/>
                            <path d="M4.5 11.5h23M11.5 11.5V27M15.5 16h7.5M15.5 21h7.5"/>
                            <circle cx="8" cy="8.3" r="1" fill="currentColor" stroke="none"/>
                        </svg>
                    </div>

                    <h3>
                        WordPress
                    </h3>

                    <p>
                        Для корпоративных сайтов,
                        блогов и небольших проектов.
                    </p>

                </article>


                <article class="cms-card">

                    <div class="cms-logo">
                        <svg class="cms-logo__icon" viewBox="0 0 32 32" fill="none" aria-hidden="true">
                            <path d="M7 9.5 16 5l9 4.5-9 4.5-9-4.5Z"/>
                            <path d="m7 15 9 4.5 9-4.5M7 20.5 16 25l9-4.5"/>
                            <path d="M7 9.5v11M25 9.5v11"/>
                            <circle cx="16" cy="19.5" r="1.4" fill="currentColor" stroke="none"/>
                        </svg>
                    </div>

                    <h3>
                        1С-Битрикс
                    </h3>

                    <p>
                        Для интернет-магазинов,
                        каталогов и крупных бизнес-проектов.
                    </p>

                </article>


                <article class="cms-card">

                    <div class="cms-logo">
                        <svg class="cms-logo__icon" viewBox="0 0 32 32" fill="none" aria-hidden="true">
                            <rect x="5" y="5" width="22" height="6" rx="2"/>
                            <rect x="5" y="14" width="10" height="13" rx="2"/>
                            <rect x="18" y="14" width="9" height="5" rx="2"/>
                            <rect x="18" y="22" width="9" height="5" rx="2"/>
                        </svg>
                    </div>

                    <h3>
                        Tilda
                    </h3>

                    <p>
                        Для быстрых лендингов,
                        презентационных сайтов и тестирования идей.
                    </p>

                </article>


                <article class="cms-card">

                    <div class="cms-logo">
                        <svg class="cms-logo__icon" viewBox="0 0 32 32" fill="none" aria-hidden="true">
                            <rect x="4.5" y="5" width="23" height="22" rx="4"/>
                            <path d="M4.5 10.5h23M8 7.8h.1M11.5 7.8h.1"/>
                            <path d="M8 22c3.2-7.5 7.4-7.5 10.4-2.2 1.7 3 3.5 3.1 5.6-2.8"/>
                            <circle cx="8" cy="22" r="1.25" fill="currentColor" stroke="none"/>
                            <circle cx="24" cy="17" r="1.25" fill="currentColor" stroke="none"/>
                        </svg>
                    </div>

                    <h3>
                        Webflow
                    </h3>

                    <p>
                        Для современных сайтов
                        с необычным дизайном и анимациями.
                    </p>

                </article>


                <article class="cms-card">

                    <div class="cms-logo">
                        <svg class="cms-logo__icon" viewBox="0 0 32 32" fill="none" aria-hidden="true">
                            <path d="m11.5 8-7 8 7 8M20.5 8l7 8-7 8M18.5 5 13.5 27"/>
                        </svg>
                    </div>

                    <h3>
                        Собственная разработка
                    </h3>

                    <p>
                        Создаём проекты без CMS,
                        когда требуется индивидуальная логика.
                    </p>

                </article>


                <article class="cms-card">

                    <div class="cms-logo">
                        <svg class="cms-logo__icon" viewBox="0 0 32 32" fill="none" aria-hidden="true">
                            <rect x="5.5" y="8.5" width="21" height="17" rx="5"/>
                            <path d="M16 5v3.5"/>
                            <circle cx="16" cy="4.5" r="1.25" fill="currentColor" stroke="none"/>
                            <circle cx="12" cy="16" r="1.5" fill="currentColor" stroke="none"/>
                            <circle cx="20" cy="16" r="1.5" fill="currentColor" stroke="none"/>
                            <path d="M11.5 21c2.6 1.8 6.4 1.8 9 0"/>
                        </svg>
                    </div>

                    <h3>
                        AI-интеграции
                    </h3>

                    <p>
                        Добавляем AI-ассистентов,
                        чат-ботов и автоматизацию.
                    </p>

                </article>


            </div>

        </section>

        <script src="<?= vegaAssetUrl('cms-picker.js') ?>"></script>

        <!-- наши проекты -->
        <section class="projects-section planet-panel" id="projects" aria-labelledby="projects-title">
          <div class="section-heading"><h2 id="projects-title">Наши <span>проекты</span></h2></div>
          <div class="projects-grid portfolio-grid">
            <article class="project-card portfolio-card"><a class="portfolio-image" href="portfolio/apex-detailing/index.html" aria-label="Открыть демосайт APEX DETAILING"><img src="portfolio/apex-detailing/assets/images/hero-kia-clean.webp" alt="Автомобиль на тёмном фоне — первый экран APEX DETAILING" loading="lazy"></a><div class="project-content"><span class="project-type">ДЕТЕЙЛИНГ · ДЕМО</span><h3>APEX DETAILING</h3><p>Сайт детейлинг-студии с подбором автомобиля, калькулятором услуг и демоформой записи.</p><div class="project-tags"><span>Интерактив</span><span>Адаптивный дизайн</span></div><a class="portfolio-link" href="portfolio/apex-detailing/index.html">Открыть <span aria-hidden="true">↗</span></a></div></article>
            <article class="project-card portfolio-card"><a class="portfolio-image" href="portfolio/ramen-404/index.html" aria-label="Открыть демосайт раменной"><img src="portfolio/ramen-404/assets/images/street.webp" alt="Вход в раменную на вечерней улице" loading="lazy"></a><div class="project-content"><span class="project-type">РАМЕННАЯ · ДЕМО</span><h3>Раменная</h3><p>Сайт раменной с интерактивным меню, конструктором рамена, галереей и картой.</p><div class="project-tags"><span>Интерактив</span><span>Анимация</span></div><a class="portfolio-link" href="portfolio/ramen-404/index.html">Открыть <span aria-hidden="true">↗</span></a></div></article>
            <article class="project-card portfolio-card">
              <a class="portfolio-image" href="portfolio/tiho/index.html" aria-label="Открыть демосайт ТИХО">
                <img src="portfolio/tiho/assets/stars.webp" alt="Вязаные подушки-звёзды в тёплом домашнем интерьере — изделия ТИХО" loading="lazy">
              </a>
              <div class="project-content">
                <span class="project-type">МАСТЕРСКАЯ · ДЕМО</span>
                <h3>ТИХО</h3>
                <p>Сайт мастерской вязаных изделий с каталогом, фильтрами, избранным и подбором оттенков.</p>
                <div class="project-tags"><span>Интерактивный каталог</span><span>Адаптивный дизайн</span></div>
                <a class="portfolio-link" href="portfolio/tiho/index.html">Открыть <span aria-hidden="true">↗</span></a>
              </div>
            </article>
          </div>
        </section>
        <script src="<?= vegaAssetUrl('projects-carousel.js') ?>"></script>
        </div>
        <!-- контакты -->

        <section
            class="contact-section"
            id="application">

            <div class="contact-alien" data-contact-alien aria-hidden="true">
                <img class="contact-alien__fallback" src="<?= vegaAssetUrl('assets/alien/cursor-video/library/legs-poster.png') ?>" alt="" width="300" height="400" loading="lazy">
                <canvas class="contact-alien__canvas" width="300" height="400" hidden></canvas>
            </div>

            <div class="contact-info">



                <h2>
                    <span class="contact-mobile-only">Обсудим ваш проект</span><span class="contact-desktop-only">Есть идея проекта?</span>
                </h2>

                <p class="contact-description"><span class="contact-mobile-only">Расскажите о задаче — обсудим решение и предварительную стоимость.</span><span class="contact-desktop-only">Расскажите нам о своей задаче. Мы обсудим проект, предложим подходящее решение и предварительно оценим стоимость.</span></p>


                <div class="contact-items"><div class="contact-item contact-mobile-only"><span class="contact-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="m7 3 3 5-2 2c1 3 3 5 6 6l2-2 5 3-1 4C10 22 2 14 3 4Z"/></svg></span><div><span>Телефон</span><strong><a href="tel:+79381163164">+7 (938) 116-31-64</a></strong></div></div>

                    <div class="contact-item">

                        <span class="contact-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><rect x="3" y="5" width="18" height="14" rx="3"/><path d="m4 7 8 6 8-6"/></svg><span class="contact-desktop-only">@</span></span>

                        <div>

                            <span>
                                Email
                            </span>

                            <strong>
                                <a href="mailto:Ve9a.Studio@yandex.ru">Ve9a.Studio@yandex.ru</a>
                            </strong>

                        </div>

                    </div>


                    <div class="contact-item contact-telegram-desktop">
                        <span class="contact-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="m21 3-4 18-6-5-3 3 1-6 8-7-11 6-4-2Z"/></svg></span>
                        <div><span>Telegram</span><strong><a href="https://t.me/Ve9aStudio" target="_blank" rel="noopener noreferrer">Написать в Telegram</a></strong></div>
                    </div>

                    <div class="contact-item">

                        <span class="contact-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="M20 11.5a8 8 0 0 1-8 8 9 9 0 0 1-3.5-.7L4 20l1.2-4.5A9 9 0 0 1 4 11.5a8 8 0 0 1 16 0Z"/></svg><span class="contact-desktop-only">MAX</span></span>

                        <div><span>MAX</span><strong><a href="https://max.ru/u/f9LHodD0cOLkwForbNf0t6vfy3uBvEJ8IpL_G9d5WP1wb0eWrrSpmq0D_0Y" target="_blank" rel="noopener noreferrer">Написать в MAX</a></strong></div>

                    </div>

                    <!-- Старые контакты Telegram и ВКонтакте временно скрыты.
                    <div class="contact-item">

                        <span class="contact-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path fill="currentColor" stroke="none" d="M21 3 17.6 21l-6.1-4.6-3.2 3 .5-5.7L18 6.5 6.6 12 2 10.5Z"/></svg><span class="contact-desktop-only">TG</span></span>

                        <div>

                            <span>
                                Telegram
                            </span>

                            <strong>
                                @vegastudio
                            </strong>

                        </div>

                    </div>


                    <div class="contact-item">

                        <span class="contact-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path fill="currentColor" stroke="none" d="M2 5h4c.3 4.8 2.4 7 4 7.5V5h4v4.3c1.7-.2 3.5-2.3 4.1-4.3H22c-.5 2.8-2.6 5.1-4 6 1.5.8 4 3 4.8 7H18c-.8-2.5-2.5-4.4-4-4.7V18h-1C5.8 18 2.5 13.2 2 5Z"/></svg><span class="contact-desktop-only">VK</span></span>

                        <div>

                            <span>
                                ВКонтакте
                            </span>

                            <strong>
                                Vega Studio
                            </strong>

                        </div>

                    </div>

                    -->
                </div>




            </div>

            <!-- заявка -->

            <div class="contact-form-wrapper"><h3 class="contact-desktop-only">Оставить заявку</h3>




                <form method="post" data-single-submit>
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($homeCsrf, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="request_token" value="<?= htmlspecialchars($_SESSION['home_lead_request_token'], ENT_QUOTES, 'UTF-8') ?>">
                        <div class="form-spam-trap" aria-hidden="true"><label>Сайт <input type="text" name="contact_website" tabindex="-1" autocomplete="off"></label></div>

                    <div class="form-group">

                        <label for="customer_name">
                            Ваше имя
                        </label>

                        <input
                            type="text"
                            id="customer_name"
                            name="customer_name"
                            placeholder="Как к вам обращаться?"
                            value="<?= htmlspecialchars($customerName) ?>">

                    </div>

                    <div class="form-group">

                        <label for="customer_phone">
                            Номер телефона
                        </label>

                        <input
                            type="tel"
                            id="customer_phone"
                            name="customer_phone"
                            placeholder="+7 (___) ___-__-__"
                            autocomplete="tel"
                            value="<?= htmlspecialchars($customerPhone) ?>"
                            required>

                    </div>




                    <div class="form-group">

                        <label for="project_type">
                            Что вас интересует?
                        </label>

                        <select
                            id="project_type"
                            name="project_type"
                            aria-describedby="project-details-help">

                            <option value="">
                                Выберите услугу
                            </option>


                            <?php foreach ($services as $service): ?>

                                <option
                                    value="<?= (int) $service['id'] ?>"
                                    <?= $projectType === (string) $service['id'] ? 'selected' : '' ?>>

                                    <?= htmlspecialchars($service['name']) ?>

                                </option>

                            <?php endforeach; ?>

                            <?php foreach (OrderService::LEAD_TOPICS as $topic => $label): ?>
                                <option value="<?= htmlspecialchars($topic, ENT_QUOTES, 'UTF-8') ?>" <?= $projectType === $topic ? 'selected' : '' ?>><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></option>
                            <?php endforeach; ?>

                        </select>

                    </div>


                    <div class="form-group">

                        <label for="project_theme">
                            Расскажите о проекте
                        </label>

                        <textarea
                            id="project_theme"
                            name="project_theme"
                            placeholder="Например: нужен лендинг для строительной компании..."
                            aria-describedby="project-details-help"><?= htmlspecialchars($projectTheme) ?></textarea>
                        <small id="project-details-help">Выберите услугу или расскажите о проекте — достаточно одного поля.</small>

                    </div>

                    <div class="form-group">
                        <label for="home_project_urgency">Как быстро нужен проект?</label>
                        <select id="home_project_urgency" name="project_urgency">
                            <option value="standard" <?= $projectUrgency === 'standard' ? 'selected' : '' ?>>Обычные сроки</option>
                            <option value="urgent" <?= $projectUrgency === 'urgent' ? 'selected' : '' ?>>Срочно</option>
                            <option value="discuss" <?= $projectUrgency === 'discuss' ? 'selected' : '' ?>>Обсудим сроки</option>
                        </select>
                        <small>Возможную доплату за срочность согласуем после обсуждения.</small>
                    </div>

                    <fieldset class="contact-preferences" hidden disabled>
                        <legend>Как с вами удобнее связаться?</legend>
                        <div class="contact-methods">
                            <label class="contact-method"><input type="radio" name="contact_method" value="telegram" <?= $contactMethod === 'telegram' ? 'checked' : '' ?>><span><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m21 3-4 18-6-5-3 3 1-6 8-7-11 6-4-2Z"/></svg>Telegram</span></label>
                            <label class="contact-method"><input type="radio" name="contact_method" value="max" <?= $contactMethod === 'max' ? 'checked' : '' ?>><span><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M20 11.5a8 8 0 0 1-8 8 9 9 0 0 1-3.5-.7L4 20l1.2-4.5A9 9 0 0 1 4 11.5a8 8 0 0 1 16 0Z"/></svg>MAX</span></label>
                            <label class="contact-method"><input type="radio" name="contact_method" value="phone" <?= !in_array($contactMethod, ['max', 'telegram'], true) ? 'checked' : '' ?>><span><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m7 3 3 5-2 2c1 3 3 5 6 6l2-2 5 3-1 4C10 22 2 14 3 4Z"/></svg><span class="contact-phone-label-desktop">По телефону</span><span class="contact-phone-label-mobile">Телефон</span></span></label>
                        </div>
                        <div class="contact-telegram-field" aria-hidden="true">
                            <div><div class="form-group">
                                <label for="home_telegram_username">Имя пользователя в Telegram</label>
                                <input type="text" id="home_telegram_username" name="telegram_username" placeholder="@Имя пользователя" autocomplete="off" autocapitalize="none" spellcheck="false" aria-describedby="home-telegram-help" maxlength="33" value="<?= appEscape($telegramUsername) ?>" disabled>
                                <small id="home-telegram-help"><em>Имя пользователя можно найти в профиле Telegram</em></small>
                            </div></div>
                        </div>
                    </fieldset>

                    <div class="form-consent">
                        <input type="checkbox" id="home_spaceweb_consent" name="spaceweb_consent" value="1" required>
                        <label for="home_spaceweb_consent"><?= str_replace('согласие', '<a href="consent.php" target="_blank" rel="noopener noreferrer">согласие</a>', appEscape(ConsentService::CHECKBOX_TEXT)) ?> <a href="privacy.php" target="_blank" rel="noopener noreferrer">Политика обработки персональных данных</a>.</label>
                    </div>

                    <button
                        type="submit"
                        class="contact-submit">
                        Отправить заявку
                    </button>
                    <button type="button" class="contact-submit contact-next" hidden>Продолжить <span aria-hidden="true">→</span></button><p class="contact-free-note">Обсуждение проекта бесплатно</p>

                </form>


                <?php if (!empty($errors)): ?>

                    <div class="errors">

                        <ul>

                            <?php foreach ($errors as $error): ?>

                                <li>
                                    <?= htmlspecialchars($error) ?>
                                </li>

                            <?php endforeach; ?>

                        </ul>

                    </div>

                <?php endif; ?>


                <?php if (
                    $successOrderId !== null
                ): ?>

                    <div class="success">

                        Спасибо,
                        <?= htmlspecialchars($customerName) ?>!

                        Заявка №<?= (int) $successOrderId ?> отправлена. Мы свяжемся с вами.

                    </div>

                <?php endif; ?>


            </div>

        </section>
        <section class="contact-links-section" id="contact-links" aria-labelledby="contact-links-heading">
            <h2 id="contact-links-heading">Связаться <span>с нами</span></h2>
            <p class="contact-links-description">Остались вопросы? Выберите удобный способ связи</p>
        </section>
    </main>

    <?php renderFooter(); ?>
<script src="<?= vegaAssetUrl('service-select.js') ?>"></script>
<script src="<?= vegaAssetUrl('contact-wizard.js') ?>"></script>

<script src="<?= vegaAssetUrl('cursor-stars.js') ?>"></script>
<script src="<?= vegaAssetUrl('planet-panels.js') ?>"></script>
<script src="<?= vegaAssetUrl('sphere-code-loop.js') ?>"></script>
<script src="<?= vegaAssetUrl('assets/alien/idle-manifest.js') ?>" defer></script>
<script src="<?= vegaAssetUrl('contact-alien-idle.js') ?>" defer></script>
    <script src="<?= vegaAssetUrl('assets/js/single-submit.js') ?>" defer></script>
</body>

</html>

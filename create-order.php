<?php

declare(strict_types=1);

require_once __DIR__ . '/bd.php';
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/services/ServiceCatalog.php';
require_once __DIR__ . '/services/TariffPresentation.php';
$catalog = new ServiceCatalog($pdo);
$browserTariffs = $catalog->browserTariffs();
$checkoutServiceIcons = [];
foreach ($catalog->tariffs() as $catalogTariff) {
    $checkoutServiceIcons[(string) $catalogTariff['id']] = tariffIcon($catalogTariff['service_slug']);
}
require_once __DIR__ . '/services/OrderService.php';
require_once __DIR__ . '/services/SupportRelay.php';

appStartSession();

$csrfToken = appCsrfToken('order_csrf');
if (empty($_SESSION['order_request_token'])) {
    $_SESSION['order_request_token'] = bin2hex(random_bytes(32));
}

$title = 'Оформление заявки | Vega Studio';
$errors = [];
$successOrderId = null;
$customerName = trim(is_string($_POST['customer_name'] ?? null) ? $_POST['customer_name'] : '');
$customerPhone = trim(is_string($_POST['customer_phone'] ?? null) ? $_POST['customer_phone'] : '');
$projectComment = trim(is_string($_POST['project_comment'] ?? null) ? $_POST['project_comment'] : '');
$projectUrgency = is_string($_POST['project_urgency'] ?? null) ? $_POST['project_urgency'] : 'standard';
$spacewebConsent = ConsentService::hostingChoice($_POST);

function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!appSpamTrapValid($_POST)) {
        http_response_code(422);
        exit('Не удалось отправить заявку.');
    }
    foreach (['customer_name', 'customer_phone', 'project_comment', 'project_urgency', 'cart_json'] as $field) {
        if (isset($_POST[$field]) && !is_string($_POST[$field])) $errors[] = 'Проверьте данные формы.';
    }
    if (!appCsrfValid('order_csrf', is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : null)) {
        $errors[] = 'Срок действия формы истёк. Обновите страницу и повторите отправку.';
    }
    $urgencyLabels = ['standard' => 'Обычные сроки', 'urgent' => 'Срочно', 'discuss' => 'Сроки обсудим'];
    if (!isset($urgencyLabels[$projectUrgency])) $errors[] = 'Выберите срок выполнения из списка.';
    $customerInput = ['customer_name' => $customerName, 'customer_phone' => $customerPhone, 'project_comment' => $projectComment];
    if (isset($urgencyLabels[$projectUrgency])) $customerInput['project_comment'] = trim($projectComment . "\nСроки: " . $urgencyLabels[$projectUrgency]);
    [$customerErrors, $customer] = OrderService::validateCustomer($customerInput);
    $errors = array_merge($errors, $customerErrors);

    if (!$spacewebConsent) {
        $errors[] = 'Подтвердите согласие на передачу данных SpaceWeb для обработки и хранения.';
    }

    $cart = json_decode(
        is_string($_POST['cart_json'] ?? null) ? $_POST['cart_json'] : '',
        true
    );

    if (!is_array($cart) || $cart === []) {
        $errors[] = 'Корзина пуста.';
        $cart = [];
    } elseif (count($cart) > OrderService::MAX_ITEMS) {
        $errors[] = 'В одном заказе можно оформить не более ' . OrderService::MAX_ITEMS . ' тарифов.';
        $cart = [];
    }

    $tariffIds = [];

    foreach ($cart as $item) {
        if (!is_array($item)) {
            $errors[] = 'В корзине найден некорректный тариф.';
            continue;
        }
        $tariffId = filter_var(
            $item['tariff_id'] ?? $item['id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        if ($tariffId === false) {
            $errors[] = 'В корзине найден некорректный тариф.';
            continue;
        }

        $tariffIds[] = (int) $tariffId;
    }

    $tariffIds = array_values(array_unique($tariffIds));

    if ($errors === [] && $tariffIds === []) {
        $errors[] = 'Не удалось определить тарифы заказа.';
    }
    $requestToken = is_string($_POST['request_token'] ?? null) ? $_POST['request_token'] : '';
    if (!OrderService::validRequestToken($requestToken) || !hash_equals($_SESSION['order_request_token'], $requestToken)) {
        $errors[] = 'Форма устарела. Обновите страницу и повторите отправку.';
    }

    if ($errors === []) {
        if (!appPersistentRateLimit($pdo, 'order:' . appClientIp(), 6, 600)) {
            $errors[] = 'Слишком много заявок с этого адреса. Попробуйте позже.';
        }
    }
    if ($errors === []) {
        try {
            $consent = ConsentService::evidence('website_cart', $requestToken);
            $result = (new OrderService($pdo))->createCartOrder($customer, $tariffIds, $requestToken, $consent);
            $successOrderId = $result['id'];
            appRotateCsrf('order_csrf');
            $_SESSION['order_request_token'] = bin2hex(random_bytes(32));

            if ($result['created'] && !supportNotifyWebsiteOrder()) {
                appLog('Website order notification was not delivered');
            }

        } catch (DomainException $error) {
            $errors[] = $error->getMessage();
        } catch (Throwable $error) {
            appLog('Order create failed', ['type' => get_class($error)]);
            $errors[] = 'Не удалось сохранить заказ. Попробуйте ещё раз.';
        }
    }
}

?>
<!DOCTYPE html>
<html lang="ru">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($title) ?></title>
    <link rel="stylesheet" href="<?= vegaAssetUrl('styles.css') ?>">
    <link rel="stylesheet" href="<?= vegaAssetUrl('checkout-mobile.css') ?>">

    <script src="<?= vegaAssetUrl('assets/vendor/gsap.min.js') ?>" defer></script>
    <script src="<?= vegaAssetUrl('assets/vendor/ScrollTrigger.min.js') ?>" defer></script>
    <script src="<?= vegaAssetUrl('assets/vendor/lenis.min.js') ?>" defer></script>
    <script src="<?= vegaAssetUrl('assets/vendor/motion.js') ?>" defer></script>
    <script src="<?= vegaAssetUrl('animation-runtime.js') ?>" defer></script>

    <link rel="icon" type="image/png" sizes="32x32" href="<?= vegaAssetUrl('assets/images/favicon-32x32.png') ?>">
    <link rel="icon" type="image/png" sizes="16x16" href="<?= vegaAssetUrl('assets/images/favicon-16x16.png') ?>">
    <link rel="apple-touch-icon" href="<?= vegaAssetUrl('assets/images/favicon-512.png') ?>">
</head>

<body>

    <?php renderHeader(); ?>

    <main class="cart-page checkout-page checkout-page--application">
        <a href="cart.php" class="checkout-return"><span aria-hidden="true">←</span>Вернуться в корзину</a>
        <div class="cart-page-title">
            <h1>Оформление заявки</h1>
            <p>Оставьте контакты, и мы свяжемся с вами.</p>
        </div>

        <div class="cart-page-layout">
            <section class="cart-products">
                <div class="cart-products-header">
                    <h2>Выбранные услуги</h2>
                    <span id="checkoutItemsCount" aria-live="polite"></span>
                    <p>Стоимость согласуем после обсуждения задачи.</p>
                </div>
                <div id="orderItems"></div>
                <div id="emptyOrder" class="cart-page-empty">
                    <div class="checkout-empty-desktop">
                        <div class="empty-cart-icon" aria-hidden="true">🛒</div>
                        <h3>Корзина пока пуста</h3>
                        <p>Перейдите к тарифам и выберите необходимые услуги.</p>
                        <a href="tariffs.php" class="continue-shopping-button">Перейти к тарифам</a>
                    </div>
                    <div class="checkout-empty-mobile">
                        <div class="empty-cart-icon" aria-hidden="true"><svg viewBox="0 0 32 32" fill="none"><path d="M4 6h4l4 15h13l3-11H9"/><circle cx="14" cy="26" r="1.5"/><circle cx="24" cy="26" r="1.5"/></svg></div>
                        <h3>Начнём с вашей задачи</h3>
                        <p>Выберите услугу — она появится здесь для оформления заявки.</p>
                        <a href="tariffs.php" class="continue-shopping-button">Выбрать услугу</a>
                    </div>
                </div>
                <a href="cart.php" class="checkout-edit">Изменить выбор →</a>
                <div class="checkout-sky" aria-hidden="false">
                    <div class="cart-vega-constellation" tabindex="0" role="img" aria-label="Созвездие Лиры" aria-describedby="vega-nebula-note"></div>
                </div>
            </section>

            <section class="cart-summary contact-form-wrapper">
                <h2><span class="checkout-title-desktop">Обсудим ваш проект</span><span class="checkout-title-mobile">Как с вами связаться?</span></h2>

                <?php if ($errors !== []): ?>
                    <div class="errors">
                        <ul>
                            <?php foreach ($errors as $error): ?>
                                <li><?= e($error) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>

                <?php if ($successOrderId !== null): ?>
                    <div class="success">
                        Заявка №<?= $successOrderId ?> сохранена. Мы свяжемся с вами.
                    </div>
                    <a href="tariffs.php" class="cart-back-button">Вернуться к тарифам</a>
                <?php else: ?>
                    <form method="post" id="orderForm" data-single-submit>
                        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                        <input type="hidden" name="request_token" value="<?= e($_SESSION['order_request_token']) ?>">
                        <div class="form-spam-trap" aria-hidden="true"><label>Сайт <input type="text" name="contact_website" tabindex="-1" autocomplete="off"></label></div>
                        <input type="hidden" name="cart_json" id="cartJson">

                        <div class="form-group">
                            <label for="customer_name">Имя</label>
                            <input type="text" id="customer_name" name="customer_name" autocomplete="name" placeholder="Как к вам обращаться?" value="<?= e($customerName) ?>" minlength="2" maxlength="150" required>
                        </div>

                        <div class="form-group">
                            <label for="customer_phone">Телефон</label>
                            <input type="tel" id="customer_phone" name="customer_phone" autocomplete="tel" placeholder="+7 (___) ___-__-__" value="<?= e($customerPhone) ?>" maxlength="30" required>
                        </div>



                        <div class="form-group checkout-comment">
                            <label for="project_comment">Комментарий</label>
                            <textarea id="project_comment" name="project_comment" placeholder="Расскажите о задаче и пожеланиях" maxlength="1000"><?= e($projectComment) ?></textarea>
                        </div>

                        <div class="form-group">
                            <label for="project_urgency">Как быстро нужен проект?</label>
                            <select id="project_urgency" name="project_urgency">
                                <option value="standard" <?= $projectUrgency === 'standard' ? 'selected' : '' ?>>Обычные сроки</option>
                                <option value="urgent" <?= $projectUrgency === 'urgent' ? 'selected' : '' ?>>Срочно</option>
                                <option value="discuss" <?= $projectUrgency === 'discuss' ? 'selected' : '' ?>>Обсудим сроки</option>
                            </select>
                            <small>Если задача срочная, возможную доплату согласуем после обсуждения.</small>
                        </div>

                        <label class="form-consent">
                            <input type="checkbox" name="spaceweb_consent" value="1" required>
                            <span><?= str_replace('согласие', '<a href="consent.php" target="_blank" rel="noopener noreferrer">согласие</a>', e(ConsentService::CHECKBOX_TEXT)) ?> <a href="privacy.php" target="_blank" rel="noopener noreferrer">Политика обработки персональных данных</a>.</span>
                        </label>

                        <button type="submit" class="contact-submit">Отправить заявку</button><p class="checkout-free-note">Обсуждение проекта бесплатно</p>
                    </form>
                <?php endif; ?>
            </section>
        </div>
    </main>

    <?php renderFooter(); ?>
    <div class="cart-vega-nebula" id="vega-nebula-note" role="tooltip" aria-hidden="true">Созвездие Лиры — дом Веги, одной из самых ярких звёзд ночного неба.</div>
    <svg class="cart-vega-pointer" aria-hidden="true"><path class="cart-vega-pointer__curve"/><path class="cart-vega-pointer__head"/></svg>

    <script>window.VEGA_TARIFFS = <?= json_encode($browserTariffs, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
    <script src="<?= vegaAssetUrl('assets/js/service-cart.js') ?>"></script>
    <script>
        const orderForm = document.getElementById('orderForm');
        let cart = window.VegaCart.read();
        const orderItems = document.getElementById('orderItems');
        const emptyOrder = document.getElementById('emptyOrder');
        const checkoutItemsCount = document.getElementById('checkoutItemsCount');
        const checkoutServiceIcons = <?= json_encode($checkoutServiceIcons, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const checkoutFallbackIcon = <?= json_encode(tariffIcon('other'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

        // Keep the desktop field and its contents, but do not submit it on mobile.
        if (orderForm) {
            const comment = document.getElementById('project_comment');
            const originallyDisabled = comment.disabled;
            const mobileCheckout = matchMedia('(max-width: 600px)');
            const syncComment = () => { comment.disabled = originallyDisabled || mobileCheckout.matches; };
            mobileCheckout.addEventListener('change', syncComment);
            window.addEventListener('pageshow', syncComment);
            syncComment();
        }

        function tariffName(item) {
            return item.tariff ?? item.name ?? '';
        }

        function updateCheckoutCart() {
            cart = window.VegaCart.read();
        if (orderForm) {
            document.getElementById('cartJson').value = JSON.stringify(cart.map(item => ({tariff_id: item.tariff_id ?? item.id})));
            const comment = document.getElementById('project_comment');
            if (!comment.value.trim()) {
                let extras = {};
                try { extras = JSON.parse(localStorage.getItem('vegaServiceExtras') || '{}'); } catch (_) {}
                const allowed = ['Дополнительные страницы', 'Форма заявки', 'Онлайн-оплата', 'Интеграция с CRM', 'Чат или бот', 'Анимация'];
                const notes = [];
                if (extras && typeof extras === 'object' && !Array.isArray(extras)) {
                    cart.forEach(item => {
                        const service = String(item.service || '');
                        const choices = Array.isArray(extras[service]) ? allowed.filter(value => extras[service].includes(value)) : [];
                        if (choices.length) notes.push(service + ': ' + choices.join(', '));
                    });
                }
                if (notes.length) comment.value = 'Дополнительные возможности: ' + notes.join('; ') + '. Стоимость уточняется.';
            }
        }

        orderItems.replaceChildren();
        checkoutItemsCount.textContent = cart.length + ' шт.';
        emptyOrder.style.display = cart.length ? 'none' : 'block';
        if (cart.length > 0) {
            emptyOrder.style.display = 'none';

            cart.forEach(item => {
                const row = document.createElement('div');
                row.className = 'cart-product';
                const icon = document.createElement('span');
                icon.className = 'checkout-service-icon';
                icon.setAttribute('aria-hidden', 'true');
                const tariffId = String(item.tariff_id ?? item.id);
                icon.innerHTML = Object.prototype.hasOwnProperty.call(checkoutServiceIcons, tariffId)
                    ? checkoutServiceIcons[tariffId] : checkoutFallbackIcon;
                const info = document.createElement('div');
                info.className = 'cart-product-info';
                const service = document.createElement('span');
                service.className = 'cart-product-service';
                service.textContent = item.service ?? '';
                const name = document.createElement('h3');
                name.textContent = tariffName(item);
                info.append(service, name);
                row.append(icon, info);
                orderItems.appendChild(row);
            });
        }

        }
        window.addEventListener('vega:cart-changed', updateCheckoutCart);
        updateCheckoutCart();

        <?php if ($successOrderId !== null): ?>
            window.VegaCart.write([]);
            localStorage.removeItem('vegaServiceExtras');
            if (typeof updateHeaderCartCounter === 'function') {
                updateHeaderCartCounter();
            }
            if (orderItems) {
                orderItems.innerHTML = '';
            }
            if (emptyOrder) {
                emptyOrder.style.display = 'block';
            }
        <?php endif; ?>
    </script>
    <script src="<?= vegaAssetUrl('cursor-stars.js') ?>"></script>
    <script src="<?= vegaAssetUrl('assets/js/single-submit.js') ?>" defer></script>
</body>

</html>

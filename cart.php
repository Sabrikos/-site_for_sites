<?php

require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/bd.php';
require_once __DIR__ . '/services/ServiceCatalog.php';
require_once __DIR__ . '/services/TariffPresentation.php';
$catalog = new ServiceCatalog($pdo);
$browserTariffs = $catalog->browserTariffs();
// Presentation-only SVG map; cart contents and validation remain unchanged.
$cartServiceIcons = [];
foreach ($catalog->tariffs() as $catalogTariff) {
    $cartServiceIcons[(string) $catalogTariff['id']] = tariffIcon($catalogTariff['service_slug']);
}

$title = 'Корзина | Vega Studio';

?>

<!DOCTYPE html>
<html lang="ru">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0">

    <title>
        <?= htmlspecialchars($title) ?>
    </title>

    <link
        rel="stylesheet"
        href="<?= vegaAssetUrl('styles.css') ?>">
    <link rel="stylesheet" href="<?= vegaAssetUrl('cart-mobile.css') ?>">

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

    <!-- =========================================
     КОРЗИНА
========================================= -->

    <main class="cart-page cart-page--basket">


        <div class="cart-page-title">

            <h1>
                Корзина
            </h1>

            <p>
                Проверьте выбранные услуги перед оформлением заявки.
            </p>

        </div>



        <div class="cart-page-layout">

            <!-- =================================
             ВЫБРАННЫЕ УСЛУГИ
        ================================= -->

            <section class="cart-products">


                <div class="cart-products-header">

                    <h2>
                        Выбранные услуги
                    </h2>

                    <span id="cartItemsCount">
                        0 услуг
                    </span>

                </div>



                <div id="cartPageItems">

                    <!-- JavaScript добавит сюда товары -->

                </div>



                <div
                    class="cart-page-empty"
                    id="cartPageEmpty">

                    <div class="empty-cart-icon">
                        🛒
                    </div>

                    <h3>
                        Корзина пока пуста
                    </h3>

                    <p>
                        Перейдите к тарифам и выберите необходимые услуги.
                    </p>

                    <a
                        href="tariffs.php"
                        class="continue-shopping-button">
                        Перейти к тарифам
                    </a>

                </div>


            </section>



            <!-- =================================
             ИТОГ
        ================================= -->

            <aside class="cart-summary">
                <div class="cart-vega-constellation" tabindex="0" role="img" aria-label="Созвездие Лиры" aria-describedby="vega-nebula-note"></div>
                <div class="cart-canis-major" tabindex="0" role="img" aria-label="Созвездие Большого Пса, Сириус — самая яркая звезда" aria-describedby="canis-major-note"></div>

                <svg class="cart-vega-pointer" aria-hidden="true" focusable="false"><path class="cart-vega-pointer__curve"/><path class="cart-vega-pointer__head"/></svg>
                <div class="cart-vega-nebula" id="vega-nebula-note" role="tooltip" aria-hidden="true">Созвездие Лиры — дом Веги, одной из самых ярких звёзд ночного неба.</div>



                <h2>
                    Ваш заказ
                </h2>



                <div class="summary-row">

                    <span>
                        Количество услуг
                    </span>

                    <strong id="summaryCount">
                        0
                    </strong>

                </div>



                <div class="summary-divider"></div>



                <div class="summary-total">

                    <span>
                        Стоимость
                    </span>

                    <strong id="cartPageTotal">
                        Обсудим после заявки
                    </strong>

                </div>



                <a
                    href="create-order.php"
                    class="cart-order-button"
                    id="cartOrderButton">
                    Оформить заявку<span class="cart-order-arrow" aria-hidden="true">↗</span>
                </a>



                <a
                    href="tariffs.php"
                    class="cart-back-button">
                    <span class="cart-back-arrow" aria-hidden="true">←</span>Продолжить выбор
                </a>





            </aside>


        </div>


    </main>




    <?php renderFooter(); ?>

    <script>window.VEGA_TARIFFS = <?= json_encode($browserTariffs, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
    <script src="<?= vegaAssetUrl('assets/js/service-cart.js') ?>"></script>
    <script>
        const cartServiceIcons = <?= json_encode($cartServiceIcons, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
        const cartFallbackIcon = <?= json_encode(tariffIcon('other'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        let cart = window.VegaCart.read();

        window.addEventListener('vega:cart-changed', () => {
            cart = window.VegaCart.read();
            updateCartPage();
        });

        function getTariffId(item) {
            return String(item.tariff_id ?? item.id);
        }

        function getTariffName(item) {
            return item.tariff ?? item.name ?? '';
        }


        const cartPageItems =
            document.getElementById('cartPageItems');

        const cartPageEmpty =
            document.getElementById('cartPageEmpty');

        const cartPageTotal =
            document.getElementById('cartPageTotal');

        const cartCounter =
            document.getElementById('cartCounter');

        const cartItemsCount =
            document.getElementById('cartItemsCount');

        const summaryCount =
            document.getElementById('summaryCount');

        const cartOrderButton =
            document.getElementById('cartOrderButton');



        function formatPrice(price) {

            return new Intl.NumberFormat(
                'ru-RU'
            ).format(price) + ' ₽';

        }



        function saveCart() {

            window.VegaCart.write(cart);

        }



        function updateCartPage() {


            /*
                СЧЁТЧИК
            */

            cartCounter.textContent =
                cart.length;

            summaryCount.textContent =
                cart.length;

            cartItemsCount.textContent =
                cart.length + ' шт.';



            /*
                ПУСТАЯ КОРЗИНА
            */

            if (cart.length === 0) {

                cartPageItems.innerHTML = '';

                cartPageEmpty.style.display =
                    'flex';

                cartOrderButton.classList.add(
                    'disabled'
                );

            } else {

                cartPageEmpty.style.display =
                    'none';

                cartOrderButton.classList.remove(
                    'disabled'
                );

                cartPageItems.innerHTML = '';



                cart.forEach(item => {


                    const element =
                        document.createElement('div');


                    element.classList.add(
                        'cart-product'
                    );

                    const icon = document.createElement('span');
                    icon.className = 'cart-product-icon';
                    icon.setAttribute('aria-hidden', 'true');
                    // Only the server's fixed SVG set is inserted as markup.
                    icon.innerHTML = Object.prototype.hasOwnProperty.call(cartServiceIcons, getTariffId(item))
                        ? cartServiceIcons[getTariffId(item)] : cartFallbackIcon;

                    const info = document.createElement('div');
                    info.className = 'cart-product-info';

                    const service = document.createElement('span');
                    service.className = 'cart-product-service';
                    service.textContent = item.service || 'Услуга';

                    const title = document.createElement('h3');
                    title.textContent = getTariffName(item) || 'Тариф';

                    if (item.description) {
                        const description = document.createElement('p');
                        description.className = 'cart-product-description';
                        description.textContent = item.description;
                        info.append(service, title, description);
                    } else {
                        info.append(service, title);
                    }

                    const actions = document.createElement('div');
                    actions.className = 'cart-product-actions';

                    const removeButton = document.createElement('button');
                    removeButton.type = 'button';
                    removeButton.className = 'cart-product-remove';
                    removeButton.dataset.id = getTariffId(item);
                    const removeLabel = document.createElement('span');
                    removeLabel.className = 'cart-remove-label';
                    removeLabel.textContent = 'Удалить';
                    const removeIcon = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
                    removeIcon.setAttribute('viewBox', '0 0 24 24');
                    removeIcon.setAttribute('fill', 'none');
                    removeIcon.setAttribute('aria-hidden', 'true');
                    removeIcon.classList.add('cart-remove-icon');
                    removeIcon.innerHTML = '<path d="M4 6h16M9 6V3h6v3M6 6l1 15h10l1-15M10 10v7m4-7v7"/>';
                    removeButton.append(removeLabel, removeIcon);
                    removeButton.setAttribute('aria-label', `Удалить: ${item.service || 'Услуга'} — ${getTariffName(item) || 'Тариф'}`);

                    actions.append(removeButton);
                    element.append(icon, info, actions);


                    cartPageItems.appendChild(
                        element
                    );


                });

            }



            /*
                ОБЩАЯ ЦЕНА
            */

            cartPageTotal.textContent = 'Обсудим после заявки';



            /*
                УДАЛЕНИЕ ОДНОЙ УСЛУГИ
            */

            document
                .querySelectorAll(
                    '.cart-product-remove'
                )
                .forEach(button => {


                    button.addEventListener(
                        'click',
                        function() {


                            const id =
                                this.dataset.id;


                            cart =
                                cart.filter(

                                    item =>
                                    getTariffId(item) !== String(id)

                                );


                            saveCart();

                            updateCartPage();


                        }
                    );


                });

        }



        /*
            НЕ ДАЁМ ОФОРМЛЯТЬ
            ПУСТУЮ КОРЗИНУ
        */

        cartOrderButton.addEventListener(
            'click',
            function(event) {

                if (cart.length === 0) {

                    event.preventDefault();

                }

            }
        );



        window.addEventListener('storage', event => {
            if (event.key === 'webstartCart') {
                cart = VegaCart.load();
                updateCartPage();
            }
        });
        if (typeof updateHeaderCartCounter === 'function') updateHeaderCartCounter();
        updateCartPage();
    </script>


    <div class="cart-vega-nebula cart-canis-nebula" id="canis-major-note" role="tooltip" aria-hidden="true">Созвездие Большого Пса — в нём находится самая яркая звезда ночного неба — Сириус.</div>
    <svg class="cart-vega-pointer cart-canis-pointer" aria-hidden="true" focusable="false"><path class="cart-vega-pointer__curve"/><path class="cart-vega-pointer__head"/></svg>
    <script src="<?= vegaAssetUrl('cursor-stars.js') ?>"></script>
</body>

</html>

<!DOCTYPE html>
<html lang="ru" data-type="software">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="page-type" content="software">
    <meta name="site-kind" content="software">
    <meta name="theme-color" content="#f7f9f8">
    <title>Integration Hub — автоматизация передачи данных между сервисами</title>
    <meta name="description" content="Свяжите формы, CRM и мессенджеры в один процесс. Передавайте заявки, отправляйте уведомления и отслеживайте каждый шаг в Integration Hub.">
    <meta property="og:title" content="Integration Hub — из формы в CRM без копирования">
    <meta property="og:description" content="Соберите маршрут заявки в визуальном редакторе и проследите её путь от формы на сайте до уведомления менеджеру.">
    <meta property="og:type" content="website">
    <link rel="icon" href="{{ asset('hub-mark.svg') }}" type="image/svg+xml">
    @vite('resources/js/landing.js')
</head>
<body id="top">
@include('yandex-metrika')
<a class="skip-link" href="#main">Перейти к содержанию</a>
<svg class="symbols" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
    <defs>
        <g id="hub-glyph" fill="none" stroke="currentColor" stroke-width="2.55" stroke-linejoin="round" stroke-linecap="round">
            <path d="m3 8 9-5 9 5-9 5z M3 12l9 5 9-5 M3 16l9 5 9-5"/>
        </g>
        <g id="arrow-right" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M4 12h15m-6-6 6 6-6 6"/></g>
        <g id="arrow-out" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M6 18 18 6M6 6h12v12"/></g>
        <g id="icon-plane"><path fill="currentColor" d="M20.8 3.6 17.5 20c-.2 1-1 1.2-1.8.6l-5.1-3.8-2.5 2.4.5-5.2 9.3-8.3-11.4 7.1-4.2-1.3c-.9-.3-.9-.9.2-1.4l17-6.6c.8-.3 1.5-.1 1.3.1Z"/></g>
        <g id="icon-site" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="16" rx="2.5"/><path d="M3 9h18m-14 5h5"/></g>
        <g id="icon-crm" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round"><circle cx="12" cy="12" r="8.6"/><path d="M12 7v5l3 1.7"/></g>
        <g id="icon-http" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="m8 7-5 5 5 5m8-10 5 5-5 5m-3-14-2 18"/></g>
        <g id="icon-mcp" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="m3 14 8.5-8.5a3.3 3.3 0 0 1 4.7 4.7l-7 7m-3.5 0 9.6-9.6a3.3 3.3 0 1 1 4.7 4.7l-7 7 3 3"/></g>
    </defs>
</svg>
<header class="masthead nav">
    <div class="wrap header-inner">
        <a href="#top" class="brand" aria-label="Integration Hub — к началу страницы">
            <img src="{{ asset('hub-mark.svg') }}" width="35" height="35" alt="">
            <span>Integration <b>Hub</b></span>
        </a>
        <nav class="main-nav" aria-label="Разделы страницы">
            <a href="#demo">Пример процесса</a>
            <a href="#how">Как работает</a>
            <a href="#integrations">Интеграции</a>
            <a href="#tariffs">Тарифы</a>
        </nav>
        <a href="{{ route('login') }}" class="login">Войти <svg viewBox="0 0 24 24" aria-hidden="true"><use href="#arrow-out"/></svg></a>
    </div>
</header>
<main id="main">
    <section id="platform" class="hero" data-enter>
        <div class="wrap hero-grid">
            <div class="hero-copy">
                <p class="eyebrow"><span class="signal" aria-hidden="true"></span> Автоматизация процессов</p>
                <h1>Из формы в CRM<br><span>без копирования</span></h1>
                <p class="hero-description">Свяжите сервисы в визуальном редакторе. По каждой заявке с сайта Integration Hub создаст лид в CRM и отправит менеджеру сообщение в Telegram.</p>
                <div class="hero-actions">
                    <a class="button primary" href="{{ route('register') }}">Создать процесс <svg viewBox="0 0 24 24" aria-hidden="true"><use href="#arrow-right"/></svg></a>
                    <a class="text-link" href="#how">Как это работает <span aria-hidden="true">↓</span></a>
                </div>
            </div>
            <div class="demo app-frame" id="demo" data-visual>
                <div class="demo-head">
                    <div class="demo-name"><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#hub-glyph"/></svg> Маршрут заявки</div>
                    <span class="demo-tag">Демо</span>
                </div>
                <div class="demo-scene">
                    @include('landing-diagram')
                </div>
                <div class="demo-controls">
                    <span id="demo-status" role="status" aria-atomic="true">Пример обработки заявки</span>
                    <button type="button" id="demo-play" hidden>
                        <svg viewBox="0 0 16 16" width="13" height="13" fill="currentColor" aria-hidden="true"><path d="M3.5 2.5a.7.7 0 0 1 1-.6l8.5 5.5a.7.7 0 0 1 0 1.2l-8.5 5.5a.7.7 0 0 1-1-.6z"/></svg>
                        <span>Запустить пример</span>
                    </button>
                </div>
            </div>
        </div>
        <div class="wrap integration-row" id="integrations">
            <p class="integration-label" id="integration-label">Поддерживаемые <br>интеграции</p>
            <ul aria-labelledby="integration-label">
                <li><div class="integration-name bitrix">Битрикс<span>24</span><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#icon-crm"/></svg></div><small>Лиды и сделки</small></li>
                <li><div class="integration-name"><i class="telegram-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#icon-plane"/></svg></i>Telegram</div><small>Сообщения в чат</small></li>
                <li><div class="integration-name"><svg class="protocol-icon" viewBox="0 0 24 24" aria-hidden="true"><use href="#icon-http"/></svg>HTTP API</div><small>Подключение по API</small></li>
                <li><div class="integration-name"><svg class="protocol-icon" viewBox="0 0 24 24" aria-hidden="true"><use href="#icon-mcp"/></svg>MCP</div><small>Вызов инструментов</small></li>
            </ul>
        </div>
    </section>
    <section id="how" class="how">
        <div class="wrap">
            <p class="eyebrow"><span class="section-dash" aria-hidden="true"></span> Как работает платформа</p>
            <h2>От заявки до результата</h2>
            <div class="feature-grid">
                <article>
                    <div class="mini-visual mini-flow" aria-hidden="true">
                        <span class="mini-node"><svg viewBox="0 0 24 24"><use href="#icon-site"/></svg>Форма</span>
                        <span class="connector"></span>
                        <span class="mini-node selected"><svg viewBox="0 0 24 24"><use href="#icon-crm"/></svg>CRM</span>
                    </div>
                    <h3>Соберите маршрут</h3>
                    <p>Соедините блоки в редакторе. Укажите, куда передать заявку и при каком условии запускать следующий шаг.</p>
                </article>
                <article>
                    <div class="mini-visual mini-fields" aria-hidden="true">
                        <div><span>Форма</span><code>email</code><code>name</code></div>
                        <div class="field-arrows"><span>→</span><span>→</span></div>
                        <div><span>CRM</span><code>EMAIL</code><code>NAME</code></div>
                    </div>
                    <h3>Сопоставьте поля</h3>
                    <p>Выберите, куда записать имя, почту и другие данные. Проверьте результат на тестовой заявке до запуска.</p>
                </article>
                <article>
                    <div class="mini-visual mini-log" aria-hidden="true">
                        <div><span class="log-check">✓</span> Заявка получена</div>
                        <div><span class="log-check">✓</span> Лид создан</div>
                        <div><span class="log-check">✓</span> Сообщение отправлено</div>
                    </div>
                    <h3>Проверьте выполнение</h3>
                    <p>Откройте историю запусков. Если сервис вернул ошибку, в журнале видно, на каком шаге остановился процесс и почему.</p>
                </article>
            </div>
        </div>
    </section>
    <section id="tariffs" class="tariffs" aria-labelledby="tariffs-title">
        <div class="wrap">
            <div class="tariff-heading">
                <h2 id="tariffs-title">Тарифы</h2>
                @if($tariffs->isNotEmpty())
                    <a class="text-link" href="{{ route('billing.index') }}">Выбрать тариф <span aria-hidden="true">→</span></a>
                @endif
            </div>
            @if($tariffs->isEmpty())
                <p class="tariff-note">Сейчас нет тарифов в продаже.</p>
            @else
                <p class="tariff-note">Лимиты указаны на весь срок тарифа.</p>
                <div class="tariff-grid">
                    @foreach($tariffs as $tariff)
                        <article class="tariff-card">
                            <h3>{{ $tariff->name }}</h3>
                            <p class="tariff-price">
                                <strong>{{ number_format($tariff->price_minor / 100, $tariff->price_minor % 100 === 0 ? 0 : 2, ',', ' ') }} ₽</strong>
                                <span>за {{ $tariff->days }} {{ trans_choice('день|дня|дней', $tariff->days, [], 'ru') }}</span>
                            </p>
                            @if($tariff->isTrial())
                                <p class="tariff-trial">Один раз на аккаунт. <a class="text-link" href="{{ route('billing.index') }}#trial">Попробовать бесплатно →</a></p>
                            @endif
                            <dl>
                                <div><dt>Запуски</dt><dd>{{ number_format($tariff->run_limit, 0, ',', ' ') }}</dd></div>
                                <div><dt>Шаги</dt><dd>{{ number_format($tariff->step_limit, 0, ',', ' ') }}</dd></div>
                            </dl>
                        </article>
                    @endforeach
                </div>
            @endif
        </div>
    </section>
</main>
<footer class="closing">
    <div class="closing-band">
        <div class="wrap closing-inner">
            <div>
                <h2>Какую задачу вы повторяете вручную?</h2>
                <p>Начните с неё. Подключите сервис и соберите свой первый процесс.</p>
            </div>
            <a class="button primary" href="{{ route('register') }}">Создать процесс <svg viewBox="0 0 24 24" aria-hidden="true"><use href="#arrow-right"/></svg></a>
        </div>
    </div>
    <div class="wrap footer-inner">
        <a class="brand" href="#top"><img src="{{ asset('hub-mark.svg') }}" width="28" height="28" loading="lazy" alt=""><span>Integration <b>Hub</b></span></a>
        <a class="text-link" href="#top">Наверх <span aria-hidden="true">↑</span></a>
    </div>
</footer>
</body>
</html>

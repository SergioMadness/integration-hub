# Integration Hub

## Развёртывание в Docker

Запускайте команды из `ihub.local` в рабочем дереве с соседними репозиториями Integration Hub. Нужны Docker Engine с Linux-контейнерами, Docker Compose с BuildKit и Python 3.11+. Сборка берёт исходники модулей из рабочего дерева, версии сторонних библиотек из lock-файлов. Для PayCloud сборщик проверяет контрольные суммы архивов в кеше Composer. На чистой машине можно передать `COMPOSER_AUTH` как секрет сборки или указать в `IHUB_DEPENDENCY_MIRRORS` каталог с Git-зеркалами в формате `vendor/package.git`.

```shell
python -m pip install -r scripts/requirements-deployment.txt
python ihub validate
python ihub plan
python ihub up
python ihub status
```

По умолчанию сайт доступен на `http://localhost:8080`, редактор на `http://cp.localhost:8080`. В Windows те же команды принимает `.\ihub.cmd`.

Если веб-контейнер отвечает в WSL, а браузер Windows не открывает сайт, выполните `.\ihub.cmd windows-proxy` для запущенного проекта. Команда запускает фоновый прокси на локальном адресе Windows и проверяет ответ приложения. Адрес входа в редактор по умолчанию — `http://cp.localhost:8080/login`. Для этого режима нужны HTTP, привязка к `127.0.0.1` и Docker Compose с поддержкой `!override`.

После перезагрузки Windows запустите Docker Desktop. Если контейнеры уже работают, достаточно повторить `.\ihub.cmd windows-proxy`. Команда `.\ihub.cmd up` также поднимает прокси, а `.\ihub.cmd down` его останавливает. Для запросов из WSL используйте локальный порт сервиса `web` из вывода `.\ihub.cmd status`. Чтобы вернуть стандартную публикацию порта Docker, выполните `.\ihub.cmd windows-proxy --disable`.

В `deployment.yaml` значение `modules: all` включает все бизнес-модули. Можно указать список, например `[default-values, messenger]`. Ядро, хранилище, входной API и зависимости выбранных модулей подключаются автоматически. Пакет `integration-hub-interface` относится к другому веб-интерфейсу. Эту установку обслуживает редактор из `ihub.local`.

```yaml
modules: all
default_application: hub
services:
  integrations:
    modules: [messenger, default-values]
```

Чтобы перенести Telegram с сохранением базы, примените готовый пример из того же проекта. Команда `plan` покажет, какие операции сменят исполнителя.

```shell
python ihub plan -f deployment.split.yaml
python ihub up -f deployment.split.yaml
python ihub rollback
```

Каждое приложение получает свой PHP-образ. Внешние адреса обслуживает nginx. Монолит использует PostgreSQL для данных и очереди. При выделении сервиса добавляются RabbitMQ и обработчик его очереди. HTTP-модули получают отдельный PHP-FPM для входящих запросов. В конфигурации `cache: redis` включает Redis. Миграции и обновление каталога редактора выполняются один раз на установку перед запуском новой версии.

Буфер по умолчанию принимает события круглосуточно. Для ограничения по времени задайте `IHUB_BUFFER_INTERVAL`, например `09:30-21:00`. Для проверки доступности менеджеров в Bitrix укажите `IHUB_BUFFER_BITRIX_ENABLED=true`, `IHUB_BUFFER_BITRIX_URL`, `IHUB_BUFFER_BITRIX_HOOK` и список числовых идентификаторов через запятую в `IHUB_BUFFER_MANAGER_IDS`.

Параметры `bind` и `port` задают адрес публикации nginx. Параметр `url` задаёт публичный адрес Laravel. При размещении за внешним HTTPS-прокси направьте основной домен и его поддомен `cp` на nginx. Параметр `environment_file` задаёт файл с настройками Laravel и ключами внешних интеграций. Его можно указать для всей установки или отдельно для выбранного сервиса. Пути отсчитываются от YAML-файла.

Модуль `code` поднимает отдельный привилегированный контейнер Docker-in-Docker с TLS, отдельной сетью и пространствами имён пользователей. Он запускает одноразовые контейнеры Node.js и Python. Клиентский сертификат доступен исполнителю этого модуля. На хостах с запретом привилегированных контейнеров укажите список модулей без `code`.

Команда `down` останавливает установку и сохраняет тома. Параметр `--project` задаёт отдельную установку со своими томами и ключами. Сохраняйте `.ihub/<project>/` вместе с резервной копией PostgreSQL. В этом каталоге лежат ключ шифрования Laravel, пароли инфраструктуры и история релизов. При смене размещения инструмент останавливает приём запросов и дожидается обработки очередей. Команда `rollback` возвращает предыдущие образы и размещение модулей. Для отката миграций, несовместимых с предыдущим релизом, потребуется резервная копия базы.

## Установка приложения

Из корня этого приложения выполните `composer install --prefer-dist` на PHP 8.4+ с расширениями `curl`, `sockets` и `pdo_pgsql`, затем `npm ci` и `npm run build`. Для первоначальной настройки скопируйте `.env.example` в `.env`, задайте подключение к PostgreSQL, выполните `php artisan key:generate` и `php artisan migrate`. Для установки по SSH нужен доступ на чтение репозиториев `integration-hub-ai`, `integration-hub-code`, `integration-hub-connections`, `integration-hub-mcp`, `integration-hub-bitrix24` и `integration-hub-value-mapper` владельца `SergioMadness` на GitHub.

Каталог `packages/` содержит локальные сборки `integration-hub-amocrm`, `integration-hub-db`, `integration-hub-send-data`, `integration-hub-messenger` и `integration-hub-yandex-metrika`. Команда `composer workspace:refresh` пересобирает их из соседних каталогов (требуется Python 3.10+), получает обновления AI, Code, Connections и MCP из веток `develop` на GitHub и фиксирует версии в `composer.lock`. В релиз входят архивы, `packages/packages.json` и `composer.lock` из одной сборки.

GitHub Actions проверяет установку из чистого checkout, сборку редактора и тесты на PostgreSQL 16 с Docker-песочницей. Для этого задайте секрет `IHUB_PACKAGES_TOKEN` с правом чтения содержимого используемых приватных репозиториев. Локально тот же тест одновременной доставки запускается командой `php artisan test tests/Integration/ConcurrentWebhookTest.php` на отдельной тестовой базе PostgreSQL.

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework.

In addition, [Laracasts](https://laracasts.com) contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

You can also watch bite-sized lessons with real-world projects on [Laravel Learn](https://laravel.com/learn), where you will be guided through building a Laravel application from scratch while learning PHP fundamentals.

## Agentic Development

Laravel's predictable structure and conventions make it ideal for AI coding agents like Claude Code, Cursor, and GitHub Copilot. Install [Laravel Boost](https://laravel.com/docs/ai) to supercharge your AI workflow:

```bash
composer require laravel/boost --dev

php artisan boost:install
```

Boost provides your agent 15+ tools and skills that help agents build Laravel applications while following best practices.

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).

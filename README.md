# Integration Hub

## Установка приложения

Из корня этого приложения выполните `composer install --prefer-dist` на PHP 8.4+ с расширениями `curl`, `sockets` и `pdo_pgsql`, затем `npm ci` и `npm run build`. Для первоначальной настройки скопируйте `.env.example` в `.env`, задайте подключение к PostgreSQL, выполните `php artisan key:generate` и `php artisan migrate`. Для установки по SSH нужен доступ на чтение репозиториев `integration-hub-ai`, `integration-hub-code`, `integration-hub-connections`, `integration-hub-mcp`, `integration-hub-bitrix24` и `integration-hub-value-mapper` владельца `SergioMadness` на GitHub.

Каталог `packages/` содержит локальные сборки `integration-hub-db`, `integration-hub-send-data` и `integration-hub-telegram`. Команда `composer workspace:refresh` пересобирает их из соседних каталогов (требуется Python 3.10+), получает обновления AI, Code, Connections и MCP из веток `develop` на GitHub и фиксирует версии в `composer.lock`. В релиз входят три архива, `packages/packages.json` и `composer.lock` из одной сборки.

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

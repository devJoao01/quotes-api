# Service Quotes API

## Ambiente local com Docker

Laravel roda na raiz do projeto, com PHP 8.4-FPM, Nginx, PostgreSQL 15 e pgAdmin.
Nao ha Redis, workers ou migrations automaticas.

Na primeira instalacao, crie `.env` a partir de `.env.example` se ele ainda nao
existir. As credenciais do exemplo sao exclusivamente para desenvolvimento local.
O `.env` nao deve ser versionado. Ajuste `DOCKER_UID` e `DOCKER_GID` se o seu
usuario local nao utilizar UID/GID 1000.

Execute na raiz do projeto:

```bash
docker compose build app
docker compose run --rm --no-deps app composer install --no-interaction --prefer-dist
```

Somente na primeira instalacao, se `APP_KEY` estiver vazia:

```bash
docker compose run --rm --no-deps app php artisan key:generate
```

Suba os servicos:

```bash
docker compose up -d --wait
docker compose ps
```

| Servico | Acesso padrao |
|---|---|
| Laravel | http://localhost:8082 |
| Health check | http://localhost:8082/up |
| pgAdmin | http://localhost:8083 |
| PostgreSQL pelo computador | `127.0.0.1:5433` |

As portas sao configuradas por `APP_PORT`, `PGADMIN_PORT` e `FORWARD_DB_PORT`.
Se alterar `APP_PORT`, atualize tambem `APP_URL`.

Entre no pgAdmin com `PGADMIN_DEFAULT_EMAIL` e `PGADMIN_DEFAULT_PASSWORD` do
`.env`. Para cadastrar o servidor PostgreSQL no pgAdmin, use host `database`,
porta `5432`, e banco/usuario/senha de `DB_DATABASE`, `DB_USERNAME` e `DB_PASSWORD`.
Dentro da rede Docker, PostgreSQL utiliza a porta `5432`, nao a porta publicada.

Sessoes e cache usam arquivos e a fila usa `sync`, permitindo abrir o Laravel
sem criar tabelas. O banco comeca sem tabelas da aplicacao; migrations so devem
ser executadas quando solicitadas explicitamente.

Para parar os servicos sem remover os dados:

```bash
docker compose down
```

PostgreSQL e pgAdmin possuem volumes persistentes. Nao use `down -v` se quiser
preservar seus dados. Esta configuracao publica portas apenas em localhost e
destina-se ao desenvolvimento, nao a producao.

---

<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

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

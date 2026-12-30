# Contributing to IntraWatch

Developed and maintained by [IntrAgile Kft.](https://intragile.eu)

Thank you for helping. Bug reports, documentation fixes and pull requests are
welcome. **Security issues are not:** report those privately, as described in
[SECURITY.md](SECURITY.md).

## Before you start

- For anything larger than a small fix, open an issue first and describe the
  problem and the change you have in mind, so we can agree on the approach
  before you spend time on it.
- Keep a pull request to one topic. Refactoring, formatting and behaviour
  changes go in separate pull requests.
- Patch releases (1.4.x) only take bug and security fixes; features go into
  the next minor release.

## Development setup

The backend is Laravel (PHP 8.5), the admin interface a Vue application in
`spa/` (Node.js 22 or later). See [Development](README.md#development) in the
README for the image build, the smoke test and the end-to-end tests.

```bash
composer install
cp .env.example .env && php artisan key:generate
php artisan test
```

## Checks a pull request must pass

The CI runs these; run them locally before you push.

```bash
php artisan test                         # SQLite; CI also runs MySQL 8.4 and PostgreSQL
composer analyse                         # PHPStan; also run it without a local .env, as CI does
vendor/bin/pint --test                   # code style
(cd spa && npm ci && npm run verify)     # lint, type check, unit tests, API schema, build
php artisan changelog:check --locale=hu  # when you touch the changelog
php artisan manual:check                 # when you touch resources/manual
```

When a controller, request or resource changes the API, regenerate
`docs/openapi.json` against a freshly migrated SQLite database and the SPA's
API types (`npm run api:generate`); `OpenApiTest` fails on drift. The steps
are in [docs/RELEASE.md](docs/RELEASE.md).

Tests must not contact hosts on the internet: use the local fixtures in
`tests/` and local mock servers.

## Conventions

- **Commits** follow [Conventional Commits](https://www.conventionalcommits.org/)
  (`fix(alerting): ...`, `docs(readme): ...`), in English, explaining why the
  change is made. Commit messages and files carry no tool attribution
  trailers or "generated with" lines (the release checklist checks this).
- **Documentation:** every Markdown file in the repository starts with the
  maintainer line under its title and ends with it (see this file). User-facing
  changes get an entry in [CHANGELOG.md](CHANGELOG.md) and, in step, in
  [CHANGELOG.hu.md](CHANGELOG.hu.md).
- **Translations:** the admin interface and the manual ship in English and
  Hungarian. Add both; if you cannot write Hungarian, say so in the pull
  request and we will translate.
- **Dependencies:** do not raise a major version of a dependency in a patch
  release. Lock file updates are reviewed like code.

## License

By contributing you agree that your contribution is licensed under the
project's [MIT license](LICENSE).

Developed and maintained by [IntrAgile Kft.](https://intragile.eu)

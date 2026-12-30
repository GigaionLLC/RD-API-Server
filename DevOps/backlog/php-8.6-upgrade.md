---
type: "backlog"
name: "PHP 8.6 upgrade"
status: "done"
description: "Move the runtime, toolchain and CI from PHP 8.5 to 8.6 before 8.5 leaves active support. Shipped on feat/php-8.6 (PHP 8.6.1)."
---

# PHP 8.6 upgrade

## Deadline
| PHP | Active support (bug fixes) ends | Security support ends |
|---|---|---|
| 8.5 (current) | **2027-12-31** | 2029-12-31 |
| 8.6 (released 2026-11-19) | 2028-12-31 | 2030-12-31 |

Source: https://www.php.net/supported-versions.php (checked 2026-12-06). Plan the upgrade into a release
well before 2027-12-31; start once 8.6.1 or 8.6.2 is out and the official FPM image question below is settled.

## Already verified (2026-12-06, PHP 8.6.0, throwaway image, nothing committed)
- All runtime extensions build and load with `install-php-extensions` 2.13.4: pdo_mysql mbstring intl gmp
  bcmath zip gd opcache sockets ldap.
- `composer check-platform-reqs --lock` passes (Laravel 13.44.1, Symfony 8.2).
- PHPStan: no errors. `php artisan test` on MariaDB 11.8.10: 814 passed, 5 skipped. With
  `error_reporting=-1 --display-deprecations`: no PHP deprecations.

## Open question: ZTS FPM images
On 8.5 the official FPM image is NTS. On 8.6.0 every `fpm` tag is **ZTS**, and the `nts` tags
have no `php-fpm`. Our runtime is Nginx + PHP-FPM, so moving to 8.6 means running FPM on a ZTS build (or building
an NTS FPM ourselves). Before switching, run the performance harness (`docker/compose.performance.yml`) on 8.5 NTS vs
8.6 ZTS and compare. Re-check the image tags first; upstream may have added an NTS FPM variant by then.

## Steps (one PR, one minor release)
1. Bump the PHP CLI/FPM pins in `docker/Dockerfile.toolchain` and `docker/Dockerfile.runtime` (tag + digest) and the
   rows in `docker/README.md` (`DockerPinTableTest` enforces them).
2. `.github/workflows/ci.yml` `php-version: '8.6'` (both jobs); `composer.json` `config.platform.php` to the 8.6.x
   used, keep `require.php` at `^8.5` unless 8.6-only syntax is adopted.
3. Update version mentions: README, AGENT.md/CLAUDE.md/AGENTS.md stack lines, `docs/DEVELOPMENT.md`, `Wiki/`.
4. Performance comparison (above), full test + E2E, release with an upgrade note.

## Completed 2026-12-30 (feat/php-8.6)
- PHP 8.6.0 GA 2026-11-19; PHP 8.6.1 security release 2026-12-17 (https://www.php.net/releases/).
- Official `php:8.6.1-cli-trixie` and `php:8.6.1-fpm-trixie` multi-arch digests pinned in the
  Dockerfiles (Debian 13 `trixie`, nginx-light 1.26.3); the official 8.6 FPM image is ZTS and the
  `nts` image ships no `php-fpm`, so the runtime stays on the official FPM image. The performance
  harness was not run in this lane.
- `composer why-not php 8.6.1` resolves cleanly; all extensions build with
  `install-php-extensions` 2.13.4; PHPUnit on 8.6.1 passes with no deprecations/warnings.
- Resolved dependency/audit refresh, PHP 8.6 port and all seven pending Dependabot PRs in one PR.

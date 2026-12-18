# Project instructions

## Product and runtime

- This is a standalone, privacy-conscious DJ workshop booking app for PHP 8.2+ and MariaDB, intended for ALL-INKL Apache hosting.
- It supports one workshop and one administrator. Keep it independent from Burnigator and avoid adding frameworks or build steps unless the project needs them.
- Read `README.md` when changing installation, deployment, privacy claims, or operator workflows.

## Architecture

- `setup.php` provisions the database and protected `config.php` before the normal app bootstrap exists.
- `lib.php` initializes configuration, sessions, database access, CSRF, booking helpers, mail, and retention.
- `validation.php` is the shared source of truth for schedule, SMTP host, and URL validation. Keep setup and admin validation aligned through this module.
- `index.php` handles public bookings and state-changing participant actions. `manage.php` is the dedicated participant management view. `admin.php` owns admin workflows; `cron.php` runs scheduled cleanup.
- Front-end assets are plain CSS and JavaScript. Keep third-party fonts, embeds, analytics, and other automatic external requests out of the participant flow.

## Privacy and security invariants

- Never commit `config.php`, credentials, mail addresses, booking data, or live management tokens.
- Do not persist participant email addresses. They may be processed only for the immediate confirmation email.
- Store management tokens only as hashes. Keep the token in the URL fragment and exchange it by same-origin POST; never move it into a query string, path, analytics event, or log.
- Use prepared PDO statements, escaped output (`h()`), CSRF checks for state changes, and the existing session protections.
- Keep booking retention at seven days after the final slot, statistics at 30 days, and login-rate-limit identifiers at 24 hours. Admin reset removes bookings while preserving workshop settings.
- Participant self-service changes and cancellations end at the start of the booked slot.

## Changes and verification

- Add or update regression tests for changed behavior. Run `php tests/lib_test.php`, `php tests/translations_test.php` and `node tests/manage-link.test.mjs`; lint PHP with the command in `README.md` when PHP is available.
- Keep `.github/workflows/ci.yml` compatible with PHP 8.2+ and Node.js 22. The workflow runs on pushes to `v1` and pull requests targeting `main` or `v1`.
- Review the full affected flow, not only the edited file: setup, booking, email link/code access, admin changes, and retention can share validation and session behavior.
- Do not weaken `.htaccess` protections or the Content Security Policy without a concrete requirement.

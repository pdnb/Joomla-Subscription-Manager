# Release Checklist

Run through this list for every release. Each line says how to check it and what 1.7.0 produced.
Use disposable test sites only: the install test's `--reset` drops every `#__jsm_*` table.

## 1. Version and changelog

- [x] One version in `pkg_jsm.xml`, `com_jsm/jsm.xml` and the seven plugin manifests: `ManifestTest` (1.7.0).
- [x] `admin/sql/updates/mysql/<version>.sql` exists and is the newest file: `ManifestTest` (`1.7.0.sql`).
- [x] Structural schema changes have an idempotent repair in `script.php` for reinstalls over retained tables
      (none needed in 1.7.0: the 2C2P method row is seeded by both the install and the update SQL).
- [x] `CHANGELOG.md` has the version, date and Added / Changed / Fixed / Verified sections.
- [x] README status, INSTALLATION upgrade note, DATABASE_SCHEMA and API_DOCUMENTATION versions updated.

## 2. Code quality

- [x] `vendor/bin/phpunit` on the minimum PHP (8.3) and the newest available (8.5): 321 tests, 1949 assertions.
- [x] `JOOMLA6_PATH=<J6 source> vendor/bin/phpstan analyse --memory-limit=1G`: level 6, no errors, against
      Joomla 6.2.2.
- [x] Language: English and Thai have the same keys in the component and every plugin, every literal key is
      defined (`LanguageTest`).
- [x] No `ENUM` columns, no uninstall SQL, no Joomla core file modified (`ManifestTest`, review of the diff).

## 3. Security

- [x] Every new state-changing or data-exporting task calls `checkToken()` and an ACL check through
      `Helper\Acl`; unknown tasks are denied (`AclTest`).
- [x] Forged and token-less requests are refused by the live test (`tests/Live/acl-test.php`).
- [x] Exports: formula-injection escaping (`CsvCell`), audited before data is sent, no secrets or tokens.
- [x] No secrets in the repository or the package: `.local/` and `dist/` are git-ignored; plugin secrets live
      only in plugin params.
- [x] Payment data is never trusted from the browser; card data is never stored (1.7.0: 2C2P answers and
      notifications are verified JWTs and only trigger a server-side inquiry; the public return bounce writes nothing;
      covered by the payment tests).

## 4. Package

- [x] `php build/build.php` → `dist/pkg_jsm.zip` and `dist/pkg_jsm_<version>.zip` (1.7.0: 415,277 bytes,
      identical SHA-256).
- [x] The zip holds `pkg_jsm.xml`, `pkg_script.php` and eight extension zips (`ManifestTest` checks the
      manifest; the install test checks the deployed files).

## 5. Installation tests (never on a production site)

- [x] **Fresh site**: install the newest stable Joomla 6 from the official full package (check its SHA-256
      against the release notes), point its mailer at a local sink so nothing can be delivered, then
      `php tests/Install/install-test.php --joomla=<site> --url=<url> --php=<php 8.3>`.
      1.7.0 on Joomla 6.2.2: **156 passed, 0 failed**.
- [x] **Upgrade** from the previous release: `--reset --from=dist/pkg_jsm_<previous>.zip` on a second site.
      1.6.0 → 1.7.0 on Joomla 6.0.3: **158 passed, 0 failed** on PHP 8.3 and on PHP 8.5.
- [x] **Live test** on both sites: `php tests/Live/acl-test.php --joomla=<site> --url=<url> --php=<php 8.3>`.
      **213 passed, 0 failed** on each; no PHP warnings, notices or deprecations; fixtures removed.
- [x] Installed extension rows: package, component and plugins at the new version, enabled, linked to the
      package; schema version recorded.
- [x] Use a real web server (nginx or Apache), not `php -S`: Joomla builds wrong base URLs under it.

## 6. Mail

- [x] No test delivers real mail. The live test only queues notifications and removes them; the clean site
      used a local SMTP sink. Check that the workstation's sendmail logs did not change. (1.7.0 changes no mail code;
      the sink and sendmail logs were not re-checked for this release.)

## 7. Publish

- [ ] Tag the release commit (`git tag v<version>`) and push it with the branch. (Left to the maintainer.)
- [ ] Attach `dist/pkg_jsm_<version>.zip` and its SHA-256 to the release.
- [ ] After publishing, install the attached zip once more on a test site to confirm the upload.

# Joomla 6 Compatibility Constraints

Verified on 2026-12-10 against local Joomla source trees (read-only), and re-verified for 1.6.0 on 2026-12-11:

| Reference install | Version |
|---|---|
| Laragon `asianpa-j6` | 6.2.2 (primary API reference) |
| Laragon `joomla` (`joomla.test`) | 6.0.3 (install, upgrade and live test site) |
| `jsm-clean` (`jsm-clean.test`) | 6.2.2, installed fresh from the official package for the 1.6.0 release test |

Each item below was confirmed in the actual source, not assumed from Joomla 5.

## Runtime

| Constraint | Source of truth | Value |
|---|---|---|
| Minimum PHP | `index.php` `JOOMLA_MINIMUM_PHP` | **8.3.0** → JSM requires PHP ≥ 8.3, uses enums, readonly props, strict types |
| Database framework | `libraries/vendor/composer/installed.json` | `joomla/database` 4.0.0 (dev tests pin `4.0.*`) |
| DI / Event / Registry | same | `joomla/di` 4.0.0, `joomla/event` 4.0.0, `joomla/registry` 4.0.1 |
| DB engines | Joomla 6 requirements | MySQL 8.0+ / MariaDB 10.4+; JSM tested on MySQL 8.4.13 |

## Plugin construction (changed from Joomla 5)

`libraries/src/Plugin/CMSPlugin.php::__construct($config = [])` in 6.x accepts **only the config array**.
Passing a `DispatcherInterface` as the first argument still works but raises `E_USER_DEPRECATED`
("will not be supported in 7.0"). Core 6.x plugins are built like this:

```php
$plugin = new RotateLogs((array) PluginHelper::getPlugin('task', 'rotatelogs'));
$plugin->setApplication(Factory::getApplication());
$plugin->setDatabase($container->get(DatabaseInterface::class));
```

All JSM plugins follow this pattern. **Do not** copy Joomla 5 `new Plugin($dispatcher, $config)` code.

## Component bootstrap

* `administrator/components/com_x/services/provider.php` returns an anonymous `ServiceProviderInterface`
  that registers `MVCFactory`, `ComponentDispatcherFactory`, optionally `RouterFactory` and `CategoryFactory`,
  then sets `ComponentInterface::class` to an `MVCComponent` subclass. Used for both site and admin.
* Manifest: `<namespace path="src">Vendor\Component\Name</namespace>`; admin and site namespaces are
  `...\Administrator\...` and `...\Site\...`.
* Admin `ComponentDispatcher` enforces `core.manage` automatically.

## Events used by later phases (signatures verified)

| Need | Event class (6.2.2) | Accessors |
|---|---|---|
| Article restriction | `Joomla\CMS\Event\Content\ContentPrepareEvent` (`onContentPrepare`) | `getContext()`, `getItem()` (object, mutable), `getParams()`, `getPage()` |
| Module restriction | `Joomla\CMS\Event\Module\AfterModuleListEvent` (`onAfterModuleList`) | `getModules()`, `updateModules(array)` |
| Module output | `Joomla\CMS\Event\Module\AfterRenderModuleEvent` | subject = module, attributes |
| Menu visibility | `Joomla\CMS\Event\Menu\PreprocessMenuItemsEvent` (`onPreprocessMenuItems`) | `getContext()`, `getItems()`, `updateItems(array)` |
| Page cache bypass | `Joomla\CMS\Event\PageCache\IsExcludedEvent` (`onPageCacheIsExcluded`) | result-aware (`addResult(true)`) |
| Route guard | `Joomla\CMS\Event\Application\AfterRouteEvent` (`onAfterRoute`) | application subject |
| Scheduled tasks | `Joomla\Component\Scheduler\Administrator\Event\ExecuteTaskEvent` + `TaskPluginTrait` | `onTaskOptionsList`, `onExecuteTask`, `onContentPrepareForm`; return `Status::OK` / `KNOCKOUT` |
| Installer script | `Joomla\CMS\Installer\InstallerScriptInterface` | `install/update/uninstall(InstallerAdapter): bool`, `preflight/postflight(string, InstallerAdapter): bool` |

These are recorded here so later phases re-verify against the then-current release before relying on them.

## Mail

Joomla 6 ships `com_mails` (`Joomla\CMS\Mail\MailTemplate`). Editable, per-language email templates will be
registered through `MailTemplate::createTemplate()` at install time (Phase 6) instead of a home-grown editor.

## Packaging / SQL

* Install SQL: `<install><sql><file driver="mysql" charset="utf8">…</file></sql></install>`;
  Joomla upgrades `utf8` to `utf8mb4` when the server supports it. JSM DDL declares utf8mb4 explicitly.
* Schema updates: `<update><schemas><schemapath type="mysql">sql/updates/mysql</schemapath></schemas></update>`;
  the file named after the installed version must exist (`1.0.0.sql`) so Joomla records the schema version.
* **No uninstall SQL is shipped.** Joomla would run it automatically on uninstall, which would destroy
  financial history. Tables are kept; destructive cleanup is a separate, documented admin action.

## 1.7.0 release verification

| Check | How | Result |
|---|---|---|
| Joomla 6.2.2, fresh site | Clean install of `pkg_jsm.zip`, upgrade probe, uninstall, reinstall; full live test | ✅ 156 + 213 checks |
| Joomla 6.0.3 | Real upgrade from 1.6.0 (built from `c1bd13f`); full live test | ✅ 158 + 213 checks |
| PHP 8.3 (Joomla 6 minimum) and 8.5.13 | PHPUnit, install test | ✅ both |
| Classes, methods and signatures | PHPStan level 6 against the 6.2.2 source | ✅ no errors |
| Manifests | `ManifestTest` and the installed `#__extensions` rows (9 extensions at 1.7.0, linked to the package) | ✅ |
| 2C2P PGW API | Request and answer shapes from developer.2c2p.com (PGW 4.3 / 4.5), tested with a scripted HTTP client | ✅ no live 2C2P call |

## 1.6.0 release verification

| Check | How | Result |
|---|---|---|
| Joomla 6.2.2, fresh site | Clean install of `pkg_jsm.zip`, upgrade probe, uninstall, reinstall; full live test | ✅ 150 + 202 checks |
| Joomla 6.0.3 | Real upgrade from 1.5.0; full live test | ✅ 153 + 202 checks |
| PHP 8.3.13 (Joomla 6 minimum) and 8.5.13 | PHPUnit, install test | ✅ both |
| Classes, methods and signatures | PHPStan level 6 resolving every Joomla class against the 6.2.2 source | ✅ no errors |
| Manifests | `ManifestTest` (structure) and the installed `#__extensions` rows (8 extensions at 1.6.0, linked to the package) | ✅ |
| Joomla 7 | `script.php` refuses Joomla ≥ 7.0 until it is tested | by design |

Known deprecations kept deliberately: the admin models report form errors with `setError()`
(`LegacyErrorHandlingTrait`, "will be removed in 7.0") because Joomla 6.2's own `FormController` still reads
them with `getError()`/`getErrors()`. Replace both together when targeting Joomla 7.

## Environment notes for this workstation

* CLI PHP is 8.5.13 (Herd); Laragon also has PHP 8.3.x which matches the Joomla 6 minimum for runtime tests.
* MySQL 8.4.13 (Laragon) is used for integration tests in an isolated `jsm_test` database.
* No `zip` CLI: the build uses PHP `ZipArchive`.

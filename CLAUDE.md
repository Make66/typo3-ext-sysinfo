# EXT:sysinfo

Admin backend module `tools_sysinfo` (parent `system`, path `/module/tools/sysinfo`) with a set of maintenance, migration and security checks. Composer package `taketool/sysinfo`, own git repository (branch `t3v14`), symlinked into the project via `packages/sysinfo`. Version 5.0.0 is the TYPO3 v14 line.

## Shape of the code

Every check follows the same pattern, first used by the Tenant Check: the controller action reads its typed arguments, calls one service method that returns a plain array, assigns it to the `ModuleTemplate` and renders one template. Controllers contain no SQL, no file system access and no HTML.

| Check | Action(s) | Service | Template |
|---|---|---|---|
| Home | `index` | – | `Mod1/Index` |
| Users | `user` | `UserService` | `Mod1/User` + partial `UserGroup` |
| Flexform | `flexform` | `FlexformService` | `Mod1/Flexform` |
| Deprecations | `deprecation`, `deprecationHide`, `deprecationClearHide`, `deprecationDelete` | `DeprecationService` | `Mod1/Deprecation` |
| File check | `fileCheck` + CLI `sysinfo:fal:missing`, `sysinfo:fal:index` | `FileCheckService` | `Mod1/FileCheck` |
| Mime types | CLI only: `sysinfo:fal:mimetype`, config in `ext_localconf.php` | `MimeTypeService` | – |
| Export files | CLI only: `sysinfo:fal:exports` | `ExportFileService` | – |
| Tenant check | `tenantCheck` | `TenantCheckService::getReport()` | `Mod1/TenantCheck` |
| Syslog | `syslog`, `syslogDelete` | `SyslogService` | `Mod1/Syslog` |
| Security check | `securityCheck`, `viewFile`, `deleteFile` | `SecurityCheckService` | `Mod1/SecurityCheck`, `Mod1/ViewFile` |
| TYPO3 SHA1 | `Sha1::shaOne`, `Sha1::shaOneCheck` | `Sha1Service` | `Sha1/ShaOne`, `Sha1/ShaOneCheck` |
| Plugins | `plugins` | `ContentTypeService` | `Mod1/Plugins` |
| Templates | `rootTemplates`, `allTemplates` | `TemplateService` | `Mod1/Templates` |
| Site health (domains) | `checkDomains` + AJAX route `sysinfo_curl` | `DomainService::check()`, `RemoteFileService` | `Mod1/CheckDomains` + `checkSites.js` |

Shared pieces: `ModuleService` builds the module template (title, flash queue, CSS, docheader buttons, global template variables) for both Extbase controllers. `RootlineService` caches "site root title + rootline path" per page id for the template and content type lists.

## Rules

- Labels: `Resources/Private/Language/locallang.xlf` (templates, buttons, flash messages; templates use plain `<f:translate key="…"/>`), `locallang_mod1.xlf` (module labels only), `locallang_tenantcheck.xlf` (tenant check). Every key has a `de.` translation.
- Explanations go into `Documentation/`, not into code comments.
- Every state-changing action (`deprecationHide/ClearHide/Delete`, `syslogDelete`, `deleteFile`) is a POST form and ends in a redirect.
- Bulk data clean-up (FAL) runs only on the CLI; the module shows the command to copy.
- Anything that takes a path from the request is validated in the service (`DeprecationService::resolveLogFile()`, `SecurityCheckService::resolvePublicFile()`).

## Documentation

@Documentation/01_Architecture.md
@Documentation/02_Sha1Baseline.md
@Documentation/03_ChangeLog_v14.md

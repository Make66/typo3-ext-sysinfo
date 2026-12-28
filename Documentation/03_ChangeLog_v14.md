# Changes for TYPO3 v14

## Unreleased

### Added

- `mimeTypeCompatibility` entry for RAR archives, which libmagic reports as `application/x-rar`.

## 5.2.0

### Added

- CLI command `sysinfo:fal:exports` to clean up what the reports module lists as "XML/T3D export files". See [Architecture](01_Architecture.md#export-file-clean-up).

## 5.1.0

### Added

- CLI command `sysinfo:fal:mimetype` and `mimeTypeCompatibility` entries (new `ext_localconf.php`) to repair what the reports module's FAL consistency check lists (fonts, SCSS, favicons saved as PNG, …). See [Architecture](01_Architecture.md#mime-type-clean-up).

## 5.0.0

### Broken on v14, fixed

- **Plugins**: queried `tt_content.list_type`, which was removed in v14 (Important #105538). Plugins are content types now, so the page only lists CTypes. The count query used the result key `` COUNT(`CType`) `` (MySQL quoting only) and two queries joined by array index; it is one `GROUP BY` query with an alias now.
- **Module parent** `tools` → `system` (#107628).
- **Docheader buttons** via `ComponentFactory` instead of the deprecated `ButtonBar::makeLinkButton()` (#107823).
- **Module title** used beuser's `mlang_tabs_tab`, marked unused since 14.0; sysinfo has its own label.
- **SHA1**: the JS check searched `*.php` only; the lookup key stripped the public path from a vendor path, so nothing ever matched; the PHP action assigned to `$this->view`, which `ModuleTemplate` never renders; a v11 path branch. Rewritten as `Sha1Service`, new baseline 14.3.13.
- **Security check**: `/index.php` was compared to sizes of 12.4/13.4 (747 bytes; v14 writes 1115), so it always failed. The symlink test used `nlink > 0`, which is true for every file. `trustedHostsPattern` was flagged as disabled only for the literal `.*`; patterns like `.*.*` (this project) match any host as well and are now detected by matching a made-up host name.
- **File check**: double `/fileadmin` prefix, debug dump in production.
- **Syslog**: error class 4 (warning) was unknown; date format used `strftime` syntax.

### Added

- Domain check became **Site health**: new checks for favicon.ico, apple-touch-icon.png, `.well-known/security.txt`, llms.txt, robots.txt contents, real 404 handling (soft 404, redirects, missing `errorHandling`) and links to the legally required pages; results are ok / warning / error with a reason. The `404.html` check was removed. See [Architecture](01_Architecture.md#remote-checks-site-health).
- CLI commands `sysinfo:fal:missing` and `sysinfo:fal:index` to clean up what the file check reports; the module shows a copyable command per directory and the number of file references affected by missing files.

### Security fixes

- Deprecation log file name from the request was concatenated into the path: path traversal, arbitrary file deletion. Now only `typo3_deprecations_*.log` in `var/log/`.
- `viewFile` / `deleteFile` accepted any absolute path. Now only files below the public path (resolved with `realpath`); delete is a POST form with confirmation modal.
- `sys_log` delete put the raw request string into `IN()`.
- Group titles and user names were concatenated into HTML in PHP without escaping; now rendered by Fluid.
- The domain check AJAX route accepted any URL; now it takes only a site identifier and a known check type and resolves the URL from the site configuration.

### Removed

| What | Why |
|---|---|
| `CrawlController`, `CrawlService` | empty, not registered, used `view->render()` / `setContent()` removed in v13 |
| `Domain/Model/LogEntry`, `Domain/Repository/LogEntryRepository`, `Configuration/Extbase/Persistence/Classes.php` | belog's repository is used directly, deletes moved into `SyslogService` |
| ViewHelpers `Be/LinkViewHelper`, `Be/EditRecordViewHelper` | pointed to routes that do not exist (`tools_SysinfoM1`, `taketool_ToolBackend`) |
| ViewHelper `FileViewHelper` | unused |
| ViewHelper `Be/EditSiteViewHelper`, `Configuration/Backend/Routes.php` | replaced by `f:be.uri(route: 'site_configuration.edit')`; the route targeted a non-existing method |
| `Configuration/TypoScript/*`, `TCA/Overrides/sys_template.php` | `module.tx_*` TypoScript has no effect on backend modules since v12, paths did not exist |
| `ext_localconf.php` (`BE.stylesheets`) | loaded the CSS on every backend page; `ModuleService` adds it to the module only |
| `noCacheAction`, `postAction`, `getAllDomainsAndExtra`, `getTsConfig` and the compress/concatenate columns | unregistered or always empty |
| Templates `Default`, `AllTemplatesNoCache`, `RootTemplates`, `DeleteFile`, `ShaOnePhp`, `ShaOneJs`; partials `Granted`, `Denied` | merged (`Templates`, `ShaOneCheck`) or no longer needed |
| `SysinfoUtility` | sort helpers replaced by `usort`, hexdump debug helper |
| Security check: commented `fileDenyPattern` block, `/uploads/` scan, `LocalConfiguration.php` hints | gone since v9/v10/v12 |
| `<f:debug>{_all}</f:debug>` in three templates, `\nn\t3::debug` comments | debug leftovers |
| composer: `nng/nnhelpers` (dev), testing framework script, `cms-package-dir`/`web-dir`, `ext-curl`, `ext-PDO`, `ext-posix` (now `suggest`) | unused |
| SHA1 baselines 13.4.2, 13.4.4 (20-byte stub), 13.4.5 | v13 |

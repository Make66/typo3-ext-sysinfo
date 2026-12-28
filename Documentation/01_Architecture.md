# Architecture

## Module and navigation

One Extbase backend module, `tools_sysinfo`, admin only. In v14 the former top-level module `tools` ("Admin Tools") was renamed to `system` (Feature #107628), so the module now declares `'parent' => 'system'`. The identifier `tools_sysinfo` and the path `/module/tools/sysinfo` were kept so bookmarks and the AJAX route's `inheritAccessFromModule` keep working.

Navigation is a row of docheader link buttons, one per check. They are created with `ComponentFactory::createLinkButton()` and added via `ModuleTemplate::addButtonToButtonBar()`; `ButtonBar::makeLinkButton()` is deprecated since v14.0 (#107823) and goes away in v15. Splitting the checks into v14 submodules with a card overview was considered and deliberately not done: it would add a module per check and change all module identifiers for little gain.

## Why services return arrays

The Tenant Check was the first check written in the "thin controller" style and served as the model. The others were 1300 lines of inline logic in `Mod1Controller`. Each was moved into a service with a single public entry point returning a plain array that the template renders as is. This keeps the checks testable from the CLI: every service can be instantiated with `new` plus core objects, which is how the v14 migration was smoke-tested without a backend login.

## File system checks run in PHP

Security and SHA1 checks used `exec('find …')` and `exec('grep …')`. They now use `RecursiveDirectoryIterator` (with `CATCH_GET_CHILD`, symlinked directories are not followed) and `preg_match`. That removes the dependency on shell binaries, works where `exec()` is disabled and removes a shell injection surface through path names.

## Remote checks (site health)

The page calls the AJAX route `sysinfo_curl` once per site and check, at most six requests at a time so installations with many tenants do not flood their own web server. The route takes only the site identifier and the check type; `DomainService::check()` resolves the base URL from the site configuration, so the route cannot be used to probe arbitrary hosts or paths. `RemoteFileService` uses TYPO3's `RequestFactory` (Guzzle) instead of raw cURL, so proxy settings from `$GLOBALS['TYPO3_CONF_VARS']['HTTP']` apply. HEAD requests (5 s timeout) are retried as GET when the server answers 405/501; GET requests have 10 s. Unreachable hosts are logged as warning.

Every check returns `ok`, `warning` or `error` plus a translated reason, shown as tooltip and as visually hidden text in the table cell.

| Check | Request | Result |
|---|---|---|
| sitemap.xml, favicon.ico, apple-touch-icon.png, `.well-known/security.txt`, llms.txt | HEAD, redirects followed | error on status ≥ 400 or when the answer is `text/html`: many setups answer missing files with a page or error page and status 200 (soft 404), which a pure status check counts as found |
| robots.txt | GET | as above; error if a group for `User-agent: *` contains `Disallow: /` (staging robots.txt copied to production); warning without a `Sitemap:` line |
| 404 page | GET of a random path `sysinfo-<12 hex>`, redirects **not** followed | ok for 404/410; error for 2xx (soft 404) and 3xx (redirect to the home page); warning if the status is right but the site configuration has no `errorHandling` entry for 404 (or catch-all 0), because then visitors get TYPO3's plain default page |
| Legal pages | GET of the home page | every `<a>` is matched by text, `href`, `title` and `aria-label` against imprint (`impressum`, `imprint`, `legal notice`), privacy (`datenschutz`, `privacy`) and accessibility statement (`barrierefrei`, `accessibility`); error lists what is missing. The accessibility statement is mandatory for public bodies (BITV 2.0, EU directive 2016/2102). Only the default language home page is checked, and a link that merely contains one of the words (e.g. a page "Barrierefreies Bauen") counts as found. |

The old `404.html` check was dropped: TYPO3 renders error pages through the site configuration, a static `404.html` in the document root is not used.

The site list reaches `checkSites.js` through `data-sites` / `data-checks` JSON attributes on the table instead of an inline `<script>`, which the backend Content Security Policy would block.

## File check

Works on all local (`Local` driver) storages from `StorageRepository`, not only on storage 1. The old code built `/fileadmin/fileadmin/…` paths and therefore reported every file as missing; it also dumped everything with `DebugUtility::debug()`. Results are grouped per directory. Paths containing `_processed_`, `_temp_`, `/.htaccess` or `/index.html` are always skipped; further exclusions come from the extension setting `fileCheckExcludes` (CSV of path parts). Customer specific exclusions that used to be hard-coded (`/fileadmin/kunden/mbauer/panorama/`, `/Galerie/`, `/fileadmin/content/dekanat`, `/fileadmin/T3D__`) belong into that setting of the installation that needs them.

### Clean-up commands

The module only reports; it offers the matching CLI command per directory (core `<typo3-copy-to-clipboard>` element) instead of a button that changes data. Reasons: deleting FAL records cannot be undone from the backend, large directories can exceed the web request timeout, and the command shows the affected files before it asks. Both commands use the same `FileCheckService::findMissing()` / `findExcessive()` as the module, including the excludes, so the numbers match. `--directory` matches exactly one directory (not recursive), like the table rows.

- `sysinfo:fal:missing` deletes `sys_file`, `sys_file_metadata`, `sys_file_processedfile` and the `sys_refindex` rows pointing to the file. Its `sys_file_reference` records are marked `deleted` (not removed, so they stay visible in history/recycler). For each parent record the counter field of a TCA `type=file` column is recalculated and the reference index of the parent is updated. Leftover processed images in `_processed_/` are removed by core `cleanup:localprocessedfiles`; references marked deleted are purged by `cleanup:deletedrecords`. The core has no command for missing FAL files: its storage indexer scheduler task only sets `sys_file.missing = 1`.
- `sysinfo:fal:index` creates the records through core's `Index\Indexer::createIndexEntry()`, so metadata extraction runs as on upload. Files that are not needed belong deleted, not indexed; the command does not decide that.

### Export file clean-up

`sysinfo:fal:exports` handles what the reports module lists as "XML/T3D export files". The report queries `sys_file` only and ignores both the disk and `sys_file.missing`; `sysinfo:fal:missing` always skips `/_temp_/`, so neither it nor the storage indexer clears the warning. The command uses the same query conditions as the report. Records without file are removed together with metadata, processed file and reference index rows; existing files are deleted only with `--delete-files`, through `ResourceStorage::deleteFile()`, which moves them to a `_recycler_` folder if there is one. Referenced files (`sys_file_reference` or `sys_refindex`) and files in offline storages are skipped.

### Mime type clean-up

In current 12.4 and 13.4 patch releases and in v14 the reports module (FAL status, `ResourceConsistencyService`) and every file operation reject files whose `sys_file.mime_type` is not one of the types `MimeTypeDetector` knows for the extension. The stored type comes from libmagic (`finfo`) at indexing time, which reports many web assets generically: WOFF/WOFF2 as `application/octet-stream`, SCSS/LESS/CSS as `text/x-asm` or `text/troff`, MP4 as `video/3gpp`, MOV as `video/mp4`, Illustrator files as `application/pdf`, RAR archives as `application/x-rar`. Changing the config alone does not clear the report, because the check reads the stored type.

- `ext_localconf.php` adds `MimeTypeService::COMPATIBILITY` to `$GLOBALS['TYPO3_CONF_VARS']['SYS']['FileInfo']['mimeTypeCompatibility']` with `??=`, so values set in `config/system/` win. Core's `MimeTypeCompatibilityTypeGuesser` maps a generic type to the concrete one only if the file was detected as exactly that generic type, so the check still rejects e.g. a PHP file named `.woff`.
- `sysinfo:fal:mimetype` finds inconsistent records with one `GROUP BY extension, mime_type` query (instead of the report's walk through every folder), detects each file again through `FileInfo` (all guessers, incl. the compatibility list) and decides per file:
  - **reindex**: the type detected now is valid; `Index\Indexer::updateIndexEntry()` stores it.
  - **convert** (`--convert`): GD can read the content (GIF, JPEG, PNG, WebP) and the extension is an image format. The image is written in the format of its extension and put back with `ResourceStorage::replaceFile()`, so the file name, hard-coded template paths and file references stay; events fire and the record is re-indexed. ICO is written as an ICO container holding one PNG (≤ 256 px), which every current browser reads; GraphicsMagick, often the configured processor, cannot write ICO. JPEG output is flattened on white. JPEG content saved as `.png` grows.
  - **review**: anything else (e.g. `text/html` in a `.js` or `.xml` file, an encrypted krpano `.swf`). Never changed automatically: this is what the core check is for.
  - **missing**: record without file.
- The action is determined again right before each fix, because `sys_file` can hold several records for the same identifier: after the first one is converted, the others are only re-indexed.

## Syslog

Reads the newest 10 000 `sys_log` rows through belog's `LogEntryRepository` and groups them by message. v14 knows five error classes (`SystemLogErrorClassification`: 0 message, 1 user error, 2 system error, 3 security notice, 4 warning); the old module only knew 0–3. Deleting uses typed parameters (`PARAM_INT_ARRAY`); the former repository subclass put the raw request value into an `IN()` clause.

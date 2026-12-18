# typo3-ext-sysinfo
Extension for Typo3 v12. Helpful for preparing migration or maintaining security of an installation.
Information on plugins used in pages, robots.txt, sitemap.xml and security checks.

In detail:
- security: check some settings and files that should not be there or are altered. The extension needs the shell commands "find" and "grep" to function.
- plugins: find content using specific PluginType or ContentType and links directly to edit content
- root templates: find all and show what they include statically
- all template: as above + find alltemplates
- walk over all domains from site configuration and see if we can access robots.txt, sitemap.xml, 404 or 404.html

## Mime type clean-up (CLI)

The reports module (System > Reports > Status, FAL consistency check) lists files whose stored mime type does not match the file extension, e.g. `Mime-type "application/octet-stream" not allowed for file extension "woff2"`. The extension adds `mimeTypeCompatibility` entries for harmless cases (fonts, SCSS/LESS/CSS, MP4/MOV, AI; see `MimeTypeService::COMPATIBILITY`; values in `config/system/` take precedence), and the command repairs the existing records:

```
vendor/bin/typo3 sysinfo:fal:mimetype --dry-run              # list every file and what would be done
vendor/bin/typo3 sysinfo:fal:mimetype                        # re-index files TYPO3 now detects correctly
vendor/bin/typo3 sysinfo:fal:mimetype --convert              # also rewrite images whose content does not match the extension
vendor/bin/typo3 sysinfo:fal:mimetype --path=/templates/ -f  # only identifiers starting with /templates/, no question
```

- **reindex**: TYPO3 detects a matching type now; the record is updated.
- **convert** (only with `--convert`): the image content does not match the extension, e.g. a PNG saved as `favicon.ico`. It is rewritten with PHP GD in the format of its extension (ICO with a PNG inside, JPEG on white background), so file name and references stay. JPEG content saved as `.png` grows in size.
- **review**: anything else, e.g. HTML detected in a `.js` file. Not changed; check these files by hand.
- **missing**: the record exists, the file does not. Not changed; update the storage index first.

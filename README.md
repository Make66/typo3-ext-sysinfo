# typo3-ext-sysinfo

Backend module for TYPO3 v14 (System > Sysinfo, admins only). Helps with migrations and with keeping an installation secure.

- **Users**: backend groups with subgroups and users
- **Flexform**: migration relevant values of `tt_content.pi_flexform` for configured content types
- **Deprecations**: the deprecation log, each message once, with hide filter
- **File check**: FAL records without file, files without FAL record, referenced directories
- **Tenant check**: files of one tenant folder used on another site
- **Syslog**: most frequent `sys_log` entries per type
- **Security check**: trusted hosts pattern, `/index.php`, PHP files in the public directory and `typo3temp/`, suspicious code
- **TYPO3 SHA1**: compares the installed core packages with a SHA1 baseline of the running core version
- **Plugins**: content types (CType) in use and where
- **Templates**: root or all TypoScript records
- **Site health**: checks every site from the site configuration for robots.txt (exists, does not block all crawlers, names the sitemap), sitemap.xml, favicon.ico, apple-touch-icon.png, `.well-known/security.txt`, llms.txt, real 404 handling and links to imprint, privacy policy and accessibility statement on the home page

No shell commands are needed anymore; all file checks run in PHP.

## File check clean-up (CLI)

The file check shows a copyable command per directory. Both commands list the files first and ask before changing anything (`--dry-run` only lists, `--force` skips the question, `--directory=/fileadmin/x/` limits to one directory):

```
vendor/bin/typo3 sysinfo:fal:missing   # FAL records whose file is gone: delete record, mark references deleted
vendor/bin/typo3 sysinfo:fal:index     # files without FAL record: index them
```

## SHA1 baseline

Baselines live in `Resources/Private/SHA1/<version>/`. Generate one for a new core version on a clean install:

```
ddev typo3 sysinfo:sha1:generate
```

See `Documentation/02_Sha1Baseline.md` for the full procedure.

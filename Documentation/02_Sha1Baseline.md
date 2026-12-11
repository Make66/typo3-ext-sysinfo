# SHA1 baseline

## What is compared

`Sha1Service::getCorePackages()` takes every installed composer package of type `typo3-cms-framework` whose version equals the running core version (`Typo3Version`). That is all `typo3/cms-*` system extensions plus `typo3/theme-camino`; `typo3/cms-cli`, `typo3/cms-composer-installers` and `typo3/html-sanitizer` are versioned independently and therefore excluded. The same scope is used for generating and for checking, so a check only looks at what the baseline covers.

The check reports three lists per file type (`php`, `js`):

- **altered**: file exists in the baseline with a different SHA1
- **unknown**: file is not part of the baseline (dropped in or left over)
- **missing**: file of an installed package that is in the baseline but not on disk

Packages that are in the baseline but not installed are ignored, which is why the baseline should contain *all* core packages.

`./public/index.php` is stored in the PHP baseline too. The security check compares it instead of the former hard-coded file size table. `public/index.php` is written by `typo3/cms-composer-installers`, so a different installer version or a non-default web/vendor dir can change it without any compromise. Treat a mismatch as "look at it", not as "hacked".

## File format

`Resources/Private/SHA1/<version>/typo3_files_{php,js}.txt.gz`, gzip of sorted lines `<sha1>  ./typo3/cms-core/Classes/…` (two spaces, path relative to the vendor directory). This is the format `sha1sum` produces, so baselines from older versions stay readable.

## Generating a baseline for a new core version

The baseline must come from a pristine install containing every core package. This project does not require all of them, so the missing ones are required temporarily. For 14.3.13 the only one missing was `typo3/cms-styleguide` (compared against the `replace` list of the core monorepo `composer.json`: `cms-setup` is part of `cms-backend` since v14, `cms-recordlist` ended with 11.5).

```
cp composer.json composer.lock /some/backup/            # root files may have uncommitted changes
ddev composer require typo3/cms-styleguide:<version>    # plus any other missing core package
ddev typo3 cache:flush
ddev typo3 sysinfo:sha1:generate
ddev composer remove typo3/cms-styleguide
cp /some/backup/composer.json /some/backup/composer.lock .
ddev composer install
```

Check the command output: the package list must contain all core packages, and the PHP count equals the number of `*.php` files in those packages plus one (`public/index.php`). For 14.3.13: 36 packages, 4318 PHP and 757 JS entries.

Only the current version is shipped; the 13.4.x baselines were removed with the v14 line.

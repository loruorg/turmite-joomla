# Turmite for Joomla

Package `pkg_turmite` with a library and two payment plugins: HikaShop 6 (Joomla 5.4 and 6) and VirtueMart 4.8 (Joomla 5.4).

- `lib_turmite/` has all code that the plugins share, in the namespace `Turmite\Joomla`. `Gateway.php` is the entry point: it makes the invoices and answers the IPN. `Decision.php` decides what an update changes and has no side effects, so `tests/unit.php` covers it.
- An update is saved before the change of the order and marked `applied` after it, all under a MySQL lock. A repeated update finishes a change that failed.
- Each plugin has one class that HikaShop or VirtueMart loads by its name (no namespace), and an implementation of `ShopInterface` in `src/`.
- Joomla installs a library again at each update, so the library must not drop its tables. `script.php` of the package does it.
- HikaShop needs MySQL or MariaDB, and VirtueMart too. The SQL is for these only.
- The JED needs the GPL header and `defined('_JEXEC') or die` in each PHP file, a license tag and an update server in each manifest.

## Test

- `php tests/unit.php`
- `php-cs-fixer check --diff`
- End to end, on a Linux host with Docker and Node. Get HikaShop Starter and the VirtueMart package from their sites and put them in `~/.cache/tm-joomla` as `hikashop.zip` and `virtuemart.zip`.

  ```sh
  ./build.sh
  cd tests/e2e
  npm install && npx playwright install chromium
  ./turmite-testbed up
  ./shop.sh up
  node run.mjs hika5      # also hika6 and vm5
  ./shop.sh down && ./turmite-testbed down
  ```

- Install [JED Checker](https://github.com/joomla-extensions/jedchecker) in a test site and check `dist/pkg_turmite.zip`.

## Release

1. Set the version in the four manifests (`pkg_turmite.xml`, `lib_turmite/turmite.xml`, `plg_*/turmite.xml`). Push to `main` and wait for CI.
2. `git tag v1.2.3 && git push origin v1.2.3`. The release workflow attaches `pkg_turmite.zip` to the GitHub release.
3. Set the version, the `infourl` and the `downloadurl` in `updates/pkg_turmite.xml`, add `<sha256>` with the checksum of the released zip, and push. Joomla sites read this file from `main`, so change it only after the release exists.
4. Upload the zip to the listing in the Joomla Extensions Directory.

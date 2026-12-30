#!/usr/bin/env bash
# Builds dist/pkg_turmite.zip, the package for the Joomla installer.
set -euo pipefail
cd "$(dirname "$0")"
rm -rf dist
mkdir -p dist/packages
for extension in lib_turmite plg_hikashoppayment_turmite plg_vmpayment_turmite; do
	mkdir "dist/$extension"
	cp -R "$extension/." "dist/$extension/"
	cp LICENSE "dist/$extension/LICENSE.txt"
	(cd "dist/$extension" && find . -type f ! -name .DS_Store | LC_ALL=C sort | zip -qX "../packages/$extension.zip" -@)
	rm -r "dist/$extension"
done
cp LICENSE dist/LICENSE.txt
cp -R pkg_turmite.xml script.php language dist/
(cd dist && find pkg_turmite.xml script.php LICENSE.txt language packages -type f ! -name .DS_Store | LC_ALL=C sort | zip -qX pkg_turmite.zip -@)
rm -r dist/packages dist/language dist/pkg_turmite.xml dist/script.php dist/LICENSE.txt
echo dist/pkg_turmite.zip

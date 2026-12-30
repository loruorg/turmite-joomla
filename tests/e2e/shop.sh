#!/usr/bin/env bash
# Joomla shops for the end-to-end tests, on a Linux host with Docker. All containers use the host network.
#
#   shop.sh up [SHOP]        install Joomla with a shop component and the package from dist/
#   shop.sh deploy [SHOP]    install the package from dist/ again
#   shop.sh sql SHOP SQL     run one SQL command
#   shop.sh down             remove the containers and their data
#
# SHOP is hika5 (HikaShop on Joomla 5), hika6 (HikaShop on Joomla 6) or vm5 (VirtueMart on Joomla 5). Without it, the command
# works on all of them at the same time.
# Settings: SHOP_NAME (default tm-joomla), SHOP_PORT (default 18640), SHOP_FILES (default ~/.cache/tm-joomla).
# MariaDB gets SHOP_PORT, the shops the next ports. SHOP_FILES must have hikashop.zip (HikaShop Starter) and virtuemart.zip
# (the package with the core, AIO, TCPDF, vmadmin and vmbasic).
set -euo pipefail

NAME=${SHOP_NAME:-tm-joomla}
PORT=${SHOP_PORT:-18640}
FILES=${SHOP_FILES:-$HOME/.cache/tm-joomla}
ROOT=$(cd "$(dirname "$0")/../.." && pwd)
HERE=$ROOT/tests/e2e
ONLY=${2:-}
SHOPS=(
	"hika5 $((PORT + 1)) joomla:5.4-php8.3-apache"
	"hika6 $((PORT + 2)) joomla:6.2-php8.4-apache"
	"vm5 $((PORT + 3)) joomla:5.4-php8.3-apache"
)

each() {
	local shop pids=() failed=0
	for shop in "${SHOPS[@]}"; do
		[ -z "$ONLY" ] || [ "$ONLY" = "${shop%% *}" ] || continue
		# shellcheck disable=SC2086
		"$1" $shop 2>&1 | sed "s/^/[${shop%% *}] /" &
		pids+=($!)
	done
	for pid in "${pids[@]}"; do wait "$pid" || failed=1; done
	return "$failed"
}

sql() { docker exec -i "$NAME-db" mariadb -h127.0.0.1 -P"$PORT" -uroot -pshop -N "${2:-mysql}" -e "$1"; }
run() { docker exec -u www-data -w /var/www/html "$NAME-$1" "${@:2}"; }

install_zip() { # SHOP ZIP
	docker cp -q "$2" "$NAME-$1:/tmp/$(basename "$2")"
	docker exec "$NAME-$1" chmod a+r "/tmp/$(basename "$2")"
	run "$1" php -d memory_limit=-1 cli/joomla.php extension:install --path="/tmp/$(basename "$2")" -n | tail -3
}

# VirtueMart needs an administrator session to install, so this goes through the web page of the installer.
install_web() { # SHOP PORT ZIP
	local jar url=http://localhost:$2/administrator/index.php token back
	jar=$(mktemp)
	docker cp -q "$3" "$NAME-$1:/tmp/package.zip"
	docker exec "$NAME-$1" bash -c 'rm -rf /tmp/package; mkdir /tmp/package; php -r "\$z = new ZipArchive(); \$z->open(\"/tmp/package.zip\"); \$z->extractTo(\"/tmp/package\");"; chown -R www-data /tmp/package'
	form() { curl -sS -m 60 -b "$jar" -c "$jar" "$url$1" | tr '\n' ' '; }
	token() { grep -oE 'name="[0-9a-f]{32}" value="1"' | head -1 | cut -d'"' -f2; }
	back=$(form '')
	token=$(token <<<"$back")
	back=$(grep -oE 'name="return" value="[^"]*"' <<<"$back" | cut -d'"' -f4)
	curl -sS -o /dev/null -m 60 -b "$jar" -c "$jar" "$url" --data-urlencode "return=$back" \
		-d "username=admin&passwd=turmite-testbed-only&option=com_login&task=login&$token=1"
	token=$(form '?option=com_installer&view=install' | token)
	curl -sS -o /dev/null -m 300 -b "$jar" -c "$jar" "$url?option=com_installer&view=install" \
		-d "installtype=folder&install_directory=/tmp/package&task=install.install&$token=1"
	rm -f "$jar"
	sql "select concat(element, ' ', enabled) from jos_extensions where element like 'com_virtuemart%'" "$1"
}

up() {
	docker rm -fv "$NAME-$1" >/dev/null 2>&1 || true
	sql "drop database if exists $1; create database $1 character set utf8mb4"
	docker run -d --label fleet=1 --name "$NAME-$1" --network host --entrypoint bash "$3" -c \
		"sed -i 's/^Listen 80\$/Listen 127.0.0.1:$2/' /etc/apache2/ports.conf; sed -i 's/:80>/:$2>/' /etc/apache2/sites-available/*.conf
		cp -a /usr/src/joomla/. /var/www/html/; chown -R www-data:www-data /var/www/html; touch /tmp/ready; exec apache2-foreground" >/dev/null
	until docker exec "$NAME-$1" test -f /tmp/ready; do sleep 1; done
	run "$1" php installation/joomla.php install --site-name='Test shop' --admin-user=Admin --admin-username=admin \
		--admin-password=turmite-testbed-only --admin-email=admin@example.com --db-type=mysqli --db-host="127.0.0.1:$PORT" \
		--db-user=root --db-pass=shop --db-name="$1" --db-prefix=jos_ --db-encryption=0 --public-folder= -n | tail -2
	run "$1" rm -rf installation
	run "$1" php cli/joomla.php config:set mailonline=false error_reporting=maximum session_handler=database -n >/dev/null
	case $1 in
	hika*) install_zip "$1" "$FILES/hikashop.zip" ;;
	vm*) install_web "$1" "$2" "$FILES/virtuemart.zip" ;;
	esac
	deploy "$1"
	docker exec -i -u www-data -w /var/www/html "$NAME-$1" php -- "$1" "$2" <"$HERE/data.php"
}

deploy() { install_zip "$1" "$ROOT/dist/pkg_turmite.zip"; }

remove() { docker rm -fv "$NAME-$1" >/dev/null 2>&1 || true; }

case ${1:-} in
up)
	docker container inspect "$NAME-db" >/dev/null 2>&1 || docker run -d --label fleet=1 --name "$NAME-db" --network host --tmpfs /var/lib/mysql \
		-e MARIADB_ROOT_PASSWORD=shop mariadb:11.4 --port="$PORT" --bind-address=127.0.0.1 --innodb-flush-log-at-trx-commit=0 >/dev/null
	for _ in $(seq 60); do sql 'select 1' >/dev/null 2>&1 && break || sleep 1; done
	each up
	;;
deploy) each deploy ;;
sql) sql "${3:?SQL}" "$2" ;;
down)
	each remove
	docker rm -fv "$NAME-db" >/dev/null 2>&1 || true
	;;
*)
	sed -n '2,15p' "$0"
	exit 2
	;;
esac

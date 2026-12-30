<?php

// Prepares a shop for the tests. shop.sh sends this file to PHP in the container: php -- SHOP PORT
require '/var/www/html/configuration.php';

[, $shop, $port] = $argv;
$config          = new JConfig();
[$host, $dbPort] = explode(':', $config->host);
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli($host, $config->user, $config->password, $config->db, (int) $dbPort);
$db->query("set session sql_mode = ''");

// The welcome tour and the question about statistics cover the pages of the administration.
$db->query("update jos_guidedtours set autostart = 0, published = 0");
$db->query("update jos_extensions set enabled = 0 where element in ('stats', 'guidedtours') and type = 'plugin'");

// A new customer can log in at once.
$db->query("update jos_extensions set params = json_set(params, '$.allowUserRegistration', '1', '$.useractivation', '0') where element = 'com_users'");

// All shops use one Turmite server, so each one needs its own order IDs.
$first = ((int) $port % 100) * 1000;

if (str_starts_with($shop, 'hika')) {
    $db->query("alter table jos_hikashop_order auto_increment = $first");
    $db->query("replace into jos_hikashop_config (config_namekey, config_value) values ('main_currency', '1')");
    $db->query("insert into jos_hikashop_product set product_name = 'Botanical print', product_code = 'print', product_alias = 'print',
        product_description = 'A3, on cotton paper', product_published = 1, product_quantity = 100, product_type = 'main', product_access = 'all',
        product_created = unix_timestamp(), product_sale_start = 0, product_sale_end = 0");
    $id = $db->insert_id;
    $db->query("insert into jos_hikashop_price set price_currency_id = 1, price_product_id = $id, price_value = 25.5, price_min_quantity = 0, price_access = 'all'");
    $db->query("insert into jos_hikashop_product_category set category_id = 2, product_id = $id, ordering = 1");
} else {
    $db->query("alter table jos_virtuemart_orders auto_increment = $first");
}

echo "Shop is ready: http://localhost:$port\n";

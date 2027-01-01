#!/usr/bin/env bash
set -Eeuo pipefail
[[ ${GITHUB_ACTIONS:-} == true ]]
docker compose exec -T db sh -ec 'createdb -U "$POSTGRES_USER" kimia_upgrade'
legacy_db() {
  docker compose exec -T db sh -ec 'psql -XqAt -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" kimia_upgrade'
}
legacy_db < database/init.sql
legacy_db <<'SQL'
CREATE TABLE site_settings (setting_key varchar(100) PRIMARY KEY, setting_value text NOT NULL DEFAULT '',updated_at timestamptz NOT NULL DEFAULT now());
INSERT INTO site_settings(setting_key,setting_value) VALUES('social_telegram','https://example.org/old');
INSERT INTO customers(full_name,phone) VALUES('old customer','00000000001');
INSERT INTO products(sku,name,stock,retail_price) VALUES('v1','old product',17,333);
INSERT INTO orders(customer_id,customer_name,phone,customer_type,shipping_method,address,items,total) VALUES
(1,'old customer','00000000001','retail','post','test','[{"id":1,"name":"old product","qty":1,"unit_price":333}]',333);
SQL
for pass in 1 2; do
  docker compose exec -T -e DB_NAME=kimia_upgrade app php -r 'require "/var/www/html/app/bootstrap.php"; db();'
done
result=$(legacy_db <<'SQL'
SELECT o.id,o.total,o.reserved,c.available,u.wallet,s.setting_value,c.retail_price,c.price_text=''
FROM orders o JOIN customers u ON o.customer_id=u.id CROSS JOIN catalog c CROSS JOIN site_settings s
WHERE c.sku='v1' AND s.setting_key='social_telegram';
SQL
)
[[ "$result" == '1|333|f|17|0|https://example.org/old|333|t' ]]
echo "Legacy order, customer, stock and settings migration passed"

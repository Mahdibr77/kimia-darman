<?php
declare(strict_types=1);
function connect_db(): PDO {
 $host=getenv('DB_HOST')?:'db';$name=getenv('DB_NAME')?:'kimia';$user=getenv('DB_USER')?:'kimia';$pass=getenv('DB_PASSWORD')?:'';
 return new PDO("pgsql:host=$host;dbname=$name",$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
}
function db(): PDO {
 static $pdo=null; if($pdo instanceof PDO)return $pdo;
 $pdo=connect_db();
 $pdo->exec("SET TIME ZONE 'Asia/Tehran'");
 if ($pdo->query("SELECT to_regclass('public.site_settings')")->fetchColumn()
     && $pdo->query("SELECT 1 FROM site_settings WHERE setting_key='commerce_schema' AND setting_value='2'")->fetchColumn()) return $pdo;
 $pdo->beginTransaction();
 $pdo->query('SELECT pg_advisory_xact_lock(734822)');
 $pdo->exec("ALTER TABLE customers ADD COLUMN IF NOT EXISTS password_hash TEXT;
   CREATE TABLE IF NOT EXISTS admin_users (
     id BIGSERIAL PRIMARY KEY,
     username VARCHAR(80) NOT NULL UNIQUE,
     password_hash TEXT NOT NULL,
     role VARCHAR(20) NOT NULL CHECK (role IN ('superadmin','manager','sales','warehouse')),
     is_active BOOLEAN NOT NULL DEFAULT TRUE,
     created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
     updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
   );
   CREATE TABLE IF NOT EXISTS admin_audit_log (
     id BIGSERIAL PRIMARY KEY,
     admin_id BIGINT REFERENCES admin_users(id) ON DELETE SET NULL,
     action VARCHAR(120) NOT NULL,
     detail TEXT NOT NULL DEFAULT '',
     created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
   );
   CREATE TABLE IF NOT EXISTS customer_addresses (
     id BIGSERIAL PRIMARY KEY,
     customer_id BIGINT NOT NULL REFERENCES customers(id) ON DELETE CASCADE,
     title VARCHAR(80) NOT NULL DEFAULT 'اصلی',
     recipient VARCHAR(180) NOT NULL,
     phone VARCHAR(40) NOT NULL,
     address TEXT NOT NULL,
     postal_code VARCHAR(20) NOT NULL DEFAULT '',
     is_default BOOLEAN NOT NULL DEFAULT FALSE,
     created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
   );
   CREATE TABLE IF NOT EXISTS site_settings (
   setting_key VARCHAR(100) PRIMARY KEY,
   setting_value TEXT NOT NULL DEFAULT '',
   updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
 )");
 if (!$pdo->query("SELECT 1 FROM site_settings WHERE setting_key='commerce_schema'")->fetchColumn()) {
   $pdo->exec(file_get_contents(__DIR__.'/../database/commerce.sql'));
 }
 // PostgreSQL expands p.* at view creation. Refresh the view atomically.
 if ($pdo->query("SELECT setting_value FROM site_settings WHERE setting_key='commerce_schema'")->fetchColumn()==='1') {
   $pdo->exec("ALTER TABLE products ADD COLUMN price_text varchar(60) NOT NULL DEFAULT '';
     DROP VIEW catalog;
     CREATE VIEW catalog AS SELECT p.*, p.stock - COALESCE((SELECT sum(quantity) FROM lots WHERE product_id=p.id AND expires<CURRENT_DATE),0) AS available,
       EXISTS(SELECT FROM files WHERE kind='image' AND owner_id=p.id) AS picture FROM products p;
     UPDATE site_settings SET setting_value='2',updated_at=now() WHERE setting_key='commerce_schema'");
 }
 $pdo->commit();
 return $pdo;
}

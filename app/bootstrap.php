<?php
declare(strict_types=1);
function db(): PDO {
 static $pdo=null; if($pdo instanceof PDO)return $pdo;
 $host=getenv('DB_HOST')?:'db';$name=getenv('DB_NAME')?:'kimia';$user=getenv('DB_USER')?:'kimia';$pass=getenv('DB_PASSWORD')?:'';
 $pdo=new PDO("pgsql:host=$host;dbname=$name",$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
 $pdo->exec("CREATE TABLE IF NOT EXISTS site_settings (
   setting_key VARCHAR(100) PRIMARY KEY,
   setting_value TEXT NOT NULL DEFAULT '',
   updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
 )");
 return $pdo;
}

<?php
declare(strict_types=1);

use App\Core\Config\EnvironmentConfig;
use App\Core\Database\DatabaseManager;
use App\Core\Database\Migration;
use App\Core\Logging\Logger;

if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).DIRECTORY_SEPARATOR.'bootstrap.php';
$root=dirname(__DIR__);$logger=new Logger($root.DIRECTORY_SEPARATOR.'var'.DIRECTORY_SEPARATOR.'log'.DIRECTORY_SEPARATOR.'application.log');
try{
    $environment=EnvironmentConfig::load($root);$pdo=(new DatabaseManager($environment))->connection();
    if(strtolower((string)$pdo->query('PRAGMA journal_mode')->fetchColumn())!=='wal'||(int)$pdo->query('PRAGMA foreign_keys')->fetchColumn()!==1)throw new RuntimeException('La base no está en WAL con claves foráneas activas.');
    $expected=['0001_m1_core','0002_m2_operations','0003_m3_telemetry','0004_m5_user_access','0005_m4_inventory','0006_m6_audit','0007_m8_assets_minimum','0008_m7_planning'];
    $appliedRows=$pdo->query('SELECT version,checksum FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach(array_slice($expected,0,3) as $legacy){$file=$root.DIRECTORY_SEPARATOR.'migrations'.DIRECTORY_SEPARATOR.$legacy.'.php';$checksum=is_file($file)?hash_file('sha256',$file):false;if(!isset($appliedRows[$legacy])||$checksum===false||!hash_equals((string)$appliedRows[$legacy],$checksum))throw new RuntimeException('La migración legacy '.$legacy.' no coincide con el checksum registrado; se cancela sin modificar la base.');}
    foreach(array_keys($appliedRows) as $version)if(!in_array($version,$expected,true))throw new RuntimeException('Versión registrada fuera de la secuencia aprobada: '.$version);
    foreach(array_slice($expected,3) as $version){$path=$root.DIRECTORY_SEPARATOR.'migrations'.DIRECTORY_SEPARATOR.$version.'.php';if(!is_file($path))throw new RuntimeException('Falta el archivo de migración '.$version.'.');$checksum=hash_file('sha256',$path);if($checksum===false)throw new RuntimeException('No se pudo calcular checksum para '.$version.'.');if(isset($appliedRows[$version])){if(!hash_equals((string)$appliedRows[$version],$checksum))throw new RuntimeException('El checksum registrado no coincide para '.$version.'.');continue;}
        $migration=require $path;if(!$migration instanceof Migration)throw new RuntimeException('La migración '.$version.' no devuelve una implementación válida.');$started=hrtime(true);$pdo->beginTransaction();try{$migration->up($pdo);$fk=$pdo->query('PRAGMA foreign_key_check')->fetchAll();if($fk!==[])throw new RuntimeException('La migración '.$version.' deja errores de claves foráneas.');$integrity=(string)$pdo->query('PRAGMA integrity_check')->fetchColumn();if($integrity!=='ok')throw new RuntimeException('La migración '.$version.' falla integrity_check: '.$integrity);$statement=$pdo->prepare('INSERT INTO schema_migrations(version,checksum,applied_at,execution_time_ms) VALUES(:version,:checksum,:applied,:time)');$statement->execute([':version'=>$version,':checksum'=>$checksum,':applied'=>gmdate(DATE_ATOM),':time'=>(int)((hrtime(true)-$started)/1_000_000)]);$pdo->commit();echo 'Aplicada '.$version.PHP_EOL;}catch(Throwable $exception){if($pdo->inTransaction())$pdo->rollBack();throw $exception;}}
    $fk=$pdo->query('PRAGMA foreign_key_check')->fetchAll();$integrity=(string)$pdo->query('PRAGMA integrity_check')->fetchColumn();if($fk!==[]||$integrity!=='ok')throw new RuntimeException('La verificación final de SQLite falló.');echo "OK: migraciones M04–M07 aplicadas; WAL, FKs e integridad verificados.\n";
}catch(Throwable $exception){$logger->error('migrations-m04-m07','La aplicación de migraciones M04–M07 terminó con error.',['exception'=>$exception::class,'message'=>$exception->getMessage()]);fwrite(STDERR,'Migraciones canceladas o revertidas: '.$exception->getMessage().PHP_EOL);exit(1);}

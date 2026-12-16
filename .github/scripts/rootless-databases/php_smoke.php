<?php
require getenv('TC_DB_BASE').'/vendor/autoload.php';
$kind=getenv('TC_DB_KIND'); $p=(int)getenv('TC_DB_PORT'); $secret=getenv('TC_DB_SECRET');
$c=(new \Testcontainers\Container\GenericContainer(getenv('TC_DB_IMAGE')))->withName(getenv('TC_DB_NAME'))->withExposedPorts($p)->withLoopbackBinding();
if ($kind==='redis') $c->withCommand(['redis-server','--requirepass',$secret]);
else $c->withEnvironment(['POSTGRES_USER'=>'smokeuser','POSTGRES_PASSWORD'=>$secret,'POSTGRES_DB'=>'smokedb']);
$s=$c->start();
try {
    $cmd=implode(' ',array_map('escapeshellarg',[getenv('TC_DB_PY'),getenv('TC_DB_PROBE'),$kind,(string)$s->getFirstMappedPort()]));
    passthru($cmd,$rc); if ($rc!==0) throw new RuntimeException('Client probe failed');
} finally { $s->stop(); }

<?php
declare(strict_types=1);

$index=file_get_contents(__DIR__.'/../public/index.php');
$app=file_get_contents(__DIR__.'/../public/assets/app.js');
if(!is_string($index)||!is_string($app))throw new RuntimeException('Could not read the driver lookup implementation.');

$routeStart=strpos($index,"if (\$page==='driver_lookup') {");
$routeEnd=strpos($index,"\ntry {",$routeStart===false?0:$routeStart);
if($routeStart===false||$routeEnd===false)throw new RuntimeException('Driver lookup route was not found.');
$route=substr($index,$routeStart,$routeEnd-$routeStart);
if(!str_contains($route,"\$_SERVER['REQUEST_METHOD']!=='POST'")||!str_contains($route,'verify_csrf()'))
    throw new RuntimeException('Driver lookup must use a CSRF-protected POST.');
if(!str_contains($route,"\$_POST['national_code']")||!str_contains($route,"\$_POST['prefix']")||str_contains($route,"\$_GET['national_code']")||str_contains($route,"\$_GET['prefix']"))
    throw new RuntimeException('Sensitive driver lookup values must not be read from the URL.');
if(preg_match("/fetch\(['\"]\?page=driver_lookup&/",$app))
    throw new RuntimeException('Driver lookup values must not be appended to fetch URLs.');
if(substr_count($app,"fetch('?page=driver_lookup'")<2||substr_count($app,'new URLSearchParams({csrf:')<2)
    throw new RuntimeException('Both exact and prefix lookups must send same-origin CSRF-protected form bodies.');

echo "Driver lookup POST and URL privacy contract passed.\n";

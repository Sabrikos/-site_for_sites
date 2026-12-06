<?php
declare(strict_types=1);
require_once __DIR__.'/../app.php';
$path=tempnam(sys_get_temp_dir(),'vega-env-');
try {
    file_put_contents($path,"VEGA_ENV_TEST_A=\"  synthetic-boundary'  \"\nVEGA_ENV_TEST_B=synthetic#=value\nVEGA_ENV_TEST_C='synthetic\"'\n");
    appLoadEnv($path);
    if(getenv('VEGA_ENV_TEST_A')!=="  synthetic-boundary'  " || getenv('VEGA_ENV_TEST_B')!=='synthetic#=value' || getenv('VEGA_ENV_TEST_C')!=='synthetic"')throw new RuntimeException('Literal env values changed');
    putenv('VEGA_ENV_TEST_B=override');appLoadEnv($path);
    if(getenv('VEGA_ENV_TEST_B')!=='override')throw new RuntimeException('Process environment overridden');
    echo "PASS: literal quoted/unquoted values and process-env priority; no DB access\n";
} finally {unlink($path);foreach(['A','B','C'] as $k)putenv('VEGA_ENV_TEST_'.$k);}

<?php

require dirname(__DIR__, 2) . '/vendor/autoload.php';
$app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$testSchema = 'mandaditos_f011_test';
$db = (new Fleetbase\FleetOps\Models\Order())->getConnection();
$testRoot = dirname(__DIR__, 4) . '/.local/f011';
$credentials = json_decode(ltrim(file_get_contents($testRoot . '/database.json'), "\xEF\xBB\xBF"), true, 512, JSON_THROW_ON_ERROR);
if (($argv[1] ?? '') === '--prepare') {
    $runtime = dirname(__DIR__, 4) . '/.local/mysql-8.4.13.1-winx64/bin/';
    $dump = $testRoot . '/baseline.sql';
    $environment = getenv();
    $environment['MYSQL_PWD'] = $db->getConfig('password');
    $process = proc_open([$runtime . 'mysqldump.exe', '--host=127.0.0.1', '--port=33306', '--user=' . $db->getConfig('username'), '--no-tablespaces', '--set-gtid-purged=OFF', '--column-statistics=0', $db->getDatabaseName()], [0=>['pipe','r'],1=>['file',$dump,'w'],2=>['pipe','w']], $pipes, null, $environment, ['bypass_shell'=>true]);
    fclose($pipes[0]);
    $error = stream_get_contents($pipes[2]); fclose($pipes[2]);
    if (proc_close($process) !== 0) { throw new RuntimeException('Dump failed: ' . $error); }
    $environment['MYSQL_PWD'] = $credentials['password'];
    $process = proc_open([$runtime . 'mysql.exe', '--host=127.0.0.1', '--port=33307', '--user=' . $credentials['username'], $testSchema], [0=>['file',$dump,'r'],1=>['pipe','w'],2=>['pipe','w']], $pipes, null, $environment, ['bypass_shell'=>true]);
    stream_get_contents($pipes[1]); fclose($pipes[1]);
    $error = stream_get_contents($pipes[2]); fclose($pipes[2]);
    if (proc_close($process) !== 0) { throw new RuntimeException('Restore failed: ' . $error); }
    echo "Isolated baseline prepared on 127.0.0.1:33307/{$testSchema}", PHP_EOL;
}
$name = $db->getName();
config(["database.connections.{$name}.database" => $testSchema, "database.connections.{$name}.url" => null, "database.connections.{$name}.port" => 33307, "database.connections.{$name}.username" => $credentials['username'], "database.connections.{$name}.password" => $credentials['password'],
    'cache.default' => 'array', 'session.driver' => 'array', 'mail.default' => 'array',
    'broadcasting.default' => 'log', 'queue.default' => 'sync', 'logging.default' => 'single']);
Illuminate\Support\Facades\DB::purge($name);
if (Illuminate\Support\Facades\DB::connection($name)->getDatabaseName() !== $testSchema) {
    throw new RuntimeException('Test isolation failed.');
}
$fixtureDriver = Fleetbase\FleetOps\Models\Driver::withoutGlobalScopes()->whereHas('user', fn ($q) => $q->where('email', 'f01-driver-1@mandaditos.test'))->firstOrFail();
$company = $fixtureDriver->company_uuid;
session(['company' => $company]);
$drivers = Fleetbase\FleetOps\Models\Driver::withoutGlobalScopes()->where('company_uuid', $company)->whereHas('user', fn ($q) => $q->where('email', 'like', 'f01-driver-%@mandaditos.test'))->orderBy('public_id')->get();
$domain = app(App\Services\MandaditosLogistics::class);
$testRoot = dirname(__DIR__, 4) . '/.local/f011';
if (!is_dir($testRoot)) {
    mkdir($testRoot, 0700, true);
}
return compact('app', 'company', 'drivers', 'domain', 'testRoot', 'name');


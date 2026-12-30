<?php

declare(strict_types=1);

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\OrderConfig;
use Fleetbase\FleetOps\Models\Place;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Fleetbase\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$company = DB::table('users')
    ->where('email', 'operador-f011@mandaditos.test')
    ->whereNull('deleted_at')
    ->value('company_uuid');

if (!$company) {
    $company = OrderConfig::withoutGlobalScopes()
        ->where('key', 'mandaditos')
        ->orderByDesc('created_at')
        ->value('company_uuid');
}

if (!$company) {
    fwrite(STDERR, "No se encontró organización Mandaditos.\n");
    exit(1);
}

$placesData = [
    ['name' => 'Abarrotes El Centro', 'street1' => 'Calle Hidalgo 12, Centro', 'lat' => 22.6262, 'lng' => -103.8935],
    ['name' => 'Tortillería Zaragoza', 'street1' => 'Calle Zaragoza 48', 'lat' => 22.6305, 'lng' => -103.8918],
    ['name' => 'Farmacia La Plaza', 'street1' => 'Plaza Principal 5', 'lat' => 22.6254, 'lng' => -103.8926],
    ['name' => 'Carnicería Morelos', 'street1' => 'Avenida Morelos 110', 'lat' => 22.6268, 'lng' => -103.8855],
    ['name' => 'Ferretería Allende', 'street1' => 'Calle Allende 34', 'lat' => 22.6275, 'lng' => -103.8960],
    ['name' => 'Panadería Victoria', 'street1' => 'Calle Victoria 22', 'lat' => 22.6238, 'lng' => -103.8942],
    ['name' => 'Domicilio Col. Jacarandas', 'street1' => 'Avenida Jacarandas 75', 'lat' => 22.6290, 'lng' => -103.8972],
    ['name' => 'Domicilio Prolongación Zaragoza', 'street1' => 'Prolongación Zaragoza 210', 'lat' => 22.6330, 'lng' => -103.8902],
    ['name' => 'Domicilio Libramiento Sur', 'street1' => 'Libramiento Huejuquilla 88', 'lat' => 22.6215, 'lng' => -103.8878],
    ['name' => 'Domicilio Calle Abasolo', 'street1' => 'Calle Abasolo 64', 'lat' => 22.6278, 'lng' => -103.8888],
];

$createdPlaces = 0;
foreach ($placesData as $p) {
    $existing = Place::withoutGlobalScopes()
        ->where('company_uuid', $company)
        ->where('name', $p['name'])
        ->whereNull('deleted_at')
        ->first();

    $point = new Point($p['lat'], $p['lng']);
    if ($existing) {
        $existing->location = $point;
        $existing->street1 = $p['street1'];
        $existing->city = 'Huejuquilla el Alto';
        $existing->province = 'Jalisco';
        $existing->country = 'MX';
        $existing->save();
    } else {
        Place::create([
            'company_uuid' => $company,
            'name' => $p['name'],
            'street1' => $p['street1'],
            'city' => 'Huejuquilla el Alto',
            'province' => 'Jalisco',
            'country' => 'MX',
            'location' => $point,
        ]);
        $createdPlaces++;
    }
}

$driversData = [
    ['name' => 'Repartidor Norte (Carlos)', 'email' => 'rep-norte@mandaditos.test', 'phone' => '+524571010001', 'lat' => 22.6318, 'lng' => -103.8910],
    ['name' => 'Repartidor Centro (Luis)', 'email' => 'rep-centro@mandaditos.test', 'phone' => '+524571010002', 'lat' => 22.6258, 'lng' => -103.8930],
    ['name' => 'Repartidor Oriente (Miguel)', 'email' => 'rep-oriente@mandaditos.test', 'phone' => '+524571010003', 'lat' => 22.6269, 'lng' => -103.8842],
    ['name' => 'Repartidor Poniente (Juan)', 'email' => 'rep-poniente@mandaditos.test', 'phone' => '+524571010004', 'lat' => 22.6282, 'lng' => -103.8978],
];

$createdDrivers = 0;
foreach ($driversData as $d) {
    $user = User::withoutGlobalScopes()
        ->where('email', $d['email'])
        ->whereNull('deleted_at')
        ->first();

    if (!$user) {
        $user = User::create([
            'company_uuid' => $company,
            'name' => $d['name'],
            'email' => $d['email'],
            'phone' => $d['phone'],
            'password' => Hash::make('MandaditosDemo123!'),
            'type' => 'driver',
            'status' => 'active',
        ]);
    }

    $driver = Driver::withoutGlobalScopes()
        ->where('company_uuid', $company)
        ->where('user_uuid', $user->uuid)
        ->whereNull('deleted_at')
        ->first();

    $point = new Point($d['lat'], $d['lng']);
    if ($driver) {
        $driver->name = $d['name'];
        $driver->online = true;
        $driver->status = 'available';
        $driver->location = $point;
        $driver->save();
    } else {
        Driver::create([
            'company_uuid' => $company,
            'user_uuid' => $user->uuid,
            'name' => $d['name'],
            'online' => true,
            'status' => 'available',
            'location' => $point,
        ]);
        $createdDrivers++;
    }
}

echo "=== Seed Huejuquilla completado ===\n";
echo "Organización      : {$company}\n";
echo "Lugares nuevos    : {$createdPlaces} (10 totales asegurados en el mapa)\n";
echo "Repartidores nuevos: {$createdDrivers} (4 en línea posicionados en el mapa)\n";

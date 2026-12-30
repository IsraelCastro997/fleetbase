<?php

declare(strict_types=1);

use App\Services\MandaditosConversationOrders;
use App\Services\MandaditosConversations;
use Fleetbase\FleetOps\Models\OrderConfig;
use Fleetbase\FleetOps\Models\Place;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$options = getopt('', [
    'phone::',
    'products::',
    'stores::',
    'address::',
    'name::',
    'cash::',
    'no-order',
]);

$company = config('mandaditos_whatsapp.company_uuid');
if (!$company) {
    $company = DB::table('users')
        ->where('email', 'operador-f011@mandaditos.test')
        ->whereNull('deleted_at')
        ->value('company_uuid');
}
if (!$company) {
    $company = OrderConfig::withoutGlobalScopes()
        ->where('key', 'mandaditos')
        ->orderByDesc('created_at')
        ->value('company_uuid');
}
if (!$company) {
    fwrite(STDERR, "No se encontró ninguna organización con tipo de orden 'mandaditos'.\n");
    exit(1);
}

$phone = isset($options['phone']) && preg_match('/^\d{7,20}$/', (string) $options['phone'])
    ? (string) $options['phone']
    : '52457'.random_int(1000000, 9999999);

$productsText = (string) ($options['products'] ?? '2 kilos de tortillas, 1 coca de 2 litros');
$storesText = (string) ($options['stores'] ?? 'Tienda ficticia F011 1');
$addressText = (string) ($options['address'] ?? 'Calle Hidalgo 123, frente a la plaza, Huejuquilla');
$customerName = (string) ($options['name'] ?? 'Cliente WhatsApp Simulado');
$cashText = (string) ($options['cash'] ?? '200');
$createOrder = !array_key_exists('no-order', $options);

/** @var MandaditosConversations $conversations */
$conversations = app(MandaditosConversations::class);

$turns = [
    $productsText,
    $storesText,
    $addressText,
    $customerName,
    $cashText,
    'SÍ',
];

foreach ($turns as $idx => $body) {
    $providerId = 'sim_wamid_'.Str::uuid()->toString();
    $conversations->receive($company, $phone, $providerId, $body, ['type' => 'text', 'simulated' => true]);
}

$conversation = DB::table('mandaditos_conversations')
    ->where('company_uuid', $company)
    ->where('phone', $phone)
    ->first();

if (!$conversation) {
    fwrite(STDERR, "No se pudo crear la conversación simulada.\n");
    exit(1);
}

echo "=== Simulación WhatsApp completada ===\n";
echo "Organización : {$company}\n";
echo "Teléfono     : +{$phone}\n";
echo "Folio WA     : {$conversation->folio}\n";
echo "Paso actual  : {$conversation->step}\n";

if ($createOrder) {
    $places = Place::withoutGlobalScopes()
        ->where('company_uuid', $company)
        ->whereNull('deleted_at')
        ->limit(10)
        ->get();

    if ($places->count() < 2) {
        echo "Aviso: se requieren al menos 2 lugares (tienda y destino) en la organización para crear el borrador automático.\n";
        echo "Bandeja WA   : http://127.0.0.1:4200/mandaditos-whatsapp.html\n";
        exit(0);
    }

    $storePlace = $places->first(fn ($p) => stripos((string) $p->name, 'tienda') !== false) ?? $places[0];
    $destPlace = $places->first(fn ($p) => $p->uuid !== $storePlace->uuid && stripos((string) $p->name, 'destino') !== false)
        ?? $places->first(fn ($p) => $p->uuid !== $storePlace->uuid);

    $parsedProducts = [];
    foreach (preg_split('/\s*,\s*/', trim($productsText)) as $item) {
        if ($item === '') {
            continue;
        }
        if (preg_match('/^(\d+)\s+(.+)$/u', $item, $m)) {
            $parsedProducts[] = ['quantity' => max(1, (int) $m[1]), 'name' => trim($m[2])];
        } else {
            $parsedProducts[] = ['quantity' => 1, 'name' => $item];
        }
    }
    if (!$parsedProducts) {
        $parsedProducts[] = ['quantity' => 1, 'name' => $productsText];
    }

    /** @var MandaditosConversationOrders $orderCreator */
    $orderCreator = app(MandaditosConversationOrders::class);
    $order = $orderCreator->create($conversation, [
        'stores' => [$storePlace->public_id],
        'destination' => $destPlace->public_id,
        'products' => $parsedProducts,
    ]);

    echo "Pedido creado: {$order->public_id} (estado: {$order->status})\n";
    echo "Tienda       : {$storePlace->name} ({$storePlace->public_id})\n";
    echo "Destino      : {$destPlace->name} ({$destPlace->public_id})\n";
    echo "Ver en WA    : http://127.0.0.1:4200/mandaditos-whatsapp.html\n";
    echo "Ver en Web   : http://127.0.0.1:4200/fleet-ops/{$order->public_id}\n";
} else {
    echo "Bandeja WA   : http://127.0.0.1:4200/mandaditos-whatsapp.html\n";
}

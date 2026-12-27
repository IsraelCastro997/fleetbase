<?php

namespace App\Console\Commands;

use App\Services\MandaditosLogistics;
use Fleetbase\FleetOps\Models\Customer;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\OrderConfig;
use Fleetbase\FleetOps\Models\Payload;
use Fleetbase\FleetOps\Models\Place;
use Fleetbase\FleetOps\Models\Vendor;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Fleetbase\Models\Company;
use Fleetbase\Models\User;
use Fleetbase\Services\FirstAccountService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class PrepareMandaditos extends Command
{
    protected $signature = 'mandaditos:prepare {--centro : Add only the fictional downtown demo stops}';
    protected $description = 'Prepare only the identifiable Mandaditos F011 demo organization, idempotently.';

    public function handle(FirstAccountService $accounts, MandaditosLogistics $domain): int
    {
        if (!app()->environment(['local', 'testing', 'development'])) {
            $this->error('This fixture command is restricted to local/testing environments.');
            return self::FAILURE;
        }
        config(['mail.default'=>'array', 'logging.default'=>'single']);
        $root = dirname(base_path(), 2);
        $credentialPath = $root . '/.local/f011/demo-credentials.json';
        $credentials = file_exists($credentialPath) ? json_decode(file_get_contents($credentialPath), true) : [];
        $organization = Company::withoutGlobalScopes()->where('slug', 'mandaditos-f011')->first();
        if ($this->option('centro')) {
            if (!$organization) {
                $this->error('Primero prepara la organización ficticia F011.');
                return self::FAILURE;
            }
            session(['company' => $organization->uuid, 'user' => $organization->owner_uuid]);
            $stops = [];
            foreach ([
                ['Demo Centro · Tienda 1', 22.62462, -103.89751],
                ['Demo Centro · Tienda 2', 22.62623, -103.89700],
                ['Demo Centro · Entrega', 22.62736, -103.89672],
            ] as [$name, $latitude, $longitude]) {
                $stops[] = Place::withoutGlobalScopes()->firstOrCreate(['company_uuid' => $organization->uuid, 'name' => $name], [
                    'street1' => 'Parada ficticia de demostración', 'city' => 'Huejuquilla el Alto', 'country' => 'MX',
                    'location' => new Point($latitude, $longitude),
                ]);
            }
            $orderConfig = OrderConfig::withoutGlobalScopes()->where('company_uuid', $organization->uuid)->where('key', 'mandaditos')->firstOrFail();
            $domain->atomic($organization->uuid, function () use ($organization, $orderConfig, $stops) {
                if (Order::withoutGlobalScopes()->where('company_uuid', $organization->uuid)->where('internal_id', 'DEMO-CENTRO-HUEJUQUILLA')->exists()) return;
                $payload = Payload::create(['company_uuid' => $organization->uuid, 'pickup_uuid' => $stops[0]->uuid, 'dropoff_uuid' => $stops[2]->uuid]);
                Order::create([
                    'company_uuid' => $organization->uuid, 'order_config_uuid' => $orderConfig->uuid, 'payload_uuid' => $payload->uuid,
                    'internal_id' => 'DEMO-CENTRO-HUEJUQUILLA', 'type' => 'mandaditos', 'status' => 'created',
                    'adhoc' => true, 'adhoc_strategy' => 'broadcast', 'started' => false, 'dispatched' => false,
                ]);
            });
            $this->info('Paradas y borrador DEMO-CENTRO-HUEJUQUILLA disponibles en Mandaditos F011.');
            return self::SUCCESS;
        }
        if (!$organization) {
            $credentials['admin'] = ['email' => 'operador-f011@mandaditos.test', 'password' => 'F011!' . Str::random(28)];
            [, $organization] = $accounts->build(['name' => 'Operador Mandaditos F011',
                'email' => $credentials['admin']['email'], 'username' => 'mandaditos_f011_admin',
                'timezone' => 'America/Mexico_City', 'status' => 'active', 'email_verified_at' => now()],
                'Mandaditos F011', $credentials['admin']['password'], true);
        }
        session(['company' => $organization->uuid, 'user' => $organization->owner_uuid]);
        $config = json_decode(file_get_contents($root . '/mandaditos-docs/requirements/mandaditos-order-config.json'), true)['orderConfig'];
        foreach (['purchased', 'completed'] as $code) {
            $config['flow'][$code]['require_pod'] = true;
            $config['flow'][$code]['pod_method'] = 'photo';
        }
        foreach (array_keys($config['flow']) as $sequence=>$code) {
            $config['flow'][$code]['sequence'] = $sequence;
        }
        $config['flow']['canceled'] = ['key'=>'order_canceled','code'=>'canceled','status'=>'Cancelado','details'=>'Cancelado por administración','complete'=>false,'activities'=>[],'events'=>[]];
        $config['flow']['failed'] = ['key'=>'order_failed','code'=>'failed','status'=>'Incidencia','details'=>'Requiere revisión administrativa','complete'=>false,'activities'=>[],'events'=>[]];
        $config['flow']['canceled']['sequence'] = 98;
        $config['flow']['failed']['sequence'] = 99;
        $config['namespace'] = 'mandaditos-f011:order-config:mandaditos';
        $orderConfig = OrderConfig::withoutGlobalScopes()->updateOrCreate(['company_uuid'=>$organization->uuid,'key'=>'mandaditos'], $config);
        $drivers = [];
        for ($i=1; $i<=3; $i++) {
            $email = "repartidor-{$i}-f011@mandaditos.test";
            $user = User::withoutGlobalScopes()->where('email', $email)->first();
            if (!$user) {
                $credentials['drivers'][$i] = ['email'=>$email,'password'=>'F011!' . Str::random(28)];
                $user = User::create(['company_uuid'=>$organization->uuid,'name'=>"Repartidor F011 {$i}",
                    'email'=>$email,'username'=>"mandaditos_f011_driver_{$i}",'type'=>'driver','status'=>'active','email_verified_at'=>now()]);
                $user->password = $credentials['drivers'][$i]['password'];
                $user->save();
                $user->assignCompany($organization);
            }
            $driver = Driver::withoutGlobalScopes()->firstOrCreate(['company_uuid'=>$organization->uuid,'user_uuid'=>$user->uuid],
                ['status'=>$i===3?'blocked':'available','online'=>$i===1,'country'=>'MX','currency'=>'MXN','location'=>new Point(22.6000,-103.8900)]);
            if ($driver->wasRecentlyCreated && $i < 3) {
                $driver->forceFill(['mandaditos_approved_at' => now()])->saveQuietly();
            }
            $drivers[] = $driver;
        }
        $places = [];
        for ($i=1; $i<=2; $i++) {
            $place = Place::withoutGlobalScopes()->firstOrCreate(['company_uuid'=>$organization->uuid,'name'=>"Tienda ficticia F011 {$i}"],
                ['street1'=>"Dirección ficticia tienda {$i}",'city'=>'Huejuquilla','country'=>'MX','location'=>new Point(22.6000+$i*0.001,-103.8900)]);
            Vendor::withoutGlobalScopes()->firstOrCreate(['company_uuid'=>$organization->uuid,'name'=>"Tienda ficticia F011 {$i}"],
                ['place_uuid'=>$place->uuid,'status'=>'active','country'=>'MX']);
            $destination = Place::withoutGlobalScopes()->firstOrCreate(['company_uuid'=>$organization->uuid,'name'=>"Destino ficticio F011 {$i}"],
                ['street1'=>"Dirección ficticia cliente {$i}",'city'=>'Huejuquilla','country'=>'MX','location'=>new Point(22.6030+$i*0.001,-103.8900)]);
            $customer = Customer::withoutGlobalScopes()->firstOrCreate(['company_uuid'=>$organization->uuid,'email'=>"cliente-{$i}-f011@mandaditos.test"],
                ['name'=>"Cliente ficticio F011 {$i}",'place_uuid'=>$destination->uuid,'type'=>'customer']);
            $places[] = [$place,$destination,$customer];
        }
        $domain->atomic($organization->uuid, function () use ($organization,$orderConfig,$places) {
            foreach (['pendiente','cancelacion','incidencia'] as $index=>$scenario) {
                $id = 'F011-DEMO-' . strtoupper($scenario);
                if (Order::withoutGlobalScopes()->where('company_uuid',$organization->uuid)->where('internal_id',$id)->exists()) { continue; }
                [$pickup,$dropoff,$customer] = $places[$index%2];
                $payload = Payload::create(['company_uuid'=>$organization->uuid,'pickup_uuid'=>$pickup->uuid,'dropoff_uuid'=>$dropoff->uuid]);
                Order::create(['company_uuid'=>$organization->uuid,'order_config_uuid'=>$orderConfig->uuid,
                    'internal_id'=>$id,'payload_uuid'=>$payload->uuid,'customer_uuid'=>$customer->uuid,'customer_type'=>Customer::class,
                    'type'=>'mandaditos','status'=>'created','adhoc'=>true,'adhoc_strategy'=>'broadcast','started'=>false,
                    'notes'=>'F011: datos ficticios; ubicación simulada; sin operación financiera.']);
            }
        });
        if (!is_dir(dirname($credentialPath))) { mkdir(dirname($credentialPath),0700,true); }
        file_put_contents($credentialPath,json_encode($credentials,JSON_PRETTY_PRINT));
        $this->info('Prepared Mandaditos F011. Credentials: .local/f011/demo-credentials.json');
        $this->line(json_encode(['company'=>$organization->uuid,'drivers'=>count($drivers),'shops'=>count($places),'customers'=>count($places),
            'orders'=>Order::withoutGlobalScopes()->where('company_uuid',$organization->uuid)->where('internal_id','like','F011-DEMO-%')->count()]));
        return self::SUCCESS;
    }
}

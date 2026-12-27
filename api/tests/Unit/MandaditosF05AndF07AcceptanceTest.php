<?php

namespace Tests\Unit;

use App\Http\Controllers\MandaditosDeliverySignalsController;
use App\Services\MandaditosAdminCommands;
use App\Services\MandaditosDeliverySignals;
use App\Services\MandaditosReports;
use Fleetbase\FleetOps\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class MandaditosF05AndF07AcceptanceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Config::set('cache.default', 'array');
        Config::set('session.driver', 'array');
        Config::set('database.default', 'mysql');
        Config::set('database.connections.mysql', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        DB::purge('mysql');
        DB::setDefaultConnection('mysql');

        Schema::connection('mysql')->create('orders', function ($table) {
            $table->string('uuid')->primary();
            $table->string('public_id')->nullable();
            $table->string('company_uuid')->nullable();
            $table->string('type')->nullable();
            $table->string('driver_assigned_uuid')->nullable();
            $table->boolean('started')->default(false);
            $table->boolean('dispatched')->default(false);
            $table->string('status')->default('created');
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();
        });

        Schema::connection('mysql')->create('mandaditos_delivery_signals', function ($table) {
            $table->string('order_uuid')->primary();
            $table->string('company_uuid')->nullable();
            $table->string('driver_uuid')->nullable();
            $table->timestamp('near_since')->nullable();
            $table->timestamp('position_at')->nullable();
            $table->timestamp('arrived_at')->nullable();
            $table->string('arrival_source')->nullable();
            $table->timestamp('emergency_at')->nullable();
            $table->timestamp('support_at')->nullable();
        });

        Schema::connection('mysql')->create('users', function ($table) {
            $table->string('uuid')->primary();
            $table->string('company_uuid')->nullable();
            $table->string('phone')->nullable();
            $table->string('status')->default('active');
            $table->string('type')->default('admin');
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();
        });

        Schema::connection('mysql')->create('companies', function ($table) {
            $table->string('uuid')->primary();
            $table->string('name')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();
        });

        Schema::connection('mysql')->create('drivers', function ($table) {
            $table->string('uuid')->primary();
            $table->string('user_uuid')->nullable();
            $table->string('company_uuid')->nullable();
            $table->string('location')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();
        });

        Schema::connection('mysql')->create('mandaditos_next_orders', function ($table) {
            $table->string('driver_uuid')->primary();
            $table->string('company_uuid')->nullable();
            $table->string('order_uuid')->nullable();
            $table->timestamps();
        });

        DB::table('companies')->insert(['uuid' => 'comp-a', 'name' => 'Mandaditos Test']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_f05_signed_tracking_link_active_during_enroute_and_revoked_after_completion(): void
    {
        Carbon::setTestNow('2026-12-26 10:00:00');
        DB::table('orders')->insert([
            'uuid' => 'ord-f05-1',
            'public_id' => 'order_f05track01',
            'company_uuid' => 'comp-a',
            'type' => 'mandaditos',
            'driver_assigned_uuid' => 'drv-1',
            'started' => 1,
            'dispatched' => 1,
            'status' => 'enroute',
        ]);

        $order = Order::withoutGlobalScopes()->where('uuid', 'ord-f05-1')->firstOrFail();
        $signals = app(MandaditosDeliverySignals::class);

        $state = $signals->read($order);
        $this->assertTrue($state['active']);
        $this->assertNotNull($state['tracking_url']);

        $controller = app(MandaditosDeliverySignalsController::class);

        // Valid signed URL during enroute -> HTTP 200 with folio and no-store/no-referrer headers
        $validReq = Request::create($state['tracking_url'], 'GET');
        $response = $controller->tracking($validReq, 'order_f05track01');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('order_f05track01', $response->getContent());
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'));

        // Tampered signature -> HTTP 404
        $tamperedReq = Request::create($state['tracking_url'].'tamper', 'GET');
        try {
            $controller->tracking($tamperedReq, 'order_f05track01');
            $this->fail('Expected 404 for invalid signature.');
        } catch (HttpException $e) {
            $this->assertSame(404, $e->getStatusCode());
        }

        // Revoked when order completes -> HTTP 410 and tracking_url becomes null
        DB::table('orders')->where('uuid', 'ord-f05-1')->update(['status' => 'completed']);
        $order->refresh();
        $after = $signals->read($order);
        $this->assertFalse($after['active']);
        $this->assertNull($after['tracking_url']);

        try {
            $controller->tracking($validReq, 'order_f05track01');
            $this->fail('Expected 410 once order is no longer enroute.');
        } catch (HttpException $e) {
            $this->assertSame(410, $e->getStatusCode());
        }
    }

    public function test_f05_manual_arrival_and_emergency_lifecycle_and_reassignment_reset(): void
    {
        Carbon::setTestNow('2026-12-26 10:10:00');
        DB::table('orders')->insert([
            'uuid' => 'ord-f05-2',
            'public_id' => 'order_f05sig02',
            'company_uuid' => 'comp-a',
            'type' => 'mandaditos',
            'driver_assigned_uuid' => 'drv-1',
            'started' => 1,
            'dispatched' => 1,
            'status' => 'shopping',
        ]);

        $order = Order::withoutGlobalScopes()->where('uuid', 'ord-f05-2')->firstOrFail();
        $signals = app(MandaditosDeliverySignals::class);

        // Manual arrival blocked before enroute (409)
        try {
            $signals->change($order, 'arrived');
            $this->fail('Expected 409 when order is not enroute.');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }

        // Advance to enroute -> manual arrival succeeds once
        DB::table('orders')->where('uuid', 'ord-f05-2')->update(['status' => 'enroute']);
        $res = $signals->change($order, 'arrived');
        $this->assertNotNull($res['arrived_at']);

        // Emergency start & resolve
        $emerg = $signals->change($order, 'emergency');
        $this->assertNotNull($emerg['emergency_at']);
        $resolved = $signals->change($order, 'resolve_emergency');
        $this->assertNull($resolved['emergency_at']);

        // Reassign driver -> signals reset so new driver does not inherit previous arrival/emergency
        DB::table('orders')->where('uuid', 'ord-f05-2')->update(['driver_assigned_uuid' => 'drv-2']);
        $order->refresh();
        $afterReassign = $signals->read($order);
        $this->assertNull($afterReassign['arrived_at']);
        $this->assertNull($afterReassign['emergency_at']);
    }

    public function test_f07_admin_commands_authorization_pin_rate_limit_and_responses(): void
    {
        $commands = app(MandaditosAdminCommands::class);

        $this->assertTrue($commands->matches('RESUMEN 1234'));
        $this->assertTrue($commands->matches('deudas 1234'));
        $this->assertFalse($commands->matches('hola quiero un mandadito'));

        DB::table('users')->insert([
            'uuid' => 'usr-admin-1',
            'company_uuid' => 'comp-a',
            'phone' => '524571234567',
            'status' => 'active',
            'type' => 'admin',
        ]);

        Config::set('mandaditos_whatsapp.admin_phone', '524571234567');
        Config::set('mandaditos_whatsapp.admin_pin_hash', Hash::make('4321'));

        $mockReports = $this->createMock(MandaditosReports::class);
        $mockReports->method('overview')->willReturn([
            'orders' => 5,
            'earnings_cents' => 15000,
            'earnings_pending' => 1,
            'receivable_cents' => 4500,
            'drivers' => collect([
                ['name' => 'Repartidor 1', 'balance_cents' => 4500],
                ['name' => 'Repartidor 2', 'balance_cents' => 0],
            ]),
        ]);
        $this->app->instance(MandaditosReports::class, $mockReports);

        // Unauthorized phone rejected
        $this->assertSame('Comando no autorizado.', $commands->answer('comp-a', '524579999999', 'RESUMEN 4321'));

        // Wrong PIN rejected
        $this->assertSame('Comando no autorizado.', $commands->answer('comp-a', '524571234567', 'RESUMEN 0000'));

        // Cross-org rejected
        $this->assertSame('Comando no autorizado.', $commands->answer('comp-b', '524571234567', 'RESUMEN 4321'));

        // Valid RESUMEN & DEUDAS
        $resumen = $commands->answer('comp-a', '524571234567', 'RESUMEN 4321');
        $this->assertStringContainsString('Entregas: 5', $resumen);
        $this->assertStringContainsString('Ganancia conocida: $150.00', $resumen);
        $this->assertStringContainsString('Total a cobrar: $45.00', $resumen);

        $deudas = $commands->answer('comp-a', '524571234567', 'DEUDAS 4321');
        $this->assertStringContainsString('Repartidor 1 · $45.00', $deudas);
        $this->assertStringNotContainsString('Repartidor 2', $deudas);

        // Rate limit after 5 failed attempts
        $key = 'mandaditos-command:comp-a:'.hash('sha256', '524571234567');
        RateLimiter::clear($key);
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame('Comando no autorizado.', $commands->answer('comp-a', '524571234567', 'RESUMEN wrong'));
        }
        $this->assertSame('Comando temporalmente bloqueado. Intenta más tarde.', $commands->answer('comp-a', '524571234567', 'RESUMEN 4321'));
    }
}

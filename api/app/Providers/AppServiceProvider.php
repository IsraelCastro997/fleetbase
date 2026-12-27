<?php

namespace App\Providers;

use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Psr\Http\Message\RequestInterface;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Ring buffer of recent statements, kept only while the transaction tripwire is armed.
     *
     * @var array<int, string>
     */
    protected static array $recentStatements = [];

    /**
     * Whether a divergence has already been reported on this worker pass.
     */
    protected static bool $divergenceReported = false;

    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        $this->app->singleton(\App\Services\MandaditosLogistics::class);
        $this->app->bind(\Fleetbase\FleetOps\Http\Controllers\Api\v1\DriverOnboardController::class, \App\Http\Controllers\MandaditosDriverOnboardController::class);
        $this->app->bind(\Fleetbase\FleetOps\Http\Controllers\Api\v1\DriverDocumentController::class, \App\Http\Controllers\MandaditosDriverDocumentController::class);
        $this->app->bind(\Fleetbase\FleetOps\Http\Controllers\Api\v1\CustomerController::class, \App\Http\Controllers\MandaditosCustomerController::class);
        $this->app->bind(\Fleetbase\Http\Middleware\LogApiRequests::class, \App\Http\Middleware\ProtectsPhotoRequestLogs::class);
        $this->app->bind(\Fleetbase\Http\Controllers\Api\v1\FileController::class, \App\Http\Controllers\MandaditosFileController::class);
        $this->app->bind(\Fleetbase\Http\Controllers\Internal\v1\FileController::class, \App\Http\Controllers\MandaditosAdminFileController::class);
        $this->app->bind(\Fleetbase\FleetOps\Http\Controllers\Api\v1\DriverController::class, \App\Http\Controllers\MandaditosDriverController::class);
        $this->app->bind(\Fleetbase\FleetOps\Http\Controllers\Internal\v1\DriverController::class, \App\Http\Controllers\MandaditosAdminDriverController::class);
        $this->app->bind(\Fleetbase\FleetOps\Http\Controllers\Api\v1\OrderWaypointRequestController::class, \App\Http\Controllers\MandaditosWaypointRequestController::class);
        $this->app->bind(\Fleetbase\FleetOps\Observers\OrderObserver::class, \App\Observers\MandaditosOrderObserver::class);
        $this->app->bind(\Fleetbase\FleetOps\Observers\ManifestOrderObserver::class, \App\Observers\MandaditosManifestOrderObserver::class);
        $this->app->bind(
            \Fleetbase\FleetOps\Http\Controllers\Api\v1\OrderController::class,
            \App\Http\Controllers\MandaditosOrderController::class
        );
        $this->app->bind(
            \Fleetbase\FleetOps\Http\Controllers\Internal\v1\OrderController::class,
            \App\Http\Controllers\MandaditosAdminOrderController::class
        );
    }

    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        $reports = \App\Http\Controllers\MandaditosReportsController::class;
        \Illuminate\Support\Facades\Route::prefix('int/v1/mandaditos/reports')->middleware('fleetbase.protected')->group(function () use ($reports) {
            \Illuminate\Support\Facades\Route::get('/', [$reports, 'show']);
            \Illuminate\Support\Facades\Route::get('export', [$reports, 'export']);
            \Illuminate\Support\Facades\Route::post('announcements', [$reports, 'announce']);
        });
        $whatsapp = \App\Http\Controllers\MandaditosWhatsAppWebhookController::class;
        \Illuminate\Support\Facades\Route::get('mandaditos/whatsapp/webhook', [$whatsapp, 'verify'])->middleware('throttle:120,1');
        \Illuminate\Support\Facades\Route::post('mandaditos/whatsapp/webhook', [$whatsapp, 'receive'])->middleware('throttle:120,1');
        $conversations = \App\Http\Controllers\MandaditosConversationsController::class;
        \Illuminate\Support\Facades\Route::prefix('int/v1/mandaditos/conversations')->middleware('fleetbase.protected')
            ->group(function () use ($conversations) {
                \Illuminate\Support\Facades\Route::get('/', [$conversations, 'index']);
                \Illuminate\Support\Facades\Route::get('options', [$conversations, 'options']);
                \Illuminate\Support\Facades\Route::get('{id}/media/{message}', [$conversations, 'media']);
                \Illuminate\Support\Facades\Route::post('simulate', [$conversations, 'simulate']);
                \Illuminate\Support\Facades\Route::get('{id}', [$conversations, 'show']);
                \Illuminate\Support\Facades\Route::post('{id}', [$conversations, 'change']);
            });
        $signals = \App\Http\Controllers\MandaditosDeliverySignalsController::class;
        \Illuminate\Support\Facades\Route::match(['get', 'post'], 'int/v1/mandaditos/orders/{id}/signals', [$signals, 'order'])
            ->middleware('fleetbase.protected');
        \Illuminate\Support\Facades\Route::match(['get', 'post'], 'v1/mandaditos/orders/{id}/signals', [$signals, 'order'])
            ->middleware('fleetbase.api');
        \Illuminate\Support\Facades\Route::get('mandaditos/tracking/{id}', [$signals, 'tracking'])
            ->middleware('throttle:60,1')->name('mandaditos.tracking');
        $this->configureOutboundHttpLogging();
        $this->configureTransactionTripwire();

        $finance = \App\Http\Controllers\MandaditosFinanceController::class;
        config(['filesystems.disks.mandaditos_payment_receipts' => ['driver' => 'local',
            'root' => storage_path('app/mandaditos-payment-receipts'), 'visibility' => 'private', 'throw' => true]]);
        \Illuminate\Support\Facades\Route::prefix('int/v1/mandaditos/finance')->middleware('fleetbase.protected')->group(function () use ($finance) {
            \Illuminate\Support\Facades\Route::get('/', [$finance, 'adminOverview']);
            \Illuminate\Support\Facades\Route::post('bank', [$finance, 'bank']);
            \Illuminate\Support\Facades\Route::post('policy', [$finance, 'policy']);
            \Illuminate\Support\Facades\Route::post('drivers/{id}/correction', [$finance, 'correct']);
            \Illuminate\Support\Facades\Route::get('receipts/{id}/image', [$finance, 'image']);
            \Illuminate\Support\Facades\Route::post('receipts/{id}/review', [$finance, 'review']);
        });
        \Illuminate\Support\Facades\Route::prefix('v1/mandaditos/finance')->middleware('fleetbase.api')->group(function () use ($finance) {
            \Illuminate\Support\Facades\Route::get('/', [$finance, 'driverOverview']);
            \Illuminate\Support\Facades\Route::get('offers/{id}', [$finance, 'offer']);
            \Illuminate\Support\Facades\Route::post('orders/{id}/cash', [$finance, 'cash']);
            \Illuminate\Support\Facades\Route::post('receipts', [$finance, 'upload']);
            \Illuminate\Support\Facades\Route::get('receipts/{id}/image', [$finance, 'image']);
        });

        $rateController = \App\Http\Controllers\MandaditosRateController::class;
        \Illuminate\Support\Facades\Route::prefix('int/v1/mandaditos')->middleware('fleetbase.protected')->group(function () use ($rateController) {
            \Illuminate\Support\Facades\Route::match(['get', 'post'], 'rate-rules', [$rateController, 'rules']);
            \Illuminate\Support\Facades\Route::post('registered-businesses', [$rateController, 'register']);
            \Illuminate\Support\Facades\Route::match(['get', 'post'], 'orders/{id}/rates', [$rateController, 'order']);
            \Illuminate\Support\Facades\Route::match(['get', 'put'], 'orders/{id}/next', [\App\Http\Controllers\MandaditosNextOrderController::class, 'showOrChange']);
        });
        \Illuminate\Support\Facades\Route::match(['get', 'post'], '/v1/mandaditos/orders/{id}/rates', [$rateController, 'order'])
            ->middleware('fleetbase.api');

        \Fleetbase\FleetOps\Support\AdhocDispatch\AdhocDispatch::register('broadcast', \App\Support\MandaditosBroadcastStrategy::class);

        \Illuminate\Support\Facades\Bus::map([
            \Fleetbase\FleetOps\Jobs\FinalizeApiOrderCreation::class => \App\Jobs\FinalizeMandaditosOrder::class,
            \Fleetbase\FleetOps\Jobs\FinalizeInternalOrderCreation::class => \App\Jobs\FinalizeMandaditosOrder::class,
        ]);
        \Illuminate\Support\Facades\Bus::pipeThrough([\App\Support\MandaditosJobTransaction::class]);

        if ($this->app->environment(['local', 'testing', 'development']) && !config('mandaditos.external_notifications')) {
            Event::listen(\Illuminate\Notifications\Events\NotificationSending::class, function ($event) {
                $order = $event->notification->order ?? null;
                if ($order instanceof \Fleetbase\FleetOps\Models\Order && $order->type === 'mandaditos' &&
                    !in_array($event->channel, ['broadcast', 'database', \Fleetbase\FleetOps\Notifications\Channels\DriverInboxChannel::class], true)) {
                    // The local MVP keeps in-app alerts without requiring FCM,
                    // APNs or mail to complete a committed logistics operation.
                    return false;
                }
            });
        }

        config(['filesystems.disks.mandaditos_evidence' => [
            'driver' => 'local', 'root' => storage_path('app/mandaditos-evidence'),
            'url' => rtrim(config('app.url'), '/') . '/v1/mandaditos/evidence',
            'visibility' => 'private', 'throw' => true,
        ]]);
        \Illuminate\Support\Facades\Route::get('/v1/mandaditos/evidence/{id}',
            fn ($id) => app(\App\Services\MandaditosEvidence::class)->show($id))->middleware('fleetbase.api');

        config(['filesystems.disks.mandaditos_driver_documents' => [
            'driver' => 'local', 'root' => storage_path('app/mandaditos-driver-documents'),
            'url' => rtrim(config('app.url'), '/').'/v1/mandaditos/driver-documents',
            'visibility' => 'private', 'throw' => true,
        ]]);
        \Illuminate\Support\Facades\Route::get('/v1/mandaditos/driver-documents/{path}',
            fn (\Illuminate\Http\Request $request, string $path) => app(\App\Services\MandaditosDriverDocuments::class)->show($path, $request))
            ->middleware('fleetbase.api');

        \Fleetbase\FleetOps\Support\DriverMatching::addFilter('mandaditos', function ($query, $order) {
            if ($order->type === 'mandaditos') {
                app(\App\Services\MandaditosLogistics::class)->filterEligible($query, $order->company_uuid);
            }
        });

        if (DIRECTORY_SEPARATOR === '\\') {
            $provider = $this->app->getProvider(\Fleetbase\FleetOps\Providers\FleetOpsServiceProvider::class);
            if ($provider) {
                // Core's package discovery parses Unix path separators.
                $source = dirname((new \ReflectionClass($provider))->getFileName(), 2);
                $provider->registerExpansionsFrom($source . '/Expansions', 'Fleetbase\\FleetOps\\Expansions\\');
            }
        }
    }

    /**
     * Detect the moment Laravel's transaction counter stops agreeing with the MySQL session.
     *
     * Laravel decides whether to issue a COMMIT from its own integer counter
     * (ManagesTransactions::commit(), and the inline twin inside transaction()),
     * while PDO decides whether a COMMIT is legal from the server's
     * SERVER_STATUS_IN_TRANS flag. If anything ends the server-side transaction
     * without going through the Connection - an implicit commit from DDL, or a
     * second PDO handle aliasing the same persistent MySQL session - the counter
     * keeps saying "1". Every statement issued since BEGIN is then already
     * durable, and the eventual commit throws "There is no active transaction",
     * so the caller reports failure for a write that landed.
     *
     * This logs the divergence at the statement that caused it, which is the
     * only place the culprit is still identifiable.
     */
    protected function configureTransactionTripwire(): void
    {
        if (!env('DB_TXN_TRIPWIRE_ENABLED', false)) {
            return;
        }

        // One report per transaction, not one per worker: a worker serves up to
        // --max-requests before it recycles, and a single latched flag would hide
        // every occurrence after the first.
        Event::listen(TransactionBeginning::class, function (TransactionBeginning $event) {
            if ($event->connection->transactionLevel() === 1) {
                static::$divergenceReported = false;
            }
        });

        // Subscribe through the dispatcher rather than DB::listen(): the facade resolves the default
        // connection, and the spatial MysqlConnection opens a PDO handle in its constructor, so
        // DB::listen() would connect to MySQL on every boot - including `artisan package:discover`
        // during `composer install`, where no database is reachable.
        Event::listen(QueryExecuted::class, function (QueryExecuted $query) {
            $this->recordStatement($query->sql);

            if ($query->connection->transactionLevel() < 1) {
                return;
            }

            $pdo = $query->connection->getRawPdo();

            if (!$pdo instanceof \PDO || $pdo->inTransaction()) {
                return;
            }

            $this->reportTransactionDivergence($query->connection, 'after-statement', $query->sql);
        });

        // Backstop: the divergence may be caused by something we never see as a
        // query of ours (another PDO handle on the same session). This catches it
        // immediately before the doomed COMMIT.
        Event::listen(TransactionCommitting::class, function (TransactionCommitting $event) {
            $pdo = $event->connection->getRawPdo();

            if ($pdo instanceof \PDO && !$pdo->inTransaction()) {
                $this->reportTransactionDivergence($event->connection, 'at-commit', null);
            }
        });
    }

    protected function recordStatement(string $sql): void
    {
        static::$recentStatements[] = Str::limit(preg_replace('/\s+/', ' ', $sql), 200);

        if (count(static::$recentStatements) > 25) {
            array_shift(static::$recentStatements);
        }
    }

    protected function reportTransactionDivergence(Connection $connection, string $phase, ?string $sql): void
    {
        // One report per worker pass. Re-entrancy guard as well: the CONNECTION_ID()
        // lookup below is itself a query and would otherwise trip the listener.
        if (static::$divergenceReported) {
            return;
        }

        static::$divergenceReported = true;

        $pdo = $connection->getRawPdo();

        try {
            $mysqlConnectionId = $pdo instanceof \PDO
                ? $pdo->query('SELECT CONNECTION_ID()')->fetchColumn()
                : null;
        } catch (\Throwable $e) {
            $mysqlConnectionId = 'unavailable: ' . $e->getMessage();
        }

        Log::error('[db:txn:divergence] transaction ended outside the Connection', [
            'phase'               => $phase,
            'statement'           => $sql === null ? null : Str::limit(preg_replace('/\s+/', ' ', $sql), 300),
            'connection'          => $connection->getName(),
            'transaction_level'   => $connection->transactionLevel(),
            'pdo_object_id'       => $pdo instanceof \PDO ? spl_object_id($pdo) : null,
            'connection_object_id'=> spl_object_id($connection),
            'mysql_connection_id' => $mysqlConnectionId,
            'recent_statements'   => static::$recentStatements,
            'trace'               => $this->applicationTrace(),
        ]);
    }

    protected function applicationTrace(): array
    {
        return collect(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 60))
            ->map(fn ($frame) => ($frame['file'] ?? '?') . ':' . ($frame['line'] ?? '?'))
            ->values()
            ->all();
    }

    protected function configureOutboundHttpLogging(): void
    {
        if (!env('HTTP_CLIENT_TRACE_ENABLED', false)) {
            return;
        }

        Http::globalMiddleware(function (callable $handler) {
            return function (RequestInterface $request, array $options) use ($handler) {
                $id      = (string) Str::uuid();
                $started = microtime(true);

                Log::info('[http:out:start]', [
                    'id'              => $id,
                    'method'          => $request->getMethod(),
                    'url'             => $this->redactOutboundHttpUrl((string) $request->getUri()),
                    'timeout'         => $options['timeout'] ?? null,
                    'connect_timeout' => $options['connect_timeout'] ?? null,
                    'trace'           => $this->outboundHttpTrace(),
                ]);

                return $handler($request, $options)->then(
                    function ($response) use ($id, $started) {
                        Log::info('[http:out:finish]', [
                            'id'         => $id,
                            'status'     => $response->getStatusCode(),
                            'elapsed_ms' => $this->elapsedMilliseconds($started),
                        ]);

                        return $response;
                    },
                    function ($reason) use ($id, $started) {
                        Log::warning('[http:out:error]', [
                            'id'         => $id,
                            'elapsed_ms' => $this->elapsedMilliseconds($started),
                            'error'      => $reason instanceof \Throwable ? $reason->getMessage() : (string) $reason,
                        ]);

                        if ($reason instanceof \Throwable) {
                            throw $reason;
                        }

                        throw new \RuntimeException((string) $reason);
                    }
                );
            };
        });
    }

    protected function redactOutboundHttpUrl(string $url): string
    {
        return preg_replace('/([?&](?:token|access_token|api_key|apikey|key|secret|signature)=)[^&#]*/i', '$1[redacted]', $url) ?? $url;
    }

    protected function outboundHttpTrace(): array
    {
        return collect(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 20))
            ->filter(function ($frame) {
                $file = $frame['file'] ?? null;

                return $file && !str_contains($file, '/vendor/');
            })
            ->map(fn ($frame) => $frame['file'] . ':' . ($frame['line'] ?? '?'))
            ->values()
            ->take(8)
            ->all();
    }

    protected function elapsedMilliseconds(float $started): int
    {
        return (int) ((microtime(true) - $started) * 1000);
    }
}

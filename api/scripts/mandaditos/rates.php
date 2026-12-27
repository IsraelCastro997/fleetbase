<?php

use App\Services\MandaditosRateCalculator;
use App\Services\MandaditosRates;
use Fleetbase\FleetOps\Models\Order;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

extract(require __DIR__.'/bootstrap-test.php');
set_exception_handler(function (Throwable $failure): void {
    fwrite(STDERR, get_class($failure).': '.$failure->getMessage().PHP_EOL);
    exit(1);
});
if (!Schema::hasColumn('orders', 'mandaditos_rate_ready')) {
    (require dirname(__DIR__, 2).'/database/migrations/2026_12_17_000003_create_mandaditos_rates.php')->up();
}
function check(bool $assertion, string $description): void
{
    if (!$assertion) throw new RuntimeException($description);
}
function refusal(callable $test, int $code): void
{
    try {
        $test();
    } catch (Symfony\Component\HttpKernel\Exception\HttpException $e) {
        check($e->getStatusCode() === $code, 'Wrong HTTP refusal status');
        return;
    }
    throw new RuntimeException('Expected an HTTP refusal');
}
$calculator = app(MandaditosRateCalculator::class);
$weights = array_fill_keys(MandaditosRateCalculator::FACTORS, 0);
$weights['products'] = 1;
$rules = $calculator->normalizeRules(['weights' => $weights, 'minimum_scores' => [2, 3, 4, 5]]);
$facts = ['products' => 1, 'stores' => 2, 'wait_minutes' => 0, 'weight_grams' => 0, 'volume_cm3' => 0, 'fragile' => false, 'urgent' => false];
foreach (MandaditosRateCalculator::AMOUNTS as $i => $amount) {
    $input = array_replace($facts, ['products' => $i + 1]);
    $first = $calculator->calculate($input, $rules, false);
    check($first['amount_cents'] === $amount && $first === $calculator->calculate($input, $rules, false), 'Expected deterministic tier');
}
refusal(fn () => $calculator->calculate($facts, null, false), 409);
try {
    $calculator->calculate([], $rules, false);
    throw new RuntimeException('Incomplete quote accepted');
} catch (Illuminate\Validation\ValidationException) {}
check($calculator->calculate([], null, true)['amount_cents'] === 2500, 'Fixed business does not require complexity rules');
echo "Calculator: five tiers, exact replay, fixed business and incomplete inputs PASS\n";

$template = Order::withoutGlobalScopes()->where('company_uuid', $company)->where('type', 'mandaditos')
    ->whereNotNull('payload_uuid')->get()->first(fn ($candidate) => $candidate->payload?->getPickupOrFirstWaypoint() && $candidate->payload?->getDropoffOrLastWaypoint()
        && $candidate->payload->getPickupOrFirstWaypoint()->uuid !== $candidate->payload->getDropoffOrLastWaypoint()->uuid);
check($template !== null, 'An existing fictional order with pickup and dropoff is required.');
$row = $template->getAttributes();
unset($row['id'], $row['mandaditos_active_driver']);
$uuid = Str::uuid()->toString();
$actor = Fleetbase\Models\User::withoutGlobalScopes()->where('company_uuid', $company)->where('email', 'operador@mandaditos.test')->firstOrFail()->uuid;
session(['user' => $actor]);
$controller = app(App\Http\Controllers\MandaditosRateController::class);
$publication = $controller->rules(Illuminate\Http\Request::create('/int/v1/mandaditos/rate-rules', 'POST', $rules), $calculator);
check($publication->getStatusCode() === 201, 'The authorized test rule was not published.');
$version = $publication->getData(true)['version'];
$replay = $controller->rules(Illuminate\Http\Request::create('/int/v1/mandaditos/rate-rules', 'POST', $rules), $calculator);
check($replay->getStatusCode() === 200 && $replay->getData(true)['version'] === $version, 'Replayed publication created a duplicate version.');
DB::table('orders')->insert(array_replace($row, [
    'uuid' => $uuid, 'public_id' => 'order_'.Str::lower(Str::random(12)), 'internal_id' => 'F03-'.Str::random(10),
    'tracking_number_uuid' => null, 'customer_uuid' => null, 'driver_assigned_uuid' => null, 'deleted_at' => null,
    'status' => 'created', 'dispatched' => false, 'started' => false, 'dispatched_at' => null, 'started_at' => null,
    'mandaditos_rate_ready' => false, 'mandaditos_rate_pending' => false,
]));
try {
    $order = Order::withoutGlobalScopes()->whereKey($uuid)->firstOrFail();
    $rates = app(MandaditosRates::class);
    refusal(fn () => $rates->requireConfirmation($order), 409);
    try {
        DB::table('orders')->where('uuid', $uuid)->update(['dispatched' => true]);
        throw new RuntimeException('SQL dispatch without confirmation succeeded');
    } catch (Illuminate\Database\QueryException $e) {
        check((int) ($e->errorInfo[1] ?? 0) === 3819, 'Unexpected SQL error');
    }
    unset($facts['stores']);
    $quoteInput = ['request_key' => 'quote', 'action' => 'quote', 'facts' => $facts];
    $quote = $rates->change($order, $actor, $quoteInput);
    check($quote['amount_cents'] === 2500 && $quote['snapshot']['rule_version'] === $version, 'Quote snapshot missing');
    check($rates->change($order, $actor, $quoteInput) === $quote, 'Idempotency failed');
    refusal(fn () => $rates->change($order, $actor, array_replace($quoteInput, ['facts' => ['products' => 2]])), 409);
    refusal(fn () => $rates->requireConfirmation($order), 409);
    $confirmed = $rates->change($order, $actor, ['request_key' => 'confirmation', 'action' => 'confirmed', 'expected_id' => $quote['id'], 'reference' => 'Confirmación ficticia']);
    $rates->requireConfirmation($order->fresh());
    DB::table('orders')->where('uuid', $uuid)->update(['dispatched' => true, 'started' => true, 'status' => 'at_store']);
    $adjustment = $rates->change($order, $actor, ['request_key' => 'adjustment', 'action' => 'adjustment', 'facts' => array_replace($facts, ['products' => 4]), 'reason' => 'Prueba']);
    check($adjustment['amount_cents'] === 4000 && $adjustment['snapshot']['rule_version'] === $version, 'Adjustment did not preserve original rules');
    refusal(fn () => $rates->requireConfirmation($order->fresh()), 409);
    refusal(fn () => $domain->transition($order->fresh(), 'at_store', 'shopping'), 409);
    try {
        DB::table('orders')->where('uuid', $uuid)->update(['status' => 'purchased']);
        throw new RuntimeException('SQL purchase without adjustment confirmation succeeded');
    } catch (Illuminate\Database\QueryException $e) {
        check((int) ($e->errorInfo[1] ?? 0) === 3819, 'Unexpected SQL purchase error');
    }
    $corrected = $rates->change($order, $actor, ['request_key' => 'correction', 'action' => 'correction', 'expected_id' => $adjustment['id'], 'amount_cents' => 3500, 'reason' => 'Corrección ficticia']);
    check($corrected['snapshot']['previous_amount_cents'] === 4000 && $corrected['actor_uuid'] === $actor, 'Correction history missing');
    refusal(fn () => $rates->change($order, $actor, ['request_key' => 'stale', 'action' => 'confirmed', 'expected_id' => $confirmed['id'], 'reference' => 'Obsoleta']), 409);
    $rates->change($order, $actor, ['request_key' => 'confirmed-correction', 'action' => 'confirmed', 'expected_id' => $corrected['id'], 'reference' => 'Nueva confirmación ficticia']);
    $rates->requireConfirmation($order->fresh());
    $domain->transition($order->fresh(), 'at_store', 'shopping');
    $log = $rates->history($order);
    check(count($log) === 5 && $log[0]['amount_cents'] === 3500, 'History or effective rate is incorrect');
    echo "MySQL: snapshot, idempotency, dispatch, adjustment, purchase guard, correction and stale confirmation PASS\n";
} finally {
    DB::table('mandaditos_rate_events')->where('order_uuid', $uuid)->delete();
    DB::table('orders')->where('uuid', $uuid)->delete();
    DB::table('mandaditos_rate_rules')->where('company_uuid', $company)->where('version', $version)->delete();
}

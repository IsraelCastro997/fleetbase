<?php

use App\Services\MandaditosEvidence;
use App\Services\MandaditosFinance;
use App\Services\MandaditosFinanceCalendar;
use App\Services\MandaditosPaymentReceipts;
use Illuminate\Http\Request;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

$skipRaces = true;
require __DIR__.'/concurrency.php';
if (!Schema::hasTable('mandaditos_finance_movements')) {
    (require dirname(__DIR__, 2).'/database/migrations/2026_12_17_000004_create_mandaditos_finance.php')->up();
}
if (!Schema::hasTable('mandaditos_finance_policies')) {
    (require dirname(__DIR__, 2).'/database/migrations/2026_12_17_000005_version_mandaditos_finance_policy.php')->up();
}
session(['user' => $admin->uuid]);
config(['filesystems.disks.mandaditos_payment_receipts.root' => $testRoot.'/finance-receipts']);
config(['filesystems.disks.mandaditos_evidence.root' => $testRoot.'/finance-evidence']);
$finance = app(MandaditosFinance::class);
$calendar = app(MandaditosFinanceCalendar::class);
$receipts = app(MandaditosPaymentReceipts::class);
$reader = app(App\Services\MandaditosReceiptReader::class);
check($reader->parse("IMPORTE: $5.00 MXN\nCLABE: 123456789012345679") === ['amount_cents' => 500, 'destination' => '123456789012345679'], 'OCR fields were not parsed as integer cents.');
check($reader->parse("IMPORTE: $5.00 MXN\nTOTAL: $6.00 MXN")['amount_cents'] === null, 'Ambiguous OCR chose an amount.');
$driver = $drivers->first();
$driverId = $driver->uuid;
$tables = ['mandaditos_payment_receipts', 'mandaditos_finance_movements', 'mandaditos_finance_notices', 'mandaditos_finance_closures',
    'mandaditos_finance_settings', 'mandaditos_finance_policies', 'mandaditos_bank_accounts'];
foreach ($tables as $table) DB::table($table)->where('company_uuid', $company)->delete();
DB::table('notifications')->where('notifiable_id', $driverId)->where('type', App\Notifications\MandaditosDebtNotice::class)->delete();
resetDrivers();
$baseline = CarbonImmutable::parse('2026-12-17 19:00:00', 'UTC');
travelFinance($baseline);

function travelFinance(CarbonImmutable $instant): void {
    Illuminate\Support\Carbon::setTestNow($instant);
    CarbonImmutable::setTestNow($instant);
}
function refuseFinance(callable $step, int $code): void {
    try { $step(); }
    catch (HttpExceptionInterface $error) { check($error->getStatusCode() === $code, 'Wrong refusal code'); return; }
    catch (Illuminate\Validation\ValidationException) { check($code === 422, 'Unexpected validation failure'); return; }
    throw new RuntimeException('Unexpected acceptance.');
}

$order = fixture();
DB::table('orders')->where('uuid', $order->uuid)->update(['status' => 'enroute', 'started' => true, 'driver_assigned_uuid' => $driverId, 'mandaditos_rate_ready' => true]);
$order->refresh();
DB::table('mandaditos_rate_events')->insert([
    'company_uuid' => $company, 'order_uuid' => $order->uuid, 'actor_uuid' => $admin->uuid,
    'request_key' => 'f04-test-confirmed', 'fingerprint' => hash('sha256', $order->uuid), 'action' => 'confirmed', 'amount_cents' => 2500,
    'snapshot' => json_encode(['earnings_basis_points' => 8000, 'finance_policy_version' => 1], JSON_THROW_ON_ERROR), 'created_at' => now(),
]);
check($finance->earnings(2500, []) === null, 'Undefined policy produced earnings.');
$finance->reportCash($order, $driver->user_uuid, $driverId, [
    'request_key' => Str::uuid()->toString(), 'products_cents' => 4000, 'cash_cents' => 6500,
]);
$png = imagecreatetruecolor(10, 10);
ob_start(); imagepng($png); $image = base64_encode(ob_get_clean()); imagedestroy($png);
$request = Request::create('/v1/orders/'.$order->public_id.'/capture-photo', 'POST', ['photos' => [$image], 'data' => ['activity_code' => 'completed']]);
$proof = $domain->atomic($company, fn () => app(MandaditosEvidence::class)->capture($order, $request, null));
$completion = array_replace(job($order, $driver), [
    'path' => '/v1/orders/'.$order->public_id.'/update-activity', 'method' => 'PATCH',
    'body' => ['activity' => ['code' => 'completed'], 'proof' => $proof->public_id],
]);
$results = race([$completion, $completion]);
check(in_array(200, array_column($results, 'status'), true) && $order->fresh()->status === 'completed', 'Concurrent completion failed: '.json_encode(array_column($results, 'status')));
$domain->atomic($company, fn () => $finance->completed($order->fresh()));
check($finance->balance($company, $driverId) === 500, 'Expected one delivery debt');
$posted = $finance->movements($company, $driverId)->where('kind', 'delivery')->first();
check($posted->products_cents === 4000 && $posted->cash_cents === 6500 && $posted->rate_cents === 2500 && $posted->earnings_cents === 2000,
    'Expected separate exact cash, product cost, confirmed rate, and earnings from the frozen policy.');
$cancelled = fixture();
$domain->atomic($company, fn () => $cancelled->forceFill(['status' => 'canceled'])->save());
check($finance->movements($company)->where('order_uuid', $cancelled->uuid)->count() === 0, 'Canceled order was charged.');
echo "Delivery, cash, idempotent debt and cancellation PASS\n";

$a = $finance->bankChange($company, $admin->uuid, ['action' => 'create', 'bank' => 'Banco ficticio A', 'holder' => 'Prueba', 'destination' => '123456789012345678']);
$b = $finance->bankChange($company, $admin->uuid, ['action' => 'create', 'bank' => 'Banco ficticio B', 'holder' => 'Prueba', 'destination' => '123456789012345679']);
$finance->bankChange($company, $admin->uuid, ['action' => 'primary', 'account_uuid' => $a]);
$finance->bankChange($company, $admin->uuid, ['action' => 'primary', 'account_uuid' => $b]);
check($finance->account($company)['uuid'] === $b, 'The current account was not changed.');
check(!str_contains(DB::table('mandaditos_bank_accounts')->where('uuid', $b)->value('encrypted_destination'), '123456789012345679'), 'Destination stored unencrypted.');
$input = ['bank_uuid' => $b, 'claimed_cents' => 500, 'image' => $image];
refuseFinance(fn () => $receipts->upload($company, $driverId, $driver->user_uuid, array_replace($input, ['image' => 'invalid'])), 422);
$id = $receipts->upload($company, $driverId, $driver->user_uuid, $input);
check(Storage::disk(MandaditosPaymentReceipts::DISK)->exists($id.'.png'), 'Private image was not stored.');
refuseFinance(fn () => $receipts->upload($company, $driverId, $driver->user_uuid, $input), 409);
refuseFinance(fn () => $receipts->review($company, $id, $admin->uuid, ['action' => 'confirm', 'bank_credit_verified' => true, 'bank_reference' => 'F04-TEST']), 409);
refuseFinance(fn () => $receipts->review($company, $id, $admin->uuid, ['action' => 'review', 'verified_cents' => 499, 'destination' => '123456789012345679']), 422);
$receipts->review($company, $id, $admin->uuid, ['action' => 'review', 'verified_cents' => 500, 'destination' => '123456789012345679']);
check($finance->balance($company, $driverId) === 500, 'Receipt review altered the balance.');
refuseFinance(fn () => $receipts->review($company, $id, $admin->uuid, ['action' => 'confirm', 'bank_reference' => 'F04-NO-ATTESTATION']), 422);

$financeController = app(App\Http\Controllers\MandaditosFinanceController::class);
$policyRequest = Request::create('/int/v1/mandaditos/finance/policy', 'POST', [
    'day_one_at' => '09:00', 'day_two_at' => '09:00', 'block_at' => '00:00',
]);
check($financeController->policy($policyRequest)->getData(true)['policy']['version'] === 1, 'Policy version was not published.');
check($financeController->policy($policyRequest)->getData(true)['policy']['version'] === 1, 'Policy replay duplicated the version.');
foreach ([1, 2, 3] as $days) {
    $instant = $baseline->addDays($days);
    travelFinance($instant);
    $calendar->tick($company, $instant);
    $calendar->tick($company, $instant);
}
check(DB::table('mandaditos_finance_notices')->where('company_uuid', $company)->where('driver_uuid', $driverId)->whereIn('kind', ['reminder_1','reminder_2'])->count() === 2,
    'Expected two nonduplicated reminders.');
check(DB::table('notifications')->where('notifiable_id', $driverId)->where('type', App\Notifications\MandaditosDebtNotice::class)
    ->whereIn('data->event', ['mandaditos_debt_reminder_1', 'mandaditos_debt_reminder_2'])->count() === 2, 'Reminders were not delivered once to the Navigator inbox.');
check(DB::table('mandaditos_finance_closures')->where('company_uuid', $company)->where('business_date', '2026-12-17')->exists(), 'Closing snapshot missing.');
check($driver->fresh()->mandaditos_finance_blocked && !$domain->eligible($driver->fresh()), 'Overdue driver remained eligible.');
$receipts->review($company, $id, $admin->uuid, ['action' => 'confirm', 'bank_credit_verified' => true, 'bank_reference' => 'F04-TEST']);
$receipts->review($company, $id, $admin->uuid, ['action' => 'confirm', 'bank_credit_verified' => true, 'bank_reference' => 'F04-TEST']);
check($finance->balance($company, $driverId) === 0 && !$driver->fresh()->mandaditos_finance_blocked, 'Effective payment did not clear the debt restriction.');
check($finance->movements($company, $driverId)->where('kind', 'payment')->count() === 1, 'Duplicate payment posted.');
$correction = ['request_key' => Str::uuid()->toString(), 'delta_cents' => 100, 'reason' => 'Ajuste ficticio'];
$movement = $finance->correct($company, $driverId, $admin->uuid, $correction);
check($finance->correct($company, $driverId, $admin->uuid, $correction)->id === $movement->id, 'Correction replay duplicated a movement.');
$audit = json_decode($movement->details, true, flags: JSON_THROW_ON_ERROR);
check($audit['before_cents'] === 0 && $audit['after_cents'] === 100 && $movement->actor_uuid === $admin->uuid, 'Correction audit missing.');
$finance->correct($company, $driverId, $admin->uuid, ['request_key' => Str::uuid()->toString(), 'delta_cents' => -100, 'reason' => 'Reversión ficticia']);
check($finance->balance($company, $driverId) === 0, 'Reversal did not restore the balance.');
$finance->correct($company, $driverId, $admin->uuid, ['request_key' => Str::uuid()->toString(), 'delta_cents' => 500, 'reason' => 'Saldo ficticio adicional']);
$png = imagecreatetruecolor(11, 11);
ob_start(); imagepng($png); $otherImage = base64_encode(ob_get_clean()); imagedestroy($png);
$duplicatePayment = $receipts->upload($company, $driverId, $driver->user_uuid, array_replace($input, ['image' => $otherImage]));
$receipts->review($company, $duplicatePayment, $admin->uuid, ['action' => 'review', 'verified_cents' => 500, 'destination' => '123456789012345679']);
refuseFinance(fn () => $receipts->review($company, $duplicatePayment, $admin->uuid, ['action' => 'confirm', 'bank_credit_verified' => true, 'bank_reference' => 'F04-TEST']), 409);
check($finance->balance($company, $driverId) === 500, 'Reused bank reference changed the balance.');
check(!$receipts->query(Str::uuid()->toString())->where('uuid', $duplicatePayment)->exists(), 'Receipt crossed tenant scope.');
echo "Bank accounts, private receipts, separate review and confirmation, notices, closing and eligibility PASS\n";

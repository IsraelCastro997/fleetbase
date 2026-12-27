<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class MandaditosPaymentReceipts
{
    public const DISK = 'mandaditos_payment_receipts';

    public function __construct(private MandaditosFinance $finance) {}

    public function query(string $company, ?string $driver = null)
    {
        return DB::table('mandaditos_payment_receipts')->where('company_uuid', $company)
            ->when($driver, fn ($q) => $q->where('driver_uuid', $driver));
    }

    public function upload(string $company, string $driver, string $actor, array $input): string
    {
        $image = app(MandaditosEvidence::class)->image(preg_replace('#^data:image/(png|jpeg);base64,#i', '', $input['image']));
        $digest = hash('sha256', $image);
        $id = Str::uuid()->toString();
        $storage = Storage::disk(self::DISK);
        try {
            return app(MandaditosLogistics::class)->atomic($company, function () use ($company, $driver, $actor, $input, $id, $storage, $digest, $image) {
                $account = $this->finance->account($company, $input['bank_uuid'], false);
                $wasPrimaryForNotice = DB::table('mandaditos_finance_notices')->where('company_uuid', $company)->where('driver_uuid', $driver)
                    ->where('snapshot->account_uuid', $input['bank_uuid'])->exists();
                abort_unless($account && ($wasPrimaryForNotice || $this->finance->settings($company)?->primary_account_uuid === $account['uuid']), 422, 'Cuenta de destino no autorizada.');
                abort_if($this->finance->balance($company, $driver) < (int) $input['claimed_cents'], 422, 'El importe excede el saldo pendiente.');
                abort_if($this->query($company)->where('digest', $digest)->exists(), 409, 'El comprobante ya existe.');
                $storage->put($id.'.png', $image, 'private');
                DB::table('mandaditos_payment_receipts')->insert([
                    'uuid' => $id, 'company_uuid' => $company, 'driver_uuid' => $driver, 'bank_uuid' => $account['uuid'],
                    'actor_uuid' => $actor, 'digest' => $digest, 'claimed_cents' => (int) $input['claimed_cents'], 'created_at' => now(),
                ]);
                return $id;
            });
        } catch (\Throwable $error) {
            if ($storage->exists($id.'.png') && !$this->query($company)->where('uuid', $id)->exists()) {
                $storage->delete($id.'.png');
            }
            throw $error;
        }
    }

    public function review(string $company, string $id, string $actor, array $input): object
    {
        return app(MandaditosLogistics::class)->atomic($company, function () use ($company, $id, $actor, $input) {
            $receipt = $this->query($company)->where('uuid', $id)->lockForUpdate()->firstOrFail();
            $action = $input['action'];
            if ($action === 'confirm') {
                abort_unless(in_array($input['bank_credit_verified'] ?? false, [true, 1, '1', 'true', 'yes', 'on'], true), 422,
                    'Confirma que verificaste el abono efectivo en la cuenta bancaria.');
            }
            if ($action === 'confirm' && $receipt->status === 'confirmed') {
                abort_unless($receipt->bank_reference === Str::upper(trim($input['bank_reference'])), 409, 'El pago ya tiene otra referencia.');
                return $receipt;
            }
            if ($action === 'confirm') {
                abort_unless($receipt->status === 'reviewed', 409, 'Revisa primero el comprobante.');
                $reference = Str::upper(trim($input['bank_reference']));
                abort_if($this->query($company)->where('bank_uuid', $receipt->bank_uuid)->where('bank_reference', $reference)->exists(), 409, 'El abono bancario ya se registró.');
                $amount = (int) $receipt->verified_cents;
                abort_if($amount < 1 || $amount > $this->finance->balance($company, $receipt->driver_uuid), 409, 'El abono excede el saldo pendiente.');
                DB::table('mandaditos_finance_movements')->insert([
                    'company_uuid' => $company, 'driver_uuid' => $receipt->driver_uuid, 'actor_uuid' => $actor,
                    'key' => 'payment:'.$id, 'kind' => 'payment', 'debt_cents' => -$amount, 'created_at' => now(),
                    'details' => json_encode(['receipt_uuid' => $id, 'bank_uuid' => $receipt->bank_uuid, 'bank_reference' => $reference], JSON_THROW_ON_ERROR),
                ]);
                $changes = ['status' => 'confirmed', 'bank_reference' => $reference, 'confirmer_uuid' => $actor, 'confirmed_at' => now()];
            } else {
                abort_unless(in_array($receipt->status, ['pending', 'reviewed'], true), 409, 'El comprobante ya se cerró.');
                if ($action === 'review') {
                    $account = $this->finance->account($company, $receipt->bank_uuid, false);
                    abort_unless($account && hash_equals($account['destination'], $input['destination']) &&
                        (int) $input['verified_cents'] === (int) $receipt->claimed_cents, 422, 'El importe o cuenta no coincide con el comprobante registrado.');
                }
                $changes = ['status' => $action === 'review' ? 'reviewed' : 'rejected',
                    'verified_cents' => $action === 'review' ? (int) $input['verified_cents'] : null,
                    'reviewer_uuid' => $actor, 'reviewed_at' => now(), 'note' => $input['note'] ?? null];
            }
            $this->query($company)->where('uuid', $id)->update($changes);
            if ($action === 'confirm') app(MandaditosFinanceCalendar::class)->refreshBlock($company, $receipt->driver_uuid, CarbonImmutable::now());
            return $this->query($company)->where('uuid', $id)->firstOrFail();
        });
    }
}

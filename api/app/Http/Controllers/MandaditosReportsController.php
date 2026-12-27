<?php

namespace App\Http\Controllers;

use App\Services\MandaditosReports;
use App\Services\MandaditosFinance;
use Fleetbase\Attributes\SkipAuthorizationCheck;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Support\DriverToken;
use Fleetbase\Models\User;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class MandaditosReportsController extends Controller
{
    private function admin(): User
    {
        $admin = User::withoutGlobalScopes()->whereKey(session('user'))->where('company_uuid', session('company'))->whereNull('deleted_at')->first();
        abort_unless(!DriverToken::driver() && $admin?->isAdmin(), 403);
        return $admin;
    }

    private function report(Request $request): array
    {
        $admin = $this->admin();
        $data = $request->validate(['from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d|after_or_equal:from']);
        abort_if(\Carbon\CarbonImmutable::parse($data['from'])->diffInDays(\Carbon\CarbonImmutable::parse($data['to'])) > 366, 422, 'Consulta como máximo un año.');
        return app(MandaditosReports::class)->overview($admin->company_uuid, $data['from'], $data['to']);
    }

    #[SkipAuthorizationCheck]
    public function show(Request $request)
    {
        return response()->json($this->report($request))->header('Cache-Control', 'private, no-store');
    }

    #[SkipAuthorizationCheck]
    public function export(Request $request)
    {
        $report = $this->report($request);
        $company = session('company');
        $start = \Carbon\CarbonImmutable::parse($report['from'], MandaditosFinance::ZONE)->startOfDay()->utc();
        $end = \Carbon\CarbonImmutable::parse($report['to'], MandaditosFinance::ZONE)->addDay()->startOfDay()->utc();
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet()->setTitle('Repartidores');
        $sheet->fromArray(['Repartidor', 'Nombre', 'Entregas', 'Ganancia centavos', 'Ganancias pendientes', 'Saldo centavos'], null, 'A1');
        foreach ($report['drivers'] as $index => $driver) {
            foreach (array_values($driver) as $column => $value) {
                $sheet->setCellValueExplicitByColumnAndRow($column + 1, $index + 2, $value, is_int($value) ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
            }
        }
        foreach ([
            'Pedidos' => DB::table('orders')->where('company_uuid', $company)->where('type', 'mandaditos')->whereNull('deleted_at')
                ->where('created_at', '>=', $start)->where('created_at', '<', $end)
                ->select('public_id', 'internal_id', 'status', 'created_at'),
            'Pagos' => DB::table('mandaditos_payment_receipts')->where('company_uuid', $company)
                ->where('created_at', '>=', $start)->where('created_at', '<', $end)
                ->select('uuid', 'driver_uuid', 'status', 'claimed_cents', 'verified_cents', 'confirmed_at'),
        ] as $title => $query) {
            $tab = $book->createSheet()->setTitle($title);
            $rowIndex = 1;
            foreach ($query->orderBy('created_at')->cursor() as $row) {
                if ($rowIndex === 1) $tab->fromArray(array_keys((array) $row), null, 'A'.$rowIndex++);
                foreach (array_values((array) $row) as $column => $value) {
                    $tab->setCellValueExplicitByColumnAndRow($column + 1, $rowIndex, $value ?? '', is_int($value) ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
                }
                $rowIndex++;
            }
        }
        return response()->streamDownload(function () use ($book) {
            (new Xlsx($book))->save('php://output');
            $book->disconnectWorksheets();
        }, 'mandaditos-'.$report['from'].'-'.$report['to'].'.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Cache-Control' => 'private, no-store']);
    }

    #[SkipAuthorizationCheck]
    public function announce(Request $request)
    {
        $admin = $this->admin();
        $data = $request->validate(['body' => 'required|string|max:1500', 'request_key' => 'required|uuid']);
        $count = 0;
        app(\App\Services\MandaditosLogistics::class)->atomic($admin->company_uuid, function () use ($admin, $data, &$count) {
            $prior = DB::table('mandaditos_finance_notices')->where('company_uuid', $admin->company_uuid)
                ->where('key', 'announcement:'.$data['request_key'])->first();
            if ($prior) {
                abort_unless((json_decode($prior->snapshot, true)['body'] ?? null) === $data['body'], 409, 'La clave del aviso ya se utilizó con otro texto.');
                return;
            }
            $drivers = Driver::withoutGlobalScopes()->where('company_uuid', $admin->company_uuid)->whereNull('deleted_at')->get();
            foreach ($drivers as $driver) {
                $count += DB::table('mandaditos_finance_notices')->insertOrIgnore([
                    'company_uuid' => $admin->company_uuid, 'driver_uuid' => $driver->uuid,
                    'key' => 'announcement:'.$data['request_key'], 'kind' => 'announcement',
                    'snapshot' => json_encode(['body' => $data['body'], 'actor_uuid' => $admin->uuid]),
                    'created_at' => now(),
                ]);
            }
        });
        return response()->json(['notified' => $count]);
    }
}

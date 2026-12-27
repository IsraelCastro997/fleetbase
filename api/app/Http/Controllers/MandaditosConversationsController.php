<?php

namespace App\Http\Controllers;

use App\Services\MandaditosConversations;
use App\Services\MandaditosLogistics;
use Fleetbase\Attributes\SkipAuthorizationCheck;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Support\DriverToken;
use Fleetbase\Models\User;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class MandaditosConversationsController extends Controller
{
    private function admin(): User
    {
        $user = User::withoutGlobalScopes()->whereKey(session('user'))->where('company_uuid', session('company'))
            ->whereNull('deleted_at')->first();
        abort_unless(!DriverToken::driver() && $user?->isAdmin(), 403);
        return $user;
    }

    #[SkipAuthorizationCheck]
    public function index()
    {
        $admin = $this->admin();
        return response()->json(['conversations' => DB::table('mandaditos_conversations')
            ->where('company_uuid', $admin->company_uuid)->orderByDesc('updated_at')->limit(100)->get()]);
    }

    #[SkipAuthorizationCheck]
    public function options()
    {
        $admin = $this->admin();
        $places = \Fleetbase\FleetOps\Models\Place::withoutGlobalScopes()->where('company_uuid', $admin->company_uuid)
            ->whereNull('deleted_at')->orderBy('name')->limit(500)->get(['public_id', 'name', 'street1']);
        $customers = \Fleetbase\FleetOps\Models\Customer::withoutGlobalScopes()->where('company_uuid', $admin->company_uuid)
            ->whereNull('deleted_at')->limit(500)->get(['public_id', 'name']);
        return response()->json(['places' => $places, 'customers' => $customers])->header('Cache-Control', 'private, no-store');
    }

    #[SkipAuthorizationCheck]
    public function media(string $id, string $message)
    {
        $admin = $this->admin();
        $conversation = DB::table('mandaditos_conversations')->where('company_uuid', $admin->company_uuid)->where('uuid', $id)->first();
        abort_unless($conversation, 404);
        $record = DB::table('mandaditos_chat_messages')->where('conversation_uuid', $id)->where('id', $message)->first();
        abort_unless($record, 404);
        $payload = json_decode($record->payload ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        $path = $payload['image_path'] ?? $payload['private_path'] ?? null;
        abort_unless(is_string($path) && str_starts_with($path, $admin->company_uuid.'/whatsapp/'.$id.'/') && !str_contains($path, '..'), 404);
        $disk = \Illuminate\Support\Facades\Storage::disk('mandaditos_evidence');
        abort_unless($disk->exists($path), 404);
        return response()->file($disk->path($path), ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    #[SkipAuthorizationCheck]
    public function show(string $id)
    {
        $admin = $this->admin();
        $conversation = DB::table('mandaditos_conversations')->where('company_uuid', $admin->company_uuid)->where('uuid', $id)->first();
        abort_unless($conversation, 404);
        $order = $conversation->order_uuid ? Order::withoutGlobalScopes()->where('company_uuid', $admin->company_uuid)
            ->whereKey($conversation->order_uuid)->value('public_id') : null;
        return response()->json(['conversation' => $conversation, 'order_id' => $order, 'messages' => DB::table('mandaditos_chat_messages')
            ->where('conversation_uuid', $id)->orderByDesc('id')->limit(100)->get()->reverse()->values()])
            ->header('Cache-Control', 'private, no-store');
    }

    #[SkipAuthorizationCheck]
    public function change(Request $request, string $id, MandaditosConversations $service)
    {
        $admin = $this->admin();
        $data = $request->validate([
            'action' => ['required', Rule::in(['pause', 'resume', 'reply', 'quote', 'draft', 'transcript', 'substitution', 'create_order'])],
            'order' => 'required_if:action,create_order|array:stores,destination,customer,products',
            'photo' => 'required_if:action,substitution|string|max:14500000',
            'description' => 'required_if:action,substitution|string|max:500',
            'price_cents' => 'required_if:action,substitution|integer|min:0|max:99999999',
            'body' => 'required_if:action,reply,transcript|string|max:4000',
            'order_id' => 'required_if:action,quote|string|max:64',
            'draft' => 'required_if:action,draft|array:products,stores,address,name,cash_cents',
            'draft.products' => 'sometimes|string|max:4000', 'draft.stores' => 'sometimes|string|max:1000',
            'draft.address' => 'sometimes|string|max:2000', 'draft.name' => 'sometimes|string|max:180',
            'draft.cash_cents' => 'sometimes|integer|min:0|max:99999999',
        ]);
        app(MandaditosLogistics::class)->atomic($admin->company_uuid, function () use ($admin, $id, $data, $service) {
            $conversation = DB::table('mandaditos_conversations')->where('company_uuid', $admin->company_uuid)->where('uuid', $id)->first();
            abort_unless($conversation, 404);
            if ($data['action'] === 'create_order') {
                app(\App\Services\MandaditosConversationOrders::class)->create($conversation, $data['order']);
            } elseif ($data['action'] === 'substitution') {
                $order = Order::withoutGlobalScopes()->where('company_uuid', $admin->company_uuid)
                    ->whereKey($conversation->order_uuid)->whereNull('deleted_at')->firstOrFail();
                abort_unless($order->type === 'mandaditos' && in_array($order->status, ['at_store', 'shopping'], true), 409, 'El pedido debe estar en tienda o comprando.');
                $draft = json_decode($conversation->draft, true, flags: JSON_THROW_ON_ERROR);
                abort_if(isset($draft['substitution']), 409, 'Espera la decisión de la sustitución pendiente.');
                $bytes = app(\App\Services\MandaditosEvidence::class)->image($data['photo']);
                $path = $admin->company_uuid.'/whatsapp/'.$conversation->uuid.'/'.Str::uuid().'.png';
                $disk = \Illuminate\Support\Facades\Storage::disk('mandaditos_evidence');
                abort_unless($disk->put($path, $bytes), 500);
                app(MandaditosLogistics::class)->onRollback($order, fn () => $disk->delete($path));
                try {
                    $draft['substitution'] = ['id' => (string) Str::uuid(), 'description' => $data['description'],
                        'price_cents' => $data['price_cents'], 'photo' => $path, 'order_uuid' => $order->uuid, 'actor_uuid' => $admin->uuid];
                    $service->save($conversation, ['draft' => json_encode($draft), 'step' => 'substitution', 'paused' => false]);
                    $price = $data['price_cents'];
                    $text = '['.$conversation->folio.'] Sustitución: '.$data['description'].' · $'.intdiv($price, 100).'.'.str_pad((string) ($price % 100), 2, '0', STR_PAD_LEFT).'. Responde SÍ o NO para aprobar o rechazar.';
                    DB::table('mandaditos_chat_messages')->insert(['conversation_uuid' => $conversation->uuid, 'direction' => 'out',
                        'body' => $text, 'payload' => json_encode(['image_path' => $path]), 'status' => 'pending', 'created_at' => now()]);
                } catch (\Throwable $error) {
                    $disk->delete($path);
                    throw $error;
                }
            } elseif ($data['action'] === 'pause' || $data['action'] === 'resume') {
                $service->save($conversation, ['paused' => $data['action'] === 'pause']);
            } elseif ($data['action'] === 'reply') {
                abort_unless($conversation->paused, 409, 'Toma la conversación antes de responder.');
                $service->reply($conversation, $data['body'], human: true);
            } elseif ($data['action'] === 'quote') {
                $order = Order::withoutGlobalScopes()->where('company_uuid', $admin->company_uuid)
                    ->where('public_id', $data['order_id'])->whereNull('deleted_at')->firstOrFail();
                $service->offerQuote($conversation, $order);
            } elseif ($data['action'] === 'transcript') {
                $draft = json_decode($conversation->draft, true, flags: JSON_THROW_ON_ERROR);
                $draft['transcript'] = $data['body'];
                $service->save($conversation, ['draft' => json_encode($draft), 'step' => 'transcript', 'paused' => false]);
                $service->reply($conversation, "Entendimos esta lista:\n".$data['body']."\n¿Es correcta? Responde SÍ o indica la corrección.");
            } elseif ($data['action'] === 'draft') {
                $draft = array_replace(json_decode($conversation->draft, true, flags: JSON_THROW_ON_ERROR), $data['draft']);
                $service->save($conversation, ['draft' => json_encode($draft), 'step' => 'quote', 'quote_id' => null]);
            }
        });
        return $this->show($id);
    }

    #[SkipAuthorizationCheck]
    public function simulate(Request $request, MandaditosConversations $service)
    {
        $admin = $this->admin();
        abort_unless(app()->environment(['local', 'testing', 'development']) && !config('mandaditos_whatsapp.enabled'), 404);
        $data = $request->validate(['phone' => ['required', 'string', 'regex:/^\d{7,20}$/'], 'body' => 'required|string|max:4000']);
        $service->receive($admin->company_uuid, $data['phone'], 'local-'.Str::uuid(), $data['body']);
        return $this->index();
    }
}

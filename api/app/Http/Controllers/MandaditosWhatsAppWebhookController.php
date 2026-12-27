<?php

namespace App\Http\Controllers;

use App\Services\MandaditosConversations;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

class MandaditosWhatsAppWebhookController extends Controller
{
    public function verify(Request $request)
    {
        $token = (string) config('mandaditos_whatsapp.verify_token');
        abort_unless($token !== '' && $request->query('hub_mode') === 'subscribe' &&
            hash_equals($token, (string) $request->query('hub_verify_token')), 403);
        return response((string) $request->query('hub_challenge'))->header('Content-Type', 'text/plain');
    }

    public function receive(Request $request, MandaditosConversations $conversations)
    {
        abort_if(strlen($request->getContent()) > 1048576, 413);
        $secret = (string) config('mandaditos_whatsapp.app_secret');
        abort_unless($secret !== '' && hash_equals('sha256='.hash_hmac('sha256', $request->getContent(), $secret),
            (string) $request->header('X-Hub-Signature-256')), 403);
        $company = config('mandaditos_whatsapp.company_uuid');
        abort_unless($company && config('mandaditos_whatsapp.phone_number_id'), 503);
        foreach ($request->input('entry', []) as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                $value = $change['value'] ?? [];
                if ((string) data_get($value, 'metadata.phone_number_id') !== (string) config('mandaditos_whatsapp.phone_number_id')) continue;
                foreach ($value['messages'] ?? [] as $message) {
                    $phone = $message['from'] ?? '';
                    $id = $message['id'] ?? '';
                    if (!is_string($phone) || !preg_match('/^\d{7,20}$/', $phone) || !is_string($id) || $id === '' || strlen($id) > 200) continue;
                    $type = $message['type'] ?? '';
                    $body = match ($type) {
                        'text' => data_get($message, 'text.body', ''),
                        'location' => 'Ubicación compartida',
                        'reaction' => data_get($message, 'reaction.emoji', ''),
                        'audio' => 'Nota de voz pendiente de transcripción',
                        default => 'Mensaje adjunto recibido',
                    };
                    $payload = ['type' => $type];
                    if ($type === 'location') $payload['location'] = $message['location'] ?? [];
                    if ($type === 'audio') $payload['media_id'] = data_get($message, 'audio.id');
                    if (is_string($body) && mb_strlen($body) <= 8000) $conversations->receive($company, $phone, $id, $body, $payload);
                }
                foreach ($value['statuses'] ?? [] as $status) {
                    if (!in_array($status['status'] ?? null, ['delivered', 'read', 'failed'], true)) continue;
                    $query = DB::table('mandaditos_chat_messages')->where('provider_id', $status['id'] ?? '')
                        ->where('direction', 'out')->whereIn('conversation_uuid', DB::table('mandaditos_conversations')
                            ->where('company_uuid', $company)->select('uuid'));
                    if ($status['status'] === 'delivered') $query->where('status', '!=', 'read');
                    if ($status['status'] === 'failed') $query->whereNotIn('status', ['delivered', 'read']);
                    $query->update(['status' => $status['status']]);
                }
            }
        }
        return response()->json(['received' => true]);
    }
}

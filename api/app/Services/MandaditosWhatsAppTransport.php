<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class MandaditosWhatsAppTransport
{
    public function flush(): int
    {
        if (!config('mandaditos_whatsapp.enabled')) return 0;
        $company = config('mandaditos_whatsapp.company_uuid');
        $version = config('mandaditos_whatsapp.graph_version');
        $phone = config('mandaditos_whatsapp.phone_number_id');
        $token = config('mandaditos_whatsapp.token');
        throw_unless($company && $version && $phone && $token, \RuntimeException::class, 'Configuración de WhatsApp incompleta.');
        $count = 0;
        DB::table('mandaditos_chat_messages')->where('direction', 'out')->where('status', 'sending')
            ->whereIn('conversation_uuid', DB::table('mandaditos_conversations')->where('company_uuid', $company)->select('uuid'))
            ->where('processing_at', '<', now()->subMinutes(10))->update(['status' => 'uncertain']);
        $rows = DB::table('mandaditos_chat_messages as messages')->join('mandaditos_conversations as conversations',
            'conversations.uuid', '=', 'messages.conversation_uuid')->where('conversations.company_uuid', $company)
            ->where('messages.direction', 'out')->whereIn('messages.status', ['pending', 'needs_template'])
            ->orderBy('messages.id')->limit(30)->select('messages.*', 'conversations.phone', 'conversations.last_inbound_at', 'conversations.paused')->get();
        foreach ($rows as $message) {
            $payload = $message->payload ? json_decode($message->payload, true, flags: JSON_THROW_ON_ERROR) : [];
            if ($message->paused && !($payload['human'] ?? false)) {
                DB::table('mandaditos_chat_messages')->where('id', $message->id)->whereIn('status', ['pending', 'needs_template'])->update(['status' => 'suppressed']);
                continue;
            }
            $outsideWindow = !$message->last_inbound_at || now()->diffInHours($message->last_inbound_at, true) >= 24;
            $template = config(isset($payload['image_path']) ? 'mandaditos_whatsapp.image_template_name' : 'mandaditos_whatsapp.template_name');
            if ($outsideWindow && (!$template || !config('mandaditos_whatsapp.template_language'))) {
                DB::table('mandaditos_chat_messages')->where('id', $message->id)->where('status', 'pending')->update(['status' => 'needs_template']);
                continue;
            }
            if (!DB::table('mandaditos_chat_messages')->where('id', $message->id)->whereIn('status', ['pending', 'needs_template'])->update(['status' => 'sending', 'processing_at' => now()])) continue;
            try {
                $payload = $message->payload ? json_decode($message->payload, true, flags: JSON_THROW_ON_ERROR) : [];
                $content = ['type' => 'text', 'text' => ['body' => $message->body]];
                if ($outsideWindow) {
                    $content = ['type' => 'template', 'template' => ['name' => config('mandaditos_whatsapp.template_name'),
                        'language' => ['code' => config('mandaditos_whatsapp.template_language')],
                        'components' => [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => $message->body]]]]]];
                }
                if (isset($payload['image_path'])) {
                    $bytes = \Illuminate\Support\Facades\Storage::disk('mandaditos_evidence')->get($payload['image_path']);
                    $media = Http::withToken($token)->timeout(20)->attach('file', $bytes, 'sustitucion.png')
                        ->post('https://graph.facebook.com/'.$version.'/'.$phone.'/media', ['messaging_product' => 'whatsapp', 'type' => 'image/png']);
                    $media->throw();
                    throw_unless(is_string($media->json('id')), \RuntimeException::class, 'No se recibió el identificador de la imagen.');
                    $content = ['type' => 'image', 'image' => ['id' => $media->json('id'), 'caption' => $message->body]];
                    if ($outsideWindow) {
                        $content = ['type' => 'template', 'template' => ['name' => $template,
                            'language' => ['code' => config('mandaditos_whatsapp.template_language')],
                            'components' => [
                                ['type' => 'header', 'parameters' => [['type' => 'image', 'image' => ['id' => $media->json('id')]]]],
                                ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => $message->body]]],
                            ]]];
                    }
                }
                $response = Http::withToken($token)->acceptJson()->timeout(20)->post(
                    'https://graph.facebook.com/'.$version.'/'.$phone.'/messages',
                    ['messaging_product' => 'whatsapp', 'to' => $message->phone] + $content
                );
                $providerId = $response->json('messages.0.id');
                DB::table('mandaditos_chat_messages')->where('id', $message->id)->update(
                    $response->successful() && is_string($providerId)
                        ? ['provider_id' => $providerId, 'status' => 'sent', 'sent_at' => now()]
                        : ['status' => $response->clientError() ? 'failed' : 'uncertain']
                );
                $count++;
            } catch (\Throwable) {
                // A timeout can follow an accepted send. Keep it visible for review.
                DB::table('mandaditos_chat_messages')->where('id', $message->id)->update(['status' => 'uncertain']);
            }
        }
        return $count;
    }
}

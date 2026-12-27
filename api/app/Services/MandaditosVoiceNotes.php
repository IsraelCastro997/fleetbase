<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class MandaditosVoiceNotes
{
    public function process(): void
    {
        $key = config('mandaditos_whatsapp.transcription_key');
        $model = config('mandaditos_whatsapp.transcription_model');
        if (!$key || !$model || !config('mandaditos_whatsapp.enabled')) return;
        DB::table('mandaditos_chat_messages')->where('status', 'transcribing')->where('processing_at', '<', now()->subMinutes(10))
            ->whereIn('conversation_uuid', DB::table('mandaditos_conversations')->where('company_uuid', config('mandaditos_whatsapp.company_uuid'))->select('uuid'))
            ->update(['status' => 'review_required']);
        $rows = DB::table('mandaditos_chat_messages as m')->join('mandaditos_conversations as c', 'c.uuid', '=', 'm.conversation_uuid')
            ->where('c.company_uuid', config('mandaditos_whatsapp.company_uuid'))->where('c.step', 'audio')
            ->where('c.paused', false)->where('m.direction', 'in')->where('m.status', 'received')
            ->orderBy('m.id')->limit(5)->select('m.*', 'c.company_uuid')->get();
        foreach ($rows as $row) {
            $payload = json_decode($row->payload ?? '{}', true);
            $media = $payload['media_id'] ?? null;
            if (!is_string($media) || !preg_match('/^\d+$/', $media)) continue;
            if (!DB::table('mandaditos_chat_messages')->where('id', $row->id)->where('status', 'received')->update(['status' => 'transcribing', 'processing_at' => now()])) continue;
            $disk = Storage::disk('mandaditos_evidence');
            $path = $row->company_uuid.'/whatsapp/'.$row->conversation_uuid.'/voice-'.$row->id.'.ogg';
            try {
                $token = config('mandaditos_whatsapp.token');
                $metadata = Http::withToken($token)->timeout(20)->get('https://graph.facebook.com/'.config('mandaditos_whatsapp.graph_version').'/'.$media)->throw()->json();
                $url = $metadata['url'] ?? '';
                throw_unless(parse_url($url, PHP_URL_SCHEME) === 'https' && parse_url($url, PHP_URL_HOST) === 'lookaside.fbsbx.com'
                    && ($metadata['file_size'] ?? PHP_INT_MAX) <= 10485760, \RuntimeException::class, 'Archivo de voz no permitido.');
                $disk->makeDirectory(dirname($path));
                Http::withToken($token)->timeout(30)->withOptions([
                    'allow_redirects' => false, 'sink' => $disk->path($path),
                    'progress' => function ($total, $received) { if ($received > 10485760) throw new \RuntimeException('Audio demasiado grande.'); },
                ])->get($url)->throw();
                $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($disk->path($path));
                throw_unless(in_array($mime, ['audio/ogg', 'application/ogg', 'audio/mpeg', 'audio/mp4', 'audio/x-wav', 'audio/webm', 'video/webm'], true),
                    \RuntimeException::class, 'Formato de audio inválido.');
                $extension = match ($mime) { 'audio/mpeg' => 'mp3', 'audio/mp4' => 'mp4', 'audio/x-wav' => 'wav', 'audio/webm', 'video/webm' => 'webm', default => 'ogg' };
                $response = Http::withToken($key)->timeout(90)->attach('file', $disk->get($path), 'nota.'.$extension)
                    ->post('https://api.openai.com/v1/audio/transcriptions', ['model' => $model, 'language' => 'es', 'response_format' => 'json'])->throw();
                $text = $response->json('text');
                throw_unless(is_string($text) && trim($text) !== '' && mb_strlen($text) <= 4000, \RuntimeException::class, 'Transcripción inválida.');
                app(MandaditosLogistics::class)->atomic($row->company_uuid, function () use ($row, $text, $path) {
                    $conversation = DB::table('mandaditos_conversations')->where('uuid', $row->conversation_uuid)->first();
                    if ($conversation->paused || $conversation->step !== 'audio') return;
                    $draft = json_decode($conversation->draft, true);
                    $draft['transcript'] = $text;
                    app(MandaditosConversations::class)->save($conversation, ['draft' => json_encode($draft), 'step' => 'transcript']);
                    app(MandaditosConversations::class)->reply($conversation, "Entendimos:\n".$text."\n¿Es correcto? Responde SÍ o indica la corrección.", 'voice:'.$row->id);
                    DB::table('mandaditos_chat_messages')->where('id', $row->id)->update(['status' => 'transcribed',
                        'payload' => json_encode(['type' => 'audio', 'private_path' => $path])]);
                });
            } catch (\Throwable) {
                $disk->delete($path);
                DB::table('mandaditos_chat_messages')->where('id', $row->id)->update(['status' => 'review_required']);
                DB::table('mandaditos_conversations')->where('uuid', $row->conversation_uuid)->update(['paused' => true, 'label' => 'Problema']);
            }
        }
    }
}

<?php

namespace App\Jobs;

use App\Services\Whatsapp\LiveClosingFiveFlowsService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Envia a Etapa 1 (Template Utilitário oficial fechamento_live_resumo) pela Meta WhatsApp Cloud API Direta.
 * Exclusivo Minha Mania (Matriz). Possui trava anti-duplicação interna.
 */
class SendMetaLiveClosingJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public array $backoff = [15, 60];
    public int $timeout = 60;

    public function __construct(
        public int $userId,
        public int $liveId,
        public ?string $overridePhone = null
    ) {
    }

    public function handle(LiveClosingFiveFlowsService $flows): void
    {
        // Trava anti-duplicação (ignora se for disparo de teste com overridePhone)
        if ($this->overridePhone === null) {
            $alreadySent = DB::table('whatsapp_messages')
                ->where('account_sid', 'meta_cloud')
                ->where('live_id', $this->liveId)
                ->where('user_id', $this->userId)
                ->where('direction', 'outbound')
                ->where('message_type', 'first')
                ->whereIn('status', ['queued', 'sent', 'delivered', 'read'])
                ->whereNull('error_code')
                ->exists();

            if ($alreadySent) {
                Log::info('SendMetaLiveClosingJob: já enviado anteriormente, pulando duplicidade.', [
                    'live_id' => $this->liveId,
                    'user_id' => $this->userId,
                ]);
                return;
            }
        }

        $res = $flows->sendStage1Template($this->userId, $this->liveId, $this->overridePhone);

        if (empty($res['success'])) {
            Log::warning('SendMetaLiveClosingJob: falha no envio Etapa 1 Meta Cloud API.', [
                'live_id'    => $this->liveId,
                'user_id'    => $this->userId,
                'error_code' => $res['error_code'] ?? null,
                'error'      => $res['error'] ?? null,
            ]);
        }
    }
}

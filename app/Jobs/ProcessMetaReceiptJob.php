<?php

namespace App\Jobs;

use App\Services\Whatsapp\SeverinoMetaSupervisorService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Processa imagem/PDF recebido pela Meta WhatsApp Cloud API via Gemini 2.5 Flash Multimodal.
 * Se identificar comprovante de pagamento, responde automaticamente conforme o contexto da conversa.
 */
class ProcessMetaReceiptJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;
    public int $timeout = 60;

    public function __construct(
        public int $userId,
        public ?int $liveId,
        public string $fromWaId,
        public string $relativePath,
        public string $mimeType,
        public ?string $caption = null,
        public ?string $wamid = null
    ) {
    }

    public function handle(SeverinoMetaSupervisorService $supervisor): void
    {
        $supervisor->handleInboundReceiptMedia(
            $this->userId,
            $this->liveId,
            $this->fromWaId,
            $this->relativePath,
            $this->mimeType,
            $this->caption,
            $this->wamid
        );
    }
}

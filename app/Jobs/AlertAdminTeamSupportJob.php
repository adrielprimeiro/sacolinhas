<?php

namespace App\Jobs;

use App\Services\Whatsapp\SeverinoMetaSupervisorService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Aciona o Severino para ligar (Twilio Voice) para o telefone do supervisor
 * quando uma cliente clica em "Falar com Equipe" / "Ajustar Pedido" no WhatsApp Oficial.
 */
class AlertAdminTeamSupportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;
    public int $timeout = 30;

    public function __construct(
        public int $clientUserId,
        public ?int $liveId = null,
        public string $reason = 'clicou em Falar com Equipe'
    ) {
    }

    public function handle(SeverinoMetaSupervisorService $supervisor): void
    {
        $supervisor->callAdminForTeamSupport($this->clientUserId, $this->liveId, $this->reason);
    }
}

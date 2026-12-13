<?php

namespace App\Jobs;

use App\Services\Whatsapp\OrderShippedWhatsappService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SendOrderShippedWhatsappJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public array $backoff = [60, 300, 900];
    public int $timeout = 45;

    public function __construct(public int $pedidoId)
    {
    }

    public function handle(OrderShippedWhatsappService $service): void
    {
        $res = $service->notifyOrderShipped($this->pedidoId);

        if (empty($res['success']) && empty($res['skipped'])) {
            // Se falhou (ex: oscilação Meta ou template recém-criado), libera o flag para permitir retry ou reenvio posterior
            DB::table('pedidos')
                ->where('id', $this->pedidoId)
                ->update(['rastreio_notificado_em' => null]);

            Log::warning('SendOrderShippedWhatsappJob: tentativa falhou, reagendando se houver retries.', [
                'pedido_id' => $this->pedidoId,
                'attempt'   => $this->attempts(),
                'error'     => $res['error'] ?? 'Erro desconhecido',
            ]);

            if ($this->attempts() < $this->tries) {
                $this->release($this->backoff[$this->attempts() - 1] ?? 300);
            }
        }
    }
}

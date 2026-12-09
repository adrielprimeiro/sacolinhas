<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\Ai\ChatAssistantService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ProcessChatAiReplyJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 45;

    public function __construct(
        public int $userId,
        public string $debounceToken
    ) {}

    public function handle(ChatAssistantService $assistant): void
    {
        // Debounce: se chegou outra mensagem mais recente nos últimos 6s, este job cede a vez para o mais novo
        $latestToken = Cache::get("chat_ai_debounce_user_{$this->userId}");
        if ($latestToken && $latestToken !== $this->debounceToken) {
            return;
        }

        // Lock para evitar duas respostas simultâneas para o mesmo cliente
        $lock = Cache::lock("chat_ai_lock_user_{$this->userId}", 30);
        if (!$lock->get()) {
            return;
        }

        try {
            $user = User::find($this->userId);
            if (!$user || !ChatAssistantService::shouldAutoReplyForUser($user)) {
                return;
            }

            // Garante que a última mensagem ainda é da cliente (nenhuma humana respondeu durante o delay)
            $lastMsg = DB::table('whatsapp_messages')
                ->where('user_id', $this->userId)
                ->orderByDesc('id')
                ->first(['direction', 'created_at']);

            if (!$lastMsg || $lastMsg->direction !== 'inbound') {
                return;
            }

            $result = $assistant->generateReply($user, true);
            if (empty($result['success']) || empty($result['reply'])) {
                Log::warning('ProcessChatAiReplyJob: falha ao gerar resposta', [
                    'user_id' => $this->userId,
                    'result' => $result,
                ]);
                return;
            }

            // Envia resposta (tanto respostas resolvidas quanto a mensagem educada de encaminhamento para humano)
            $sent = $assistant->sendReplyViaTwilio($user, (string) $result['reply']);

            Log::info('ProcessChatAiReplyJob: resposta IA processada', [
                'user_id' => $this->userId,
                'sent' => $sent,
                'escalated' => $result['escalated'] ?? false,
                'reason' => $result['escalation_reason'] ?? null,
                'model' => $result['model_used'] ?? null,
                'tools' => $result['tools_used'] ?? [],
            ]);
        } catch (\Throwable $e) {
            Log::error('ProcessChatAiReplyJob erro: ' . $e->getMessage(), ['user_id' => $this->userId]);
        } finally {
            $lock->release();
        }
    }
}

<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Http\Controllers\Admin\LiveVideoCutsController;
use Illuminate\Http\Request;

class GenerateLiveItemCutCommand extends Command
{
    protected $signature = 'app:generate-live-item-cut {live_id} {item_id} {--force : Força o corte mesmo se o item já tiver vídeo válido ou pedido}';
    protected $description = 'Gera o corte individual de um item de live via FFmpeg (com reaproveitamento inteligente por padrão)';

    public function handle()
    {
        $liveId = (int) $this->argument('live_id');
        $itemId = (int) $this->argument('item_id');
        $force = (bool) $this->option('force');

        $controller = new LiveVideoCutsController();
        $req = new Request([
            'smart_mode' => !$force,
        ]);
        $res = $controller->generateSingleClip($req, $liveId, $itemId);
        $data = $res->getData(true);

        if (!empty($data['success'])) {
            if (!empty($data['skipped'])) {
                $this->info("Item #{$itemId} otimizado ({$data['skip_action']}): " . ($data['message'] ?? ''));
            } else {
                $this->info("Item #{$itemId} cortado com sucesso.");
            }
            return Command::SUCCESS;
        }

        $this->error("Falha no corte do item #{$itemId}: " . ($data['message'] ?? 'Erro desconhecido.'));
        return Command::FAILURE;
    }
}

<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use App\Domains\Clube\Console\Commands\RecalcularIndicadoresClubeCommand;
use App\Jobs\PollGeminiBatchStatusJob;
use Illuminate\Support\Facades\Schedule;

// Verifica os jobs a cada 5 minutos
// Schedule::command('gemini:check-batches')->everyFiveMinutes();

// Schedule::job(new PollGeminiBatchStatusJob())->everyMinute();

// Processamento automático de cortes e vídeos do Instagram após o término da live (disparado via painel ou evento)
// Schedule::command('app:auto-process-live-video --username=de_minha_mania')
//     ->everyFiveMinutes()
//     ->withoutOverlapping();

// Monitoramento automático de comentários em YouTube Shorts e Instagram Reels (a cada 10 min)
Schedule::command('app:check-youtube-shorts-comments')
    ->everyTenMinutes()
    ->withoutOverlapping();

Schedule::command('app:check-instagram-reels-comments')
    ->everyTenMinutes()
    ->withoutOverlapping();

// Severino Cliper: Piloto Automático de publicação de cortes em horários de pico (a cada 5 min)
Schedule::command('app:severino-cliper-autopost')
    ->everyFiveMinutes()
    ->withoutOverlapping();

// Limpeza automática diária de gravações brutas (> 2 dias, YouTube mantém arquivado), cortes duplicados/substituídos, cortes de itens em pedido e miniaturas órfãs (preserva sacolinhas)
Schedule::command('lives:clean-old-recordings --days=2 --clean-duplicate-cuts --clean-sold-cuts --clean-orphan-thumbs')
    ->dailyAt('04:00')
    ->withoutOverlapping();

// Sincronizacao automatica de extratos para conciliacao (antes ficava em app/Console/Kernel.php, ignorado no Laravel 12)
Schedule::command('inter:sync --days=14')
    ->hourly()
    ->withoutOverlapping();

Schedule::command('mp:sync --days=14')
    ->hourly()
    ->withoutOverlapping();

Schedule::command('me:sync')
    ->everyThreeHours()
    ->withoutOverlapping();

// Régua inteligente de 24h pós-live via Meta WhatsApp Cloud API (Exclusivo Matriz)
// Nota: avisos de sacolinha de 30 dias (whatsapp:process-bag-reminders) permanecem pausados a pedido
Schedule::command('whatsapp:process-live-followups')
    ->everyFifteenMinutes()
    ->withoutOverlapping();

// Disparo automático de fechamento no WhatsApp 15 min após a cliente separar peças direto no site (Exclusivo Matriz)
Schedule::command('whatsapp:process-site-bag-closings')
    ->everyFiveMinutes()
    ->withoutOverlapping();

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// REGISTRO DO COMANDO DO CLUBE
Artisan::command('clube:recalcular-indicadores {--user-id= : Recalcular apenas um usuário}', function () {
    $userId = $this->option('user-id');
    
    if ($userId) {
        $this->info("Recalculando indicadores para usuário {$userId}...");
        app(\App\Domains\Clube\Services\ClubeIndicadoresService::class)->recalcularParaUsuario($userId);
        $this->info("✅ Concluído.");
    } else {
        $this->info("Recalculando indicadores para todos os clientes...");
        app(\App\Domains\Clube\Services\ClubeIndicadoresService::class)->recalcularParaTodos();
        $this->info("✅ Concluído.");
    }
})->purpose('Recalcula indicadores do clube para clientes');

Artisan::command('ai:group-orphans {--limit=30} {--model=models/gemini-2.5-flash} {--min=2} {--max=6} {--dry-run}', function () {
    $this->call(\App\Console\Commands\AiGroupOrphans::class, [
        '--limit' => $this->option('limit'),
        '--model' => $this->option('model'),
        '--min' => $this->option('min'),
        '--max' => $this->option('max'),
        '--dry-run' => $this->option('dry-run'),
    ]);
})->purpose('Agrupa imagens órfãs com IA (lote único) e grava group_id');

Artisan::command('live:transfer-video {from_id} {to_id}', function () {
    $fromId = $this->argument('from_id');
    $toId = $this->argument('to_id');
    $fromLive = \App\Models\Live::findOrFail($fromId);
    $toLive = \App\Models\Live::findOrFail($toId);

    $this->info("Transferindo gravação da Live #{$fromId} para Live #{$toId}...");
    $toLive->recording_path = $fromLive->recording_path;
    $toLive->recording_filename = $fromLive->recording_filename;
    $toLive->recording_duration = $fromLive->recording_duration;
    $toLive->transcription_raw = $fromLive->transcription_raw;
    $toLive->transcription_status = $fromLive->transcription_status ?? 'none';
    $toLive->save();

    // Limpa a live de origem
    $fromLive->recording_path = null;
    $fromLive->recording_filename = null;
    $fromLive->recording_duration = null;
    $fromLive->transcription_raw = null;
    $fromLive->transcription_status = 'none';
    $fromLive->save();

    $this->info("✅ Gravação transferida com sucesso para Live #{$toId}!");
})->purpose('Transfere gravação e transcrição de uma live para outra');

Artisan::command('live:info {id}', function () {
    $id = $this->argument('id');
    $live = \App\Models\Live::findOrFail($id);
    $total = \DB::table('live_items')->where('live_id', $id)->count();
    $withCut = \DB::table('live_items')->where('live_id', $id)->whereNotNull('cut_start_sec')->count();
    $withoutCut = \DB::table('live_items')->where('live_id', $id)->whereNull('cut_start_sec')->count();
    $hasVideo = !empty($live->recording_path) ? 'SIM' : 'NÃO';
    $sentences = json_decode($live->transcription_raw, true) ?: [];

    $this->info("Live #{$id}: {$live->titulo}");
    $this->info("- Vídeo gravado: {$hasVideo} ({$live->recording_filename})");
    $this->info("- Status transcrição: {$live->transcription_status} (" . count($sentences) . " frases)");
    $this->info("- Total de itens cadastrados na live: {$total}");
    $this->info("- Itens minutados (com cut_start_sec): {$withCut}");
    $this->info("- Itens pendentes de minutagem: {$withoutCut}");
})->purpose('Exibe estatísticas de itens e minutagens de uma live');

Artisan::command('live:groq-models', function () {
    $groqKey = config('services.groq.api_key') ?: env('GROQ_API_KEY');
    $response = \Illuminate\Support\Facades\Http::withToken($groqKey)->get('https://api.groq.com/openai/v1/models');
    if ($response->successful()) {
        $models = $response->json()['data'] ?? [];
        foreach ($models as $m) {
            $this->line("- " . ($m['id'] ?? ''));
        }
    } else {
        $this->error("Erro: " . $response->body());
    }
})->purpose('Lista os modelos ativos na conta Groq');

Artisan::command('live:autodetect-all {id}', function () {
    $id = $this->argument('id');
    $live = \App\Models\Live::findOrFail($id);
    $controller = new \App\Http\Controllers\Admin\LiveVideoCutsController();
    $results = $controller->performAutoDetection($live, null, false, function($pct, $msg) {
        $this->line("[{$pct}%] {$msg}");
    });
    $this->info("Concluído! " . count($results) . " itens processados.");
})->purpose('Roda autodetect síncrono para todos os itens da live');



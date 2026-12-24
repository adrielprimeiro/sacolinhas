<?php

namespace App\Jobs;

use App\Http\Controllers\Admin\LiveChatController;
use App\Models\Live;
use App\Services\Live\LiveChatOutboundService;
use App\Services\YouTube\YouTubeService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class PollLiveExternalDataJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 25;

    public function __construct(
        public int $liveId
    ) {}

    public function handle(): void
    {
        $runLock = "live_ext_poll_running:{$this->liveId}";
        if (!Cache::add($runLock, 1, now()->addSeconds(20))) {
            return;
        }

        try {
            $live = Live::find($this->liveId);
            if (!$live || (int) $live->ativo !== 1 || !is_null($live->encerrada_em)) {
                return;
            }
            if (!empty($live->brecho_id) && (int) $live->brecho_id > 1) {
                return;
            }

            $outboundSvc = app(LiveChatOutboundService::class);

            // 1. Polling oficial do YouTube Live Chat (throttle 8s interno)
            try {
                $outboundSvc->pollYoutubeLiveChatIfDue($live);
            } catch (\Throwable $e) {
                Log::warning('[PollLiveExternalDataJob] YouTube chat erro: ' . $e->getMessage());
            }

            // 2. Espectadores simultâneos e likes do YouTube (throttle 20s)
            if (!Cache::get('youtube_capture_stopped', false) && Cache::add("yt_live_viewers_poll_lock:{$this->liveId}", 1, now()->addSeconds(20))) {
                try {
                    $ytService = app(YouTubeService::class);
                    $broadcast = $ytService->findActiveLiveBroadcast(false);
                    if ($broadcast && !empty($broadcast['video_id'])) {
                        $ytMetrics = $ytService->fetchLiveMetrics((string) $broadcast['video_id']);
                        if ($ytMetrics['viewers'] !== null) {
                            app(LiveChatController::class)->storeLiveViewerCount(
                                $this->liveId,
                                'youtube',
                                $ytMetrics['viewers'],
                                'youtube_api'
                            );
                        }
                        if ($ytMetrics['likes'] !== null) {
                            Cache::put("live_youtube_likes:{$this->liveId}", $ytMetrics['likes'], now()->addMinutes(10));
                        }
                    }
                } catch (\Throwable $e) {
                    Log::warning('[PollLiveExternalDataJob] YouTube metrics erro: ' . $e->getMessage());
                }
            }

            // 3. Polling do Instagram Direct (throttle 18s interno — rodava em 4s bloqueando o chat!)
            try {
                $outboundSvc->pollInstagramDirectIfDue($live);
            } catch (\Throwable $e) {
                Log::warning('[PollLiveExternalDataJob] Instagram Direct erro: ' . $e->getMessage());
            }
        } finally {
            Cache::forget($runLock);
        }
    }
}

<?php

namespace App\Jobs;

use App\Services\Ai\ChatReceiptExtractorService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ExtractChatReceiptJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;
    public int $timeout = 45;

    public function __construct(public int $whatsappMessageId)
    {
    }

    public function handle(ChatReceiptExtractorService $extractor): void
    {
        try {
            $extractor->extractFromMessageId($this->whatsappMessageId);
        } catch (\Throwable $e) {
            Log::warning("ExtractChatReceiptJob erro msg #{$this->whatsappMessageId}: " . $e->getMessage());
        }
    }
}

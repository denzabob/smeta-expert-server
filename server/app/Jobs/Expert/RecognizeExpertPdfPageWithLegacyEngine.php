<?php

declare(strict_types=1);

namespace App\Jobs\Expert;

use App\Services\Expert\ExpertPdfPageLegacyOcrService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

final class RecognizeExpertPdfPageWithLegacyEngine implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;
    public int $timeout = 120;
    public bool $failOnTimeout = true;

    public function __construct(
        public int $materialId,
        public int $pageNumber,
        public string $sourceSha256,
        public string $version,
        public string $token,
    ) {
        if (config('queue.default') !== 'sync') {
            $this->onConnection('expert-pdf');
        }
    }

    public function handle(ExpertPdfPageLegacyOcrService $service): void
    {
        $service->recognize($this);
    }

    public function failed(Throwable $exception): void
    {
        app(ExpertPdfPageLegacyOcrService::class)->markFailed($this, $exception);
    }
}

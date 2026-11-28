<?php

declare(strict_types=1);

namespace App\Jobs\Expert;

use App\Services\Expert\ExpertMaterialSheetRecognition;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Throwable;

final class RecognizeExpertMaterialSheets implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 1;
    public int $timeout = 3300;
    public bool $failOnTimeout = true;

    public function __construct(public int $materialId, public int $volumeId, public string $recognitionId)
    {
        if (config('queue.default') !== 'sync') {
            $this->onConnection('expert-pdf');
        }
    }

    public function handle(ExpertMaterialSheetRecognition $recognition): void
    {
        $recognition->run($this);
    }

    public function failed(Throwable $exception): void
    {
        app(ExpertMaterialSheetRecognition::class)->fail($this, $exception);
    }
}

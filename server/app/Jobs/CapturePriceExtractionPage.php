<?php

namespace App\Jobs;

use App\Services\PriceExtraction\PriceExtractionPageService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Captures the web page of an AI price recognition. Runs once; a lost job closes the request. */
final class CapturePriceExtractionPage implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout;
    public bool $failOnTimeout = true;

    public function __construct(public readonly int $extractionId)
    {
        $this->timeout = (int) config('price_extraction.job_timeout', 420);
    }

    public function handle(PriceExtractionPageService $pages): void
    {
        $pages->capture($this->extractionId);
    }

    public function failed(?Throwable $exception): void
    {
        app(PriceExtractionPageService::class)->fail($this->extractionId);
    }
}

<?php

namespace App\Jobs;

use App\Services\PriceExtraction\PriceExtractionProcessor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * One model call of an AI price recognition. Runs once: a repeated call would cost money
 * again, so a lost job closes its part instead of retrying.
 */
final class ProcessPriceExtractionPart implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout;
    public bool $failOnTimeout = true;

    public function __construct(public readonly int $partId)
    {
        $this->timeout = (int) config('price_extraction.job_timeout', 420);
    }

    public function handle(PriceExtractionProcessor $processor): void
    {
        $processor->process($this->partId);
    }

    public function failed(?Throwable $exception): void
    {
        app(PriceExtractionProcessor::class)->abandon($this->partId);
    }
}

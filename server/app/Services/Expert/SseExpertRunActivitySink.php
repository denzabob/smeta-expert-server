<?php

declare(strict_types=1);

namespace App\Services\Expert;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Serialises redacted activity events to SSE and the durable run timeline.
 * The recorder supplies the shared sequence when durable storage is available;
 * the sink keeps a monotonic runtime sequence if a write fails.
 */
final class SseExpertRunActivitySink implements ExpertRunActivitySink
{
    /** @var array<string, array{code: string, category: string, detail: ?string, started_at: float}> */
    private array $open = [];

    private ?string $lastActivityCode = null;

    private int $lastSequence = 0;

    private bool $runtimeSequenceMode = false;

    /**
     * @param  \Closure(string, array<string, mixed>): void  $emit
     * @param  \Closure(): bool  $isCancellationRequested
     * @param  (\Closure(string): void)|null  $recordActivity
     */
    public function __construct(
        private readonly string $runId,
        private readonly \Closure $emit,
        private readonly \Closure $isCancellationRequested,
        private readonly ExpertAiRunEventRecorder $eventRecorder,
        private readonly ?\Closure $recordActivity = null,
    ) {}

    public function start(string $code, string $category, ?string $detail = null): string
    {
        $activityId = (string) Str::uuid();
        $activity = [
            'code' => $code,
            'category' => $category,
            'detail' => $this->safeDetail($detail),
            'started_at' => microtime(true),
        ];
        $this->open[$activityId] = $activity;
        $this->emitActivity($activityId, $activity, 'started');

        return $activityId;
    }

    public function complete(string $activityId, ?string $code = null): void
    {
        $activity = $this->open[$activityId] ?? null;
        if ($activity === null) {
            return;
        }

        unset($this->open[$activityId]);
        $activity['code'] = $code ?? $activity['code'];
        $this->emitActivity($activityId, $activity, 'completed');
    }

    public function skip(string $code, string $category, ?string $detail = null): string
    {
        return $this->recordWithStatus($code, $category, $detail, 'skipped');
    }

    public function fail(string $activityId, ?string $errorCode = null, ?string $code = null): void
    {
        $activity = $this->open[$activityId] ?? null;
        if ($activity === null) {
            return;
        }

        unset($this->open[$activityId]);
        $activity['code'] = $code ?? $activity['code'];
        $this->emitActivity($activityId, $activity, 'failed', $errorCode);
    }

    public function record(string $code, string $category, ?string $detail = null): string
    {
        return $this->recordWithStatus($code, $category, $detail, 'completed');
    }

    public function terminalize(string $status): void
    {
        $terminalStatus = in_array($status, ['completed', 'failed', 'skipped'], true) ? $status : 'failed';
        foreach ($this->open as $activityId => $activity) {
            unset($this->open[$activityId]);
            $this->emitActivity($activityId, $activity, $terminalStatus);
        }
    }

    /** @return list<string> */
    public function openActivityCodes(): array
    {
        return array_values(array_map(static fn (array $activity): string => $activity['code'], $this->open));
    }

    public function isCancellationRequested(): bool
    {
        return (bool) ($this->isCancellationRequested)();
    }

    public function lastActivityCode(): ?string
    {
        return $this->lastActivityCode;
    }

    private function recordWithStatus(string $code, string $category, ?string $detail, string $status): string
    {
        $activityId = (string) Str::uuid();
        $activity = [
            'code' => $code,
            'category' => $category,
            'detail' => $this->safeDetail($detail),
            'started_at' => microtime(true),
        ];
        $this->emitActivity($activityId, $activity, $status);

        return $activityId;
    }

    /** @param array{code: string, category: string, detail: ?string, started_at: float} $activity */
    private function emitActivity(string $activityId, array $activity, string $status, ?string $errorCode = null): void
    {
        $this->lastActivityCode = $activity['code'];
        $durableSequence = $this->eventRecorder->record(
            $this->runId,
            'activity',
            $status === 'failed' ? 'error' : ($status === 'skipped' ? 'warning' : 'info'),
            $activity['code'],
            $status,
            $errorCode === null ? [] : ['error_code' => $errorCode],
        );
        if ($durableSequence === null) {
            $this->runtimeSequenceMode = true;
        }

        try {
            ($this->recordActivity)?->__invoke($activity['code']);
        } catch (Throwable $exception) {
            Log::warning('Expert run diagnostic persistence failed.', [
                'run_id' => $this->runId,
                'operation' => 'run.last_activity_code',
                'exception_class' => $exception::class,
            ]);
        }

        $sequence = $this->runtimeSequenceMode
            ? $this->lastSequence + 1
            : ($durableSequence ?? $this->lastSequence + 1);
        if ($sequence <= $this->lastSequence) {
            $sequence = $this->lastSequence + 1;
        }
        $this->lastSequence = $sequence;

        $payload = [
            'version' => 1,
            'run_id' => $this->runId,
            'seq' => $sequence,
            'activity_id' => $activityId,
            'code' => $activity['code'],
            'status' => $status,
            'category' => $activity['category'],
        ];
        if ($activity['detail'] !== null) {
            $payload['detail'] = $activity['detail'];
        }
        if ($errorCode !== null) {
            $payload['error_code'] = $errorCode;
        }
        ($this->emit)('activity', $payload);

    }

    private function safeDetail(?string $detail): ?string
    {
        if (! is_string($detail)) {
            return null;
        }

        $name = basename(str_replace('\\', '/', $detail));
        $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name);
        $name = is_string($name) ? trim($name) : '';

        return $name === '' ? null : mb_substr($name, 0, 180, 'UTF-8');
    }
}

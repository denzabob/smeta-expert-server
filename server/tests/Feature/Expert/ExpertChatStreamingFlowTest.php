<?php

declare(strict_types=1);

namespace Tests\Feature\Expert;

use App\Models\Expert\ExpertAiRun;
use App\Models\Expert\ExpertConversation;
use App\Models\Expert\ExpertProject;
use App\Models\User;
use App\Services\Expert\ExpertChatMaterialContext;
use App\Services\Expert\ExpertChatRunInProgressException;
use App\Services\Expert\ExpertChatRunRegistry;
use App\Services\Expert\ExpertChatRunStartFailure;
use App\Services\Expert\ExpertChatStreamingService;
use App\Services\Expert\ExpertMaterialService;
use App\Services\LLM\CircuitBreaker;
use App\Services\LLM\Contracts\LLMProviderInterface;
use App\Services\LLM\Contracts\LLMStreamingProviderInterface;
use App\Services\LLM\DTO\DecompositionPrompt;
use App\Services\LLM\DTO\LLMCancellationToken;
use App\Services\LLM\DTO\LLMChatRequest;
use App\Services\LLM\DTO\LLMChatResponse;
use App\Services\LLM\DTO\LLMResponse;
use App\Services\LLM\DTO\LLMStreamEvent;
use App\Services\LLM\Enums\LLMCapability;
use App\Services\LLM\Exceptions\LLMProviderException;
use App\Services\LLM\LLMErrorClassifier;
use App\Services\LLM\LLMRouter;
use App\Services\LLM\LLMSettingsRepository;
use App\Services\LLM\OpenAiChatMessageMapper;
use App\Services\LLM\Providers\RouterAiProvider;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Promise;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

final class ExpertChatStreamingFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_pending_provider_headers_timeout_terminalizes_and_releases_conversation(): void
    {
        [$conversation] = $this->conversation();
        config(['expert.streaming.provider_handshake_timeout_seconds' => 2, 'expert.streaming.heartbeat_seconds' => 1]);
        $cancelled = false;
        $this->installRouter($this->pendingRouterAi($cancelled));
        $events = $this->runStream($conversation, 'Жду ответ', function () {});

        $this->assertSame('error', end($events)['event']);
        $this->assertSame('provider_timeout', end($events)['data']['error_code']);
        $this->assertContains('heartbeat', array_column($events, 'event'));
        $this->assertTrue($cancelled);
        $this->assertSame('failed', app(ExpertChatRunRegistry::class)->find(end($events)['data']['run_id'])['status']);

        app(CircuitBreaker::class)->reset('routerai');
        $this->installRouter(new ExpertStreamingFakeProvider(['Следующий ответ']));
        $next = $this->runStream($conversation, 'Следующий запрос', function () {});
        $this->assertSame('done', end($next)['event']);
    }

    public function test_streaming_attachment_is_visible_from_active_context_when_run_event_arrives(): void
    {
        [$conversation] = $this->conversation();
        Storage::fake('local');
        $material = $this->textMaterial($conversation, 'Материал.txt', 'Текст для active context');
        $this->installRouter(new ExpertStreamingFakeProvider(['Ответ']));
        $chat = app(\App\Services\Expert\ExpertChatService::class);
        $content = 'Что указано в документе?';
        $clientMessageId = (string) Str::uuid();
        $service = app(ExpertChatStreamingService::class);
        $run = $service->start(
            $conversation,
            $content,
            $clientMessageId,
            $chat->requestFingerprint($content, [$material->public_id]),
            [$material->public_id],
        );
        $activeMaterialsAtRunEvent = null;

        $service->emit($run, function (string $event) use ($conversation, &$activeMaterialsAtRunEvent): void {
            if ($event !== 'run') {
                return;
            }

            $this->actingAs($conversation->project->user, 'sanctum');
            $activeMaterialsAtRunEvent = $this->getJson(
                "/api/expert/projects/{$conversation->project->public_id}/conversations/{$conversation->public_id}/context",
            )->assertOk()->json('active_materials');
        });

        $this->assertCount(1, $activeMaterialsAtRunEvent);
        $this->assertSame($material->public_id, $activeMaterialsAtRunEvent[0]['id']);
    }

    public function test_disconnect_during_pending_headers_cancels_and_releases_conversation(): void
    {
        [$conversation] = $this->conversation();
        $cancelled = false;
        $this->installRouter($this->pendingRouterAi($cancelled));
        $service = app(ExpertChatStreamingService::class);
        $content = 'Долгое распознавание';
        $run = $service->start($conversation, $content, (string) Str::uuid(), app(\App\Services\Expert\ExpertChatService::class)->requestFingerprint($content, []), new ExpertChatMaterialContext([], []));
        $events = [];
        $checks = 0;
        $service->emit($run, static function (string $event, array $data) use (&$events): void {
            $events[] = compact('event', 'data');
        }, static function () use (&$checks): bool {
            return ++$checks >= 8;
        });

        $this->assertSame('cancelled', end($events)['event']);
        $this->assertTrue($cancelled);
        $this->assertSame('cancelled', app(ExpertChatRunRegistry::class)->find($run->runId())['status']);
        $this->installRouter(new ExpertStreamingFakeProvider(['OK']));
        $next = $this->runStream($conversation, 'После отмены', function () {});
        $this->assertSame('done', end($next)['event']);
    }

    public function test_active_run_retains_lock_beyond_configured_short_ttl(): void
    {
        [$conversation] = $this->conversation();
        config(['expert.streaming.lock_seconds' => 1, 'expert.streaming.absolute_timeout_seconds' => 5]);
        $provider = new ExpertStreamingFakeProvider(['OK']);
        $this->installRouter($provider);
        $service = app(ExpertChatStreamingService::class);
        $run = $service->start($conversation, 'Первый', (string) Str::uuid(), app(\App\Services\Expert\ExpertChatService::class)->requestFingerprint('Первый', []), new ExpertChatMaterialContext([], []));
        $rejected = false;
        $provider->onStream = function () use ($service, $conversation, &$rejected): void {
            sleep(2);
            try {
                $service->start($conversation, 'Параллельный', (string) Str::uuid(), app(\App\Services\Expert\ExpertChatService::class)->requestFingerprint('Параллельный', []), new ExpertChatMaterialContext([], []));
            } catch (ExpertChatRunStartFailure $exception) {
                $this->assertInstanceOf(ExpertChatRunInProgressException::class, $exception->getPrevious());
                $rejected = true;
            }
        };
        $service->emit($run, static function (): void {});
        $this->assertTrue($rejected);
        $this->assertSame('completed', app(ExpertChatRunRegistry::class)->find($run->runId())['status']);
    }

    public function test_absolute_deadline_covers_time_before_provider_events(): void
    {
        [$conversation] = $this->conversation();
        config(['expert.streaming.absolute_timeout_seconds' => 1]);
        $provider = new ExpertStreamingFakeProvider(['Too late']);
        $this->installRouter($provider);
        $service = app(ExpertChatStreamingService::class);
        $run = $service->start($conversation, 'Первый', (string) Str::uuid(), app(\App\Services\Expert\ExpertChatService::class)->requestFingerprint('Первый', []), new ExpertChatMaterialContext([], []));
        sleep(2);
        $events = [];
        $service->emit($run, static function (string $event, array $data) use (&$events): void {
            $events[] = compact('event', 'data');
        });

        $this->assertSame('provider_timeout', end($events)['data']['error_code']);
        $this->assertSame(0, $provider->streamCalls);
        $this->assertSame('failed', app(ExpertChatRunRegistry::class)->find($run->runId())['status']);
        $next = $this->runStream($conversation, 'После дедлайна', function () {});
        $this->assertSame('done', end($next)['event']);
    }

    public function test_basic_stream_persists_one_user_and_one_assistant(): void
    {
        [$conversation] = $this->conversation();
        $provider = new ExpertStreamingFakeProvider(['Это ', 'потоковый ', 'ответ.']);
        $this->installRouter($provider);

        $events = $this->runStream($conversation, 'Поток', function () {});

        $protocolEvents = array_values(array_filter($events, static fn (array $event): bool => $event['event'] !== 'activity'));
        $this->assertSame(['run', 'delta', 'delta', 'delta', 'done'], array_column($protocolEvents, 'event'));
        $this->assertSame([1, 2, 3], array_map(
            static fn (array $event): int => $event['data']['seq'],
            array_values(array_filter($events, static fn (array $event): bool => $event['event'] === 'delta')),
        ));
        $this->assertSame(1, $conversation->messages()->where('role', 'user')->count());
        $assistant = $conversation->messages()->where('role', 'assistant')->sole();
        $this->assertSame('Это потоковый ответ.', $assistant->content);
        $this->assertSame('completed', $assistant->metadata['generation_status']);
        $this->assertSame('fake', $assistant->metadata['provider']);
        $this->assertSame('fake-stream', $assistant->metadata['model']);
        $this->assertTrue(Str::isUuid($assistant->metadata['run_id']));
        $this->assertArrayHasKey('latency_ms', $assistant->metadata);

        $durable = ExpertAiRun::query()->where('run_id', $assistant->metadata['run_id'])->sole();
        $this->assertSame('completed', $durable->status);
        $this->assertSame('persistence', $durable->stage);
        $this->assertSame((int) $conversation->project->user_id, $durable->user_id);
        $this->assertSame((int) $conversation->project_id, $durable->expert_project_id);
        $this->assertSame((int) $conversation->id, $durable->expert_conversation_id);
        $this->assertSame((int) $conversation->messages()->where('role', 'user')->sole()->id, $durable->user_message_id);
        $this->assertSame((int) $assistant->id, $durable->assistant_message_id);
        $this->assertTrue(Str::isUuid($durable->client_message_id));
        $this->assertSame('auto', $durable->requested_mode);
        $this->assertNotNull($durable->resolved_mode);
        $this->assertNotNull($durable->first_token_at);
        $this->assertNotNull($durable->finished_at);
        $this->assertSame('stop', $durable->finish_reason);
        $this->assertSame('fake', $durable->provider);
        $this->assertSame('fake-stream', $durable->model);
        $this->assertSame('fake', $durable->upstream_provider);
        $this->assertSame('fake-stream', $durable->upstream_model);
        $this->assertGreaterThanOrEqual(0, $durable->duration_ms);
        $this->assertSame('completed', app(ExpertChatRunRegistry::class)->find($durable->run_id)['status']);

        $timeline = $durable->events;
        $eventCodes = $timeline->pluck('event_code')->all();
        $sequences = $timeline->pluck('seq')->all();
        $this->assertSame('run.created', $eventCodes[0]);
        $this->assertSame('run.completed', end($eventCodes));
        foreach (['context.resolve.started', 'context.resolve.completed', 'workload.assessed', 'request.accepted', 'model.request.started', 'model.first_token', 'model.completed', 'response.persisted'] as $eventCode) {
            $this->assertContains($eventCode, $eventCodes);
        }
        $this->assertSame(range(1, count($sequences)), $sequences);
        $this->assertCount(count($sequences), array_unique($sequences));
        foreach (array_filter($events, static fn (array $event): bool => $event['event'] === 'activity') as $sseActivity) {
            $storedActivity = $timeline->firstWhere('seq', $sseActivity['data']['seq']);
            $this->assertNotNull($storedActivity);
            $this->assertSame($sseActivity['data']['code'], $storedActivity->event_code);
            $this->assertSame($sseActivity['data']['status'], $storedActivity->status);
        }
    }

    public function test_streaming_continues_when_durable_run_table_is_unavailable(): void
    {
        [$conversation] = $this->conversation();
        $provider = new ExpertStreamingFakeProvider(['Ответ']);
        $this->installRouter($provider);
        $diagnosticStorageUnavailable = true;
        DB::connection()->beforeExecuting(static function (string $query) use (&$diagnosticStorageUnavailable): void {
            if ($diagnosticStorageUnavailable && str_contains($query, 'expert_ai_runs')) {
                throw new \RuntimeException('simulated diagnostic table failure');
            }
        });
        $warnings = [];
        Log::listen(static function (MessageLogged $event) use (&$warnings): void {
            if ($event->message === 'Expert run diagnostic persistence failed.') {
                $warnings[] = $event->context;
            }
        });

        try {
            $response = $this->actingAs($conversation->project->user, 'sanctum')
                ->postJson("/api/expert/conversations/{$conversation->public_id}/messages/stream", [
                    'content' => 'Привет',
                ]);
            $response->assertOk();
            $streamed = $response->streamedContent();
        } finally {
            $diagnosticStorageUnavailable = false;
        }

        $this->assertStringContainsString('event: done', $streamed);
        $this->assertSame(200, $response->getStatusCode());

        preg_match('/event: run\\ndata: (.+?)\\n\\n/s', $streamed, $matches);
        $run = isset($matches[1]) ? json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR) : [];
        $runId = $run['run_id'] ?? null;
        $this->assertTrue(is_string($runId) && Str::isUuid($runId));
        $this->assertSame(1, $provider->streamCalls);
        $this->assertSame('completed', app(ExpertChatRunRegistry::class)->find($runId)['status']);
        $this->assertNotEmpty($warnings);
        $this->assertContains($runId, array_column($warnings, 'run_id'));
        $this->assertStringNotContainsString('Привет', json_encode($warnings, JSON_THROW_ON_ERROR));
    }

    public function test_sse_and_provider_error_survive_event_recorder_failure(): void
    {
        [$conversation] = $this->conversation();
        $provider = new ExpertStreamingFakeProvider([]);
        $provider->failure = LLMProviderException::timeout('fake', 1);
        $this->installRouter($provider);
        $eventStorageUnavailable = true;
        DB::connection()->beforeExecuting(static function (string $query) use (&$eventStorageUnavailable): void {
            if ($eventStorageUnavailable && str_contains($query, 'expert_ai_run_events')) {
                throw new \RuntimeException('simulated diagnostic event failure');
            }
        });

        try {
            $events = $this->runStream($conversation, 'Привет', function () {});
        } finally {
            $eventStorageUnavailable = false;
        }

        $activities = array_values(array_filter($events, static fn (array $event): bool => $event['event'] === 'activity'));
        $activitySequences = array_column(array_column($activities, 'data'), 'seq');
        $terminal = end($events);
        $runId = $terminal['data']['run_id'] ?? null;

        $this->assertNotEmpty($activities);
        $this->assertSame(range(1, count($activitySequences)), $activitySequences);
        $this->assertSame('error', $terminal['event']);
        $this->assertSame('provider_timeout', $terminal['data']['code']);
        $this->assertTrue(is_string($runId) && Str::isUuid($runId));
        $this->assertSame('failed', ExpertAiRun::query()->where('run_id', $runId)->sole()->status);
        $this->assertSame(0, \App\Models\Expert\ExpertAiRunEvent::query()->where('run_id', $runId)->count());
    }

    public function test_context_start_error_is_preserved_when_event_recorder_is_unavailable(): void
    {
        [$conversation] = $this->conversation();
        $eventStorageUnavailable = true;
        DB::connection()->beforeExecuting(static function (string $query) use (&$eventStorageUnavailable): void {
            if ($eventStorageUnavailable && str_contains($query, 'expert_ai_run_events')) {
                throw new \RuntimeException('simulated diagnostic event failure');
            }
        });

        try {
            $response = $this->actingAs($conversation->project->user, 'sanctum')
                ->postJson("/api/expert/conversations/{$conversation->public_id}/messages/stream", [
                    'content' => 'Проверь отсутствующий материал',
                    'material_public_ids' => [(string) Str::uuid()],
                ]);
        } finally {
            $eventStorageUnavailable = false;
        }

        $response->assertNotFound()
            ->assertJsonPath('code', 'material_context_not_found')
            ->assertJsonPath('retryable', false)
            ->assertJsonStructure(['run_id']);
        $runId = $response->json('run_id');
        $this->assertTrue(is_string($runId) && Str::isUuid($runId));
        $durable = ExpertAiRun::query()->where('run_id', $runId)->sole();
        $this->assertSame('failed', $durable->status);
        $this->assertSame('material_context_not_found', $durable->error_code);
        $this->assertSame(0, \App\Models\Expert\ExpertAiRunEvent::query()->where('run_id', $runId)->count());
    }

    public function test_failed_pdf_run_releases_lock_and_next_text_message_succeeds(): void
    {
        [$conversation] = $this->conversation();
        Storage::fake('local');
        $path = "expert/{$conversation->project->public_id}/materials/broken.pdf";
        Storage::disk('local')->put($path, 'not a PDF');
        $material = $conversation->project->materials()->create([
            'uploaded_by' => $conversation->project->user_id,
            'original_name' => 'broken.pdf',
            'storage_path' => $path,
            'mime_type' => 'application/pdf',
            'extension' => 'pdf',
            'size' => 9,
            'category' => 'document',
            'status' => 'uploaded',
        ]);
        $provider = new ExpertStreamingFakeProvider(['OK']);
        $this->installRouter($provider);
        app(LLMSettingsRepository::class)->saveTaskProfile('expert_chat', [
            'provider' => 'routerai', 'model' => 'profile/selected-model', 'enabled' => true, 'fallback_policy' => 'none',
        ]);
        $logged = [];
        Log::listen(static function (MessageLogged $event) use (&$logged): void {
            if ($event->message === 'Expert chat stream failed.') {
                $logged[] = $event->context;
            }
        });
        $service = app(ExpertChatStreamingService::class);
        $content = 'Проверь PDF';
        $run = $service->start($conversation, $content, (string) Str::uuid(),
            app(\App\Services\Expert\ExpertChatService::class)->requestFingerprint($content, [$material->public_id]),
            [$material->public_id]);
        $runId = $run->runId();
        $events = [];
        $service->emit($run, function (string $event, array $data) use (&$events): void {
            $events[] = compact('event', 'data');
        });
        $this->assertSame('error', end($events)['event']);
        $this->assertSame('pdf_malformed', end($events)['data']['code']);
        $this->assertSame(0, $provider->streamCalls);
        $this->assertSame('profile/selected-model', $logged[0]['effective_model']);
        $this->assertSame('PROFILE', $logged[0]['profile_source']);
        $this->assertNull($logged[0]['actual_upstream_provider']);
        $this->assertNull($logged[0]['actual_upstream_model']);
        $durable = ExpertAiRun::query()->where('run_id', $runId)->sole();
        $this->assertSame('failed', $durable->status);
        $this->assertSame('materials', $durable->stage);
        $this->assertSame('pdf_malformed', $durable->error_code);
        $this->assertNotNull($durable->finished_at);
        $this->assertNull($durable->first_token_at);
        $this->assertSame('analysis.material.failed', $durable->last_activity_code);
        $this->assertArrayHasKey('exception_class', $durable->metadata);

        $next = $this->runStream($conversation, 'Ответь: OK', function () {});
        $this->assertSame('done', end($next)['event']);
        $this->assertSame('OK', $conversation->messages()->where('role', 'assistant')->sole()->content);
        $this->assertSame(2, $conversation->messages()->where('role', 'user')->count());
    }

    public function test_stop_closes_provider_after_partial_and_persists_stopped_answer(): void
    {
        [$conversation] = $this->conversation();
        $provider = new ExpertStreamingFakeProvider(['Первая часть ', 'не должна прийти']);
        $this->installRouter($provider);
        $registry = app(ExpertChatRunRegistry::class);
        $runId = null;
        $events = $this->runStream($conversation, 'Останови', function (string $event, array $data) use (&$runId, $registry): void {
            if ($event === 'run') {
                $runId = $data['run_id'];
            }
            if ($event === 'delta' && is_string($runId)) {
                $registry->requestCancellation($runId);
            }
        });

        $assistant = $conversation->messages()->where('role', 'assistant')->sole();
        $this->assertTrue($provider->transportClosed);
        $this->assertSame('Первая часть ', $assistant->content);
        $this->assertSame('stopped', $assistant->metadata['generation_status']);
        $this->assertSame('cancelled', end($events)['event']);
        $durable = ExpertAiRun::query()->where('run_id', $runId)->sole();
        $this->assertSame('cancelled', $durable->status);
        $this->assertSame('cancelled', $durable->finish_reason);
        $this->assertFalse($durable->retryable);
        $this->assertNotNull($durable->first_token_at);
        $this->assertSame((int) $assistant->id, $durable->assistant_message_id);
        $this->assertContains('generation.cancelled', $durable->events()->pluck('event_code')->all());
        $this->assertSame('run.cancelled', $durable->events()->latest('seq')->first()->event_code);
    }

    public function test_stop_before_first_token_does_not_create_empty_assistant(): void
    {
        [$conversation] = $this->conversation();
        $provider = new ExpertStreamingFakeProvider(['не должно прийти']);
        $this->installRouter($provider);
        $registry = app(ExpertChatRunRegistry::class);
        $runId = null;
        $this->runStream($conversation, 'Стоп сразу', function (string $event, array $data) use (&$runId, $registry): void {
            if ($event === 'run') {
                $runId = $data['run_id'];
                $registry->requestCancellation($runId);
            }
        });

        $this->assertTrue($provider->transportClosed);
        $this->assertSame(1, $conversation->messages()->where('role', 'user')->count());
        $this->assertSame(0, $conversation->messages()->where('role', 'assistant')->count());
        $durable = ExpertAiRun::query()->where('run_id', $runId)->sole();
        $this->assertSame('cancelled', $durable->status);
        $this->assertNull($durable->first_token_at);
        $this->assertNull($durable->assistant_message_id);
    }

    public function test_failure_after_partial_is_interrupted_without_provider_retry(): void
    {
        [$conversation] = $this->conversation();
        $provider = new ExpertStreamingFakeProvider(['Частичный ответ']);
        $provider->failAfterChunks = true;
        $this->installRouter($provider);
        $events = $this->runStream($conversation, 'Ошибка после токена', function () {});

        $assistant = $conversation->messages()->where('role', 'assistant')->sole();
        $this->assertSame('Частичный ответ', $assistant->content);
        $this->assertSame('interrupted', $assistant->metadata['generation_status']);
        $this->assertSame(1, $provider->streamCalls);
        $this->assertSame('error', end($events)['event']);
        $durable = ExpertAiRun::query()->where('run_id', end($events)['data']['run_id'])->sole();
        $this->assertSame('interrupted', $durable->status);
        $this->assertSame('error', $durable->finish_reason);
        $this->assertSame('provider_connection_failed', $durable->error_code);
        $this->assertNotNull($durable->first_token_at);
        $this->assertFalse($durable->retryable);
        $this->assertSame((int) $assistant->id, $durable->assistant_message_id);
        $terminalEvent = $durable->events()->latest('seq')->first();
        $this->assertSame('run.failed', $terminalEvent->event_code);
        $this->assertSame('failed', $terminalEvent->status);
        $this->assertSame('streaming', $terminalEvent->stage);
        $this->assertSame('provider_connection_failed', $terminalEvent->payload['error_code']);
    }

    public function test_stream_error_exposes_safe_root_code_and_log_metadata_without_provider_body(): void
    {
        [$conversation] = $this->conversation();
        $provider = new ExpertStreamingFakeProvider([]);
        $provider->failure = LLMProviderException::httpError('fake', 401, 'SECRET-UPSTREAM-BODY');
        $this->installRouter($provider);
        app(LLMSettingsRepository::class)->saveTaskProfile('expert_chat', [
            'provider' => 'routerai', 'model' => 'profile/selected-model', 'enabled' => true, 'fallback_policy' => 'none',
        ]);
        $logged = [];
        Log::listen(static function (MessageLogged $event) use (&$logged): void {
            if ($event->message === 'Expert chat stream failed.') {
                $logged[] = $event->context;
            }
        });
        $events = $this->runStream($conversation, 'PRIVATE-PROMPT', function () {});

        $terminal = end($events);
        $this->assertSame('error', $terminal['event']);
        $this->assertSame('provider_auth_failed', $terminal['data']['code']);
        $this->assertSame('provider_auth_failed', $terminal['data']['error_code']);
        $this->assertIsString($terminal['data']['run_id']);
        $this->assertFalse($terminal['data']['retryable']);
        $this->assertSame('model.request.started', $terminal['data']['last_activity_code']);
        $this->assertStringNotContainsString('SECRET-UPSTREAM-BODY', json_encode($events, JSON_THROW_ON_ERROR));
        $this->assertSame('provider_auth_failed', $logged[0]['root_error_code'] ?? null);
        $this->assertFalse($logged[0]['retryable'] ?? true);
        $this->assertTrue($logged[0]['before_first_delta'] ?? false);
        $this->assertSame('4xx', $logged[0]['http_status_class'] ?? null);
        $this->assertSame('expert_fast', $logged[0]['task_profile'] ?? null);
        $this->assertSame('routerai', $logged[0]['effective_provider'] ?? null);
        $this->assertSame('profile/selected-model', $logged[0]['effective_model'] ?? null);
        $this->assertSame('PROFILE', $logged[0]['profile_source'] ?? null);
        $this->assertNull($logged[0]['actual_upstream_model'] ?? null);
        $this->assertStringNotContainsString('PRIVATE-PROMPT', json_encode($logged, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('SECRET-UPSTREAM-BODY', json_encode($logged, JSON_THROW_ON_ERROR));
        $durable = ExpertAiRun::query()->where('run_id', $terminal['data']['run_id'])->sole();
        $this->assertSame('failed', $durable->status);
        $this->assertSame('provider_auth_failed', $durable->error_code);
        $this->assertFalse($durable->retryable);
        $this->assertSame('model.request.started', $durable->last_activity_code);
        $terminalEvent = $durable->events()->where('event_code', 'run.failed')->sole();
        $this->assertSame('failed', $terminalEvent->status);
        $this->assertSame('provider', $terminalEvent->stage);
        $this->assertSame('provider_auth_failed', $terminalEvent->payload['error_code']);
        $this->assertFalse($terminalEvent->payload['retryable']);
        $this->assertArrayHasKey('exception_class', $terminalEvent->payload);
        $this->assertSame('model.request.started', $terminalEvent->payload['last_activity_code']);
        $this->assertStringNotContainsString('PRIVATE-PROMPT', json_encode($durable->metadata, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('SECRET-UPSTREAM-BODY', json_encode($durable->metadata, JSON_THROW_ON_ERROR));
    }

    public function test_start_context_error_is_durable_and_returns_run_id(): void
    {
        [$conversation] = $this->conversation();
        $provider = new ExpertStreamingFakeProvider(['unused']);
        $this->installRouter($provider);
        $clientMessageId = (string) Str::uuid();

        $response = $this->actingAs($conversation->project->user, 'sanctum')
            ->withHeader('X-Expert-Message-Id', $clientMessageId)
            ->postJson("/api/expert/conversations/{$conversation->public_id}/messages/stream", [
                'content' => 'Проверь отсутствующий материал',
                'material_public_ids' => [(string) Str::uuid()],
            ]);

        $response->assertNotFound()
            ->assertJsonPath('code', 'material_context_not_found')
            ->assertJsonPath('retryable', false);
        $runId = $response->json('run_id');
        $this->assertTrue(Str::isUuid($runId));
        $this->assertSame(0, $provider->streamCalls);

        $durable = ExpertAiRun::query()->where('run_id', $runId)->sole();
        $this->assertSame($clientMessageId, $durable->client_message_id);
        $this->assertSame('failed', $durable->status);
        $this->assertSame('context', $durable->stage);
        $this->assertSame('material_context_not_found', $durable->error_code);
        $this->assertFalse($durable->retryable);
        $this->assertNull($durable->user_message_id);
        $this->assertNull($durable->first_token_at);
        $this->assertSame(
            ['run.created', 'context.resolve.started', 'run.failed'],
            $durable->events()->pluck('event_code')->all(),
        );
        $this->assertSame('context', $durable->events()->latest('seq')->first()->stage);
    }

    public function test_multi_document_pipeline_start_error_is_persisted_and_returns_run_id(): void
    {
        [$conversation] = $this->conversation();
        Storage::fake('local');
        $materials = [];
        for ($index = 1; $index <= 5; $index++) {
            $name = "document-{$index}.txt";
            $path = "expert/{$conversation->project->public_id}/materials/{$name}";
            Storage::disk('local')->put($path, "Содержание документа {$index}");
            $materials[] = $conversation->project->materials()->create([
                'uploaded_by' => $conversation->project->user_id,
                'original_name' => $name,
                'storage_path' => $path,
                'mime_type' => 'text/plain',
                'extension' => 'txt',
                'size' => 32,
                'category' => 'document',
                'status' => 'uploaded',
            ]);
        }
        $provider = new ExpertStreamingFakeProvider(['unused']);
        $this->installRouter($provider);
        $content = 'Найди все упоминания ГОСТ во всех приложенных документах';
        $materialIds = array_map(static fn ($material): string => $material->public_id, $materials);
        $plan = app(\App\Services\Expert\ExpertChatService::class)->contextPlan($conversation, $content, $materialIds, []);
        $this->assertSame('exhaustive', $plan->coverageMode);
        $this->assertCount(5, $plan->resolvedMaterials);
        $clientMessageId = (string) Str::uuid();

        $response = $this->actingAs($conversation->project->user, 'sanctum')
            ->withHeader('X-Expert-Message-Id', $clientMessageId)
            ->postJson("/api/expert/conversations/{$conversation->public_id}/messages/stream", [
                'content' => $content,
                'mode' => 'deep',
                'material_public_ids' => $materialIds,
            ]);

        $response->assertUnprocessable()
            ->assertJsonPath('code', 'multi_document_pipeline_required')
            ->assertJsonPath('retryable', false);
        $runId = $response->json('run_id');
        $this->assertTrue(Str::isUuid($runId));
        $this->assertSame(0, $provider->streamCalls);

        $durable = ExpertAiRun::query()->where('run_id', $runId)->sole();
        $this->assertSame($clientMessageId, $durable->client_message_id);
        $this->assertSame('failed', $durable->status);
        $this->assertSame('multi_document_pipeline_required', $durable->error_code);
        $this->assertSame(5, $durable->selected_material_count);
        $this->assertSame(5, $durable->resolved_material_count);
        $this->assertSame('exhaustive_multi', $durable->metadata['scope']);
        $this->assertFalse($durable->retryable);
        $timeline = $durable->events;
        $this->assertSame(
            ['run.created', 'context.resolve.started', 'context.resolve.completed', 'workload.assessed', 'run.failed'],
            $timeline->pluck('event_code')->all(),
        );
        $assessment = $timeline->firstWhere('event_code', 'workload.assessed');
        $this->assertSame('rejected', $assessment->status);
        $this->assertSame('multi_document_exhaustive', $assessment->payload['execution_strategy']);
        $this->assertSame('multi_document_pipeline_required', $timeline->last()->payload['error_code']);
    }

    public function test_run_metadata_excludes_prompt_document_content_and_provider_secrets(): void
    {
        [$conversation] = $this->conversation();
        Storage::fake('local');
        $documentContent = 'PRIVATE-DOCUMENT-CONTENT-SECRET';
        $material = $this->textMaterial($conversation, 'private.txt', $documentContent);
        $provider = new ExpertStreamingFakeProvider([]);
        $provider->failure = LLMProviderException::httpError('fake', 401, 'PRIVATE-PROVIDER-BODY-SECRET PRIVATE-API-KEY-SECRET');
        $this->installRouter($provider);
        $content = 'PRIVATE-PROMPT-SECRET';
        $run = app(ExpertChatStreamingService::class)->start(
            $conversation,
            $content,
            (string) Str::uuid(),
            app(\App\Services\Expert\ExpertChatService::class)->requestFingerprint($content, [$material->public_id]),
            [$material->public_id],
        );
        app(ExpertChatStreamingService::class)->emit($run, static function (): void {});

        $durable = ExpertAiRun::query()->where('run_id', $run->runId())->sole();
        $encodedMetadata = json_encode($durable->metadata, JSON_THROW_ON_ERROR);
        foreach ([$content, $documentContent, 'PRIVATE-PROVIDER-BODY-SECRET', 'PRIVATE-API-KEY-SECRET'] as $secret) {
            $this->assertStringNotContainsString($secret, $encodedMetadata);
        }
        $encodedTimeline = json_encode($durable->events()->pluck('payload')->all(), JSON_THROW_ON_ERROR);
        foreach ([$content, $documentContent, 'private.txt', 'PRIVATE-PROVIDER-BODY-SECRET', 'PRIVATE-API-KEY-SECRET'] as $secret) {
            $this->assertStringNotContainsString($secret, $encodedTimeline);
        }
        $this->assertSame('provider_auth_failed', $durable->error_code);
        $this->assertArrayHasKey('exception_class', $durable->metadata);
    }

    public function test_stream_error_preserves_safe_root_codes(): void
    {
        foreach ([
            [LLMProviderException::timeout('fake', 1), 'provider_timeout'],
            [LLMProviderException::httpError('fake', 401), 'provider_auth_failed'],
            [LLMProviderException::httpError('fake', 404), 'provider_model_not_found'],
            [LLMProviderException::httpError('fake', 422), 'provider_validation_failed'],
            [LLMProviderException::httpError('fake', 429), 'provider_rate_limited'],
            [LLMProviderException::httpError('fake', 503), 'provider_server_error'],
            [new LLMProviderException('Unexpected response type', 'fake', 'unexpected_content_type'), 'provider_unexpected_content_type'],
            [new LLMProviderException('Malformed stream', 'fake', 'stream_malformed'), 'stream_malformed'],
            [new LLMProviderException('EOF before done', 'fake', 'stream_eof_without_terminal'), 'stream_eof_without_terminal'],
        ] as [$failure, $expectedCode]) {
            [$conversation] = $this->conversation();
            $provider = new ExpertStreamingFakeProvider([]);
            $provider->failure = $failure;
            $this->installRouter($provider);
            $events = $this->runStream($conversation, 'Проверка', function () {});
            $terminal = end($events);
            $this->assertSame('error', $terminal['event']);
            $this->assertSame($expectedCode, $terminal['data']['code']);
        }
    }

    public function test_retry_before_first_token_and_continue_reuses_same_assistant(): void
    {
        [$conversation] = $this->conversation();
        $provider = new ExpertStreamingFakeProvider(['Первая половина.']);
        $provider->failBeforeFirstOnce = true;
        $this->installRouter($provider);
        $registry = app(ExpertChatRunRegistry::class);
        $runId = null;
        $this->runStream($conversation, 'Продолжи', function (string $event, array $data) use (&$runId, $registry): void {
            if ($event === 'run') {
                $runId = $data['run_id'];
            }
            if ($event === 'delta' && is_string($runId)) {
                $registry->requestCancellation($runId);
            }
        });
        $assistant = $conversation->messages()->where('role', 'assistant')->sole();
        $this->assertSame(2, $provider->streamCalls);

        $provider->chunks = [' Вторая половина.'];
        $run = app(ExpertChatStreamingService::class)->continueRun(
            $conversation,
            $assistant,
        );
        app(ExpertChatStreamingService::class)->emit($run, function (): void {});

        $assistant->refresh();
        $this->assertSame('Первая половина. Вторая половина.', $assistant->content);
        $this->assertSame('completed', $assistant->metadata['generation_status']);
        $this->assertSame(1, $conversation->messages()->where('role', 'user')->count());
        $this->assertSame(1, $conversation->messages()->where('role', 'assistant')->count());
    }

    public function test_continue_after_reload_uses_original_persisted_material_without_frontend_snapshot(): void
    {
        [$conversation] = $this->conversation();
        Storage::fake('local');
        $path = "expert/{$conversation->project->public_id}/materials/original.txt";
        Storage::disk('local')->put($path, 'Исходный материал для продолжения');
        $material = $conversation->project->materials()->create([
            'uploaded_by' => $conversation->project->user_id,
            'original_name' => 'original.txt',
            'storage_path' => $path,
            'mime_type' => 'text/plain',
            'extension' => 'txt',
            'size' => strlen('Исходный материал для продолжения'),
            'category' => 'document',
            'status' => 'uploaded',
        ]);
        $provider = new ExpertStreamingFakeProvider(['Первая часть.']);
        $this->installRouter($provider);
        $service = app(ExpertChatStreamingService::class);
        $content = 'Продолжи анализ файла';
        $run = $service->start($conversation, $content, (string) Str::uuid(),
            app(\App\Services\Expert\ExpertChatService::class)->requestFingerprint($content, [$material->public_id]),
            [$material->public_id]);
        $registry = app(ExpertChatRunRegistry::class);
        $runId = null;
        $service->emit($run, function (string $event, array $data) use ($registry, &$runId): void {
            if ($event === 'run') {
                $runId = $data['run_id'];
            }
            if ($event === 'delta') {
                $registry->requestCancellation($runId);
            }
        });
        $assistant = $conversation->messages()->where('role', 'assistant')->sole();
        $this->assertSame('stopped', $assistant->metadata['generation_status']);

        $provider->chunks = [' Вторая часть.'];
        $response = $this->actingAs($conversation->project->user, 'sanctum')->postJson(
            "/api/expert/conversations/{$conversation->public_id}/messages/{$assistant->public_id}/continue/stream",
            [],
        );
        $response->assertOk();
        $this->assertStringContainsString('event: done', $response->streamedContent());

        $this->assertSame('Первая часть. Вторая часть.', $assistant->refresh()->content);
        $this->assertSame(1, $conversation->messages()->where('role', 'user')->count());
        $this->assertSame(1, $conversation->messages()->where('role', 'assistant')->count());
        $this->assertSame([$material->public_id], array_column($provider->chatRequests[1]->materialContext, 'public_id'));
        $this->assertSame(['primary'], array_column($provider->chatRequests[1]->materialContext, 'evidence_role'));
        $firstPayload = OpenAiChatMessageMapper::map($provider->chatRequests[0]);
        $continuedPayload = OpenAiChatMessageMapper::map($provider->chatRequests[1]);
        $this->assertSame($firstPayload[1]['content'], $continuedPayload[1]['content']);
        $this->assertStringContainsString('generated text, not source evidence', $continuedPayload[2]['content']);
    }

    public function test_continue_reports_deleted_original_material_without_substituting_a_file(): void
    {
        [$conversation] = $this->conversation();
        Storage::fake('local');
        $path = "expert/{$conversation->project->public_id}/materials/original.txt";
        Storage::disk('local')->put($path, 'Исходный файл');
        $material = $conversation->project->materials()->create([
            'uploaded_by' => $conversation->project->user_id,
            'original_name' => 'original.txt',
            'storage_path' => $path,
            'mime_type' => 'text/plain',
            'extension' => 'txt',
            'size' => strlen('Исходный файл'),
            'category' => 'document',
            'status' => 'uploaded',
        ]);
        $chat = app(\App\Services\Expert\ExpertChatService::class);
        $content = 'Исходный вопрос';
        $user = $chat->prepareStreamingUserMessage($conversation, $content, (string) Str::uuid(),
            $chat->requestFingerprint($content, [$material->public_id]), [$material->public_id]);
        $assistant = $chat->persistStreamingAssistant($conversation, $user, 'Частичный ответ', 'stopped', (string) Str::uuid(), 'cancelled');
        $this->assertNotNull($assistant);
        app(ExpertMaterialService::class)->delete($material);

        $this->actingAs($conversation->project->user, 'sanctum')->postJson(
            "/api/expert/conversations/{$conversation->public_id}/messages/{$assistant->public_id}/continue/stream",
            [],
        )->assertStatus(422)->assertJsonPath('code', 'original_material_unavailable');
        $this->assertSame(2, $conversation->messages()->count());
    }

    /** @return list<array{event:string,data:array<string,mixed>}> */
    private function runStream(ExpertConversation $conversation, string $content, \Closure $afterEmit): array
    {
        $service = app(ExpertChatStreamingService::class);
        $run = $service->start($conversation, $content, (string) Str::uuid(), app(\App\Services\Expert\ExpertChatService::class)->requestFingerprint($content, []), new ExpertChatMaterialContext([], []));
        $events = [];
        $service->emit($run, function (string $event, array $data) use (&$events, $afterEmit): void {
            $events[] = ['event' => $event, 'data' => $data];
            $afterEmit($event, $data);
        });

        return $events;
    }

    private function installRouter(LLMProviderInterface $provider): void
    {
        $this->app->instance(LLMRouter::class, new LLMRouter(app(CircuitBreaker::class), app(LLMSettingsRepository::class), app(LLMErrorClassifier::class), static fn (): LLMProviderInterface => $provider));
    }

    private function pendingRouterAi(bool &$cancelled): RouterAiProvider
    {
        $handler = static function (RequestInterface $request, array $options) use (&$cancelled): Promise {
            return new Promise(null, static function () use (&$cancelled): void {
                $cancelled = true;
            });
        };

        return new RouterAiProvider(
            apiKey: 'test-key',
            baseUrl: 'https://routerai.test/api/v1',
            model: 'openai/gpt-4o',
            streamingClient: new Client(['handler' => HandlerStack::create($handler)]),
        );
    }

    private function textMaterial(ExpertConversation $conversation, string $name, string $content): \App\Models\Expert\ExpertProjectMaterial
    {
        $path = "expert/{$conversation->project->public_id}/materials/{$name}";
        Storage::disk('local')->put($path, $content);

        return $conversation->project->materials()->create([
            'uploaded_by' => $conversation->project->user_id,
            'original_name' => $name,
            'storage_path' => $path,
            'mime_type' => 'text/plain',
            'extension' => 'txt',
            'size' => strlen($content),
            'category' => 'document',
            'status' => 'uploaded',
        ]);
    }

    /** @return array{ExpertConversation} */
    private function conversation(): array
    {
        $user = User::factory()->create();
        $project = ExpertProject::create(['user_id' => $user->id, 'name' => 'Поток', 'domain' => 'other', 'work_type' => 'other']);

        return [$project->conversations()->create(['title' => 'Поток'])];
    }
}

final class ExpertStreamingFakeProvider implements LLMProviderInterface, LLMStreamingProviderInterface
{
    /** @var list<LLMChatRequest> */
    public array $chatRequests = [];

    public int $streamCalls = 0;

    public bool $transportClosed = false;

    public bool $failAfterChunks = false;

    public bool $failBeforeFirstOnce = false;

    public ?LLMProviderException $failure = null;

    public ?\Closure $onStream = null;

    /** @param list<string> $chunks */
    public function __construct(public array $chunks) {}

    public function name(): string
    {
        return 'fake';
    }

    public function model(): string
    {
        return 'fake-stream';
    }

    public function capabilities(): array
    {
        return [LLMCapability::TEXT_INPUT, LLMCapability::STREAMING];
    }

    public function supportsJsonMode(): bool
    {
        return true;
    }

    public function isAvailable(): bool
    {
        return true;
    }

    public function generateDecomposition(DecompositionPrompt $prompt): LLMResponse
    {
        return new LLMResponse('fake', 'fake', '{"steps":[]}', ['steps' => []], 1);
    }

    public function chat(LLMChatRequest $request): LLMChatResponse
    {
        return new LLMChatResponse('fake', 'fake', 'legacy', 1);
    }

    public function streamChat(LLMChatRequest $request, LLMCancellationToken $token): iterable
    {
        $this->streamCalls++;
        $this->chatRequests[] = $request;
        ($this->onStream)?->__invoke();
        if ($this->failure !== null) {
            throw $this->failure;
        }
        if ($this->failBeforeFirstOnce) {
            $this->failBeforeFirstOnce = false;
            throw LLMProviderException::networkError('fake', 'offline');
        }
        foreach ($this->chunks as $chunk) {
            if ($token->isCancellationRequested()) {
                $this->transportClosed = true;

                return;
            }
            yield LLMStreamEvent::delta($chunk);
            if ($this->failAfterChunks) {
                throw LLMProviderException::networkError('fake', 'offline');
            }
        }
        yield LLMStreamEvent::done();
    }
}

<?php

namespace Tests\Unit\Services;

use App\Services\LLM\DTO\LLMChatMessage;
use App\Services\LLM\DTO\LLMChatRequest;
use App\Services\LLM\DTO\LLMImageContent;
use App\Services\LLM\DTO\LLMTextContent;
use App\Services\LLM\Exceptions\LLMChatUnavailableException;
use App\Services\LLM\LLMRouter;
use App\Services\LLM\LLMSettingsRepository;
use App\Services\LLM\LLMTaskProfileResolver;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PriceExtractionModelProfileTest extends TestCase
{
    use DatabaseTransactions;

    private const TASK = LLMTaskProfileResolver::PRICE_EXTRACTION;
    private const URL = '/api/admin/llm-profiles/expert-chat?task=price_extraction';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        // The global route points elsewhere and fails over: recognition must ignore it.
        $this->settings()->saveFromAdmin([
            'mode' => 'auto',
            'primary_provider' => 'deepseek',
            'fallback_providers' => ['routerai'],
            'providers' => [
                'deepseek' => ['api_key' => 'test-deepseek-key', 'model' => 'deepseek-chat'],
                'routerai' => ['api_key' => 'test-router-key', 'model' => 'openai/gpt-4o', 'base_url' => 'https://routerai.ru/api/v1'],
            ],
        ]);
    }

    protected function tearDown(): void
    {
        Cache::flush();
        parent::tearDown();
    }

    public function test_unconfigured_profile_is_shown_as_unavailable_routerai(): void
    {
        $this->actingAs($this->serviceOwner())->getJson(self::URL)
            ->assertOk()
            ->assertJson([
                'task' => self::TASK,
                'configured' => null,
                'effective' => ['provider' => 'routerai', 'model' => 'openai/gpt-4o'],
                'source' => 'NOT_CONFIGURED',
                'fallback_policy' => 'none',
            ]);
    }

    public function test_admin_saves_a_routerai_model(): void
    {
        $this->actingAs($this->serviceOwner())->putJson(self::URL, $this->payload(['model' => 'vendor/vision']))
            ->assertOk()
            ->assertJson([
                'effective' => ['provider' => 'routerai', 'model' => 'vendor/vision'],
                'source' => 'PROFILE',
                'fallback_policy' => 'none',
            ]);

        $this->assertSame('vendor/vision', $this->resolver()->active(self::TASK)['model']);
        $this->assertSame(['routerai'], app(LLMRouter::class)->buildExecutionPlan(self::TASK));
    }

    public function test_switched_off_profile_keeps_its_model_visible(): void
    {
        $this->actingAs($this->serviceOwner())
            ->putJson(self::URL, $this->payload(['model' => 'vendor/vision', 'enabled' => false]))
            ->assertOk()
            ->assertJson(['effective' => ['model' => 'vendor/vision'], 'source' => 'NOT_CONFIGURED']);

        $this->assertNull($this->resolver()->active(self::TASK));
        $this->assertSame([], app(LLMRouter::class)->buildExecutionPlan(self::TASK));
    }

    public function test_other_providers_and_reserves_are_refused(): void
    {
        $admin = $this->serviceOwner();

        $this->actingAs($admin)->putJson(self::URL, $this->payload(['provider' => 'deepseek', 'model' => 'deepseek-chat']))
            ->assertStatus(422)->assertJsonValidationErrors('provider');
        $this->actingAs($admin)->putJson(self::URL, $this->payload(['fallback_policy' => 'global']))
            ->assertStatus(422)->assertJsonValidationErrors('fallback_policy');
        $this->actingAs($admin)->putJson(self::URL, $this->payload([
            'fallback_enabled' => true, 'fallback_provider' => 'deepseek', 'fallback_model' => 'deepseek-chat',
        ]))->assertStatus(422)->assertJsonValidationErrors('fallback_policy');

        $this->assertNull($this->settings()->getTaskProfile(self::TASK));
    }

    public function test_only_the_service_owner_manages_the_profile(): void
    {
        $this->actingAs(\App\Models\User::factory()->create(['id' => 999001]))
            ->putJson(self::URL, $this->payload())
            ->assertForbidden();
    }

    public function test_nothing_is_sent_without_a_usable_profile(): void
    {
        Http::fake();
        $states = [
            'missing' => null,
            'switched off' => $this->payload(['enabled' => false]),
            'foreign provider stored directly' => $this->payload(['provider' => 'deepseek', 'model' => 'deepseek-chat']),
        ];

        foreach ($states as $label => $profile) {
            if ($profile !== null) {
                $this->settings()->saveTaskProfile(self::TASK, $profile);
            }

            foreach ([$this->textRequest(), $this->imageRequest()] as $request) {
                try {
                    app(LLMRouter::class)->chat($request, taskProfile: self::TASK);
                    $this->fail("A request must not start when the profile is {$label}.");
                } catch (LLMChatUnavailableException $e) {
                    $this->assertSame(['profile_not_configured'], $e->getFailoverChain(), $label);
                }
            }
        }

        Http::assertNothingSent();
    }

    public function test_request_uses_the_profile_model_and_reports_a_cut_off_answer(): void
    {
        $this->settings()->saveTaskProfile(self::TASK, $this->payload(['model' => 'vendor/vision', 'max_output_tokens' => 16000]));
        Http::fake(['*/chat/completions' => Http::response([
            'choices' => [['message' => ['content' => '[{"name":'], 'finish_reason' => 'length']],
            'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 16000],
        ])]);

        $response = app(LLMRouter::class)->chat($this->textRequest(), taskProfile: self::TASK);

        $this->assertSame('length', $response->finishReason);
        $this->assertTrue($response->isTruncated());
        $this->assertSame(16000, $response->completionTokens);
        Http::assertSent(fn ($request) => str_starts_with($request->url(), 'https://routerai.ru/')
            && $request['model'] === 'vendor/vision'
            && $request['max_tokens'] === 16000);
        Http::assertSentCount(1);
    }

    public function test_a_complete_answer_is_not_truncated(): void
    {
        $this->settings()->saveTaskProfile(self::TASK, $this->payload());
        Http::fake(['*/chat/completions' => Http::sequence()
            ->push(['choices' => [['message' => ['content' => 'OK'], 'finish_reason' => 'stop']]])
            ->push(['choices' => [['message' => ['content' => 'OK']]]])]);

        $stopped = app(LLMRouter::class)->chat($this->textRequest(), taskProfile: self::TASK);
        $silent = app(LLMRouter::class)->chat($this->textRequest(), taskProfile: self::TASK);

        $this->assertSame('stop', $stopped->finishReason);
        $this->assertFalse($stopped->isTruncated());
        $this->assertNull($silent->finishReason);
        $this->assertFalse($silent->isTruncated());
    }

    public function test_a_failing_routerai_never_fails_over_to_another_provider(): void
    {
        $this->settings()->saveTaskProfile(self::TASK, $this->payload());
        Http::fake(['*' => Http::response([], 500)]);

        try {
            app(LLMRouter::class)->chat($this->textRequest(), taskProfile: self::TASK);
            $this->fail('An upstream error must surface.');
        } catch (LLMChatUnavailableException) {
        }

        $this->assertNotEmpty(Http::recorded());
        foreach (Http::recorded() as [$request]) {
            $this->assertStringStartsWith('https://routerai.ru/', $request->url());
        }
    }

    public function test_expert_profiles_keep_the_global_route(): void
    {
        $this->settings()->saveTaskProfile(self::TASK, $this->payload());

        $this->assertNull($this->settings()->getTaskProfile('expert_chat'));
        $this->assertSame(['deepseek', 'routerai'], app(LLMRouter::class)->buildExecutionPlan('expert_chat'));
        $this->assertSame('deepseek', $this->resolver()->effective('expert_chat')['effective']['provider']);
        $this->assertSame('deepseek', $this->settings()->getPrimaryProvider());
    }

    private function payload(array $overrides = []): array
    {
        return [
            'provider' => 'routerai', 'model' => 'openai/gpt-4o', 'enabled' => true, 'fallback_policy' => 'none',
            ...$overrides,
        ];
    }

    private function textRequest(): LLMChatRequest
    {
        return new LLMChatRequest('Test', [LLMChatMessage::text('user', 'Прайс')]);
    }

    private function imageRequest(): LLMChatRequest
    {
        return new LLMChatRequest('Test', [new LLMChatMessage('user', [
            new LLMTextContent('Прайс'),
            new LLMImageContent('price', 'price.png', 'image/png', 'bytes', 10, 10),
        ])]);
    }

    private function settings(): LLMSettingsRepository
    {
        return app(LLMSettingsRepository::class);
    }

    private function resolver(): LLMTaskProfileResolver
    {
        return app(LLMTaskProfileResolver::class);
    }
}

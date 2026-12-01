<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AdminAuditLog;
use App\Services\LLM\LLMEffectiveCapabilityResolver;
use App\Services\LLM\LLMProfileSmokeService;
use App\Services\LLM\LLMSettingsRepository;
use App\Services\LLM\LLMTaskProfileResolver;
use App\Services\LLM\ProviderRegistry;
use App\Services\LLM\RouterAiModelCatalogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class AdminLLMProfileController extends Controller
{
    public function __construct(
        private readonly LLMSettingsRepository $settings,
        private readonly LLMTaskProfileResolver $profiles,
        private readonly RouterAiModelCatalogService $catalog,
        private readonly LLMEffectiveCapabilityResolver $capabilities,
        private readonly LLMProfileSmokeService $smoke,
    ) {}

    public function effective(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);
        $task = $this->task($request);

        return response()->json($this->profiles->effective($task));
    }

    public function save(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);
        $task = $this->task($request);
        $data = $request->validate([
            'provider' => ['required', 'string', Rule::in(ProviderRegistry::names())],
            'model' => ['required', 'string', 'min:1', 'max:255', 'regex:/^[^\s\x00-\x1F\x7F]+$/u'],
            'enabled' => ['required', 'boolean'],
            'fallback_policy' => ['required', Rule::in(['none', 'global'])],
            'fallback_enabled' => ['sometimes', 'boolean'],
            'fallback_provider' => ['nullable', 'string', Rule::in(ProviderRegistry::names())],
            'fallback_model' => ['nullable', 'string', 'min:1', 'max:255', 'regex:/^[^\s\x00-\x1F\x7F]+$/u'],
            'reasoning_effort' => ['nullable', Rule::in(['low', 'medium', 'high'])],
            'max_output_tokens' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'temperature' => ['nullable', 'numeric', 'min:0', 'max:2'],
        ]);
        $data['fallback_enabled'] = (bool) ($data['fallback_enabled'] ?? false);
        $pinned = $this->profiles->pinnedProvider($task);
        if ($pinned !== null && $data['provider'] !== $pinned) {
            throw ValidationException::withMessages(['provider' => "Этот профиль работает только через провайдера {$pinned}."]);
        }
        if ($pinned !== null && ($data['fallback_enabled'] || $data['fallback_policy'] !== 'none')) {
            throw ValidationException::withMessages(['fallback_policy' => 'Для этого профиля резервирование недоступно.']);
        }
        if ($data['fallback_enabled'] && (empty($data['fallback_provider']) || empty($data['fallback_model']))) {
            throw ValidationException::withMessages(['fallback_provider' => 'Для включённого fallback укажите провайдера и модель.']);
        }
        if (empty($this->settings->getProviderSettings($data['provider'])['api_key'])) {
            throw ValidationException::withMessages(['provider' => 'Провайдер не настроен: отсутствует API key.']);
        }
        if ($data['fallback_enabled'] && empty($this->settings->getProviderSettings($data['fallback_provider'])['api_key'])) {
            throw ValidationException::withMessages(['fallback_provider' => 'Fallback-провайдер не настроен: отсутствует API key.']);
        }

        DB::transaction(function () use ($request, $data, $task): void {
            $old = $this->settings->getTaskProfile($task);
            $this->settings->saveTaskProfile($task, $data);
            AdminAuditLog::create([
                'admin_user_id' => $request->user()->id,
                'target_user_id' => null,
                'action' => 'llm_profile_update',
                'result' => 'success',
                'details' => [
                    'task' => $task,
                    'old' => $old === null ? null : array_intersect_key($old, array_flip(['provider', 'model', 'enabled', 'fallback_policy', 'fallback_enabled', 'fallback_provider', 'fallback_model', 'reasoning_effort', 'max_output_tokens', 'temperature'])),
                    'new' => $data,
                ],
                'ip_address' => $request->ip(),
            ]);
        });

        return response()->json($this->profiles->effective($task));
    }

    private function task(Request $request): string
    {
        $task = (string) $request->query('task', LLMTaskProfileResolver::EXPERT_CHAT);
        // The "expert-chat" URL is historical: it serves every admin-configurable task.
        if (! in_array($task, [LLMTaskProfileResolver::EXPERT_CHAT, LLMTaskProfileResolver::EXPERT_FAST, LLMTaskProfileResolver::EXPERT_DEEP, LLMTaskProfileResolver::PRICE_EXTRACTION], true)) {
            throw ValidationException::withMessages(['task' => 'Неизвестный профиль задачи.']);
        }

        return $task;
    }

    public function catalog(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);
        $query = $request->validate([
            'q' => ['sometimes', 'string', 'max:100'],
            'filter' => ['sometimes', 'array'],
            'filter.*' => [Rule::in(['vision', 'streaming', 'reasoning', 'tools', 'structured_output', 'compatible'])],
            'sort' => ['sometimes', Rule::in(['catalog', 'typical_cost', 'input_cost', 'output_cost'])],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        return response()->json($this->catalogPage($this->catalog->snapshot(), $query));
    }

    public function refreshCatalog(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        return response()->json($this->catalogPage($this->catalog->snapshot(true), []));
    }

    public function smoke(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);
        $data = $request->validate([
            'provider' => ['required', 'string', Rule::in(ProviderRegistry::names())],
            'model' => ['required', 'string', 'min:1', 'max:255', 'regex:/^[^\s\x00-\x1F\x7F]+$/u'],
            'kind' => ['required', Rule::in(['text', 'streaming', 'vision', 'pdf_ocr'])],
        ]);

        return response()->json($this->smoke->run($data['provider'], $data['model'], $data['kind']));
    }

    public function preview(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);
        $data = $request->validate([
            'provider' => ['required', 'string', Rule::in(ProviderRegistry::names())],
            'model' => ['required', 'string', 'min:1', 'max:255', 'regex:/^[^\s\x00-\x1F\x7F]+$/u'],
        ]);

        return response()->json([
            'capabilities' => $this->capabilities->resolve($data['provider'], $data['model']),
            'model_in_catalog' => $data['provider'] === 'routerai' ? $this->catalog->cachedModel($data['model']) !== null : null,
            'provider_configured' => ! empty($this->settings->getProviderSettings($data['provider'])['api_key']),
        ]);
    }

    private function catalogPage(array $snapshot, array $query): array
    {
        $matches = [];
        $needle = mb_strtolower((string) ($query['q'] ?? ''), 'UTF-8');
        $filters = $query['filter'] ?? [];
        foreach ($snapshot['models'] as $model) {
            if ($needle !== '' && ! str_contains(mb_strtolower($model['id'].' '.($model['display_name'] ?? ''), 'UTF-8'), $needle)) {
                continue;
            }
            $capabilities = $this->capabilities->resolve('routerai', $model['id'], $model);
            $match = true;
            foreach ($filters as $filter) {
                $name = $filter === 'vision' ? 'image_input' : ($filter === 'compatible' ? 'text_input' : $filter);
                if (! ($capabilities[$name] ?? false)) {
                    $match = false;
                    break;
                }
            }
            if ($match) {
                $matches[] = [...$model, 'capabilities' => $capabilities];
            }
        }

        $sort = (string) ($query['sort'] ?? 'catalog');
        if ($sort !== 'catalog') {
            usort($matches, function (array $left, array $right) use ($sort): int {
                $leftPrice = $this->catalogPriceMetric($left, $sort);
                $rightPrice = $this->catalogPriceMetric($right, $sort);

                if ($leftPrice === null || $rightPrice === null) {
                    return $leftPrice === null && $rightPrice === null
                        ? strcmp($left['id'], $right['id']) : ($leftPrice === null ? 1 : -1);
                }

                return ($leftPrice <=> $rightPrice) ?: strcmp($left['id'], $right['id']);
            });
        }

        $page = (int) ($query['page'] ?? 1);

        return [
            'status' => $snapshot['status'],
            'fetched_at' => $snapshot['fetched_at'],
            'error_code' => $snapshot['error_code'],
            'total' => count($matches),
            'page' => $page,
            'per_page' => 40,
            'models' => array_slice($matches, ($page - 1) * 40, 40),
        ];
    }

    private function catalogPriceMetric(array $model, string $sort): ?float
    {
        $pricing = is_array($model['pricing'] ?? null) ? $model['pricing'] : [];
        $units = is_array($model['pricing_units'] ?? null) ? $model['pricing_units'] : [];
        $inputKey = array_key_exists('prompt', $pricing) ? 'prompt' : (array_key_exists('input', $pricing) ? 'input' : null);
        $outputKey = array_key_exists('completion', $pricing) ? 'completion' : (array_key_exists('output', $pricing) ? 'output' : null);
        $input = $inputKey === null ? null : $this->tokenPrice($pricing[$inputKey], $units[$inputKey] ?? null);
        $output = $outputKey === null ? null : $this->tokenPrice($pricing[$outputKey], $units[$outputKey] ?? null);

        return match ($sort) {
            'input_cost' => $input,
            'output_cost' => $output,
            'typical_cost' => $input === null || $output === null ? null : $input * 20000 + $output * 2000,
            default => null,
        };
    }

    private function tokenPrice(mixed $value, mixed $unit): ?float
    {
        if (! is_numeric($value) || ! is_string($unit) || strtolower($unit) !== 'token') {
            return null;
        }

        $price = (float) $value;

        return is_finite($price) && $price >= 0 ? $price : null;
    }

    private function authorizeAdmin(Request $request): void
    {
        if (! $request->user() || (int) $request->user()->id !== 1) {
            abort(403, 'Access denied. Admin only.');
        }
    }
}

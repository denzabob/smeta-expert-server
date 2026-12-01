<?php

declare(strict_types=1);

namespace App\Services\LLM\DTO;

/**
 * Plain-text response from an LLM chat completion.
 */
final class LLMChatResponse
{
    public function __construct(
        public readonly string $provider,
        public readonly string $model,
        public readonly string $content,
        public readonly int $latencyMs,
        public readonly ?int $promptTokens = null,
        public readonly ?int $completionTokens = null,
        public readonly ?float $costUsd = null,
        public readonly ?int $totalTokens = null,
        public readonly ?int $cachedTokens = null,
        public readonly ?int $reasoningTokens = null,
        public readonly array $metadata = [],
        public readonly array $parsedFiles = [],
        /** Why the model stopped, as reported upstream; null when the provider does not say. */
        public readonly ?string $finishReason = null,
    ) {
    }

    /** The answer was cut off at the output token limit. */
    public function isTruncated(): bool
    {
        return $this->finishReason === 'length';
    }
}

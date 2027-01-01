<?php

namespace App\Services;

use Laravel\Ai\Responses\Data\TextUsage;

class AgentCostEstimator
{
    public function estimate(?string $provider, ?string $model, TextUsage $usage): float
    {
        $provider = strtolower($provider ?? '');
        // Index directly because a model identifier can contain dots or slashes.
        $prices = config('ai.model_pricing', []);
        $rates = $prices[$provider][$model] ?? null;

        if (! is_array($rates) || ! $this->valid($rates['input'] ?? null) || ! $this->valid($rates['output'] ?? null)) {
            [$input, $output] = match ($provider) {
                'anthropic' => [3.00, 15.00],
                'openai' => [2.50, 10.00],
                'gemini', 'google' => [0.15, 0.60],
                'deepseek' => [0.14, 0.28],
                default => [1.00, 3.00],
            };

            $rates = ['input' => $input, 'output' => $output];
        }

        // The SDK includes cache reads and writes in inputTokens, and reasoning in outputTokens.
        $read = max(0, $usage->cacheReadInputTokens ?? 0);
        $write = max(0, $usage->cacheWriteInputTokens ?? 0);
        if ($read + $write > $usage->inputTokens) {
            $read = $write = 0;
        }

        $readRate = $this->valid($rates['cache_read'] ?? null) ? $rates['cache_read'] : $rates['input'];
        $writeRate = $this->valid($rates['cache_write'] ?? null) ? $rates['cache_write'] : $rates['input'];

        return round((($usage->inputTokens - $read - $write) * $rates['input']
            + $read * $readRate + $write * $writeRate
            + $usage->outputTokens * $rates['output']) / 1_000_000, 6);
    }

    private function valid(mixed $rate): bool
    {
        return is_numeric($rate) && is_finite((float) $rate) && $rate >= 0;
    }
}

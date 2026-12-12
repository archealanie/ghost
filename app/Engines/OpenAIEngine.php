<?php

namespace App\Engines;

use Closure;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Text-only engine on the OpenAI Responses API (OPENAI_API_KEY). It never touches the repo:
 * Ghost routes it only to read-only steps (specs, reviews, docs) and puts the context in the prompt.
 */
class OpenAIEngine implements Engine
{
    public function __construct(protected array $config = []) {}

    public function key(): string
    {
        return 'openai';
    }

    public function kind(): string
    {
        return 'chat';
    }

    public function versionCommand(): ?array
    {
        return null;
    }

    public function run(EngineTask $task, Closure $onEvent): EngineResult
    {
        $model = $task->model ?: 'gpt-5-mini';
        $onEvent('status', ['text' => 'Request sent', 'model' => $model]);

        try {
            $payload = ['model' => $model, 'input' => $task->prompt];
            if ($task->systemPrompt !== '') {
                $payload['instructions'] = $task->systemPrompt;
            }
            if ($task->effort) {
                $payload['reasoning'] = ['effort' => $task->effort];
            }

            $response = Http::withToken((string) ($this->config['api_key'] ?? ''))
                ->timeout($task->timeout ?? config('ghost.agent_timeout', 1800))
                ->acceptJson()
                ->post(rtrim($this->config['base_url'] ?? 'https://api.openai.com/v1', '/').'/responses', $payload);
        } catch (Throwable $e) {
            return new EngineResult(false, '', error: Str::limit($e->getMessage(), 2000), model: $model);
        }

        if ($response->failed()) {
            $error = (string) ($response->json('error.message') ?? 'OpenAI API error '.$response->status());
            $onEvent('error', ['text' => $error]);

            return new EngineResult(false, '', exitCode: $response->status(), error: $error, model: $model);
        }

        $text = (string) collect($response->json('output', []))
            ->where('type', 'message')
            ->flatMap(fn ($m) => $m['content'] ?? [])
            ->where('type', 'output_text')
            ->pluck('text')
            ->implode("\n");

        $in = (int) $response->json('usage.input_tokens', 0);
        $out = (int) $response->json('usage.output_tokens', 0);
        $price = $this->config['price_per_mtok'] ?? null;
        $cost = $price ? round(($in * ($price['in'] ?? 0) + $out * ($price['out'] ?? 0)) / 1_000_000, 4) : 0.0;

        if (trim($text) !== '') {
            $onEvent('message', ['text' => $text]);
        }
        $onEvent('usage', ['tokens_in' => $in, 'tokens_out' => $out]);

        return new EngineResult(true, $text, 0, $in, $out, sessionId: $response->json('id'), model: $response->json('model', $model), costUsd: $cost);
    }
}

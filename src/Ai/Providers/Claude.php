<?php
declare(strict_types=1);

namespace Align\Ai\Providers;

use Align\Ai\AiException;

/**
 * 2.29.0 Claude, through Anthropic's Messages API (POST /v1/messages, x-api-key and anthropic-version headers).
 * Input tokens include those written to and read from the prompt cache, so the monthly limit counts them.
 *
 * Security assumptions: as Base; the key is only sent to api.anthropic.com.
 */
final class Claude extends Base
{
    /** See Provider::key(). */
    public function key(): string { return 'claude'; }

    /** See Provider::name(). */
    public function name(): string { return 'Claude (Anthropic)'; }

    /** Anthropic's API. */
    protected function host(): string { return 'https://api.anthropic.com'; }

    /** Claude reads PDFs itself (document blocks). */
    public function readsPdf(): bool
    {
        return true;
    }

    /**
     * See Provider::ask(). PDFs go first as base64 document blocks. Thinking is left to the model (every current one decides
     * itself) and steered with effort; the answer is the text blocks joined, thinking left out.
     */
    public function ask(string $model, string $system, string $user, int $maxOutput, array $pdfs = [], array $opt = []): array
    {
        $content = [];
        foreach ($pdfs as $p) {
            $content[] = ['type' => 'document', 'source' => ['type' => 'base64', 'media_type' => 'application/pdf', 'data' => base64_encode($p['bytes'])], 'title' => $p['name']];
        }
        $content[] = ['type' => 'text', 'text' => $user];
        return $this->converse($model, $this->base() . '/v1/messages', $this->headers(), fn(array $have, int $max) => [
            'model' => $model, 'max_tokens' => $max, 'stream' => true, 'system' => $system, 'messages' => [['role' => 'user', 'content' => $content]],
        ] + ($have ? ['output_config' => (in_array('effort', $have, true) ? ['effort' => $opt['effort']] : [])
            + (in_array('schema', $have, true) ? ['format' => ['type' => 'json_schema', 'schema' => $opt['schema']]] : [])] : []), function (array $j, array &$acc): void {
            switch ($j['type'] ?? '') {
                case 'message_start':
                    $this->usage($j['message']['usage'] ?? null, $acc);
                    break;
                case 'content_block_delta':
                    if (($j['delta']['type'] ?? '') === 'text_delta' && is_string($j['delta']['text'] ?? null)) {
                        $acc['text'] .= $j['delta']['text'];
                    }
                    break;
                case 'message_delta':
                    $this->usage($j['usage'] ?? null, $acc);
                    $acc['stop'] = match ($j['delta']['stop_reason'] ?? null) {
                        null => $acc['stop'], 'end_turn', 'stop_sequence' => 'done', 'max_tokens' => 'length', 'refusal' => 'refused',
                        'model_context_window_exceeded' => 'context', 'schema_enforcement_failed' => 'schema', default => 'other',
                    };
                    break;
                case 'error':
                    $acc['error'] = ['message' => (string) ($j['error']['message'] ?? ''), 'busy' => in_array($j['error']['type'] ?? '', ['overloaded_error', 'rate_limit_error'], true)];
            }
        }, $maxOutput, $opt);
    }

    /** Takes a usage object in: its counts are running totals, so the largest of each wins. */
    private function usage(mixed $u, array &$acc): void
    {
        if (is_array($u)) {
            $acc['usage'] = true;
            $acc['input'] = max($acc['input'], self::count($u['input_tokens'] ?? 0) + self::count($u['cache_creation_input_tokens'] ?? 0) + self::count($u['cache_read_input_tokens'] ?? 0));
            $acc['output'] = max($acc['output'], self::count($u['output_tokens'] ?? 0));
        }
    }

    /** The key and API version headers. */
    private function headers(): array
    {
        return ['x-api-key' => $this->apiKey(), 'anthropic-version' => '2023-06-01'];
    }

    /** See Provider::models(). */
    public function models(): array
    {
        $j = $this->read($this->base() . '/v1/models?limit=100', $this->headers());
        return self::list($j['data'] ?? null, fn($m) => [$m['id'] ?? '', $m['display_name'] ?? '']);
    }
}

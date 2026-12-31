<?php
declare(strict_types=1);

namespace Align\Ai\Providers;

/**
 * 2.29.0 OpenAI's Chat Completions API (POST /v1/chat/completions, Bearer key). Grok (xAI) speaks the same API and
 * extends this class with its own host. Output tokens include reasoning tokens (completion_tokens counts them).
 *
 * Security assumptions: as Base; the key is only sent to the provider's own host (api.openai.com, or api.x.ai).
 */
class OpenAi extends Base
{
    /** See Provider::key(). */
    public function key(): string { return 'openai'; }

    /** See Provider::name(). */
    public function name(): string { return 'OpenAI'; }

    /** OpenAI's API. */
    protected function host(): string { return 'https://api.openai.com'; }

    /** The field that caps the answer's length (OpenAI's current name for it). */
    protected function maxField(): string { return 'max_completion_tokens'; }

    /** OpenAI reads PDFs itself (file parts); Grok overrides this. */
    public function readsPdf(): bool
    {
        return true;
    }

    /** See Provider::ask(). PDFs go first as file parts (a data: URL). */
    public function ask(string $model, string $system, string $user, int $maxOutput, array $pdfs = [], array $opt = []): array
    {
        $parts = [];
        foreach ($pdfs as $p) {
            $parts[] = ['type' => 'file', 'file' => ['filename' => $p['name'], 'file_data' => 'data:application/pdf;base64,' . base64_encode($p['bytes'])]];
        }
        return $this->converse($model, $this->base() . '/v1/chat/completions', ['Authorization' => 'Bearer ' . $this->apiKey()], fn(array $have, int $max) => [
            'model' => $model, $this->maxField() => $max, 'stream' => true, 'stream_options' => ['include_usage' => true],
            'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $parts ? [...$parts, ['type' => 'text', 'text' => $user]] : $user]],
        ] + (in_array('effort', $have, true) ? ['reasoning_effort' => $opt['effort']] : [])
          + (in_array('schema', $have, true) ? ['response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'answer', 'strict' => true, 'schema' => $opt['schema']]]] : []), function (array $j, array &$acc): void {
            if (isset($j['error'])) {
                $acc['error'] = ['message' => is_string($j['error']['message'] ?? null) ? $j['error']['message'] : '', 'busy' => in_array($j['error']['type'] ?? '', ['server_error', 'rate_limit_error', 'overloaded_error'], true)];
            }
            $c = $j['choices'][0] ?? [];
            if (is_string($c['delta']['content'] ?? null)) {
                $acc['text'] .= $c['delta']['content'];
            }
            if (is_string($c['delta']['refusal'] ?? null) && $c['delta']['refusal'] !== '') {
                $acc['refused'] = true;
            }
            if (is_string($c['finish_reason'] ?? null)) {
                $acc['stop'] = match ($c['finish_reason']) { 'stop' => empty($acc['refused']) ? 'done' : 'refused', 'length' => 'length', 'content_filter' => 'refused', default => 'other' };
            }
            if (is_array($j['usage'] ?? null)) {
                $acc['usage'] = true;
                $acc['input'] = max($acc['input'], self::count($j['usage']['prompt_tokens'] ?? 0));
                // the total too: a provider may leave thinking out of completion_tokens and still bill it
                $acc['output'] = max($acc['output'], self::count($j['usage']['completion_tokens'] ?? 0), self::count($j['usage']['total_tokens'] ?? 0) - self::count($j['usage']['prompt_tokens'] ?? 0));
            }
        }, $maxOutput, $opt);
    }

    /** See Provider::models(). Newest first; the ones that aren't for text (images, sound, embeddings) are left out by name. */
    public function models(): array
    {
        $rows = $this->read($this->base() . '/v1/models', ['Authorization' => 'Bearer ' . $this->apiKey()])['data'] ?? null;
        $rows = array_filter(is_array($rows) ? $rows : [], fn($m) => is_array($m) && !preg_match('/embed|tts|whisper|audio|realtime|image|dall-e|sora|moderation|transcribe|video|imagine/i', (string) ($m['id'] ?? '')));
        usort($rows, fn($a, $b) => (int) ($b['created'] ?? 0) <=> (int) ($a['created'] ?? 0));
        return self::list($rows, fn($m) => [$m['id'] ?? '', '']);
    }
}

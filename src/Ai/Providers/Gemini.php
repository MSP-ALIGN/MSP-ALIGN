<?php
declare(strict_types=1);

namespace Align\Ai\Providers;

use Align\Ai\AiException;

/**
 * 2.29.0 Gemini, through Google's Generative Language API (POST /v1beta/models/{model}:generateContent, the key in
 * the x-goog-api-key header, never in the address). Output tokens include "thinking" tokens, which Google bills.
 *
 * Security assumptions: as Base; the key is only sent to generativelanguage.googleapis.com. The model name goes into
 * the address, so Ai::model() allows only letters, digits and . _ - (checked again here) and it is URL-encoded.
 */
final class Gemini extends Base
{
    /** See Provider::key(). */
    public function key(): string { return 'gemini'; }

    /** See Provider::name(). */
    public function name(): string { return 'Gemini (Google)'; }

    /** Google's API. */
    protected function host(): string { return 'https://generativelanguage.googleapis.com'; }

    /** Gemini reads PDFs itself (inline data). */
    public function readsPdf(): bool
    {
        return true;
    }

    /** Gemini takes about 20 MB a request with files in it. */
    public function maxBytes(): int
    {
        return 14 * 1024 * 1024;
    }

    /** See Provider::ask(). PDFs go first as inline data. The answer is the first candidate's text parts joined, thoughts left out. */
    public function ask(string $model, string $system, string $user, int $maxOutput, array $pdfs = [], array $opt = []): array
    {
        $model = preg_replace('#^models/#', '', $model) ?? '';
        if (!preg_match('/^[A-Za-z0-9._-]+$/', $model)) {
            throw new AiException('A Gemini model name has only letters, digits, dots, dashes and underscores (for example the name shown in Google AI Studio).');
        }
        $refused = ['SAFETY', 'RECITATION', 'BLOCKLIST', 'PROHIBITED_CONTENT', 'SPII', 'LANGUAGE'];
        return $this->converse($model, $this->base() . '/v1beta/models/' . rawurlencode($model) . ':streamGenerateContent?alt=sse', ['x-goog-api-key' => $this->apiKey()], fn(array $have, int $max) => [
            'systemInstruction' => ['parts' => [['text' => $system]]],
            'contents' => [['role' => 'user', 'parts' => [...array_map(fn($p) => ['inline_data' => ['mime_type' => 'application/pdf', 'data' => base64_encode($p['bytes'])]], $pdfs), ['text' => $user]]]],
            'generationConfig' => ['maxOutputTokens' => $max]
                // a budget in tokens: every thinking Gemini model takes one (-1: as much as it wants)
                + (in_array('effort', $have, true) ? ['thinkingConfig' => ['thinkingBudget' => ['low' => 2048, 'medium' => 8192][$opt['effort']] ?? -1]] : [])
                + (in_array('schema', $have, true) ? ['responseMimeType' => 'application/json', 'responseJsonSchema' => $opt['schema']] : []),
        ], function (array $j, array &$acc) use ($refused): void {
            if (isset($j['error'])) {
                $acc['error'] = ['message' => is_string($j['error']['message'] ?? null) ? $j['error']['message'] : '', 'busy' => in_array((int) ($j['error']['code'] ?? 0), [429, 503], true)];
            }
            foreach (is_array($j['candidates'][0]['content']['parts'] ?? null) ? $j['candidates'][0]['content']['parts'] : [] as $p) {
                if (is_array($p) && is_string($p['text'] ?? null) && empty($p['thought'])) {
                    $acc['text'] .= $p['text'];
                }
            }
            if (is_string($j['promptFeedback']['blockReason'] ?? null)) {
                $acc['stop'] = 'refused';
            } elseif (is_string($j['candidates'][0]['finishReason'] ?? null)) {
                $f = $j['candidates'][0]['finishReason'];
                $acc['stop'] = match (true) { $f === 'STOP' => 'done', $f === 'MAX_TOKENS' => 'length', in_array($f, $refused, true) => 'refused', default => 'other' };
            }
            if (is_array($u = $j['usageMetadata'] ?? null)) { // running totals
                $acc['usage'] = true;
                $acc['input'] = max($acc['input'], self::count($u['promptTokenCount'] ?? 0));
                $acc['output'] = max($acc['output'], self::count($u['candidatesTokenCount'] ?? 0) + self::count($u['thoughtsTokenCount'] ?? 0));
            }
        }, $maxOutput, $opt);
    }

    /** See Provider::models(): the ones that write text. */
    public function models(): array
    {
        $rows = $this->read($this->base() . '/v1beta/models?pageSize=200', ['x-goog-api-key' => $this->apiKey()])['models'] ?? null;
        return self::list(array_filter(is_array($rows) ? $rows : [], fn($m) => is_array($m) && in_array('generateContent', (array) ($m['supportedGenerationMethods'] ?? []), true)
            && !preg_match('/embed|tts|image|audio|live/i', (string) ($m['name'] ?? ''))), fn($m) => [preg_replace('#^models/#', '', (string) ($m['name'] ?? '')), $m['displayName'] ?? '']);
    }
}

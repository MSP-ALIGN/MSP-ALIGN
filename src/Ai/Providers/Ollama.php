<?php
declare(strict_types=1);

namespace Align\Ai\Providers;

use Align\Ai\AiException;
use Align\Settings;

/**
 * 2.29.0 A self-hosted Ollama server (POST /api/chat, streamed since 2.59.0), at the address saved under Integrations → AI.
 * An API key is optional: when one is saved it is sent as a Bearer token (for an Ollama behind a proxy that asks
 * for one). Tokens are Ollama's own counts (prompt_eval_count and eval_count), so the monthly limit works the same.
 *
 * Security assumptions: as Base. The address passed Connector::save (https, or http:// only to an address on a
 * private network (2.29.0, often how Ollama runs in-house), no loopback unless allow_local_integrations, never cloud
 * metadata) and HttpClient checks it again on every request, including the address it connected to; the saved key
 * is only sent there (moving the address needs the key typed again, Connectors\Ai::save).
 */
final class Ollama extends Base
{
    /** See Provider::key(). */
    public function key(): string { return 'ollama'; }

    /** See Provider::name(). */
    public function name(): string { return 'Ollama (self-hosted)'; }

    /** http:// is allowed to a private address: an in-house Ollama often has no TLS (HttpClient checks the address). */
    protected function privateHttp(): bool
    {
        return true;
    }

    /** The saved server address. */
    protected function host(): string
    {
        $u = rtrim(trim((string) Settings::get('ai_ollama_url', '')), '/');
        if ($u === '') {
            throw new AiException('Enter your Ollama server\'s address under Integrations → AI.');
        }
        return $u;
    }

    /** 2.59.0 The context when none is saved: Ollama's own default is often 4,096 tokens, too few for a document. */
    public const DEFAULT_CONTEXT = 32_768;

    /** 2.59.0 How many tokens (material and answer) the server is told to hold (setting ai_ollama_context). */
    public static function context(): int
    {
        return max(4096, min(1_000_000, Settings::int('ai_ollama_context', self::DEFAULT_CONTEXT)));
    }

    /**
     * See Provider::ask(). Ollama takes no PDF files ($pdfs is always empty: readsPdf() is false, so Align sends their text). 2.59.0 The
     * context is set on each request; material that doesn't fit is refused before it's sent, because Ollama would drop the start of
     * it without a word, and an answer about a document it only partly read is worse than none.
     */
    public function ask(string $model, string $system, string $user, int $maxOutput, array $pdfs = [], array $opt = []): array
    {
        $key = Settings::secret('ai_api_key');
        $ctx = self::context();
        $in = (int) ceil((strlen($system) + strlen($user)) / 3.5);
        if ($in + 1000 > $ctx) {
            throw new AiException('That is about ' . number_format($in) . ' tokens, more than your Ollama server is set to read at once (' . number_format($ctx) . '). Use fewer or shorter documents, or raise "How much it can read" under Integrations → AI if the server has the memory.', material: true);
        }
        $r = $this->converse($model, $this->base() . '/api/chat', $key ? ['Authorization' => 'Bearer ' . $key] : [], fn(array $have, int $max) => [
            'model' => $model, 'stream' => true, 'options' => ['num_predict' => min($max, $ctx - $in), 'num_ctx' => $ctx],
            'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]],
        ] + (in_array('schema', $have, true) ? ['format' => $opt['schema']] : []), function (array $j, array &$acc): void {
            if (is_string($j['error'] ?? null)) {
                $acc['error'] = ['message' => $j['error'], 'busy' => false];
            }
            if (is_string($j['message']['content'] ?? null)) {
                $acc['text'] .= $j['message']['content'];
            }
            if (!empty($j['done'])) {
                $acc['stop'] = ($j['done_reason'] ?? null) === 'length' ? 'length' : 'done';
                $acc['usage'] = isset($j['prompt_eval_count']) || isset($j['eval_count']);
                $acc['input'] = self::count($j['prompt_eval_count'] ?? 0);
                $acc['output'] = self::count($j['eval_count'] ?? 0);
            }
        }, $maxOutput, array_diff_key($opt, ['effort' => 1])); // the model's own setting decides whether it thinks
        return ['max' => min($r['max'], $ctx - $in)] + $r;
    }

    /** See Provider::models(): the ones pulled on the server. */
    public function models(): array
    {
        $key = Settings::secret('ai_api_key');
        return self::list($this->read($this->base() . '/api/tags', $key ? ['Authorization' => 'Bearer ' . $key] : [])['models'] ?? null, fn($m) => [$m['name'] ?? '', '']);
    }
}

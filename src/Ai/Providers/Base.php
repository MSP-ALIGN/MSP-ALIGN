<?php
declare(strict_types=1);

namespace Align\Ai\Providers;

use Align\Ai\AiException;
use Align\Ai\Provider;
use Align\Config;
use Align\Http\HttpClient;
use Align\Http\HttpException;
use Align\Settings;

/**
 * 2.29.0 What the AI providers share: the address (the provider's fixed host, or the test mock), sending one JSON
 * request, and turning HTTP errors into messages an admin can act on.
 *
 * Security assumptions: requests go through HttpClient (https only, no loopback or cloud metadata, no redirects
 * followed, responses capped). The address override ai_api_base is honoured only with allow_insecure_integrations
 * (a development copy talking to tests/mock-ai.php), so a saved key can't be pointed at another server from the
 * settings table on a real install. Error messages carry the provider's name, the status and at most 200
 * characters of the provider's own error text (control characters removed), never the key or the prompt.
 */
abstract class Base implements Provider
{
    /** 2.59.0 Seconds without a byte before a request is given up: a model may think for minutes before it writes. */
    protected const IDLE = 300;

    /** 2.59.0 Waits (seconds) before trying a busy provider again; nothing was answered or billed then. */
    private const WAITS = [3, 10, 30];

    /** 2.59.0 Parts of a request not every model knows, and what its refusal mentions: left out for that model from then on. */
    private const OPTIONAL = ['effort' => '/effort|thinking|think\b|reasoning/i', 'schema' => '/output_config\.format|response_format|json_?schema|schema|structured output/i'];

    /** The provider's own API address (no trailing slash). */
    abstract protected function host(): string;

    /** The address requests go to: the provider's, or the mock's on a development copy (ai_api_base/<key>). */
    protected function base(): string
    {
        $o = Config::get('allow_insecure_integrations', false) ? trim((string) Settings::get('ai_api_base', '')) : '';
        return $o !== '' ? rtrim($o, '/') . '/' . $this->key() : $this->host();
    }

    /** See Provider::readsPdf(): not unless the provider says so. */
    public function readsPdf(): bool
    {
        return false;
    }

    /** Whether plain http:// may be used to an address on a private network (only a self-hosted server). */
    protected function privateHttp(): bool
    {
        return false;
    }

    /** The saved API key, or an AiException naming what to do when there's none. */
    protected function apiKey(): string
    {
        $k = Settings::secret('ai_api_key');
        if ($k === null || $k === '') {
            throw new AiException('No API key is saved for ' . $this->name() . '. Add it under Integrations → AI.');
        }
        return $k;
    }

    /** 2.59.0 23 MB of files (about 31 MB once encoded: Claude takes 32 MB a request), unless the provider takes less. */
    public function maxBytes(): int
    {
        return 23 * 1024 * 1024;
    }

    /**
     * 2.59.0 Sends one request and reads its answer as a stream. $build(array $have, int $max): the body for the parts this model knows
     * (keys of OPTIONAL) and that many output tokens. $event(array $json, array &$acc): takes one piece of the answer into $acc ('text',
     * 'input', 'output', 'stop', all set up here). $opt as Provider::ask(). A busy provider (429, 503, 529) is asked again after a
     * wait; a part the model doesn't know is left out, and remembered for that model. Throws AiException.
     */
    protected function converse(string $model, string $url, array $headers, callable $build, callable $event, int $max, array $opt): array
    {
        $skip = self::learned($this->key(), $model);
        $have = array_diff(array_keys(array_filter(['effort' => $opt['effort'] ?? null, 'schema' => $opt['schema'] ?? null])), $skip['without']);
        $max = min($max, $skip['max'] ?: $max);
        for ($try = 0, $learn = 0; ; ) {
            $acc = ['text' => '', 'input' => 0, 'output' => 0, 'stop' => null, 'error' => null, 'usage' => false];
            $buffer = '';
            $take = function (string $line) use (&$acc, $event): void {
                $line = trim($line);
                if (str_starts_with($line, 'data:')) {
                    $line = trim(substr($line, 5));
                }
                $j = $line !== '' && $line[0] === '{' ? json_decode($line, true) : null;
                if (is_array($j)) {
                    $event($j, $acc);
                }
            };
            try {
                $json = json_encode($build(array_values($have), $max), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new AiException('The text couldn\'t be sent to ' . $this->name() . ' (it isn\'t valid UTF-8).');
            }
            if (strlen($json) > $this->maxBytes() * 1.4) {
                throw new AiException('These files are too large to send to ' . $this->name() . ' at once. Use fewer or smaller files.', material: true);
            }
            try {
                $r = (new HttpClient(60, 1, $this->privateHttp()))->stream($url, $headers + ['Content-Type' => 'application/json', 'Accept' => 'text/event-stream, application/json'], $json,
                    function (string $data) use (&$buffer, &$acc, $take, $opt): bool {
                        $buffer .= $data;
                        while (($n = strpos($buffer, "\n")) !== false) {
                            $take(substr($buffer, 0, $n));
                            $buffer = substr($buffer, $n + 1);
                        }
                        return !isset($opt['onText']) || $opt['onText'](mb_strlen($acc['text'])) !== false;
                    }, static::IDLE);
            } catch (HttpException $e) {
                throw new AiException($this->name() . ': ' . $e->getMessage());
            }
            $take($buffer);
            if ($r['stopped']) {
                throw new AiException('Stopped.', billed: true, stopped: true);
            }
            $busy = in_array($r['status'], [429, 503, 529], true) || (is_array($acc['error']) && $acc['error']['busy'] && $acc['text'] === '');
            if ($busy && $try < count(self::WAITS)) {
                $this->wait(max(self::WAITS[$try++], min(60, $r['retry_after'])), $opt);
                continue;
            }
            if ($r['status'] === 400 && $learn++ < 4) {
                $said = $this->remoteText($r['body']);
                if (preg_match('/context|prompt|input (tokens|length)|too long/i', $said) && preg_match('/token/i', $said)) { // together too long this time: less room for the answer, nothing learned
                    if ($max >= 8000) {
                        $max = intdiv($max, 2);
                        continue;
                    }
                } elseif (preg_match('/max(_completion|_output)?_?tokens|maxOutputTokens|num_predict/i', $said) && ($n = self::smaller($said, $max)) !== null) {
                    $max = $n;
                    self::learn($this->key(), $model, null, $n);
                    continue;
                }
                foreach ($have as $i => $part) {
                    if (preg_match(self::OPTIONAL[$part], $said)) {
                        unset($have[$i]);
                        if (preg_match('/support|unknown|unrecogni|unexpected|not permitted|extra inputs|not available|invalid (name|parameter|argument)/i', $said)) { // the model doesn't know it at all, not just this one
                            self::learn($this->key(), $model, $part, null);
                        }
                        continue 2;
                    }
                }
            }
            if ($r['status'] !== 0 && ($r['status'] < 200 || $r['status'] >= 300)) {
                throw $this->refusal($r['status'], $r['body']);
            }
            if ($r['error'] !== '' || $r['status'] === 0) {
                throw new AiException($this->name() . ' ' . ($r['started'] ? 'stopped answering part of the way' : 'couldn\'t be reached') . ' (' . ($r['error'] ?: 'no answer') . '). Try again in a minute.', billed: $r['sent'], retry: true);
            }
            if (is_array($acc['error'])) {
                throw new AiException($this->name() . ' stopped with a problem' . ($acc['error']['busy'] ? ' (it is busy)' : '') . '. Try again in a minute.' . $this->says($acc['error']['message']), billed: $acc['text'] !== '', retry: true);
            }
            if ($acc['stop'] === null || !$acc['usage']) {
                throw new AiException($this->name() . ($acc['stop'] === null ? '\'s answer broke off before its end. Try again in a minute.' : ' answered without saying how many tokens it used.'), billed: true, retry: true);
            }
            return ['text' => $acc['text'], 'input' => $acc['input'], 'output' => $acc['output'], 'stop' => $acc['stop'], 'max' => $max];
        }
    }

    /** Waits $seconds, a second at a time, so a person can still stop it. */
    private function wait(int $seconds, array $opt): void
    {
        for ($i = 0; $i < $seconds; $i++) {
            if (isset($opt['onText']) && $opt['onText'](0) === false) {
                throw new AiException('Stopped.', stopped: true);
            }
            sleep(1);
        }
    }

    /** The largest whole number in a provider's message below $max and at least 1,000: the most this model can write. */
    private static function smaller(string $said, int $max): ?int
    {
        preg_match_all('/\d[\d,]*/', $said, $m);
        $n = array_filter(array_map(fn($x) => (int) str_replace(',', '', $x), $m[0]), fn($x) => $x >= 1000 && $x < $max);
        return $n ? max($n) : null;
    }

    /** What was learned about this model from its refusals: ['without' => parts it doesn't know, 'max' => the most it can write (0: no limit known)]. */
    private static function learned(string $provider, string $model): array
    {
        $all = json_decode((string) Settings::get('ai_learned', '{}'), true);
        $v = is_array($all) ? ($all["$provider/$model"] ?? []) : [];
        if ((int) ($v['at'] ?? 0) < time() - 30 * 86400) {
            $v = []; // models change: asked again after a month (and after the settings are saved)
        }
        return ['without' => array_values(array_intersect((array) ($v['without'] ?? []), array_keys(self::OPTIONAL))), 'max' => max(0, (int) ($v['max'] ?? 0))];
    }

    /** Remembers one more thing about a model (the last 20 models). */
    private static function learn(string $provider, string $model, ?string $without, ?int $max): void
    {
        $all = json_decode((string) Settings::get('ai_learned', '{}'), true) ?: [];
        $v = self::learned($provider, $model);
        unset($all["$provider/$model"]);
        $all["$provider/$model"] = ['without' => array_values(array_unique(array_filter([...$v['without'], $without]))), 'max' => $max ?? $v['max'], 'at' => time()];
        Settings::set('ai_learned', json_encode(array_slice($all, -20, null, true)));
    }

    /** GETs $url and returns the decoded JSON object (the model list). Throws AiException. */
    protected function read(string $url, array $headers): array
    {
        try {
            $j = (new HttpClient(30, 2, $this->privateHttp()))->getJson($url, $headers);
        } catch (HttpException $e) {
            throw $e->status > 0 ? $this->refusal($e->status, $e->body) : new AiException($this->name() . ': ' . $e->getMessage());
        }
        return is_array($j) ? $j : throw new AiException($this->name() . ' didn\'t answer with a list of models.');
    }

    /** An error status as a sentence an admin can act on. */
    private function refusal(int $status, string $body): AiException
    {
        $said = $this->remoteText($body);
        $detail = $this->says($said);
        // Some say 400 for a wrong key or an empty account: that isn't about the document that was sent
        $account = preg_match('/key|credit|billing|balance|quota|permission|account|organi[sz]ation|region|location|model/i', $said) === 1;
        return new AiException(match (true) {
            // No provider text here: some quote part of the key back
            $status === 401, $status === 403, $status === 400 && preg_match('/api[ _-]?key/i', $said) === 1 => $this->name() . ' refused the API key (' . $status . '). Check it under Integrations → AI.',
            $status === 402 => $this->name() . ' says the account is out of credit (402). Add credit with the provider.',
            $status === 404 => $this->name() . ' doesn\'t know that model, or the address is wrong (404). Check the model name under Integrations → AI.' . $detail,
            $status === 413 => 'The files are too large for ' . $this->name() . ' (413). Use fewer or smaller files.',
            $status === 429 => $this->name() . ' is limiting requests or your account is out of credit (429). Try again in a few minutes.' . $detail,
            $status === 400 => $this->name() . ' couldn\'t take the request (400).' . $detail,
            $status === 503, $status === 529 => $this->name() . ' is busy (' . $status . '). Align tried a few times. Try again in a few minutes.',
            $status >= 500 => $this->name() . ' had a problem answering (' . $status . '). Try again in a minute.',
            default => $this->name() . ': HTTP ' . $status . '.' . $detail,
        }, billed: $status >= 500 && !in_array($status, [503, 529], true), retry: $status === 429 || $status >= 500, material: $status === 413 || ($status === 400 && !$account), doubt: $status === 400);
    }

    /** The message in a provider's error answer (untrusted), or ''. */
    private function remoteText(string $body): string
    {
        $j = json_decode($body, true);
        $m = is_array($j) ? ($j['error']['message'] ?? $j['error'] ?? $j['message'] ?? $j[0]['error']['message'] ?? null) : null;
        return is_string($m) ? $m : '';
    }

    /** " The provider says: …" ($m: its message; 200 characters, no control characters), or ''. */
    private function says(string $m): string
    {
        return trim($m) === '' ? '' : ' ' . $this->name() . ' says: ' . mb_strimwidth(trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $m) ?? ''), 0, 200, '…');
    }

    /** The models in $rows (untrusted) as [['id', 'name']]: $pick gives a row's [id, name]; ids Ai::model() wouldn't take are left out. At most 200. */
    protected static function list(mixed $rows, callable $pick): array
    {
        $out = [];
        foreach (is_array($rows) ? array_slice($rows, 0, 1000) : [] as $m) {
            [$id, $name] = is_array($m) ? $pick($m) : ['', ''];
            if (is_string($id) && preg_match('#^[A-Za-z0-9][A-Za-z0-9._:/@-]{0,119}$#', $id)) {
                $out[$id] = ['id' => $id, 'name' => is_string($name) && $name !== '' ? mb_substr($name, 0, 120) : $id];
            }
        }
        return array_slice(array_values($out), 0, 200);
    }

    /** A token count from the answer (anything but a non-negative whole number counts as 0). */
    protected static function count(mixed $v): int
    {
        return is_int($v) && $v > 0 ? $v : (is_numeric($v) && (float) $v > 0 ? (int) $v : 0);
    }
}

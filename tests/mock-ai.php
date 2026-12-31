<?php
/**
 * 2.29.0 Mock AI providers for Integrations → AI (Align\Ai). Included by tests/mock-server.php with $path, $method and
 * $json in scope; answers only /ai/<provider>/... and /mock/ai*, and returns true once it has answered.
 *
 * Setting for the tests: ai_api_base = <mock>/ai (honoured only with allow_insecure_integrations). Each provider's
 * own path and answer shape:
 *  - /ai/claude/v1/messages (x-api-key, anthropic-version), /ai/openai/v1/chat/completions and
 *    /ai/grok/v1/chat/completions (Bearer), /ai/gemini/v1beta/models/<model>:generateContent (x-goog-api-key),
 *    /ai/ollama/api/chat (Bearer only when a key is saved).
 *  - The key must be "key-<provider>" (anything else: 401), and Ollama takes none or "key-ollama".
 *  - The answer is the state's "text" (default "OK"), with "input" and "output" tokens (default 12 and 3).
 *  - "fail": a status to answer with instead (404, 429, 500…), with a provider-style error message.
 *  - "queue" (2.30.0): a list of answer texts; each successful answer takes the next one, then "text" again once
 *    the queue is empty. A failed request (fail, a wrong key) leaves the queue as it was.
 *  - "truncated" (2.30.0): true makes the next successful answer say it was cut off at the token limit (each
 *    provider's own field: Claude stop_reason max_tokens, OpenAI/Grok finish_reason length, Gemini finishReason
 *    MAX_TOKENS, Ollama done_reason length), then goes back to false. A queued answer can also be
 *    {"text": "...", "truncated": true} to cut off just that one.
 *  - "delay" (2.40.2): seconds (0-10) to wait before each provider answer, for a slow AI request.
 *  - 2.59.0: a request with "stream" (or Gemini's streamGenerateContent) is answered as each provider streams; "stop": the next
 *    answer's reason to stop, in Align's words (refused, context, schema); "fails": a list of statuses, one per request, before it
 *    answers; "rejects": {part: message}, a 400 while the body has that part (effort, schema, max); "drop": true breaks the stream off
 *    half-way, once; "models": the list for the models address. A queued answer can hold {"stop": …} too.
 * Every request is recorded (provider, path, the auth header's name and value, the body). Control: POST /mock/ai
 * (merge into the state), GET /mock/ai-state, /mock/ai-reset.
 */
declare(strict_types=1);

if (!str_starts_with($path, '/ai/') && !str_starts_with($path, '/mock/ai')) {
    return false;
}
$file = sys_get_temp_dir() . '/ai-mock.json';
$fresh = ['text' => '{"word": "OK", "sum": 12}', 'input' => 12, 'output' => 3, 'fail' => 0, 'queue' => [], 'truncated' => false, 'calls' => []];
$state = json_decode((string) @file_get_contents($file), true) ?: $fresh;
$save = function () use (&$state, $file): void { // by reference: the state as changed below
    file_put_contents($file, json_encode($state), LOCK_EX);
};

if ($path === '/mock/ai-reset') {
    @unlink($file);
    $json(['ok' => true]);
    return true;
}
if ($path === '/mock/ai-state') {
    $json($state);
    return true;
}
if ($path === '/mock/ai') {
    $state = array_merge($state, json_decode((string) file_get_contents('php://input'), true) ?: []);
    $save();
    $json(['ok' => true]);
    return true;
}

if ($method === 'GET' && preg_match('#^/ai/(claude|openai|grok|gemini|ollama)/(?:v1/models|v1beta/models|api/tags)$#', $path, $m)) { // 2.59.0
    $ids = $state['models'] ?? ['mock-large', 'mock-small'];
    $json(match ($m[1]) {
        'gemini' => ['models' => array_map(fn($i) => ['name' => "models/$i", 'displayName' => strtoupper($i), 'supportedGenerationMethods' => ['generateContent']], $ids)],
        'ollama' => ['models' => array_map(fn($i) => ['name' => $i], $ids)],
        default => ['data' => array_map(fn($i) => ['id' => $i, 'display_name' => strtoupper($i), 'created' => 1], [...$ids, 'text-embedding-9'])],
    });
    return true;
}
if (!preg_match('#^/ai/(claude|openai|grok|gemini|ollama)(/.*)$#', $path, $m) || $method !== 'POST') {
    http_response_code(404);
    $json(['error' => ['message' => 'Not found']]);
    return true;
}
[, $provider, $rest] = $m;
$h = array_change_key_case(function_exists('getallheaders') ? getallheaders() : [], CASE_LOWER);
[$authName, $authValue] = match ($provider) {
    'claude' => ['x-api-key', $h['x-api-key'] ?? ''],
    'gemini' => ['x-goog-api-key', $h['x-goog-api-key'] ?? ''],
    default => ['authorization', $h['authorization'] ?? ''],
};
$key = preg_replace('/^Bearer /', '', $authValue);
$body = json_decode((string) file_get_contents('php://input'), true) ?: [];
$state['calls'][] = ['provider' => $provider, 'path' => $rest, 'auth' => $authName, 'key' => $key, 'version' => $h['anthropic-version'] ?? '', 'body' => $body];
$save();

$expected = ['claude' => '/v1/messages', 'openai' => '/v1/chat/completions', 'grok' => '/v1/chat/completions', 'ollama' => '/api/chat'][$provider] ?? null;
if (($expected !== null && $rest !== $expected) || ($provider === 'gemini' && !preg_match('#^/v1beta/models/[A-Za-z0-9._-]+:(generateContent|streamGenerateContent)$#', $rest))) {
    http_response_code(404);
    $json(['error' => ['message' => 'Unknown path ' . $rest]]);
    return true;
}
if ($provider === 'ollama' ? !in_array($key, ['', 'key-ollama'], true) : $key !== "key-$provider") {
    http_response_code(401);
    $json(['error' => ['message' => 'Invalid API key']]);
    return true;
}
if (($wait = (int) ($state['delay'] ?? 0)) > 0) { // 2.40.2 a slow answer (a failure too)
    sleep(min(10, $wait));
}
if (!empty($state['fails'])) {
    $f = (int) array_shift($state['fails']);
    $save();
    http_response_code($f);
    $json(['error' => ['message' => 'Mock failure ' . $f, 'type' => $f === 529 ? 'overloaded_error' : 'x']]);
    return true;
}
$has = ['effort' => isset($body['output_config']['effort']) || isset($body['reasoning_effort']) || isset($body['generationConfig']['thinkingConfig']),
    'schema' => isset($body['output_config']['format']) || isset($body['response_format']) || isset($body['generationConfig']['responseJsonSchema']) || isset($body['format'])];
foreach ($state['rejects'] ?? [] as $part => $why) {
    $most = $part === 'max' && preg_match('/most (\d+)/', $why, $n) ? (int) $n[1] : 0;
    if (!empty($has[$part]) || ($most && max($body['max_tokens'] ?? 0, $body['max_completion_tokens'] ?? 0, $body['generationConfig']['maxOutputTokens'] ?? 0) > $most)) {
        http_response_code(400);
        $json(['error' => ['message' => $why]]);
        return true;
    }
}
if ((int) $state['fail'] > 0) {
    http_response_code((int) $state['fail']);
    $json(['error' => ['message' => 'Mock failure ' . (int) $state['fail']]]);
    return true;
}
[$text, $in, $out] = [(string) $state['text'], (int) $state['input'], (int) $state['output']];
$cut = !empty($state['truncated']); // 2.30.0 a cut-off answer, once
$stop = (string) ($state['stop'] ?? '');
$drop = !empty($state['drop']);
if ($cut || $stop !== '' || $drop) {
    [$state['truncated'], $state['stop'], $state['drop']] = [$cut ? max(0, (is_bool($state['truncated']) ? 2 : (int) $state['truncated']) - 1) : 0, '', false]; // 2.59.0 true: Align's second try too
    $save();
}
if (!empty($state['queue']) && is_array($state['queue'])) { // 2.30.0 the next queued answer
    $next = array_shift($state['queue']);
    if (is_array($next)) {
        $cut = $cut || !empty($next['truncated']);
        $state['truncated'] = !empty($next['truncated']) ? 1 : $state['truncated'];
        $stop = (string) ($next['stop'] ?? $stop);
        $next = $next['text'] ?? '';
    }
    $text = (string) $next;
    $save();
}
if (!empty($body['stream']) || str_contains($rest, 'stream')) { // 2.59.0 as each provider streams it
    header('Content-Type: ' . ($provider === 'ollama' ? 'application/x-ndjson' : 'text/event-stream'));
    while (ob_get_level()) {
        ob_end_flush();
    }
    $out2 = function (array $j) use ($provider): void {
        echo ($provider === 'claude' ? 'event: ' . $j['type'] . "\n" : '') . ($provider === 'ollama' ? '' : 'data: ') . json_encode($j) . ($provider === 'ollama' ? "\n" : "\n\n");
        flush();
    };
    $half = (int) ceil(mb_strlen($text) / 2);
    $pieces = $stop === 'refused' ? [] : [mb_substr($text, 0, $half), mb_substr($text, $half)];
    if ($provider === 'claude') {
        $out2(['type' => 'message_start', 'message' => ['id' => 'msg_mock', 'usage' => ['input_tokens' => $in, 'output_tokens' => 1]]]);
        $out2(['type' => 'ping']);
    }
    foreach ($pieces as $i => $p) {
        if ($i === 1 && $drop) {
            return true; // broken off
        }
        $out2(match ($provider) {
            'claude' => ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => $p]],
            'openai', 'grok' => ['choices' => [['index' => 0, 'delta' => ['content' => $p], 'finish_reason' => null]]],
            'gemini' => ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => 'thinking', 'thought' => true], ['text' => $p]]]]]],
            'ollama' => ['message' => ['role' => 'assistant', 'content' => $p], 'done' => false],
        });
    }
    $why = $cut ? 'length' : ($stop !== '' ? $stop : 'done');
    if ($provider === 'claude') {
        $out2(['type' => 'message_delta', 'delta' => ['stop_reason' => ['done' => 'end_turn', 'length' => 'max_tokens', 'refused' => 'refusal', 'context' => 'model_context_window_exceeded', 'schema' => 'schema_enforcement_failed'][$why]], 'usage' => ['output_tokens' => $out]]);
        $out2(['type' => 'message_stop']);
    } elseif ($provider === 'gemini') {
        $out2(['candidates' => [['finishReason' => ['done' => 'STOP', 'length' => 'MAX_TOKENS', 'refused' => 'SAFETY'][$why] ?? 'OTHER']], 'usageMetadata' => ['promptTokenCount' => $in, 'candidatesTokenCount' => $out]]);
    } elseif ($provider === 'ollama') {
        $out2(['message' => ['role' => 'assistant', 'content' => ''], 'done' => true, 'done_reason' => $why === 'length' ? 'length' : 'stop', 'prompt_eval_count' => $in, 'eval_count' => $out]);
    } else {
        $out2(['choices' => [['index' => 0, 'delta' => [], 'finish_reason' => ['done' => 'stop', 'length' => 'length', 'refused' => 'content_filter'][$why] ?? 'x']]]);
        $out2(['choices' => [], 'usage' => ['prompt_tokens' => $in, 'completion_tokens' => $out, 'total_tokens' => $in + $out]]);
        echo "data: [DONE]\n\n";
    }
    return true;
}
$json(match ($provider) {
    'claude' => ['id' => 'msg_mock', 'type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => $cut ? 'max_tokens' : 'end_turn', 'usage' => ['input_tokens' => $in, 'output_tokens' => $out]],
    'openai', 'grok' => ['id' => 'chatcmpl-mock', 'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => $text], 'finish_reason' => $cut ? 'length' : 'stop']], 'usage' => ['prompt_tokens' => $in, 'completion_tokens' => $out, 'total_tokens' => $in + $out]],
    'gemini' => ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => $text]]], 'finishReason' => $cut ? 'MAX_TOKENS' : 'STOP']], 'usageMetadata' => ['promptTokenCount' => $in, 'candidatesTokenCount' => $out]],
    'ollama' => ['model' => $body['model'] ?? '', 'message' => ['role' => 'assistant', 'content' => $text], 'done' => true, 'done_reason' => $cut ? 'length' : 'stop', 'prompt_eval_count' => $in, 'eval_count' => $out],
});
return true;

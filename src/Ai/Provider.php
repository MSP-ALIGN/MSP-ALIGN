<?php
declare(strict_types=1);

namespace Align\Ai;

/**
 * 2.29.0 One AI service (Claude, OpenAI, Grok, Gemini or a self-hosted Ollama). Align\Ai\Ai picks the one set up
 * under Integrations → AI, checks the monthly limit, and records the tokens each request used; a provider only sends
 * the request and reads the answer. Adding a provider: a class here, its key in Providers::ALL.
 *
 * Security assumptions: the API key comes from Settings::secret and is only sent to the provider's own fixed host
 * (or, for Ollama, to the server address the admin typed, which Connector::save checked); the test override of the
 * address is honoured only with allow_insecure_integrations. The prompt holds text from Align and, in later
 * features, from uploaded files: the provider's answer is untrusted text, never code or markup, and callers treat
 * it so. Error messages name the provider and the HTTP status, never the key.
 */
interface Provider
{
    /** Short key stored in the ai_provider setting and the usage table ("claude"). */
    public function key(): string;

    /** Name for people ("Claude (Anthropic)"). */
    public function name(): string;

    /** 2.29.0 Whether PDFs can be sent as they are (the provider reads the pages itself, scans included); else Align sends their text. */
    public function readsPdf(): bool;

    /** 2.59.0 The most bytes of files the provider takes in one request (before they're encoded, which adds a third). */
    public function maxBytes(): int;

    /**
     * 2.59.0 The models this key can use, for the Load models button: [['id' => …, 'name' => …]], the provider's order. Names are
     * the provider's text: escaped where shown.
     * @throws AiException
     */
    public function models(): array;

    /**
     * Sends one request: $system (Align's own instructions) and $user (the material), with at most $maxOutput tokens
     * in the answer, thinking included. $pdfs: PDFs sent as files, each ['name' => …, 'bytes' => …], only when readsPdf(). The
     * answer is read as it's written (2.59.0), so a long one isn't cut by a time limit.
     * $opt: 'effort' (low, medium or high: how much to think), 'schema' (a JSON schema the answer must follow) and 'onText' (called with
     * the number of characters so far; returning false stops the request). A model that doesn't know effort or schema gets the
     * request without it.
     * Returns the answer's text and the tokens the provider counted (input includes cached and system tokens; output includes
     * thinking), and 'stop', why it ended: done, length (cut off at $maxOutput), refused, context (the material is too long for
     * the model), schema (it couldn't follow the schema) or other; 'max' is the room it really had. Callers use the text only when it's done.
     *
     * @return array{text:string, input:int, output:int, stop:string, max:int}
     * @throws AiException with a message an admin can act on (wrong key, unknown model, rate limit)
     */
    public function ask(string $model, string $system, string $user, int $maxOutput, array $pdfs = [], array $opt = []): array;
}

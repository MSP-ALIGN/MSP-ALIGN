<?php
declare(strict_types=1);

namespace Align\Ai;

/**
 * 2.29.0 An AI request that couldn't be made or failed: not set up, turned off, over the monthly limit, or the
 * provider refused it. The message is written for people (shown in flash messages and kept in the usage table) and
 * never contains the API key. $limit is true when the monthly limit stopped it. 2.59.0 $billed: the provider may have charged
 * for it although no usable answer came (the connection dropped, or the answer broke off), so it counts toward the limit;
 * $retry: trying the same again later can help (busy, dropped); $stopped: a person stopped it; $material: it's about what was sent
 * (declined, too large, too long, an answer that can't be used), so other documents may well work;
 * $doubt: it looks that way, but may be the model or the account, so two in a row end the work.
 */
final class AiException extends \RuntimeException
{
    public function __construct(string $message, public readonly bool $limit = false, public readonly bool $billed = false, public readonly bool $retry = false, public readonly bool $stopped = false, public readonly bool $material = false, public readonly bool $doubt = false)
    {
        parent::__construct($message);
    }
}

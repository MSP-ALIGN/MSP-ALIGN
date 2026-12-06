<?php
declare(strict_types=1);

namespace Align\Sso;

/**
 * 2.43.0 A Microsoft sign-in that was refused (Sso\SignIn::complete). The message is meant for the person signing in
 * (no tokens, keys or internal detail); $reason is a short fixed code for the audit log; $email the account Microsoft
 * named, when there was one (already validated as an email address, or '').
 */
final class SignInException extends \RuntimeException
{
    /** $message for the person; $reason a fixed code ('state', 'refused', 'signature', 'unknown', ...); $email or ''. */
    public function __construct(string $message, public readonly string $reason, public readonly string $email = '')
    {
        parent::__construct($message);
    }
}

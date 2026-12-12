<?php
declare(strict_types=1);

namespace Align\Providers\Psa;

/**
 * 2.45.0 A PSA whose API lists recurring invoices themselves (ITFlow 26.11+), so the managed-services estimate
 * (Budget\Billing) reads each one's frequency and amount instead of working them out from the invoices it made.
 * Optional, as PsaDomains; callers check `instanceof` and supports('recurring_invoices') (StagingPsa implements this
 * for every PSA it wraps, and answers the capability from the PSA inside).
 *
 * SECURITY: recurringInvoices() returns untrusted rows as neutral records: ['id', 'client_id' (exact PSA ids as text),
 * 'amount' (float, finite), 'months' (1, 3 or 12), 'frequency' ('monthly', 'quarterly' or 'yearly'), 'active' (bool),
 * 'paused_until' (Y-m-d or null), 'archived' (bool)]. It is a read only.
 */
interface PsaRecurringInvoices
{
    /** Every recurring invoice (neutral records, see above), or null when the PSA won't list them (old version, no access). */
    public function recurringInvoices(): ?array;

    /** Why the last recurringInvoices() call returned null, for the sync log ("ITFlow answered HTTP 404 to ..."), or ''. */
    public function recurringInvoicesRefusal(): string;
}

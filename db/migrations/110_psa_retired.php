<?php
declare(strict_types=1);

/**
 * 2.48.0 Retired in the PSA, still in the RMM (Sync\PsaAssetSync, Controllers\DeviceController):
 *  - devices.psa_retired_at: when the sync saw that the PSA asset linked to an RMM device was marked Retired, archived
 *    or deleted, while the device is still active in Align. NULL otherwise. Cleared when the asset is active again,
 *    when the device is retired in Align, or when someone says it's still in use.
 *  - devices.psa_retired_why: 'retired' (the asset's status says retired, or it's archived) or 'gone' (the PSA no longer
 *    returns the asset, so the link was dropped).
 * Nothing is backfilled here: the first PSA poll after the update fills these in for assets that were already marked
 * Retired or archived. Assets deleted before the update aren't: their links were already dropped, so nothing is left
 * to compare.
 * Checks first, so the migration can safely run again after an interruption; a second run changes nothing.
 */
return function (): void {
    $col = fn(string $c) => (bool) Align\DB::value('SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = \'devices\' AND column_name = ?', [$c]);
    if (!$col('psa_retired_at')) {
        Align\DB::pdo()->exec('ALTER TABLE devices ADD COLUMN psa_retired_at DATETIME NULL AFTER retired_at');
    }
    if (!$col('psa_retired_why')) {
        Align\DB::pdo()->exec('ALTER TABLE devices ADD COLUMN psa_retired_why VARCHAR(10) NULL AFTER psa_retired_at');
    }
};

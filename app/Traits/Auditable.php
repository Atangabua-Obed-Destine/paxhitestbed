<?php

namespace App\Traits;

use App\Services\Audit\Recorder;

/**
 * For models that say something of their own in the audit trail.
 *
 * Adding, changing and deleting are recorded for every model without this
 * trait (App\Providers\AuditServiceProvider); a model that has a
 * getAuditDescription() method gives those lines its own words.
 */
trait Auditable
{
    public function auditLog($event, $description = null)
    {
        app(Recorder::class)->say($event, $this, $description);
    }

    public function customAuditLog($event, $description, $oldValues = null, $newValues = null)
    {
        app(Recorder::class)->say($event, $this, $description, $oldValues, $newValues);
    }
}

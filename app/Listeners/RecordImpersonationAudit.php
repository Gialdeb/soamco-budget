<?php

namespace App\Listeners;

use App\Services\Audit\AuditLogService;
use Lab404\Impersonate\Events\LeaveImpersonation;
use Lab404\Impersonate\Events\TakeImpersonation;

class RecordImpersonationAudit
{
    public function __construct(private AuditLogService $auditLogService) {}

    public function handle(TakeImpersonation|LeaveImpersonation $event): void
    {
        $event instanceof TakeImpersonation
            ? $this->auditLogService->impersonationStarted($event->impersonator, $event->impersonated)
            : $this->auditLogService->impersonationStopped($event->impersonator, $event->impersonated);
    }
}

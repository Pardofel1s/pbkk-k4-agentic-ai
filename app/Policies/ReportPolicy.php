<?php

namespace App\Policies;

use App\Models\Report;
use App\Models\Scan;
use App\Models\User;

class ReportPolicy
{
    public function create(User $user, Scan $scan): bool
    {
        return $user->can('reports.generate') && $user->ownsTarget($scan->target_id);
    }

    public function view(User $user, Report $report): bool
    {
        return $user->can('reports.view')
            && ($user->can('targets.view-any') || $user->ownsScan($report->scan_id));
    }
}

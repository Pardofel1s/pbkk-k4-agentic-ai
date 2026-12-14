<?php

namespace App\Actions;

use App\Jobs\RunScan;
use App\Models\Scan;
use App\Models\ScanProfile;
use App\Models\Target;
use App\Models\User;
use App\Services\Scan\TargetHostCheck;
use Closure;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StartScan
{
    public function __construct(private TargetHostCheck $hostCheck)
    {
    }

    /**
     * Queue a scan of a verified target with a scan profile; RunScan runs its tools.
     * The host of the target must be active in the allowlist, otherwise the scan is refused with the reason.
     * A re-test ($retestOf) reuses the profile and test account of the scan it checks.
     *
     * $steps are an approved AI plan's steps (tool + arguments) for RunScan to run as given.
     * $then (Scan => job) builds a job that is chained after RunScan, so it only starts
     * once the scan has finished (e.g. the agent's summary of an approved plan).
     */
    public function handle(User $user, Target $target, int $profileId, ?int $accountId = null, ?Scan $retestOf = null, ?Closure $then = null, array $steps = []): Scan
    {
        Gate::forUser($user)->authorize('create', [Scan::class, $target]);

        if ($retestOf !== null && $retestOf->target_id !== $target->id) {
            throw ValidationException::withMessages(['scan' => 'Scan yang di-retest bukan milik target ini.']);
        }

        abort_unless(ScanProfile::query()->visibleTo($user)->whereKey($profileId)->exists(), 403);

        $reason = $this->hostCheck->rejectionReason($target->base_url);

        if ($reason !== null) {
            throw ValidationException::withMessages(['target' => $reason]);
        }

        validator(
            ['profile' => $profileId, 'account' => $accountId],
            [
                'account' => ['nullable', Rule::exists('target_test_accounts', 'id')->where('target_id', $target->id)],
            ],
            ['account.exists' => 'Akun uji bukan milik target ini.'],
        )->validate();

        $scan = $target->scans()->create([
            'scan_profile_id' => $profileId,
            'target_test_account_id' => $accountId,
            'retest_of_id' => $retestOf?->id,
            'status' => Scan::QUEUED,
            'progress' => 0,
        ]);

        if ($then === null) {
            RunScan::dispatch($scan->id, $user->id, $steps);
        } else {
            Bus::chain([new RunScan($scan->id, $user->id, $steps), $then($scan)])->dispatch();
        }

        return $scan;
    }
}

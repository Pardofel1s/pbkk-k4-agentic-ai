<?php

namespace App\Actions;

use App\Models\Target;
use App\Models\User;
use App\Services\Scan\TargetHostCheck;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CreateTarget
{
    public function __construct(private TargetHostCheck $hostCheck)
    {
    }

    /**
     * Register a target. There is no manual verification: the host of base_url must be
     * active in the allowlist, and the target starts verified.
     *
     * @param  array<string, mixed>  $input
     */
    public function handle(User $by, array $input): Target
    {
        Gate::forUser($by)->authorize('create', Target::class);

        $data = Validator::make($input, [
            'nama' => ['required', 'string', 'max:100'],
            'base_url' => ['required', 'url:http,https', 'max:255'],
            // Staging/UAT only: testing must never disturb production users (docs/rancangan.md).
            'lingkungan' => ['required', Rule::in(['staging', 'uat'])],
        ])->validate();

        $reason = $this->hostCheck->rejectionReason($data['base_url']);

        if ($reason !== null) {
            throw ValidationException::withMessages(['base_url' => $reason]);
        }

        $target = new Target($data);
        $target->user()->associate($by);
        $target->status_verifikasi = Target::VERIFIED;
        $target->save();

        return $target;
    }
}

<?php

namespace App\Actions;

use App\Models\Certificate;
use App\Models\Finding;
use App\Models\Scan;
use App\Models\ToolCall;
use App\Models\User;
use App\Services\Agent\ToolExecutor;
use App\Services\Scan\FindingRules;
use App\Tools\ToolRegistry;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class IssueCertificate
{
    public function __construct(private ToolRegistry $tools, private FindingRules $rules)
    {
    }

    /**
     * An admin issues the certificate by hand (unchanged: it does not look at the tool calls).
     */
    public function handle(User $admin, Scan $scan): Certificate
    {
        Gate::forUser($admin)->authorize('create', Certificate::class);

        $error = $this->refusal($scan, toolsMustHaveRun: false);

        if ($error !== null) {
            throw ValidationException::withMessages(['scan' => $error]);
        }

        return $this->create($scan);
    }

    /**
     * Called by RunScan when a re-test ends, so a client needs no admin. Null when the scan does not qualify.
     */
    public function issueWhenQualified(Scan $scan): ?Certificate
    {
        return $this->refusal($scan, toolsMustHaveRun: true) === null ? $this->create($scan) : null;
    }

    /**
     * "Sertifikat Lulus Uji Penetrasi" (docs/rancangan.md): only for a finished re-test that left
     * no open findings, and at most one per scan. The automatic path also needs every tool to have run.
     */
    private function refusal(Scan $scan, bool $toolsMustHaveRun): ?string
    {
        return match (true) {
            $scan->retest_of_id === null => 'Sertifikat hanya untuk scan re-test.',
            $scan->status !== Scan::COMPLETED => 'Scan re-test belum selesai.',
            $toolsMustHaveRun && ! $this->allToolsRan($scan) => 'Tidak semua tool berhasil dijalankan pada scan re-test.',
            $scan->findings()->whereIn('status', [Finding::OPEN, Finding::CONFIRMED])->exists() => 'Masih ada finding berstatus open atau confirmed.',
            $scan->certificate()->exists() => 'Scan ini sudah punya sertifikat.',
            default => null,
        };
    }

    /**
     * Every tool of the scan's profile has a call of the scan itself (not of a chat) that
     * ended well and really checked the target (FindingRules::checked). A profile without tools proves nothing.
     */
    private function allToolsRan(Scan $scan): bool
    {
        $names = array_intersect($scan->loadMissing('scanProfile')->scanProfile->pengaturan['tools'] ?? [], array_keys($this->tools->all()));

        if ($names === []) {
            return false;
        }

        $ran = $scan->toolCalls()
            ->whereNull('chat_message_id')
            ->where('status', ToolExecutor::SUCCESS)
            ->with('tool')
            ->get()
            ->filter(fn (ToolCall $call): bool => $this->rules->checked((string) ($call->hasil['output'] ?? '')))
            ->map(fn (ToolCall $call): string => $call->tool->nama)
            ->all();

        return array_diff($names, $ran) === [];
    }

    private function create(Scan $scan): Certificate
    {
        return $scan->certificate()->create([
            // Deterministic and unique, because scan_id is unique on certificates.
            'nomor' => sprintf('CERT-%d-%05d', now()->year, $scan->id),
            'issued_at' => now(),
            'due_date' => now()->addYear(),
        ]);
    }
}

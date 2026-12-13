<?php

namespace App\Models;

use Database\Factories\ScanProfileFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['nama', 'tipe', 'deskripsi', 'pengaturan', 'is_builtin'])]
class ScanProfile extends Model
{
    /** @use HasFactory<ScanProfileFactory> */
    use HasFactory;

    public const NOT_REUSABLE = 'Scan ini tidak bisa di-re-test atau dijalankan ulang karena profilnya dibuat sebelum profil punya pemilik. Buat pemindaian baru dengan profil bawaan atau profil Anda sendiri.';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'pengaturan' => 'array',
            'is_builtin' => 'boolean',
        ];
    }

    /** @param Builder<ScanProfile> $query */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): void
    {
        $query->where(fn (Builder $profiles) => $profiles->where('is_builtin', true)->orWhere('user_id', $user->id));
    }

    public function isVisibleTo(User $user): bool
    {
        return $this->is_builtin || $this->user_id === $user->id;
    }

    /**
     * @return HasMany<Scan, $this>
     */
    public function scans(): HasMany
    {
        return $this->hasMany(Scan::class);
    }
}

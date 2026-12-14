<div class="page-head">
    <div>
        <h1 class="page-title">Pengguna & akses</h1>
        <p class="page-description">Hak akses yang jelas untuk peran yang berbeda.</p>
    </div>
    <a class="btn-secondary" href="{{ route('profile') }}" wire:navigate>Kelola profil saya<x-jejaksa.icon name="arrow" size="16" /></a>
</div>
<section class="panel mb-6">
    <div class="panel-heading">
        <h2 class="text-sm font-semibold">Akun Anda</h2>
        <span class="badge badge-success capitalize">{{ auth()->user()->getRoleNames()->implode(', ') ?: 'tanpa role' }}</span>
    </div>
    <div class="flex flex-wrap items-center gap-4 p-6">
        <span class="avatar">{{ mb_strtoupper(mb_substr(auth()->user()->name, 0, 2)) }}</span>
        <div>
            <p class="font-semibold">{{ auth()->user()->name }}</p>
            <p class="mt-1 text-xs muted">{{ auth()->user()->email }}</p>
        </div>
    </div>
</section>
<section class="panel">
    <div class="panel-heading"><h2 class="text-sm font-semibold">Matriks hak akses</h2><span class="text-xs muted">docs/rbac.md</span></div>
    <div class="table-scroll">
        <table class="data-table">
            <thead><tr><th>Kemampuan</th><th>Admin</th><th>Client</th></tr></thead>
            <tbody>
                @foreach([
                    ['Mendaftarkan target (host harus di whitelist)', 'Ya', 'Ya'],
                    ['Menjalankan scan & agent AI', '—', 'Milik sendiri'],
                    ['Meninjau temuan, membuat laporan dan profil', '—', 'Milik sendiri'],
                    ['Melihat laporan & sertifikat', 'Ya', 'Milik sendiri'],
                    ['Berkomentar di temuan & laporan', '—', 'Milik sendiri'],
                    ['Menerbitkan sertifikat', 'Ya', '—'],
                    ['Mengelola pengguna & tool', 'Ya', '—'],
                ] as $row)
                    <tr>
                        @foreach($row as $cell)
                            <td class="{{ $loop->first ? '' : 'text-xs muted' }}">{{ $cell }}</td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</section>

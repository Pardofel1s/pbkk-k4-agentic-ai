<x-guest-layout>
    <h1 class="page-title">Masuk Admin</h1>
    <p class="muted mt-3">Kamu sedang masuk sebagai Client. Keluar dari sesi ini untuk membuka formulir login Admin.</p>

    <form method="POST" action="{{ route('admin.switch') }}" class="mt-6 space-y-4">
        @csrf
        <button type="submit" class="btn-primary">Keluar dan lanjut ke login Admin</button>
        <a href="{{ route('dashboard') }}" class="text-link block">Kembali ke workspace</a>
    </form>
</x-guest-layout>

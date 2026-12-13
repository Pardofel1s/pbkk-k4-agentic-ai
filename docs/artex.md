# Sesi AI Terpadu & Guardrail ARTEX (`/agent`)

Dokumen ini mencatat arsitektur, alur kerja sesi AI, persetujuan rencana, dan guardrail di Jejaksa (Paket 3).

Sesuai brief Paket 3, **mesin planner multi-siklus dan dual-graph ditunda dulu**. Elemen ARTEX yang dipakai langsung disatukan ke satu ruang kerja **`/agent`** (tanpa tab atau rute `/artex` terpisah): tampilan monokrom terpadu, persetujuan rencana sebelum tool jalan, daftar path terlarang (*deny-path*), dan `PromptInjectionGuard`.

## Alur Sesi AI Terpadu (`/agent`)

Satu sesi chat (`chat_sessions`) terikat ke **satu target** (`target_id`) dan dapat menampung **beberapa pemindaian** (`scans.chat_session_id`), termasuk uji ulang (*re-test*):

```mermaid
flowchart TD
    Client["Client di /agent (1 Layar)"] --> Prompt["Kirim Prompt (StartAgentTurn)"]
    Prompt --> Job["RunAgentTurn (Queue)"]
    Job --> Loop["AgentLoop (requireApproval = true)"]
    Loop -->|"Dibatalkan saat planning"| Cancel["Batalkan aman (tanpa tool/scan jalan)"]
    Loop -->|"LLM minta tool"| Plan["Simpan pending_plan (belum ada tool jalan)"]
    Plan -->|"Client pilih & setujui"| Approve["StartAgentTurn::approvePlan()"]
    Approve --> StartScan["StartScan::handle() → RunScan"]
    StartScan --> Link["Tautkan Scan ke chat_session_id"]
    Link --> Summary["AgentLoop::runApprovedPlan() + PromptInjectionGuard"]
    Summary --> Tabs["Tab Chat · Progres · Temuan · Laporan"]
```

## Ketentuan Utama

- **Satu sesi = satu target:** `chat_sessions.target_id` mengikat sesi pada target pertama yang dipilih; percobaan mengganti target pada sesi yang sama ditolak dengan pesan validasi yang jelas. Relasi disimpan pada `ChatSession` tanpa mengubah `User.php`, `Target.php`, atau `Scan.php`.
- **Persetujuan sebelum eksekusi:** saat AI mengusulkan pemanggilan tool di `/agent`, tidak ada request yang dikirim ke target sebelum Client menekan **Setujui & Jalankan**. Pemindaian yang disetujui selalu dijalankan melalui `App\Actions\StartScan`.
- **Pembatalan aman saat AI menyusun rencana:** `StartAgentTurn::cancel()` menandai pembatalan sesi secara atomik, mengosongkan `pending_plan`, dan membatalkan scan aktif; `AgentLoop` memeriksa pembatalan sebelum & tepat sesudah panggilan LLM sehingga tidak pernah menyimpan rencana atau menjalankan tool lanjutan.
- **Daftar path terlarang (*deny-path*) & Prompt-Injection Guard:** bawaan `/logout`, `/delete`, `/transfer` (dapat disesuaikan per sesi), diblokir sebelum request keluar. Output tool dari target dibungkus `App\Services\Artex\PromptInjectionGuard` sebelum dikirim kembali ke LLM.
- **Satu layar:** riwayat sesi di sidebar kiri, ruang chat + 3 preset cepat + kartu persetujuan rencana + pengaturan `Deny-path` di tengah, tab **Progres**, **Temuan**, dan **Laporan** di layar yang sama, serta tombol **Scan cepat** ke `/scans/create`.
- **Tanpa target:** `/agent` tanpa target terverifikasi menampilkan panduan jelas ke halaman Target dan error validasi (bukan error 404).
- **Streaming bersih:** `App\Services\Llm\ThinkTagFilter` menyaring blok `<think>...</think>` dan tag `</think>` nyasar secara inkremental di `LlmClient::stream()` dan `/api/chat-ai/stream`.
- **Provider LLM:** `LlmClient` memanggil Ollama lokal terlebih dahulu (`OLLAMA_ENABLED=true`) dan otomatis jatuh ke Senopati saat Ollama tidak tersedia atau mengembalikan error 5xx.

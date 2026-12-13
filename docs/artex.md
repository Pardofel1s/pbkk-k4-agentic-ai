# Sesi AI Terpadu, Slash Commands & Dual-Graph (`/agent`)

Dokumen ini mencatat arsitektur, alur kerja sesi AI, slash commands, persetujuan rencana, Dual-Graph, dan guardrail di Jejaksa (Paket 3).

Semua alur disatukan dalam **satu layar `/agent`** tanpa tab/rute `/artex` terpisah dan tanpa tabel database tambahan untuk graf:

```mermaid
flowchart TD
    Client["Client di /agent (1 Layar)"] --> Cmd["Chat biasa atau /plan · /artex · /graf · /deny · /scan"]
    Cmd -->|"Prompt biasa / /plan"| Turn["StartAgentTurn → RunAgentTurn"]
    Turn --> Loop["AgentLoop + SessionPlanner (OWASP WSTG)"]
    Loop -->|"Dibatalkan saat planning"| Cancel["Batalkan aman (tanpa tool/scan jalan)"]
    Loop -->|"Usulkan rencana"| Plan["Simpan pending_plan (belum ada tool jalan)"]
    Plan -->|"Client pilih & setujui"| Approve["StartAgentTurn::approvePlan()"]
    Approve --> StartScan["StartScan::handle() → RunScan"]
    StartScan --> Link["Tautkan Scan ke chat_session_id"]
    Link --> Summary["AgentLoop::runApprovedPlan() + PromptInjectionGuard"]
    Summary --> Views["Tab Chat · Progres · Temuan · Laporan + Drawer Dual-Graph (/graf)"]
```

## Slash Commands di `/agent`

Ketik `/` di kotak pesan (atau klik tombol `/ Perintah`) untuk membuka palet perintah:

| Perintah | Fungsi |
|---|---|
| `/plan <objektif>` | Menjalankan `App\Services\Artex\SessionPlanner` untuk menyusun rencana DAST terstruktur (pilar `Recon`/`Config`/`Runtime`, prioritas, alasan, validasi `ToolRegistry` & `deny_paths`) yang menunggu persetujuan Client sebelum tool jalan. |
| `/artex <objektif>` | Alias dari `/plan`. |
| `/graf` (atau `/graph`) | Membuka drawer **Dual-Graph** (`App\Services\Artex\SessionDualGraph`) yang membangun *Asset Graph* (target, endpoint, cookie, server) dan *Exploration Graph* (rencana, tool dijalankan, temuan CWE/OWASP, path diblokir) langsung dari data sesi tanpa tabel graf tambahan. |
| `/deny <path1, path2>` | Memperbarui daftar path terlarang (*deny-path*) pada sesi aktif secara instan. |
| `/scan` | Membuka wizard **Scan cepat** (`/scans/create`). |

## Guardrail & Ketentuan Paket 3

- **Satu sesi = satu target:** `chat_sessions.target_id` mengikat sesi pada target pertama yang dipilih; percobaan mengganti target pada sesi yang sama ditolak. Relasi disimpan pada `ChatSession` tanpa mengubah `User.php`, `Target.php`, atau `Scan.php`.
- **Persetujuan sebelum eksekusi:** tidak ada tool atau request keluar sebelum Client menekan **Setujui & Jalankan**; pemindaian selalu lewat `App\Actions\StartScan`.
- **Pembatalan aman saat AI menyusun rencana:** `StartAgentTurn::cancel()` dan pengecekan `isCancelled()` di `AgentLoop` mencegah status batal tertimpa saat LLM sedang menyusun rencana.
- **Deny-path & Prompt-Injection Guard:** bawaan `/logout`, `/delete`, `/transfer` diblokir sebelum request keluar; output tool target dibungkus `App\Services\Artex\PromptInjectionGuard`.
- **Tanpa target:** `/agent` tanpa target terverifikasi menampilkan panduan jelas ke halaman Target dan error validasi (bukan 404).
- **Streaming bersih:** `App\Services\Llm\ThinkTagFilter` menyaring `<think>...</think>` dan `</think>` di `LlmClient::stream()` dan `/api/chat-ai/stream`.
- **Provider LLM:** `LlmClient` memanggil Ollama lokal terlebih dahulu (`OLLAMA_ENABLED=true`) dan otomatis jatuh ke Senopati saat Ollama tidak tersedia atau mengembalikan error 5xx.

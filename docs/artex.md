# Sesi AI & Alur ARTEX (`/agent` & `/artex`)

Dokumen ini mencatat arsitektur, alur kerja sesi AI, persetujuan rencana, guardrail, dan komponen fitur ARTEX di Jejaksa (Paket 3).

## Alur Sesi AI Terpadu (`/agent`)

Satu sesi chat (`chat_sessions`) terikat ke **satu target** (`target_id`) dan dapat menampung **beberapa pemindaian** (`scans.chat_session_id`), termasuk uji ulang (*re-test*):

```mermaid
flowchart TD
    Client["Client di /agent (1 Layar)"] --> Prompt["Kirim Prompt (StartAgentTurn)"]
    Prompt --> Job["RunAgentTurn (Queue)"]
    Job --> Loop["AgentLoop (requireApproval = true)"]
    Loop -->|"LLM minta tool"| Plan["Simpan pending_plan (belum ada tool jalan)"]
    Plan -->|"Client pilih & setujui"| Approve["StartAgentTurn::approvePlan()"]
    Approve --> StartScan["StartScan::handle() → RunScan"]
    StartScan --> Link["Tautkan Scan ke chat_session_id"]
    Link --> Summary["AgentLoop::runApprovedPlan() → Ringkasan + Reuse ToolCall"]
    Summary --> Tabs["Tab Chat · Progres · Temuan · Laporan"]
```

- **Satu sesi = satu target:** `chat_sessions.target_id` mengikat sesi pada target pertama yang dipilih; percobaan mengganti target di sesi yang sama ditolak dengan pesan validasi yang jelas.
- **Persetujuan sebelum eksekusi:** saat AI mengusulkan pemanggilan tool di `/agent`, tidak ada request yang dikirim ke target sebelum Client menekan **Setujui & Jalankan**. Pemindaian yang disetujui selalu dijalankan melalui `App\Actions\StartScan`.
- **Daftar path terlarang (*deny-path*):** bawaan `/logout`, `/delete`, `/transfer` (dapat disesuaikan per sesi), diblokir sebelum request keluar.
- **Satu layar:** riwayat sesi di kiri, ruang chat + persetujuan rencana di tengah, tab **Progres**, **Temuan**, dan **Laporan** di layar yang sama, serta tombol **Scan cepat** ke `/scans/create`.
- **Tanpa target:** `/agent` tanpa target terverifikasi menampilkan panduan jelas ke halaman Target (bukan error 404).
- **Streaming bersih:** `App\Services\Llm\ThinkTagFilter` menyaring blok `<think>...</think>` dan tag `</think>` nyasar secara inkremental di `LlmClient::stream()` dan `/api/chat-ai/stream`.
- **Provider LLM:** `LlmClient` memanggil Ollama lokal terlebih dahulu (`OLLAMA_ENABLED=true`) dan otomatis jatuh ke Senopati saat Ollama tidak tersedia atau mengembalikan error 5xx.

## Komponen ARTEX (`/artex`)

Selain ruang sesi terpadu di `/agent`, konsol `/artex` (mesin planner–worker & dual-graph) tetap tersedia sebagai fitur terisolasi tanpa mengubah `User.php`, `Target.php`, atau `README.md`:

- **Model & skema:** `ArtexMission`, `ArtexIntent`, `ArtexGraphNode`, `ArtexGraphEdge` (`create_artex_tables`, `add_artex_guardrails_and_telemetry`).
- **RBAC & kepemilikan:** `ArtexMissionPolicy` (`chat.use` + `scans.run` + target milik sendiri yang berstatus `verified` via `ScanPolicy::create`).
- **Pembatalan aman:** transisi status di `ArtexOrchestrator`, `RunArtexMission`, dan `StartArtexMission::approve()` memakai pembaruan kondisional atomik (`where('status', '!=', CANCELLED)`) sehingga menekan **Batalkan** saat AI sedang menyusun rencana tidak pernah tertimpa dan tidak menjalankan tool apa pun.
- **Service & uji:** `app/Services/Artex/`, `app/Actions/StartArtexMission.php`, `app/Jobs/RunArtexMission.php`, `resources/views/livewire/artex/console.blade.php`, `tests/Feature/Artex/ArtexOrchestratorTest.php`.

# Orkestrasi Multi-Agent ARTEX (`/artex`)

Dokumen ini mencatat arsitektur, guardrail, dan komponen fitur **ARTEX** di Jejaksa (dipindahkan dari `README.md` agar perubahan Paket 3 tetap terisolasi).

## Ringkasan

Selain chat agent tunggal di `/agent`, Jejaksa mengadaptasi pola arsitektur **ARTEX** (Planner–Worker + Dual-Graph + Human-in-the-Loop Approval + Prompt-Injection Guard) secara native di Laravel tanpa keluar dari stack proyek maupun memasang tool ofensif pihak ketiga.

```mermaid
flowchart TD
    UI["Console Livewire (/artex)"] --> Start["StartArtexMission (RBAC + lock per target)"]
    Start --> Job["Job RunArtexMission (Queue)"]
    Job --> Orch["ArtexOrchestrator (multi-siklus + anggaran waktu)"]
    Orch --> Planner["ArtexPlanner (LlmClient → JSON intents)"]
    Planner -->|"Opsional jeda"| Approve["Persetujuan Manusia (awaiting_approval)"]
    Planner --> Worker["ArtexWorker"]
    Approve --> Worker
    Worker --> Exec["ToolExecutor + TargetScope (9 tool OWASP WSTG)"]
    Exec --> Rules["FindingRules + PromptInjectionGuard"]
    Rules --> Graph["DualGraphBuilder: Asset Graph & Exploration Graph"]
    Graph -->|"Konteks siklus berikut"| Planner
    Graph --> Summary["Ringkasan Eksekutif Markdown"]
```

## Komponen Utama

- **Model & skema:** `ArtexMission`, `ArtexIntent`, `ArtexGraphNode`, `ArtexGraphEdge` (`create_artex_tables`, `add_artex_guardrails_and_telemetry`). Relasi disimpan pada model ARTEX (`ArtexMission::user()`, `ArtexMission::target()`, `ArtexMission::scan()`) tanpa mengubah `User.php` atau `Target.php`.
- **RBAC & kepemilikan:** dilindungi `ArtexMissionPolicy` (`chat.use` + `scans.run` + target milik sendiri yang berstatus `verified` via `ScanPolicy::create`; admin hanya audit read-only lewat `chat.view-any`).
- **Sinkronisasi Scan & Findings:** saat opsi aktif, misi otomatis membuat `Scan` pendamping (`scans.status` & `scans.progress` ikut diperbarui per langkah), menautkan `tool_calls.scan_id`, dan menulis temuan `FindingRules` langsung ke tabel `findings` tanpa duplikasi agar bisa ditinjau di `/findings`, dibuatkan laporan di `/reports`, dan di-retest.
- **Guardrail ARTEX:** aturan *deny-path* per misi (bawaan `/logout`, `/delete`, `/transfer`) yang diblokir di `ArtexWorker` sebelum request keluar, **anggaran token** (`token_budget` / `tokens_used`) yang menghentikan siklus baru saat kuota tercapai, **persetujuan manusia** opsional (`awaiting_approval`), dan `PromptInjectionGuard`.
- **Service & Job:** `app/Services/Artex/` (`ArtexOrchestrator`, `ArtexPlanner`, `ArtexWorker`, `DualGraphBuilder`, `PromptInjectionGuard`), `app/Actions/StartArtexMission.php`, `app/Jobs/RunArtexMission.php`.
- **UI & uji:** `resources/views/livewire/artex/console.blade.php` (`/artex`, lengkap dengan Dual-Graph, meteran token, tautan Scan, dan Traffic & Evidence Log), `tests/Feature/Artex/ArtexOrchestratorTest.php`.

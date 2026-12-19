<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="public/brand/lacakwaskitha-lockup-horizontal-dark.svg">
    <img src="public/brand/lacakwaskitha-lockup-horizontal.svg" alt="LacakWaskitha — Agentic AI SIEM" width="420">
  </picture>
</p>

<p align="center">
  <sub>Real-time threat detection · Autonomous AI investigation · Automated mitigation</sub>
</p>

<p align="center">
  <img alt="PHP 8.5" src="https://img.shields.io/badge/PHP-8.5-777BB4?style=for-the-badge&logo=php&logoColor=white">
  <img alt="Laravel 13" src="https://img.shields.io/badge/Laravel-13-FF2D20?style=for-the-badge&logo=laravel&logoColor=white">
  <img alt="Vue.js 3" src="https://img.shields.io/badge/Vue.js-3-4FC08D?style=for-the-badge&logo=vuedotjs&logoColor=white">
  <img alt="Inertia.js 3" src="https://img.shields.io/badge/Inertia.js-3-9553E9?style=for-the-badge&logo=inertia&logoColor=white">
</p>

<p align="center">
  <img alt="TypeScript 5" src="https://img.shields.io/badge/TypeScript-5-3178C6?style=for-the-badge&logo=typescript&logoColor=white">
  <img alt="Tailwind CSS 4" src="https://img.shields.io/badge/Tailwind_CSS-4-06B6D4?style=for-the-badge&logo=tailwindcss&logoColor=white">
  <img alt="Vite 8" src="https://img.shields.io/badge/Vite-8-646CFF?style=for-the-badge&logo=vite&logoColor=white">
  <img alt="SQLite" src="https://img.shields.io/badge/SQLite-003B57?style=for-the-badge&logo=sqlite&logoColor=white">
</p>

<p align="center">
  <img alt="Laravel Reverb" src="https://img.shields.io/badge/Laravel_Reverb-FF2D20?style=for-the-badge&logo=laravel&logoColor=white">
  <img alt="Prism PHP" src="https://img.shields.io/badge/Prism_PHP-7C3AED?style=for-the-badge">
  <img alt="PHPUnit 12" src="https://img.shields.io/badge/PHPUnit-12-3776AB?style=for-the-badge&logo=phpunit&logoColor=white">
</p>

## Kelompok 2

| No  | Nama                           | NRP        | Github           | Role                                                                                                                                                   |
| --- | ------------------------------ | ---------- | ---------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------ |
| 1   | Joaquin Fairuz Nawfal Ismono   | 5025241106 | GresCIa          | SecOps ( attack simulation, scripting, firewall tools)                                                                                                 |
| 2   | Muhammad Zahran Rizki Primanda | 5025241107 | Akahazu          | AI-Engineer ( agent foundation, tool calls, agent validation ),Packaging ( windows installer, mac installer [x86, arm64] )                             |
| 3   | Hasan Abdurrahman              | 5025241114 | SandIsEverywhere | Backend ( incident manager, correlation engine, SIEM rules )                                                                                           |
| 4   | Bintang Ilham Pabeta           | 5025241152 | Ilhmpbta         | FrontEnd (websocket, ui-ux, keyboard shortcuts ), Backend ( log parser and shipper), DevOps( cloud VPS, deploy and provision, CI/CD w/ github actions) |
| 5   | Felix Aldorino                 | 5025241162 | NewGenome        | Documentation ( Laporan Akhir, README,), Testing & QA ( Testing of Features and Deployments )                                                          |

## Overview

**LacakWaskitha** adalah aplikasi **Autonomous SOC Analyst / Agentic AI SIEM** berbasis **Laravel 13**, **Vue 3 (Inertia.js)**, **Laravel Reverb**, dan **Prism PHP**. Aplikasi ini bertujuan untuk memantau keamanan infrastruktur sistem secara _real-time/live_, dengan mendeteksi serangan melalui ruleset berbasis _threshold_ dan _time-window_ untuk menentukan tingkat bahaya serangan tersebut , serta melakukan investigasi secara otomatis dan melakukan mitigasi terhadap insiden tersebut menggunakan bantuan **AI Agent**.

| #   | Fungsi Utama            | Deskripsi Singkat                                             | Lokasi                                                                                                            |
| --- | ----------------------- | ------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------- |
| 1   | Log Ingestion & Parsing | Terima log via API (`ingest`/`telemetry`) & CLI `tail:log`    | [§1](#1-log-ingestion--parser-api--cli) · [`routes/api.php`](routes/api.php)                                      |
| 2   | Correlation Engine      | Evaluasi _threshold_ rule & picu insiden otomatis             | [§2](#2-mesin-korelasi-deterministik) · [`CorrelationEngine.php`](app/Services/Correlation/CorrelationEngine.php) |
| 3   | ReAct AI Agent & Tools  | Investigasi otonom, cek firewall, & blokir IP penyerang       | [§3](#3-react-ai-agent--mitigasi-otomatis) · [`AnalyzeIncidentJob.php`](app/Jobs/AnalyzeIncidentJob.php)          |
| 4   | Real-Time SOC Dashboard | Streaming log, insiden, _thought stream_ AI, & manajemen rule | [§4](#4-dashboard-real-time--keamanan-akun) · [`routes/web.php`](routes/web.php)                                  |

---

## Setup

Panduan lengkap menjalankan aplikasi dan troubleshooting layanan ada di [`docs/how-to-run.md`](docs/how-to-run.md).

**Membutuhkan PHP 8.5**

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate:fresh --seed
php artisan serve
```

`.env` minimal:

```dotenv
APP_NAME=LogIn
APP_URL=http://localhost:8000

DB_CONNECTION=sqlite
BROADCAST_CONNECTION=reverb
QUEUE_CONNECTION=database

APP_AGENT_SECRET=ganti-dengan-token-rahasia-anda

OPENAI_API_KEY=<isi-dengan-api-key-asli>
OPENAI_URL=https://senopati.lab-alpro.com/llm-gateway/v1
OPENAI_MODEL="qwen3:14b"

REVERB_APP_ID=login-app
REVERB_APP_KEY=login-key
REVERB_APP_SECRET=login-secret
REVERB_HOST=localhost
REVERB_PORT=8080
REVERB_SCHEME=http

VITE_REVERB_APP_KEY="${REVERB_APP_KEY}"
VITE_REVERB_HOST="${REVERB_HOST}"
VITE_REVERB_PORT="${REVERB_PORT}"
VITE_REVERB_SCHEME="${REVERB_SCHEME}"
```

Jalankan seluruh layanan pada terminal terpisah:

```bash
# Web server & Vite HMR
composer dev

# Queue worker
php artisan queue:work --queue=ingestion,correlation,agents --sleep=1 --tries=3 --timeout=60

# Laravel Reverb
php artisan reverb:start
```

### 1. Log Ingestion & Parser (API & CLI)

**Rute** — [`routes/api.php`](routes/api.php):

- `POST /api/ingest/logs` — menerima payload log terstruktur (`NormalizedLogDTO`).
- `POST /api/telemetry/logs` — menerima payload log mentah (`host`, `source`, `payload`) via [`IngestLogController.php`](app/Http/Controllers/IngestLogController.php).
- Keduanya dilindungi [`EnsureIngestTokenIsValid.php`](app/Http/Middleware/EnsureIngestTokenIsValid.php) (`Authorization: Bearer` atau `X-Agent-Token`).

**Parser Bawaan** ([`LogParserManager.php`](app/Services/LogIngestion/LogParserManager.php)):

| Source Key                                  | Parser           | Event yang Dikenali                                                   |
| ------------------------------------------- | ---------------- | --------------------------------------------------------------------- |
| `auth_log`, `auth`, `auth.log`              | `AuthLogParser`  | `SSH_LOGIN_FAILED`, `SSH_LOGIN_SUCCESS`, `SUDO_COMMAND`, `AUTH_EVENT` |
| `nginx`, `nginx.access.log`, `nginx_access` | `NginxLogParser` | `HTTP_REQUEST`, `HTTP_ERROR` (access & error log)                     |
| `system_log`, `syslog`, `kern`, `kern.log`  | `SyslogParser`   | `FW_DROP`, `FW_ACCEPT`, `SERVICE_RELOAD`, `KERNEL`                    |

---

### 2. Mesin Korelasi Deterministik

Log yang masuk ke antrean `ingestion` disimpan ke tabel `logs` oleh `ProcessIngestedLogJob`, disiarkan ke channel `soc-logs`, lalu diteruskan ke antrean `correlation` (`CorrelationJob`).

[`CorrelationEngine.php`](app/Services/Correlation/CorrelationEngine.php) menjalankan pipeline:

1. `LoadRules` — memuat aturan aktif (`is_active = true`) yang cocok dengan `log_type` dan `event_type`.
2. `EvaluateThresholdPipe` — menghitung jumlah log dari `source_ip` dalam `window_seconds`. Jika `>= threshold` dan belum ada insiden aktif (`NEW`/`ANALYZING`/`MITIGATING`), korelasi terpenuhi.
3. `TriggerIncidentPipe` — membuat record `Incident`, menyiarkan `IncidentTriggered` ke channel `soc-incidents`, dan menjadwalkan `AnalyzeIncidentJob` ke antrean `agents`.

**Rule Bawaan** ([`RuleSeeder.php`](database/seeders/RuleSeeder.php)):

- `RULE-SSH-01`: _Potential SSH Brute Force Attack_ (`auth_log` / `SSH_LOGIN_FAILED`, threshold `5` dalam `60s`, severity `HIGH`)
- `RULE-SQLI-04`: _Potential SQL Injection Attempt_ (`application_log` / `SQLI_ATTEMPT`, threshold `4` dalam `60s`, severity `HIGH`)

---

### 3. ReAct AI Agent & Mitigasi Otomatis

[`AnalyzeIncidentJob.php`](app/Jobs/AnalyzeIncidentJob.php) menjalankan loop ReAct melalui **Prism PHP** (maksimal 8 langkah) menggunakan 4 _tool_:

| Tool                   | Fungsi                                                                                        |
| ---------------------- | --------------------------------------------------------------------------------------------- |
| `query_auth_logs`      | Mengecek log autentikasi (`auth_log`) untuk IP tertentu dalam rentang waktu tertentu          |
| `check_firewall_rules` | Memeriksa apakah IP sudah diblokir di tabel `banned_ips`                                      |
| `block_ip`             | Menjalankan `sudo /usr/local/bin/logIn-block-ip <ip>` & mencatat blokir ke tabel `banned_ips` |
| `notify_oncall`        | Mencatat eskalasi peringatan on-call ke log aplikasi                                          |

Setiap langkah disimpan di `agent_runs` (`execution_steps`) dan disiarkan _real-time_ ke private channel `incident.{incident_id}` (`AgentExecutionUpdated`).

---

### 4. Dashboard Real-Time & Keamanan Akun

**Halaman Web** ([`routes/web.php`](routes/web.php)):

- `/dashboard` — ringkasan metrik (_Active Incidents_, _Log Ingestion Rate_, _Protected Servers_, _AI Agent Mitigations_), grafik severity & ingestion, peta serangan, live terminal log, dan tabel insiden.
- `/logs` — _Live Log Stream_ dengan pencarian, filter `log_type`, serta _Pause/Resume Stream_.
- `/incidents` & `/incidents/{incident}` — daftar insiden serta halaman detail berisi _Incident Timeline_ dan _Agent Thought Stream_ secara _live_.
- `/rules` — daftar _Detection Rules_ dengan toggle aktif/nonaktif (`PATCH /rules/{rule}`).

**Autentikasi & Keamanan** ([`config/fortify.php`](config/fortify.php), [`routes/settings.php`](routes/settings.php)):

- Registrasi, login (rate limit 5/menit), verifikasi email, reset password, **Two-Factor Authentication (2FA)**, dan **Passkeys (WebAuthn)** di `/settings/security`.

---

## Arsitektur

### Data Flow

```
Sumber Log / API ──POST /api/telemetry/logs──▶ IngestLogController (+ EnsureIngestTokenIsValid)
   (atau CLI tail:log)                                │
                                                      ▼
                                            Queue: ingestion (ProcessIngestedLogJob)
                                               ├── Simpan ke tabel `logs`
                                               ├── Broadcast `LogIngested` (channel: soc-logs)
                                               └── Dispatch Queue: correlation (CorrelationJob)
                                                      │
                                                      ▼
                                            CorrelationEngine Pipeline
                                            (LoadRules → EvaluateThreshold → TriggerIncident)
                                               ├── Buat `Incident` (NEW)
                                               ├── Broadcast `IncidentTriggered` (soc-incidents)
                                               └── Dispatch Queue: agents (AnalyzeIncidentJob)
                                                      │
                                                      ▼
                                            ReAct AI Agent (Prism PHP + Tools)
                                               ├── query_auth_logs / check_firewall_rules
                                               ├── block_ip → tabel `banned_ips`
                                               ├── notify_oncall
                                               └── Broadcast `AgentExecutionUpdated` (incident.{id})
```

### Skema Database

| Tabel        | Fungsi                                                                                                         |
| ------------ | -------------------------------------------------------------------------------------------------------------- |
| `users`      | Akun operator SOC (Fortify, 2FA, Passkeys)                                                                     |
| `logs`       | Log ternormalisasi (`source_server`, `log_type`, `severity`, `source_ip`, `event_type`, `metadata`)            |
| `rules`      | Aturan deteksi korelasi (`rule_id`, `log_type`, `event_type`, `threshold`, `window_seconds`, `is_active`)      |
| `incidents`  | Insiden yang terpicu (`incident_id`, `status`, `severity`, `attacker_ip`, `triggered_rule_id`, `logs_summary`) |
| `agent_runs` | Riwayat eksekusi ReAct AI Agent (`incident_id`, `status`, `execution_steps`, `final_response`, `total_tokens`) |
| `banned_ips` | Daftar IP yang diblokir oleh agent (`ip_address`, `reason`, `banned_at`, `expires_at`, `incident_id`)          |

---

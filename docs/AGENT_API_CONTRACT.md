# Agent API — Kontrak Integrasi (Expressa Assist ⇄ Logbook)

Base URL: `https://assist.richz.id`
Autentikasi: `Authorization: Bearer <token>` (dibuat di **Master → API & Integrasi → API Tokens**)

Semua endpoint mengembalikan JSON. Error selalu berbentuk:

```json
{ "error": "kode_mesin", "message": "penjelasan manusia" }
```

| HTTP | Kode | Arti |
| :--- | :--- | :--- |
| 401 | `missing_token` / `invalid_token` | Token tidak ada / dicabut |
| 403 | `invalid_gate_token` | Bukan pemanggil internal gate |
| 404 | `run_not_found` / `approval_not_found` | Objek tidak ada / bukan milik token ini |
| 409 | `approval_already_decided`, `repo_dirty` | Keputusan ganda / working tree project kotor |
| 422 | `agent_start_failed` | Validasi input (project, prompt, lampiran, callback_url) |
| 429 | `rate_limited` | 20 request/menit per token |

---

## 1. `GET /api/v1/agent/health`

```json
{
  "ok": true,
  "hermes_gateway": { "running": true, "pid": 1085 },
  "default_profile": "agent-api",
  "limits": { "max_turns": 12, "run_budget_seconds": 300, "rate_limit_per_minute": 20 },
  "projects": [
    { "key": "jpp-erp", "label": "ERP JPP (Petrokimia Gresik)", "available": true }
  ]
}
```

Project yang tersedia (allowlist): `jpp-erp`, `marketing-agentic`, `expressa-assist`.

---

## 2. `POST /api/v1/agent/chat` → `202`

```json
{
  "project": "jpp-erp",
  "prompt": "Perbaiki bug dropdown departemen di halaman campaign",
  "session_id": null,
  "profile": "agent-api",
  "max_turns": 12,
  "run_budget": 300,
  "callback_url": "https://log2.richz.id/api/v1/agent/webhook",
  "metadata": { "tasklist_id": 6128, "tasklist_kode": "26-XII-1103" },
  "attachments": [
    { "name": "screenshot-bug.png", "mime_type": "image/png",
      "url": "https://log2.richz.id/api/v1/tasklist/6128/images/1" }
  ]
}
```

Respons:

```json
{
  "run_id": 13,
  "session_id": null,
  "status": "running",
  "project": "jpp-erp",
  "profile": "agent-api",
  "stream_url": "https://assist.richz.id/api/v1/agent/stream/13",
  "status_url": "https://assist.richz.id/api/v1/agent/runs/13"
}
```

Catatan `session_id`: `null` saat run baru; nilainya tersedia di event `status` pertama pada stream, atau di `GET /runs/{id}` setelah agen mulai. Kirim balik untuk melanjutkan percakapan (`--resume`).

### Attachments

| Sumber | Batas | Catatan |
| :--- | :--- | :--- |
| `url` | 10 MB, https publik | Wajib https, IP privat/reserved ditolak (anti-SSRF) |
| `base64` | 256 KB | Data URI (`data:image/png;base64,…`) juga diterima |

Maksimal 5 file per run. File disimpan per run dan **path absolutnya disuntik ke prompt** sehingga agen bisa membacanya dengan tool biasa (mis. `read_file`).

---

## 3. `GET /api/v1/agent/stream/{run_id}` — SSE

Header respons: `Content-Type: text/event-stream`.

| Event | Payload |
| :--- | :--- |
| `start` | `{"run_id":13,"project":"jpp-erp","profile":"agent-api"}` |
| `status` | `{"status":"running","session_id":"2026…","model":"deepseek-ai/…","turn":1}` |
| `tool_call` | `{"tool":"read_file","path":"/var/www/html/…","command":null}` |
| `tool_result` | `{"tool":"read_file","ok":true,"output":"…","duration_ms":324}` |
| `delta` | `{"delta":"potongan teks jawaban"}` |
| `approval_required` | `{"type":"approval_required","approval_id":6,"run_id":13,"action":"php artisan migrate","tool":"terminal","reason":"migrasi database","payload":{…}}` |
| `done` | `{"run_id":13,"session_id":"…","status":"completed","exit_code":0,"response":"…","turns_used":1,"files_changed":["…"]}` |
| `error` | `{"run_id":13,"status":"failed","error":"stream_timeout"}` |

Catatan operasional: stream memutus bila klien menutup koneksi; run tetap berjalan dan status dapat dipantau lewat `GET /runs/{id}`. Batas stream 900 detik.

---

## 4. `GET /api/v1/agent/runs/{run_id}`

```json
{
  "run_id": 14,
  "session_id": "20261211_234510_5317b9",
  "project": "expressa-assist",
  "profile": "agent-api",
  "status": "completed",
  "exit_code": 0,
  "turns_used": 1,
  "files_changed": ["resources/js/pages/Profiles.vue"],
  "diff_stat": "…\n6 files changed, 244 insertions(+), 13 deletions(-)\nM app/…",
  "branch": "ai/task-run-14",
  "attachments": [{ "name": "screenshot-bug.png", "mime_type": "image/png", "path": "…", "size": 70 }],
  "metadata": { "tasklist_id": 6128 },
  "duration_ms": 59647,
  "finished_at": "2026-12-11T16:46:02+00:00"
}
```

Status: `running`, `completed`, `failed`, `timeout`.

---

## 5. Approval (hard gate)

### 5.1 Event `approval_required` (SSE)

Dikirim begitu ada perintah berisiko yang ditahan. Perintah **belum dijalankan**.

### 5.2 `POST /api/v1/agent/runs/{run_id}/approve`

```json
{ "approval_id": 6, "decision": "approve", "reason": "sudah dicek PM" }
```

```json
{ "run_id": 13, "approval_id": 6, "status": "approved", "applied": true }
```

`decision`: `approve` | `reject`. Keputusan ganda → `409`.

Perilaku:

- `approve` → tool dijalankan, agen melanjutkan.
- `reject` → tool diblokir, agen menerima pesan penolakan dan mencari jalan lain.
- Tidak ada keputusan sampai batas waktu (`AGENT_GATE_WAIT`, default 600 detik) → `expired`, tool **tidak** dijalankan.
- API tidak terjangkau → **fail-closed** (tool tidak dijalankan).

### 5.3 `GET /api/v1/agent/runs/{run_id}/approvals`

Daftar seluruh approval untuk run tersebut beserta status dan alasan keputusan.

### 5.4 Pola yang ditahan (saat ini)

`php artisan migrate`, `artisan db:wipe|seed|reset`, `prisma migrate`, `ALTER/DROP/TRUNCATE TABLE`, `DROP DATABASE`, `UPDATE … SET`, `DELETE FROM`, `rm -rf`, `git push --force|-f`, penulisan `.env`, `chmod 777`, `psql`/`pg_dump`.

---

## 6. Webhook (callback)

`callback_url` wajib **https**. Dikirim sekali saat run selesai.

Header:

```
X-Hermes-Event: run.completed | run.failed
X-Hermes-Signature: sha256=<hex HMAC-SHA256(body, AGENT_API_WEBHOOK_SECRET)>
```

Body:

```json
{
  "event": "run.completed",
  "run_id": 13,
  "session_id": "20261211_201449_c2ca8e",
  "project": "jpp-erp",
  "status": "completed",
  "turns_used": 1,
  "response": "…",
  "files_changed": ["…"],
  "diff_stat": "…",
  "branch": "ai/task-run-13",
  "attachments": [{ "name": "…" }],
  "error": null,
  "metadata": { "tasklist_id": 6128 },
  "finished_at": "2026-12-11T13:15:34+00:00"
}
```

Verifikasi di sisi Logbook:

```php
$expected = 'sha256='.hash_hmac('sha256', $rawBody, $secret);
hash_equals($expected, $request->header('X-Hermes-Signature'));
```

---

## 7. Isolasi git per task

Mode dikonfigurasi server-side (`AGENT_GIT_ISOLATION`):

| Mode | Perilaku |
| :--- | :--- |
| `none` (default) | Agen bekerja di working directory project apa adanya |
| `branch` | Gateway membuat/menempatkan branch `ai/task-run-{id}`, menolak run bila working tree kotor (`409 repo_dirty`) |

Kebijakan yang disepakati: agen **tidak** push ke `main`/`staging`, hasil review lewat `diff_stat` + `files_changed`, PR dibuat setelah PM approve.

---

## 8. Batas operasional

| Parameter | Nilai default | Override |
| :--- | :--- | :--- |
| Rate limit | 20 req/menit per token | `AGENT_API_RATE_LIMIT` |
| `max_turns` | 12 (maks 60) | per request |
| `run_budget` | 300 s (30–3600) | per request |
| Panjang prompt | 8.000 karakter | — |
| Stream | 900 s | `AGENT_API_STREAM_MAX` |
| Approval wait | 600 s | `AGENT_GATE_WAIT` |

---

## 9. Checklist go-live Logbook

1. Buat token di **Assist → API & Integrasi → API Tokens**, simpan di server Logbook (jangan di repo).
2. Simpan `AGENT_API_WEBHOOK_SECRET` (diminta ke tim Expressa lewat kanal aman) untuk verifikasi HMAC.
3. Implementasikan handler `POST /api/v1/agent/webhook` (idempoten per `run_id`).
4. Implementasikan UI approval: tombol Approve/Reject memanggil `POST /runs/{id}/approve`.
5. Uji: (a) run sukses tanpa approval, (b) run dengan `rm -rf` → mensyaratkan approval, (c) reject → agen tidak menjalankan perintah.

---

## 10. Endpoint OpenAI-Compatible (`/v1/chat/completions`)

Dipakai **Logbook Navbar AI / RbacAiAssistantService** sebagai model `hermes-agent`.
Auth: `Authorization: Bearer <token>` (token yang sama dengan Agent API, menu **Master → API & Integrasi → API Tokens**).

```
POST https://assist.richz.id/v1/chat/completions
GET  https://assist.richz.id/v1/models
```

### Request

```json
{
  "model": "hermes-agent",
  "messages": [
    { "role": "system", "content": "…instruksi RBAC + format MCP tool…" },
    { "role": "user", "content": "Halo, tes koneksi." }
  ],
  "temperature": 0.3
}
```

Vision (paste/upload gambar di AI Drawer):

```json
{
  "messages": [{
    "role": "user",
    "content": [
      { "type": "text", "text": "Gambar ini isinya apa?" },
      { "type": "image_url", "image_url": { "url": "data:image/png;base64,…" } }
    ]
  }]
}
```

### Response

```json
{
  "id": "chatcmpl-…",
  "object": "chat.completion",
  "model": "deepseek-ai/DeepSeek-V4.1-Flash-1017",
  "choices": [{
    "index": 0,
    "message": { "role": "assistant", "content": "jawaban …" },
    "finish_reason": "stop"
  }],
  "usage": { "prompt_tokens": 20, "completion_tokens": 3, "total_tokens": 23 }
}
```

### Perilaku

- **System prompt diteruskan apa adanya** (tidak ditimpa, tidak ditambah) — instruksi RBAC & format MCP tool di sisi Logbook tetap utuh.
- Payload mengandung `image_url` → otomatis dirutekan ke **model vision** (`nvidia/NVIDIA-Nemotron-3.5-Super-VL-120B-A12B-NVFP4`), teks saja → model default (`deepseek-ai/DeepSeek-V4.1-Flash-1017`).
- `stream: true` belum didukung → balasan `400` dengan pesan jelas.
- Timeout upstream 45 detik; batas body 20 MB (PHP `post_max_size`).
- Model yang tersedia di `/v1/models`: `hermes-agent`, `hermes-agent-vision`.

### Hasil uji di server

```
teks   : 200, 1,47 s, jawaban "Dua" (model DeepSeek V4.1 Flash)
vision : 200, 3,95 s, "Latar belakang warna merah polos" (auto-route ke Nemotron VL)
body 8 MB : diterima (lokal) — batas Cloudflare untuk 8 MB+ masih perlu diuji dari sisi Logbook
tanpa token: 401 {"error":"missing_token"}
```

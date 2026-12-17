# Task: Clone Expressa Assist ke Lingkungan DEV

**Aplikasi sumber** : Expressa Assist (`https://assist.richz.id`)
**Tujuan** : Lingkungan dev terpisah 100% — kode, database, domain, konfigurasi, dan integrasi AI sama, **tetapi database & data terpisah**.

| Item | PRODUKSI (jangan diubah) | DEV (target) |
| :--- | :--- | :--- |
| Folder aplikasi | `/var/www/html/expressa_assist` | `/var/www/html/expressa_assist-dev` |
| Database | `hermes_dashboard` | `hermes_dashboard_dev` |
| Domain | `assist.richz.id` | `assist-dev.richz.id` |
| vhost Apache | `/etc/apache2/sites-available/expressa-assist.conf` | `/etc/apache2/sites-available/expressa-assist-dev.conf` |
| PHP-FPM pool | `assist.conf` → `php8.4-fpm-assist.sock` | `assist-dev.conf` → `php8.4-fpm-assist-dev.sock` |
| Log Apache | `assist-access.log` / `assist-error.log` | `assist-dev-access.log` / `assist-dev-error.log` |
| Branch git | `main` | `main` (salinan) |

**Aturan utama: seluruh pekerjaan dilakukan tanpa menyentuh folder, database, vhost, atau service produksi.** Semua langkah di bawah hanya menulis ke `-dev`.

---

## 0. Prasyarat

- Akses SSH ke server `hermes-exp` (publik `103.83.98.156:1101`, LAN `192.168.10.101`) dengan sudo.
- Akun PostgreSQL superuser: `sudo -n -u postgres psql -p 9494` (**port 9494**, bukan 5432).
- Akses Cloudflare DNS untuk zona `richz.id` (butuh role DNS Edit).
- Akses GitHub `expressa-repo/expressa_assist` (opsional; folder disalin langsung dari server).

Verifikasi cepat sebelum mulai:

```bash
sudo -n -u postgres psql -p 9494 -c "select datname from pg_database where datname like 'hermes%';"
ls /var/www/html/expressa_assist
systemctl is-active apache2 php8.4-fpm hermes-dashboard
```

---

## 1. Salin Folder Aplikasi

Salin **tanpa** `node_modules` dan `vendor` (dibangun ulang agar bersih), tetapi **sertakan** `.env` karena berisi `APP_KEY` yang dibutuhkan untuk mendekripsi konfigurasi tersimpan di database hasil salinan.

```bash
sudo rsync -a --info=progress2 \
  --exclude 'node_modules' \
  --exclude 'vendor' \
  --exclude 'storage/logs/*' \
  --exclude 'storage/framework/cache/data/*' \
  --exclude 'storage/framework/sessions/*' \
  --exclude 'storage/framework/views/*' \
  /var/www/html/expressa_assist/ /var/www/html/expressa_assist-dev/

sudo chown -R expressa:www-data /var/www/html/expressa_assist-dev
sudo chmod -R ug+rwX /var/www/html/expressa_assist-dev/storage /var/www/html/expressa_assist-dev/bootstrap/cache
```

> Jangan jalankan `git clone` untuk dev jika ingin 100% identik dengan yang berjalan di server — salinan langsung menjamin kode & konfigurasi sama persis, termasuk perubahan yang belum di-push.

---

## 2. Duplikasi Database

Ukuran saat ini ± 10 MB, proses < 10 detik.

**Opsi A (disarankan, cepat & konsisten) — CREATE DATABASE … TEMPLATE**

```bash
sudo -n -u postgres psql -p 9494 <<'SQL'
-- putuskan koneksi aktif ke database sumber
SELECT pg_terminate_backend(pid) FROM pg_stat_activity
 WHERE datname = 'hermes_dashboard' AND pid <> pg_backend_pid();
SQL

sudo -n -u postgres psql -p 9494 -c "CREATE DATABASE hermes_dashboard_dev TEMPLATE hermes_dashboard OWNER postgres;"
```

**Opsi B — dump & restore** (pakai bila ada koneksi yang tidak boleh diputus)

```bash
sudo -n -u postgres pg_dump -p 9494 -Fc hermes_dashboard -f /tmp/hermes_dashboard.dump
sudo -n -u postgres psql -p 9494 -c "CREATE DATABASE hermes_dashboard_dev OWNER postgres;"
sudo -n -u postgres pg_restore -p 9494 -d hermes_dashboard_dev --no-owner /tmp/hermes_dashboard.dump
```

Verifikasi kedua skema dan jumlah tabel sama:

```bash
for db in hermes_dashboard hermes_dashboard_dev; do
  echo "== $db =="
  sudo -n -u postgres psql -p 9494 -d "$db" -tAc \
    "select table_schema, count(*) from information_schema.tables
     where table_schema in ('global','master','public') group by 1 order by 1;"
done
```

---

## 3. Ubah `.env` di Folder DEV

Edit `/var/www/html/expressa_assist-dev/.env`. Hanya baris berikut yang berubah:

```dotenv
APP_NAME="Expressa Assist DEV"
APP_ENV=production
APP_DEBUG=false
APP_URL=https://assist-dev.richz.id

DB_DATABASE=hermes_dashboard_dev

# bedakan cookie session agar login prod & dev tidak saling menimpa di browser
SESSION_COOKIE=expressa_assist_dev_session
SESSION_DOMAIN=null

# JANGAN arahkan gate dev ke API produksi
AGENT_GATE_URL=https://assist-dev.richz.id/api/v1/agent/internal
AGENT_GATE_TOKEN=<token-baru-dev>
AGENT_API_WEBHOOK_SECRET=<secret-baru-dev>
AGENT_API_PROFILE=agent-api-dev

# jangan kirim email/notifikasi nyata dari dev
MAIL_MAILER=log
```

**Wajib dipertahankan sama:**

- `APP_KEY` — dibutuhkan untuk mendekripsi `global.integration_configs`, `global.ai_models`, dan sesi/cache terenkripsi hasil salinan.
- `DB_HOST=127.0.0.1`, `DB_PORT=9494`, `DB_USERNAME=postgres`, `DB_PASSWORD=…`
- `HERMES_BIN=/home/expressa/.local/bin/hermes`
- Seluruh kunci provider AI (`HERMES_CUSTOM_*`, dsb. di `/home/expressa/.hermes/.env`)

**Wajib dibedakan (isolasi):**

- `AGENT_GATE_TOKEN` — kalau sama dengan prod, dev bisa menyetujui/menolak approval milik produksi.
- `AGENT_API_WEBHOOK_SECRET` — HMAC harus berbeda.
- `AGENT_API_PROFILE` — profil Hermes terpisah (lihat langkah 4).
- Kredensial Telegram/WhatsApp — bila ada di `.env`, kosongkan di dev atau pakai bot uji. **Jangan sampai dev mengirim pesan ke pelanggan nyata.**

Generate nilai baru:

```bash
openssl rand -hex 32   # untuk AGENT_GATE_TOKEN
openssl rand -hex 32   # untuk AGENT_API_WEBHOOK_SECRET
```

---

## 4. Profil Hermes untuk DEV

Integrasi AI memakai Hermes CLI. Jika dev memakai `HERMES_HOME` yang sama dengan produksi, riwayat sesi, state agent, dan antrean approval akan **tercampur**.

**Disarankan: kloning home Hermes khusus dev.**

```bash
rsync -a /home/expressa/.hermes/ /home/expressa/.hermes-dev/ \
  --exclude 'sessions/*' --exclude 'logs/*' --exclude 'cache/*'
chown -R expressa:expressa /home/expressa/.hermes-dev
```

Lalu di `.env` dev:

```dotenv
HERMES_HOME=/home/expressa/.hermes-dev
```

Buat profil agent terpisah:

```bash
sudo -u expressa HERMES_HOME=/home/expressa/.hermes-dev \
  /home/expressa/.local/bin/hermes profile create agent-api-dev --clone --no-alias \
  --description "Agent API DEV (Expressa Assist dev)"
```

Hook approval juga perlu terpasang di home dev:

```bash
sudo -u expressa test -x /home/expressa/.hermes-dev/bin/hermes-approval-hook || \
  sudo -u expressa cp /home/expressa/.hermes/bin/hermes-approval-hook /home/expressa/.hermes-dev/bin/ && \
  sudo -u expressa chmod +x /home/expressa/.hermes-dev/bin/hermes-approval-hook
```

Jika tim memilih tetap berbagi `.hermes` produksi (lebih sederhana, tapi sesi agent bercampur), cukup ubah `AGENT_API_PROFILE` menjadi profil baru tanpa mengganti `HERMES_HOME` — **risikonya harus disetujui tertulis oleh Lead**.

> Endpoint `/v1/chat/completions` dan `/v1/runs` memakai LLM yang sama; keduanya tidak menulis ke database produksi karena `DB_DATABASE` sudah berbeda.

---

## 5. Build Dependensi & Aset

```bash
cd /var/www/html/expressa_assist-dev
sudo -u expressa composer install --no-dev --optimize-autoloader --no-interaction
sudo -u expressa npm ci
sudo -u expressa npm run build
```

Bila ingin identik tanpa build ulang, `public/build` hasil rsync sudah membawa aset siap pakai — build ulang tetap disarankan agar `manifest.json` konsisten.

---

## 6. Langkah Laravel

```bash
cd /var/www/html/expressa_assist-dev
sudo -u expressa php artisan config:clear
sudo -u expressa php artisan migrate --force        # database hasil salinan → seharusnya "Nothing to migrate"
sudo -u expressa php artisan storage:link
sudo -u expressa php artisan optimize
sudo -u expressa php artisan about | head -20      # pastikan DB = hermes_dashboard_dev
```

Cek cepat database yang benar-benar dipakai:

```bash
sudo -u expressa php artisan tinker --execute="echo DB::connection()->getDatabaseName().PHP_EOL;"
# harus mencetak: hermes_dashboard_dev
```

---

## 7. PHP-FPM Pool Terpisah

```bash
sudo cp /etc/php/8.4/fpm/pool.d/assist.conf /etc/php/8.4/fpm/pool.d/assist-dev.conf
sudo sed -i 's/\[assist\]/[assist-dev]/;
             s#php8.4-fpm-assist.sock#php8.4-fpm-assist-dev.sock#;
             s#/var/www/html/expressa_assist/#/var/www/html/expressa_assist-dev/#g' \
  /etc/php/8.4/fpm/pool.d/assist-dev.conf
sudo php-fpm8.4 -t && sudo systemctl reload php8.4-fpm
ls -l /run/php/php8.4-fpm-assist-dev.sock    # harus muncul, owner www-data
```

Bila pool `assist-dev.conf` memuat baris `php_admin_value[error_log]`, pastikan path-nya juga diarahkan ke file `-dev`.

---

## 8. Virtual Host Apache

Buat `/etc/apache2/sites-available/expressa-assist-dev.conf`:

```apache
<VirtualHost *:80>
    ServerName assist-dev.richz.id
    DocumentRoot /var/www/html/expressa_assist-dev/public
    SetEnvIf X-Forwarded-Proto https HTTPS=on

    <Directory /var/www/html/expressa_assist-dev/public>
        Options -Indexes +FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>

    <FilesMatch \.php$>
        SetHandler "proxy:unix:/run/php/php8.4-fpm-assist-dev.sock|fcgi://localhost"
    </FilesMatch>

    # batas body untuk upload lampiran AI (20 MB)
    LimitRequestBody 20971520

    Header always set X-Content-Type-Options "nosniff"
    Header always set X-Frame-Options "SAMEORIGIN"
    Header always set Referrer-Policy "strict-origin-when-cross-origin"

    ErrorLog ${APACHE_LOG_DIR}/assist-dev-error.log
    CustomLog ${APACHE_LOG_DIR}/assist-dev-access.log combined
</VirtualHost>
```

Aktifkan dan uji:

```bash
sudo a2ensite expressa-assist-dev
sudo apache2ctl configtest
sudo systemctl reload apache2
curl -s -o /dev/null -w "%{http_code}\n" -H "Host: assist-dev.richz.id" http://127.0.0.1/
```

---

## 9. DNS Cloudflare

1. Buka **Cloudflare → zona `richz.id` → DNS**.
2. Tambah record:
   - Type `A`, Name `assist-dev`, Content = **IP origin yang sama dengan `assist.richz.id`** (lihat record `assist` yang ada, jangan menebak), Proxy **Proxied (oranye)**.
3. Tunggu propagasi, uji:

```bash
dig +short assist-dev.richz.id
curl -sI https://assist-dev.richz.id/login | head -3
```

4. **Karena dev memuat salinan data produksi**, wajib dibatasi akses:
   - Cloudflare Access (policy email domain `@expressa.id`), **atau**
   - `Require ip` untuk IP kantor/VPN pada vhost dev.

Tanpa salah satu pembatas di atas, data pelanggan produksi terbuka lewat domain dev.

---

## 10. Worker Queue (bila dipakai)

`QUEUE_CONNECTION=database` — antrean ikut tersalin di database dev, jadi tidak akan tercampur. Bila dev perlu memproses job:

`/etc/systemd/system/assist-dev-worker.service`

```ini
[Unit]
Description=Laravel queue worker — Expressa Assist DEV
After=network.target

[Service]
User=expressa
Group=www-data
Restart=always
RestartSec=5
WorkingDirectory=/var/www/html/expressa_assist-dev
ExecStart=/usr/bin/php /var/www/html/expressa_assist-dev/artisan queue:work database --queue=default --sleep=3 --tries=3 --timeout=900

[Install]
WantedBy=multi-user.target
```

```bash
sudo systemctl daemon-reload && sudo systemctl enable --now assist-dev-worker
```

> Jangan menyalakan worker dev jika antrean salinan masih memuat job produksi yang belum selesai — kosongkan dulu:
> `sudo -u expressa php artisan queue:clear database --force` (job lama hilang permanen; pastikan disetujui).

---

## 11. Checklist Verifikasi

| No | Uji | Perintah / cara | Ekspektasi |
| :- | :--- | :--- | :--- |
| 1 | DB dev terpisah | `php artisan tinker --execute="echo DB::connection()->getDatabaseName();"` | `hermes_dashboard_dev` |
| 2 | Data tersalin | Bandingkan `select count(*) from global.global_user;` prod vs dev | jumlah sama |
| 3 | Kode sama | `diff -rq` (kecuali `.env`, `storage`, `vendor`, `node_modules`) | tidak ada beda |
| 4 | Halaman login | `curl -sI https://assist-dev.richz.id/login` | `200` |
| 5 | Login berfungsi | login pakai akun prod (`jesa@expressa.id`) | masuk dashboard |
| 6 | Agent API | `curl -H "Authorization: Bearer <token>" .../api/v1/agent/health` | `200` |
| 7 | OpenAI-compat | `POST /v1/chat/completions` model `hermes-agent` | `200` + `choices[].message.content` |
| 8 | Run AI-QC | `POST /v1/runs` lalu buka SSE | `202` → `done` |
| 9 | Gate dev tidak menembak prod | set `AGENT_GATE_URL` prod sementara mati | tidak ada approval masuk di produksi |
| 10 | Produksi tidak berubah | `git -C /var/www/html/expressa_assist status -sb` | commit & file sama seperti sebelumnya |
| 11 | Session terpisah | login di prod lalu buka dev di browser sama | tidak saling logout |
| 12 | Log dev terpisah | `ls /var/log/apache2/assist-dev-*` | file terbentuk, prod tidak bertambah |

---

## 12. Rollback / Pembongkaran

```bash
sudo a2dissite expressa-assist-dev && sudo systemctl reload apache2
sudo rm /etc/apache2/sites-available/expressa-assist-dev.conf
sudo rm /etc/php/8.4/fpm/pool.d/assist-dev.conf && sudo systemctl reload php8.4-fpm
sudo systemctl disable --now assist-dev-worker 2>/dev/null
sudo rm -rf /var/www/html/expressa_assist-dev
sudo -n -u postgres psql -p 9494 -c "DROP DATABASE IF EXISTS hermes_dashboard_dev;"
```

Hapus juga record DNS `assist-dev` di Cloudflare.

---

## 13. Larangan (Non-Negotiable)

1. **Jangan** mengubah file/database/vhost produksi saat mengerjakan tugas ini.
2. **Jangan** menjalankan `migrate:fresh`, `db:wipe`, atau `db:seed` di dev tanpa persetujuan — database dev adalah salinan data nyata.
3. **Jangan** menyalin `AGENT_GATE_TOKEN` produksi ke dev (dev akan bisa meng-approve aksi berisiko di produksi).
4. **Jangan** membuka `assist-dev.richz.id` ke publik tanpa Cloudflare Access / IP allowlist.
5. **Jangan** memakai kredensial Telegram/WhatsApp/email produksi di dev.
6. **Jangan** menjalankan worker dev sebelum antrean salinan dibersihkan.

---

## 14. Estimasi & PIC

| Langkah | Estimasi | PIC |
| :--- | :--- | :--- |
| 1–2 Salin folder + database | 10 menit | Ops |
| 3–6 `.env`, profil Hermes, build | 20 menit | Ops/Backend |
| 7–9 FPM, vhost, DNS | 15 menit | Ops |
| 10 Worker (opsional) | 5 menit | Ops |
| 11 Verifikasi | 20 menit | QA |

Total ± 45–60 menit, tanpa downtime produksi.

---

## 15. Serah Terima

Setelah selesai, laporkan:

```
URL dev        : https://assist-dev.richz.id
Folder         : /var/www/html/expressa_assist-dev
Database       : hermes_dashboard_dev (port 9494)
Commit         : <git rev-parse --short HEAD>
Hermes home    : /home/expressa/.hermes-dev   (atau: berbagi, disetujui oleh …)
Profil agent   : agent-api-dev
Pembatas akses : Cloudflare Access / IP allowlist
Hasil uji      : 12/12 checklist lulus
```

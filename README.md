# Formasi CASN — Viewer & Importer

Aplikasi sederhana untuk menampilkan data **formasi CASN/CPNS** yang diambil dari API
SSCASN/BKN ke MySQL, lalu disajikan sebagai halaman web yang bisa difilter, dicari, dan
dibagikan sebagai gambar.

Aplikasi ini sengaja dibuat tanpa framework dan tanpa package manager PHP:

- **`index.php`** — seluruh aplikasi web (HTML, CSS, JavaScript, dan endpoint JSON).
- **`getFormasi.py`** — pengunduh data + importer MySQL (sekaligus membuat database/tabel).
- **`data_formasi.json`** — contoh payload (~54 MB, ±21 ribu formasi) yang bisa dipakai
  untuk import offline.

Repo: <https://github.com/v3nd3tt4/apiformasicpns2026>

---

## Daftar Isi

1. [Fitur](#fitur)
2. [Struktur Proyek](#struktur-proyek)
3. [Kebutuhan Sistem](#kebutuhan-sistem)
4. [Instalasi](#instalasi)
5. [Menjalankan Web Server](#menjalankan-web-server)
6. [Konfigurasi `.env`](#konfigurasi-env)
7. [Pemakaian](#pemakaian)
8. [Alur Data & Skema Database](#alur-data--skema-database)
9. [Endpoint JSON](#endpoint-json)
10. [Memperbarui Data](#memperbarui-data)
11. [Keamanan untuk Produksi](#keamanan-untuk-produksi)
12. [Troubleshooting](#troubleshooting)
13. [Verifikasi Setelah Instalasi](#verifikasi-setelah-instalasi)
14. [Catatan Pengembangan](#catatan-pengembangan)

---

## Fitur

- Daftar formasi dengan filter **instansi, jabatan, daerah, jenjang/jurusan pendidikan,
  jenis pengadaan/formasi**, pencarian teks, dan pagination.
- Baris ringkasan total formasi dan total kebutuhan.
- Popup **Detail** berisi informasi lengkap formasi + daftar persyaratan.
- Tombol **Bagikan/Unduh gambar** per baris tabel dan di dalam popup detail.
  Gambar dibuat di browser dengan Canvas API, berisi watermark `cpns2026.pilopa.my.id`,
  keterangan informasi resmi SSCASN, **seluruh persyaratan tanpa dipotong**, dan ajakan
  self-host ke repo GitHub di bagian bawah gambar.
- Tampilan responsif: di layar kecil tabel berubah menjadi kartu bertumpuk
  (tanpa scroll horizontal).
- Importer bersifat **upsert** — aman dijalankan berulang untuk memperbarui data.

---

## Struktur Proyek

```
apiformasicpns2026/
├── index.php            # Aplikasi web + endpoint JSON (satu file)
├── getFormasi.py        # Downloader + importer MySQL
├── data_formasi.json    # Payload contoh untuk import offline
├── .env                 # Kredensial DB (tidak di-commit)
├── .htaccess            # Blokir akses web ke .env (Apache)
├── .gitignore
├── AGENTS.md            # Catatan teknis untuk kontributor/agent
└── README.md
```

---

## Kebutuhan Sistem

| Komponen | Versi / Catatan |
|---|---|
| PHP | **8.0+** (diuji di 8.2). Wajib ekstensi `pdo_mysql`, `mbstring`, `json`. |
| MySQL | **5.7+** atau **MariaDB 10.4+**, engine InnoDB, charset `utf8mb4`. |
| Python | **3.8+** (diuji di 3.10). |
| Paket Python | `requests` dan salah satu driver MySQL: `mysql-connector-python` **atau** `pymysql`. |
| Web server | Apache (Laragon/XAMPP) atau Nginx + PHP-FPM. |
| Disk | ±54 MB untuk JSON + ukuran database. |
| Browser | Browser modern. Fitur share gambar butuh Canvas; Web Share API butuh HTTPS/localhost. |

Aplikasi **tidak** membutuhkan Composer, Node.js, atau build step.

---

## Instalasi

### 1. Ambil kode

```bash
git clone https://github.com/v3nd3tt4/apiformasicpns2026.git
cd apiformasicpns2026
```

Jika tidak memakai Git, cukup salin seluruh folder ke mesin tujuan.

### 2. Buat file `.env`

Buat file bernama `.env` di root proyek (sebelah `index.php`):

```ini
DB_HOST=127.0.0.1
DB_PORT=3306
DB_USER=root
DB_PASSWORD=
DB_NAME=db_formasicpns
```

Catatan:

- `.env` **tidak ikut ter-commit** (sudah ada di `.gitignore`).
- Password kosong valid: tulis `DB_PASSWORD=` (tanpa spasi setelah `=`).
- File ini dibaca oleh **kedua** program dengan parser kecil bawaan, bukan `phpdotenv`
  atau `python-dotenv`.

### 3. Install dependensi Python

```bash
python -m pip install --upgrade pip
python -m pip install requests mysql-connector-python
```

Alternatif driver:

```bash
python -m pip install pymysql
```

Script akan memakai `mysql-connector-python` jika tersedia, lalu jatuh ke `pymysql`.

### 4. Siapkan database

Cara termudah: gunakan user MySQL yang boleh membuat database (misalnya `root` pada
instalasi lokal). Importer akan otomatis menjalankan
`CREATE DATABASE IF NOT EXISTS db_formasicpns` beserta pembuatan tabelnya.

Jika memakai user terbatas, buat database dan beri hak akses lebih dulu:

```sql
CREATE DATABASE IF NOT EXISTS db_formasicpns
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE USER 'formasi'@'localhost' IDENTIFIED BY 'ganti-password-kuat';
GRANT ALL PRIVILEGES ON db_formasicpns.* TO 'formasi'@'localhost';
FLUSH PRIVILEGES;
```

> `CREATE DATABASE IF NOT EXISTS` tetap memerlukan hak `CREATE`. Bila user DB tidak
> punya hak tersebut, buat database secara manual menggunakan admin, lalu jalankan
> importer. Jika importer masih ditolak di tahap pembuatan database, gunakan user
> dengan hak `CREATE` (mis. `root`) khusus untuk proses import.

### 5. Import data

**Opsi A — unduh data terbaru dari BKN lalu import:**

```bash
python getFormasi.py
```

**Opsi B — import dari file JSON yang sudah ada (offline):**

```bash
python getFormasi.py --skip-download --file data_formasi.json
```

**Opsi C — hanya unduh, tanpa import:**

```bash
python getFormasi.py --skip-import
```

Opsi lain:

```bash
python getFormasi.py --url "<url-api>"      # ganti endpoint sumber
python getFormasi.py --batch-size 200       # perkecil batch jika koneksi/timeout
```

Yang dilakukan importer:

1. Mengunduh JSON (kecuali `--skip-download`).
2. Membuat database `db_formasicpns` bila belum ada.
3. Membuat tabel `formasi`, `persyaratan`, `formasi_persyaratan`, `formasi_sync`.
4. Menambahkan kolom `daerah` + index bila database lama belum memilikinya (migrasi ringan).
5. Melakukan **upsert** data (tidak menghapus baris lain yang sudah ada).
6. Menyimpan metadata sinkronisasi ke `formasi_sync` (id = 1).

Contoh output akhir:

```
Selesai.
  - Formasi diproses          : 21429
  - Total kebutuhan (jumlah)  : ...
  - Persyaratan unik diproses : ...
  - Relasi formasi-persyaratan: ...
  - Metadata sync             : tersimpan (formasi_sync)
```

> Endpoint API BKN bisa berubah sewaktu-waktu. Jika unduhan gagal, gunakan
> `--skip-download --file data_formasi.json`, atau berikan `--url` baru.

### 6. Jalankan web server

Lihat bagian berikut.

---

## Menjalankan Web Server

### Laragon / XAMPP (Windows)

1. Letakkan folder proyek di dalam document root, misalnya
   `C:\laragon\www\apiformasicpns2026`.
2. Start **Apache**.
3. Buka `http://localhost/apiformasicpns2026/`.

Apache perlu `AllowOverride All` agar `.htaccess` (pemblokiran `.env`) berlaku.

### Apache Virtual Host (Linux/Windows)

Contoh:

```apache
<VirtualHost *:80>
    ServerName formasi.example.com
    DocumentRoot /var/www/apiformasicpns2026

    <Directory /var/www/apiformasicpns2026>
        AllowOverride All
        Require all granted
    </Directory>

    ErrorLog  ${APACHE_LOG_DIR}/formasi-error.log
    CustomLog ${APACHE_LOG_DIR}/formasi-access.log combined
</VirtualHost>
```

### Nginx + PHP-FPM

Nginx **tidak membaca `.htaccess`**, jadi aturan blokir harus ditulis di konfigurasi
server:

```nginx
server {
    listen 80;
    server_name formasi.example.com;
    root /var/www/apiformasicpns2026;
    index index.php;

    # Jangan sajikan file sensitif (dotfile, JSON mentah, script importer)
    location ~ /\.(?!well-known) { deny all; }
    location ~* /(data_formasi\.json|getFormasi\.py|AGENTS\.md|README\.md)$ {
        deny all;
    }

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/php8.2-fpm.sock;
    }
}
```

### Server bawaan PHP (hanya untuk development lokal)

```bash
php -S 127.0.0.1:8000
```

**Peringatan:** server bawaan PHP tidak menjalankan `.htaccess`, sehingga `.env`,
`data_formasi.json`, dan `getFormasi.py` dapat diakses lewat HTTP. Gunakan hanya di
mesin lokal. Untuk tetap aman, arahkan ke router kecil berikut:

```php
<?php
// router.php — jalankan: php -S 127.0.0.1:8000 router.php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (preg_match('#/(\.|data_formasi\.json|getFormasi\.py|AGENTS\.md|README\.md)#', $path)) {
    http_response_code(404);
    return true;
}
return false;
```

---

## Konfigurasi `.env`

| Variabel | Default | Keterangan |
|---|---|---|
| `DB_HOST` | `127.0.0.1` | Host MySQL. |
| `DB_PORT` | `3306` | Port MySQL. |
| `DB_USER` | `root` | User MySQL. |
| `DB_PASSWORD` | kosong | Password MySQL; boleh kosong. |
| `DB_NAME` | `db_formasicpns` | Nama database. |

Default di atas berlaku untuk **kedua** program (PHP dan Python). Meski begitu,
selalu tulis nilainya secara eksplisit di `.env` agar tidak bergantung pada default.

Catatan penting:

- **Variabel environment asli menang** atas isi `.env`. Ini memudahkan override di
  Docker/systemd tanpa mengubah file.
- **Nilai kosong diabaikan** oleh parser `.env` (mis. `DB_HOST=`), sehingga default
  bawaan yang berlaku. Untuk password kosong, tetap tulis `DB_PASSWORD=`.
- PHP **dan Python sama-sama punya default**, tetapi default PHP dibaca saat request
  sehingga perubahan environment asli perlu restart Apache/PHP-FPM.
- Format yang didukung: `KEY=VALUE`, komentar `#`, awalan `export `, dan nilai yang
  dibungkus tanda kutip tunggal/ganda.
- Perubahan `.env` langsung dipakai pada request/eksekusi berikutnya. Pada
  Apache/Windows, variabel environment asli yang diubah setelah Apache start perlu
  restart Apache.

---

## Pemakaian

1. Buka halaman utama.
2. Pilih filter, lalu klik **Terapkan Filter**. Beberapa filter (pendidikan, daerah,
   jabatan) memakai Select2 dengan pencarian AJAX — ketik kata kunci lalu pilih dari
   daftar.
3. Klik **Detail** pada baris untuk melihat informasi lengkap + persyaratan.
4. Klik **Bagikan** pada baris (atau **Bagikan Gambar** di popup) untuk membuat gambar
   formasi:
   - Di HTTPS/localhost: muncul share sheet perangkat (WhatsApp, dll).
   - Di HTTP biasa: gambar otomatis diunduh; di popup juga muncul pratinjau yang bisa
     ditekan lama untuk disimpan/dibagikan.
   - Tombol **Unduh** di popup selalu menyimpan PNG.
   - Isi gambar: data formasi, seluruh persyaratan (tidak dipotong), catatan informasi
     resmi SSCASN, dan footer "Ingin self-host? Fork repo di GitHub" beserta URL repo.
5. Jumlah baris per halaman dibatasi ke `10`, `20`, `50`, atau `100`.

Nama file gambar: `formasi-<nama-jabatan>-cpns2026.pilopa.my.id.png`.

---

## Alur Data & Skema Database

```
API BKN / data_formasi.json
          │
          ▼
   getFormasi.py  ── upsert ──►  MySQL (db_formasicpns)
          │                         ├── formasi
          │                         ├── persyaratan
          │                         ├── formasi_persyaratan
          │                         └── formasi_sync
          ▼
      index.php  ◄── SELECT ───────┘
```

| Tabel | Isi |
|---|---|
| `formasi` | Satu baris per formasi. Kolom penting: `id` (UUID), `instansi`, `nama_jabatan`, `group_pendidikan`, `nama_pendidikan`, `lokasi_formasi`, `daerah`, `jumlah`, `usia_min/max`, `penghasilan_min/max`, `is_butuh_str`, `jobdesc`, timestamp. |
| `persyaratan` | Master persyaratan unik (`id`, `nama`, `mandatory`, dll). |
| `formasi_persyaratan` | Relasi many-to-many formasi ↔ persyaratan (foreign key, cascade). |
| `formasi_sync` | Satu baris (`id = 1`) berisi `sumber_file`, `jumlah_formasi`, `total_kebutuhan`, `terakhir_diperbarui`. |

Detail penting:

- `daerah` **diturunkan** dari `lokasi_formasi` saat import. Logika yang sama
  diduplikasi di `index.php` (PHP) dan `getFormasi.py` (Python). Jika salah satu diubah,
  ubah keduanya agar hasil filter dan data tersimpan tetap konsisten.
- Jika kolom `daerah` belum ada, `index.php` mendeteksinya dan memakai fallback yang
  **jauh lebih lambat** (memproses semua baris di memori). Jalankan ulang importer
  setelah upgrade agar kolom tersebut ada.
- Upsert tidak menghapus formasi lama yang tidak ada di payload baru. Jika ingin
  benar-benar bersih, kosongkan tabel terlebih dahulu (lihat bagian *Memperbarui Data*).
- Relasi `formasi_persyaratan` juga hanya ditambahkan (`INSERT IGNORE`), tidak dihapus.
  Jika daftar persyaratan sebuah formasi berubah di sumber, relasi lama tetap tersimpan
  sampai dilakukan reset total.

---

## Endpoint JSON

Kedua endpoint berada di `index.php` dan mengembalikan `application/json`.

### 1. Opsi filter (Select2)

```
GET index.php?action=options&field=pendidikan|daerah|jabatan&q=<kata-kunci>&page=1
```

Contoh respons:

```json
{
  "results": [
    { "id": "Jawa Barat", "text": "Jawa Barat" }
  ],
  "pagination": { "more": false }
}
```

### 2. Detail formasi

```
GET index.php?action=detail&id=<uuid-formasi>
```

Contoh respons:

```json
{
  "data": {
    "id": "...",
    "instansi": "...",
    "nama_jabatan": "...",
    "daerah": "...",
    "jumlah": 3
  },
  "persyaratan": [
    { "nama": "Ijazah S1 ..." }
  ]
}
```

Catatan:

- Endpoint detail **tidak memakai autentikasi**; siapa pun yang mengetahui UUID dapat
  membaca detail formasi. Ini disengaja karena datanya publik.
- Jika tabel `persyaratan` tidak ada, endpoint tetap mengembalikan `persyaratan: []`.

---

## Memperbarui Data

Jalankan importer secara berkala. Data bersifat upsert, jadi aman diulang. Baris yang
sudah tidak ada di payload sumber tidak otomatis dihapus; gunakan reset total di bawah
bila ingin data benar-benar bersih.

### Linux (cron)

```cron
# Setiap hari pukul 06:00
0 6 * * * cd /var/www/apiformasicpns2026 && /usr/bin/python3 getFormasi.py >> /var/log/formasi.log 2>&1
```

### Windows (Task Scheduler)

Buat task harian dengan aksi:

```
Program : C:\laragon\bin\python\python-3.10\python.exe
Argument: getFormasi.py
Start in: C:\laragon\www\apiformasicpns2026
```

### Jika ingin reset total

```sql
SET FOREIGN_KEY_CHECKS = 0;
TRUNCATE TABLE formasi_persyaratan;
TRUNCATE TABLE persyaratan;
TRUNCATE TABLE formasi;
TRUNCATE TABLE formasi_sync;
SET FOREIGN_KEY_CHECKS = 1;
```

Lalu jalankan importer kembali.

---

## Keamanan untuk Produksi

1. **Jangan biarkan `.env` dapat diakses lewat web.**
   - Apache: `.htaccess` sudah menolaknya (`Require all denied`), tetapi butuh
     `AllowOverride All`.
   - Nginx: tambahkan aturan `location ~ /\. { deny all; }`.
2. **Blokir file yang tidak perlu disajikan**: `data_formasi.json` (54 MB),
   `getFormasi.py`, `AGENTS.md`, dan `README.md`. Lebih baik lagi, simpan file-file
   tersebut di luar document root.
3. **Gunakan user database terbatas.**
   - Untuk web: cukup `SELECT` pada tabel `formasi`, `persyaratan`,
     `formasi_persyaratan`, dan `formasi_sync`.
   - Untuk importer: butuh `CREATE`, `ALTER`, `INSERT`, `UPDATE`, `DELETE`,
     `REFERENCES` pada database terkait.
4. **Aktifkan HTTPS.** Web Share API (share sheet) hanya aktif di HTTPS atau
   `localhost`. Tanpa HTTPS, pengguna tetap bisa mengunduh/menyimpan gambar.
5. **Backup database** secara rutin:

   ```bash
   mysqldump -u root -p --single-transaction db_formasicpns > backup-formasi.sql
   ```

6. Aplikasi ini **bukan** situs resmi BKN. Sertakan tautan ke
   `https://sscasn.bkn.go.id/daftar-formasi/` seperti yang sudah ada di UI dan gambar.

---

## Troubleshooting

### Halaman menampilkan "Gagal memuat data"

- Pastikan MySQL berjalan dan `.env` benar.
- Jika `.env` tidak ada, kedua program memakai default (`127.0.0.1:3306`, user `root`,
  password kosong, DB `db_formasicpns`). Pastikan default itu cocok dengan MySQL Anda.
- Uji koneksi:

  ```bash
  python -c "import getFormasi; c=getFormasi.get_connection(); cur=c.cursor(); cur.execute('select 1'); print(cur.fetchone()); c.close()"
  ```

### `.env` tidak terbaca

- Pastikan file berada di root proyek, sejajar dengan `index.php`.
- Hindari spasi di awal/akhir nilai; parser akan men-trim-nya (password dengan spasi
  di awal/akhir tidak didukung).
- Nilai kosong diabaikan; isi variabel yang wajib.
- Di Docker/systemd, variabel environment asli akan menimpa `.env`.

### Filter daerah terasa sangat lambat

Kolom `formasi.daerah` belum ada, sehingga `index.php` memakai fallback in-memory.
Jalankan importer terbaru untuk menambahkan kolom dan mengisi nilainya:

```bash
python getFormasi.py --skip-download --file data_formasi.json
```

### Import gagal: "Packet too large" / koneksi putus

Perkecil batch dan/atau naikkan `max_allowed_packet` MySQL:

```bash
python getFormasi.py --skip-download --file data_formasi.json --batch-size 100
```

```sql
SET GLOBAL max_allowed_packet = 67108864; -- 64 MB
```

### Import terasa lama / timeout

Importer berjalan di CLI sehingga tidak terkena `max_execution_time` PHP. Jika dijalankan
lewat panel atau wrapper, jalankan langsung dari terminal. Gunakan `--skip-download`
untuk menghindari unduhan ulang saat mengulang import.

### Tombol share tidak membuka menu share

Web Share API memerlukan HTTPS atau `localhost`, dan dukungan browser. Di HTTP biasa
aplikasi otomatis mengunduh PNG dan menampilkan pratinjau di popup. Buka lewat HTTPS
untuk pengalaman terbaik.

### Halaman blank / error 500

- Cek versi PHP: minimal 8.0 (`php -v`).
- Pastikan ekstensi `pdo_mysql` dan `mbstring` aktif (`php -m`).
- Cek log Apache/PHP-FPM.
- Jalankan `php -l index.php`.

### Filter Select2 tidak muncul

jQuery dan Select2 dimuat dari CDN. Jika server tanpa akses internet, unduh kedua
library tersebut dan ubah tag `<script>`/`<link>` di `index.php` agar memakai file lokal.

### Karakter aneh / emoji rusak

Pastikan database, tabel, koneksi, dan halaman memakai `utf8mb4`. Skema bawaan sudah
menggunakan `utf8mb4_unicode_ci`.

---

## Verifikasi Setelah Instalasi

```bash
php -l index.php
python -m py_compile getFormasi.py

# Cek koneksi DB (sekaligus menguji parser .env)
python -c "import getFormasi; c=getFormasi.get_connection(); cur=c.cursor(); cur.execute('select 1'); print(cur.fetchone()); c.close()"
```

Cek endpoint (ganti `localhost` dan path sesuai instalasi):

```bash
curl -s "http://localhost/apiformasicpns2026/index.php?action=options&field=daerah&q=jawa&page=1"
curl -s "http://localhost/apiformasicpns2026/index.php?action=detail&id=<uuid-dari-halaman>"
```

Ambil salah satu `data-id` dari tombol Detail di halaman untuk mengisi `<uuid>`.
Keduanya harus mengembalikan JSON (`results` / `data`).

Untuk perubahan UI, cek juga viewport sempit (≤800px): tabel harus berubah menjadi
kartu tanpa scroll horizontal.

---

## Catatan Pengembangan

- Tidak ada test suite. Lakukan smoke test manual seperti di atas.
- Semua output data pengguna harus melewati `h()`; nilai `LIKE` melalui
  `like_escape()`; query memakai PDO prepared statement.
- Endpoint `action=options` dan `action=detail` harus `exit` sebelum HTML dikirim.
- `per_page` dibatasi ke `10, 20, 50, 100`.
- Teks antarmuka dan komentar menggunakan bahasa Indonesia.
- Detail arsitektur dan jebakan teknis lain ada di [`AGENTS.md`](AGENTS.md).

---

## Kredit & Sumber Data

- Data formasi: **SSCASN / BKN** — <https://sscasn.bkn.go.id/daftar-formasi/>
- Aplikasi ini tidak berafiliasi dengan BKN. Selalu verifikasi informasi resmi di
  situs SSCASN.

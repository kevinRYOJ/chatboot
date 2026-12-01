# 🏆 All-in-One Sport Chatbot (PHP & Google Gemini API)

> Aplikasi Chatbot Olahraga cerdas berbasis AI untuk panduan **Workout**, **Nutrisi Atlet**, dan **Informasi Dunia Olahraga**.  
> Didukung oleh **Google Gemini API** dengan sistem **fallback model otomatis** — jika kuota satu model habis, chatbot langsung berpindah ke model cadangan tanpa error.  
> Dilengkapi sistem **RAG (Retrieval-Augmented Generation)** berbasis PDF, **Login & Registrasi**, serta **penyimpanan riwayat chat** menggunakan **MySQL**.

---

## ✨ Fitur Utama

- 🔐 **Sistem Autentikasi** — Register & Login dengan password ter-enkripsi (bcrypt). Setiap user punya riwayat chat masing-masing.
- 💪 **Mode Workout & Latihan** — Rekomendasi program latihan, kalistenik, gym, dan koreksi form gerakan *(Persona: Personal Trainer NASM-CPT)*.
- 🥗 **Mode Nutrisi & Diet** — Kalkulasi BMR & TDEE, meal plan lokal, dan strategi nutrisi atlet *(Persona: Ahli Gizi CSSD)*.
- 🏅 **Mode Info Olahraga** — Analisis taktik, aturan resmi, sejarah kejuaraan *(Persona: Komentator & Analis Olahraga)*.
- 🚫 **Pembatasan Topik** — Chatbot menolak pertanyaan di luar konteks olahraga/nutrisi secara otomatis.
- 📚 **RAG (Retrieval-Augmented Generation)** — Upload dokumen PDF referensi (misal: modul fitness, panduan nutrisi, buku aturan olahraga). Chatbot mengekstrak teks, men-generate embedding via Gemini, dan secara otomatis mencari konteks paling relevan untuk menjawab dengan akurat disertai sitasi sumber dokumen!
- 📋 **Riwayat Chat Persisten** — Semua percakapan tersimpan di database dan bisa dibuka kembali kapan saja.
- 📊 **Pelacak Token Real-time** — Setiap balasan AI menampilkan jumlah Token Input & Output (berguna untuk eksperimen).
- 🔄 **Fallback Model Otomatis** — Jika model Gemini utama kehabisan kuota, sistem otomatis pindah ke model cadangan.
- 💬 **Antarmuka Modern & Responsif** — Dark mode, AJAX (tanpa refresh), mendukung HP maupun laptop.

---

## 🏗️ Arsitektur Aplikasi

```
Browser (User)
    │
    ├──[GET]──► login.php                ← Halaman Register / Login
    │               │
    │           api/auth.php             ← Proses autentikasi (register/login/logout)
    │               │
    │           MySQL: users             ← Simpan data akun (username, email, bcrypt hash)
    │
    └──[GET]──► index.php                ← Halaman utama chat (redirect ke login jika belum login)
                    │
                    ├── assets/css/style.css   ← Tampilan dark mode & modal RAG
                    ├── assets/css/auth.css    ← Tampilan login & history panel
                    └── assets/js/app.js       ← Logika frontend (AJAX, RAG drag-drop, sitasi, history)
                                │
        ┌───────────────────────┼──────────────────────────────┐
        │                       │                              │
  [POST] api/chat.php    [GET/POST/DELETE]             [POST] api/rag_upload.php
  Chat + RAG Retrieval   api/sessions.php              & api/rag_documents.php
        │                Kelola sesi chat              Upload, list & hapus PDF
        │                       │                              │
        ├── config/prompts.php  MySQL: chat_sessions           ├── config/rag.php
        │   (Prompt per mode)   MySQL: chat_messages           │   (Parse, Chunk, Embed)
        │                                                      │
        ├── config/rag.php                                     ├── config/extract_pdf.py
        │   (Embed query &                                     │   (Ekstraksi teks PDF)
        │    Cosine Similarity)                                │
        │                                                      ▼
        ▼                                              Gemini Embedding API
  Google Gemini API                                    (gemini-embedding-001)
  (generateContent + fallback)                                 │
        │                                                      ▼
        ▼                                              MySQL: rag_documents
  Simpan balasan AI                                    MySQL: rag_chunks
  ke chat_messages (+ return sitasi rag.sources)
```

### Alur Lengkap per Request Chat

```
User ketik pesan
      │
      ▼
app.js  ──[POST JSON]──►  api/chat.php
                                │
                          Cek session PHP
                          (sudah login?)
                                │
                    ┌───────────┴──────────────┐
                   Belum                      Sudah
                    │                          │
              Tolak (401)            Ambil/Buat session_id
                                     di tabel chat_sessions
                                               │
                                    Simpan pesan user
                                    ke chat_messages
                                               │
                                    [RAG Retrieval - config/rag.php]
                                    1. Embed pesan user (getEmbedding)
                                    2. Ambil chunk mode aktif & status='ready'
                                    3. Hitung Cosine Similarity di PHP
                                    4. Filter score ≥ 0.55 & ambil Top-4
                                    5. Sisipkan ke system prompt (jika ada)
                                               │
                                    Kirim ke Gemini API
                                    (coba model 1 → 2 → 3 → dst)
                                               │
                                    Simpan balasan AI
                                    ke chat_messages
                                               │
                              ◄──[JSON response + rag.sources]──
                                               │
                              app.js render pesan & kotak sitasi RAG
                              + refresh sidebar history
```

---

## 🧠 Arsitektur & Tipe RAG (Retrieval-Augmented Generation)

Sistem ini mengimplementasikan **RAG berbasis PDF** untuk memastikan jawaban AI merujuk pada dokumen terverifikasi per mode (`workout`, `nutrisi`, `info`) lengkap dengan sitasi file dan skor relevansinya.

### Klasifikasi Tipe RAG
Secara arsitektur, RAG pada proyek ini termasuk kategori **Naive RAG (*Single-Stage Dense Retrieval*)** dengan **Light Guardrails (*Enhanced Naive RAG*)**:
- **Alasan masuk *Naive RAG*:** Menggunakan pipeline linear klasik (*Index → Retrieve → Generate*), pencarian vektor tunggal (*dense-only cosine similarity* tanpa *BM25/keyword hybrid search*), belum memakai *query rewriting/HyDE* maupun *cross-encoder reranking*, serta menghitung kemiripan secara *in-memory brute-force* di PHP atas vektor JSON dari MySQL (tanpa Vector Database eksternal).
- **Guardrails yang sudah diterapkan:**
  - *Boundary-aware chunking* (memotong di batas paragraf/kalimat terdekat) dengan *overlap*.
  - *Metadata filtering* per `mode` (`workout`, `nutrisi`, `info`) dan `status = 'ready'`.
  - *Similarity threshold* (`0.55`) agar konteks tidak relevan tidak masuk ke prompt.
  - *Graceful fallback* (chat tetap berjalan normal meski belum ada dokumen/RAG gagal) + *Source Attribution* di UI.

### Pipeline RAG dalam 2 Tahap

1. **Tahap Ingestion / Indexing (`api/rag_upload.php`):**
   - **Validasi:** Cek MIME `application/pdf` dan ukuran maksimal **10 MB**, lalu simpan fisik ke `uploads/rag/` dengan status `'processing'`.
   - **Ekstraksi PDF (`parsePdf`):** Memanggil skrip Python `config/extract_pdf.py` secara berurutan (`pypdfium2` → `pdfplumber` → `pypdf` → `pdfminer`) dengan fallback dekompresi stream `zlib` PHP.
   - **Chunking (`chunkText`):** Memecah teks menjadi potongan **1.000 karakter** dengan **overlap 150 karakter**, mengutamakan batas paragraf/kalimat, maksimal **150 chunk** per PDF.
   - **Batch Embedding (`getEmbeddings`):** Mengirim batch **50 chunk/request** ke `gemini-embedding-001:batchEmbedContents` (fallback ke `getEmbedding` satuan), lalu menyimpannya secara transaksional ke tabel `rag_chunks` dan mengubah status dokumen menjadi `'ready'`.

2. **Tahap Retrieval & Generation (`api/chat.php`):**
   - **Query Embedding:** Pertanyaan user diubah ke vektor menggunakan `getEmbedding()`.
   - **Retrieval (`retrieveChunks`):** Mengambil chunk dari MySQL sesuai `mode` aktif, menghitung `cosineSimilarity()` di PHP, menyaring skor **≥ 0.55**, dan mengambil **Top-4** chunk terbaik.
   - **Context Augmentation (`buildRagContext`):** Menyisipkan isi chunk, nama file, dan persentase skor ke akhir `system_instruction` (`config/prompts.php`).
   - **Generation & Sitasi:** Mengirim prompt + maks **10 riwayat chat terakhir** ke Gemini API (`generateContent`) dan mengembalikan metadata `rag.sources` untuk ditampilkan sebagai kotak sitasi di antarmuka chat.

> 📄 Dokumentasi arsitektur & perbandingan tipe RAG selengkapnya (termasuk diagram Mermaid dan outline presentasi) tersedia di [`docs/RAG_ARCHITECTURE.md`](docs/RAG_ARCHITECTURE.md).

---

## 📁 Struktur Folder Proyek

```text
chatboot/
├── index.php                 # Halaman utama chat (dengan guard login)
├── login.php                 # Halaman Register & Login
├── .env                      # Konfigurasi rahasia (API Key + DB) — JANGAN di-commit!
├── .env.example              # Template konfigurasi — aman untuk GitHub
├── .gitignore                # Mencegah .env bocor ke Git
├── README.md                 # Dokumentasi ini
│
├── api/
│   ├── auth.php              # Endpoint: register, login, logout, cek sesi
│   ├── chat.php              # Endpoint: kirim pesan ke Gemini + simpan ke DB + RAG retrieval
│   ├── rag_upload.php        # Endpoint: upload & proses embedding PDF untuk RAG
│   ├── rag_documents.php     # Endpoint: list & hapus dokumen PDF RAG
│   └── sessions.php          # Endpoint: list sesi, buka sesi lama, hapus sesi
│
├── config/
│   ├── config.php            # Loader .env & konfigurasi umum aplikasi
│   ├── database.php          # Koneksi PDO ke MySQL
│   ├── extract_pdf.py        # Helper Python ekstraksi PDF (pypdfium2/pdfplumber/pypdf/pdfminer)
│   ├── prompts.php           # System Prompt per mode + aturan pembatasan topik
│   └── rag.php               # Helper fungsi inti RAG: parse PDF, chunking, embedding, cosine similarity
│
├── assets/
│   ├── css/
│   │   ├── style.css         # Desain dark mode modern, responsif & styling modal RAG
│   │   └── auth.css          # Styling halaman login & history panel sidebar
│   └── js/
│       └── app.js            # Logika frontend: AJAX, RAG modal, drag-drop PDF, markdown, sitasi sumber
│
├── database/
│   ├── schema.sql            # Skema MySQL (users, sessions, messages, rag_documents, rag_chunks)
│   └── migrate.php           # Skrip CLI migrasi database otomatis
│
├── docs/
│   ├── GITHUB_ISSUES.md      # Daftar task milestone proyek
│   └── RAG_ARCHITECTURE.md   # Dokumentasi teknis arsitektur, tipe & pipeline RAG
│
├── uploads/
│   └── rag/                  # Penyimpanan fisik file PDF yang di-upload untuk RAG
│
└── experiments/              # Dokumentasi eksperimen prompt engineering
    ├── TEMPLATE_EKSPERIMEN.md
    └── hasil/
        ├── analisis-final.md
        ├── workout-prompt-test.md
        ├── nutrisi-prompt-test.md
        └── info-prompt-test.md
```

---

## 🗄️ Struktur Database

Terdiri dari **5 tabel** di database `sportchatbot` (3 tabel inti chat + 2 tabel RAG):

```sql
users                          chat_sessions                chat_messages
─────────────────────          ─────────────────────────    ──────────────────────────
id           (PK)              id            (PK)           id                (PK)
username     UNIQUE            user_id  ──►  users.id       session_id  ──►  sessions.id
email        UNIQUE            mode          workout/       role              user/assistant
password_hash  bcrypt                        nutrisi/info   content           TEXT
created_at                     title         auto-generate  model_used        nama model Gemini
last_login                     created_at                   prompt_tokens
                               updated_at                   completion_tokens
                                                            total_tokens
                                                            created_at

rag_documents                  rag_chunks
─────────────────────          ──────────────────────────
id           (PK)              id           (PK)
user_id  ──► users.id          document_id ──► rag_documents.id (CASCADE)
mode         workout/          mode         workout/nutrisi/info
             nutrisi/info      chunk_index  urutan chunk
filename     nama PDF asli     content      MEDIUMTEXT (teks chunk)
file_path    path di server    embedding    MEDIUMTEXT (JSON array float)
total_chunks jumlah chunk      created_at
status       processing/
             ready/error
created_at
```

---

## 🚀 Panduan Menjalankan Aplikasi (Dari Nol)

### Langkah 1 — Prasyarat

Pastikan sudah terinstall:
- **PHP 8.0+** dengan ekstensi `curl` dan `pdo_mysql` aktif
- **MySQL / MariaDB** (via XAMPP atau Laragon)
- **Web server** Apache (via XAMPP / Laragon) atau PHP built-in server
- **Python 3** *(opsional, direkomendasikan untuk fitur RAG PDF)* dengan salah satu library PDF (`pypdfium2`, `pdfplumber`, `pypdf`, atau `pdfminer.six`); jika tidak tersedia, aplikasi tetap memiliki *fallback* parser PHP bawaan.

Cek versi PHP:
```bash
php -v
```

> **Rekomendasi:** Gunakan **[Laragon](https://laragon.org/)** (Windows) — sudah include Apache, MySQL, dan phpMyAdmin sekaligus.

---

### Langkah 2 — Clone / Download Project

**Cara A — Clone via Git:**
```bash
git clone https://github.com/kevinRYOJ/chatboot.git
cd chatboot
```

**Cara B — Download ZIP:**
1. Buka [github.com/kevinRYOJ/chatboot](https://github.com/kevinRYOJ/chatboot)
2. Klik tombol **Code → Download ZIP**
3. Ekstrak ke dalam folder web server:
   - XAMPP → `C:\xampp\htdocs\chatboot\`
   - Laragon → `C:\laragon\www\chatboot\`

---

### Langkah 3 — Setup Database MySQL

1. Pastikan **MySQL** sudah berjalan (Start All di XAMPP/Laragon)
2. Buka **phpMyAdmin** di browser:
   ```
   http://localhost/phpmyadmin
   ```
3. Klik tab **SQL** di bagian atas
4. **Copy-paste** seluruh isi file `database/schema.sql` ke dalam kotak SQL
5. Klik tombol **Go**

> ✅ Database `sportchatbot` beserta kelima tabelnya akan otomatis terbuat — tidak perlu buat database manual terlebih dahulu karena script sudah include `CREATE DATABASE IF NOT EXISTS`.

---

### Langkah 4 — Dapatkan API Key Google Gemini (Gratis)

1. Buka 👉 [aistudio.google.com/app/apikey](https://aistudio.google.com/app/apikey)
2. Login dengan akun Google
3. Klik **Create API Key**
4. Salin API Key (diawali `AIza...`)

---

### Langkah 5 — Konfigurasi File `.env`

Duplikat file `.env.example` menjadi `.env`:
```bash
# Windows CMD
copy .env.example .env

# Windows PowerShell
Copy-Item .env.example .env

# Mac / Linux
cp .env.example .env
```

Buka `.env` dan isi nilainya:
```ini
# API Key Gemini (WAJIB)
GEMINI_API_KEY=AIzaSy_paste_api_key_kamu_di_sini

# Konfigurasi Database MySQL (WAJIB)
DB_HOST=127.0.0.1
DB_PORT=3306
DB_NAME=sportchatbot
DB_USER=root
DB_PASS=             ← kosongkan jika XAMPP/Laragon default (tanpa password)

# Urutan model Gemini — opsional, bisa dikustomisasi
GEMINI_MODELS=gemini-2.0-flash, gemini-1.5-flash, gemini-1.5-flash-8b, gemini-1.5-pro
```

> ⚠️ **Jangan upload file `.env` ke GitHub!** File ini sudah masuk `.gitignore`.

---

### Langkah 6 — Jalankan Aplikasi

**Jika pakai XAMPP / Laragon (Apache):**
```
http://localhost/chatboot
```

**Jika pakai PHP Built-in Server:**
```bash
php -S localhost:8000
```
Lalu buka: `http://localhost:8000`

Kamu akan langsung diarahkan ke halaman **Login**. Daftar akun baru, lalu mulai chat! 🎉

---

## 🔄 Sistem Fallback Model Otomatis

Jika model utama kehabisan kuota atau error, sistem otomatis mencoba model berikutnya:

```
gemini-2.0-flash → gemini-1.5-flash → gemini-1.5-flash-8b → gemini-1.5-pro
```

Urutan ini bisa dikustomisasi lewat `.env`:
```ini
GEMINI_MODELS=gemini-2.0-flash, gemini-1.5-flash, gemini-1.5-flash-8b, gemini-1.5-pro
```

---

## ❓ Troubleshooting

| Masalah | Solusi |
|---|---|
| Redirect ke login terus | Pastikan session PHP aktif & database sudah di-import |
| `Koneksi database gagal` | Cek MySQL sudah berjalan & isi `DB_PASS` di `.env` sudah benar |
| `GEMINI_API_KEY belum dikonfigurasi` | Pastikan file `.env` sudah dibuat dan API Key sudah diisi |
| Chatbot tidak merespons | Cek API Key masih valid di [aistudio.google.com](https://aistudio.google.com) |
| Kuota habis | Sistem otomatis pindah ke model cadangan. Jika semua habis, tunggu reset kuota harian |
| `curl extension not found` | Aktifkan di `php.ini`: hapus tanda `;` pada baris `extension=curl` |
| `pdo_mysql extension not found` | Aktifkan di `php.ini`: hapus tanda `;` pada baris `extension=pdo_mysql` |
| Halaman tidak bisa dibuka (built-in server) | Pastikan perintah `php -S localhost:8000` masih berjalan di terminal |

---

## 👥 Tim Pengembang

| Nama | Akun GitHub | Peran Utama |
|---|---|---|
| **Kevin** | [@kevinRYOJ](https://github.com/kevinRYOJ) | Project Lead, Backend API & Database |
| **Fernanda** | [@fernanda-hensem](https://github.com/fernanda-hensem) | Frontend Developer & UI Styling |
| **Rico** | [@ricozack97](https://github.com/ricozack97) | Prompt Engineer & Quality Assurance |

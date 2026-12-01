# Dokumentasi Arsitektur & Klasifikasi RAG — All-in-One Sport Chatbot

Dokumen ini merangkum arsitektur teknis **Retrieval-Augmented Generation (RAG)** yang diimplementasikan pada proyek **All-in-One Sport Chatbot**, lengkap dengan klasifikasi tipe RAG, alur data (*pipeline*), skema database, parameter teknis, evaluasi perbandingan, serta outline siap pakai untuk di-generate menjadi slide presentasi oleh AI.

---

## 1. Ringkasan Eksekutif & Klasifikasi Tipe RAG

- **Nama Sistem:** All-in-One Sport Chatbot (Domain: Workout, Nutrisi Olahraga, Info Olahraga)
- **Tipe RAG:** **Naive RAG (*Single-Stage Dense Retrieval*)** dengan **Light Guardrails (*Enhanced Naive RAG*)**
- **Status terhadap kategori lain:** **Belum** masuk kategori *Advanced RAG penuh*, *Modular RAG*, maupun *Enterprise Hybrid RAG*.

### Mengapa Termasuk *Naive RAG*?
1. **Pipeline Linear Klasik:** Mengikuti alur satu arah yang statis (*Extract → Chunk → Embed → Cosine Top-K → Append to Prompt → Generate*).
2. **Single-Stage Dense Retrieval:** Pencarian relevansi hanya mengandalkan *dense vector embedding* (`cosineSimilarity`) tanpa kombinasi pencarian kata kunci (*sparse/BM25/keyword search*).
3. **Tanpa Pre-Retrieval & Post-Retrieval Optimization:** Belum menerapkan *Query Rewriting / Expansion / HyDE* sebelum pencarian, dan belum menggunakan *Cross-Encoder Reranker* atau *Contextual Compression* setelah retrieval.
4. **In-Memory Brute-Force Search:** Vektor embedding disimpan sebagai teks JSON (`MEDIUMTEXT`) di MySQL dan dihitung kemiripannya satu per satu di memori PHP (bukan menggunakan Vector Database khusus seperti `pgvector`, `Qdrant`, atau `Milvus`).

### Peningkatan (*Guardrails*) yang Sudah Diterapkan
Meskipun secara inti adalah *Naive RAG*, implementasinya sudah memiliki penyempurnaan praktis di atas Naive RAG paling dasar:
- **Boundary-Aware Chunking + Overlap:** Pemotongan teks mencari batas paragraf/kalimat terdekat (`\n\n`, `. `, `.\n`) dengan *overlap* 150 karakter agar konteks tidak terpotong di tengah kalimat.
- **Metadata Filtering per Mode:** Pencarian chunk dibatasi hanya pada dokumen dengan `mode` aktif (`workout`, `nutrisi`, atau `info`) dan `status = 'ready'`.
- **Similarity Thresholding (`0.55`):** Chunk dengan skor kemiripan di bawah 55% dibuang agar konteks yang tidak relevan tidak mencemari prompt.
- **Graceful Fallback:** Jika tidak ada dokumen relevan atau API embedding gagal, chatbot tetap menjawab normal menggunakan pengetahuan dasar model LLM.
- **Source Attribution (Sitasi):** UI menampilkan nama file sumber, persentase skor relevansi tertinggi, dan jumlah bagian (*chunk*) yang digunakan.

---

## 2. Masalah yang Diselesaikan

- **Masalah:** LLM umum hanya mengandalkan memori parametrik bawaan sehingga rawan kurang spesifik atau tidak mengacu pada buku/panduan pelatihan tertentu.
- **Solusi RAG:** User dapat mengunggah dokumen PDF referensi (modul latihan, panduan gizi, peraturan resmi cabang olahraga). Sistem mengubah PDF menjadi basis pengetahuan terindeks sehingga chatbot menjawab pertanyaan dengan memprioritaskan fakta dari dokumen terverifikasi disertai sitasi sumber.

---

## 3. Tech Stack & Pemetaan File Implementasi

| Lapisan | Teknologi | File Terkait | Peran Utama |
| :--- | :--- | :--- | :--- |
| **Frontend UI** | HTML, CSS, Vanilla JS (AJAX) | `assets/js/app.js` | Modal RAG, upload PDF *drag-and-drop*, daftar dokumen per mode, kotak sitasi sumber (`rag-citation-box`). |
| **Backend API** | PHP Native (PDO, cURL) | `api/rag_upload.php` | Validasi upload PDF, orkestrasi *parse → chunk → embed → save* ke DB. |
| | | `api/rag_documents.php` | Endpoint `GET` (daftar dokumen milik user) & `DELETE` (hapus file fisik + cascade DB). |
| | | `api/chat.php` | Orkestrasi chat: embed query, retrieval Top-K, augmentasi prompt, panggilan Gemini API + fallback model. |
| **Core RAG Helper** | PHP Native | `config/rag.php` | Fungsi inti: `parsePdf()`, `chunkText()`, `getEmbedding()`, `getEmbeddings()`, `cosineSimilarity()`, `retrieveChunks()`, `buildRagContext()`. |
| **PDF Extractor** | Python 3 | `config/extract_pdf.py` | Ekstraksi teks PDF 4-lapis (`pypdfium2` → `pdfplumber` → `pypdf` → `pdfminer`) dengan output UTF-8. |
| **Prompt & Config** | PHP Native | `config/prompts.php`, `config/config.php` | System prompt per mode (`workout`, `nutrisi`, `info`) + pembatasan topik, loader `.env`, daftar fallback model. |
| **Database** | MySQL / MariaDB | `database/schema.sql` | Penyimpanan metadata dokumen (`rag_documents`) dan chunk + vektor JSON (`rag_chunks`). |

---

## 4. Diagram Arsitektur & Alur Data

### A. Tahap 1 — Ingestion / Indexing Pipeline (`api/rag_upload.php`)

```mermaid
flowchart LR
    A[User Upload PDF\nDrag & Drop / File Picker] --> B[Validasi PHP\nMIME application/pdf\nMax 10 MB]
    B --> C[Simpan ke uploads/rag/\nInsert rag_documents\nstatus = 'processing']
    C --> D[parsePdf\nPython 4-lapis -> Fallback PHP zlib]
    D --> E[chunkText\n1000 char, overlap 150\nBoundary-aware, Max 150 chunk]
    E --> F[getEmbeddings\ngemini-embedding-001\nbatchEmbedContents / 50 chunk]
    F --> G[Transaksi MySQL\nInsert rag_chunks\nUpdate status = 'ready']
```

### B. Tahap 2 — Retrieval & Generation Pipeline (`api/chat.php`)

```mermaid
flowchart LR
    A[Pertanyaan User] --> B[getEmbedding\nQuery -> Vektor]
    B --> C[retrieveChunks\nQuery MySQL filter mode & status='ready']
    C --> D[cosineSimilarity di PHP\nFilter score >= 0.55\nSort DESC & Ambil Top-4]
    D -->|Ada chunk relevan| E[buildRagContext\nSisipkan ke system_instruction]
    D -->|Kosong / Error| F[Graceful Fallback\nPakai system_instruction asli]
    E --> G[callGeminiApi\n+ Max 10 chat history\n+ Auto-Fallback Model]
    F --> G
    G --> H[Response JSON + Sitasi\nrag.used, rag.count, rag.sources]
```

---

## 5. Rincian Teknis Komponen & Parameter

### A. Ekstraksi Teks PDF (`parsePdf()` & `config/extract_pdf.py`)
1. **Prioritas Utama (Python Helper):** Mencoba mengeksekusi `config/extract_pdf.py` melalui beberapa kandidat binary Python (`pypdfium2` → `pdfplumber` → `pypdf` → `pdfminer`), menerima hasil jika panjang teks `> 30` karakter.
2. **Fallback Native PHP:** Jika Python tidak tersedia atau menghasilkan `< 50` karakter, sistem mengekstrak stream terkompresi dari biner PDF menggunakan `gzuncompress()` / `gzinflate()` dan regex string `(...)`.
3. **Normalisasi:** Membersihkan karakter non-printable dan merapikan spasi/baris baru ganda.
4. **Batasan:** PDF berbasis gambar/*scan* yang menghasilkan teks `< 50` karakter akan ditolak dengan HTTP `422` dan status dokumen ditandai `'error'`.

### B. Strategi Chunking (`chunkText()`)
- **Ukuran Chunk (`$chunkSize`):** `1000` karakter.
- **Overlap (`$overlap`):** `150` karakter antar chunk agar konteks tidak terputus.
- **Boundary-Aware Splitting:** Mencari pemisah terdekat (`\n\n`, `. `, atau `.\n`) di dalam jendela chunk; jika posisinya berada di atas `40%` dari `$chunkSize`, pemotongan dilakukan di batas tersebut.
- **Filter & Batas:** Chunk kosong atau berdurasi `<= 30` karakter dilewati; di `api/rag_upload.php` jumlah chunk dibatasi maksimal **150 chunk per dokumen** demi efisiensi penyimpanan dan latensi query.

### C. Embedding Model (`getEmbeddings()` & `getEmbedding()`)
- **Batch Indexing (`getEmbeddings`):** Menggunakan model `gemini-embedding-001` via endpoint `:batchEmbedContents` dengan ukuran batch **50 chunk per request** (maks `2000` karakter per teks, jeda `100 ms` antar batch). Jika batch gagal, otomatis fallback ke pemanggilan tunggal satu per satu.
- **Single Query / Fallback (`getEmbedding`):** Mencoba model secara berurutan:
  `gemini-embedding-001` → `gemini-embedding-2` → `text-embedding-004` via endpoint `:embedContent` (maks `2000` karakter).

### D. Skema Database RAG (`database/schema.sql`)
1. **`rag_documents`**
   - Kolom: `id`, `user_id` (FK → `users.id`), `mode` (`ENUM('workout','nutrisi','info')`), `filename`, `file_path`, `total_chunks`, `status` (`ENUM('processing','ready','error')`), `created_at`.
   - Index: `idx_mode_status (mode, status)`.
2. **`rag_chunks`**
   - Kolom: `id`, `document_id` (FK → `rag_documents.id ON DELETE CASCADE`), `mode`, `chunk_index`, `content` (`MEDIUMTEXT`), `embedding` (`MEDIUMTEXT` berisi array float JSON), `created_at`.
   - Index: `idx_mode (mode)`, `idx_document (document_id)`.

### E. Retrieval, Augmentasi Prompt, dan Generasi (`api/chat.php` & `config/rag.php`)
- **Parameter Retrieval di `api/chat.php`:** `topK = 4`, `threshold = 0.55` (sedangkan nilai default parameter pada fungsi `retrieveChunks()` di `config/rag.php` adalah `topK = 4`, `threshold = 0.50`).
- **Metrik Kemiripan:** Cosine Similarity dihitung di PHP:
  $$\text{cosine}(A, B) = \frac{\sum A_i B_i}{\sqrt{\sum A_i^2} \cdot \sqrt{\sum B_i^2}}$$
- **Format Konteks (`buildRagContext`):** Menambahkan blok `--- KONTEKS DARI DOKUMEN REFERENSI (RAG) ---` berisi `[Sumber N: <filename> | Relevansi: <XX.X%>]`, isi chunk, dan instruksi agar model mengutamakan fakta dari konteks referensi jika relevan.
- **Konteks Percakapan & Generasi:** Konteks RAG digabungkan ke `system_instruction` mode aktif (`workout`, `nutrisi`, atau `info`), disertai maksimal **10 giliran riwayat chat terakhir**, `temperature = 0.7`, `maxOutputTokens = 1500`.
- **Fallback Model LLM:** Mencoba daftar model dari `.env` (`GEMINI_MODELS`), atau default `gemini-1.5-flash` → `gemini-1.5-flash-8b` → `gemini-2.0-flash` → `gemini-1.5-pro`.
- **Output Sitasi:** Response JSON mengembalikan objek `rag` (`used`, `count`, `sources` yang dikelompokkan per `filename` dengan `max_score` dan `chunk_count`).

---

## 6. Perbandingan dengan Kategori RAG Lainnya

| Aspek | **Naive RAG** *(Sistem Ini)* | **Advanced RAG** | **Modular RAG** | **Enterprise Hybrid RAG** |
| :--- | :--- | :--- | :--- | :--- |
| **Alur Pipeline** | Linear tetap (*Index → Retrieve → Generate*). | Linear dengan optimasi *Pre-Retrieval* & *Post-Retrieval*. | Non-linear, bercabang, tersusun dari modul independen. | Multi-pipeline asinkron terdistribusi + observability. |
| **Metode Search** | **Dense-only** (Cosine Similarity). | Dense atau Hybrid + Reranking. | Dinamis (Vector / SQL / Graph / Web sesuai *Router*). | **Hybrid** (Dense + BM25/Sparse + Knowledge Graph). |
| **Optimasi Query** | Tidak ada (pertanyaan user langsung di-embed). | *Query Rewriting*, *Expansion*, *HyDE*. | *Query Routing*, *Decomposition*, *Agentic Loop*. | *Multi-step Query Planning* & personalisasi konteks. |
| **Post-Retrieval** | Filter `threshold >= 0.55` & ambil Top-4. | *Cross-Encoder Reranker*, *Contextual Compression*, *MMR*. | *Self-Correction (CRAG/Self-RAG)* & verifikasi fakta. | Reranker khusus + *Guardrail* kepatuhan/halusinasi. |
| **Penyimpanan Vektor** | JSON di MySQL + scan brute-force di PHP. | Vector DB (`pgvector`, `Qdrant`, `Chroma`, `Pinecone`). | Multi-store (Vector DB + Graph DB + RDBMS). | Distributed Vector Cluster + indeks hybrid skala besar. |
| **Keamanan & Akses** | Daftar/hapus dokumen per `user_id`; retrieval difilter per `mode`. | Metadata filtering terstruktur. | Policy module per agen. | **RBAC/ACL ketat** di level chunk/dokumen + audit log. |

---

## 7. Keterbatasan Saat Ini & Roadmap Pengembangan (*Future Work*)

1. **Belum Ada Hybrid Search & Reranking:** Pertanyaan yang mengandung istilah/angka spesifik kadang lebih akurat dengan *keyword matching* (BM25 / MySQL `FULLTEXT`) digabungkan dengan *dense vector* + tahap *reranking* untuk naik kelas ke **Advanced RAG**.
2. **Belum Ada Query Rewriting untuk Multi-turn Chat:** Pertanyaan lanjutan singkat (misalnya *"kalau untuk pemula berapa set?"*) di-embed apa adanya tanpa konteks giliran sebelumnya.
3. **Skalabilitas Brute-Force:** Menyimpan embedding sebagai JSON di MySQL dan menghitung cosine di PHP ideal untuk ratusan–ribuan chunk (dibatasi 150 chunk/PDF), namun akan melambat pada puluhan ribu chunk; solusinya adalah migrasi ke `pgvector` atau `Qdrant`.
4. **Tidak Mendukung PDF Scan (Gambar):** PDF tanpa lapisan teks ditolak (memerlukan integrasi OCR seperti Tesseract atau multimodal parsing).
5. **Isolasi Retrieval Per Mode (Bukan Per User):** Di `api/rag_documents.php`, daftar & hapus dokumen sudah difilter `WHERE user_id = ?`, namun di `retrieveChunks()` (`config/rag.php`) query SQL memfilter `WHERE c.mode = ? AND d.status = "ready"` tanpa `d.user_id`. Jika ingin dokumen bersifat privat per akun, perlu menambahkan filter `d.user_id` di query retrieval.

---

## 8. Outline Presentasi Siap Generate (8 Slide)

Gunakan struktur 8 slide berikut untuk mempresentasikan sistem ini:

- **Slide 1 — Judul & Latar Belakang:** *Arsitektur RAG pada All-in-One Sport Chatbot*; masalah halusinasi/keterbatasan pengetahuan umum LLM; solusi grounding PDF terverifikasi per mode (`workout`, `nutrisi`, `info`).
- **Slide 2 — Tech Stack & Komponen Sistem:** Frontend AJAX (`app.js`), Backend PHP Native (`rag_upload.php`, `chat.php`, `rag.php`), Python PDF Extractor (`extract_pdf.py`), MySQL (`rag_documents`, `rag_chunks`), dan Gemini API (`gemini-embedding-001` & LLM fallback).
- **Slide 3 — Pipeline Tahap 1: Ingestion / Indexing:** Alur Upload PDF (≤10 MB) → Ekstraksi 4-lapis Python + fallback PHP → Boundary-aware chunking (1000 char, overlap 150, max 150 chunk) → Batch Embedding (50 chunk/batch) → Simpan transaksi MySQL.
- **Slide 4 — Pipeline Tahap 2: Retrieval & Generation:** Alur Pertanyaan User → Query Embedding → Filter `mode` & `status='ready'` → Cosine Similarity di PHP (threshold `≥ 0.55`, `Top-4`) → Prompt Augmentation (`buildRagContext`) → Gemini LLM + auto-fallback model → Jawaban + Sitasi sumber.
- **Slide 5 — Skema Database RAG:** Hubungan 1-to-Many `rag_documents` → `rag_chunks` (`ON DELETE CASCADE`), peran kolom `mode`, `status`, `content`, dan `embedding` (JSON array).
- **Slide 6 — Klasifikasi RAG Sistem Ini:** Menjawab tegas bahwa sistem termasuk **Naive RAG (*Single-Stage Dense Retrieval*)** dengan **Light Guardrails**, disertai alasan teknis dan fitur nilai tambah yang sudah dimiliki.
- **Slide 7 — Perbandingan Tipe RAG:** Tabel posisi sistem ini dibandingkan *Naive RAG*, *Advanced RAG*, *Modular RAG*, dan *Enterprise Hybrid RAG*.
- **Slide 8 — Evaluasi Kritis & Future Work:** Keterbatasan saat ini (brute-force PHP, belum ada OCR PDF scan, belum ada BM25/reranking/query rewriting, retrieval shared per mode) dan rencana upgrade menuju *Advanced RAG*.

---

## 9. Prompt Siap Pakai untuk AI Pembuat Slide

Salin dan tempel prompt di bawah ini bersama isi dokumen ini ke AI generator presentasi (ChatGPT, Gemini, Gamma, Canva, dll.):

> *"Buatkan deck presentasi profesional sebanyak 8 slide dalam Bahasa Indonesia berdasarkan dokumen arsitektur RAG di atas. Gunakan struktur 8 slide pada Bagian 8, sertakan diagram alur untuk Slide 3 (Ingestion Pipeline) dan Slide 4 (Retrieval & Generation Pipeline), tampilkan tabel perbandingan tipe RAG di Slide 7, tekankan dengan jelas bahwa sistem ini termasuk kategori Naive RAG (Single-Stage Dense Retrieval) dengan Light Guardrails, dan sertakan catatan presenter (speaker notes) singkat di setiap slide."*

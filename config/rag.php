<?php
/**
 * RAG (Retrieval-Augmented Generation) Helper
 * All-in-One Sport Chatbot
 *
 * Berisi semua fungsi inti RAG:
 *  - parsePdf()         → Ekstrak teks dari file PDF (Python helper + PHP fallback)
 *  - chunkText()        → Pecah teks jadi potongan kecil dengan overlap
 *  - getEmbedding()     → Panggil Gemini Embedding API untuk 1 query
 *  - getEmbeddings()    → Panggil Gemini batchEmbedContents untuk banyak chunk sekaligus (super cepat)
 *  - cosineSimilarity() → Hitung kemiripan antara 2 vektor
 *  - retrieveChunks()   → Cari top-K chunk paling relevan dari DB
 *  - buildRagContext()  → Bangun string konteks untuk disisipkan ke prompt
 */

// ----------------------------------------------------------------
// 1. PARSE PDF — Ekstrak teks dari file PDF
// ----------------------------------------------------------------
/**
 * Mengekstrak teks dari file PDF.
 * Menggunakan Python helper (pypdfium2 / pdfplumber) jika tersedia,
 * dan fallback ke binary stream decompression native PHP.
 *
 * @param  string $filePath Path absolut ke file PDF
 * @return string           Teks hasil ekstraksi
 */
function parsePdf(string $filePath): string
{
    if (!file_exists($filePath)) {
        throw new RuntimeException("File PDF tidak ditemukan: {$filePath}");
    }

    $text = '';

    // Cara 1: Python extractor helper (cepat dan mendukung 100% font/kompresi PDF)
    $pyScript = __DIR__ . '/extract_pdf.py';
    if (file_exists($pyScript)) {
        $pyCandidates = [
            'D:\\laragon\\bin\\python\\python-3.10\\python.exe',
            'C:\\Python313\\python.exe',
            'python',
            'py'
        ];

        foreach ($pyCandidates as $pyBin) {
            $cmd = escapeshellcmd($pyBin) . ' ' . escapeshellarg($pyScript) . ' ' . escapeshellarg($filePath) . ' 2>&1';
            $output = @shell_exec($cmd);
            if ($output && mb_strlen(trim($output)) > 50 && stripos($output, 'Traceback') === false && stripos($output, 'is not recognized') === false) {
                $text = trim($output);
                break;
            }
        }
    }

    // Cara 2: Fallback ke dekompresi stream zlib native PHP jika python tidak menghasilkan teks
    if (mb_strlen(trim($text)) < 50) {
        $content = file_get_contents($filePath);
        if ($content !== false) {
            $offset = 0;
            while (($pos = strpos($content, "stream", $offset)) !== false) {
                $start = $pos + 6;
                if (isset($content[$start]) && $content[$start] === "\r" && isset($content[$start + 1]) && $content[$start + 1] === "\n") {
                    $start += 2;
                } elseif (isset($content[$start]) && $content[$start] === "\n") {
                    $start += 1;
                }
                $end = strpos($content, "endstream", $start);
                if ($end === false) break;

                $streamData = substr($content, $start, $end - $start);
                $decomp = @gzuncompress(rtrim($streamData, "\r\n"));
                if ($decomp === false) {
                    $decomp = @gzinflate(rtrim($streamData, "\r\n"));
                }
                if ($decomp !== false) {
                    preg_match_all('/\((.*?)\)/s', $decomp, $matches);
                    foreach ($matches[1] as $m) {
                        if (strlen(trim($m)) > 2 && mb_check_encoding($m, 'UTF-8')) {
                            $text .= ' ' . $m;
                        }
                    }
                }
                $offset = $end + 9;
            }
        }
    }

    // Bersihkan karakter non-printable dan normalisasi spasi
    $text = preg_replace('/[^\x09\x0A\x0D\x20-\x7E\xA0-\xFF\x{0080}-\x{FFFF}]/u', ' ', $text);
    $text = preg_replace('/[ \t]+/', ' ', $text);
    $text = preg_replace('/\n\s*\n+/', "\n\n", $text);

    return trim($text);
}

// ----------------------------------------------------------------
// 2. CHUNKING — Pecah teks jadi potongan kecil dengan overlap
// ----------------------------------------------------------------
/**
 * Memecah teks panjang menjadi array chunk kecil.
 * Menggunakan sliding window dengan overlap agar konteks tidak terputus.
 *
 * @param  string $text        Teks input
 * @param  int    $chunkSize   Ukuran maksimal setiap chunk (dalam karakter)
 * @param  int    $overlap     Jumlah karakter overlap antar chunk
 * @return array<int, string>  Array of chunk string
 */
function chunkText(string $text, int $chunkSize = 1000, int $overlap = 150): array
{
    $text   = trim($text);
    $length = mb_strlen($text);

    if ($length === 0) {
        return [];
    }

    if ($length <= $chunkSize) {
        return [$text];
    }

    $chunks = [];
    $start  = 0;

    while ($start < $length) {
        $end = $start + $chunkSize;

        if ($end >= $length) {
            $chunk    = mb_substr($text, $start);
            $chunks[] = trim($chunk);
            break;
        }

        // Coba potong di batas paragraf atau kalimat terdekat
        $segment   = mb_substr($text, $start, $chunkSize);
        $lastBreak = max(
            mb_strrpos($segment, "\n\n"),
            mb_strrpos($segment, ". "),
            mb_strrpos($segment, ".\n")
        );

        if ($lastBreak !== false && $lastBreak > $chunkSize * 0.4) {
            $chunk  = mb_substr($text, $start, $lastBreak + 1);
            $start += $lastBreak + 1 - $overlap;
        } else {
            $chunk  = $segment;
            $start += $chunkSize - $overlap;
        }

        $chunk = trim($chunk);
        if ($chunk !== '' && mb_strlen($chunk) > 30) {
            $chunks[] = $chunk;
        }
    }

    return $chunks;
}

// ----------------------------------------------------------------
// 3. EMBEDDING — Panggil Gemini Embedding API
// ----------------------------------------------------------------
/**
 * Mendapatkan embedding vektor untuk satu teks menggunakan Gemini API.
 *
 * @param  string $text   Teks yang akan di-embed
 * @param  string $apiKey Gemini API Key
 * @return array<float>   Array vektor
 */
function getEmbedding(string $text, string $apiKey): array
{
    $models = ['gemini-embedding-001', 'gemini-embedding-2', 'text-embedding-004'];
    $lastError = 'Gagal melakukan embedding.';

    foreach ($models as $model) {
        $endpoint = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:embedContent?key=" . urlencode($apiKey);

        $payload = json_encode([
            'model'   => "models/{$model}",
            'content' => [
                'parts' => [
                    ['text' => mb_substr($text, 0, 2000)]
                ]
            ]
        ]);

        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS     => $payload,
        ]);

        $response  = curl_exec($ch);
        $httpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($response === false || $curlError) {
            $lastError = "cURL error pada {$model}: {$curlError}";
            continue;
        }

        $data = json_decode($response, true);

        if ($httpCode === 200 && isset($data['embedding']['values'])) {
            return $data['embedding']['values'];
        }

        $lastError = $data['error']['message'] ?? "HTTP {$httpCode} pada model {$model}";
    }

    throw new RuntimeException("Gemini Embedding API error: {$lastError}");
}

/**
 * Embedding batch: embed banyak teks sekaligus menggunakan batchEmbedContents
 * Sangat cepat (50-100 teks per request) dan aman dari rate-limit.
 *
 * @param  array  $texts  Array teks yang akan di-embed
 * @param  string $apiKey Gemini API Key
 * @return array          Array of float arrays (embedding per teks)
 */
function getEmbeddings(array $texts, string $apiKey): array
{
    if (empty($texts)) {
        return [];
    }

    $model = 'gemini-embedding-001';
    $batchSize = 50; // 50 item per batch request
    $allEmbeddings = [];

    $textBatches = array_chunk($texts, $batchSize);

    foreach ($textBatches as $batch) {
        $requests = [];
        foreach ($batch as $chunkText) {
            $requests[] = [
                'model'   => "models/{$model}",
                'content' => [
                    'parts' => [
                        ['text' => mb_substr($chunkText, 0, 2000)]
                    ]
                ]
            ];
        }

        $endpoint = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:batchEmbedContents?key=" . urlencode($apiKey);
        $payload  = json_encode(['requests' => $requests]);

        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 45,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS     => $payload,
        ]);

        $response  = curl_exec($ch);
        $httpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($response === false || $curlError) {
            throw new RuntimeException("cURL batch embedding error: {$curlError}");
        }

        $data = json_decode($response, true);

        if ($httpCode === 200 && isset($data['embeddings'])) {
            foreach ($data['embeddings'] as $emb) {
                $allEmbeddings[] = $emb['values'];
            }
        } else {
            // Jika batchEmbedContents gagal, fallback satu per satu
            foreach ($batch as $fallbackText) {
                $allEmbeddings[] = getEmbedding($fallbackText, $apiKey);
                usleep(150_000);
            }
        }

        // Jeda kecil antar batch
        usleep(100_000);
    }

    return $allEmbeddings;
}

// ----------------------------------------------------------------
// 4. COSINE SIMILARITY — Hitung kemiripan dua vektor
// ----------------------------------------------------------------
/**
 * Menghitung cosine similarity antara dua vektor.
 * Nilai 1.0 = identik, 0.0 = tidak berhubungan, -1.0 = berlawanan.
 *
 * @param  array<float> $a Vektor pertama
 * @param  array<float> $b Vektor kedua
 * @return float           Nilai similarity (0.0 – 1.0)
 */
function cosineSimilarity(array $a, array $b): float
{
    $dot   = 0.0;
    $normA = 0.0;
    $normB = 0.0;

    $len = min(count($a), count($b));
    for ($i = 0; $i < $len; $i++) {
        $dot   += $a[$i] * $b[$i];
        $normA += $a[$i] * $a[$i];
        $normB += $b[$i] * $b[$i];
    }

    if ($normA === 0.0 || $normB === 0.0) {
        return 0.0;
    }

    return $dot / (sqrt($normA) * sqrt($normB));
}

// ----------------------------------------------------------------
// 5. RETRIEVE — Cari top-K chunk paling relevan dari database
// ----------------------------------------------------------------
/**
 * Mengambil chunk yang paling relevan dari database berdasarkan
 * kemiripan cosine antara embedding query dan embedding chunk.
 *
 * @param  PDO    $db          Koneksi database
 * @param  string $mode        Mode chatbot ('workout'/'nutrisi'/'info')
 * @param  array  $queryEmbed  Embedding vektor dari pertanyaan user
 * @param  int    $topK        Jumlah chunk teratas yang dikembalikan
 * @param  float  $threshold   Minimum similarity score (0.0–1.0)
 * @return array               Array of ['content' => string, 'score' => float, 'filename' => string]
 */
function retrieveChunks(
    PDO    $db,
    string $mode,
    array  $queryEmbed,
    int    $topK = 4,
    float  $threshold = 0.50
): array {
    $stmt = $db->prepare(
        'SELECT c.id, c.content, c.embedding, d.filename
         FROM rag_chunks c
         JOIN rag_documents d ON d.id = c.document_id
         WHERE c.mode = ? AND d.status = "ready"
         ORDER BY c.id'
    );
    $stmt->execute([$mode]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($rows)) {
        return [];
    }

    $scored = [];
    foreach ($rows as $row) {
        $chunkEmbed = json_decode($row['embedding'], true);
        if (!is_array($chunkEmbed) || empty($chunkEmbed)) {
            continue;
        }

        $score = cosineSimilarity($queryEmbed, $chunkEmbed);

        if ($score >= $threshold) {
            $scored[] = [
                'content'  => $row['content'],
                'filename' => $row['filename'] ?? 'Dokumen PDF',
                'score'    => $score,
            ];
        }
    }

    if (empty($scored)) {
        return [];
    }

    usort($scored, fn($a, $b) => $b['score'] <=> $a['score']);

    return array_slice($scored, 0, $topK);
}

// ----------------------------------------------------------------
// 6. BUILD CONTEXT — Bangun string konteks RAG untuk disisipkan ke prompt
// ----------------------------------------------------------------
/**
 * Membangun blok konteks dari chunk-chunk yang ditemukan untuk
 * disisipkan ke dalam system prompt Gemini.
 *
 * @param  array  $chunks  Hasil dari retrieveChunks()
 * @return string          Blok konteks siap pakai (kosong jika tidak ada chunk)
 */
function buildRagContext(array $chunks): string
{
    if (empty($chunks)) {
        return '';
    }

    $lines = [];
    $lines[] = "\n\n--- KONTEKS DARI DOKUMEN REFERENSI (RAG) ---";
    $lines[] = "Gunakan informasi dari dokumen terverifikasi berikut sebagai prioritas acuan dalam menjawab:";

    foreach ($chunks as $i => $chunk) {
        $no       = $i + 1;
        $score    = round($chunk['score'] * 100, 1);
        $filename = $chunk['filename'] ?? 'PDF Referensi';
        $lines[]  = "[Sumber {$no}: {$filename} | Relevansi: {$score}%]";
        $lines[]  = $chunk['content'];
        $lines[]  = '';
    }

    $lines[] = "--- AKHIR KONTEKS REFERENSI ---";
    $lines[] = "Instruksi: Jawablah dengan mengutamakan fakta dari konteks referensi di atas jika relevan dengan pertanyaan user.";

    return implode("\n", $lines);
}

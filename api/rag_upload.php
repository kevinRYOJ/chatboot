<?php
/**
 * RAG Upload Endpoint
 * Menerima file PDF, memprosesnya (parse → chunk → embed),
 * dan menyimpan hasilnya ke database MySQL.
 *
 * Method : POST (multipart/form-data)
 * Fields :
 *   - pdf_file : file PDF yang di-upload
 *   - mode     : 'workout' | 'nutrisi' | 'info'
 */

header('Content-Type: application/json; charset=UTF-8');
header('X-Content-Type-Options: nosniff');

session_start();

// Hanya izinkan metode POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => 'Hanya metode POST yang diizinkan.']);
    exit;
}

// Guard: hanya user yang sudah login
if (empty($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['status' => 'error', 'message' => 'Silakan login terlebih dahulu.']);
    exit;
}

// Muat konfigurasi dan helper
$config = require dirname(__DIR__) . '/config/config.php';
require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/config/rag.php';

$userId = (int) $_SESSION['user_id'];
$apiKey = trim($config['gemini_api_key'] ?? '');

if (empty($apiKey)) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'GEMINI_API_KEY belum dikonfigurasi.']);
    exit;
}

// Validasi mode
$mode      = trim($_POST['mode'] ?? 'workout');
$validMode = in_array($mode, ['workout', 'nutrisi', 'info']) ? $mode : 'workout';

// ----------------------------------------------------------------
// Validasi file yang di-upload
// ----------------------------------------------------------------
if (empty($_FILES['pdf_file']) || $_FILES['pdf_file']['error'] !== UPLOAD_ERR_OK) {
    $uploadErrors = [
        UPLOAD_ERR_INI_SIZE   => 'File terlalu besar (melebihi upload_max_filesize di php.ini).',
        UPLOAD_ERR_FORM_SIZE  => 'File terlalu besar (melebihi MAX_FILE_SIZE di form).',
        UPLOAD_ERR_PARTIAL    => 'File hanya terupload sebagian.',
        UPLOAD_ERR_NO_FILE    => 'Tidak ada file yang di-upload.',
        UPLOAD_ERR_NO_TMP_DIR => 'Direktori sementara tidak ditemukan.',
        UPLOAD_ERR_CANT_WRITE => 'Gagal menulis file ke disk.',
    ];
    $errCode = $_FILES['pdf_file']['error'] ?? UPLOAD_ERR_NO_FILE;
    $errMsg  = $uploadErrors[$errCode] ?? 'Upload error tidak dikenal.';

    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => $errMsg]);
    exit;
}

$uploadedFile = $_FILES['pdf_file'];

// Validasi tipe MIME
$finfo    = finfo_open(FILEINFO_MIME_TYPE);
$mimeType = finfo_file($finfo, $uploadedFile['tmp_name']);
finfo_close($finfo);

if ($mimeType !== 'application/pdf') {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'File harus berformat PDF.']);
    exit;
}

// Validasi ukuran maksimal 10 MB
$maxSize = 10 * 1024 * 1024; // 10 MB
if ($uploadedFile['size'] > $maxSize) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Ukuran file maksimal 10 MB.']);
    exit;
}

// ----------------------------------------------------------------
// Simpan file PDF ke folder uploads/
// ----------------------------------------------------------------
$uploadDir = dirname(__DIR__) . '/uploads/rag/';
if (!is_dir($uploadDir)) {
    mkdir($uploadDir, 0755, true);
}

$safeFilename = preg_replace('/[^a-zA-Z0-9._-]/', '_', basename($uploadedFile['name']));
$uniqueName   = date('Ymd_His') . '_' . uniqid() . '_' . $safeFilename;
$destPath     = $uploadDir . $uniqueName;

if (!move_uploaded_file($uploadedFile['tmp_name'], $destPath)) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Gagal menyimpan file PDF.']);
    exit;
}

// ----------------------------------------------------------------
// Daftarkan dokumen ke database dengan status 'processing'
// ----------------------------------------------------------------
$db   = getDB();
$stmt = $db->prepare(
    'INSERT INTO rag_documents (user_id, mode, filename, file_path, status) VALUES (?, ?, ?, ?, ?)'
);
$stmt->execute([$userId, $validMode, $uploadedFile['name'], $destPath, 'processing']);
$documentId = (int) $db->lastInsertId();

// ----------------------------------------------------------------
// PROSES RAG: Parse → Chunk → Embed → Simpan
// ----------------------------------------------------------------
try {
    // Step 1: Ekstrak teks dari PDF
    $rawText = parsePdf($destPath);

    if (mb_strlen(trim($rawText)) < 50) {
        // Teks terlalu sedikit (mungkin PDF scan / gambar)
        $db->prepare('UPDATE rag_documents SET status = ? WHERE id = ?')
           ->execute(['error', $documentId]);

        http_response_code(422);
        echo json_encode([
            'status'  => 'error',
            'message' => 'PDF tidak bisa diekstrak teksnya. Kemungkinan PDF berisi gambar/scan. Pastikan PDF berformat teks yang bisa di-select.',
        ]);
        exit;
    }

    // Step 2: Pecah teks menjadi chunks (chunkSize 1000 karakter)
    $chunks = chunkText($rawText, chunkSize: 1000, overlap: 150);

    // Batasi maksimal 150 chunk per dokumen untuk efisiensi penyimpanan & kecepatan query
    if (count($chunks) > 150) {
        $chunks = array_slice($chunks, 0, 150);
    }

    if (empty($chunks)) {
        throw new RuntimeException('Tidak ada bagian teks yang valid dari dokumen PDF.');
    }

    // Step 3: Dapatkan embedding secara batch menggunakan Gemini batchEmbedContents API
    $embeddings = getEmbeddings($chunks, $apiKey);

    if (count($embeddings) !== count($chunks)) {
        throw new RuntimeException('Gagal men-generate seluruh vektor embedding untuk dokumen.');
    }

    // Step 4: Simpan chunks dan embedding ke database dalam 1 transaksi
    $db->beginTransaction();
    $insertChunk = $db->prepare(
        'INSERT INTO rag_chunks (document_id, mode, chunk_index, content, embedding) VALUES (?, ?, ?, ?, ?)'
    );

    foreach ($chunks as $index => $chunkText) {
        $embedJson = json_encode($embeddings[$index]);
        $insertChunk->execute([$documentId, $validMode, $index, $chunkText, $embedJson]);
    }

    // Step 5: Update status dokumen menjadi 'ready'
    $totalCount = count($chunks);
    $db->prepare('UPDATE rag_documents SET status = ?, total_chunks = ? WHERE id = ?')
       ->execute(['ready', $totalCount, $documentId]);

    $db->commit();

    echo json_encode([
        'status'      => 'success',
        'message'     => "PDF berhasil diproses! {$totalCount} bagian referensi telah ditambahkan.",
        'document_id' => $documentId,
        'filename'    => $uploadedFile['name'],
        'mode'        => $validMode,
        'chunks'      => $totalCount,
    ], JSON_UNESCAPED_UNICODE);

} catch (Throwable $e) {
    // Tandai dokumen sebagai error jika ada kegagalan
    $db->prepare('UPDATE rag_documents SET status = ? WHERE id = ?')
       ->execute(['error', $documentId]);

    http_response_code(500);
    echo json_encode([
        'status'  => 'error',
        'message' => 'Gagal memproses PDF: ' . $e->getMessage(),
    ]);
}

<?php
/**
 * API RAG Documents — Daftar & Hapus Dokumen PDF RAG
 * All-in-One Sport Chatbot
 */

header('Content-Type: application/json; charset=UTF-8');
header('X-Content-Type-Options: nosniff');

session_start();

// Guard: hanya user yang sudah login
if (empty($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['status' => 'error', 'message' => 'Silakan login terlebih dahulu.']);
    exit;
}

$config = require dirname(__DIR__) . '/config/config.php';
require_once dirname(__DIR__) . '/config/database.php';

$userId = (int) $_SESSION['user_id'];
$method = $_SERVER['REQUEST_METHOD'];
$db     = getDB();

// -------------------------------------------------------------
// GET: Ambil daftar dokumen PDF yang diupload (bisa filter per mode)
// -------------------------------------------------------------
if ($method === 'GET') {
    $mode = trim($_GET['mode'] ?? '');
    
    if (!empty($mode) && in_array($mode, ['workout', 'nutrisi', 'info'])) {
        $stmt = $db->prepare('
            SELECT id, mode, filename, total_chunks, status, created_at
            FROM rag_documents
            WHERE user_id = ? AND mode = ?
            ORDER BY created_at DESC
        ');
        $stmt->execute([$userId, $mode]);
    } else {
        $stmt = $db->prepare('
            SELECT id, mode, filename, total_chunks, status, created_at
            FROM rag_documents
            WHERE user_id = ?
            ORDER BY created_at DESC
        ');
        $stmt->execute([$userId]);
    }
    
    $docs = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode([
        'status'    => 'success',
        'documents' => $docs
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// -------------------------------------------------------------
// DELETE: Hapus dokumen PDF beserta chunks embedding-nya
// -------------------------------------------------------------
if ($method === 'DELETE' || ($method === 'POST' && ($_POST['_method'] ?? '') === 'DELETE')) {
    $input = json_decode(file_get_contents('php://input'), true) ?? $_POST;
    $docId = (int) ($input['document_id'] ?? 0);

    if ($docId <= 0) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'document_id tidak valid.']);
        exit;
    }

    // Ambil info dokumen untuk menghapus file fisik di storage jika ada
    $stmt = $db->prepare('SELECT id, file_path FROM rag_documents WHERE id = ? AND user_id = ?');
    $stmt->execute([$docId, $userId]);
    $doc = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$doc) {
        http_response_code(404);
        echo json_encode(['status' => 'error', 'message' => 'Dokumen tidak ditemukan atau bukan milik Anda.']);
        exit;
    }

    // Hapus file fisik jika ada
    if (!empty($doc['file_path']) && file_exists($doc['file_path'])) {
        @unlink($doc['file_path']);
    }

    // Hapus record dari database (ON DELETE CASCADE akan otomatis menghapus rag_chunks)
    $delStmt = $db->prepare('DELETE FROM rag_documents WHERE id = ? AND user_id = ?');
    $delStmt->execute([$docId, $userId]);

    echo json_encode([
        'status'  => 'success',
        'message' => 'Dokumen referensi PDF berhasil dihapus.'
    ]);
    exit;
}

http_response_code(405);
echo json_encode(['status' => 'error', 'message' => 'Metode HTTP tidak didukung.']);

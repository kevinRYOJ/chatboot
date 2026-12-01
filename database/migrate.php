<?php
/**
 * Database Migration Script
 * Bisa dijalankan via Terminal (CLI) atau langsung dibuka di Browser!
 */

$isCli = (php_sapi_name() === 'cli');

if (!$isCli) {
    header('Content-Type: text/html; charset=UTF-8');
    echo '<!DOCTYPE html><html><head><title>Database Migration</title><style>
        body { font-family: sans-serif; background: #0f172a; color: #f8fafc; padding: 30px; }
        .box { max-width: 600px; margin: 0 auto; background: #1e293b; padding: 25px; border-radius: 12px; border: 1px solid #334155; }
        h2 { color: #38bdf8; margin-top: 0; }
        .success { color: #34d399; font-weight: bold; }
        .error { color: #ef4444; font-weight: bold; }
        pre { background: #0b1120; padding: 15px; border-radius: 8px; color: #94a3b8; }
        a { color: #38bdf8; text-decoration: none; }
    </style></head><body><div class="box"><h2>🛠️ Database Migration</h2>';
}

require_once dirname(__DIR__) . '/config/config.php';
require_once dirname(__DIR__) . '/config/database.php';

try {
    $db = getDB();
    $schemaFile = __DIR__ . '/schema.sql';

    if (!file_exists($schemaFile)) {
        throw new Exception("File schema.sql tidak ditemukan di: {$schemaFile}");
    }

    $sql = file_get_contents($schemaFile);
    
    // Eksekusi query
    $db->exec($sql);
    
    if ($isCli) {
        echo "\n✓ Migrasi database berhasil dijalankan!\n";
        echo "Tabel rag_documents dan rag_chunks siap digunakan.\n\n";
    } else {
        echo '<p class="success">✓ Migrasi database berhasil dijalankan!</p>';
        echo '<p>Tabel <code>rag_documents</code> dan <code>rag_chunks</code> siap digunakan.</p>';
        echo '<p style="margin-top:20px;"><a href="../index.php">← Kembali ke Chatbot</a></p></div></body></html>';
    }
} catch (PDOException $e) {
    if ($isCli) {
        echo "\n✗ Error PDO: " . $e->getMessage() . "\n\n";
    } else {
        echo '<p class="error">✗ Error Database: ' . htmlspecialchars($e->getMessage()) . '</p></div></body></html>';
    }
} catch (Exception $e) {
    if ($isCli) {
        echo "\n✗ Error: " . $e->getMessage() . "\n\n";
    } else {
        echo '<p class="error">✗ Error: ' . htmlspecialchars($e->getMessage()) . '</p></div></body></html>';
    }
}

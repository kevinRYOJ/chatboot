<?php
/**
 * Halaman Utama — All-in-One Sport Chatbot
 * Stack: Native PHP, HTML5, CSS3, Vanilla JS
 */

session_start();

// Guard: redirect ke login jika belum login
if (empty($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

$config   = require __DIR__ . '/config/config.php';
$appName  = htmlspecialchars($config['app_name']);
$modelName= htmlspecialchars($config['gemini_model']);
$username = htmlspecialchars($_SESSION['username']);
$userInitial = strtoupper(mb_substr($_SESSION['username'], 0, 1));
?>
<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $appName; ?> — AI Workout, Nutrisi & Olahraga</title>
    <link rel="stylesheet" href="assets/css/style.css">
    <link rel="stylesheet" href="assets/css/auth.css">
    <link rel="icon" href="data:image/svg+xml,<svg xmlns=%22http://www.w3.org/2000/svg%22 viewBox=%220 0 100 100%22><text y=%22.9em%22 font-size=%2290%22>🏆</text></svg>">
</head>

<body>

    <div class="app-container">
        <!-- Overlay Mobile saat Sidebar terbuka -->
        <div class="sidebar-overlay" id="sidebarOverlay"></div>

        <!-- ================= Sidebar ================= -->
        <aside class="sidebar" id="sidebar">
            <div class="brand-section">
                <div class="brand-icon">🏆</div>
                <div class="brand-text">
                    <h1>SportAI Bot</h1>
                    <span>Fitness & Nutrition</span>
                </div>
            </div>

            <!-- User Badge + Logout -->
            <div class="user-badge" style="margin-top:14px;">
                <div class="user-badge-avatar"><?= $userInitial ?></div>
                <div class="user-badge-info">
                    <div class="user-badge-name"><?= $username ?></div>
                    <div class="user-badge-label">Member aktif</div>
                </div>
                <button class="btn-logout" id="btnLogout" title="Logout">⏏</button>
            </div>

            <div class="mode-section">
                <div class="section-label">Pilih Mode Chatbot</div>
                <div class="mode-list">
                    <!-- Mode 1: Workout -->
                    <div class="mode-card active" data-mode="workout">
                        <div class="mode-emoji">💪</div>
                        <div class="mode-info">
                            <h3>Workout & Latihan</h3>
                            <p>Program gym, kalistenik, form aman, & jadwal mingguan</p>
                        </div>
                    </div>

                    <!-- Mode 2: Nutrisi -->
                    <div class="mode-card" data-mode="nutrisi">
                        <div class="mode-emoji">🥗</div>
                        <div class="mode-info">
                            <h3>Nutrisi & Diet</h3>
                            <p>Hitung BMR/TDEE, protein harian & meal plan lokal</p>
                        </div>
                    </div>

                    <!-- Mode 3: Info Olahraga -->
                    <div class="mode-card" data-mode="info">
                        <div class="mode-emoji">🏅</div>
                        <div class="mode-info">
                            <h3>Info Olahraga</h3>
                            <p>Analisis taktik, aturan resmi, & wawasan mental juara</p>
                        </div>
                    </div>
                </div>
            </div>

            <!-- RAG Knowledge Base Section -->
            <div class="rag-section">
                <div class="section-label" style="margin-top:16px;">Basis Pengetahuan (RAG)</div>
                <button type="button" class="btn-rag-manage" id="btnOpenRagModal">
                    <span class="rag-icon">📚</span>
                    <div class="rag-btn-text">
                        <span class="rag-title">Dokumen PDF</span>
                        <span class="rag-subtitle" id="ragDocCount">0 dokumen aktif</span>
                    </div>
                    <span class="rag-badge">+ Kelola</span>
                </button>
            </div>

            <!-- Riwayat Chat -->
            <div class="history-section">
                <div class="section-label" style="margin-top:18px;">Riwayat Chat</div>

                <!-- Tombol Chat Baru -->
                <button class="btn-new-chat" id="btnNewChat">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                    Chat Baru
                </button>

                <!-- Daftar riwayat -->
                <div class="history-list" id="historyList">
                    <div class="history-empty">Memuat riwayat...</div>
                </div>
            </div>

            <div class="sidebar-footer">
                <button type="button" class="btn-clear" id="btnClearChat">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M3 6h18M19 6v14a2 2 0 01-2 2H7a2 2 0 01-2-2V6m3 0V4a2 2 0 012-2h4a2 2 0 012 2v2M10 11v6M14 11v6" />
                    </svg>
                    Reset Percakapan
                </button>

                <div class="system-badge">
                    <span><span class="status-dot"></span>Gemini AI Online</span>
                    <strong><?= $modelName; ?></strong>
                </div>
            </div>
        </aside>

        <!-- ================= Main Chat Area ================= -->
        <main class="main-chat">
            <!-- Top Bar Header -->
            <header class="chat-header">
                <div class="header-left">
                    <button type="button" class="btn-menu-toggle" id="btnMenuToggle" aria-label="Toggle menu">☰</button>
                    <div class="current-mode-tag">
                        <span class="tag-badge" id="currentModeTag">💪 Workout & Latihan</span>
                    </div>
                </div>
                <div class="header-right">
                    <div class="model-tag">
                        <span>Engine:</span>
                        <strong><?= $modelName; ?></strong>
                    </div>
                </div>
            </header>

            <!-- Message Feed Stream -->
            <div class="chat-messages" id="chatMessages">
                <!-- Pesan akan di-render secara dinamis oleh assets/js/app.js -->
            </div>

            <!-- Chat Input Form -->
            <div class="chat-input-area">
                <form id="chatForm" class="input-container">
                    <button type="button" id="btnAttachPdf" class="btn-attach" title="Upload / Kelola PDF Referensi (RAG)">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M21.44 11.05l-9.19 9.19a6 6 0 01-8.49-8.49l9.19-9.19a4 4 0 015.66 5.66l-9.2 9.19a2 2 0 01-2.83-2.83l8.49-8.48"/>
                        </svg>
                    </button>
                    <textarea
                        id="messageInput"
                        class="chat-textarea"
                        placeholder="Tanyakan program latihan, variasi gerakan, atau jadwal gym..."
                        rows="1"
                        required></textarea>
                    <button type="submit" id="btnSend" class="btn-send" disabled aria-label="Kirim Pesan">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                            <line x1="22" y1="2" x2="11" y2="13"></line>
                            <polygon points="22 2 15 22 11 13 2 9 22 2"></polygon>
                        </svg>
                    </button>
                </form>
                <div class="input-hint">
                    Tekan <strong>Enter</strong> untuk kirim &nbsp;·&nbsp; <strong>Shift + Enter</strong> untuk baris baru &nbsp;·&nbsp; <span id="hintRagStatus" class="hint-rag">📚 RAG Aktif</span>
                </div>
            </div>
        </main>
    </div>

    <!-- Modal RAG Document Manager -->
    <div class="rag-modal-overlay" id="ragModalOverlay">
        <div class="rag-modal">
            <div class="rag-modal-header">
                <div class="rag-modal-title">
                    <span class="rag-modal-icon">📚</span>
                    <div>
                        <h3>Basis Pengetahuan Dokumen (RAG)</h3>
                        <p>Dokumen PDF akan di-embed oleh Gemini untuk dijadikan referensi pintar saat menjawab.</p>
                    </div>
                </div>
                <button type="button" class="rag-modal-close" id="btnCloseRagModal">&times;</button>
            </div>

            <div class="rag-modal-body">
                <!-- Mode Badge Selector -->
                <div class="rag-target-mode">
                    <label>Target Mode:</label>
                    <span class="rag-mode-pill" id="ragModalCurrentMode">💪 Workout & Latihan</span>
                </div>

                <!-- Upload Drag & Drop Zone -->
                <div class="rag-dropzone" id="ragDropzone">
                    <input type="file" id="ragFileInput" accept=".pdf" style="display:none;">
                    <div class="rag-drop-icon">📄</div>
                    <div class="rag-drop-text">
                        <strong>Klik untuk pilih file PDF</strong> atau tarik ke sini
                    </div>
                    <div class="rag-drop-hint">Format PDF (teks asli), maksimal 10 MB</div>
                </div>

                <!-- Upload Progress & Status -->
                <div class="rag-progress-wrap" id="ragProgressWrap" style="display:none;">
                    <div class="rag-progress-bar">
                        <div class="rag-progress-fill" id="ragProgressFill"></div>
                    </div>
                    <div class="rag-progress-text" id="ragProgressText">Mempersiapkan dokumen...</div>
                </div>

                <!-- List of Uploaded Documents -->
                <div class="rag-doc-list-header">
                    <h4>Dokumen Referensi Terdaftar</h4>
                    <span class="rag-doc-counter" id="ragDocCounter">0 file</span>
                </div>
                <div class="rag-doc-list" id="ragDocList">
                    <div class="rag-doc-empty">Belum ada dokumen PDF terdaftar untuk mode ini.</div>
                </div>
            </div>

            <div class="rag-modal-footer">
                <button type="button" class="btn-secondary" id="btnCloseRagModalBtn">Tutup</button>
            </div>
        </div>
    </div>

    <!-- Toast Notifikasi Error -->
    <div class="toast-error" id="toastError"></div>

    <!-- Skrip Frontend -->
    <script src="assets/js/app.js"></script>
</body>

</html>

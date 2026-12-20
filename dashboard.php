<?php
// Kode di bawah digunakan untuk mengirimkan header HTTP keamanan ke browser sebelum konten HTML dirender
header("X-Frame-Options: DENY");
header("X-Content-Type-Options: nosniff");
header("X-XSS-Protection: 1; mode=block");
header("Referrer-Policy: strict-origin-when-cross-origin");

// Kode di bawah digunakan untuk memuat helper koneksi database MongoDB dan fungsi utilitas sistem
require_once 'koneksi_mongodb.php';
require_once 'functions.php';

// Kode di bawah digunakan untuk memulai session jika belum berjalan
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Kode di bawah digunakan untuk memeriksa status login; jika belum login, dialihkan ke login.php
if(!isset($_SESSION['login_rifqy'])){
    header("Location: login.php");
    exit;
}

// Kode di bawah digunakan untuk menyimpan nama pengguna aktif dan mengecek apakah role-nya adalah Boss
$nama_user = $_SESSION['login_rifqy'];
$is_boss = isset($_SESSION['login_rifqy']) && $_SESSION['login_rifqy'] === 'Boss';

// Kode di bawah digunakan untuk memproses aksi CRUD jadwal kapal (tambah, edit, hapus event) khusus untuk Boss
if ($is_boss && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = is_scalar($_POST['action'] ?? null) ? (string)$_POST['action'] : '';

    // Memverifikasi token CSRF demi keamanan request form
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $_SESSION['error'] = 'Sesi keamanan tidak valid. Silakan muat ulang halaman.';
        header("Location: dashboard.php");
        exit;
    }

    // Penanganan aksi penambahan atau pengubahan event jadwal manifest
    if ($action === 'add_event' || $action === 'edit_event') {
        $id = $action === 'edit_event' ? ($_POST['event_id'] ?? null) : null;
        $kapal = sanitize_string($_POST['kapal'] ?? '', 100);
        $tanggal = is_scalar($_POST['tanggal'] ?? null) ? trim((string)$_POST['tanggal']) : '';
        $tujuan = sanitize_string($_POST['tujuan'] ?? '', 150);
        $jenis = sanitize_string($_POST['jenis'] ?? '', 20);
        $nopol = sanitize_string($_POST['nopol'] ?? '', 20);
        $jam = is_scalar($_POST['jam'] ?? null) ? trim((string)$_POST['jam']) : '';

        // Memvalidasi kelengkapan data form event jadwal
        $errors = [];
        if ($action === 'edit_event' && !is_valid_object_id($id)) $errors[] = "ID jadwal tidak valid";
        if ($kapal === '' || $kapal === false) $errors[] = "Nama kapal harus diisi";
        if ($tanggal === '' || !validate_date($tanggal)) $errors[] = "Format tanggal tidak valid";
        if ($tujuan === '' || $tujuan === false) $errors[] = "Tujuan harus diisi";
        if ($jenis === '' || $jenis === false) $errors[] = "Jenis kendaraan harus diisi";
        if ($nopol === '' || $nopol === false) $errors[] = "Nomor polisi harus diisi";
        if ($jam === '' || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $jam)) $errors[] = "Jam berangkat harus diisi dengan format yang valid";

        if (empty($errors)) {
            $data = [
                "kapal" => $kapal,
                "tanggal" => $tanggal,
                "tujuan" => $tujuan,
                "jenis" => $jenis,
                "nopol" => $nopol,
                "jam" => $jam
            ];

            try {
                // Menyimpan event baru ke MongoDB jika aksi add_event
                if ($action === 'add_event') {
                    $data['created_by'] = 'Boss';
                    $result = insertDocument("manifest", $data);
                    $_SESSION['success'] = $result ? 'Jadwal berhasil ditambahkan' : 'Gagal menambahkan jadwal';
                // Memperbarui event jika aksi edit_event
                } else {
                    $existing = findOneDocument("manifest", ['_id' => new MongoDB\BSON\ObjectId($id)]);
                    if (!$existing) {
                        $_SESSION['error'] = 'Jadwal yang akan diedit tidak ditemukan.';
                    } else {
                        $data['created_by'] = $existing->created_by ?? 'Boss';
                        updateDocument("manifest", ['_id' => new MongoDB\BSON\ObjectId($id)], ['$set' => $data]);
                        $_SESSION['success'] = 'Jadwal berhasil diperbarui';
                    }
                }
            } catch (\Throwable $e) {
                error_log("Gagal menyimpan jadwal: " . $e->getMessage());
                $_SESSION['error'] = 'Gagal menyimpan jadwal ke database.';
            }
        } else {
            $_SESSION['error'] = implode('<br>', $errors);
        }

        header("Location: dashboard.php");
        exit;
    }

    // Penanganan aksi penghapusan jadwal manifest (termasuk muatan & pengembalian stok)
    if ($action === 'delete_event') {
        $event_id = $_POST['event_id'] ?? null;
        if (!is_valid_object_id($event_id)) {
            $_SESSION['error'] = 'ID jadwal tidak valid.';
        } else {
            try {
                $existing = findOneDocument("manifest", ['_id' => new MongoDB\BSON\ObjectId($event_id)]);
                if (!$existing) {
                    $_SESSION['error'] = 'Jadwal tidak ditemukan.';
                } else {
                    $deleted = deleteManifestWithItems($event_id);
                    $_SESSION['success'] = $deleted ? 'Jadwal berhasil dihapus' : 'Gagal menghapus jadwal';
                }
            } catch (\Throwable $e) {
                error_log("Gagal menghapus jadwal: " . $e->getMessage());
                $_SESSION['error'] = 'Gagal menghapus jadwal.';
            }
        }
        header("Location: dashboard.php");
        exit;
    }
}

// Kode di bawah digunakan untuk menghitung total seluruh manifest di dalam database
$total_manifest = countDocuments("manifest", []);

// Kode di bawah digunakan untuk mengambil 3 riwayat manifest paling baru untuk ditampilkan di panel ringkasan
$riwayat_terbaru = findDocuments("manifest", [], ['sort' => ['_id' => -1], 'limit' => 3]);

// Kode di bawah digunakan untuk mengambil semua dokumen manifest untuk diolah ke statistik chart & kalender
$semua_manifest = findDocuments("manifest", []);

$stats_data = [];
$jadwal_manifest = [];

// Melakukan looping untuk mengelompokkan jumlah manifest per bulan (data untuk grafik Chart.js)
foreach ($semua_manifest as $m) {
    $m_arr = (array)$m;
    $tgl_manifest = (string)($m_arr['tanggal'] ?? '');
    if (validate_date($tgl_manifest)) {
        $month = substr($tgl_manifest, 0, 7); // format YYYY-MM
        $stats_data[$month] = ($stats_data[$month] ?? 0) + 1;
    }
    // Menyaring jadwal yang dibuat oleh Boss untuk ditampilkan di FullCalendar
    if (($m_arr['created_by'] ?? '') === 'Boss') {
        $jadwal_manifest[] = $m;
    }
}
ksort($stats_data); // Mengurutkan data bulan secara kronologis
// Mengubah label bulan YYYY-MM menjadi format Indonesia singkat, misal "Nov 2026"
$bulan_singkat = [1 => 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
$chart_label_list = [];
foreach (array_keys($stats_data) as $ym) {
    $parts = explode('-', (string)$ym);
    $bulan_idx = isset($parts[1]) ? (int)$parts[1] : 0;
    $chart_label_list[] = isset($bulan_singkat[$bulan_idx]) ? ($bulan_singkat[$bulan_idx] . ' ' . $parts[0]) : (string)$ym;
}
$chart_labels = json_encode($chart_label_list, JSON_UNESCAPED_UNICODE);
$chart_values = json_encode(array_values($stats_data));

// Kode di bawah digunakan untuk memuat data opsi pilihan kapal, jenis kendaraan, dan nopol untuk modal form
$master_kapal = findDocuments("master_kapal", []);
$kapals = [];
foreach($master_kapal as $k) $kapals[] = $k->nama;
if(empty($kapals)) $kapals = ['KM. DHARMA FERRY II', 'KM. DHARMA FERRY III'];

$master_jenis = findDocuments("master_jenis", []);
$jeniss = [];
foreach($master_jenis as $j) $jeniss[] = $j->kode;
if(empty($jeniss)) $jeniss = ['TB', 'TS'];

$master_nopol = findDocuments("master_nopol", []);
$nopols = [];
foreach($master_nopol as $n) $nopols[] = $n->nopol;
if(empty($nopols)) $nopols = ['H 8454 QQ', 'H 1316 PH', 'H 1370 TA', 'H 8470 QQ', 'H 9773 BQ', 'H 8211 BA', 'AA 8519 OF', 'BA 9937 FU'];

// Kode di bawah melakukan agregasi jumlah item muatan per manifest dalam satu kali query (efisien, anti-lag)
$muatan_counts_map = [];
try {
    $muatan_aggr = aggregate("muatan", [
        ['$group' => ['_id' => '$id_manifest', 'count' => ['$sum' => 1]]]
    ]);
    foreach ($muatan_aggr as $row) {
        if (isset($row->_id)) {
            $muatan_counts_map[(string)$row->_id] = (int)$row->count;
        }
    }
} catch (\Throwable $e) {
    error_log("Gagal aggregate muatan count: " . $e->getMessage());
}

// Kode di bawah digunakan untuk menyusun array event untuk dirender oleh FullCalendar
$events = [];
$tz = new DateTimeZone('Asia/Jakarta');

foreach ($jadwal_manifest as $m) {
    $m_arr = (array)$m;
    $tgl = trim($m_arr['tanggal'] ?? '');
    $jam = trim($m_arr['jam'] ?? '');

    if ($tgl !== '' && $jam !== '') {
        $dt = null;
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $tgl)) {
            $dt = DateTime::createFromFormat('Y-m-d H:i', $tgl . ' ' . $jam, $tz) ?: null;
            if (!$dt) {
                $dt = DateTime::createFromFormat('Y-m-d H:i:s', $tgl . ' ' . $jam, $tz) ?: null;
            }
        }

        if (!$dt) {
            try {
                $dt = new DateTime($tgl . ' ' . $jam, $tz);
            } catch (\Throwable $e) {
                $dt = new DateTime('now', $tz);
            }
        }

        $start = $dt->format('c'); // Format ISO8601 dengan offset waktu
        $end_dt = clone $dt;
        $end_dt->add(new DateInterval('PT1H'));
        if ($end_dt->format('Y-m-d') !== $dt->format('Y-m-d')) {
            $end_dt = clone $dt;
            $end_dt->setTime(23, 59, 59);
        }
        $end = $end_dt->format('c');
        $id = (string)$m_arr['_id'];
        // Penentuan warna event kalender: Hijau jika status Selesai atau sudah ada muatan, Merah jika belum ada muatan
        $muatan_count = $muatan_counts_map[$id] ?? 0;
        $is_selesai = (isset($m_arr['status']) && $m_arr['status'] === 'Selesai') || $muatan_count > 0;
        $status = $is_selesai ? 'Selesai' : 'Menunggu';
        $color = $is_selesai ? '#10b981' : '#ef4444';
        $full_title = 'Manifest ' . ($m_arr['kapal'] ?? '') . ' - ' . ($m_arr['nopol'] ?? '');
        $description = 'Kapal: ' . ($m_arr['kapal'] ?? '') . '\nTujuan: ' . ($m_arr['tujuan'] ?? '') . '\nTanggal: ' . $tgl . '\nJam: ' . $jam . '\nNopol: ' . ($m_arr['nopol'] ?? '') . '\nStatus: ' . $status . '\nMuatan: ' . $muatan_count . ' item';
        $events[] = [
            'title' => $full_title,
            'start' => $start,
            'end' => $end,
            'allDay' => false,
            'id' => $id,
            'color' => $color,
            'extendedProps' => [
                'description' => $description,
                'kapal' => $m_arr['kapal'] ?? '',
                'tujuan' => $m_arr['tujuan'] ?? '',
                'jenis' => $m_arr['jenis'] ?? '',
                'nopol' => $m_arr['nopol'] ?? '',
                'jam' => $jam,
                'tanggal' => $tgl,
                'status' => $status,
                'muatan_count' => $muatan_count
            ]
        ];
    }
}
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard - CV. MANUNGGAL</title>
    <link rel="stylesheet" href="style.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <link href='https://cdn.jsdelivr.net/npm/fullcalendar@6.1.10/index.global.min.css' rel='stylesheet' />
    <script src='https://cdn.jsdelivr.net/npm/fullcalendar@6.1.10/index.global.min.js'></script>
    <style>
        /* ====================================================
           PREMIUM FULLCALENDAR MODERN DESIGN SYSTEM
           ==================================================== */
        #calendar {
            background: transparent !important;
            border-radius: 0 !important;
            box-shadow: none !important;
            padding: 0 !important;
            margin-top: 10px !important;
            width: 100% !important;
        }

        /* Toolbar Layout */
        .fc.fc-theme-standard .fc-toolbar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            margin-bottom: 16px;
            flex-wrap: wrap;
        }

        .fc .fc-toolbar-title {            font-size: 17px !important;
            font-weight: 800 !important;
            color: #0f172a !important;
            letter-spacing: -0.2px;
        }

        /* Segmented Button Groups */
        .fc .fc-button-group {
            display: inline-flex !important;
            background: #f9f3f1ff !important;
            border-radius: 10px !important;
            padding: 3px !important;
            gap: 3px !important;
            border: 1px solid #e2e8f0 !important;
        }

        .fc .fc-button {
            background: transparent !important;
            border: none !important;
            color: #694c47ff !important;
            font-weight: 700 !important;
            font-size: 13px !important;
            padding: 6px 14px !important;
            border-radius: 8px !important;
            box-shadow: none !important;
            transition: all 0.2s ease !important;
            cursor: pointer !important;
            line-height: 1.4 !important;
            min-height: 36px !important;
            display: inline-flex !important;
            align-items: center !important;
            justify-content: center !important;
        }

        .fc .fc-button:hover {
            color: var(--primary-blue) !important;
            background: rgba(10, 77, 191, 0.08) !important;
        }

        /* Active Segment Tab */
        .fc .fc-button.fc-button-active {
            background: #ffffff !important;
            color: var(--primary-blue) !important;
            box-shadow: 0 2px 6px rgba(0, 0, 0, 0.08) !important;
        }

        /* Today Button */
        .fc .fc-today-button {
            background: #e0f2fe !important;
            color: #0369a1 !important;
            border-radius: 8px !important;
            font-weight: 700 !important;
            padding: 6px 14px !important;
            border: none !important;
        }
        .fc .fc-today-button:disabled {
            opacity: 0.5 !important;
        }

        /* Table & Grid Styling */
        .fc-theme-standard th, 
        .fc-theme-standard td {
            border-color: #f9f1f1ff !important;
        }

        .fc .fc-col-header-cell {
            background: #fcf8f8ff !important;
            padding: 8px 4px !important;
            border-color: #e2e8f0 !important;
        }

        .fc .fc-col-header-cell-cushion {
            font-size: 12px !important;
            font-weight: 700 !important;
            color: #475569 !important;
            text-decoration: none !important;
        }

        .fc-daygrid-day-number {
            font-size: 12px !important;
            font-weight: 700 !important;
            color: #334155 !important;
            padding: 4px 6px !important;
            text-decoration: none !important;
        }

        .fc .fc-day-today {
            background: rgba(10, 77, 191, 0.04) !important;
        }

        .fc .fc-day-today .fc-daygrid-day-number {
            background: var(--primary-blue) !important;
            color: #ffffff !important;
            border-radius: 50% !important;
            width: 22px !important;
            height: 22px !important;
            display: inline-flex !important;
            align-items: center !important;
            justify-content: center !important;
            margin: 2px !important;
        }

        /* Grid Event Pill Styling */
        .fc-daygrid-event {
            background: transparent !important;
            border: none !important;
            padding: 0 !important;
            margin: 2px 1px !important;
            box-shadow: none !important;
        }

        .fc-custom-grid-pill {
            display: flex;
            align-items: center;
            gap: 4px;
            padding: 3px 6px;
            border-radius: 6px;
            font-size: 11px;
            font-weight: 700;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            width: 100%;
            box-sizing: border-box;
            transition: transform 0.15s ease;
        }
        .fc-custom-grid-pill.status-selesai {
            background: #ecfdf5;
            color: #065f46;
            border: 1px solid #a7f3d0;
        }
        .fc-custom-grid-pill.status-menunggu {
            background: #fef2f2;
            color: #b91c1c;
            border: 1px solid #fecaca;
        }
        .fc-custom-grid-pill:active {
            transform: scale(0.96);
        }
        .fc-grid-time {
            font-size: 10px;
            font-weight: 800;
            opacity: 0.85;
            flex-shrink: 0;
        }
        .fc-grid-title {
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }

        /* List View (Agenda Cards) Styling */
        .fc-theme-standard .fc-list {
            border: 1px solid #e2e8f0 !important;
            border-radius: 12px !important;
            overflow: hidden !important;
            background: #f8fafc !important;
        }

        .fc-list-empty {
            background: #ffffff !important;
            padding: 30px 20px !important;
            color: #64748b !important;
            font-size: 14px !important;
            text-align: center !important;
            font-weight: 500 !important;
        }

        .fc-list-day-cushion {
            background: #e2e8f0 !important;
            padding: 10px 14px !important;
        }

        .fc-list-day-text {
            font-weight: 800 !important;
            color: #1e293b !important;
            font-size: 13px !important;
            text-decoration: none !important;
        }

        .fc-list-day-side-text {
            font-weight: 600 !important;
            color: #64748b !important;
            font-size: 12px !important;
        }

        .fc-list-event {
            background: #ffffff !important;
            transition: all 0.2s ease !important;
            cursor: pointer !important;
        }

        .fc-list-event:hover, .fc-list-event:active {
            background: #f0f7ff !important;
        }

        .fc-list-event td {
            border-color: #f1f5f9 !important;
            padding: 8px 10px !important;
            vertical-align: middle !important;
        }

        .fc-list-event-time {
            display: none !important;
        }

        .fc-list-event-graphic {
            display: none !important;
        }

        .fc-list-event-title {
            padding: 6px 8px !important;
        }

        /* Custom Card for List View */
        .fc-event-card-mobile {
            display: flex;
            flex-direction: column;
            gap: 8px;
            background: #ffffff;
            border-radius: 10px;
            padding: 12px 14px;
            box-shadow: 0 1px 4px rgba(0, 0, 0, 0.04);
            border: 1px solid #f1f5f9;
            cursor: pointer;
        }

        .fc-event-card-mobile.status-selesai {
            border-left: 4px solid #10b981;
        }

        .fc-event-card-mobile.status-menunggu {
            border-left: 4px solid #ef4444;
        }

        .fc-event-top {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
        }

        .fc-ship-name {
            font-size: 14px;
            font-weight: 800;
            color: #1e293b;
            letter-spacing: -0.2px;
        }

        .fc-status-pill {
            font-size: 11px;
            font-weight: 700;
            padding: 3px 8px;
            border-radius: 20px;
            white-space: nowrap;
        }

        .fc-status-pill.status-selesai {
            background: #dcfce7;
            color: #15803d;
            border: 1px solid #bbf7d0;
        }

        .fc-status-pill.status-menunggu {
            background: #fee2e2;
            color: #b91c1c;
            border: 1px solid #fecaca;
        }

        .fc-event-details {
            display: flex;
            align-items: center;
            gap: 6px;
            flex-wrap: wrap;
        }

        .fc-tag-badge {
            background: #f1f5f9;
            color: #475569;
            font-size: 12px;
            font-weight: 600;
            padding: 3px 8px;
            border-radius: 6px;
            border: 1px solid #e2e8f0;
        }

        .fc-tag-badge.count-tag {
            background: #e0f2fe;
            color: #0369a1;
            border-color: #bae6fd;
            font-weight: 700;
        }

        /* Mobile Adjustments for Calendar Toolbar */
        @media (max-width: 640px) {
            .fc.fc-theme-standard .fc-toolbar {
                flex-direction: column !important;
                align-items: stretch !important;
                gap: 10px !important;
                margin-bottom: 12px !important;
            }

            .fc-toolbar-chunk:first-child {
                display: flex !important;
                justify-content: space-between !important;
                align-items: center !important;
                width: 100% !important;
            }

            .fc-toolbar-title {
                font-size: 16px !important;
                text-align: center !important;
            }

            /* View Segment Bar Full Width on Mobile */
            .fc-toolbar-chunk:last-child {
                width: 100% !important;
            }

            .fc-toolbar-chunk:last-child .fc-button-group {
                width: 100% !important;
                display: flex !important;
            }

            .fc-toolbar-chunk:last-child .fc-button {
                flex: 1 !important;
                text-align: center !important;
                min-height: 42px !important;
                font-size: 13px !important;
                font-weight: 700 !important;
            }
        }
    </style>
    <style>

         .main-content h1 { 
             margin: 0 0 5px 0; 
             color: var(--text-color); 
             font-size: 24px;
         }
         .main-content p.subtitle { 
             color: var(--gray); 
             font-size: 14px; 
             margin: 0 0 20px 0;
         }
         
         .dashboard-grid {
            display: grid; 
            grid-template-columns: repeat(2, minmax(0, 1fr)); 
            gap: 20px; 
            align-items: stretch;
        }
        .left-panel, .right-panel { 
            min-width: 0; 
            display: flex;
            flex-direction: column;
            gap: 20px;
        }
        .left-panel .card:first-child,
        .left-panel .card:last-child {
            flex: 1;
            display: flex;
            flex-direction: column;
            min-height: 0;
        }
        .left-panel .card:first-child .chart-container,
        .left-panel .card:last-child .history-list {
            flex: 1;
            display: flex;
            flex-direction: column;
            min-height: 0;
        }
        .left-panel .card:last-child .history-list {
            overflow-y: auto;
            max-height: none;
        }
        .right-panel .card {
            flex: 1;
            display: flex;
            flex-direction: column;
            min-height: 0;
        }
        .right-panel .card #calendar {
            flex: 1;
            min-height: 0;
        }
        
        @media (max-width: 768px) {
            .dashboard-grid { grid-template-columns: 1fr; }
            .left-panel, .right-panel {
                flex-direction: column;
            }
            .left-panel .card:first-child,
            .left-panel .card:last-child,
            .right-panel .card {
                flex: none;
                min-height: auto;
                padding: 15px !important;
            }
            .left-panel .card:first-child .chart-container,
            .left-panel .card:last-child .history-list,
            .right-panel .card #calendar {
                flex: none;
                height: auto;
                min-height: 0;
            }
            .chart-container {
                height: auto !important;
                max-height: none !important;
                min-height: 180px;
                width: 100%;
                overflow: hidden;
            }
            .chart-container canvas {
                width: 100% !important;
                height: auto !important;
            }
            #calendar {
                height: auto !important;
                max-height: none !important;
                min-height: 300px;
                width: 100%;
                overflow: hidden;
            }
            .history-list {
                max-height: 200px;
                overflow-y: auto;
                padding-right: 4px;
                display: flex;
                flex-direction: column;
            }
            .history-item {
                padding: 10px 12px;
                margin-bottom: 8px;
                font-size: 14px;
                flex-wrap: wrap;
                display: flex;
                flex-direction: column;
            }
            .history-item-details strong { font-size: 14px; }
            .history-item-details span { font-size: 12px; }
            .history-item a {
                font-size: 11px;
                margin-top: 4px;
                width: 100%;
                text-align: right;
            }
            .view-all-link {
                font-size: 12px;
                margin-top: 8px;
            }
        }

        /* Tablet: batasi grafik & kalender + rapikan riwayat */
        @media (min-width: 769px) and (max-width: 1024px) {
            .chart-container {
                height: 260px !important;
                max-height: 300px !important;
            }
            #calendar {
                height: 450px !important;
                max-height: 500px !important;
            }
            .history-list {
                max-height: 220px;
                overflow-y: auto;
            }
            .left-panel {
                gap: 15px;
            }
        }
         .card { 
             background: var(--white); 
             padding: 20px; 
             border-radius: 12px; 
             box-shadow: 0 4px 15px rgba(0,0,0,0.05); 
              border-top: 4px solid var(--primary-blue);
              height: auto;
          }

          @media (max-width: 768px) {
              .card {
                  height: auto !important;
                  padding: 15px !important;
              }
              .chart-container, #calendar {
                  min-height: 200px;
                  height: auto;
              }
              .chart-container canvas {
                  height: auto !important;
              }
          }
         .card h3 { 
             margin: 0 0 15px 0; 
             color: #555; 
             font-size: 16px;
             padding-bottom: 10px;
             border-bottom: 1px solid var(--border-color);
         }
         
        .chart-container {
            position: relative;
            flex: 1;
            min-height: 0;
            width: 100%;
        }
         
         .history-list { 
             list-style: none; 
             padding: 0; 
             margin: 0; 
         }
         .history-item { 
             background: var(--light-blue); 
             padding: 12px 15px; 
             margin-bottom: 10px; 
             border-radius: 8px; 
             border-left: 4px solid var(--hover-blue); 
             display: flex; 
             justify-content: space-between; 
             align-items: center;
         }
         .history-item-details strong { 
             display: block; 
             color: var(--text-color); 
             font-size: 14px;
             margin-bottom: 4px;
         }
         .history-item-details span { 
             color: var(--gray); 
             font-size: 12px; 
         }
         .history-item a { 
             color: var(--primary-blue); 
             text-decoration: none; 
             font-size: 12px; 
             font-weight: bold;
             white-space: nowrap;
         }
         .history-item a:hover {
             text-decoration: underline;
         }
         .view-all-link {
             display: block;
             margin-top: 12px;
             color: #0a4dbf; 
             text-decoration: none; 
             font-size: 13px; 
             font-weight: bold;
             text-align: right;
         }
          .view-all-link:hover {
              text-decoration: underline;
          }

          /* Tombol tambah jadwal pada toolbar FullCalendar (Boss) */
          .fc .fc-addEvent-button {
              background: linear-gradient(135deg, var(--primary-blue), #1e88e5) !important;
              color: #ffffff !important;
              border: none !important;
              border-radius: 8px !important;
              font-weight: 700 !important;
              font-size: 13px !important;
              padding: 0 14px !important;
              min-height: 36px !important;
              margin-left: 8px !important;
              box-shadow: 0 4px 12px rgba(10, 77, 191, 0.25) !important;
              transition: transform 0.15s ease, box-shadow 0.15s ease !important;
          }
          .fc .fc-addEvent-button:hover {
              background: linear-gradient(135deg, #003b8e, var(--primary-blue)) !important;
              color: #ffffff !important;
              transform: translateY(-1px);
              box-shadow: 0 6px 16px rgba(10, 77, 191, 0.32) !important;
          }

          @media (max-width: 640px) {
              .fc-toolbar-chunk:last-child {
                  display: flex !important;
                  flex-wrap: wrap !important;
                  gap: 8px !important;
              }
              .fc-toolbar-chunk:last-child .fc-button-group {
                  flex: 1 1 100% !important;
              }
              .fc .fc-addEvent-button {
                  flex: 1 1 100% !important;
                  width: 100% !important;
                  margin-left: 0 !important;
                  min-height: 42px !important;
              }
          }
    </style>
</head>
<body>

<div class="layout-wrapper">
    <?php include 'sidebar.php'; ?>
    <div class="main-content">
        <?php include 'top_nav.php'; ?>

        <div class="content-wrapper">
            <?php
            // Menampilkan popup sukses via JS dan alert error yang aman dari XSS
            if (isset($_SESSION['success'])) {
                $successMsg = (string)$_SESSION['success'];
                echo '<script>window.__pendingSuccess = ' . json_encode($successMsg, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) . ';</script>';
                unset($_SESSION['success']);
            }
            if (isset($_SESSION['error'])) {
                echo '<div class="alert alert-danger" role="alert">' . format_flash($_SESSION['error']) . '</div>';
                unset($_SESSION['error']);
            }
            ?>
            <h1>Halo, <?= e($nama_user) ?>! 👋</h1>
            <p class="subtitle">Selamat datang di Pusat Kontrol Sistem Manifest Cargo.</p>

            <div class="dashboard-grid">
                <div class="left-panel">
                    <div class="card">
                        <h3>📊 Statistik Manifest Bulanan</h3>
                        <div class="chart-container">
                            <canvas id="myChart"></canvas>
                        </div>
                    </div>

                    <div class="card">
                        <h3>📜 Riwayat Terakhir</h3>
                        <ul class="history-list">
                            <?php if(count($riwayat_terbaru) > 0): ?>
                                <?php foreach($riwayat_terbaru as $row_obj):
                                    $row = (array)$row_obj;
                                    $row_id = (string)($row['_id'] ?? '');
                                ?>
                                    <li class="history-item">
                                        <div class="history-item-details">
                                            <strong><?= e($row['kapal'] ?? '') ?> (<?= e($row['tujuan'] ?? '') ?>)</strong>
                                            <span><?= e(tgl_indo($row['tanggal'] ?? '')) ?> | Nopol: <?= e($row['nopol'] ?? '') ?></span>
                                        </div>
                                        <?php if ($row_id !== ''): ?>
                                        <a href="preview_manifest_lama.php?id=<?= e($row_id) ?>">Lihat Detail →</a>
                                        <?php endif; ?>
                                    </li>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <p style="color: #888; font-size: 14px;">Belum ada riwayat manifest.</p>
                            <?php endif; ?>
                        </ul>
                        <a href="data.php" class="view-all-link">Lihat Semua Riwayat →</a>
                    </div>
                </div>

                <div class="right-panel">
                    <div class="card">
                        <h3>📅 Jadwal Manifest</h3>
                        <div id='calendar'></div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Add Event Modal (Boss only) -->
<?php if($is_boss): ?>
<div id="add_modal" class="modal-overlay" style="display: none;" role="dialog" aria-modal="true" aria-labelledby="add_modal_title">
    <div class="modal">
        <div class="modal-header">
            <h4 id="add_modal_title">➕ Tambah Jadwal Manifest</h4>
            <button type="button" class="modal-close-x" onclick="closeAddModal()" aria-label="Tutup modal">✕</button>
        </div>
        <div class="modal-body">
            <form id="add_event_form" method="POST" action="api_event.php">
                <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                <input type="hidden" name="action" value="add_event">
                <input type="hidden" name="tanggal" id="add_tanggal">

                <div class="form-group">
                    <label for="add_tanggal_display">Tanggal</label>
                    <input type="text" id="add_tanggal_display" class="form-control" readonly style="background:#f0f4f8; color:#333; font-weight:500;">
                </div>

                <div class="form-group">
                    <label for="add_kapal">Nama Kapal</label>
                    <select name="kapal" id="add_kapal" class="form-control" required>
                        <?php foreach($kapals as $k): ?>
                            <option value="<?= e($k) ?>"><?= e($k) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label for="add_tujuan">Tujuan</label>
                    <input type="text" name="tujuan" id="add_tujuan" class="form-control" maxlength="150" value="Semarang - Ketapang" required>
                </div>

                <div class="form-group">
                    <label for="add_jenis">Jenis Kendaraan</label>
                    <select name="jenis" id="add_jenis" class="form-control" required>
                        <?php foreach($jeniss as $j): ?>
                            <option value="<?= e($j) ?>"><?= e($j) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label for="add_nopol">Nomor Polisi</label>
                    <select name="nopol" id="add_nopol" class="form-control" required>
                        <?php foreach($nopols as $n): ?>
                            <option value="<?= e($n) ?>"><?= e($n) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label for="add_jam">Jam Berangkat</label>
                    <input type="time" name="jam" id="add_jam" class="form-control" required>
                </div>

                <div class="modal-actions">
                    <button type="submit" class="btn-modal-submit">Simpan Jadwal</button>
                    <button type="button" class="modal-close-btn" onclick="closeAddModal()">Batal</button>
                </div>
                <div id="add_form_message" role="alert" aria-live="polite" style="margin-top: 10px; font-size: 13px;"></div>
            </form>
        </div>
    </div>
</div>

<!-- Edit Event Modal (Boss only) -->
<div id="edit_modal" class="modal-overlay" style="display: none;" role="dialog" aria-modal="true" aria-labelledby="edit_modal_title">
    <div class="modal">
        <div class="modal-header">
            <h4 id="edit_modal_title">✏️ Edit Jadwal Manifest</h4>
            <button type="button" class="modal-close-x" onclick="closeEditModal()" aria-label="Tutup modal">✕</button>
        </div>
        <div class="modal-body">
            <form id="edit_event_form" method="POST" action="api_event.php">
                <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                <input type="hidden" name="action" value="edit_event">
                <input type="hidden" name="event_id" id="edit_event_id">

                <div class="form-group">
                    <label for="edit_tanggal">Tanggal Keberangkatan</label>
                    <input type="date" name="tanggal" id="edit_tanggal" class="form-control" required>
                    <input type="text" id="edit_tanggal_display" class="form-control" readonly style="margin-top:6px; background:#f0f4f8; color:#333; font-weight:500; font-size:14px;" placeholder="Tanggal akan ditampilkan di sini">
                </div>

                <div class="form-group">
                    <label for="edit_kapal">Nama Kapal</label>
                    <select name="kapal" id="edit_kapal" class="form-control" required>
                        <?php foreach($kapals as $k): ?>
                            <option value="<?= e($k) ?>"><?= e($k) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label for="edit_tujuan">Tujuan</label>
                    <input type="text" name="tujuan" id="edit_tujuan" class="form-control" maxlength="150" required>
                </div>

                <div class="form-group">
                    <label for="edit_jenis">Jenis Kendaraan</label>
                    <select name="jenis" id="edit_jenis" class="form-control" required>
                        <?php foreach($jeniss as $j): ?>
                            <option value="<?= e($j) ?>"><?= e($j) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label for="edit_nopol">Nomor Polisi</label>
                    <select name="nopol" id="edit_nopol" class="form-control" required>
                        <?php foreach($nopols as $n): ?>
                            <option value="<?= e($n) ?>"><?= e($n) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label for="edit_jam">Jam Berangkat</label>
                    <input type="time" name="jam" id="edit_jam" class="form-control" required>
                </div>

                <div class="modal-actions">
                    <button type="submit" class="btn-modal-submit">Update</button>
                    <button type="button" class="btn btn-danger" style="flex:1;" onclick="deleteEvent()">Hapus</button>
                    <button type="button" class="modal-close-btn" onclick="closeEditModal()">Batal</button>
                </div>
                <div id="edit_form_message" role="alert" aria-live="polite" style="margin-top: 10px; font-size: 13px;"></div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<script>
(function () {
    'use strict';

    var isBoss = <?= $is_boss ? 'true' : 'false' ?>;

    // Helper: format tanggal YYYY-MM-DD menjadi format Indonesia (contoh: 23 Mei 2026)
    function formatTanggalIndo(dateStr) {
        if (!dateStr || typeof dateStr !== 'string') return '';
        var parts = dateStr.split('-');
        if (parts.length !== 3) return dateStr;
        var y = parseInt(parts[0], 10), m = parseInt(parts[1], 10), d = parseInt(parts[2], 10);
        if (!y || !m || !d) return dateStr;
        var dt = new Date(y, m - 1, d);
        if (isNaN(dt.getTime())) return dateStr;
        return dt.toLocaleDateString('id-ID', { day: 'numeric', month: 'long', year: 'numeric' });
    }

    // Mengambil tanggal hari ini sesuai waktu lokal (bukan UTC)
    function todayLocalStr() {
        var n = new Date();
        return n.getFullYear() + '-' + String(n.getMonth() + 1).padStart(2, '0') + '-' + String(n.getDate()).padStart(2, '0');
    }

    // Helper: escape HTML untuk konten kalender
    function escapeHtml(str) {
        if (str === null || str === undefined) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    // Helper: set nilai select, tambahkan opsi baru jika belum ada
    function fillSelect(sel, val) {
        if (!sel || !val) return;
        val = String(val);
        for (var i = 0; i < sel.options.length; i++) {
            if (String(sel.options[i].value) === val) {
                sel.value = val;
                return;
            }
        }
        var opt = document.createElement('option');
        opt.value = val;
        opt.textContent = val;
        sel.appendChild(opt);
        sel.value = val;
    }

    // ====================================================
    // CHART.JS INITIALIZATION
    // ====================================================
    var ctx = document.getElementById('myChart');
    if (ctx) {
        var chartLabels = <?= $chart_labels ?: '[]' ?>;
        var chartValues = <?= $chart_values ?: '[]' ?>;
        if (chartLabels.length > 0 && chartValues.length > 0 && typeof Chart !== 'undefined') {
            new Chart(ctx, {
                type: 'bar',
                data: {
                    labels: chartLabels,
                    datasets: [{
                        label: 'Jumlah Manifest',
                        data: chartValues,
                        backgroundColor: 'rgba(10, 77, 191, 0.2)',
                        borderColor: 'rgba(10, 77, 191, 1)',
                        borderWidth: 2,
                        borderRadius: 5
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    scales: { y: { beginAtZero: true, ticks: { stepSize: 1 } } },
                    plugins: { legend: { display: false } }
                }
            });
        } else {
            var chartEmpty = document.createElement('p');
            chartEmpty.style.cssText = 'color:#888;font-size:14px;text-align:center;padding:40px;';
            chartEmpty.textContent = (chartLabels.length === 0)
                ? 'Belum ada data statistik manifest.'
                : 'Grafik tidak dapat dimuat saat ini.';
            if (ctx.parentNode) {
                ctx.parentNode.innerHTML = '';
                ctx.parentNode.appendChild(chartEmpty);
            }
        }
    }

    // ====================================================
    // MODAL HELPERS
    // ====================================================
    function anyModalOpen() {
        return Array.prototype.some.call(document.querySelectorAll('.modal-overlay'), function (m) {
            return m.style.display === 'flex';
        });
    }

    function setBodyModalState() {
        document.body.style.overflow = anyModalOpen() ? 'hidden' : '';
    }

    function showModal(modal) {
        if (!modal) return;
        document.querySelectorAll('.modal-overlay').forEach(function (m) {
            if (m !== modal) m.style.display = 'none';
        });
        modal.style.display = 'flex';
        setBodyModalState();
        var focusTarget = modal.querySelector('input:not([type="hidden"]):not([readonly]), select, textarea');
        if (focusTarget) {
            setTimeout(function () { try { focusTarget.focus(); } catch (e) {} }, 60);
        }
    }

    function hideModal(modal) {
        if (!modal) return;
        modal.style.display = 'none';
        setBodyModalState();
    }

    window.openAddModal = function (dateStr) {
        var modal = document.getElementById('add_modal');
        var form = document.getElementById('add_event_form');
        if (!modal || !form) return;
        form.reset();
        var d = dateStr || todayLocalStr();
        var hiddenTgl = document.getElementById('add_tanggal');
        var displayTgl = document.getElementById('add_tanggal_display');
        if (hiddenTgl) hiddenTgl.value = d;
        if (displayTgl) displayTgl.value = formatTanggalIndo(d);
        var msg = document.getElementById('add_form_message');
        if (msg) { msg.textContent = ''; msg.style.whiteSpace = 'pre-line'; }
        showModal(modal);
    };

    window.closeAddModal = function () {
        hideModal(document.getElementById('add_modal'));
    };

    window.closeEditModal = function () {
        hideModal(document.getElementById('edit_modal'));
    };

    function openEditModalForEvent(ev) {
        var modal = document.getElementById('edit_modal');
        if (!modal) return;
        var ext = ev.extendedProps || {};
        var eventId = ev.id || '';
        var eventIdInput = document.getElementById('edit_event_id');
        var tglInput = document.getElementById('edit_tanggal');
        var tglDisplay = document.getElementById('edit_tanggal_display');
        var jamInput = document.getElementById('edit_jam');
        var tujuanInput = document.getElementById('edit_tujuan');
        var msg = document.getElementById('edit_form_message');

        if (eventIdInput) eventIdInput.value = eventId;
        if (msg) { msg.textContent = ''; msg.style.whiteSpace = 'pre-line'; }

        var dateStr = '';
        if (ext.tanggal) {
            dateStr = String(ext.tanggal);
        } else if (ev.start) {
            var sd = ev.start;
            dateStr = sd.getFullYear() + '-' + String(sd.getMonth() + 1).padStart(2, '0') + '-' + String(sd.getDate()).padStart(2, '0');
        }
        if (tglInput) tglInput.value = dateStr;
        if (tglDisplay) tglDisplay.value = formatTanggalIndo(dateStr);
        if (jamInput) jamInput.value = ext.jam || '';
        if (tujuanInput) tujuanInput.value = ext.tujuan || '';
        fillSelect(document.getElementById('edit_kapal'), String(ext.kapal || ''));
        fillSelect(document.getElementById('edit_jenis'), String(ext.jenis || ''));
        fillSelect(document.getElementById('edit_nopol'), String(ext.nopol || ''));

        showModal(modal);

        // Ambil data terbaru dari API agar form edit selalu sinkron
        if (eventId) {
            fetch('api_event.php?id=' + encodeURIComponent(eventId), { credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    if (data && data.success && data.data) {
                        var currentId = document.getElementById('edit_event_id');
                        if (!currentId || currentId.value !== eventId) return;
                        var d = data.data;
                        var tanggalBaru = d.tanggal || dateStr;
                        if (tglInput) tglInput.value = tanggalBaru;
                        if (tglDisplay) tglDisplay.value = formatTanggalIndo(tanggalBaru);
                        if (jamInput) jamInput.value = d.jam || '';
                        if (tujuanInput) tujuanInput.value = d.tujuan || '';
                        fillSelect(document.getElementById('edit_kapal'), d.kapal || ext.kapal || '');
                        fillSelect(document.getElementById('edit_jenis'), d.jenis || ext.jenis || '');
                        fillSelect(document.getElementById('edit_nopol'), d.nopol || ext.nopol || '');
                    }
                })
                .catch(function (err) {
                    console.log('API fetch error (memakai data kalender):', err);
                });
        }
    }

    // Sinkronisasi tampilan tanggal Indonesia saat input tanggal edit diubah
    var editTanggalInput = document.getElementById('edit_tanggal');
    if (editTanggalInput) {
        editTanggalInput.addEventListener('change', function () {
            var disp = document.getElementById('edit_tanggal_display');
            if (disp) disp.value = formatTanggalIndo(this.value);
        });
    }

    // Tutup modal via klik backdrop dan tombol Escape
    document.querySelectorAll('.modal-overlay').forEach(function (overlay) {
        overlay.addEventListener('click', function (e) {
            if (e.target === overlay) hideModal(overlay);
        });
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            ['add_modal', 'edit_modal'].forEach(function (id) {
                var m = document.getElementById(id);
                if (m && m.style.display === 'flex') hideModal(m);
            });
        }
    });

    // ====================================================
    // HAPUS EVENT
    // ====================================================
    window.deleteEvent = function () {
        if (!confirm('Apakah Anda yakin ingin menghapus jadwal ini? Seluruh muatan dan penyesuaian stok akan dihapus.')) return;
        var eventIdInput = document.getElementById('edit_event_id');
        var eventId = eventIdInput ? eventIdInput.value : '';
        var msg = document.getElementById('edit_form_message');
        if (!eventId) {
            if (msg) { msg.style.color = '#dc2626'; msg.textContent = 'ID event tidak ditemukan!'; }
            return;
        }
        var csrfInput = document.querySelector('#edit_event_form input[name="csrf_token"]');
        var csrfToken = csrfInput ? csrfInput.value : '';
        fetch('api_event.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: 'action=delete_event&event_id=' + encodeURIComponent(eventId) + '&csrf_token=' + encodeURIComponent(csrfToken)
        })
            .then(function (r) { return r.json().catch(function () { return {}; }); })
            .then(function (d) {
                if (d && d.success) {
                    hideModal(document.getElementById('edit_modal'));
                    showSuccessPopup('Jadwal berhasil dihapus');
                    setTimeout(function () { location.reload(); }, 1000);
                } else {
                    if (msg) {
                        msg.style.color = '#dc2626';
                        msg.textContent = (d && d.error) ? String(d.error) : 'Gagal menghapus jadwal';
                    }
                }
            })
            .catch(function () {
                if (msg) { msg.style.color = '#dc2626'; msg.textContent = 'Gagal terhubung ke server.'; }
            });
    };

    // ====================================================
    // POPUP SUKSES
    // ====================================================
    function showSuccessPopup(message) {
        var popup = document.createElement('div');
        popup.className = 'success-popup';
        popup.setAttribute('role', 'status');
        var check = document.createElement('span');
        check.className = 'check';
        check.textContent = '✅';
        var text = document.createElement('span');
        text.textContent = String(message || 'Berhasil');
        popup.appendChild(check);
        popup.appendChild(text);
        document.body.appendChild(popup);
        setTimeout(function () {
            if (popup && popup.parentNode) popup.parentNode.removeChild(popup);
        }, 2000);
    }

    if (window.__pendingSuccess) {
        setTimeout(function () {
            showSuccessPopup(window.__pendingSuccess);
        }, 300);
    }

    // ====================================================
    // FULLCALENDAR SETUP
    // ====================================================
    document.addEventListener('DOMContentLoaded', function () {
        var calendarEl = document.getElementById('calendar');
        if (!calendarEl || typeof FullCalendar === 'undefined') return;
        var isMobile = window.innerWidth < 768;
        var toolbarRight = 'dayGridMonth,listMonth' + (isBoss ? ' addEvent' : '');

        var calendar = new FullCalendar.Calendar(calendarEl, {
            initialView: isMobile ? 'listMonth' : 'dayGridMonth',
            buttonText: {
                today: 'Hari Ini',
                month: '📅 Kalender',
                dayGridMonth: '📅 Kalender',
                list: '📋 Agenda',
                listMonth: '📋 Agenda'
            },
            headerToolbar: isMobile ? {
                left: 'prev,next',
                center: 'title',
                right: toolbarRight
            } : {
                left: 'prev,next today',
                center: 'title',
                right: toolbarRight
            },
            customButtons: {
                addEvent: {
                    text: '+ Tambah',
                    click: function () {
                        if (isBoss) window.openAddModal(todayLocalStr());
                    }
                }
            },
            height: 'auto',
            dayMaxEvents: isMobile ? 2 : 4,
            eventTimeFormat: { hour: '2-digit', minute: '2-digit', hour12: false },
            navLinks: false,
            eventContent: function (arg) {
                var ext = arg.event.extendedProps || {};
                var isList = arg.view.type.indexOf('list') !== -1;
                var statusClass = ext.status === 'Selesai' ? 'status-selesai' : 'status-menunggu';
                var statusBadge = ext.status === 'Selesai' ? '✅ Selesai' : '⏳ Menunggu';
                var kapal = ext.kapal || arg.event.title || 'Kapal';
                var jam = ext.jam || (arg.timeText ? arg.timeText : '');
                var nopol = ext.nopol || '';
                var tujuan = ext.tujuan || '';
                var muatanCount = parseInt(ext.muatan_count, 10) || 0;
                var muatanText = muatanCount > 0 ? ('📦 ' + muatanCount + ' muatan') : '📦 Belum ada muatan';

                if (isList) {
                    var html = '<div class="fc-event-card-mobile ' + statusClass + '">' +
                        '<div class="fc-event-top">' +
                            '<span class="fc-ship-name">🚢 ' + escapeHtml(kapal) + '</span>' +
                            '<span class="fc-status-pill ' + statusClass + '">' + statusBadge + '</span>' +
                        '</div>' +
                        '<div class="fc-event-details">' +
                            (jam ? '<span class="fc-tag-badge">⏰ ' + escapeHtml(jam) + '</span>' : '') +
                            (nopol ? '<span class="fc-tag-badge">🚛 ' + escapeHtml(nopol) + '</span>' : '') +
                            (tujuan ? '<span class="fc-tag-badge">📍 ' + escapeHtml(tujuan) + '</span>' : '') +
                            '<span class="fc-tag-badge count-tag">' + muatanText + '</span>' +
                        '</div>' +
                    '</div>';
                    return { html: html };
                } else {
                    var gridHtml = '<div class="fc-custom-grid-pill ' + statusClass + '" title="' + escapeHtml(arg.event.title) + '">' +
                        (jam ? '<span class="fc-grid-time">' + escapeHtml(jam) + '</span>' : '') +
                        '<span class="fc-grid-title">' + escapeHtml(kapal) + '</span>' +
                    '</div>';
                    return { html: gridHtml };
                }
            },
            eventClick: function (info) {
                if (info.jsEvent) info.jsEvent.preventDefault();
                var eventId = info.event.id;
                if (isBoss) {
                    openEditModalForEvent(info.event);
                } else if (eventId) {
                    window.location.href = 'input_muatan.php?id=' + encodeURIComponent(eventId);
                }
            },
            dateClick: function (info) {
                if (isBoss && info.dateStr) {
                    window.openAddModal(info.dateStr);
                }
            },
            events: <?= json_encode($events ?: [], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>
        });
        calendar.render();

        window.addEventListener('resize', function () {
            calendar.updateSize();
        });
    });

    // ====================================================
    // AJAX: FORM TAMBAH EVENT
    // ====================================================
    var addForm = document.getElementById('add_event_form');
    if (addForm) {
        addForm.addEventListener('submit', function (e) {
            e.preventDefault();
            var btn = this.querySelector('button[type="submit"]');
            var msg = document.getElementById('add_form_message');
            if (btn) { btn.disabled = true; btn.textContent = 'Menyimpan...'; }
            if (msg) { msg.textContent = ''; msg.style.color = ''; }

            fetch('api_event.php', {
                method: 'POST',
                credentials: 'same-origin',
                body: new FormData(this)
            })
                .then(function (r) { return r.json().catch(function () { return {}; }); })
                .then(function (data) {
                    if (data && data.success) {
                        window.closeAddModal();
                        showSuccessPopup('Jadwal berhasil ditambahkan');
                        setTimeout(function () { location.reload(); }, 1400);
                    } else {
                        if (msg) {
                            msg.style.color = '#dc2626';
                            msg.style.whiteSpace = 'pre-line';
                            msg.textContent = (data && data.error) ? String(data.error).replace(/<br\s*\/?>/gi, '\n') : 'Gagal menambahkan jadwal';
                        }
                        if (btn) { btn.disabled = false; btn.textContent = 'Simpan Jadwal'; }
                    }
                })
                .catch(function () {
                    if (msg) { msg.style.color = '#dc2626'; msg.textContent = 'Gagal terhubung ke server.'; }
                    if (btn) { btn.disabled = false; btn.textContent = 'Simpan Jadwal'; }
                });
        });
    }

    // ====================================================
    // AJAX: FORM EDIT EVENT
    // ====================================================
    var editForm = document.getElementById('edit_event_form');
    if (editForm) {
        editForm.addEventListener('submit', function (e) {
            e.preventDefault();
            var btn = this.querySelector('button[type="submit"]');
            var msg = document.getElementById('edit_form_message');
            if (btn) { btn.disabled = true; btn.textContent = 'Menyimpan...'; }
            if (msg) { msg.textContent = ''; msg.style.color = ''; }

            fetch('api_event.php', {
                method: 'POST',
                credentials: 'same-origin',
                body: new FormData(this)
            })
                .then(function (r) { return r.json().catch(function () { return {}; }); })
                .then(function (data) {
                    if (data && data.success) {
                        window.closeEditModal();
                        showSuccessPopup(data.message || 'Jadwal berhasil diperbarui');
                        setTimeout(function () { location.reload(); }, 1200);
                    } else {
                        if (msg) {
                            msg.style.color = '#dc2626';
                            msg.style.whiteSpace = 'pre-line';
                            msg.textContent = (data && data.error) ? String(data.error).replace(/<br\s*\/?>/gi, '\n') : 'Gagal memperbarui jadwal';
                        }
                        if (btn) { btn.disabled = false; btn.textContent = 'Update'; }
                    }
                })
                .catch(function () {
                    if (msg) { msg.style.color = '#dc2626'; msg.textContent = 'Gagal terhubung ke server.'; }
                    if (btn) { btn.disabled = false; btn.textContent = 'Update'; }
                });
        });
    }
})();
</script>

</body>
</html>

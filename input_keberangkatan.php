<?php
// Kode di bawah digunakan untuk memuat file koneksi MongoDB dan kumpulan fungsi helper sistem
require_once 'koneksi_mongodb.php';
require_once 'functions.php';

// Kode di bawah digunakan untuk memulai session jika belum berjalan
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Kode di bawah digunakan untuk memeriksa apakah user sudah login; jika belum, dialihkan ke login.php
if (!isset($_SESSION['login_rifqy'])) {
    $_SESSION['error'] = 'Silakan login terlebih dahulu.';
    header("Location: login.php");
    exit;
}

// Kode di bawah digunakan untuk menghasilkan token CSRF jika belum tersedia di session
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Kode di bawah digunakan untuk memeriksa apakah user yang login memiliki level hak akses 'Boss'
$is_boss = isset($_SESSION['login_rifqy']) && $_SESSION['login_rifqy'] === 'Boss';

// Menangkap ID manifest dari URL (atau hidden input saat POST); hanya menerima ObjectId valid
$edit_id_raw = $_GET['id'] ?? ($_POST['id'] ?? null);
$edit_id = null;
if ($edit_id_raw !== null && $edit_id_raw !== '') {
    if (!is_scalar($edit_id_raw) || !is_valid_object_id((string)$edit_id_raw)) {
        $_SESSION['error'] = 'ID manifest tidak valid.';
        header("Location: dashboard.php");
        exit;
    }
    $edit_id = (string)$edit_id_raw;
}
$edit_data = null;

// Validasi proteksi akses: Admin/Operator hanya boleh masuk jika membawa parameter ?id= dari klik event kalender
if (!$is_boss && !$edit_id) {
    $_SESSION['error'] = 'Akses ditolak. Silakan klik event dari Kalender terlebih dahulu.';
    header("Location: dashboard.php");
    exit;
}

// Mengambil data manifest dari MongoDB jika dalam mode edit
if ($edit_id) {
    try {
        $obj = findOneDocument("manifest", ['_id' => new MongoDB\BSON\ObjectId($edit_id)]);
    } catch (\Throwable $e) {
        $obj = null;
    }
    if (!$obj) {
        $_SESSION['error'] = 'Manifest yang akan diedit tidak ditemukan.';
        header("Location: dashboard.php");
        exit;
    }
    $edit_data = (array)$obj;
}

// Logika Penguncian (Locking):
// - Jika Admin membuka data yang belum diinput oleh Boss, sistem mengunci form agar tidak bisa disimpan sembarangan
if (!$is_boss && $edit_id) {
    $is_locked = (($edit_data['created_by'] ?? '') !== 'Boss');
} else {
    $is_locked = false;
}

// Helper redirect lokal agar parameter ?id= dan ?modal= tidak hilang setelah aksi POST
$redirect_form = function ($type = null, $message = null, $modal = null) use ($edit_id) {
    if ($type && $message !== null) {
        $_SESSION[$type] = $message;
    }
    $params = [];
    if ($edit_id) $params['id'] = $edit_id;
    if ($modal) $params['modal'] = $modal;
    $url = 'input_keberangkatan.php' . (!empty($params) ? '?' . http_build_query($params) : '');
    header("Location: " . $url);
    exit;
};

// Kode di bawah digunakan untuk memproses pengiriman form keberangkatan saat tombol "Simpan" ditekan
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['simpan'])) {
    // Memverifikasi token CSRF demi keamanan request
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $redirect_form('error', 'Sesi keamanan tidak valid. Silakan muat ulang halaman.');
    }

    // Memblokir penyimpanan jika form dalam kondisi terkunci
    if ($is_locked) {
        $redirect_form('error', 'Anda tidak bisa menyimpan data karena Boss belum menginputkan jadwal keberangkatan hari ini.');
    }

    // Sanitasi dan validasi data input form keberangkatan
    $kapal   = sanitize_string($_POST['kapal'] ?? '', 100);
    $tanggal = is_scalar($_POST['tanggal'] ?? null) ? trim((string)$_POST['tanggal']) : '';
    $tujuan  = sanitize_string($_POST['tujuan'] ?? '', 150);
    $jenis   = sanitize_string($_POST['jenis'] ?? '', 20);
    $nopol   = sanitize_string($_POST['nopol'] ?? '', 20);
    $jam     = is_scalar($_POST['jam'] ?? null) ? trim((string)$_POST['jam']) : '';

    $errors = [];
    if ($kapal === '' || $kapal === false) $errors[] = "Nama kapal harus diisi (maksimal 100 karakter)";
    if ($tanggal === '' || !validate_date($tanggal)) $errors[] = "Format tanggal tidak valid";
    if ($tujuan === '' || $tujuan === false) $errors[] = "Tujuan harus diisi (maksimal 150 karakter)";
    if ($jenis === '' || $jenis === false) $errors[] = "Jenis kendaraan harus diisi (maksimal 20 karakter)";
    if ($nopol === '' || $nopol === false) $errors[] = "Nomor polisi harus diisi (maksimal 20 karakter)";
    if ($jam === '' || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $jam)) $errors[] = "Jam berangkat harus diisi dengan format yang valid";

    // Jika ada inputan yang tidak valid, kembalikan ke form beserta pesan error
    if (!empty($errors)) {
        $redirect_form('error', implode('<br>', $errors));
    }

    $data = [
        "kapal" => $kapal,
        "tanggal" => $tanggal,
        "tujuan" => $tujuan,
        "jenis" => $jenis,
        "nopol" => $nopol,
        "jam" => $jam
    ];

    // Menyimpan nomor polisi baru secara otomatis ke master_nopol jika belum terdaftar
    try {
        $cek_nopol = findOneDocument("master_nopol", [
            "nopol" => new MongoDB\BSON\Regex('^' . preg_quote($nopol) . '$', 'i')
        ]);
        if (!$cek_nopol) {
            insertDocument("master_nopol", ["nopol" => $nopol]);
        }
    } catch (\Throwable $e) {
        // Duplikat akibat request bersamaan dapat diabaikan
        error_log("Master nopol skip: " . $e->getMessage());
    }

    // Memperbarui dokumen jika mode edit, atau menyisipkan dokumen baru jika tambah baru
    try {
        if ($edit_id) {
            $data['created_by'] = $edit_data['created_by'] ?? $_SESSION['login_rifqy'];
            updateDocument("manifest", ['_id' => new MongoDB\BSON\ObjectId($edit_id)], ['$set' => $data]);
            $id_manifest = $edit_id;
        } else {
            $data['created_by'] = $_SESSION['login_rifqy'];
            $id_manifest = insertDocument("manifest", $data);
        }
    } catch (\Throwable $e) {
        error_log("Gagal menyimpan manifest: " . $e->getMessage());
        $redirect_form('error', 'Gagal menyimpan data manifest ke database. Silakan coba lagi.');
    }

    // Mengalihkan alur: Boss kembali ke dashboard, sedangkan Admin diarahkan langsung ke input muatan barang
    if ($id_manifest) {
        if ($is_boss) {
            $_SESSION['success'] = $edit_id ? 'Manifest berhasil diperbarui' : 'Manifest berhasil dibuat';
            header("Location: dashboard.php");
            exit;
        } else {
            $_SESSION['id_manifest'] = $id_manifest;
            $_SESSION['success'] = $edit_id ? 'Manifest berhasil diperbarui. Lanjutkan input muatan.' : 'Manifest berhasil dibuat. Lanjutkan input muatan.';
            header("Location: input_muatan.php");
            exit;
        }
    }
    $redirect_form('error', 'Gagal menyimpan data manifest.');
}

// Helper untuk membangun URL redirect sambil mempertahankan parameter ?id= dan ?modal= opsional
function keberangkatanUrl($edit_id, $modal = null) {
    $params = [];
    if ($edit_id) $params['id'] = $edit_id;
    if ($modal) $params['modal'] = $modal;
    return 'input_keberangkatan.php' . (!empty($params) ? '?' . http_build_query($params) : '');
}

// Helper untuk menambah data master unik (case-insensitive) tanpa duplikasi
function insertUniqueMaster($collection, $field, $value) {
    $existing = findOneDocument($collection, [
        $field => new MongoDB\BSON\Regex('^' . preg_quote($value) . '$', 'i')
    ]);
    if ($existing) {
        return false;
    }
    insertDocument($collection, [$field => $value]);
    return true;
}

// Kode di bawah digunakan untuk memproses CRUD master data (kapal/jenis/nopol) langsung dari modal pop-up
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (
    isset($_POST['add_kapal']) ||
    isset($_POST['add_jenis']) || isset($_POST['edit_jenis']) || isset($_POST['delete_jenis']) ||
    isset($_POST['add_nopol']) || isset($_POST['edit_nopol']) || isset($_POST['delete_nopol'])
)) {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        die("CSRF token validation failed");
    }
    if ($is_locked) {
        $_SESSION['error'] = 'Akses ditolak karena jadwal keberangkatan belum dibuat oleh Boss.';
        header("Location: " . keberangkatanUrl($edit_id));
        exit;
    }

    // Tambah master kapal
    if (isset($_POST['add_kapal'])) {
        $nama = sanitize_string($_POST['nama'] ?? '');
        if ($nama) {
            if (insertUniqueMaster("master_kapal", "nama", $nama)) {
                $_SESSION['success'] = 'Kapal baru berhasil ditambahkan';
            } else {
                $_SESSION['error'] = "Kapal '$nama' sudah terdaftar.";
            }
        }
        header("Location: " . keberangkatanUrl($edit_id));
        exit;
    }

    // Tambah master jenis kendaraan
    if (isset($_POST['add_jenis'])) {
        $kode = sanitize_string($_POST['kode'] ?? '', 20);
        if ($kode === false) {
            $_SESSION['error'] = 'Kode jenis kendaraan maksimal 20 karakter.';
        } elseif ($kode !== '') {
            $kode = strtoupper($kode);
            try {
                if (insertUniqueMaster("master_jenis", "kode", $kode)) {
                    $_SESSION['success'] = "Jenis kendaraan '$kode' berhasil ditambahkan.";
                } else {
                    $_SESSION['error'] = "Jenis kendaraan '$kode' sudah terdaftar.";
                }
            } catch (\Throwable $e) {
                error_log("Gagal tambah master jenis: " . $e->getMessage());
                $_SESSION['error'] = 'Gagal menambahkan jenis kendaraan. Silakan coba lagi.';
            }
        } else {
            $_SESSION['error'] = 'Kode jenis kendaraan tidak boleh kosong.';
        }
        header("Location: " . keberangkatanUrl($edit_id, 'jenis'));
        exit;
    }

    // Edit master jenis kendaraan
    if (isset($_POST['edit_jenis'])) {
        $jenis_id = is_scalar($_POST['jenis_id'] ?? null) ? trim((string)$_POST['jenis_id']) : '';
        $kode = sanitize_string($_POST['kode'] ?? '', 20);
        if ($kode === false) {
            $_SESSION['error'] = 'Kode jenis kendaraan maksimal 20 karakter.';
        } elseif ($jenis_id !== '' && is_valid_object_id($jenis_id) && $kode !== '') {
            $kode = strtoupper($kode);
            try {
                $oid = new MongoDB\BSON\ObjectId($jenis_id);
                $dup = findOneDocument("master_jenis", [
                    '_id' => ['$ne' => $oid],
                    'kode' => new MongoDB\BSON\Regex('^' . preg_quote($kode) . '$', 'i')
                ]);
                if ($dup) {
                    $_SESSION['error'] = "Jenis kendaraan '$kode' sudah terdaftar.";
                } else {
                    updateDocument("master_jenis", ['_id' => $oid], ['$set' => ['kode' => $kode]]);
                    $_SESSION['success'] = "Jenis kendaraan berhasil diperbarui menjadi '$kode'.";
                }
            } catch (\Throwable $e) {
                error_log("Gagal edit master jenis: " . $e->getMessage());
                $_SESSION['error'] = 'Gagal memperbarui jenis kendaraan. Silakan coba lagi.';
            }
        } elseif ($kode === '') {
            $_SESSION['error'] = 'Kode jenis kendaraan tidak boleh kosong.';
        } else {
            $_SESSION['error'] = 'ID jenis kendaraan tidak valid.';
        }
        header("Location: " . keberangkatanUrl($edit_id, 'jenis'));
        exit;
    }

    // Hapus master jenis kendaraan
    if (isset($_POST['delete_jenis'])) {
        $jenis_id = is_scalar($_POST['jenis_id'] ?? null) ? trim((string)$_POST['jenis_id']) : '';
        if ($jenis_id !== '' && is_valid_object_id($jenis_id)) {
            try {
                $oid = new MongoDB\BSON\ObjectId($jenis_id);
                deleteDocument("master_jenis", ['_id' => $oid]);
                $_SESSION['success'] = 'Jenis kendaraan berhasil dihapus dari daftar master.';
            } catch (\Throwable $e) {
                error_log("Gagal hapus master jenis: " . $e->getMessage());
                $_SESSION['error'] = 'Gagal menghapus jenis kendaraan. Silakan coba lagi.';
            }
        } else {
            $_SESSION['error'] = 'ID jenis kendaraan tidak valid.';
        }
        header("Location: " . keberangkatanUrl($edit_id, 'jenis'));
        exit;
    }

    // Tambah master nomor polisi
    if (isset($_POST['add_nopol'])) {
        $nopol = strtoupper(sanitize_string($_POST['nopol'] ?? ''));
        if ($nopol) {
            if (insertUniqueMaster("master_nopol", "nopol", $nopol)) {
                $_SESSION['success'] = "Nomor polisi '$nopol' berhasil ditambahkan.";
            } else {
                $_SESSION['error'] = "Nomor polisi '$nopol' sudah terdaftar.";
            }
        } else {
            $_SESSION['error'] = 'Nomor polisi tidak boleh kosong.';
        }
        header("Location: " . keberangkatanUrl($edit_id, 'nopol'));
        exit;
    }

    // Edit master nomor polisi
    if (isset($_POST['edit_nopol'])) {
        $nopol_id = trim($_POST['nopol_id'] ?? '');
        $nopol = strtoupper(sanitize_string($_POST['nopol'] ?? ''));
        if ($nopol_id && $nopol) {
            try {
                $oid = new MongoDB\BSON\ObjectId($nopol_id);
                $dup = findOneDocument("master_nopol", [
                    '_id' => ['$ne' => $oid],
                    'nopol' => new MongoDB\BSON\Regex('^' . preg_quote($nopol) . '$', 'i')
                ]);
                if ($dup) {
                    $_SESSION['error'] = "Nomor polisi '$nopol' sudah terdaftar.";
                } else {
                    updateDocument("master_nopol", ['_id' => $oid], ['$set' => ['nopol' => $nopol]]);
                    $_SESSION['success'] = "Nomor polisi berhasil diperbarui menjadi '$nopol'.";
                }
            } catch (Exception $e) {
                $_SESSION['error'] = 'ID nomor polisi tidak valid.';
            }
        } else {
            $_SESSION['error'] = 'Nomor polisi tidak boleh kosong.';
        }
        header("Location: " . keberangkatanUrl($edit_id, 'nopol'));
        exit;
    }

    // Hapus master nomor polisi
    if (isset($_POST['delete_nopol'])) {
        $nopol_id = trim($_POST['nopol_id'] ?? '');
        if ($nopol_id) {
            try {
                $oid = new MongoDB\BSON\ObjectId($nopol_id);
                deleteDocument("master_nopol", ['_id' => $oid]);
                $_SESSION['success'] = 'Nomor polisi berhasil dihapus dari daftar master.';
            } catch (Exception $e) {
                $_SESSION['error'] = 'ID nomor polisi tidak valid.';
            }
        }
        header("Location: " . keberangkatanUrl($edit_id, 'nopol'));
        exit;
    }
}

// Mengambil pilihan daftar master kapal dari database
$master_kapal = findDocuments("master_kapal", []);
$kapals = [];
foreach($master_kapal as $k) { if (!empty($k->nama)) $kapals[] = (string)$k->nama; }
if(empty($kapals)) { $kapals = ['KM. DHARMA FERRY II', 'KM. DHARMA FERRY III']; }

// Mengambil pilihan daftar master jenis kendaraan dari database (termasuk _id untuk keperluan Edit/Hapus)
$master_jenis = findDocuments("master_jenis", [], ['sort' => ['kode' => 1]]);
$jenis_items = [];
$jeniss = [];
foreach($master_jenis as $j) {
    if (!empty($j->kode)) {
        $kode = (string)$j->kode;
        $jenis_items[] = ['id' => (string)$j->_id, 'kode' => $kode];
        $jeniss[] = $kode;
    }
}
if(empty($jeniss)) { $jeniss = ['TB', 'TS']; }

// Mengambil pilihan daftar master nomor polisi dari database (termasuk _id untuk keperluan Edit/Hapus)
$master_nopol = findDocuments("master_nopol", [], ['sort' => ['nopol' => 1]]);
$nopol_items = [];
$nopols = [];
foreach($master_nopol as $n) {
    $nopol_items[] = ['id' => (string)$n->_id, 'nopol' => $n->nopol];
    $nopols[] = $n->nopol;
}
if(empty($nopols)) { $nopols = ['H 8454 QQ', 'H 1316 PH', 'H 1370 TA', 'H 8470 QQ', 'H 9773 BQ', 'H 8211 BA', 'AA 8519 OF', 'BA 9937 FU']; }

// Pastikan nilai lama pada data edit tetap tersedia di pilihan meskipun sudah dihapus dari master
if ($edit_data) {
    $cur_kapal = (string)($edit_data['kapal'] ?? '');
    $cur_jenis = (string)($edit_data['jenis'] ?? '');
    $cur_nopol = (string)($edit_data['nopol'] ?? '');
    if ($cur_kapal !== '' && !in_array($cur_kapal, $kapals, true)) $kapals[] = $cur_kapal;
    if ($cur_jenis !== '' && !in_array($cur_jenis, $jeniss, true)) $jeniss[] = $cur_jenis;
    if ($cur_nopol !== '' && !in_array($cur_nopol, $nopols, true)) $nopols[] = $cur_nopol;
}

// Menentukan teks tombol aksi secara dinamis
$button_label = $edit_id ? "Simpan Perubahan" : ($is_boss ? "Simpan Jadwal" : "Selanjutnya →");
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cargo Manifest - Keberangkatan</title>
    <!-- Memuat file styling CSS utama -->
    <link rel="stylesheet" href="style.css">
    <style>
        .container { display: flex; gap: 30px; }
        .form-container { width: 60%; position: relative; min-width: 0; }
        .header-right { width: 40%; background: linear-gradient(160deg, var(--primary-blue), var(--dark-blue)); border-radius: 14px; padding: 30px; color: var(--white); }
        .header-right h1 { font-size: 24px; margin-bottom: 6px; }
        .header-right h2 { font-size: 16px; font-weight: 500; color: #ffcc80; margin-bottom: 4px; }
        .info-box { margin-top: 22px; background: rgba(255,255,255,0.18); padding: 15px; border-radius: 10px; font-size: 14px; line-height: 1.6; color: #fff; border-left: none; }
        .btn-tambah {
            background: linear-gradient(135deg, #0a4dbf, #1e88e5); color: #fff;
            padding: 0 14px; height: 44px; border-radius: 8px; font-size: 18px; font-weight: 700;
            border: none; cursor: pointer; transition: all 0.3s ease;
            line-height: 1; min-width: 44px; text-align: center; box-shadow: 0 2px 8px rgba(10,77,191,0.25);
            flex-shrink: 0;
        }
        .btn-tambah:hover { background: linear-gradient(135deg, #003b8e, #0a4dbf); transform: translateY(-2px); box-shadow: 0 4px 14px rgba(10,77,191,0.35); }
        .btn-tambah:active { transform: translateY(0); }
        .select-group { display: flex; align-items: center; gap: 8px; }
        .select-group select { flex: 1; }
        .btn-kelola {
            background: #f1f5f9; color: #0a4dbf; padding: 0 12px; height: 44px; min-width: 44px; border-radius: 8px;
            font-size: 16px; font-weight: 700; border: 1px solid #cbd5e1; cursor: pointer;
            transition: all 0.2s ease; line-height: 1; text-decoration: none;
            display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0;
        }
        .btn-kelola:hover { background: #e2e8f0; border-color: #0a4dbf; }
        .nopol-crud-list, .jenis-crud-list {
            max-height: 210px; overflow-y: auto; border: 1px solid #e2e8f0;
            border-radius: 10px; background: #f8fafc; margin-top: 10px;
        }
        .nopol-crud-item, .jenis-crud-item {
            display: flex; align-items: center; justify-content: space-between;
            padding: 8px 12px; border-bottom: 1px solid #e2e8f0; gap: 8px; font-size: 14px;
        }
        .nopol-crud-item:last-child, .jenis-crud-item:last-child { border-bottom: none; }
        .nopol-crud-actions, .jenis-crud-actions { display: flex; gap: 6px; align-items: center; }
        .btn-mini-edit, .btn-mini-del {
            padding: 4px 9px; border-radius: 6px; font-size: 12px; font-weight: 600;
            border: none; cursor: pointer;
        }
        .btn-mini-edit { background: #e0f2fe; color: #0369a1; }
        .btn-mini-edit:hover { background: #bae6fd; }
        .btn-mini-del { background: #fee2e2; color: #b91c1c; }
        .btn-mini-del:hover { background: #fecaca; }

        @media (max-width: 900px) {
            .form-container, .header-right { width: 100%; }
            .container { flex-direction: column; }
        }
        @media (max-width: 768px) {
            .select-group .btn-kelola { height: 48px; min-width: 48px; padding: 0; border-radius: 10px; }
        }
        @media (max-width: 480px) {
            .header-right { padding: 20px 16px; }
            .header-right h1 { font-size: 20px; }
        }
    </style>
</head>
<body>
<div class="layout-wrapper">
    <!-- Memuat sidebar samping -->
    <?php include 'sidebar.php'; ?>
    <div class="main-content">
        <!-- Memuat bar navigasi atas -->
        <?php include 'top_nav.php'; ?>
        <?php
        $flash_success = $_SESSION['success'] ?? null;
        $flash_error = $_SESSION['error'] ?? null;
        unset($_SESSION['success'], $_SESSION['error']);
        if($flash_success){ echo '<div class="alert alert-success" style="padding:12px 20px; background:#d4edda; color:#155724; border-radius:8px; margin-bottom:20px; border:1px solid #c3e6cb;">'.e($flash_success).'</div>'; }
        if($flash_error){ echo '<div class="alert alert-danger" style="padding:12px 20px; background:#f8d7da; color:#721c24; border-radius:8px; margin-bottom:20px; border:1px solid #f5c6cb;">'.$flash_error.'</div>'; }
        ?>
        <div class="content-wrapper">
            <?php
            // Menampilkan pesan sukses / error dari session dengan format yang aman
            if (isset($_SESSION['success'])) {
                echo '<div class="alert alert-success" role="status">' . format_flash($_SESSION['success']) . '</div>';
                unset($_SESSION['success']);
            }
            if (isset($_SESSION['error'])) {
                echo '<div class="alert alert-danger" role="alert">' . format_flash($_SESSION['error']) . '</div>';
                unset($_SESSION['error']);
            }
            ?>
            <div class="container">
                <!-- FORM INPUT DATA KEBERANGKATAN DI SISI KIRI -->
                <div class="form-container">
                    <h3 class="header-title"><?= $edit_id ? "Edit Data Keberangkatan" : "Data Keberangkatan" ?></h3>

                    <!-- Peringatan jika jadwal belum dibuat oleh Boss -->
                    <?php if ($is_locked): ?>
                    <div class="lock-notice" role="alert">
                        <span class="lock-emoji">🔒</span>
                        <span>Anda harus menunggu jadwal keberangkatan dari Boss sebelum bisa menyimpan data.</span>
                    </div>
                    <?php endif; ?>

                    <form method="POST" action="">
                        <!-- Token CSRF untuk keamanan form -->
                        <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                        <?php if ($edit_id): ?>
                            <input type="hidden" name="id" value="<?= e($edit_id) ?>">
                        <?php endif; ?>

                        <!-- Pilihan Nama Kapal -->
                        <div class="form-group">
                            <label for="input_kapal">Nama Kapal</label>
                            <div class="select-group">
                                <select id="input_kapal" name="kapal" class="form-control" required>
                                    <?php foreach($kapals as $k):
                                        $selected = ($edit_data && ($edit_data['kapal'] ?? '') === $k) ? 'selected' : '';
                                    ?>
                                        <option value="<?= e($k) ?>" <?= $selected ?>><?= e($k) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <button type="button" class="btn-tambah js-open-modal" data-modal="modal-kapal" title="Tambah Kapal Baru" aria-label="Tambah Kapal Baru">+</button>
                            </div>
                        </div>

                        <!-- Input Tanggal Keberangkatan -->
                        <div class="form-group">
                            <label for="input_tanggal">Tanggal Keberangkatan</label>
                            <input type="date" id="input_tanggal" name="tanggal" class="form-control" value="<?= e($edit_data['tanggal'] ?? date('Y-m-d')) ?>" required>
                        </div>

                        <!-- Input Tujuan Keberangkatan (Default: Semarang - Ketapang) -->
                        <div class="form-group">
                            <label for="input_tujuan">Tujuan Keberangkatan</label>
                            <input type="text" id="input_tujuan" name="tujuan" class="form-control" value="<?= $edit_data ? e($edit_data['tujuan'] ?? '') : 'Semarang - Ketapang' ?>" readonly>
                        </div>

                        <!-- Pilihan Jenis Kendaraan -->
                        <div class="form-group">
                            <label for="input_jenis">Jenis Kendaraan</label>
                            <div class="select-group">
                                <select id="input_jenis" name="jenis" class="form-control" required>
                                    <?php foreach($jeniss as $j):
                                        $selected = ($edit_data && ($edit_data['jenis'] ?? '') === $j) ? 'selected' : '';
                                    ?>
                                        <option value="<?= e($j) ?>" <?= $selected ?>><?= e($j) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <button type="button" class="btn-tambah js-open-modal" data-modal="modal-jenis" title="Tambah Jenis Baru" aria-label="Tambah Jenis Kendaraan Baru">+</button>
                                <button type="button" class="btn-kelola js-open-modal" data-modal="modal-jenis" title="Kelola Jenis Kendaraan (Tambah, Edit, Hapus)" aria-label="Kelola Jenis Kendaraan">⚙️</button>
                            </div>
                            <small style="color: var(--gray); font-size: 12px; display: block; margin-top: 4px;">Pilih jenis kendaraan dari daftar, atau klik + / ⚙️ untuk tambah, edit, dan hapus.</small>
                        </div>

                        <!-- Pilihan Nomor Polisi Kendaraan -->
                        <div class="form-group">
                            <label for="input_nopol">Nomor Polisi (Nopol)</label>
                            <div class="select-group">
                                <select id="input_nopol" name="nopol" class="form-control" required>
                                    <?php foreach($nopols as $n):
                                        $selected = ($edit_data && ($edit_data['nopol'] ?? '') === $n) ? 'selected' : '';
                                    ?>
                                        <option value="<?= e($n) ?>" <?= $selected ?>><?= e($n) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <a href="?modal=nopol<?= $edit_id ? "&id=" . e($edit_id) : '' ?>" class="btn-tambah" title="Tambah Nopol Baru">+</a>
                                <a href="?modal=nopol<?= $edit_id ? "&id=" . e($edit_id) : '' ?>" class="btn-kelola" title="Kelola Nopol (Tambah, Edit, Hapus)">⚙️</a>
                            </div>
                            <small style="color: var(--gray); font-size: 12px; display: block; margin-top: 4px;">Pilih nomor polisi dari daftar, atau klik + / ⚙️ untuk tambah, edit, dan hapus.</small>
                        </div>

                        <!-- Input Jam Berangkat -->
                        <div class="form-group">
                            <label for="input_jam">Jam Berangkat</label>
                            <input type="time" id="input_jam" name="jam" class="form-control" value="<?= e($edit_data['jam'] ?? '') ?>" required>
                        </div>

                        <!-- Tombol Aksi Simpan dan Batal -->
                        <div style="display: flex; gap: 10px; margin-top: 20px; flex-wrap: wrap;">
                            <button type="submit" name="simpan" class="btn btn-primary" style="flex: 1; min-width: 140px;" <?= $is_locked ? 'disabled' : '' ?>>
                                <?= e($button_label) ?>
                            </button>
                            <?php if($edit_id && !$is_locked): ?>
                                <a href="<?= $is_boss ? 'dashboard.php' : 'input_muatan.php' ?>" class="btn btn-secondary" style="min-width: 100px;">Batal</a>
                            <?php endif; ?>
                        </div>
                    </form>
                </div>

                <!-- KOTAK BIRU PETUNJUK OPERATOR DI SISI KANAN -->
                <div class="header-right">
                    <h1>CARGO MANIFEST</h1>
                    <h2>Data Keberangkatan</h2>
                    <div class="info-box">
                        <strong>Petunjuk:</strong><br>
                        • Pastikan data keberangkatan diisi lengkap<br>
                        • Nomor polisi harus sesuai STNK<br>
                        • Jam berangkat sesuai jadwal pelabuhan<br>
                        • Pastikan kembali agar Data tidak salah saat menginput<br>
                        • Manifest CV.Manunggal Pelabuhan
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
// Menghapus parameter ?modal= dari URL saat modal ditutup tanpa menghilangkan ?id= jika sedang edit manifest
function dismissMasterModal(modalId) {
    const el = document.getElementById(modalId);
    if (el) el.style.display = 'none';
    // Pastikan scroll halaman tidak terkunci setelah modal ditutup
    document.body.style.overflow = '';
    const url = new URL(window.location.href);
    if (url.searchParams.has('modal')) {
        url.searchParams.delete('modal');
        window.history.replaceState({}, '', url.toString());
    }
}

document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
        ['modal-kapal', 'modal-jenis', 'modal-nopol'].forEach(dismissMasterModal);
    }
});

// Otomatis membuka modal yang sesuai jika ada parameter ?modal=kapal/jenis/nopol di URL
document.addEventListener('DOMContentLoaded', function() {
    const params = new URLSearchParams(window.location.search);
    const m = params.get('modal');
    if (m === 'kapal') {
        document.getElementById('modal-kapal').style.display = 'flex';
    } else if (m === 'jenis') {
        document.getElementById('modal-jenis').style.display = 'flex';
    } else if (m === 'nopol') {
        document.getElementById('modal-nopol').style.display = 'flex';
    }
});

function startEditNopol(id, nopol) {
    document.getElementById('nopol-id-input').value = id;
    document.getElementById('nopol-text-input').value = nopol;
    document.getElementById('nopol-text-input').focus();
    const submitBtn = document.getElementById('nopol-submit-btn');
    submitBtn.name = 'edit_nopol';
    submitBtn.textContent = 'Simpan Perubahan Nopol';
    document.getElementById('nopol-cancel-edit').style.display = 'inline-block';
}

function resetNopolForm() {
    document.getElementById('nopol-id-input').value = '';
    document.getElementById('nopol-text-input').value = '';
    const submitBtn = document.getElementById('nopol-submit-btn');
    submitBtn.name = 'add_nopol';
    submitBtn.textContent = 'Simpan Nopol';
    document.getElementById('nopol-cancel-edit').style.display = 'none';
}

function filterNopolList(keyword) {
    const q = keyword.toLowerCase();
    document.querySelectorAll('.nopol-crud-item').forEach(function(row) {
        const val = (row.getAttribute('data-nopol') || '').toLowerCase();
        row.style.display = val.includes(q) ? 'flex' : 'none';
    });
}
</script>

<!-- MODAL FORM POPUP KELOLA DATA MASTER -->
<!-- Modal Tambah Kapal Baru -->
<div id="modal-kapal" class="modal-overlay" style="display:none;" onclick="if (event.target === this) dismissMasterModal('modal-kapal')">
    <div class="modal" onclick="event.stopImmediatePropagation()">
        <div class="modal-header">
            <h4 id="modal-kapal-title">🚢 Tambah Kapal Baru</h4>
            <button type="button" class="modal-close-x js-close-modal" aria-label="Tutup modal">✕</button>
        </div>
        <div class="modal-body">
            <form method="POST" action="">
                <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                <div class="form-group">
                    <label for="modal_kapal_nama">Nama Kapal</label>
                    <input type="text" id="modal_kapal_nama" name="nama" class="form-control" maxlength="100" placeholder="Contoh: KM. DHARMA FERRY IV" required>
                </div>
                <div class="modal-footer" style="padding-top: 10px; margin-top: 10px;">
                    <button type="submit" name="add_kapal" class="btn-modal-submit">Simpan Kapal</button>
                    <a href="javascript:void(0)" onclick="dismissMasterModal('modal-kapal')" class="modal-close">Batal</a>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal Kelola Jenis Kendaraan (CRUD: Tambah, Lihat, Edit, Hapus) -->
<div id="modal-jenis" class="modal-overlay" style="display:none;" onclick="if (event.target === this) dismissMasterModal('modal-jenis')">
    <div class="modal" style="width: 500px;" onclick="event.stopImmediatePropagation()">
        <div class="modal-header">
            <h4 id="modal-jenis-title">🚚 Kelola Master Jenis Kendaraan</h4>
            <button type="button" class="modal-close-x js-close-modal" aria-label="Tutup modal">✕</button>
        </div>
        <div class="modal-body" style="padding: 22px 24px;">
            <?php if ($flash_success): ?>
                <div style="padding:10px 14px; background:#d4edda; color:#155724; border-radius:8px; margin-bottom:14px; font-size:13px; border:1px solid #c3e6cb;"><?= e($flash_success) ?></div>
            <?php endif; ?>
            <?php if ($flash_error): ?>
                <div style="padding:10px 14px; background:#f8d7da; color:#721c24; border-radius:8px; margin-bottom:14px; font-size:13px; border:1px solid #f5c6cb;"><?= format_flash($flash_error) ?></div>
            <?php endif; ?>

            <form method="POST" action="" class="modal-form">
                <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                <input type="hidden" id="jenis-id-input" name="jenis_id" value="">
                <div class="form-group" style="margin-bottom: 10px;">
                    <label for="jenis-text-input">Kode Jenis Kendaraan</label>
                    <input type="text" id="jenis-text-input" name="kode" class="form-control" maxlength="20" placeholder="Contoh: TB / TS / LCT / FUSO" required style="margin-bottom: 8px; text-transform: uppercase;">
                </div>
                <div style="display: flex; gap: 8px; margin-bottom: 14px;">
                    <button type="submit" id="jenis-submit-btn" name="add_jenis" value="1" class="btn-modal-submit" style="flex: 1; padding: 11px; border: none; border-radius: 10px; font-size: 14px; font-weight: 700; color: #fff; background: linear-gradient(135deg, #0a4dbf 0%, #1e88e5 100%); cursor: pointer;">Simpan Jenis</button>
                    <button type="button" id="jenis-cancel-edit" style="display: none; align-items: center; justify-content: center; padding: 11px 14px; border: none; border-radius: 10px; font-size: 13px; font-weight: 600; background: #e2e8f0; color: #475569; cursor: pointer;">Batal Edit</button>
                </div>
            </form>

            <div style="border-top: 1px solid #e2e8f0; padding-top: 12px;">
                <div style="display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap;">
                    <strong style="font-size: 13px; color: #1e293b;">Daftar Jenis (<?= count($jenis_items) ?>)</strong>
                    <input type="text" id="jenis-search-input" placeholder="Cari jenis..." style="padding: 6px 10px; font-size: 13px; border: 1px solid #cbd5e1; border-radius: 8px; width: 170px;">
                </div>
                <div class="jenis-crud-list">
                    <?php if (empty($jenis_items)): ?>
                        <div style="padding: 16px; text-align: center; color: #64748b; font-size: 13px;">Belum ada data master jenis kendaraan.</div>
                    <?php else: ?>
                        <?php foreach ($jenis_items as $ji): ?>
                        <div class="jenis-crud-item" data-jenis="<?= e($ji['kode']) ?>">
                            <span style="font-weight: 600; color: #0f172a;"><?= e($ji['kode']) ?></span>
                            <div class="jenis-crud-actions">
                                <button type="button" class="btn-mini-edit js-edit-jenis" data-jenis-id="<?= e($ji['id']) ?>" data-jenis="<?= e($ji['kode']) ?>">✏️ Edit</button>
                                <form method="POST" action="" class="js-delete-jenis-form" data-jenis="<?= e($ji['kode']) ?>" style="display: inline; margin: 0;">
                                    <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                                    <input type="hidden" name="jenis_id" value="<?= e($ji['id']) ?>">
                                    <button type="submit" name="delete_jenis" value="1" class="btn-mini-del">🗑️ Hapus</button>
                                </form>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>

            <div class="modal-footer" style="padding: 14px 0 0;">
                <button type="button" class="modal-close-btn js-close-modal" style="width: 100%;">Tutup</button>
            </div>
        </div>
    </div>
</div>

<!-- Modal Kelola Nomor Polisi (CRUD: Tambah, Lihat, Edit, Hapus) -->
<div id="modal-nopol" class="modal-overlay" style="display:none;" onclick="if (event.target === this) dismissMasterModal('modal-nopol')">
    <div class="modal" style="width: 500px;" onclick="event.stopImmediatePropagation()">
        <div class="modal-header">
            <h4>🚛 Kelola Master Nomor Polisi</h4>
        </div>
        <div class="modal-body" style="padding: 22px 24px;">
            <?php if ($flash_success): ?>
                <div style="padding:10px 14px; background:#d4edda; color:#155724; border-radius:8px; margin-bottom:14px; font-size:13px; border:1px solid #c3e6cb;"><?= e($flash_success) ?></div>
            <?php endif; ?>
            <?php if ($flash_error): ?>
                <div style="padding:10px 14px; background:#f8d7da; color:#721c24; border-radius:8px; margin-bottom:14px; font-size:13px; border:1px solid #f5c6cb;"><?= $flash_error ?></div>
            <?php endif; ?>

            <form method="POST" action="" class="modal-form">
                <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                <input type="hidden" id="nopol-id-input" name="nopol_id" value="">
                <div class="form-group" style="margin-bottom: 10px;">
                    <label>Nomor Polisi (Nopol)</label>
                    <input type="text" id="nopol-text-input" name="nopol" class="form-control" placeholder="Contoh: H 1234 AB" required style="margin-bottom: 8px; text-transform: uppercase;">
                </div>
                <div style="display: flex; gap: 8px; margin-bottom: 14px;">
                    <button type="submit" id="nopol-submit-btn" name="add_nopol" class="btn-modal-submit" style="flex: 1; padding: 11px; border: none; border-radius: 10px; font-size: 14px; font-weight: 700; color: #fff; background: linear-gradient(135deg, #0a4dbf 0%, #1e88e5 100%); cursor: pointer;">Simpan Nopol</button>
                    <button type="button" id="nopol-cancel-edit" onclick="resetNopolForm()" style="display: none; padding: 11px 14px; border: none; border-radius: 10px; font-size: 13px; font-weight: 600; background: #e2e8f0; color: #475569; cursor: pointer;">Batal Edit</button>
                </div>
            </form>

            <div style="border-top: 1px solid #e2e8f0; padding-top: 12px;">
                <div style="display: flex; justify-content: space-between; align-items: center; gap: 8px;">
                    <strong style="font-size: 13px; color: #1e293b;">Daftar Nopol (<?= count($nopol_items) ?>)</strong>
                    <input type="text" placeholder="Cari nopol..." oninput="filterNopolList(this.value)" style="padding: 6px 10px; font-size: 13px; border: 1px solid #cbd5e1; border-radius: 8px; width: 170px;">
                </div>
                <div class="nopol-crud-list">
                    <?php if (empty($nopol_items)): ?>
                        <div style="padding: 16px; text-align: center; color: #64748b; font-size: 13px;">Belum ada data master nopol.</div>
                    <?php else: ?>
                        <?php foreach ($nopol_items as $ni): ?>
                        <div class="nopol-crud-item" data-nopol="<?= e($ni['nopol']) ?>">
                            <span style="font-weight: 600; color: #0f172a;"><?= e($ni['nopol']) ?></span>
                            <div class="nopol-crud-actions">
                                <button type="button" class="btn-mini-edit" onclick='startEditNopol(<?= json_encode($ni["id"]) ?>, <?= json_encode($ni["nopol"]) ?>)'>✏️ Edit</button>
                                <form method="POST" action="" style="display: inline; margin: 0;" onsubmit="return confirm('Hapus nomor polisi <?= e($ni['nopol']) ?> dari daftar master?')">
                                    <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                                    <input type="hidden" name="nopol_id" value="<?= e($ni['id']) ?>">
                                    <button type="submit" name="delete_nopol" class="btn-mini-del">🗑️ Hapus</button>
                                </form>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>

            <div class="modal-footer" style="padding: 14px 0 0;">
                <a href="javascript:void(0)" onclick="dismissMasterModal('modal-nopol')" class="modal-close">Tutup</a>
            </div>
        </div>
    </div>
</div>

<script>
// Pengelolaan modal pop-up tambah/kelola master (tanpa reload halaman agar isian form tidak hilang)
(function () {
    var lastFocused = null;
    var activeModal = null;

    function removeModalParam() {
        if (!window.history || !window.history.replaceState) return;
        try {
            var url = new URL(window.location.href);
            if (url.searchParams.has('modal')) {
                url.searchParams.delete('modal');
                window.history.replaceState({}, '', url.toString());
            }
        } catch (err) { /* abaikan browser lama */ }
    }

    function resetNopolForm() {
        var idInput = document.getElementById('nopol-id-input');
        var textInput = document.getElementById('nopol-text-input');
        var submitBtn = document.getElementById('nopol-submit-btn');
        var cancelBtn = document.getElementById('nopol-cancel-edit');
        if (idInput) idInput.value = '';
        if (textInput) textInput.value = '';
        if (submitBtn) {
            submitBtn.name = 'add_nopol';
            submitBtn.value = '1';
            submitBtn.textContent = 'Simpan Nopol';
        }
        if (cancelBtn) cancelBtn.style.display = 'none';
    }

    function startEditNopol(id, nopol) {
        var idInput = document.getElementById('nopol-id-input');
        var textInput = document.getElementById('nopol-text-input');
        var submitBtn = document.getElementById('nopol-submit-btn');
        var cancelBtn = document.getElementById('nopol-cancel-edit');
        if (idInput) idInput.value = id || '';
        if (textInput) {
            textInput.value = nopol || '';
            textInput.focus();
            if (typeof textInput.select === 'function') textInput.select();
        }
        if (submitBtn) {
            submitBtn.name = 'edit_nopol';
            submitBtn.value = '1';
            submitBtn.textContent = 'Simpan Perubahan Nopol';
        }
        if (cancelBtn) cancelBtn.style.display = 'inline-flex';
    }

    function resetJenisForm() {
        var idInput = document.getElementById('jenis-id-input');
        var textInput = document.getElementById('jenis-text-input');
        var submitBtn = document.getElementById('jenis-submit-btn');
        var cancelBtn = document.getElementById('jenis-cancel-edit');
        if (idInput) idInput.value = '';
        if (textInput) textInput.value = '';
        if (submitBtn) {
            submitBtn.name = 'add_jenis';
            submitBtn.value = '1';
            submitBtn.textContent = 'Simpan Jenis';
        }
        if (cancelBtn) cancelBtn.style.display = 'none';
    }

    function startEditJenis(id, kode) {
        var idInput = document.getElementById('jenis-id-input');
        var textInput = document.getElementById('jenis-text-input');
        var submitBtn = document.getElementById('jenis-submit-btn');
        var cancelBtn = document.getElementById('jenis-cancel-edit');
        if (idInput) idInput.value = id || '';
        if (textInput) {
            textInput.value = kode || '';
            textInput.focus();
            if (typeof textInput.select === 'function') textInput.select();
        }
        if (submitBtn) {
            submitBtn.name = 'edit_jenis';
            submitBtn.value = '1';
            submitBtn.textContent = 'Simpan Perubahan Jenis';
        }
        if (cancelBtn) cancelBtn.style.display = 'inline-flex';
    }

    function closeModal(restoreFocus) {
        if (!activeModal) return;
        activeModal.style.display = 'none';
        activeModal = null;
        document.body.style.overflow = '';
        removeModalParam();
        if (restoreFocus && lastFocused && typeof lastFocused.focus === 'function') {
            lastFocused.focus();
        }
        lastFocused = null;
    }

    function openModal(modal) {
        if (!modal) return;
        if (activeModal) closeModal(false);
        if (modal.id === 'modal-jenis') resetJenisForm();
        if (modal.id === 'modal-nopol') resetNopolForm();
        lastFocused = document.activeElement;
        modal.style.display = 'flex';
        activeModal = modal;
        document.body.style.overflow = 'hidden';
        var firstInput = modal.querySelector('input:not([type="hidden"]), select, textarea');
        if (firstInput) {
            setTimeout(function () { firstInput.focus(); if (typeof firstInput.select === 'function' && firstInput.type === 'text') firstInput.select(); }, 60);
        }
    }

    document.querySelectorAll('.js-open-modal').forEach(function (btn) {
        btn.addEventListener('click', function () {
            openModal(document.getElementById(this.getAttribute('data-modal')));
        });
    });

    document.querySelectorAll('.modal-overlay').forEach(function (overlay) {
        overlay.addEventListener('click', function (e) {
            if (e.target === overlay) closeModal(true);
        });
    });

    document.querySelectorAll('.js-close-modal').forEach(function (btn) {
        btn.addEventListener('click', function () { closeModal(true); });
    });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && activeModal) {
            closeModal(true);
        }
    });

    var cancelEditJenisBtn = document.getElementById('jenis-cancel-edit');
    if (cancelEditJenisBtn) {
        cancelEditJenisBtn.addEventListener('click', function () {
            resetJenisForm();
            var textInput = document.getElementById('jenis-text-input');
            if (textInput) textInput.focus();
        });
    }

    document.querySelectorAll('.js-edit-jenis').forEach(function (btn) {
        btn.addEventListener('click', function () {
            startEditJenis(this.getAttribute('data-jenis-id'), this.getAttribute('data-jenis'));
        });
    });

    document.querySelectorAll('.js-delete-jenis-form').forEach(function (form) {
        form.addEventListener('submit', function (e) {
            var kode = this.getAttribute('data-jenis') || '';
            if (!window.confirm('Hapus jenis kendaraan "' + kode + '" dari daftar master?')) {
                e.preventDefault();
            }
        });
    });

    var jenisSearch = document.getElementById('jenis-search-input');
    if (jenisSearch) {
        jenisSearch.addEventListener('input', function () {
            var q = this.value.toLowerCase();
            document.querySelectorAll('.jenis-crud-item').forEach(function (row) {
                var val = (row.getAttribute('data-jenis') || '').toLowerCase();
                row.style.display = val.indexOf(q) !== -1 ? 'flex' : 'none';
            });
        });
    }

    var cancelEditBtn = document.getElementById('nopol-cancel-edit');
    if (cancelEditBtn) {
        cancelEditBtn.addEventListener('click', function () {
            resetNopolForm();
            var textInput = document.getElementById('nopol-text-input');
            if (textInput) textInput.focus();
        });
    }

    document.querySelectorAll('.js-edit-nopol').forEach(function (btn) {
        btn.addEventListener('click', function () {
            startEditNopol(this.getAttribute('data-nopol-id'), this.getAttribute('data-nopol'));
        });
    });

    document.querySelectorAll('.js-delete-nopol-form').forEach(function (form) {
        form.addEventListener('submit', function (e) {
            var nopol = this.getAttribute('data-nopol') || '';
            if (!window.confirm('Hapus nomor polisi "' + nopol + '" dari daftar master?')) {
                e.preventDefault();
            }
        });
    });

    var nopolSearch = document.getElementById('nopol-search-input');
    if (nopolSearch) {
        nopolSearch.addEventListener('input', function () {
            var q = this.value.toLowerCase();
            document.querySelectorAll('.nopol-crud-item').forEach(function (row) {
                var val = (row.getAttribute('data-nopol') || '').toLowerCase();
                row.style.display = val.indexOf(q) !== -1 ? 'flex' : 'none';
            });
        });
    }

    // Dukungan tautan lama ?modal=kapal/jenis/nopol: buka modal otomatis
    var params = new URLSearchParams(window.location.search);
    var m = params.get('modal');
    if (m === 'kapal' || m === 'jenis' || m === 'nopol') {
        var target = document.getElementById('modal-' + m);
        if (target) openModal(target);
    }
})();
</script>

</body>
</html>

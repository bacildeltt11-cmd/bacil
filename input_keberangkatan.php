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

// Kode di bawah digunakan untuk menangkap ID manifest jika sedang dalam mode edit keberangkatan
$edit_id = $_GET['id'] ?? null;
$edit_data = null;

// Validasi proteksi akses: Admin/Operator hanya boleh masuk jika membawa parameter ?id= dari klik event kalender
if (!$is_boss && !$edit_id) {
    $_SESSION['error'] = 'Akses ditolak. Silakan klik event dari Kalender terlebih dahulu.';
    header("Location: dashboard.php");
    exit;
}

// Mengambil data manifest dari MongoDB jika dalam mode edit
if ($edit_id) {
     $obj = findOneDocument("manifest", ['_id' => new MongoDB\BSON\ObjectId($edit_id)]);
     if ($obj) $edit_data = (array)$obj;
}

// Logika Penguncian (Locking):
// - Jika Admin membuka data yang belum diinput oleh Boss, sistem mengunci form agar tidak bisa disimpan sembarangan
if (!$is_boss && $edit_id) {
     $is_locked = !$edit_data || ($edit_data['created_by'] ?? '') !== 'Boss';
} else {
     $is_locked = false;
}

// Kode di bawah digunakan untuk memproses pengiriman form keberangkatan saat tombol "Simpan" ditekan
if (isset($_POST['simpan'])) {
    // Memverifikasi token CSRF demi keamanan request
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        die("CSRF token validation failed");
    }

    // Memblokir penyimpanan jika form dalam kondisi terkunci
    if ($is_locked) {
        $_SESSION['error'] = 'Anda tidak bisa menyimpan data karena Boss belum menginputkan jadwal keberangkatan hari ini.';
        header("Location: " . $_SERVER['PHP_SELF'] . ($edit_id ? "?id=$edit_id" : ''));
        exit;
    }

    // Sanitasi dan validasi data input form keberangkatan
    $kapal   = sanitize_string($_POST['kapal'] ?? '');
    $tanggal = $_POST['tanggal'] ?? '';
    $tujuan  = sanitize_string($_POST['tujuan'] ?? '');
    $jenis   = sanitize_string($_POST['jenis'] ?? '');
    $nopol   = sanitize_string($_POST['nopol'] ?? '');
    $jam     = $_POST['jam'] ?? '';

    $errors = [];
    if (empty($kapal)) $errors[] = "Nama kapal harus diisi";
    if (empty($tanggal) || !validate_date($tanggal)) $errors[] = "Format tanggal tidak valid";
    if (empty($tujuan)) $errors[] = "Tujuan harus diisi";
    if (empty($jenis)) $errors[] = "Jenis kendaraan harus diisi";
    if (empty($nopol)) $errors[] = "Nomor polisi harus diisi";
    if (empty($jam)) $errors[] = "Jam berangkat harus diisi";

    // Jika ada inputan yang tidak valid, kembalikan ke form beserta pesan error
    if (!empty($errors)) {
        $_SESSION['error'] = implode('<br>', $errors);
        header("Location: " . $_SERVER['PHP_SELF'] . ($edit_id ? "?id=$edit_id" : ''));
        exit;
    }

    $data = [
        "kapal" => $kapal,
        "tanggal" => $tanggal,
        "tujuan" => $tujuan,
        "jenis" => $jenis,
        "nopol" => $nopol,
        "jam" => $jam,
        "created_by" => $_SESSION['login_rifqy']
    ];

    // Menyimpan nomor polisi baru secara otomatis ke master_nopol jika belum terdaftar
    $cek_nopol = findOneDocument("master_nopol", ["nopol" => $nopol]);
    if (!$cek_nopol) {
        insertDocument("master_nopol", ["nopol" => $nopol]);
    }

    // Memperbarui dokumen jika mode edit, atau menyisipkan dokumen baru jika tambah baru
    if ($edit_id) {
        $existing = findOneDocument("manifest", ['_id' => new MongoDB\BSON\ObjectId($edit_id)]);
        $data['created_by'] = $existing->created_by ?? $_SESSION['login_rifqy'];
        updateDocument("manifest", ['_id' => new MongoDB\BSON\ObjectId($edit_id)], $data);
        $id_manifest = $edit_id;
    } else {
        $id_manifest = insertDocument("manifest", $data);
    }

    // Mengalihkan alur: Boss kembali ke dashboard, sedangkan Admin diarahkan langsung ke input muatan barang
    if ($id_manifest) {
        if ($is_boss) {
            $_SESSION['success'] = 'Manifest berhasil dibuat';
            header("Location: dashboard.php");
            exit;
        } else {
            $_SESSION['id_manifest'] = $id_manifest;
            header("Location: input_muatan.php");
            exit;
        }
    } else {
        echo "<script>alert('Gagal menyimpan data!');</script>";
    }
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
    isset($_POST['add_kapal']) || isset($_POST['add_jenis']) ||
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
        $kode = sanitize_string($_POST['kode'] ?? '');
        if ($kode) {
            if (insertUniqueMaster("master_jenis", "kode", $kode)) {
                $_SESSION['success'] = 'Jenis kendaraan baru berhasil ditambahkan';
            } else {
                $_SESSION['error'] = "Jenis kendaraan '$kode' sudah terdaftar.";
            }
        }
        header("Location: " . keberangkatanUrl($edit_id));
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
foreach($master_kapal as $k) $kapals[] = $k->nama;
if(empty($kapals)) { $kapals = ['KM. DHARMA FERRY II', 'KM. DHARMA FERRY III']; }

// Mengambil pilihan daftar master jenis kendaraan dari database
$master_jenis = findDocuments("master_jenis", []);
$jeniss = [];
foreach($master_jenis as $j) $jeniss[] = $j->kode;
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
        .form-container { width: 60%; position: relative; }
        .header-right { width: 40%; background: linear-gradient(160deg, var(--primary-blue), var(--dark-blue)); border-radius: 14px; padding: 30px; color: var(--white); }
        .info-box { margin-top: 22px; background: rgba(255,255,255,0.18); padding: 15px; border-radius: 10px; font-size: 14px; line-height: 1.6; }

        .lock-notice {
            background: rgba(229, 57, 53, 0.1);
            border: 1px solid rgba(229, 57, 53, 0.3);
            border-left: 4px solid var(--danger);
            border-radius: 8px;
            padding: 12px 16px;
            margin-bottom: 20px;
            display: flex;
            align-items: center;
            gap: 10px;
            font-size: 14px;
            color: var(--danger);
            font-weight: 600;
        }
        .lock-notice .lock-emoji { font-size: 22px; }

        /* Modal Dialog Styling */
        .modal-overlay {
            position: fixed; top: 0; left: 0; width: 100%; height: 100%;
            background: rgba(0,0,0,0.55);
            display: flex; align-items: center; justify-content: center; z-index: 1000;
            backdrop-filter: blur(5px);
            -webkit-backdrop-filter: blur(5px);
            animation: modalFadeIn 0.25s ease;
        }
        @keyframes modalFadeIn { from { opacity: 0; } to { opacity: 1; } }
        @keyframes modalSlideUp {
            from { opacity: 0; transform: translateY(30px) scale(0.95); }
            to { opacity: 1; transform: translateY(0) scale(1); }
        }
        .modal {
            background: #fff; padding: 0; border-radius: 20px; width: 440px;
            max-width: 92vw; box-shadow: 0 24px 80px rgba(0,0,0,0.25), 0 0 0 1px rgba(255,255,255,0.1) inset;
            animation: modalSlideUp 0.3s ease; overflow: hidden;
        }
        .modal-header {
            background: linear-gradient(135deg, #0a4dbf, #003b8e);
            padding: 22px 28px; text-align: center;
        }
        .modal-header h4 { margin: 0; font-size: 17px; font-weight: 700; color: #fff; letter-spacing: 0.5px; }
        .modal-body { padding: 28px; }
        .modal-form input {
            width: 100%; padding: 13px 18px; border: 2px solid #e2e8f0;
            border-radius: 12px; margin-bottom: 14px; font-size: 15px;
            color: #2d3436; transition: border-color 0.3s, box-shadow 0.3s, background 0.3s;
            background: #f8fafc; box-sizing: border-box;
        }
        .modal-form input::placeholder { color: #a0aec0; }
        .modal-form input:focus { border-color: #0a4dbf; outline: none; background: #fff; box-shadow: 0 0 0 4px rgba(10,77,191,0.12); }
        .modal-footer { display: flex; gap: 10px; padding: 0 28px 22px; flex-direction: column; }
        .modal-footer .btn-modal-submit {
            width: 100%; padding: 13px; border: none; border-radius: 12px;
            font-size: 15px; font-weight: 700; color: #fff;
            background: linear-gradient(135deg, #0a4dbf 0%, #1565c0 50%, #1e88e5 100%);
            cursor: pointer; transition: all 0.3s ease; letter-spacing: 0.5px;
        }
        .modal-footer .btn-modal-submit:hover { transform: translateY(-2px); box-shadow: 0 6px 20px rgba(10,77,191,0.35); }
        .modal-footer .btn-modal-submit:active { transform: translateY(0); }
        .modal-footer a.modal-close {
            display: block; text-align: center; padding: 10px; color: #718096;
            text-decoration: none; font-size: 14px; font-weight: 600;
            border-radius: 10px; transition: all 0.3s ease; background: #f1f5f9;
        }
        .modal-footer a.modal-close:hover { background: #e2e8f0; color: #4a5568; }
        .btn-tambah {
            background: linear-gradient(135deg, #0a4dbf, #1e88e5); color: #fff;
            padding: 6px 14px; border-radius: 8px; font-size: 18px; font-weight: 700;
            border: none; cursor: pointer; transition: all 0.3s ease;
            line-height: 1.2; min-width: 40px; text-align: center; box-shadow: 0 2px 8px rgba(10,77,191,0.25);
        }
        .btn-tambah:hover { background: linear-gradient(135deg, #003b8e, #0a4dbf); transform: translateY(-2px); box-shadow: 0 4px 14px rgba(10,77,191,0.35); }
        .btn-tambah:active { transform: translateY(0); }
        .select-group { display: flex; align-items: center; gap: 8px; }
        .select-group select { flex: 1; }
        .btn-kelola {
            background: #f1f5f9; color: #0a4dbf; padding: 6px 12px; border-radius: 8px;
            font-size: 16px; font-weight: 700; border: 1px solid #cbd5e1; cursor: pointer;
            transition: all 0.2s ease; line-height: 1.2; text-decoration: none;
        }
        .btn-kelola:hover { background: #e2e8f0; border-color: #0a4dbf; }
        .nopol-crud-list {
            max-height: 210px; overflow-y: auto; border: 1px solid #e2e8f0;
            border-radius: 10px; background: #f8fafc; margin-top: 10px;
        }
        .nopol-crud-item {
            display: flex; align-items: center; justify-content: space-between;
            padding: 8px 12px; border-bottom: 1px solid #e2e8f0; gap: 8px; font-size: 14px;
        }
        .nopol-crud-item:last-child { border-bottom: none; }
        .nopol-crud-actions { display: flex; gap: 6px; align-items: center; }
        .btn-mini-edit, .btn-mini-del {
            padding: 4px 9px; border-radius: 6px; font-size: 12px; font-weight: 600;
            border: none; cursor: pointer;
        }
        .btn-mini-edit { background: #e0f2fe; color: #0369a1; }
        .btn-mini-edit:hover { background: #bae6fd; }
        .btn-mini-del { background: #fee2e2; color: #b91c1c; }
        .btn-mini-del:hover { background: #fecaca; }

        @media (max-width: 900px) {
            .container { flex-direction: column; }
            .form-container, .header-right { width: 100%; }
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
            <div class="container">
                <!-- FORM INPUT DATA KEBERANGKATAN DI SISI KIRI -->
                <div class="form-container">
                    <h3 class="header-title"><?= $edit_id ? "Edit Data Keberangkatan" : "Data Keberangkatan" ?></h3>

                    <!-- Peringatan jika jadwal belum dibuat oleh Boss -->
                    <?php if ($is_locked): ?>
                    <div class="lock-notice">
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
                            <label>Nama Kapal</label>
                            <div class="select-group">
                                <select name="kapal" class="form-control" required>
                                    <?php foreach($kapals as $k):
                                        $selected = ($edit_data && $edit_data['kapal'] == $k) ? 'selected' : '';
                                    ?>
                                        <option value="<?= e($k) ?>" <?= $selected ?>><?= e($k) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <a href="?modal=kapal<?= $edit_id ? "&id=" . e($edit_id) : '' ?>" class="btn-tambah" title="Tambah Kapal Baru">+</a>
                            </div>
                        </div>

                        <!-- Input Tanggal Keberangkatan -->
                        <div class="form-group">
                            <label>Tanggal Keberangkatan</label>
                            <input type="date" name="tanggal" class="form-control" value="<?= e($edit_data['tanggal'] ?? '') ?>" required>
                        </div>

                        <!-- Input Tujuan Keberangkatan (Default: Semarang - Ketapang) -->
                        <div class="form-group">
                            <label>Tujuan Keberangkatan</label>
                            <input type="text" name="tujuan" class="form-control" value="<?= $edit_data ? e($edit_data['tujuan']) : 'Semarang - Ketapang' ?>" readonly>
                        </div>

                        <!-- Pilihan Jenis Kendaraan -->
                        <div class="form-group">
                            <label>Jenis Kendaraan</label>
                            <div class="select-group">
                                <select name="jenis" class="form-control" required>
                                    <?php foreach($jeniss as $j):
                                        $selected = ($edit_data && $edit_data['jenis'] == $j) ? 'selected' : '';
                                    ?>
                                        <option value="<?= e($j) ?>" <?= $selected ?>><?= e($j) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <a href="?modal=jenis<?= $edit_id ? "&id=" . e($edit_id) : '' ?>" class="btn-tambah" title="Tambah Jenis Baru">+</a>
                            </div>
                        </div>

                        <!-- Pilihan Nomor Polisi Kendaraan -->
                        <div class="form-group">
                            <label>Nomor Polisi (Nopol)</label>
                            <div class="select-group">
                                <select name="nopol" class="form-control" required>
                                    <?php foreach($nopols as $n):
                                        $selected = ($edit_data && $edit_data['nopol'] == $n) ? 'selected' : '';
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
                            <label>Jam Berangkat</label>
                            <input type="time" name="jam" class="form-control" value="<?= $edit_data ? $edit_data['jam'] : '' ?>" required>
                        </div>

                        <!-- Tombol Aksi Simpan dan Batal -->
                        <div style="display: flex; gap: 10px; margin-top: 20px; flex-wrap: wrap;">
                            <button type="submit" name="simpan" class="btn btn-primary" style="flex: 1; min-width: 140px;" <?= $is_locked ? 'disabled style="opacity:0.5; cursor:not-allowed;"' : '' ?>>
                                <?= $button_label ?>
                            </button>
                            <?php if($edit_id && !$is_locked): ?>
                                <a href="input_muatan.php" class="btn btn-secondary" style="min-width: 100px;">Batal</a>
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
            <h4>🚢 Tambah Kapal Baru</h4>
        </div>
        <div class="modal-body">
            <form method="POST" action="">
                <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                <div class="form-group">
                    <label>Nama Kapal</label>
                    <input type="text" name="nama" class="form-control" placeholder="Contoh: KM. DHARMA FERRY IV" required>
                </div>
                <div class="modal-footer" style="padding-top: 10px; margin-top: 10px;">
                    <button type="submit" name="add_kapal" class="btn-modal-submit">Simpan Kapal</button>
                    <a href="javascript:void(0)" onclick="dismissMasterModal('modal-kapal')" class="modal-close">Batal</a>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal Tambah Jenis Kendaraan Baru -->
<div id="modal-jenis" class="modal-overlay" style="display:none;" onclick="if (event.target === this) dismissMasterModal('modal-jenis')">
    <div class="modal" onclick="event.stopImmediatePropagation()">
        <div class="modal-header">
            <h4>🚚 Tambah Jenis Kendaraan Baru</h4>
        </div>
        <div class="modal-body">
            <form method="POST" action="">
                <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                <div class="form-group">
                    <label>Kode Jenis</label>
                    <input type="text" name="kode" class="form-control" placeholder="Contoh: TB / TS / LCT" required>
                </div>
                <div class="modal-footer" style="padding-top: 10px; margin-top: 10px;">
                    <button type="submit" name="add_jenis" class="btn-modal-submit">Simpan Jenis</button>
                    <a href="javascript:void(0)" onclick="dismissMasterModal('modal-jenis')" class="modal-close">Batal</a>
                </div>
            </form>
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

</body>
</html>

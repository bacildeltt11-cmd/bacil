<?php
// Kode di bawah digunakan untuk memuat file koneksi MongoDB dan file utilitas sistem
require_once 'koneksi_mongodb.php';
require_once 'functions.php';

// Kode di bawah digunakan untuk memulai session jika belum berjalan
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Kode di bawah digunakan untuk memeriksa apakah user sudah login ke sistem
if (!isset($_SESSION['login_rifqy'])) {
    $_SESSION['error'] = 'Silakan login terlebih dahulu.';
    header("Location: login.php");
    exit;
}

// Kode di bawah digunakan untuk menghasilkan token CSRF jika belum ada di session
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Membatasi akses: halaman input muatan ini hanya untuk role Operator/Admin, bukan untuk Boss
if ($_SESSION['login_rifqy'] === 'Boss') {
    $_SESSION['error'] = 'Akses ditolak untuk pengguna Boss';
    header("Location: dashboard.php");
    exit;
}

// Helper redirect lokal untuk menjaga pola POST-Redirect-GET (PRG)
$redirect_muatan = function ($type = null, $message = null) {
    if ($type && $message !== null) {
        $_SESSION[$type] = $message;
    }
    header("Location: input_muatan.php");
    exit;
};

// Mengambil ID manifest aktif dari URL atau session; jika tidak ada, arahkan ke input keberangkatan
if (isset($_GET['id']) && $_GET['id'] !== '') {
    if (!is_valid_object_id($_GET['id'])) {
        $_SESSION['error'] = 'ID manifest tidak valid.';
        header("Location: dashboard.php");
        exit;
    }
    $_SESSION['id_manifest'] = $_GET['id'];
} elseif (!isset($_SESSION['id_manifest'])) {
    header("Location: input_keberangkatan.php");
    exit;
}

if (!is_valid_object_id($_SESSION['id_manifest'])) {
    unset($_SESSION['id_manifest']);
    $_SESSION['error'] = 'ID manifest tidak valid. Silakan pilih jadwal dari dashboard.';
    header("Location: dashboard.php");
    exit;
}
$id_manifest = $_SESSION['id_manifest'];

// Memeriksa keberadaan manifest dan apakah dibuat oleh akun Boss
try {
    $manifest_data = findOneDocument("manifest", ["_id" => new MongoDB\BSON\ObjectId($id_manifest)]);
} catch (\Throwable $e) {
    $manifest_data = null;
}
if (!$manifest_data) {
    unset($_SESSION['id_manifest']);
    $_SESSION['error'] = 'Manifest tidak ditemukan. Silakan pilih jadwal kembali dari dashboard.';
    header("Location: dashboard.php");
    exit;
}
$manifest_is_boss = (($manifest_data->created_by ?? '') === 'Boss');
$is_locked = !$manifest_is_boss;

// Helper internal untuk mencari master barang secara case-insensitive
$find_master_barang = function ($nama) {
    return findOneDocument("master_barang", [
        "nama" => new MongoDB\BSON\Regex('^' . preg_quote($nama, '/') . '$', 'i')
    ]);
};

// Helper validasi input item muatan
$parse_item_input = function () {
    $nama = sanitize_string($_POST['nama_barang'] ?? '', 150);
    $pcsRaw = is_scalar($_POST['pcs_barang'] ?? null) ? trim((string)$_POST['pcs_barang']) : '';
    $pcs = ($pcsRaw === '') ? 0 : filter_var($pcsRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    $tonRaw = is_scalar($_POST['ton_barang'] ?? null) ? str_replace(',', '.', trim((string)$_POST['ton_barang'])) : '';
    $ton = filter_var($tonRaw, FILTER_VALIDATE_FLOAT);
    $volRaw = sanitize_string($_POST['vol_barang'] ?? '', 100);

    $errors = [];
    if ($nama === '' || $nama === false) {
        $errors[] = "Nama barang harus diisi (maksimal 150 karakter)";
    }
    if ($pcs === false) {
        $errors[] = "PCS harus berupa angka bulat 0 atau lebih";
    }
    if ($ton === false || $ton < 0) {
        $errors[] = "Ton harus berupa angka positif yang valid";
    }
    if ($volRaw === false) {
        $errors[] = "Volume maksimal 100 karakter";
    }

    return [[
        'nama' => (string)($nama === false ? '' : $nama),
        'pcs' => (int)($pcs === false ? 0 : $pcs),
        'ton' => (float)($ton === false ? 0 : $ton),
        'vol' => (string)($volRaw === false ? '' : $volRaw)
    ], $errors];
};

// ==========================================
// 1. MESIN UPDATE TOTAL TONASE MANUAL
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['total_manual'])) {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $redirect_muatan('error', 'Sesi keamanan tidak valid. Silakan muat ulang halaman.');
    }
    if ($is_locked) {
        $redirect_muatan('error', 'Anda tidak bisa mengubah total ton karena Boss belum menginputkan jadwal keberangkatan hari ini.');
    }
    $totalBaru = is_scalar($_POST['total_manual'] ?? null) ? str_replace(',', '.', trim((string)$_POST['total_manual'])) : '';
    if ($totalBaru === '') {
        // Kosongkan nilai manual agar sistem memakai hitungan otomatis
        updateDocument("manifest", ['_id' => new MongoDB\BSON\ObjectId($id_manifest)], ['$unset' => ['total_ton_manual' => '']]);
        $redirect_muatan('success', 'Total ton manual dikosongkan. Sistem memakai total otomatis.');
    }
    if (!is_numeric($totalBaru) || (float)$totalBaru < 0) {
        $redirect_muatan('error', 'Total ton harus berupa angka positif');
    }
    updateDocument("manifest",
        ['_id' => new MongoDB\BSON\ObjectId($id_manifest)],
        ['$set' => ['total_ton_manual' => (float)$totalBaru]]
    );
    $redirect_muatan('success', 'Total ton manual berhasil diperbarui.');
}

// ==========================================
// 2. MESIN SIMPAN BARANG MUATAN BARU
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['simpan_database'])) {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $redirect_muatan('error', 'Sesi keamanan tidak valid. Silakan muat ulang halaman.');
    }
    if ($is_locked) {
        $_SESSION['error'] = 'Anda tidak bisa menyimpan data karena Boss belum menginputkan jadwal keberangkatan hari ini.';
        header("Location: input_muatan.php");
        exit;
    }

    // Sanitasi dan validasi data input barang
    [$item, $errors] = $parse_item_input();
    if (!empty($errors)) {
        $redirect_muatan('error', implode('<br>', $errors));
    }

    $masterObj = $find_master_barang($item['nama']);
    if (!$masterObj) {
        $redirect_muatan('error', "MAAF! Barang [ " . $item['nama'] . " ] tidak terdaftar. Silakan pilih dari daftar yang ada atau daftarkan barang baru di kotak oranye di atas.");
    }
    $master = (array)$masterObj;
    $canonical_nama = (string)($master['nama'] ?? $item['nama']);
    $available_pcs = intval($master['pcs'] ?? 0);
    if ($item['pcs'] > $available_pcs) {
        $redirect_muatan('error', "Jumlah PCS yang dimasukkan ({$item['pcs']}) melebihi stok tersedia ($available_pcs).");
    }

    // Mengurangi stok secara atomik dengan syarat stok masih mencukupi
    if ($item['pcs'] > 0) {
        try {
            $modified = updateDocument("master_barang",
                ['_id' => $masterObj->_id, 'pcs' => ['$gte' => $item['pcs']]],
                ['$inc' => ['pcs' => -$item['pcs']]]
            );
        } catch (\Throwable $e) {
            error_log("Gagal mengurangi stok: " . $e->getMessage());
            $modified = 0;
        }
        if ($modified < 1) {
            $redirect_muatan('error', 'Stok barang berubah bersamaan. Silakan muat ulang dan coba lagi.');
        }
    }

    // Menyisipkan data muatan ke collection 'muatan'; kembalikan stok bila gagal
    try {
        $muatan_id = insertDocument("muatan", [
            "id_manifest" => $id_manifest,
            "nama_barang" => $canonical_nama,
            "pcs" => $item['pcs'],
            "ton" => $item['ton'],
            "volume" => $item['vol']
        ]);
        if (!$muatan_id) {
            throw new \RuntimeException('insertDocument mengembalikan ID kosong');
        }
    } catch (\Throwable $e) {
        if ($item['pcs'] > 0) {
            try {
                updateDocument("master_barang", ['_id' => $masterObj->_id], ['$inc' => ['pcs' => $item['pcs']]]);
            } catch (\Throwable $rollbackError) {
                error_log("Rollback stok gagal (simpan muatan): " . $rollbackError->getMessage());
            }
        }
        error_log("Gagal menyimpan muatan: " . $e->getMessage());
        $redirect_muatan('error', 'Gagal menyimpan item muatan ke database. Silakan coba lagi.');
    }

    $redirect_muatan('success', 'Item muatan berhasil ditambahkan.');
}

// ==========================================
// 2.5 MESIN UPDATE BARANG MUATAN (EDIT)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_database'])) {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $redirect_muatan('error', 'Sesi keamanan tidak valid. Silakan muat ulang halaman.');
    }
    if ($is_locked) {
        $redirect_muatan('error', 'Anda tidak bisa mengupdate data karena Boss belum menginputkan jadwal keberangkatan hari ini.');
    }

    $id_edit = is_scalar($_POST['id_edit'] ?? null) ? trim((string)$_POST['id_edit']) : '';
    if (!is_valid_object_id($id_edit)) {
        $redirect_muatan('error', 'ID item muatan tidak valid.');
    }

    // Mengambil data muatan lama untuk perhitungan selisih/pengembalian stok
    $oldMuatan = findOneDocument("muatan", [
        '_id' => new MongoDB\BSON\ObjectId($id_edit),
        'id_manifest' => $id_manifest
    ]);
    if (!$oldMuatan) {
        $redirect_muatan('error', 'Item muatan yang akan diperbarui tidak ditemukan pada manifest ini.');
    }

    [$item, $errors] = $parse_item_input();
    if (!empty($errors)) {
        $redirect_muatan('error', implode('<br>', $errors));
    }

    $newMasterObj = $find_master_barang($item['nama']);
    if (!$newMasterObj) {
        $redirect_muatan('error', "MAAF! Update gagal. Nama barang [ " . $item['nama'] . " ] tidak terdaftar.");
    }
    $newMaster = (array)$newMasterObj;
    $canonical_nama = (string)($newMaster['nama'] ?? $item['nama']);
    $current_new_stock = intval($newMaster['pcs'] ?? 0);

    $oldArr = (array)$oldMuatan;
    $oldNama = (string)($oldArr['nama_barang'] ?? '');
    $oldPcs = intval($oldArr['pcs'] ?? 0);
    $oldMasterObj = $oldNama !== '' ? $find_master_barang($oldNama) : null;

    $sameItem = false;
    if ($oldMasterObj && (string)$oldMasterObj->_id === (string)$newMasterObj->_id) {
        $sameItem = true;
    } elseif (!$oldMasterObj && strcasecmp($oldNama, $canonical_nama) === 0) {
        $sameItem = true;
    }

    $rollbackStock = null;
    try {
        if ($sameItem) {
            // Stok master saat ini sudah dikurangi PCS lama, jadi ketersediaan = stok + PCS lama
            $available_pcs = $current_new_stock + $oldPcs;
            if ($item['pcs'] > $available_pcs) {
                $redirect_muatan('error', "Jumlah PCS yang dimasukkan ({$item['pcs']}) melebihi stok tersedia ($available_pcs).");
            }
            $delta = $oldPcs - $item['pcs'];
            if ($delta !== 0) {
                $filter = ['_id' => $newMasterObj->_id];
                if ($delta < 0) {
                    $filter['pcs'] = ['$gte' => -$delta];
                }
                $modified = updateDocument("master_barang", $filter, ['$inc' => ['pcs' => $delta]]);
                if ($delta < 0 && $modified < 1) {
                    $redirect_muatan('error', 'Stok barang berubah bersamaan. Silakan muat ulang dan coba lagi.');
                }
                $rollbackStock = function () use ($newMasterObj, $delta) {
                    updateDocument("master_barang", ['_id' => $newMasterObj->_id], ['$inc' => ['pcs' => -$delta]]);
                };
            }
        } else {
            // Barang diganti: stok barang baru harus cukup, lalu stok barang lama dikembalikan
            if ($item['pcs'] > $current_new_stock) {
                $redirect_muatan('error', "Jumlah PCS yang dimasukkan ({$item['pcs']}) melebihi stok tersedia ($current_new_stock).");
            }
            if ($item['pcs'] > 0) {
                $modified = updateDocument("master_barang",
                    ['_id' => $newMasterObj->_id, 'pcs' => ['$gte' => $item['pcs']]],
                    ['$inc' => ['pcs' => -$item['pcs']]]
                );
                if ($modified < 1) {
                    $redirect_muatan('error', 'Stok barang berubah bersamaan. Silakan muat ulang dan coba lagi.');
                }
            }
            if ($oldMasterObj && $oldPcs > 0) {
                try {
                    updateDocument("master_barang", ['_id' => $oldMasterObj->_id], ['$inc' => ['pcs' => $oldPcs]]);
                } catch (\Throwable $e) {
                    // Rollback stok barang baru bila pengembalian stok lama gagal
                    if ($item['pcs'] > 0) {
                        updateDocument("master_barang", ['_id' => $newMasterObj->_id], ['$inc' => ['pcs' => $item['pcs']]]);
                    }
                    $redirect_muatan('error', 'Gagal mengembalikan stok barang lama.');
                }
            }
            $rollbackStock = function () use ($newMasterObj, $oldMasterObj, $item, $oldPcs) {
                if ($item['pcs'] > 0) {
                    updateDocument("master_barang", ['_id' => $newMasterObj->_id], ['$inc' => ['pcs' => $item['pcs']]]);
                }
                if ($oldMasterObj && $oldPcs > 0) {
                    updateDocument("master_barang", ['_id' => $oldMasterObj->_id], ['$inc' => ['pcs' => -$oldPcs]]);
                }
            };
        }

        // Memperbarui data record muatan
        updateDocument("muatan",
            ['_id' => new MongoDB\BSON\ObjectId($id_edit), 'id_manifest' => $id_manifest],
            ['$set' => [
                "nama_barang" => $canonical_nama,
                "pcs" => $item['pcs'],
                "ton" => $item['ton'],
                "volume" => $item['vol']
            ]]
        );
    } catch (\Throwable $e) {
        if ($rollbackStock) {
            try { $rollbackStock(); } catch (\Throwable $rollbackError) {
                error_log("Rollback stok gagal: " . $rollbackError->getMessage());
            }
        }
        error_log("Gagal update muatan: " . $e->getMessage());
        $redirect_muatan('error', 'Gagal memperbarui data muatan.');
    }

    $redirect_muatan('success', 'Item muatan berhasil diperbarui.');
}

// ==========================================
// 3. MESIN HAPUS BARANG MUATAN (POST + CSRF)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['hapus_muatan'])) {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $redirect_muatan('error', 'Sesi keamanan tidak valid. Silakan muat ulang halaman.');
    }
    if ($is_locked) {
        $redirect_muatan('error', 'Tidak bisa menghapus karena Boss belum menginputkan jadwal keberangkatan hari ini.');
    }
    $id_hapus = $_POST['id_muatan'] ?? '';
    if (!is_valid_object_id($id_hapus)) {
        $redirect_muatan('error', 'ID item muatan tidak valid.');
    }
    $muatanObj = findOneDocument("muatan", [
        '_id' => new MongoDB\BSON\ObjectId($id_hapus),
        'id_manifest' => $id_manifest
    ]);
    if (!$muatanObj) {
        $redirect_muatan('error', 'Item muatan tidak ditemukan pada manifest ini.');
    }
    $muatan = (array)$muatanObj;
    $pcsHapus = intval($muatan['pcs'] ?? 0);
    $deletedMuatan = deleteDocument("muatan", [
        '_id' => new MongoDB\BSON\ObjectId($id_hapus),
        'id_manifest' => $id_manifest
    ]);
    if ($deletedMuatan < 1) {
        $redirect_muatan('error', 'Item muatan gagal dihapus. Silakan muat ulang halaman.');
    }
    if ($pcsHapus > 0) {
        adjustMasterStockByName((string)($muatan['nama_barang'] ?? ''), $pcsHapus);
    }
    $redirect_muatan('success', 'Item muatan berhasil dihapus dan stok PCS dikembalikan.');
}

// Mengambil data item muatan jika sedang dalam mode edit (?edit=id) dan pastikan milik manifest aktif
$edit_data = null;
if (isset($_GET['edit']) && $_GET['edit'] !== '') {
    $edit_id_get = $_GET['edit'];
    if (!is_valid_object_id($edit_id_get)) {
        $redirect_muatan('error', 'ID item muatan tidak valid.');
    }
    $edit_obj = findOneDocument("muatan", [
        '_id' => new MongoDB\BSON\ObjectId($edit_id_get),
        'id_manifest' => $id_manifest
    ]);
    if (!$edit_obj) {
        $redirect_muatan('error', 'Item muatan tidak ditemukan.');
    }
    $edit_data = (array)$edit_obj;
}

// Mengambil data header manifest dan seluruh item muatan
$h = (array)$manifest_data;
$muatan_docs = findDocuments("muatan", ["id_manifest" => $id_manifest]);
$total_sist = 0;
foreach ($muatan_docs as $m_obj) {
    $m_arr = (array)$m_obj;
    $total_sist += (float)($m_arr['ton'] ?? 0);
}
$total_tampil = (isset($h['total_ton_manual']) && $h['total_ton_manual'] !== '' && (float)$h['total_ton_manual'] != 0.0)
    ? $h['total_ton_manual']
    : $total_sist;
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Input Muatan Lengkap - CV. MANUNGGAL</title>
    <!-- Memuat file CSS utama -->
    <link rel="stylesheet" href="style.css">
    <style>
        .header-info { background: var(--light-blue); border-left: 5px solid var(--primary-blue); padding: 18px; border-radius: 8px; margin-bottom: 25px; }
        .header-info-inner { display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; }
        .header-row { display: grid; grid-template-columns: 140px 10px auto; gap: 5px; line-height: 1.6; font-size: 14px; }
        .header-row span:first-child { font-weight: 600; color: var(--text-color); }
        .master-box { margin-bottom: 25px; padding: 20px; background: #fff8e1; border-radius: 10px; border-left: 5px solid #ff9800; display: flex; gap: 15px; align-items: center; flex-wrap: wrap; }
        .master-box strong { font-size: 16px; color: #e65100; }
        .master-box input { padding: 12px; font-size: 16px; border-radius: 8px; border: 2px solid #ddd; width: 300px; box-sizing: border-box; }
        .master-box #inputPcsBaru { width: 120px; }
        .master-box button { padding: 12px 20px; font-size: 15px; border-radius: 8px; font-weight: 700; }
        .row-input { display: grid; grid-template-columns: 2fr 1fr 1fr 1fr 1fr; gap: 15px; background: #f9fbff; padding: 20px; border-radius: 12px; align-items: end; }
        .field { display: flex; flex-direction: column; position: relative; }
        .field label { font-size: 15px; font-weight: bold; color: var(--text-color); margin-bottom: 5px; }
        .form-control, #search-box, #inputBaru, #inputPcsBaru {
            border-radius: 8px;
            border: 2px solid var(--border-color);
            padding: 12px;
            font-size: 16px;
            width: 100%;
            box-sizing: border-box;
            transition: border-color 0.3s, box-shadow 0.3s;
        }
        .form-control:focus, #search-box:focus, #inputBaru:focus, #inputPcsBaru:focus {
            border-color: var(--primary-blue);
            outline: none;
            box-shadow: 0 0 5px rgba(10, 77, 191, 0.3);
        }
        .dropdown-list { position: absolute; top: 100%; left: 0; right: 0; background: var(--white); border: 1px solid var(--border-color); max-height: 230px; overflow-y: auto; z-index: 1000; display: none; border-radius: 0 0 10px 10px; box-shadow: 0 8px 20px rgba(0,0,0,0.12); }
        .dropdown-item { display: flex; justify-content: space-between; align-items: center; gap: 8px; padding: 10px 13px; border-bottom: 1px solid #eef2f7; cursor: pointer; font-size: 14px; }
        .dropdown-item:hover, .dropdown-item.active { background: var(--light-blue); }
        .dropdown-name { flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .dropdown-stock { font-size: 11px; font-weight: 700; color: #0f766e; background: #ecfdf5; border: 1px solid #a7f3d0; border-radius: 6px; padding: 2px 7px; white-space: nowrap; }
        .dropdown-empty { padding: 12px; font-size: 13px; color: #64748b; text-align: center; }
        .btn-del-list { color: var(--danger); font-weight: bold; border: 1px solid #fecaca; background: #fff; padding: 2px 8px; border-radius: 6px; font-size: 12px; cursor: pointer; line-height: 1.4; }
        .btn-del-list:hover { background: #fee2e2; }
        .nav-actions { margin-top: 35px; display: flex; justify-content: space-between; align-items: center; gap: 12px; }
        .table-custom th:nth-child(1) { width: 8%; }
        .table-custom th:nth-child(2) { width: 27%; }
        .table-custom th:nth-child(3) { width: 12%; }
        .table-custom th:nth-child(4) { width: 13%; }
        .table-custom th:nth-child(5) { width: 18%; }
        .table-custom th:nth-child(6) { width: 22%; }
        .table-wrapper { width: 100%; overflow-x: auto; -webkit-overflow-scrolling: touch; border-radius: 8px; }
        .inline-form { display: inline-flex; margin: 0; }
        .btn-pill.disabled { opacity: 0.45; pointer-events: none; }
        .empty-row { padding: 24px; color: #64748b; text-align: center; }
        .lock-notice { background: rgba(229, 57, 53, 0.1); border: 1px solid rgba(229, 57, 53, 0.3); border-left: 4px solid var(--danger); border-radius: 8px; padding: 12px 16px; margin-bottom: 20px; display: flex; align-items: center; gap: 10px; font-size: 14px; color: var(--danger); font-weight: 600; }
        .lock-notice .lock-emoji { font-size: 22px; }
        .form-scroll-wrapper { width: 100%; }

        @media (max-width: 1024px) and (min-width: 769px) {
            .row-input { grid-template-columns: 1fr 1fr; }
            .row-input .field:first-child { grid-column: 1 / -1; }
            .row-input > div:last-child { grid-column: 1 / -1; }
        }

        @media (max-width: 768px) {
            .header-info { padding: 14px 12px !important; border-radius: 12px !important; margin-bottom: 14px !important; }
            .header-info-inner { flex-direction: column !important; align-items: stretch !important; gap: 12px !important; }
            .header-info-inner > div { width: 100% !important; }
            .header-info-inner > div a { display: block !important; width: 100% !important; text-align: center !important; min-height: 42px !important; line-height: 42px !important; padding: 0 !important; border-radius: 8px !important; }
            .header-row { grid-template-columns: 95px 6px 1fr !important; font-size: 13px !important; gap: 4px !important; }
            .master-box { flex-direction: column !important; align-items: stretch !important; gap: 10px !important; padding: 14px 12px !important; border-radius: 12px !important; margin-bottom: 14px !important; }
            .master-box input { width: 100% !important; max-width: 100% !important; min-height: 48px !important; font-size: 16px !important; }
            .master-box button { width: 100% !important; min-height: 46px !important; font-size: 14px !important; font-weight: 700 !important; }
            .form-scroll-wrapper { width: 100% !important; margin-bottom: 14px !important; }
            .row-input { min-width: 0 !important; display: grid !important; grid-template-columns: 1fr 1fr !important; gap: 10px !important; padding: 14px 12px !important; border-radius: 12px !important; align-items: end !important; }
            .row-input .field:nth-child(1) { grid-column: 1 / -1 !important; }
            .row-input .field:nth-child(4) { grid-column: 1 / -1 !important; }
            .row-input > div:last-child { grid-column: 1 / -1 !important; width: 100% !important; }
            .row-input .field label { font-size: 13px !important; margin-bottom: 4px !important; font-weight: 600 !important; }
            .row-input .field .form-control, .row-input .field #search-box { padding: 11px 12px !important; font-size: 16px !important; min-height: 48px !important; min-width: 0 !important; width: 100% !important; border-radius: 10px !important; }
            .row-input > div:last-child .btn { width: 100% !important; min-height: 48px !important; font-size: 15px !important; border-radius: 10px !important; }
            .row-input > div:last-child a.btn { margin-top: 6px !important; }
            .table-wrapper { margin-bottom: 14px !important; overflow-x: auto !important; width: 100% !important; -webkit-overflow-scrolling: touch !important; border-radius: 10px !important; }
            .table-custom { display: table !important; width: 100% !important; min-width: 620px !important; font-size: 12px !important; }
            .table-custom th, .table-custom td { padding: 10px 8px !important; white-space: nowrap !important; }
            .nav-actions { flex-direction: column-reverse !important; gap: 10px !important; margin-top: 20px !important; }
            .nav-actions a, .nav-actions span.btn { width: 100% !important; text-align: center !important; display: block !important; }
            .lock-notice { font-size: 13px !important; padding: 11px 14px !important; }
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
        <div class="content-wrapper">
            <?php
            if (isset($_SESSION['success'])) {
                echo '<div class="alert alert-success" role="alert">' . format_flash($_SESSION['success']) . '</div>';
                unset($_SESSION['success']);
            }
            if (isset($_SESSION['error'])) {
                echo '<div class="alert alert-danger" role="alert">' . format_flash($_SESSION['error']) . '</div>';
                unset($_SESSION['error']);
            }
            ?>
            <div class="container">

                <!-- Kotak ringkasan informasi kapal manifest aktif -->
                <div class="header-info">
                    <div class="header-info-inner">
                        <div class="header-row">
                            <span>Nama Kapal</span><span>:</span><span><?= e($h['kapal'] ?? '') ?></span>
                            <span>Tanggal</span><span>:</span><span><?= e(tgl_indo($h['tanggal'] ?? '')) ?></span>
                            <span>Tujuan</span><span>:</span><span><?= e($h['tujuan'] ?? '') ?></span>
                            <span>Jenis</span><span>:</span><span><?= e($h['jenis'] ?? '') ?></span>
                            <span>Nopol</span><span>:</span><span><?= e($h['nopol'] ?? '') ?></span>
                            <span>Jam</span><span>:</span><span><?= e($h['jam'] ?? '') ?> WIB</span>
                        </div>
                        <div>
                            <!-- Tombol edit informasi keberangkatan -->
                            <a href="input_keberangkatan.php?id=<?= e($id_manifest) ?>" class="btn btn-sm" style="background: var(--primary-blue); color: white;">✏️ Edit Keberangkatan</a>
                        </div>
                    </div>
                </div>

                <!-- Kotak oranye untuk menambahkan nama master barang baru secara cepat -->
                <div class="master-box">
                    <strong>Daftarkan Barang Baru:</strong>
                    <input id="inputBaru" type="text" placeholder="Ketik nama barang..." maxlength="150" autocomplete="off">
                    <input id="inputPcsBaru" type="number" min="0" step="1" value="0" placeholder="PCS" inputmode="numeric" aria-label="Stok PCS barang baru">
                    <button type="button" id="btnTambahMaster" style="background: #f59e0b; color: white; border: none; cursor: pointer; padding: 0 15px; border-radius: 8px;">+ Tambah ke Master</button>
                </div>

                <!-- Notifikasi jika form dalam kondisi terkunci -->
                <?php if ($is_locked): ?>
                <div class="lock-notice">
                    <span class="lock-emoji">🔒</span>
                    <span>Anda harus menunggu jadwal keberangkatan dari Boss sebelum bisa mengubah data muatan.</span>
                </div>
                <?php endif; ?>

                <!-- Form Baris Input Muatan Barang (Nama Barang, PCS, Ton, Volume) -->
                <div class="form-scroll-wrapper">
                <form method="POST" autocomplete="off">
                    <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                    <?php if ($edit_data): ?>
                        <input type="hidden" name="id_edit" value="<?= e((string)$edit_data['_id']) ?>">
                    <?php endif; ?>
                    <div class="row-input">
                        <!-- Input pencarian autocomplete barang dari master -->
                        <div class="field autocomplete-field">
                            <label for="search-box">Nama Barang (Ketik/Pilih)</label>
                            <input type="text" id="search-box" name="nama_barang" placeholder="🔍 Ketik nama barang untuk mencari..." autocomplete="off" required
                                   value="<?= $edit_data ? e($edit_data['nama_barang'] ?? '') : '' ?>">
                            <!-- Daftar dropdown autocomplete -->
                            <div id="dropdownBarang" class="dropdown-list" role="listbox" aria-label="Daftar barang"></div>
                        </div>
                         <div class="field"><label>PCS</label><input type="number" min="0" name="pcs_barang" class="form-control" value="<?= $edit_data ? e($edit_data['pcs']) : '' ?>"></div>
                         <div class="field"><label>Ton</label><input type="number" step="0.01" name="ton_barang" class="form-control" value="<?= $edit_data ? e($edit_data['ton']) : '' ?>" required></div>
                         <div class="field"><label>Volume</label><input type="text" name="vol_barang" class="form-control" value="<?= $edit_data ? (isset($edit_data['volume']) ? e($edit_data['volume']) : '') : '' ?>"></div>

                         <!-- Tombol Simpan atau Perbarui Muatan -->
                         <div style="display: flex; gap: 5px; align-items: flex-end;">
                             <?php if ($edit_data): ?>
                                 <button type="submit" name="update_database" class="btn btn-primary" style="width: 100%;" <?= $is_locked ? 'disabled' : '' ?>>Update</button>
                                 <a href="input_muatan.php" class="btn btn-secondary">Batal</a>
                             <?php else: ?>
                                 <button type="submit" name="simpan_database" class="btn btn-primary" style="width: 100%;" <?= $is_locked ? 'disabled' : '' ?>>Tambah</button>
                             <?php endif; ?>
                         </div>
                    </div>
                </form>
                </div>

                <!-- Petunjuk scroll horizontal tabel -->
                <div class="table-scroll-hint"><span class="hint-icon">👈</span> Geser tabel ke samping untuk melihat data lengkap <span class="hint-icon">👉</span></div>

                <!-- Tabel Daftar Muatan Barang yang Sudah Masuk -->
                <div class="table-wrapper">
                <table class="table-custom">
                    <thead><tr><th>NO</th><th>NAMA BARANG</th><th>PCS</th><th>TON</th><th>VOLUME</th><th>AKSI</th></tr></thead>
                    <tbody>
                        <?php if (count($muatan_docs) > 0): $no = 1; ?>
                            <?php foreach ($muatan_docs as $m_obj): $m = (array)$m_obj; $id_muatan = (string)$m['_id']; ?>
                            <tr>
                                <td><?= $no++ ?></td>
                                <td style="text-align:left; padding-left:15px; font-weight:600;"><?= e($m['nama_barang'] ?? '') ?></td>
                                <td><?= e($m['pcs'] ?? 0) ?></td>
                                <td><strong><?= e($m['ton'] ?? 0) ?></strong></td>
                                <td><?= ((string)($m['volume'] ?? '') !== '') ? e($m['volume']) : '-' ?></td>
                                <td>
                                    <div class="action-btn-group">
                                        <?php if ($is_locked): ?>
                                            <span class="btn-pill btn-pill-edit disabled" aria-disabled="true">✏️ Edit</span>
                                            <span class="btn-pill btn-pill-del disabled" aria-disabled="true">🗑️ Hapus</span>
                                        <?php else: ?>
                                            <a href="?edit=<?= e($id_muatan) ?>" class="btn-pill btn-pill-edit">✏️ Edit</a>
                                            <form method="POST" class="inline-form delete-muatan-form" data-nama="<?= e($m['nama_barang'] ?? '') ?>">
                                                <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                                                <input type="hidden" name="id_muatan" value="<?= e($id_muatan) ?>">
                                                <button type="submit" name="hapus_muatan" value="1" class="btn-pill btn-pill-del">🗑️ Hapus</button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr><td colspan="6" class="empty-row">Belum ada muatan barang untuk manifest ini.</td></tr>
                        <?php endif; ?>
                    </tbody>
                    <tfoot>
                        <!-- Baris Input Total Tonase Manual -->
                        <tr class="total-row">
                            <td colspan="3" style="text-align: center;">TOTAL TON</td>
                            <td colspan="3">
                                <form method="POST" class="total-ton-form">
                                    <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                                    <input type="number" name="total_manual" step="0.01" min="0" inputmode="decimal"
                                        aria-label="Total ton manual"
                                        style="width: 120px; text-align: center; font-weight: bold; border: 2px solid #0a4dbf; border-radius: 10px; padding: 5px 8px;"
                                        value="<?= e($total_tampil) ?>"
                                        onchange="this.form.submit()" <?= $is_locked ? 'disabled' : '' ?>>
                                </form>
                            </td>
                        </tr>
                    </tfoot>
                </table>
                </div>

                <!-- Tombol Navigasi Bawah -->
                <div class="nav-actions">
                    <a href="dashboard.php" style="color:var(--gray); text-decoration:none; font-weight: bold;">← Kembali</a>
                    <?php if ($is_locked): ?>
                        <span class="btn btn-primary disabled" aria-disabled="true">Lihat Manifest (Cetak) →</span>
                    <?php else: ?>
                        <a href="preview_manifest.php?id=<?= e($id_manifest) ?>" class="btn btn-primary">Lihat Manifest (Cetak) →</a>
                    <?php endif; ?>
                </div>
            </div>

<script>
// Kode JavaScript di bawah mengelola dropdown autocomplete nama barang dari API master
let masterBrg = [];
let dropdownData = [];
let activeDropdownIndex = -1;
const csrfToken = <?= json_encode($_SESSION['csrf_token'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

// Menampilkan toast notifikasi ringan
function showToast(message, type) {
    let stack = document.querySelector('.toast-stack');
    if (!stack) {
        stack = document.createElement('div');
        stack.className = 'toast-stack';
        document.body.appendChild(stack);
    }
    const toast = document.createElement('div');
    toast.className = 'toast ' + (type === 'error' ? 'toast-error' : 'toast-success');
    toast.setAttribute('role', 'status');
    toast.textContent = message;
    stack.appendChild(toast);
    setTimeout(function () {
        if (toast.parentNode) toast.parentNode.removeChild(toast);
    }, 3200);
}

// Mengambil data master barang dari endpoint API secara asinkron (AJAX fetch)
async function loadMaster() {
    try {
        const resp = await fetch('api_master_barang.php?action=get', { credentials: 'same-origin' });
        const data = await resp.json();
        if (Array.isArray(data)) {
            masterBrg = data.filter(function (item) {
                return item && typeof item.nama === 'string';
            }).map(function (item) {
                return { nama: item.nama, pcs: parseInt(item.pcs, 10) || 0 };
            });
        } else {
            masterBrg = [];
        }
    } catch (e) {
        console.error("Gagal load master barang", e);
    }
}

function hideDropdown() {
    const list = document.getElementById("dropdownBarang");
    if (list) list.style.display = "none";
    activeDropdownIndex = -1;
}

function setDropdownActive(index) {
    const list = document.getElementById("dropdownBarang");
    if (!list) return;
    const items = list.querySelectorAll('.dropdown-item');
    items.forEach(function (el) { el.classList.remove('active'); });
    if (index >= 0 && index < items.length) {
        items[index].classList.add('active');
        if (items[index].scrollIntoView) items[index].scrollIntoView({ block: 'nearest' });
    }
    activeDropdownIndex = index;
}

// Menampilkan daftar opsi barang ke elemen dropdown HTML dengan DOM aman (tanpa innerHTML)
function renderDropdown(data) {
    const list = document.getElementById("dropdownBarang");
    if (!list) return;
    list.innerHTML = '';
    dropdownData = data;
    activeDropdownIndex = -1;
    if (!data || data.length === 0) {
        const empty = document.createElement('div');
        empty.className = 'dropdown-empty';
        empty.textContent = 'Barang tidak ditemukan. Tambahkan lewat kotak oranye di atas.';
        list.appendChild(empty);
        list.style.display = 'block';
        return;
    }
    list.style.display = 'block';
    data.slice().sort(function (a, b) {
        return a.nama.localeCompare(b.nama, 'id');
    }).forEach(function (item, idx) {
        const row = document.createElement('div');
        row.className = 'dropdown-item';
        row.setAttribute('role', 'option');
        const nameSpan = document.createElement('span');
        nameSpan.className = 'dropdown-name';
        nameSpan.textContent = item.nama;
        const stockSpan = document.createElement('span');
        stockSpan.className = 'dropdown-stock';
        stockSpan.textContent = (parseInt(item.pcs, 10) || 0) + ' PCS';
        const delBtn = document.createElement('button');
        delBtn.type = 'button';
        delBtn.className = 'btn-del-list';
        delBtn.title = 'Hapus dari master barang';
        delBtn.setAttribute('aria-label', 'Hapus ' + item.nama + ' dari master barang');
        delBtn.textContent = '×';
        delBtn.addEventListener('click', function (ev) {
            ev.stopPropagation();
            hapusHistory(item.nama);
        });
        row.addEventListener('mouseenter', function () { setDropdownActive(idx); });
        row.addEventListener('click', function () { setPilihan(item.nama); });
        row.appendChild(nameSpan);
        row.appendChild(stockSpan);
        row.appendChild(delBtn);
        list.appendChild(row);
    });
}

// Menyaring daftar nama barang sesuai kata kunci yang diketik user
function filterBarang() {
    const input = document.getElementById("search-box");
    if (!input) return;
    const key = input.value.toLowerCase().trim();
    if (key === '') {
        renderDropdown(masterBrg);
        return;
    }
    const filtered = masterBrg.filter(function (i) {
        return i.nama.toLowerCase().includes(key);
    });
    renderDropdown(filtered);
}

function tampilkanSemua() {
    renderDropdown(masterBrg);
}

// Mengisi input form nama barang ketika item dropdown dipilih
function setPilihan(val) {
    const input = document.getElementById("search-box");
    if (input) input.value = val;
    hideDropdown();
}

// Menambahkan nama barang baru beserta stok awal PCS ke database master via API POST
async function tambahKeMaster() {
    const inputBaru = document.getElementById("inputBaru");
    const inputPcs = document.getElementById("inputPcsBaru");
    const nama = inputBaru ? inputBaru.value.trim() : '';
    const pcsRaw = inputPcs ? inputPcs.value.trim() : '';
    if (!nama) {
        showToast('Nama barang wajib diisi.', 'error');
        if (inputBaru) inputBaru.focus();
        return;
    }
    if (!/^\d+$/.test(pcsRaw)) {
        showToast('PCS harus berupa angka bulat 0 atau lebih.', 'error');
        if (inputPcs) inputPcs.focus();
        return;
    }
    try {
        const formData = new FormData();
        formData.append('csrf_token', csrfToken);
        formData.append('nama', nama);
        formData.append('pcs', pcsRaw);
        formData.append('action', 'add');
        const resp = await fetch('api_master_barang.php', {
            method: 'POST',
            credentials: 'same-origin',
            body: formData
        });
        const res = await resp.json().catch(function () { return {}; });
        if (resp.ok && res.status === 'success') {
            await loadMaster();
            inputBaru.value = "";
            if (inputPcs) inputPcs.value = "0";
            showToast(res.message || 'Barang berhasil ditambahkan ke master.', 'success');
            setPilihan(nama);
        } else {
            showToast(res.message || 'Gagal menyimpan barang.', 'error');
        }
    } catch (e) {
        showToast('Gagal terhubung ke server.', 'error');
    }
}

// Menghapus barang dari daftar master via API POST
async function hapusHistory(nama) {
    if (!confirm('Hapus "' + nama + '" dari master barang?')) return;
    try {
        const formData = new FormData();
        formData.append('csrf_token', csrfToken);
        formData.append('nama', nama);
        formData.append('action', 'delete');
        const resp = await fetch('api_master_barang.php', {
            method: 'POST',
            credentials: 'same-origin',
            body: formData
        });
        const res = await resp.json().catch(function () { return {}; });
        if (resp.ok && res.status === 'success') {
            await loadMaster();
            filterBarang();
            showToast(res.message || 'Barang berhasil dihapus dari master.', 'success');
        } else {
            showToast(res.message || 'Gagal menghapus barang.', 'error');
        }
    } catch (e) {
        showToast('Gagal terhubung ke server.', 'error');
    }
}

// Setup event listener autocomplete & tombol master
(function () {
    const searchBox = document.getElementById("search-box");
    const btnMaster = document.getElementById("btnTambahMaster");
    const inputBaru = document.getElementById("inputBaru");
    if (searchBox) {
        searchBox.addEventListener('focus', tampilkanSemua);
        searchBox.addEventListener('input', filterBarang);
        searchBox.addEventListener('keydown', function (e) {
            const list = document.getElementById("dropdownBarang");
            if (!list || list.style.display === 'none') return;
            if (e.key === 'Escape') {
                hideDropdown();
            } else if (e.key === 'ArrowDown') {
                e.preventDefault();
                const count = list.querySelectorAll('.dropdown-item').length;
                if (count > 0) setDropdownActive((activeDropdownIndex + 1) % count);
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                const count = list.querySelectorAll('.dropdown-item').length;
                if (count > 0) setDropdownActive((activeDropdownIndex - 1 + count) % count);
            } else if (e.key === 'Enter' && activeDropdownIndex >= 0) {
                e.preventDefault();
                const sorted = dropdownData.slice().sort(function (a, b) {
                    return a.nama.localeCompare(b.nama, 'id');
                });
                if (sorted[activeDropdownIndex]) setPilihan(sorted[activeDropdownIndex].nama);
            }
        });
    }
    if (btnMaster) btnMaster.addEventListener('click', tambahKeMaster);
    if (inputBaru) {
        inputBaru.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                tambahKeMaster();
            }
        });
    }
    document.addEventListener('click', function (e) {
        if (!e.target.closest('.autocomplete-field')) hideDropdown();
    });
    document.querySelectorAll('.delete-muatan-form').forEach(function (form) {
        form.addEventListener('submit', function (e) {
            const nama = form.getAttribute('data-nama') || '';
            if (!confirm('Hapus item "' + nama + '" dari muatan?')) {
                e.preventDefault();
            }
        });
    });
})();

loadMaster();
</script>
        </div>
    </div>
</div>

</body>
</html>

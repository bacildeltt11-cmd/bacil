<?php
// Kode di bawah digunakan untuk memuat helper koneksi database MongoDB
require_once 'koneksi_mongodb.php';

// Kode di bawah digunakan untuk memuat fungsi utilitas seperti verifikasi CSRF dan sanitasi input
require_once 'functions.php';

// Kode di bawah digunakan untuk memulai session jika belum berjalan
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
 
// Menetapkan format respon endpoint ini sebagai JSON
header('Content-Type: application/json; charset=utf-8');

// Helper untuk mengirim respon JSON dengan kode status HTTP yang sesuai
function respond_json($data, $statusCode = 200) {
    http_response_code($statusCode);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

// Kode di bawah digunakan untuk memvalidasi otentikasi login pengguna sebelum memproses API
if (!isset($_SESSION['login_rifqy'])) {
    respond_json(['status' => 'error', 'message' => 'Unauthorized'], 401);
}

$is_boss = ($_SESSION['login_rifqy'] === 'Boss');
$action = $_GET['action'] ?? $_POST['action'] ?? '';
$method = $_SERVER['REQUEST_METHOD'];

// Aksi baca: mengambil daftar master barang (nama dan stok PCS)
if ($action === 'get' && $method === 'GET') {
    ensureDefaultMasterBarang();
    $docs = findDocuments("master_barang", [], ['sort' => ['nama' => 1]]);
    $items = [];
    foreach ($docs as $d) {
        $arr = (array)$d;
        if (!empty($arr['nama'])) {
            $items[] = [
                'nama' => (string)$arr['nama'],
                'pcs' => (int)($arr['pcs'] ?? 0)
            ];
        }
    }
    respond_json($items);
}

// Aksi yang mengubah data wajib memakai POST, hanya untuk Admin/Operator, dan wajib token CSRF
if ($action === 'add' || $action === 'delete') {
    if ($method !== 'POST') {
        respond_json(['status' => 'error', 'message' => 'Metode tidak diizinkan. Gunakan POST.'], 405);
    }
    if ($is_boss) {
        respond_json(['status' => 'error', 'message' => 'Akses ditolak. Hanya Admin/Operator yang dapat mengubah master barang.'], 403);
    }
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        respond_json(['status' => 'error', 'message' => 'CSRF token tidak valid.'], 403);
    }
}

// Menambahkan master barang baru beserta stok awal PCS
if ($action === 'add') {
    $nama = sanitize_string($_POST['nama'] ?? '', 100);
    $pcsRaw = $_POST['pcs'] ?? 0;
    $pcs = filter_var($pcsRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

    if ($nama === '' || $nama === false) {
        respond_json(['status' => 'error', 'message' => 'Nama barang wajib diisi (maksimal 100 karakter).'], 422);
    }
    if ($pcs === false) {
        respond_json(['status' => 'error', 'message' => 'Jumlah PCS harus berupa angka bulat 0 atau lebih.'], 422);
    }

    $regex = new MongoDB\BSON\Regex('^' . preg_quote($nama, '/') . '$', 'i');
    $exist = findOneDocument("master_barang", ['nama' => $regex]);
    if ($exist) {
        respond_json(['status' => 'exists', 'message' => 'Barang sudah terdaftar.'], 409);
    }

    try {
        insertDocument("master_barang", ['nama' => $nama, 'pcs' => (int)$pcs]);
        respond_json(['status' => 'success', 'message' => 'Barang berhasil ditambahkan.', 'data' => ['nama' => $nama, 'pcs' => (int)$pcs]]);
    } catch (\Throwable $e) {
        // Menangani kemungkinan duplikat akibat request bersamaan
        $exist = findOneDocument("master_barang", ['nama' => $regex]);
        if ($exist) {
            respond_json(['status' => 'exists', 'message' => 'Barang sudah terdaftar.'], 409);
        }
        error_log("Gagal menambah master barang: " . $e->getMessage());
        respond_json(['status' => 'error', 'message' => 'Gagal menyimpan barang ke database.'], 500);
    }
}

// Menghapus master barang berdasarkan nama (hanya POST + CSRF)
if ($action === 'delete') {
    $nama = sanitize_string($_POST['nama'] ?? '', 100);
    if ($nama === '' || $nama === false) {
        respond_json(['status' => 'error', 'message' => 'Nama barang wajib diisi.'], 422);
    }
    $regex = new MongoDB\BSON\Regex('^' . preg_quote($nama, '/') . '$', 'i');
    $deleted = deleteDocument("master_barang", ['nama' => $regex]);
    if ($deleted > 0) {
        respond_json(['status' => 'success', 'message' => 'Barang berhasil dihapus.']);
    }
    respond_json(['status' => 'error', 'message' => 'Barang tidak ditemukan.'], 404);
}

// Respon jika aksi atau metode tidak dikenali
respond_json(['status' => 'error', 'message' => 'Aksi atau metode tidak valid.'], 400);
?>

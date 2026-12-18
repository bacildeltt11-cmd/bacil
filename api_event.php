<?php
// Kode di bawah digunakan untuk memulai output buffering agar tidak ada teks atau spasi yang keluar sebelum header JSON
ob_start();
// Menonaktifkan laporan error bawaan PHP ke output agar tidak merusak format respon JSON
error_reporting(0);
ini_set('display_errors', '0');

// Kode di bawah digunakan untuk menghubungkan skrip ke database MongoDB dan memuat fungsi helper
require_once 'koneksi_mongodb.php';
require_once 'functions.php';

// Kode di bawah digunakan untuk memulai session jika belum aktif
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Kode di bawah digunakan untuk menetapkan header konten respon sebagai JSON dengan encoding UTF-8
header('Content-Type: application/json; charset=utf-8');

// Kode di bawah adalah fungsi helper untuk membersihkan buffer, mengatur status HTTP, dan mengirim data JSON
function sendJson($data, $code = 200) {
    if (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

// Kode di bawah digunakan untuk memverifikasi apakah pengguna sudah login ke sistem
if (!isset($_SESSION['login_rifqy'])) {
    sendJson(['error' => 'Unauthorized'], 401);
}

// Kode di bawah digunakan untuk membatasi aksi API kalender jadwal hanya untuk pengguna dengan role 'Boss'
if ($_SESSION['login_rifqy'] !== 'Boss') {
    sendJson(['error' => 'Forbidden'], 403);
}

// Kode di bawah digunakan untuk mendeteksi metode HTTP (GET atau POST) yang dikirimkan oleh klien
$method = $_SERVER['REQUEST_METHOD'];

switch ($method) {
    // Penanganan permintaan GET: Mengambil detail satu jadwal manifest berdasarkan ID
    case 'GET':
        $id = $_GET['id'] ?? null;
        if (!is_valid_object_id($id)) {
            sendJson(['error' => 'ID tidak valid'], 400);
        }

        try {
            // Mencari dokumen manifest di MongoDB berdasarkan ObjectId
            $event = findOneDocument("manifest", ['_id' => new MongoDB\BSON\ObjectId($id)]);
            if ($event) {
                $arr = (array)$event;
                // Mengirimkan detail data jadwal ke klien
                sendJson([
                    'success' => true,
                    'data' => [
                        'id' => (string)$arr['_id'],
                        'kapal' => $arr['kapal'] ?? '',
                        'tanggal' => $arr['tanggal'] ?? '',
                        'tujuan' => $arr['tujuan'] ?? '',
                        'jenis' => $arr['jenis'] ?? '',
                        'nopol' => $arr['nopol'] ?? '',
                        'jam' => $arr['jam'] ?? '',
                        'status' => $arr['status'] ?? 'Menunggu'
                    ]
                ]);
            }
            sendJson(['error' => 'Event not found'], 404);
        } catch (\Throwable $e) {
            error_log("API event GET error: " . $e->getMessage());
            sendJson(['error' => 'Server error'], 500);
        }
        break;

    // Penanganan permintaan POST: Menambah, mengedit, atau menghapus jadwal manifest
    case 'POST':
        // Membaca payload input berupa JSON dari request body
        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input) || empty($input)) $input = $_POST;

        // Memvalidasi token CSRF untuk mencegah serangan Cross-Site Request Forgery
        if (!verify_csrf_token($input['csrf_token'] ?? '')) {
            sendJson(['error' => 'CSRF token invalid'], 403);
        }

        $action = $input['action'] ?? '';

        // Penanganan aksi tambah atau edit jadwal
        if ($action === 'add_event' || $action === 'edit_event') {
            $isEdit = ($action === 'edit_event');
            $id = $isEdit ? ($input['event_id'] ?? null) : null;

            if ($isEdit && !is_valid_object_id($id)) {
                sendJson(['error' => 'Event ID tidak valid'], 400);
            }

            // Sanitasi dan validasi seluruh data input dari form kalender
            $kapal = sanitize_string($input['kapal'] ?? '', 100);
            $tanggal = is_string($input['tanggal'] ?? null) ? trim($input['tanggal']) : '';
            $tujuan = sanitize_string($input['tujuan'] ?? '', 150);
            $jenis = sanitize_string($input['jenis'] ?? '', 20);
            $nopol = sanitize_string($input['nopol'] ?? '', 20);
            $jam = is_string($input['jam'] ?? null) ? trim($input['jam']) : '';

            $errors = [];
            if (empty($kapal)) $errors[] = "Nama kapal harus diisi (maksimal 100 karakter)";
            if (empty($tanggal) || !validate_date($tanggal)) $errors[] = "Format tanggal tidak valid";
            if (empty($tujuan)) $errors[] = "Tujuan harus diisi (maksimal 150 karakter)";
            if (empty($jenis)) $errors[] = "Jenis kendaraan harus diisi (maksimal 20 karakter)";
            if (empty($nopol)) $errors[] = "Nomor polisi harus diisi (maksimal 20 karakter)";
            if (empty($jam) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $jam)) $errors[] = "Jam berangkat harus diisi dengan format yang valid";

            if (!empty($errors)) {
                sendJson(['error' => implode('<br>', $errors)], 400);
            }

            $data = [
                "kapal" => $kapal,
                "tanggal" => $tanggal,
                "tujuan" => $tujuan,
                "jenis" => $jenis,
                "nopol" => $nopol,
                "jam" => $jam
            ];

            try {
                if ($isEdit) {
                    $existing = findOneDocument("manifest", ['_id' => new MongoDB\BSON\ObjectId($id)]);
                    if (!$existing) {
                        sendJson(['error' => 'Jadwal tidak ditemukan'], 404);
                    }
                    $data['created_by'] = $existing->created_by ?? 'Boss';
                    updateDocument("manifest", ['_id' => new MongoDB\BSON\ObjectId($id)], ['$set' => $data]);
                    sendJson(['success' => true, 'message' => 'Jadwal berhasil diperbarui']);
                } else {
                    $data['created_by'] = 'Boss';
                    $newId = insertDocument("manifest", $data);
                    if ($newId) {
                        sendJson(['success' => true, 'message' => 'Jadwal berhasil ditambahkan', 'id' => $newId]);
                    }
                    sendJson(['error' => 'Gagal menambahkan jadwal'], 500);
                }
            } catch (\Throwable $e) {
                error_log("API event POST error: " . $e->getMessage());
                sendJson(['error' => 'Gagal menyimpan jadwal karena kesalahan server'], 500);
            }
        }

        // Penanganan aksi hapus jadwal manifest (termasuk muatan dan pengembalian stok)
        if ($action === 'delete_event') {
            $event_id = $input['event_id'] ?? null;
            if (!is_valid_object_id($event_id)) {
                sendJson(['error' => 'Event ID tidak valid'], 400);
            }
            try {
                $existing = findOneDocument("manifest", ['_id' => new MongoDB\BSON\ObjectId($event_id)]);
                if (!$existing) {
                    sendJson(['error' => 'Jadwal tidak ditemukan'], 404);
                }
                deleteManifestWithItems($event_id);
                sendJson(['success' => true, 'message' => 'Jadwal berhasil dihapus']);
            } catch (\Throwable $e) {
                error_log("API event delete error: " . $e->getMessage());
                sendJson(['error' => 'Gagal menghapus jadwal'], 500);
            }
        }

        sendJson(['error' => 'Aksi tidak valid'], 400);
        break;

    // Respon jika metode HTTP tidak diizinkan
    default:
        sendJson(['error' => 'Method not allowed'], 405);
}
?>

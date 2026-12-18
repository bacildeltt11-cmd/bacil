<?php
// Kode di bawah digunakan untuk memuat helper koneksi database MongoDB
require_once 'koneksi_mongodb.php';

// Kode di bawah digunakan untuk memuat file fungsi utilitas (sanitasi, CSRF, dll.)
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

// Kode di bawah digunakan untuk memeriksa level hak akses user aktif (Boss atau Operator/Admin)
$is_boss = isset($_SESSION['login_rifqy']) && $_SESSION['login_rifqy'] === 'Boss';
$is_admin = !$is_boss;

// Kode di bawah digunakan untuk memproses penambahan jenis barang baru (hanya role Admin/Operator)
if ($is_admin && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_barang'])) {
    // Memverifikasi token CSRF demi keamanan request form
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $_SESSION['error'] = 'Sesi keamanan tidak valid. Silakan muat ulang halaman.';
        header("Location: daftar_barang.php");
        exit;
    }
    $nama = sanitize_string($_POST['nama_barang'] ?? '', 100);
    $pcs = filter_var($_POST['pcs'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    if ($nama === '' || $nama === false) {
        $_SESSION['error'] = 'Nama barang tidak boleh kosong (maksimal 100 karakter).';
    } elseif ($pcs === false) {
        $_SESSION['error'] = 'Jumlah PCS harus berupa angka bulat 0 atau lebih.';
    } else {
        // Cek apakah nama barang sudah ada di master_barang (tidak membedakan huruf besar/kecil)
        $exist = findOneDocument("master_barang", [
            'nama' => new MongoDB\BSON\Regex('^' . preg_quote($nama, '/') . '$', 'i')
        ]);
        if (!$exist) {
            try {
                insertDocument("master_barang", ['nama' => $nama, 'pcs' => (int)$pcs]);
                $_SESSION['success_msg'] = 'Daftar barang berhasil ditambahkan';
            } catch (\Throwable $e) {
                error_log("Gagal menambah barang: " . $e->getMessage());
                $_SESSION['error'] = 'Gagal menambahkan barang ke database.';
            }
        } else {
            $_SESSION['error'] = 'Barang sudah terdaftar.';
        }
    }
    header("Location: daftar_barang.php");
    exit;
}

// Kode di bawah digunakan untuk memproses penghapusan barang dari master via POST + CSRF
if ($is_admin && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_barang'])) {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $_SESSION['error'] = 'Sesi keamanan tidak valid. Silakan muat ulang halaman.';
        header("Location: daftar_barang.php");
        exit;
    }
    $nama = sanitize_string($_POST['nama_barang'] ?? '', 100);
    if ($nama !== '' && $nama !== false) {
        $deleted = deleteDocument("master_barang", ['nama' => $nama]);
        if ($deleted > 0) {
            $_SESSION['success_msg'] = 'Barang berhasil dihapus dari daftar.';
        } else {
            $_SESSION['error'] = 'Barang tidak ditemukan atau sudah dihapus.';
        }
    } else {
        $_SESSION['error'] = 'Nama barang tidak valid.';
    }
    header("Location: daftar_barang.php");
    exit;
}

// Kode di bawah digunakan untuk memproses pengubahan (update) jumlah PCS stok master barang
if ($is_admin && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_barang'])) {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $_SESSION['error'] = 'Sesi keamanan tidak valid. Silakan muat ulang halaman.';
        header("Location: daftar_barang.php");
        exit;
    }
    $nama = sanitize_string($_POST['nama_barang'] ?? '', 100);
    $pcs  = filter_var($_POST['pcs'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    if ($nama === '' || $nama === false) {
        $_SESSION['error'] = 'Nama barang tidak valid.';
    } elseif ($pcs === false) {
        $_SESSION['error'] = 'Jumlah PCS harus berupa angka bulat 0 atau lebih.';
    } else {
        $existing = findOneDocument("master_barang", [
            'nama' => new MongoDB\BSON\Regex('^' . preg_quote($nama, '/') . '$', 'i')
        ]);
        if ($existing) {
            updateDocument("master_barang", ['_id' => $existing->_id], ['$set' => ['pcs' => (int)$pcs]]);
            $_SESSION['success_msg'] = "PCS untuk barang '$nama' berhasil diubah.";
        } else {
            $_SESSION['error'] = "Barang tidak ditemukan untuk diedit.";
        }
    }
    header("Location: daftar_barang.php");
    exit;
}

// Memastikan master barang default sudah tersimpan di database bila masih kosong
ensureDefaultMasterBarang();

// Kode di bawah digunakan untuk mengambil semua master barang dari MongoDB terurut abjad
$docs = findDocuments("master_barang", [], ['sort' => ['nama' => 1]]);
$barang_list = [];
foreach ($docs as $d) {
    $arr = (array)$d;
    if (!empty($arr['nama'])) {
        $barang_list[] = ['nama' => (string)$arr['nama'], 'pcs' => (int)($arr['pcs'] ?? 0)];
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Daftar Barang - CV. MANUNGGAL</title>
    <!-- Memuat file style CSS -->
    <link rel="stylesheet" href="style.css">
    <style>
        .container-barang { background:#fff; padding:24px; border-radius:16px; border:1px solid var(--border-color); margin-top:20px; box-shadow:0 4px 18px rgba(10,77,191,0.04); }
        .barang-toolbar { display:flex; justify-content:space-between; align-items:center; margin-bottom:16px; flex-wrap:wrap; gap:12px; }
        .barang-toolbar h4 { margin:0; color:var(--primary-blue); font-size:16px; }
        .search-box-wrap { position:relative; max-width:320px; width:100%; }
        .search-box-wrap .form-control { padding-left:38px; border-radius:20px; }
        .search-box-wrap .search-icon { position:absolute; left:13px; top:50%; transform:translateY(-50%); color:#888; font-size:14px; pointer-events:none; }
        .barang-table th, .barang-table td { text-align:left; }
        .barang-table th:last-child, .barang-table td:last-child { text-align:center; }
        .barang-table .pcs-badge { background:#f1f5f9; padding:4px 10px; border-radius:6px; font-weight:700; display:inline-block; }
        .inline-form { display:inline-flex; margin:0; }
        .add-barang-box { background:#fff8e1; border-left:5px solid #ff9800; padding:18px 20px; border-radius:12px; margin-bottom:20px; }
        .add-barang-box strong { color:#e65100; font-size:15px; }
        .add-barang-form { margin-top:12px; display:flex; gap:10px; align-items:center; flex-wrap:wrap; }
        .add-barang-form .form-control { flex:1; min-width:140px; }
        .add-barang-form .btn { min-width:160px; }
        .empty-search-msg { color:#888; text-align:center; padding:20px; }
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
    <h3 class="header-title">📦 Daftar Barang Master</h3>
    <?php
    // Menampilkan pesan error jika ada
    if (isset($_SESSION['error'])) {
        echo '<div class="alert alert-danger" role="alert">' . format_flash($_SESSION['error']) . '</div>';
        unset($_SESSION['error']);
    }
    // Menampilkan notifikasi popup jika operasi penambahan/pengubahan sukses
    if (isset($_SESSION['success_msg'])) {
        echo '<script>window.__barangSuccess = ' . json_encode($_SESSION['success_msg'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) . ';</script>';
        unset($_SESSION['success_msg']);
    }
    ?>

    <!-- Kotak Form Tambah Barang Baru khusus untuk role Admin -->
    <?php if ($is_admin): ?>
    <div class="add-barang-box">
        <strong>➕ Tambah Barang Baru</strong>
        <form method="POST" class="add-barang-form">
            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
            <input type="text" name="nama_barang" class="form-control" placeholder="Contoh: Durian, Jeruk, dll" maxlength="100" required autocomplete="off">
            <input type="number" name="pcs" class="form-control" placeholder="PCS (angka)" min="0" step="1" required inputmode="numeric" style="max-width:150px;">
            <button type="submit" name="add_barang" class="btn btn-primary">+ Tambah ke Daftar</button>
        </form>
        <small style="color:#856404; display:block; margin-top:8px; font-size:12px;">Admin dapat menambahkan nama barang baru yang akan tersedia untuk dipilih saat input muatan.</small>
    </div>
    <?php else: ?>
    <!-- Pesan informasi untuk role Boss yang hanya bertindak sebagai pemantau -->
    <div style="background:#f0f4f8; padding:14px 18px; border-radius:10px; margin-bottom:20px; font-size:13px; color:#555;">
        <strong>Mode Monitoring (Boss)</strong> — Daftar ini hanya untuk dilihat. Penambahan barang baru hanya dapat dilakukan oleh Admin.
    </div>
    <?php endif; ?>

    <!-- Kontainer tabel daftar master barang -->
    <div class="container-barang">
        <div class="barang-toolbar">
            <h4>Daftar Barang yang Tersedia (<?= count($barang_list) ?>)</h4>
            <!-- Input pencarian barang secara realtime (JS live filter) -->
            <div class="search-box-wrap">
                <span class="search-icon">🔍</span>
                <input type="text" id="search-barang" class="form-control" placeholder="Cari nama barang..." autocomplete="off">
            </div>
        </div>

        <?php if (!empty($barang_list)): ?>
        <div class="table-scroll-hint"><span class="hint-icon">👈</span> Geser tabel ke samping untuk melihat data lengkap <span class="hint-icon">👉</span></div>
        <div class="table-wrapper">
        <table id="barang-table" class="table-custom barang-table">
            <thead>
                <tr>
                    <th>Nama Barang</th>
                    <th>PCS</th>
                    <?php if ($is_admin): ?><th>Aksi</th><?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($barang_list as $item): ?>
                <tr data-name="<?= e(strtolower($item['nama'])) ?>">
                    <td style="font-weight:600;"><?= e($item['nama']) ?></td>
                    <td><span class="pcs-badge"><?= e($item['pcs']) ?></span></td>
                    <?php if ($is_admin): ?>
                    <td>
                        <div class="action-btn-group">
                            <!-- Tombol membuka modal edit stok PCS barang -->
                            <button type="button" class="btn-pill btn-pill-edit btn-edit-barang" data-nama="<?= e($item['nama']) ?>" data-pcs="<?= e($item['pcs']) ?>" title="Edit PCS">✏️ Edit</button>
                            <!-- Form hapus barang dari master list (POST + CSRF) -->
                            <form method="POST" class="inline-form delete-barang-form" data-nama="<?= e($item['nama']) ?>">
                                <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                                <input type="hidden" name="nama_barang" value="<?= e($item['nama']) ?>">
                                <button type="submit" name="delete_barang" value="1" class="btn-pill btn-pill-del" title="Hapus Barang">🗑️ Hapus</button>
                            </form>
                        </div>
                    </td>
                    <?php endif; ?>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php else: ?>
        <p style="color:#888; padding:20px; text-align:center;">Belum ada daftar barang.</p>
        <?php endif; ?>
    </div>

    <!-- Modal Popup Form Edit Stok PCS Barang -->
    <?php if ($is_admin): ?>
    <div id="edit_modal" class="modal-overlay" style="display:none;" role="dialog" aria-modal="true" aria-labelledby="edit_modal_title">
        <div class="modal">
            <div class="modal-header">
                <h4 id="edit_modal_title">✏️ Edit Stok Barang</h4>
                <button type="button" class="modal-close-x" id="edit_modal_x" aria-label="Tutup modal">✕</button>
            </div>
            <div class="modal-body">
                <form id="edit_form" method="POST">
                    <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                    <div class="form-group">
                        <label for="edit_nama_barang">Nama Barang</label>
                        <input type="text" id="edit_nama_barang" name="nama_barang" class="form-control" placeholder="Nama Barang" value="" required readonly>
                    </div>
                    <div class="form-group">
                        <label for="edit_pcs">Jumlah PCS</label>
                        <input type="number" id="edit_pcs" name="pcs" class="form-control" placeholder="PCS (angka)" min="0" step="1" inputmode="numeric" required value="">
                    </div>
                    <div class="modal-actions">
                        <button type="submit" name="update_barang" class="btn btn-primary">Simpan Perubahan</button>
                        <button type="button" id="edit_close" class="modal-close-btn">Batal</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>
</div>
</div>

<script>
// Menampilkan popup sukses dengan aman (tanpa innerHTML untuk pesan)
function showSuccessPopup(message) {
    var popup = document.createElement('div');
    popup.className = 'success-popup';
    popup.setAttribute('role', 'status');
    var check = document.createElement('span');
    check.className = 'check';
    check.textContent = '✅';
    var text = document.createElement('span');
    text.textContent = message;
    popup.appendChild(check);
    popup.appendChild(text);
    document.body.appendChild(popup);
    setTimeout(function () {
        if (popup && popup.parentNode) popup.parentNode.removeChild(popup);
    }, 2000);
}

// Pengelolaan modal edit stok, konfirmasi hapus, dan pencarian daftar barang
(function () {
    var modal = document.getElementById('edit_modal');
    var form = document.getElementById('edit_form');
    var namaInput = document.getElementById('edit_nama_barang');
    var pcsInput = document.getElementById('edit_pcs');
    var lastFocused = null;

    function openModal(nama, pcs, trigger) {
        if (!modal || !form) return;
        lastFocused = trigger || document.activeElement;
        if (namaInput) namaInput.value = nama;
        if (pcsInput) pcsInput.value = pcs;
        modal.style.display = 'flex';
        setTimeout(function () {
            if (pcsInput) {
                pcsInput.focus();
                pcsInput.select();
            }
        }, 50);
    }

    function closeModal() {
        if (!modal) return;
        modal.style.display = 'none';
        if (lastFocused && typeof lastFocused.focus === 'function') {
            lastFocused.focus();
        }
    }

    // Tombol edit pada tiap baris membuka modal dan mengisi data barang
    document.querySelectorAll('.btn-edit-barang').forEach(function (btn) {
        btn.addEventListener('click', function () {
            openModal(this.getAttribute('data-nama') || '', this.getAttribute('data-pcs') || '0', this);
        });
    });

    if (modal) {
        var closeBtn = document.getElementById('edit_close');
        if (closeBtn) closeBtn.addEventListener('click', closeModal);
        var closeX = document.getElementById('edit_modal_x');
        if (closeX) closeX.addEventListener('click', closeModal);

        // Klik area gelap di luar modal menutup modal
        modal.addEventListener('click', function (e) {
            if (e.target === modal) closeModal();
        });

        // Tombol Escape menutup modal
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && modal.style.display !== 'none') closeModal();
        });
    }

    // Validasi jumlah PCS sebelum form edit dikirim
    if (form) {
        form.addEventListener('submit', function (e) {
            if (!pcsInput) return;
            var val = pcsInput.value.trim();
            var num = Number(val);
            if (val === '' || !isFinite(num) || Math.floor(num) !== num || num < 0) {
                e.preventDefault();
                alert('Jumlah PCS harus berupa angka bulat 0 atau lebih.');
                pcsInput.focus();
            }
        });
    }

    // Minta konfirmasi sebelum menghapus barang dari daftar
    document.querySelectorAll('.delete-barang-form').forEach(function (delForm) {
        delForm.addEventListener('submit', function (e) {
            var nama = delForm.getAttribute('data-nama') || 'barang ini';
            if (!confirm('Hapus "' + nama + '" dari daftar?')) {
                e.preventDefault();
            }
        });
    });

    // Pencarian realtime daftar barang
    var searchInput = document.getElementById('search-barang');
    if (searchInput) {
        searchInput.addEventListener('input', function (e) {
            var searchTerm = e.target.value.toLowerCase();
            var table = document.getElementById('barang-table');
            if (!table) return;
            var rows = table.querySelectorAll('tbody tr');
            var hasVisible = false;
            rows.forEach(function (row) {
                var name = row.getAttribute('data-name') || '';
                if (name.includes(searchTerm)) {
                    row.style.display = '';
                    hasVisible = true;
                } else {
                    row.style.display = 'none';
                }
            });
            var emptyMsg = document.getElementById('empty-search-msg');
            if (!hasVisible && searchTerm !== '') {
                if (!emptyMsg) {
                    emptyMsg = document.createElement('p');
                    emptyMsg.id = 'empty-search-msg';
                    emptyMsg.className = 'empty-search-msg';
                    table.parentNode.parentNode.appendChild(emptyMsg);
                }
                emptyMsg.textContent = 'Barang "' + e.target.value + '" tidak ditemukan.';
                emptyMsg.style.display = 'block';
            } else if (emptyMsg) {
                emptyMsg.style.display = 'none';
            }
        });
    }
})();

if (window.__barangSuccess) {
    setTimeout(function () { showSuccessPopup(window.__barangSuccess); }, 350);
}
</script>
</body>
</html>

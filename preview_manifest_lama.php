<?php
// Kode di bawah digunakan untuk memuat file koneksi MongoDB dan file utilitas fungsi
require_once 'koneksi_mongodb.php';
require_once 'functions.php';

// Kode di bawah digunakan untuk memulai session jika belum aktif
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Kode di bawah digunakan untuk memvalidasi login pengguna; jika belum login, dialihkan ke halaman login
if (!isset($_SESSION['login_rifqy'])) {
    $_SESSION['error'] = 'Silakan login terlebih dahulu.';
    header("Location: login.php");
    exit;
}

// Kode di bawah digunakan untuk mengambil parameter ID manifest dari URL; jika tidak ada, redirect ke data.php
if (!isset($_GET['id']) || $_GET['id'] === '') {
    $_SESSION['error'] = 'ID manifest tidak ditemukan.';
    header("Location: data.php");
    exit;
}
if (!is_scalar($_GET['id']) || !is_valid_object_id((string)$_GET['id'])) {
    $_SESSION['error'] = 'ID manifest tidak valid.';
    header("Location: data.php");
    exit;
}
$id_manifest = (string)$_GET['id'];

// Kode di bawah digunakan untuk mengambil data header manifest dari MongoDB berdasarkan ObjectId
try {
    $h_obj = findOneDocument("manifest", ['_id' => new MongoDB\BSON\ObjectId($id_manifest)]);
} catch (\Throwable $e) {
    $h_obj = null;
}
if (!$h_obj) {
    $_SESSION['error'] = 'Manifest tidak ditemukan atau sudah dihapus.';
    header("Location: data.php");
    exit;
}
$h = (array)$h_obj;

$total_hitung_otomatis = 0;
$muatan_docs = findDocuments("muatan", ["id_manifest" => $id_manifest]);
foreach ($muatan_docs as $row_obj) {
    $row_arr = (array)$row_obj;
    $total_hitung_otomatis += (float)($row_arr['ton'] ?? 0);
}
$angka_manual = $h['total_ton_manual'] ?? '';
$total_tampil = (is_numeric($angka_manual) && (float)$angka_manual != 0.0) ? (float)$angka_manual : $total_hitung_otomatis;
$total_text = rtrim(rtrim(number_format((float)$total_tampil, 2, '.', ''), '0'), '.');
if ($total_text === '') $total_text = '0';
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Preview Manifest - CV. MANUNGGAL</title>
    <!-- Memuat file CSS utama untuk styling elemen antarmuka -->
    <link rel="stylesheet" href="style.css">
<style>
/* Kode styling CSS untuk mensimulasikan tampilan lembar kertas cetak A4 */
@page {
    size: A4 portrait;
    margin: 12mm;
}
body { font-family: 'Segoe UI', Arial, sans-serif; background: var(--bg-color) !important; margin: 0; padding: 0; }
.kertas { background: #fff; padding: 50px; max-width: 850px; margin: 0 auto 40px auto; border-radius: 8px; box-shadow: 0 10px 40px rgba(0,0,0,0.1); border: 1px solid #ddd; }
.header { text-align:center; margin-bottom:30px; padding:30px; background:#0a4dbf; color:#fff; border-radius:12px; }
.header h2{margin:0; font-size: 24px; letter-spacing: 1px;} .header h3{margin-top:10px; font-weight:normal; color:#ffcc80; letter-spacing: 2px; text-transform: uppercase;}
.info{line-height:2; margin-bottom:30px; background:#fff; padding:25px; border-left:6px solid #0a4dbf; border-radius:10px; border: 1px solid #eee;}
table{width:100%;border-collapse:collapse;background:#fff;}
th{background:#0a4dbf;color:#fff; border: 1px solid #000; padding: 12px;}
th,td{border:1px solid #000;padding:10px;text-align:center;}
.total-row td{font-weight:bold;background:#fff3e0;}
.footer{margin-top:60px; display:flex; justify-content:flex-end;}
.footer-content{text-align:center;}
.hormat{margin:15px 0 50px 0;}
.actions {
    margin-top: 30px;
    display: flex;
    justify-content: center;
    gap: 15px;
    padding-bottom: 50px;
    flex-wrap: wrap;
}
.btn-print, .btn-back, .btn-next {
    padding: 12px 25px;
    border-radius: 30px;
    font-weight: bold;
    text-decoration: none;
    cursor: pointer;
    border: none;
    transition: all 0.3s;
    font-size: 14px;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
}
.btn-print { background: #fff; border: 1px solid var(--primary-blue); color: var(--primary-blue); }
.btn-print:hover { background: var(--light-blue); }
.btn-back { background: #666; color: #fff; }
.btn-back:hover { background: #444; }
.btn-next { background: var(--primary-blue); color: #fff; }
.btn-next:hover { opacity: 0.9; transform: translateY(-2px); }

/* Kode CSS di bawah khusus untuk mode pencetakan (Print Preview): menyembunyikan tombol navigasi dan menyesuaikan warna */
@media print{
    * { -webkit-print-color-adjust: exact !important; print-color-adjust: exact !important; }
    html, body { background: #fff !important; margin: 0 !important; padding: 0 !important; }
    .layout-wrapper { display: block !important; }
    .actions, .sidebar, .sidebar-overlay, .btn-toggle, .top-nav, .mobile-bottom-nav, .table-scroll-hint, .content-wrapper > .alert { display:none !important; }
    body { background: #fff !important; padding: 0; }
    .main-content { margin-left: 0 !important; padding: 0 !important; width: 100% !important; }
    .content-wrapper { padding: 0 !important; }
    .kertas { box-shadow: none !important; border: none !important; padding: 0 !important; margin: 0 !important; width: 100% !important; max-width: 100% !important; border-radius: 0 !important; }
    .header { background: #0a4dbf !important; color: #fff !important; border-radius: 0; }
    .header h3 { color: #ffcc80 !important; }
    th { background: #0a4dbf !important; color: #fff !important; }
    .total-row td { background: #fff3e0 !important; }
}
</style>
</head>
<body>

<!-- Pembungkus layout halaman -->
<div class="layout-wrapper">
    <!-- Memuat sidebar samping -->
    <?php include 'sidebar.php'; ?>
    <div class="main-content">
        <!-- Memuat bar navigasi atas -->
        <?php include 'top_nav.php'; ?>
        <div class="content-wrapper">
<?php
if (isset($_SESSION['success'])) {
    echo '<div class="alert alert-success" role="status">' . format_flash($_SESSION['success']) . '</div>';
    unset($_SESSION['success']);
}
if (isset($_SESSION['error'])) {
    echo '<div class="alert alert-danger" role="alert">' . format_flash($_SESSION['error']) . '</div>';
    unset($_SESSION['error']);
}
?>

<!-- Lembar dokumen pratinjau manifest arsip -->
<div class="kertas">
    <!-- Header dokumen manifest -->
    <div class="header">
      <h2>CV. MANUNGGAL</h2>
      <h3>CARGO MANIFEST (ARSIP)</h3>
    </div>

    <!-- Informasi detail keberangkatan kapal -->
    <div class="info">
        <div style="display:grid;grid-template-columns:max-content max-content 1fr;gap:5px 10px">
            <div>Nama Kapal</div><div>:</div><div><?= e($h['kapal'] ?? '') ?></div>
            <div>Tanggal</div><div>:</div><div><?= e(tgl_indo($h['tanggal'] ?? '')) ?></div>
            <div>Tujuan</div><div>:</div><div><?= e($h['tujuan'] ?? '') ?></div>
            <div>Jenis</div><div>:</div><div><?= e($h['jenis'] ?? '') ?></div>
            <div>Nopol</div><div>:</div><div><?= e($h['nopol'] ?? '') ?></div>
            <div>Jam</div><div>:</div><div><?= e($h['jam'] ?? '') ?> WIB</div>
        </div>
    </div>

    <!-- Petunjuk scroll tabel pada perangkat layar sentuh -->
    <div class="table-scroll-hint"><span class="hint-icon">👈</span> Geser tabel ke samping untuk melihat data lengkap <span class="hint-icon">👉</span></div>

    <!-- Tabel rincian barang muatan -->
    <div class="table-wrapper">
        <table>
        <thead>
        <tr>
            <th>NO</th>
            <th>NAMA BARANG</th>
            <th>PCS</th>
            <th>TON</th>
            <th>VOLUME</th>
        </tr>
        </thead>
        <tbody>
            <?php
            $no = 1;
            foreach($muatan_docs as $row_obj){
                $row = (array)$row_obj;
            ?>
            <tr>
                <td><?= $no++ ?></td>
                <td style="text-align:left; padding-left:10px;"><?= e($row['nama_barang'] ?? '') ?></td>
                <td><?= e($row['pcs'] ?? 0) ?></td>
                <td><?= e($row['ton'] ?? 0) ?></td>
                <td><?= (isset($row['volume']) && $row['volume'] !== '') ? e($row['volume']) : "-" ?></td>
            </tr>
            <?php } ?>
        </tbody>
        <tfoot>
        <!-- Baris total tonase keseluruhan -->
        <tr class="total-row">
            <td colspan="3">TOTAL</td>
            <td>± <?= e($total_text) ?> Ton</td>
            <td></td>
        </tr>
        </tfoot>
        </table>
    </div>

    <!-- Bagian tanda tangan resmi manifest -->
    <div class="footer">
        <div class="footer-content">
            <div>Semarang, <?= e(tgl_indo($h['tanggal'] ?? '')) ?></div>
            <div class="hormat">Hormat Kami,</div>
            <strong>CV. MANUNGGAL</strong>
        </div>
    </div>
</div>

<!-- Tombol aksi: kembali ke riwayat, cetak langsung via browser, atau download dokumen PDF -->
<div class="actions">
    <a href="data.php" class="btn-back">← Kembali ke Riwayat</a>
    <button class="btn-print" type="button" onclick="window.print()">🖨️ Cetak Ulang</button>
    <a href="cetak_pdf.php?id=<?= e($id_manifest) ?>" class="btn-print" style="text-decoration:none; display:inline-block;">📄 Download PDF</a>
</div>

        </div>
    </div>
</div>

</body>
</html>

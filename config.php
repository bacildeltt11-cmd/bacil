<?php
/**
 * File Konfigurasi Sistem Manifest Cargo CV. MANUNGGAL
 * Berisi pengaturan koneksi database MongoDB, identitas aplikasi, dan keamanan.
 */

// Memuat variabel lingkungan dari file .env lokal bila belum disediakan server/hosting
(function () {
    $envFile = __DIR__ . '/.env';
    if (!is_file($envFile) || !is_readable($envFile)) return;
    $lines = @file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!$lines) return;
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) continue;
        [$key, $value] = array_map('trim', explode('=', $line, 2));
        if ($key === '') continue;
        if (strlen($value) >= 2 && (($value[0] === '"' && substr($value, -1) === '"') || ($value[0] === "'" && substr($value, -1) === "'"))) {
            $value = substr($value, 1, -1);
        }
        if (getenv($key) === false && !isset($_ENV[$key]) && !isset($_SERVER[$key])) {
            putenv($key . '=' . $value);
            $_ENV[$key] = $value;
        }
    }
})();

// Kode di bawah digunakan untuk menentukan URI koneksi MongoDB (diambil dari environment variable atau .env)
$mongodb_uri = getenv('MONGODB_URI') ?: '';

// Kode di bawah digunakan untuk menentukan nama database MongoDB yang digunakan oleh aplikasi
$database = getenv('MONGODB_DB') ?: 'cargo_manifest';

// Kode di bawah digunakan untuk menyimpan nama aplikasi yang ditampilkan pada judul dan header
$app_name = 'CV. MANUNGGAL - Cargo Manifest System';

// Kode di bawah digunakan untuk versi aplikasi
$version = '1.0.0';

// Kode di bawah digunakan untuk menentukan masa berlaku token keamanan CSRF dalam hitungan detik (3600 detik = 1 jam)
$csrf_token_lifetime = 3600;

<?php
/**
 * Entry Point Serverless Vercel untuk Sistem Cargo Manifest
 * Berfungsi sebagai router utama yang meneruskan setiap request URL ke file PHP tujuan.
 */

// Kode di bawah digunakan untuk mengubah direktori kerja aktif ke root direktori proyek
chdir(dirname(__DIR__));

// Kode di bawah digunakan untuk memuat koneksi database MongoDB dan fungsi-fungsi utilitas
require_once 'koneksi_mongodb.php';
require_once 'functions.php';

// Kode di bawah digunakan untuk mengurai (parse) path URI dari URL yang diminta pengunjung
$requestUri = $_SERVER['REQUEST_URI'] ?? '/';
$uriPath = parse_url($requestUri, PHP_URL_PATH);
if (!is_string($uriPath)) $uriPath = '/';

// Kode di bawah digunakan untuk membuang tanda garis miring (slash) di awal path
$path = ltrim(rawurldecode($uriPath), '/');

// Menetapkan index.php sebagai file default jika URL yang diakses adalah root ('/')
if ($path === '' || $path === '/') {
    $path = 'index.php';
}

// Menentukan path absolut folder root dan file target yang diminta
$rootPath = realpath(__DIR__ . '/..');
$targetFile = $rootPath . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);
$realPath = realpath($targetFile);

// Validasi keamanan: file target harus berada tepat di root proyek, berekstensi .php,
// dan bukan berada di dalam folder api/ agar router tidak memanggil dirinya sendiri.
$isAllowed = $rootPath !== false
    && $realPath !== false
    && is_file($realPath)
    && pathinfo($realPath, PATHINFO_EXTENSION) === 'php'
    && dirname($realPath) === $rootPath;

if ($isAllowed) {
    // Memuat dan mengeksekusi file PHP yang diminta
    require $realPath;
} else {
    // Menampilkan halaman error 404 jika file tidak ditemukan atau mencoba mengakses file terlarang
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="id"><head><meta charset="UTF-8"><title>404 Not Found</title><style>body{font-family:sans-serif;text-align:center;padding:50px;}</style></head><body><h1>404 - Halaman Tidak Ditemukan</h1><p><a href="/">Kembali ke Beranda</a></p></body></html>';
}

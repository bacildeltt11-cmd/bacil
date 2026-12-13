# PANDUAN RINGKAS PERSIAPAN SIDANG SKRIPSI
**Sistem Informasi Manifest Muatan Barang Berbasis Web (CV. Manunggal)**
**Oleh: Dessyaka Arsy Sagitarifqy (NIM: 2208096118)**
**Program Studi Teknologi Informasi - UIN Walisongo Semarang**

---

## 1. MENGAPA PAKAI MONGODB, BUKAN MYSQL?
1. **Schema-less (Tanpa Skema Kaku):** Data manifest muatan logistik bersifat hierarkis dan dinamis. Dokumen JSON/BSON MongoDB sangat fleksibel menyimpan rincian barang muatan tanpa terikat kolom tabel kaku yang harus di-`ALTER TABLE` seperti pada MySQL.
2. **Kueri Cepat Tanpa `JOIN` Bertumpuk:** Pengambilan dokumen manifest dan muatan berbasis `ObjectId` sangat cepat dan efisien tanpa perlu query `JOIN` relasional yang membebani server.
3. **Berbasis Cloud (MongoDB Atlas):** Data tersimpan di cloud terdistribusi, memungkinkan pemantauan manifes secara real-time oleh pimpinan maupun penerima di Kalimantan (menjawab Rumusan Masalah ke-3).

---

## 2. MENGAPA PAKAI PHP NATIVE, BUKAN LARAVEL?
1. **Ringan & Cepat (Lightweight):** Tidak ada beban puluhan ribu berkas dependensi framework yang berat. Sangat efisien untuk server logistik berspesifikasi terbatas (Solichin, 2016; Perdana dkk., 2024).
2. **Koneksi Murni ke Driver MongoDB:** Terhubung langsung ke driver resmi MongoDB (`MongoDB\Driver\Manager`) tanpa perantara ORM yang lambat.
3. **Penguasaan Logika Murni:** Membuktikan bahwa mekanisme keamanan (token CSRF, session handler kustom di MongoDB, sanitasi XSS, Bcrypt) dibuat dari pemahaman logika sendiri.

---

## 3. MENGAPA PENGUJIAN HANYA BLACK BOX (TANPA UAT)?
1. **Fokus pada Integritas Fungsional:** Menguji secara ketat keakuratan algoritma matematis (kalkulasi tonase muatan presisi sesuai QS. Al-Mutaffifin) dan validasi kuota stok PCS agar bebas dari *logic error* (15 skenario pengujian di Tabel 4.3 valid 100%).
2. **Metode Incremental Development:** Pengujian modul dilakukan langsung bersama pakar/pengguna operasional di lapangan (terdokumentasi pada foto Lampiran 1).
3. **Diagendakan di Saran Bab V:** UAT berbasis kuesioner skala luas ditempatkan sebagai saran pengembangan penelitian lanjutan di Bab V poin 3.

---

## 4. INTEGRASI NILAI KEISLAMAN KE DALAM KODE
1. **QS. Al-Mutaffifin 1-3 (Larangan Curang dalam Takaran/Timbangan):**
   - *Implementasi kode:* Pada `input_muatan.php` fitur kalkulasi tonase otomatis dan validasi stok PCS di `master_barang` untuk menjamin keakuratan bobot riil barang tanpa manipulasi.
2. **QS. Al-Baqarah 282 (Urgensi Pencatatan yang Benar / Peran Katib):**
   - *Implementasi kode:* Penyimpanan rekam jejak digital permanen di MongoDB dan modul riwayat arsip di `data.php` lengkap dengan jejak audit pembuat dokumen (`created_by`).

---

## 5. TRIK UBAH WARNA WEBSITE (JIKA DIUJI DOSEN)
- **Buka File:** `style.css` (baris 2–14 di bagian `:root`):
  ```css
  :root {
      --primary-blue: #0a4dbf;  /* Ubah ini jika disuruh ganti warna tombol/header */
      --bg-color: #f0f4f8;      /* Ubah ini jika disuruh ganti warna background */
  }
  ```
- **Contoh Cepat:** Ganti `#0a4dbf` dengan `green`, `red`, `orange`, atau `purple`.
- **Eksekusi:** Tekan `Ctrl + S`, lalu di browser tekan **`Ctrl + Shift + R`** (Hard Refresh).

---

## 6. WORKFLOW SISTEM (ALUR UTAMA)
1. **Boss Login** ➔ Membuat jadwal keberangkatan di `input_keberangkatan.php` ➔ Muncul jadwal bertanda **MERAH** di kalender dashboard.
2. **Admin Login** ➔ Klik jadwal merah di kalender ➔ Terbuka form `input_muatan.php`.
3. **Admin Input Muatan** ➔ Pencarian nama barang asinkron via Fetch API (`api_master_barang.php`) ➔ Stok di `master_barang` otomatis berkurang ➔ Tonase dijumlahkan otomatis.
4. **Finalisasi** ➔ Tanda kalender berubah **HIJAU** ➔ Preview di `preview_manifest.php` ➔ Cetak berkas PDF via Dompdf di `cetak_pdf.php`.

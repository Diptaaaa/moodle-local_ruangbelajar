<p align="center">
  <img src="docs/banner.svg" width="100%" alt="Ruang Belajar, plugin Moodle untuk pelatihan karyawan: satu kode cabang, langsung dapat kelas yang tepat">
</p>

Moodle itu lengkap, tetapi buat karyawan outlet yang belajar lewat HP di sela shift, menunya terlalu banyak. **Ruang Belajar** menaruh halaman yang lebih sederhana di atasnya: ketik kode cabang, kelas yang sesuai langsung terpasang, belajar, lalu sertifikat terbit sendiri.

*A Moodle plugin for multi-outlet staff training: join with one branch code, learn on a phone, get a verifiable certificate. Trainers see progress per outlet.*

**[Tampilan](#tampilan)** · **[Fitur](#fitur)** · **[Cara kerja](#cara-kerja)** · **[Pasang](#pasang)** · **[Sesuaikan](#sesuaikan-untuk-perusahaan-lain)** · **[Tema pasangan](#tema-pasangan)**

> Versi ini dibuat untuk portofolio. Semua brand, cabang, dan orang di dalamnya fiktif, dan logo serta gambarnya dibuat baru.

## Tampilan

![Gabung Kelas, beranda, dan Progres Saya di layar HP](docs/hp.png)

| Beranda karyawan | Pantau Progres untuk trainer |
|---|---|
| ![Beranda Ruang Belajar dengan ringkasan progres](docs/beranda.png) | ![Papan progres per cabang](docs/pantau-progres.png) |

| Gabung Kelas dengan kode cabang | Sertifikat PDF dengan QR |
|---|---|
| ![Halaman Gabung Kelas](docs/gabung-kelas.png) | ![Contoh sertifikat](docs/sertifikat.png) |

## Fitur

| Untuk | Yang didapat |
|---|---|
| **Karyawan** | Daftar akun tanpa email, gabung dengan satu kode, pemutar video, pembaca PDF, Progres Saya, dan sertifikat |
| **Trainer** | Kelola materi tanpa formulir Moodle yang panjang, buat kelas, atur cabang dan kode, reset kata sandi, unduh laporan Excel dan PDF |
| **SPV dan kepala outlet** | Pantau Progres untuk outletnya sendiri, daftar yang tertinggal, serta memo dengan rekap siapa yang sudah membaca |

Ada juga beberapa pengaman:

- **Watermark** berisi nama, username, outlet, dan waktu di atas materi.
- **Materi rahasia** tanpa tombol unduh, dengan catatan percobaan cetak, salin, dan tangkapan layar.
- **Mode ujian** yang mencatat peserta keluar dari halaman dan bisa mengumpulkan jawaban otomatis.
- **Kata sandi umum ditolak**, termasuk kata yang lazim di Indonesia seperti `sayang123`.

## Cara kerja

```mermaid
flowchart TB
    A["Karyawan mengetik kode cabang"] --> B["Cabang ditemukan"]
    B --> C{"Brand dan posisi cocok?"}
    C -- "Ya" --> D["Kelas terpasang otomatis"]
    C -- "Tidak" --> E["Kelas dilewati"]
    D --> F["Materi diselesaikan"]
    F --> G["Sertifikat bernomor dan QR"]
    F --> H["Pantau Progres per outlet"]
```

Cabang disimpan sebagai *group* Moodle dan kodenya memakai *enrolment key*, jadi pendaftaran tetap lewat jalur bawaan Moodle. Brand dan posisi memakai *course custom field*. Progres dan nilai dibaca dari data Moodle sendiri; plugin hanya menambah tujuh tabel kecil untuk sertifikat, akses, ujian, dan catatan pengaman.

## Pasang

Butuh **Moodle 5.3** atau lebih baru. Sudah diuji di Moodle 5.3 kosong dengan tema Boost, PHP 8.3, dan MySQL 8.4.

1. Salin isi repo ini ke `public/local/ruangbelajar` di folder Moodle.
2. Buka **Site administration** sebagai admin, lalu ikuti proses pemasangan.
3. Buka **Ruang Belajar** dari menu atas.

Lewat terminal:

```powershell
git clone https://github.com/Diptaaaa/moodle-local_ruangbelajar.git public/local/ruangbelajar
```

```powershell
php admin/cli/upgrade.php
```

Setelah terpasang, buat kategori kursus sebagai program, tambahkan kelas dan cabang dari **Panel Trainer**, lalu bagikan kode cabangnya. Halaman daftar akun ada di `/local/ruangbelajar/signup.php`.

## Sesuaikan untuk perusahaan lain

| Yang diubah | Letaknya |
|---|---|
| Daftar brand | `LIST` di `classes/local/brands.php` |
| Awalan nomor sertifikat | `PREFIX` di `classes/local/certificate.php` |
| Kata yang dilarang di kata sandi | `CONTEXT_WORDS` di `classes/local/passwords.php` |
| Nama akademi dan semua teks | `lang/id` dan `lang/en` |
| Logo, maskot, dan pola | folder `pix` |
| Font judul | variabel CSS `--rb-font-display` di tema |
| Penanda tangan, posisi, dan watermark | halaman pengaturan plugin |

## Tema pasangan

Plugin ini jalan di tema Boost bawaan Moodle. Supaya halaman masuk, kuis, dan tugasnya ikut senada, pasang juga [tema Ruang Belajar](https://github.com/Diptaaaa/moodle-theme_ruangbelajar). Nama dan warna brandnya bisa diganti lewat pengaturan.

## Batasannya

- Mode ujian dan materi rahasia hanya mempersulit kecurangan. Keduanya tidak bisa mencegah layar difoto dengan HP lain.
- Pemetaan program ke brand (`programbrands`) belum punya halaman pengaturan sendiri dan diisi lewat kode atau CLI.
- Tampilan dirancang untuk tema Boost dan turunannya.

## Isi repo

```text
classes/     logika utama, formulir, notifikasi, dan layanan AJAX
templates/   halaman dalam Mustache
amd/, js/    pemutar, pembaca PDF, watermark, dan mode ujian
db/          tabel, hak akses, event, dan tugas terjadwal
lang/        Bahasa Indonesia dan Inggris
lib/pdfjs/   PDF.js dari Mozilla
```

## Lisensi

[GNU GPL v3](LICENSE), mengikuti lisensi Moodle. Repo ini juga memuat [PDF.js](https://github.com/mozilla/pdf.js) (Apache 2.0) dan daftar kata sandi umum dari [SecLists](https://github.com/danielmiessler/SecLists) (MIT).

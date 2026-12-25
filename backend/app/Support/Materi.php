<?php

namespace App\Support;

/** Daftar materi, satu sumber untuk bot WA (`materi`) dan web (Kurikulum > Materi & Panduan). */
class Materi
{
    /** Nomor = pilihan di bot, jadi jangan diurutkan ulang; tambah di bawah. */
    public const DAFTAR = [
        1 => [
            'judul' => 'Materi sosialisasi munaqosah dan raport Caberawit',
            'keterangan' => 'Bahan sosialisasi 16 Desember 2026',
            'jenis' => 'Google Drive',
            'url' => 'https://s.id/munaqqosyah',
        ],
        2 => [
            'judul' => 'Video 29 karakter',
            'keterangan' => 'Kumpulan video 29 karakter',
            'jenis' => 'Google Drive',
            'url' => 'https://s.id/video29k',
        ],
        3 => [
            'judul' => 'Kurikulum Generus Kediri Selatan 1',
            'keterangan' => 'Buku dan berkas kurikulum',
            'jenis' => 'Google Drive',
            'url' => 'https://s.id/kurtendik',
        ],
        4 => [
            'judul' => 'Materi menulis khot & pegon munaqosah semester 1 (Kelas 1-3)',
            'keterangan' => 'Petikan buku Lembar Kerja Santri',
            'jenis' => 'PDF, 7 halaman',
            'url' => 'https://emanshurin.kreasikaryaarjuna.co.id/storage/materi/khot-pegon.pdf',
        ],
        5 => [
            'judul' => 'Panduan mengisi nilai raport Caberawit semester 1 (masa transisi)',
            'keterangan' => 'Cara mengubah skor 1-4 jadi nilai raport, lengkap dengan contoh hitungan',
            'jenis' => 'PDF, 1 halaman',
            'url' => 'https://emanshurin.kreasikaryaarjuna.co.id/storage/materi/panduan-raport.pdf',
        ],
    ];

    public const PANDUAN_RAPORT = 5;

    public static function teks(int $nomor): string
    {
        return "{$nomor}. ".self::DAFTAR[$nomor]['judul']."\n".self::DAFTAR[$nomor]['url'];
    }
}

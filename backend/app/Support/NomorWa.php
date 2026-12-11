<?php

namespace App\Support;

class NomorWa
{
    public static function normalisasi(string $nomor): string
    {
        $angka = preg_replace('/\D/', '', $nomor);

        if ($angka === '' || strlen($angka) < 9) {
            return '';
        }
        if (str_starts_with($angka, '0')) {
            return '62' . ltrim($angka, '0');
        }
        if (str_starts_with($angka, '8')) {
            return '62' . $angka;
        }

        return $angka;
    }
}

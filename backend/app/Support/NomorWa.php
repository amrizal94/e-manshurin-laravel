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

    /**
     * Identitas pengirim webhook. Akun WA berbasis LID mengirim "123456789012345@lid", bukan nomor HP, dan
     * LID tidak bisa dipetakan ke nomor; jadi LID disimpan apa adanya dan gateway membalas ke JID yang sama.
     */
    public static function idPengirim(string $dari): string
    {
        if (preg_match('/^(\d{10,20})@lid$/D', trim($dari), $m)) {
            return $m[1].'@lid';
        }

        return self::normalisasi($dari);
    }
}

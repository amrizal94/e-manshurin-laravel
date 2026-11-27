"""Baca satu halaman buku "Lembar Kerja Santri": nomor halaman + angka tiap kotak Nilai.

Di server: `$OCR_PYTHON baca_halaman.py <foto>` -> JSON di stdout (skema PRD §7 Pembacaan foto).
Foto harus sudah diluruskan + dikecilkan oleh Laravel; koordinat `kotak` berlaku untuk berkas itu.
`susun()` murni (tanpa RapidOCR) supaya bisa dites lokal: `python3 test_baca_halaman.py`.
"""
import json
import re
import sys
import time

YAKIN = 0.9  # skor OCR minimal supaya angka tidak ditandai ragu
POLA_HALAMAN = re.compile(r"(\d{1,3})\s*/\s*(\d{2,3})")
POLA_NILAI = re.compile(r"^\s*Nilai\b\s*:?\s*(.*)$", re.IGNORECASE)
POLA_ANGKA = re.compile(r"(\d{1,3})[.,]?")


def angka(teks):
    m = POLA_ANGKA.fullmatch(teks.replace(" ", ""))
    return int(m.group(1)) if m else None


def bagian(x1, y1, x2, y2, nilai, skor):
    sah = nilai is not None and 10 <= nilai <= 100
    return {"nilai": nilai if sah else None, "yakin": sah and skor >= YAKIN, "kotak": [x1, y1, x2, y2]}


def susun(potongan):
    """potongan: [(x1, y1, x2, y2, teks, skor)] dari OCR -> dict keluaran."""
    halaman = total = None
    halaman_yakin = False
    y_halaman = -1
    for x1, y1, x2, y2, teks, skor in potongan:
        m = POLA_HALAMAN.search(teks)
        if m and y2 > y_halaman and 1 <= int(m.group(1)) <= int(m.group(2)):
            halaman, total, y_halaman = int(m.group(1)), int(m.group(2)), y2
            halaman_yakin = skor >= YAKIN

    hasil = []
    for ax1, ay1, ax2, ay2, teks, skor in potongan:
        m = POLA_NILAI.match(teks)
        if not m:
            continue
        sisa = angka(m.group(1)) if m.group(1) else None
        if sisa is not None:  # "Nilai: 87" dalam satu potongan
            hasil.append((ay1, bagian(ax1, ay1, ax2, ay2, sisa, skor)))
            continue
        t = ay2 - ay1
        tengah = (ay1 + ay2) / 2
        # ponytail: angka = potongan angka terdekat di kanan pada baris yang sama; tata letak lain = ragu
        calon = [
            p for p in potongan
            if angka(p[4]) is not None and p[0] >= ax2 - 5 and p[0] - ax2 <= t * 6
            and abs((p[1] + p[3]) / 2 - tengah) <= t
        ]
        if calon:
            x1, y1, x2, y2, tk, sk = min(calon, key=lambda p: p[0])
            hasil.append((ay1, bagian(x1, y1, x2, y2, angka(tk), sk)))
        else:  # kotak kosong / angka tak terbaca: perkiraan letak kotak untuk layar cek & bahan latih
            hasil.append((ay1, bagian(ax2, max(0, ay1 - t // 2), ax2 + t * 4, ay2 + t // 2, None, 0)))

    hasil.sort(key=lambda h: h[0])
    return {
        "jenis_lembar": "halaman_buku" if halaman or hasil else "bukan_lembar_nilai",
        "halaman": halaman,
        "total_halaman": total,
        "halaman_yakin": halaman_yakin,
        "bagian": [b for _, b in hasil],
    }


def potongan_ocr(ocr, gambar, dy=0, skala=1):
    r = ocr(gambar)
    hasil = []
    for kotak, teks, skor in zip(r.boxes if r.boxes is not None else [], r.txts or [], r.scores or []):
        xs = [p[0] / skala for p in kotak]
        ys = [p[1] / skala + dy for p in kotak]
        hasil.append((int(min(xs)), int(min(ys)), int(max(xs)), int(max(ys)), teks, float(skor)))
    return hasil


def baca(ocr, gambar):
    import cv2

    potongan = potongan_ocr(ocr, gambar)
    keluaran = susun(potongan)
    # Teks cetak berskor tinggi: Laravel mencocokkannya ke judul bagian di daftar buku bila nomor halaman gagal.
    keluaran["teks"] = [p[4] for p in potongan if p[5] >= YAKIN and len(p[4]) >= 8 and angka(p[4]) is None]
    if not keluaran["halaman_yakin"]:
        # Nomor halaman tercetak kecil. Strip bawah utuh diperbesar tidak membantu (detektor mengecilkan lagi gambar
        # lebar); pojok kiri/kanan bawah diperbesar 3x + CLAHE membantu pada foto gelap (diuji 27 Nov).
        h, w = gambar.shape[:2]
        atas = int(h * 0.75)
        clahe = cv2.createCLAHE(clipLimit=3.0, tileGridSize=(8, 8))
        for kiri in (int(w * 0.55), 0):
            pojok = cv2.cvtColor(gambar[atas:, kiri:kiri + int(w * 0.45)], cv2.COLOR_BGR2GRAY)
            pojok = clahe.apply(cv2.resize(pojok, None, fx=3, fy=3, interpolation=cv2.INTER_CUBIC))
            ulang = susun(potongan_ocr(ocr, cv2.cvtColor(pojok, cv2.COLOR_GRAY2BGR), dy=atas, skala=3))
            if ulang["halaman"] and (ulang["halaman_yakin"] or not keluaran["halaman"]):
                for k in ("halaman", "total_halaman", "halaman_yakin"):
                    keluaran[k] = ulang[k]
                if keluaran["jenis_lembar"] == "bukan_lembar_nilai":
                    keluaran["jenis_lembar"] = "halaman_buku"
            if keluaran["halaman_yakin"]:
                break
    return keluaran


def main(berkas):
    import cv2
    from rapidocr import RapidOCR

    mulai = time.time()
    gambar = cv2.imread(berkas)
    if gambar is None:
        print(json.dumps({"galat": "foto tidak terbaca"}))
        return 2
    keluaran = baca(RapidOCR(), gambar)
    keluaran["detik"] = round(time.time() - mulai, 2)
    print(json.dumps(keluaran, ensure_ascii=False))
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1]))

"""Tes susun() tanpa RapidOCR: python3 backend/ocr/test_baca_halaman.py

Potongan diambil dari bacaan RapidOCR sungguhan atas foto contoh 27 Nov (hal. 15 Kelas 1), sebagian saja.
"""
from baca_halaman import susun

ASLI = [
    (113, 329, 405, 371, "Penerapan Doa & Asmaul Husna", 0.99),
    (82, 812, 455, 845, "Asmaul Husna1-22·hafalkan nama-nama berikut:", 0.99),
    (467, 838, 713, 867, "12. Al Bari'- Maha Mengadakan", 0.96),
    (81, 1138, 459, 1170, "Setoran Asmaul Husna 1-22:LancarBelum lancar", 1.0),
    (611, 1150, 813, 1226, "Paraf guu: Luuy", 0.85),
    (453, 1177, 509, 1211, "Nilai:", 1.0),
    (516, 1175, 577, 1219, "87", 1.0),
    (829, 1360, 872, 1386, "15/164", 0.92),
]


def test_foto_contoh():
    k = susun(ASLI)
    assert k["jenis_lembar"] == "halaman_buku"
    assert (k["halaman"], k["total_halaman"], k["halaman_yakin"]) == (15, 164, True)
    assert k["bagian"] == [{"nilai": 87, "yakin": True, "kotak": [516, 1175, 577, 1219]}]


def test_nilai_dalam_satu_potongan_dan_urut_dari_atas():
    k = susun([
        (450, 900, 560, 930, "Nilai: 90", 0.95),
        (450, 300, 560, 330, "Nilai 75", 0.97),
    ])
    assert [b["nilai"] for b in k["bagian"]] == [75, 90]


def test_di_luar_10_100_dan_skor_rendah_ragu():
    k = susun([
        (450, 300, 500, 330, "Nilai:", 1.0), (510, 300, 560, 330, "150", 0.99),
        (450, 600, 500, 630, "Nilai:", 1.0), (510, 600, 560, 630, "78", 0.6),
        (450, 900, 500, 930, "Nilai:", 1.0), (510, 900, 560, 930, "5", 0.99),
    ])
    assert [(b["nilai"], b["yakin"]) for b in k["bagian"]] == [(None, False), (78, False), (None, False)]


def test_angka_di_kiri_atau_baris_lain_tidak_dipakai():
    k = susun([
        (450, 300, 500, 330, "Nilai:", 1.0),
        (300, 300, 340, 330, "88", 1.0),   # di kiri
        (510, 400, 560, 430, "77", 1.0),   # baris lain
    ])
    b = k["bagian"][0]
    assert (b["nilai"], b["yakin"]) == (None, False)
    assert b["kotak"] == [500, 285, 620, 345]  # perkiraan letak kotak di kanan "Nilai:"


def test_halaman_terbawah_dan_tanpa_nilai():
    k = susun([
        (100, 200, 200, 230, "lihat 3/12 di atas", 1.0),
        (829, 1360, 872, 1386, "16 / 164", 0.8),
    ])
    assert (k["halaman"], k["total_halaman"], k["halaman_yakin"], k["bagian"]) == (16, 164, False, [])


def test_bukan_lembar_nilai():
    k = susun([(10, 10, 200, 40, "Asmaul Husna 1-22", 1.0), (10, 50, 200, 80, "Paraf guru:", 1.0)])
    assert k["jenis_lembar"] == "bukan_lembar_nilai"
    assert k["halaman"] is None


if __name__ == "__main__":
    for nama, f in list(globals().items()):
        if nama.startswith("test_"):
            f()
            print("lolos", nama)

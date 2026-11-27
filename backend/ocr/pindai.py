"""Pemindai uji T14: potong + luruskan tepi halaman sebelum dibaca. Belum dipakai aplikasi.

`python3 pindai.py <masuk> <keluar>` -> kode 0 = halaman ditemukan dan ditulis ke <keluar>, 1 = tidak ditemukan.
Dipakai `kurikulum:uji-baca` untuk membandingkan bacaan dengan/tanpa pemindai; dipindah ke baca_halaman.py hanya
bila % halaman benar naik >= 5 poin tanpa menurunkan % nilai benar (TASKS T14).
"""
import sys

import cv2
import numpy as np


def sudut(gambar):
    """4 titik tepi kertas (urut kiri-atas, kanan-atas, kanan-bawah, kiri-bawah) atau None."""
    hsv = cv2.cvtColor(gambar, cv2.COLOR_BGR2HSV)
    kertas = ((hsv[:, :, 1] < 60) & (hsv[:, :, 2] > 120)).astype(np.uint8) * 255
    kertas = cv2.morphologyEx(kertas, cv2.MORPH_CLOSE, np.ones((15, 15), np.uint8))
    kontur, _ = cv2.findContours(kertas, cv2.RETR_EXTERNAL, cv2.CHAIN_APPROX_SIMPLE)
    if not kontur:
        return None
    besar = max(kontur, key=cv2.contourArea)
    if cv2.contourArea(besar) < 0.3 * gambar.shape[0] * gambar.shape[1]:
        return None
    titik = cv2.approxPolyDP(besar, 0.02 * cv2.arcLength(besar, True), True).reshape(-1, 2)
    if len(titik) != 4:
        titik = cv2.boxPoints(cv2.minAreaRect(besar))
    titik = titik.astype(np.float32)
    jumlah, selisih = titik.sum(1), np.diff(titik, axis=1).ravel()
    return np.array([titik[jumlah.argmin()], titik[selisih.argmin()], titik[jumlah.argmax()], titik[selisih.argmax()]])


def pindai(gambar):
    s = sudut(gambar)
    if s is None:
        return None
    lebar = int(max(np.linalg.norm(s[1] - s[0]), np.linalg.norm(s[2] - s[3])))
    tinggi = int(max(np.linalg.norm(s[3] - s[0]), np.linalg.norm(s[2] - s[1])))
    tujuan = np.float32([[0, 0], [lebar - 1, 0], [lebar - 1, tinggi - 1], [0, tinggi - 1]])
    return cv2.warpPerspective(gambar, cv2.getPerspectiveTransform(s, tujuan), (lebar, tinggi))


def uji():
    """Kertas putih miring di meja gelap -> potongan seukuran kertas, sudut gelap hilang."""
    meja = np.full((1000, 800, 3), (40, 70, 110), np.uint8)
    kertas = np.array([[150, 120], [650, 160], [620, 880], [120, 840]], np.int32)
    cv2.fillPoly(meja, [kertas], (235, 235, 235))
    hasil = pindai(meja)
    assert hasil is not None and 450 < hasil.shape[1] < 560 and 680 < hasil.shape[0] < 780, hasil.shape
    assert hasil[5:-5, 5:-5].min() > 200, "tepi meja ikut terpotong"
    assert pindai(np.full((600, 400, 3), (40, 70, 110), np.uint8)) is None, "tanpa kertas harus None"
    kecil = np.full((1000, 800, 3), (40, 70, 110), np.uint8)
    cv2.rectangle(kecil, (100, 100), (300, 300), (235, 235, 235), -1)  # 5% foto
    assert pindai(kecil) is None, "kertas < 30% foto harus None"
    print("ok")


if __name__ == "__main__":
    if sys.argv[1:] == ["--uji"]:
        uji()
        sys.exit(0)
    hasil = pindai(cv2.imread(sys.argv[1]))
    if hasil is None:
        sys.exit(1)
    cv2.imwrite(sys.argv[2], hasil, [cv2.IMWRITE_JPEG_QUALITY, 92])

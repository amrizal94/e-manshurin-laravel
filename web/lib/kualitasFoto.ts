/**
 * Pemeriksa mutu foto halaman buku sebelum dikirim: foto buram membuat angka nilai dan
 * nomor halaman salah terbaca, foto gelap membuatnya tak terbaca sama sekali. Lebih murah
 * menyuruh guru memotret ulang di tempat daripada mengoreksi di layar cek.
 */

// ponytail: perkiraan, disetel T14 dari foto contoh. Uji HP 27 Nov (foto layar laptop, A35):
// sapuan keras tak terbaca = 106, goyang ringan masih terbaca = 2452-3384, diam = 6134.
export const AMBANG_TAJAM = 500;
// ponytail: perkiraan, disetel T14 dari foto contoh
export const AMBANG_TERANG = 60;

/** Sisi terpanjang foto yang dikirim. Cukup untuk membaca tulisan tangan di halaman buku. */
const SISI_KIRIM = 2400;
/** Sisi terpanjang salinan untuk mengukur mutu. Ukuran tetap supaya ambangnya sebanding antarfoto. */
const SISI_UKUR = 512;

/**
 * Murni, tanpa DOM. Rumusnya akan ditiru persis di server (T14), jadi jangan diubah
 * sepihak:
 *
 *  - abu   = 0.299 R + 0.587 G + 0.114 B  (desimal, tanpa pembulatan)
 *  - kecerahan = rata-rata abu seluruh piksel (0-255)
 *  - L     = 4 * c - atas - bawah - kiri - kanan, hanya untuk piksel dalam
 *            (tepi 1 px dilewati)
 *  - ketajaman = rata-rata(L^2) - rata-rata(L)^2  (ragam Laplacian 4-tetangga)
 *
 * `rgba` berurutan baris demi baris, 4 byte per piksel (format getImageData).
 */
export function nilaiMutu(
  rgba: Uint8ClampedArray,
  w: number,
  h: number
): { ketajaman: number; kecerahan: number } {
  const abu = new Float64Array(w * h);
  let jumlahAbu = 0;
  for (let i = 0; i < w * h; i++) {
    const g = 0.299 * rgba[i * 4] + 0.587 * rgba[i * 4 + 1] + 0.114 * rgba[i * 4 + 2];
    abu[i] = g;
    jumlahAbu += g;
  }
  const kecerahan = w * h > 0 ? jumlahAbu / (w * h) : 0;

  let n = 0;
  let jL = 0;
  let jL2 = 0;
  for (let y = 1; y < h - 1; y++) {
    for (let x = 1; x < w - 1; x++) {
      const i = y * w + x;
      const L = 4 * abu[i] - abu[i - w] - abu[i + w] - abu[i - 1] - abu[i + 1];
      jL += L;
      jL2 += L * L;
      n++;
    }
  }
  if (n === 0) return { ketajaman: 0, kecerahan };
  const mL = jL / n;

  return { ketajaman: jL2 / n - mL * mL, kecerahan };
}

/**
 * Foto kamera/galeri -> JPEG sisi panjang maks 2400 px (tidak memperbesar) + angka mutu.
 * Orientasi EXIF diterapkan di sini: tanpa itu foto potret dari HP tergeletak miring
 * di pratinjau dan di pembaca server.
 */
export async function siapkanFoto(file: File): Promise<{
  berkas: File;
  lebar: number;
  tinggi: number;
  ketajaman: number;
  kecerahan: number;
}> {
  let bitmap: ImageBitmap;
  try {
    bitmap = await createImageBitmap(file, { imageOrientation: "from-image" });
  } catch {
    // HEIC di Android, atau berkas yang bukan gambar
    throw new Error("Foto tidak bisa dibuka. Pakai kamera, atau kirim JPG.");
  }

  const kanvas = document.createElement("canvas");
  const kecil = document.createElement("canvas");
  try {
    const sisi = Math.max(bitmap.width, bitmap.height);
    const skala = Math.min(1, SISI_KIRIM / sisi);
    const lebar = Math.max(1, Math.round(bitmap.width * skala));
    const tinggi = Math.max(1, Math.round(bitmap.height * skala));
    kanvas.width = lebar;
    kanvas.height = tinggi;
    kanvas.getContext("2d")!.drawImage(bitmap, 0, 0, lebar, tinggi);

    const blob = await new Promise<Blob | null>((r) => kanvas.toBlob(r, "image/jpeg", 0.85));
    if (!blob) throw new Error("Foto tidak bisa dibuka. Pakai kamera, atau kirim JPG.");

    // Salinan kecil dibuat dari bitmap asli, bukan dari kanvas 2400 px: lebih hemat memori.
    const skalaUkur = Math.min(1, SISI_UKUR / sisi);
    const lu = Math.max(1, Math.round(bitmap.width * skalaUkur));
    const tu = Math.max(1, Math.round(bitmap.height * skalaUkur));
    kecil.width = lu;
    kecil.height = tu;
    const ctx = kecil.getContext("2d", { willReadFrequently: true })!;
    ctx.drawImage(bitmap, 0, 0, lu, tu);
    const { ketajaman, kecerahan } = nilaiMutu(ctx.getImageData(0, 0, lu, tu).data, lu, tu);

    const nama = file.name.replace(/\.[^.]+$/, "") || "halaman";

    return {
      berkas: new File([blob], `${nama}.jpg`, { type: "image/jpeg" }),
      lebar,
      tinggi,
      ketajaman,
      kecerahan,
    };
  } finally {
    // HP kelas menengah: foto 12 MP menahan puluhan MB sampai dilepas
    bitmap.close();
    kanvas.width = 0;
    kanvas.height = 0;
    kecil.width = 0;
    kecil.height = 0;
  }
}

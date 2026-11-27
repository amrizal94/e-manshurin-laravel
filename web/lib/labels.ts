export const KATEGORI_USIA: Record<string, string> = {
  paud_tk: "PAUD & TK",
  caberawit: "Caberawit (SD)",
  praremaja: "Praremaja (SMP)",
  remaja: "Remaja (SMA)",
  usman: "Usia Mandiri",
  menikah: "Menikah",
  janda: "Janda",
  duda: "Duda",
};

export const JENIS_PENGAJIAN: Record<string, string> = {
  umum: "Umum",
  caberawit: "Caberawit",
  praremaja: "Praremaja",
  remaja: "Remaja",
  usman: "Usman",
  ibu: "Ibu-ibu",
  bapak: "Bapak-bapak",
  pengurus_4s: "Pengurus 4S",
};

export const STATUS_KK: Record<string, string> = {
  kepala_keluarga: "Kepala Keluarga",
  suami: "Suami",
  istri: "Istri",
  anak: "Anak",
  menantu: "Menantu",
  cucu: "Cucu",
  orang_tua: "Orang Tua",
  mertua: "Mertua",
};

export const STATUS_ABSENSI: Record<string, string> = {
  hadir: "Hadir",
  izin: "Izin",
  alpha: "Alpha",
};

export const ROLE_LABEL: Record<string, string> = {
  super_admin: "Super Admin",
  admin: "Admin",
  absensi: "Absensi",
};

export const JENJANG: Record<string, string> = {
  paud_tk: "PAUD-TK",
  caberawit_1: "Caberawit Kelas 1",
  caberawit_2: "Caberawit Kelas 2",
  caberawit_3: "Caberawit Kelas 3",
  caberawit_4: "Caberawit Kelas 4",
  caberawit_5: "Caberawit Kelas 5",
  caberawit_6: "Caberawit Kelas 6",
  praremaja_1: "Pra Remaja SMP 1",
  praremaja_2: "Pra Remaja SMP 2",
  praremaja_3: "Pra Remaja SMP 3",
  remaja_1: "Remaja SMA 1",
  remaja_2: "Remaja SMA 2",
  remaja_3: "Remaja SMA 3",
  usman_1: "Pra Nikah 1",
  usman_2: "Pra Nikah 2",
  usman_3: "Pra Nikah 3",
  usman_4: "Pra Nikah 4",
};

export const KATEGORI_NILAI: Record<string, string> = {
  sangat_baik: "Sangat baik",
  baik: "Baik",
  cukup: "Cukup",
  perlu_perhatian: "Perlu perhatian",
};

/** Kelas pil kategori nilai (DESIGN §Kategori indikator). */
export const KATEGORI_NILAI_KELAS: Record<string, string> = {
  sangat_baik: "bg-emerald-50 text-emerald-800",
  baik: "bg-blue-50 text-blue-800",
  cukup: "bg-amber-50 text-amber-800",
  perlu_perhatian: "bg-red-50 text-red-700",
};

/** Angka format id-ID, 1 desimal ("87,5"); null jadi "–". */
export function formatAngka(n: number | null | undefined): string {
  if (n === null || n === undefined) return "–";
  return n.toLocaleString("id-ID", { minimumFractionDigits: 0, maximumFractionDigits: 1 });
}

const NAMA_BULAN = ["Jan", "Feb", "Mar", "Apr", "Mei", "Jun", "Jul", "Agu", "Sep", "Okt", "Nov", "Des"];
const NAMA_HARI = ["Minggu", "Senin", "Selasa", "Rabu", "Kamis", "Jumat", "Sabtu"];

/** Dari "YYYY-MM-DD" tanpa geser zona waktu. */
function bagianTanggal(s: string): { t: number; b: number; y: number; hari: string } {
  const [y, b, t] = s.split("-").map(Number);
  return { t, b: b - 1, y, hari: NAMA_HARI[new Date(y, b - 1, t).getDay()] };
}

/** "Kamis 26 Nov" */
export function tanggalHari(s: string): string {
  const p = bagianTanggal(s);
  return `${p.hari} ${p.t} ${NAMA_BULAN[p.b]}`;
}

/** "1–30 Nov 2026", "Senin 23 – Minggu 29 Nov 2026" (minggu), atau rentang lintas bulan. */
export function rentangTanggal(dari: string, sampai: string, minggu = false): string {
  const a = bagianTanggal(dari);
  const z = bagianTanggal(sampai);
  const akhir = `${z.t} ${NAMA_BULAN[z.b]} ${z.y}`;
  if (a.y === z.y && a.b === z.b) {
    return minggu ? `${a.hari} ${a.t} – ${z.hari} ${akhir}` : a.t === z.t ? akhir : `${a.t}–${akhir}`;
  }
  const awal = `${a.t} ${NAMA_BULAN[a.b]}${a.y === z.y ? "" : ` ${a.y}`}`;
  return minggu ? `${a.hari} ${awal} – ${z.hari} ${akhir}` : `${awal} – ${akhir}`;
}

export const JENJANG_PER_KATEGORI: Record<string, string[]> = {
  paud_tk: ["paud_tk"],
  caberawit: ["caberawit_1", "caberawit_2", "caberawit_3", "caberawit_4", "caberawit_5", "caberawit_6"],
  praremaja: ["praremaja_1", "praremaja_2", "praremaja_3"],
  remaja: ["remaja_1", "remaja_2", "remaja_3"],
  usman: ["usman_1", "usman_2", "usman_3", "usman_4"],
};

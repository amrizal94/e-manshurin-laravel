"use client";

import { Suspense, useCallback, useEffect, useRef, useState } from "react";
import { useRouter, useSearchParams } from "next/navigation";
import { api, ApiError } from "@/lib/api";
import { JENJANG } from "@/lib/labels";

const KENDALA = [
  "Tidak ada kendala",
  "Kehadiran santri rendah",
  "Kekurangan guru / pengajar",
  "Waktu KBM terbatas",
  "Sarana / tempat belajar",
  "Buku / materi belum tersedia",
  "Kemampuan santri sangat beragam",
  "Dukungan orang tua kurang",
  "Media / HP / internet terbatas",
  "Santri sibuk sekolah / kegiatan lain",
  "Lainnya",
];

const BULAN = ["Jan", "Feb", "Mar", "Apr", "Mei", "Jun", "Jul", "Agu", "Sep", "Okt", "Nov", "Des"];

interface StatusKirim {
  status: "belum" | "menunggu" | "terkirim" | "gagal";
  kirim_at: string | null;
  galat: string | null;
}

interface Laporan {
  id: number | null;
  tersimpan: boolean;
  kelompok_id: number;
  jenjang: string;
  bulan: string;
  tahun_pelajaran: string;
  tanggal_lapor: string;
  guru_nama: string | null;
  jumlah_santri: number;
  pertemuan_terlaksana: number | null;
  rata_hadir: number | null;
  persen_materi: number | null;
  nilai_rata: number | null;
  jumlah_tuntas: number | null;
  lulus_munaqosah: number | null;
  kendala: string | null;
  uraian: string | null;
  tindak_lanjut: string | null;
  halaman_dinilai: number[];
  status_kirim: StatusKirim;
  usulan: { jumlah_santri: number | null; nilai_rata: number | null; jumlah_tuntas: number | null };
}

interface BarisDaftar {
  id: number;
  kelompok: { id: number; nama: string };
  jenjang: string;
  guru_nama: string;
  jumlah_santri: number;
  nilai_rata: number | null;
  updated_at: string;
  status_kirim: StatusKirim;
}

interface Kelompok {
  id: number;
  nama: string;
}

interface Akun {
  id: number | string;
  kelompok_id: number | null;
  desa_id: number | null;
  daerah_id: number | null;
}

/** Semua isian disimpan sebagai teks: yang diketik guru, termasuk koma desimal. */
interface Isian {
  guru: string;
  jumlah: string;
  pertemuan: string;
  hadir: string;
  persen: string;
  nilaiRata: string;
  tuntas: string;
  lulus: string;
  kendala: string;
  uraian: string;
  tindak: string;
}

const teks = (n: number | null | undefined) => (n === null || n === undefined ? "" : String(n));

function isianDari(l: Laporan, guruLokal: string): Isian {
  return {
    guru: l.guru_nama ?? guruLokal,
    jumlah: teks(l.jumlah_santri),
    pertemuan: teks(l.pertemuan_terlaksana),
    hadir: teks(l.rata_hadir),
    persen: teks(l.persen_materi),
    nilaiRata: teks(l.nilai_rata),
    tuntas: teks(l.jumlah_tuntas),
    lulus: teks(l.lulus_munaqosah),
    kendala: l.kendala ?? "",
    uraian: l.uraian ?? "",
    tindak: l.tindak_lanjut ?? "",
  };
}

/** Bulan lalu menurut jam HP: laporan diisi di awal bulan berikutnya. */
function bulanLalu() {
  const d = new Date();
  const y = d.getMonth() === 0 ? d.getFullYear() - 1 : d.getFullYear();
  const m = d.getMonth() === 0 ? 12 : d.getMonth();

  return `${y}-${String(m).padStart(2, "0")}`;
}

function tglPanjang(t: string) {
  const [y, m, d] = t.slice(0, 10).split("-");

  return `${Number(d)} ${BULAN[Number(m) - 1] ?? ""} ${y}`;
}

/** [3,5,6,7,10] -> "3, 5–7, 10": rentang berurutan diringkas, pemisah en dash. */
function ringkasHalaman(h: number[]) {
  const bagian: string[] = [];
  for (let i = 0; i < h.length; ) {
    let j = i;
    while (j + 1 < h.length && h[j + 1] === h[j] + 1) j++;
    bagian.push(j > i ? `${h[i]}–${h[j]}` : String(h[i]));
    i = j + 1;
  }

  return bagian.join(", ");
}

function ketHalaman(h: number[]) {
  return h.length === 0
    ? "Belum ada halaman dinilai"
    : `Halaman dinilai bulan ini: ${ringkasHalaman(h)} (${h.length} halaman)`;
}

/** Jam lokal browser, dua digit, pemisah titik. */
function jam(iso: string) {
  const d = new Date(iso);

  return `${String(d.getHours()).padStart(2, "0")}.${String(d.getMinutes()).padStart(2, "0")}`;
}

/** "72,3" -> 72.3; kosong -> null; bukan angka -> NaN. */
function desimal(s: string) {
  const t = s.trim().replace(",", ".");
  if (t === "") return null;

  return /^\d+(\.\d+)?$/.test(t) ? Number(t) : NaN;
}

function bulat(s: string) {
  const t = s.trim();
  if (t === "") return null;

  return /^\d+$/.test(t) ? Number(t) : NaN;
}

const KELAS_ISIAN =
  "block h-11 w-full rounded-lg border border-gray-300 bg-white px-3 text-base text-gray-900 focus:outline-none focus:ring-2 focus:ring-emerald-500 disabled:opacity-60";
const KELAS_AREA =
  "block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-base text-gray-900 focus:outline-none focus:ring-2 focus:ring-emerald-500 disabled:opacity-60";

function Isi({
  id,
  label,
  tanda,
  galat,
  children,
}: {
  id: string;
  label: string;
  tanda?: boolean;
  galat?: string;
  children: React.ReactNode;
}) {
  return (
    <div>
      <label htmlFor={id} className="mb-1 flex items-baseline justify-between gap-2 text-xs font-semibold text-gray-600">
        <span>{label}</span>
        {tanda && (
          <span data-tanda={id} className="font-normal text-emerald-700">
            dari penilaian
          </span>
        )}
      </label>
      {children}
      {galat && (
        <p id={`${id}-galat`} className="mt-1 text-sm text-red-700">
          {galat}
        </p>
      )}
    </div>
  );
}

/** Status kirim (DESIGN): terkirim = muted, gagal = amber, menunggu = muted, belum = tak tampil. */
function StatusTeks({ s, kotak }: { s: StatusKirim; kotak: boolean }) {
  if (s.status === "belum") return null;
  if (s.status === "terkirim") {
    return <p className="text-sm text-gray-600">Terkirim ke spreadsheet {s.kirim_at ? jam(s.kirim_at) : ""}</p>;
  }
  if (s.status === "menunggu") return <p className="text-sm text-gray-600">Menunggu dikirim ke spreadsheet…</p>;

  const isi = `Belum terkirim: ${s.galat ?? "tidak diketahui"}. Dicoba lagi otomatis.`;

  return kotak ? (
    <p data-status="gagal" className="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-800">
      {isi}
    </p>
  ) : (
    <p className="text-sm text-amber-800">{isi}</p>
  );
}

export default function LaporanPage() {
  // useSearchParams memaksa render di klien; tanpa Suspense build halaman ini gagal.
  return (
    <Suspense>
      <Laporan />
    </Suspense>
  );
}

function Laporan() {
  const router = useRouter();
  const params = useSearchParams();
  const bulanParam = params.get("bulan") ?? "";
  const [bulanBawaan] = useState(bulanLalu);
  const bulan = /^\d{4}-(0[1-9]|1[0-2])$/.test(bulanParam) ? bulanParam : bulanBawaan;
  const jenjang = Object.hasOwn(JENJANG, params.get("jenjang") ?? "") ? (params.get("jenjang") ?? "") : "";
  const kelompokParam = params.get("kelompok") ?? "";

  const [akun, setAkun] = useState<Akun | null>(null);
  const [kelompokDaftar, setKelompokDaftar] = useState<Kelompok[] | null>(null);
  const [daftar, setDaftar] = useState<BarisDaftar[] | null>(null);
  const [lap, setLap] = useState<Laporan | null>(null);
  const [f, setF] = useState<Isian | null>(null);
  const [status, setStatus] = useState<StatusKirim | null>(null);
  const [memuat, setMemuat] = useState(false);
  const [galatMuat, setGalatMuat] = useState("");
  const [galatIsian, setGalatIsian] = useState<Record<string, string>>({});
  const [galatServer, setGalatServer] = useState("");
  const [mengirim, setMengirim] = useState(false);
  const [putaran, setPutaran] = useState(0);

  const kelompokAkun = !!akun?.kelompok_id;
  const kelompokEf = akun
    ? kelompokAkun
      ? String(akun.kelompok_id)
      : // kelompok di alamat hanya bila ada di cakupan akun (tautan lama/luar cakupan = kelompok pertama)
        (kelompokDaftar?.find((k) => String(k.id) === kelompokParam) ?? kelompokDaftar?.[0])?.id.toString() ?? ""
    : "";
  // Sama dengan backend: akun kelompok menulis (walau desa_id-nya ikut terisi), pusat menulis, desa/daerah membaca.
  const bolehUbah = !!akun && (kelompokAkun || (!akun.desa_id && !akun.daerah_id));
  const siap = !!akun && !!jenjang && !!kelompokEf;
  const kunci = `${kelompokEf}|${jenjang}|${bulan}`;

  const kunciRef = useRef(kunci);
  const bulanRef = useRef(bulan);
  const kunciGuruRef = useRef("kurikulum-guru:");
  const formRef = useRef<HTMLFormElement>(null);

  useEffect(() => {
    kunciRef.current = kunci;
    bulanRef.current = bulan;
  }, [kunci, bulan]);

  useEffect(() => {
    // Ditunda satu putaran: storage tidak ada saat render di server.
    Promise.resolve().then(() => {
      let u: Akun | null = null;
      try {
        const x = JSON.parse(localStorage.getItem("user") ?? "null");
        if (x) {
          u = { id: x.id, kelompok_id: x.kelompok_id ?? null, desa_id: x.desa_id ?? null, daerah_id: x.daerah_id ?? null };
          kunciGuruRef.current = `kurikulum-guru:${x.id ?? ""}`;
        }
      } catch {
        // penyimpanan diblokir atau rusak -- diperlakukan sebagai akun pusat tanpa nama diingat
      }
      setAkun(u ?? { id: "", kelompok_id: null, desa_id: null, daerah_id: null });
    });
  }, []);

  useEffect(() => {
    if (!akun || akun.kelompok_id) return;
    Promise.resolve().then(async () => {
      try {
        const r = await api<Kelompok[]>("/kelompoks");
        setKelompokDaftar(r.data);
      } catch {
        setKelompokDaftar([]);
      }
    });
  }, [akun]);

  const muatDaftar = useCallback(async () => {
    const b = bulan;
    try {
      const r = await api<BarisDaftar[]>(`/kurikulum/laporan/daftar?bulan=${b}`);
      if (bulanRef.current === b) setDaftar(r.data);
    } catch {
      if (bulanRef.current === b) setDaftar([]);
    }
  }, [bulan]);

  useEffect(() => {
    if (!akun) return;
    Promise.resolve().then(() => {
      setDaftar(null);
      muatDaftar();
    });
  }, [akun, muatDaftar]);

  function guruLokal() {
    try {
      return localStorage.getItem(kunciGuruRef.current) ?? "";
    } catch {
      return "";
    }
  }

  function kueri(k: string) {
    return `jenjang=${encodeURIComponent(jenjang)}&bulan=${bulan}${akun?.kelompok_id ? "" : `&kelompok_id=${k}`}`;
  }

  useEffect(() => {
    Promise.resolve().then(async () => {
      setLap(null);
      setF(null);
      setStatus(null);
      setGalatMuat("");
      setGalatIsian({});
      setGalatServer("");
      setMemuat(siap);
      if (!siap) return;
      const k = kunci;
      try {
        const r = await api<Laporan>(`/kurikulum/laporan?${kueri(kelompokEf)}`);
        // Jawaban usang: bulan/jenjang/kelompok sudah berganti selagi menunggu.
        if (kunciRef.current !== k) return;
        setLap(r.data);
        setF(isianDari(r.data, guruLokal()));
        setStatus(r.data.status_kirim);
      } catch (e) {
        if (kunciRef.current !== k) return;
        setGalatMuat(e instanceof Error ? e.message : "Gagal memuat laporan");
      } finally {
        if (kunciRef.current === k) setMemuat(false);
      }
    });
    // kueri() hanya membaca nilai yang sudah ada di kunci
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [kunci, siap]);

  const menunggu = status?.status === "menunggu";

  // Berantai, bukan setInterval: permintaan berikutnya baru dijadwalkan sesudah yang
  // sebelumnya selesai (putaran naik), jadi tidak pernah menumpuk di sinyal lemah.
  useEffect(() => {
    if (!menunggu) return;
    const k = kunci;
    const t = setTimeout(async () => {
      try {
        const r = await api<Laporan>(`/kurikulum/laporan?${kueri(kelompokEf)}`);
        if (kunciRef.current !== k) return;
        setStatus(r.data.status_kirim);
        if (r.data.status_kirim.status !== "menunggu") muatDaftar();
      } catch {
        // sinyal putus: putaran berikutnya mencoba lagi
      } finally {
        if (kunciRef.current === k) setPutaran((p) => p + 1);
      }
    }, 5000);

    return () => clearTimeout(t);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [menunggu, putaran, kunci]);

  function ganti(b: string, j: string, k: string) {
    const q = new URLSearchParams();
    q.set("bulan", b);
    if (j) q.set("jenjang", j);
    if (k && !kelompokAkun) q.set("kelompok", k);
    router.replace(`/kurikulum/laporan?${q.toString()}`);
  }

  function ubah(kunciIsian: keyof Isian, v: string) {
    setF((x) => (x ? { ...x, [kunciIsian]: v } : x));
    setGalatIsian((g) => {
      if (!g[kunciIsian]) return g;
      const n = { ...g };
      delete n[kunciIsian];

      return n;
    });
    if (kunciIsian === "guru") {
      try {
        localStorage.setItem(kunciGuruRef.current, v);
      } catch {
        // nama cuma tidak diingat
      }
    }
  }

  const munaqosah = bulan.endsWith("-12") || bulan.endsWith("-06");

  async function kirim(e: React.FormEvent) {
    e.preventDefault();
    if (!f || !lap || mengirim) return;
    const g: Record<string, string> = {};
    const jumlah = bulat(f.jumlah);
    const pertemuan = bulat(f.pertemuan);
    const hadir = desimal(f.hadir);
    const persen = desimal(f.persen);
    const nilaiRata = desimal(f.nilaiRata);
    const tuntas = bulat(f.tuntas);
    const lulus = munaqosah ? bulat(f.lulus) : null;
    if (!f.guru.trim()) g.guru = "Isi nama guru.";
    if (jumlah === null || Number.isNaN(jumlah)) g.jumlah = "Isi jumlah santri dengan angka bulat.";
    if (pertemuan === null || Number.isNaN(pertemuan)) g.pertemuan = "Isi pertemuan terlaksana dengan angka bulat.";
    if (hadir === null || Number.isNaN(hadir)) g.hadir = "Isi rata-rata santri hadir dengan angka.";
    if (Number.isNaN(persen)) g.persen = "Isi dengan angka, atau kosongkan.";
    if (Number.isNaN(nilaiRata)) g.nilaiRata = "Isi dengan angka, atau kosongkan.";
    if (Number.isNaN(tuntas)) g.tuntas = "Isi dengan angka bulat, atau kosongkan.";
    if (Number.isNaN(lulus)) g.lulus = "Isi dengan angka bulat, atau kosongkan.";
    if (!f.kendala) g.kendala = "Pilih kendala utama.";
    setGalatIsian(g);
    setGalatServer("");
    const pertama = Object.keys(g)[0];
    if (pertama) {
      formRef.current?.querySelector<HTMLElement>(`#l-${pertama}`)?.focus();

      return;
    }

    const k = kunci;
    setMengirim(true);
    try {
      const r = await api<Laporan>("/kurikulum/laporan", {
        method: "PUT",
        body: JSON.stringify({
          ...(kelompokAkun ? {} : { kelompok_id: Number(kelompokEf) }),
          jenjang,
          bulan,
          guru_nama: f.guru.trim(),
          jumlah_santri: jumlah,
          pertemuan_terlaksana: pertemuan,
          rata_hadir: hadir,
          persen_materi: persen,
          nilai_rata: nilaiRata,
          jumlah_tuntas: tuntas,
          ...(munaqosah ? { lulus_munaqosah: lulus } : {}),
          kendala: f.kendala,
          uraian: f.uraian.trim() || null,
          tindak_lanjut: f.tindak.trim() || null,
        }),
      });
      muatDaftar();
      if (kunciRef.current !== k) return;
      setLap(r.data);
      setF(isianDari(r.data, guruLokal()));
      setStatus(r.data.status_kirim);
    } catch (err) {
      if (kunciRef.current !== k) return;
      setGalatServer(err instanceof ApiError ? err.message : "Gagal mengirim, sinyal putus? Isiannya masih ada, coba lagi.");
    } finally {
      setMengirim(false);
    }
  }

  const adaKelompokPilih = !kelompokAkun && !!akun;

  return (
    <div className="mx-auto max-w-3xl space-y-4">
      <h2 className="text-xl font-bold text-gray-900">Laporan bulanan</h2>

      <div className="space-y-3">
        <div>
          <label htmlFor="l-bulan" className="mb-1 block text-xs font-semibold text-gray-600">Bulan</label>
          <input
            id="l-bulan"
            type="month"
            value={bulan}
            onChange={(e) => /^\d{4}-\d{2}$/.test(e.target.value) && ganti(e.target.value, jenjang, kelompokEf)}
            className={KELAS_ISIAN}
          />
        </div>
        {adaKelompokPilih && (
          <div>
            <label htmlFor="l-kelompok" className="mb-1 block text-xs font-semibold text-gray-600">Kelompok</label>
            <select
              id="l-kelompok"
              value={kelompokEf}
              onChange={(e) => ganti(bulan, jenjang, e.target.value)}
              className={KELAS_ISIAN}
            >
              {(kelompokDaftar ?? []).map((k) => (
                <option key={k.id} value={k.id}>{k.nama}</option>
              ))}
            </select>
          </div>
        )}
        <div>
          <label htmlFor="l-jenjang" className="mb-1 block text-xs font-semibold text-gray-600">Jenjang</label>
          <select id="l-jenjang" value={jenjang} onChange={(e) => ganti(bulan, e.target.value, kelompokEf)} className={KELAS_ISIAN}>
            <option value="">Pilih jenjang</option>
            {Object.entries(JENJANG).map(([k, v]) => (
              <option key={k} value={k}>{v}</option>
            ))}
          </select>
        </div>
      </div>

      <section aria-labelledby="l-daftar-judul" className="space-y-2">
        <h3 id="l-daftar-judul" className="text-base font-semibold text-gray-900">Laporan bulan ini</h3>
        {daftar === null && <p className="text-sm text-gray-600">Memuat…</p>}
        {daftar && daftar.length === 0 && <p className="text-sm text-gray-600">Belum ada laporan bulan ini.</p>}
        {daftar && daftar.length > 0 && (
          <ul className="overflow-hidden rounded-lg border border-gray-200 bg-white">
            {daftar.map((d) => (
              <li key={d.id} className="border-t border-gray-200 first:border-t-0">
                <button
                  type="button"
                  data-daftar={d.id}
                  onClick={() => ganti(bulan, d.jenjang, String(d.kelompok.id))}
                  className="grid min-h-11 w-full gap-0.5 px-3 py-2 text-left hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-inset focus:ring-emerald-500"
                >
                  <span className="break-words font-semibold text-gray-900">
                    {JENJANG[d.jenjang] ?? d.jenjang}
                    {!kelompokAkun && <span className="font-normal text-gray-600"> · {d.kelompok.nama}</span>}
                  </span>
                  <span className="break-words text-sm text-gray-600">{d.guru_nama}</span>
                  <StatusTeks s={d.status_kirim} kotak={false} />
                </button>
              </li>
            ))}
          </ul>
        )}
      </section>

      {!jenjang && <p className="text-sm text-gray-600">Pilih jenjang untuk mengisi laporan.</p>}
      {akun && !kelompokAkun && kelompokDaftar && kelompokDaftar.length === 0 && (
        <p className="text-sm text-gray-600">Belum ada kelompok dalam cakupan akun ini.</p>
      )}
      {memuat && <p className="text-sm text-gray-600">Memuat…</p>}
      {galatMuat && (
        <p role="alert" className="text-sm text-red-700">
          {galatMuat}
        </p>
      )}

      {lap && f && (
        <form ref={formRef} onSubmit={kirim} noValidate className="space-y-4" aria-label="Laporan bulanan">
          <h3 className="text-base font-semibold text-gray-900">
            {JENJANG[jenjang]}, {tglBulan(bulan)}
          </h3>
          <p className="text-xs text-gray-500">
            Tanggal lapor {tglPanjang(lap.tanggal_lapor)} · Tahun pelajaran {lap.tahun_pelajaran}
          </p>
          {!bolehUbah && <p className="text-sm text-gray-600">Hanya akun kelompok yang mengisi laporan.</p>}

          <fieldset disabled={!bolehUbah || mengirim} className="space-y-4">
            <Isi id="l-guru" label="Nama guru" galat={galatIsian.guru}>
              <input
                id="l-guru"
                value={f.guru}
                onChange={(e) => ubah("guru", e.target.value)}
                autoComplete="name"
                aria-invalid={!!galatIsian.guru}
                className={KELAS_ISIAN}
              />
            </Isi>
            <Isi
              id="l-jumlah"
              label="Jumlah santri"
              galat={galatIsian.jumlah}
              tanda={lap.usulan.jumlah_santri !== null && bulat(f.jumlah) === lap.usulan.jumlah_santri}
            >
              <input id="l-jumlah" inputMode="numeric" value={f.jumlah} onChange={(e) => ubah("jumlah", e.target.value)} aria-invalid={!!galatIsian.jumlah} className={KELAS_ISIAN} />
            </Isi>
            <Isi id="l-pertemuan" label="Pertemuan terlaksana" galat={galatIsian.pertemuan}>
              <input id="l-pertemuan" inputMode="numeric" value={f.pertemuan} onChange={(e) => ubah("pertemuan", e.target.value)} aria-invalid={!!galatIsian.pertemuan} className={KELAS_ISIAN} />
            </Isi>
            <Isi id="l-hadir" label="Rata-rata santri hadir" galat={galatIsian.hadir}>
              <input id="l-hadir" inputMode="decimal" value={f.hadir} onChange={(e) => ubah("hadir", e.target.value)} aria-invalid={!!galatIsian.hadir} className={KELAS_ISIAN} />
            </Isi>
            <div>
              <Isi id="l-persen" label="Materi tersampaikan (%)" galat={galatIsian.persen}>
                <input id="l-persen" inputMode="decimal" value={f.persen} onChange={(e) => ubah("persen", e.target.value)} aria-describedby="l-halaman" aria-invalid={!!galatIsian.persen} className={KELAS_ISIAN} />
              </Isi>
              <p id="l-halaman" className="mt-1 text-xs text-gray-500">{ketHalaman(lap.halaman_dinilai)}</p>
            </div>
            <Isi
              id="l-nilaiRata"
              label="Nilai rata-rata kelas"
              galat={galatIsian.nilaiRata}
              tanda={lap.usulan.nilai_rata !== null && desimal(f.nilaiRata) === lap.usulan.nilai_rata}
            >
              <input id="l-nilaiRata" inputMode="decimal" value={f.nilaiRata} onChange={(e) => ubah("nilaiRata", e.target.value)} aria-invalid={!!galatIsian.nilaiRata} className={KELAS_ISIAN} />
            </Isi>
            <Isi
              id="l-tuntas"
              label="Jumlah santri tuntas"
              galat={galatIsian.tuntas}
              tanda={lap.usulan.jumlah_tuntas !== null && bulat(f.tuntas) === lap.usulan.jumlah_tuntas}
            >
              <input id="l-tuntas" inputMode="numeric" value={f.tuntas} onChange={(e) => ubah("tuntas", e.target.value)} aria-invalid={!!galatIsian.tuntas} className={KELAS_ISIAN} />
            </Isi>
            {munaqosah && (
              <Isi id="l-lulus" label="Lulus munaqosah" galat={galatIsian.lulus}>
                <input id="l-lulus" inputMode="numeric" value={f.lulus} onChange={(e) => ubah("lulus", e.target.value)} aria-invalid={!!galatIsian.lulus} className={KELAS_ISIAN} />
              </Isi>
            )}
            <Isi id="l-kendala" label="Kendala utama" galat={galatIsian.kendala}>
              <select id="l-kendala" value={f.kendala} onChange={(e) => ubah("kendala", e.target.value)} aria-invalid={!!galatIsian.kendala} className={KELAS_ISIAN}>
                <option value="">Pilih kendala</option>
                {KENDALA.map((k) => (
                  <option key={k} value={k}>{k}</option>
                ))}
              </select>
            </Isi>
            <Isi id="l-uraian" label="Uraian">
              <textarea id="l-uraian" rows={3} maxLength={2000} value={f.uraian} onChange={(e) => ubah("uraian", e.target.value)} className={KELAS_AREA} />
            </Isi>
            <Isi id="l-tindak" label="Tindak lanjut">
              <textarea id="l-tindak" rows={3} maxLength={2000} value={f.tindak} onChange={(e) => ubah("tindak", e.target.value)} className={KELAS_AREA} />
            </Isi>
          </fieldset>

          {status && <div aria-live="polite"><StatusTeks s={status} kotak /></div>}
          {galatServer && (
            <p role="alert" className="rounded-lg bg-red-50 p-3 text-sm text-red-700">{galatServer}</p>
          )}
          {bolehUbah && (
            <button
              type="submit"
              disabled={mengirim}
              className="h-11 w-full rounded-lg bg-emerald-700 px-4 font-semibold text-white hover:bg-emerald-800 focus:outline-none focus:ring-2 focus:ring-emerald-500 disabled:opacity-60"
            >
              {mengirim ? "Mengirim…" : "Kirim"}
            </button>
          )}
        </form>
      )}
    </div>
  );
}

function tglBulan(b: string) {
  const [y, m] = b.split("-");

  return `${BULAN[Number(m) - 1] ?? ""} ${y}`;
}

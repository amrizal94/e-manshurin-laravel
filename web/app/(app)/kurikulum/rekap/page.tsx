"use client";

import { Suspense, useEffect, useState } from "react";
import Link from "next/link";
import { useSearchParams } from "next/navigation";
import { api } from "@/lib/api";
import { JENJANG, KATEGORI_NILAI, KATEGORI_NILAI_KELAS, formatAngka, rentangTanggal } from "@/lib/labels";

type Kategori = "sangat_baik" | "baik" | "cukup" | "perlu_perhatian";
interface Angka { nilai: number | null; kategori: Kategori | null }
interface Baris {
  id: number;
  nama: string;
  status_lapor: "sudah" | "sebagian" | "belum" | "tanpa_santri" | null;
  lapor: number | null;
  wajib: number | null;
  hadir: Angka;
  materi: Angka;
  nilai_rata: Angka;
  tuntas: Angka;
}
interface Rekap {
  periode: "bulan" | "minggu";
  dari: string;
  sampai: string;
  jenjang: string | null;
  tingkat: "kelompok" | "desa";
  baris: Baris[];
}

const LEGENDA: { k: Kategori; teks: string }[] = [
  { k: "sangat_baik", teks: "Sangat baik ≥ 85" },
  // Angka tampil satu desimal dan kategori diambil dari angka tampil itu, jadi 84,9 batas atas yang tepat.
  { k: "baik", teks: "Baik 75–84,9" },
  { k: "cukup", teks: "Cukup 60–74,9" },
  { k: "perlu_perhatian", teks: "Perlu perhatian < 60" },
];

const dua = (n: number) => String(n).padStart(2, "0");

/** Tanggal setempat, bukan toISOString() yang UTC (lihat rekap/page.tsx). */
function hariIniLokal(): string {
  const d = new Date();
  return `${d.getFullYear()}-${dua(d.getMonth() + 1)}-${dua(d.getDate())}`;
}

function Pil({ a }: { a: Angka }) {
  if (a.nilai === null || a.kategori === null) return <span className="text-gray-500">–</span>;
  const label = KATEGORI_NILAI[a.kategori];
  return (
    <span
      data-kategori={a.kategori}
      title={label}
      className={`inline-block rounded px-1.5 py-0.5 text-xs font-semibold tabular-nums ${KATEGORI_NILAI_KELAS[a.kategori]}`}
    >
      {formatAngka(a.nilai)}
      <span className="sr-only"> ({label})</span>
    </span>
  );
}

function StatusLapor({ b }: { b: Baris }) {
  switch (b.status_lapor) {
    case "sudah":
      return <span className="text-emerald-700">Sudah</span>;
    case "sebagian":
      return <span className="text-amber-800">Sebagian {b.lapor}/{b.wajib}</span>;
    case "belum":
      return <span className="font-semibold text-red-700">Belum lapor</span>;
    case "tanpa_santri":
      return <span className="text-gray-500">Tanpa santri</span>;
    default:
      return <span className="text-gray-500">–</span>;
  }
}

export default function RekapKurikulumPage() {
  // useSearchParams memaksa render di klien; tanpa Suspense build halaman ini gagal.
  return (
    <Suspense>
      <RekapKurikulum />
    </Suspense>
  );
}

function RekapKurikulum() {
  const params = useSearchParams();
  const [hariIni] = useState(hariIniLokal);

  const periode: "bulan" | "minggu" = params.get("periode") === "minggu" ? "minggu" : "bulan";
  const tanggalParam = params.get("tanggal") ?? "";
  const tanggal =
    periode === "bulan"
      ? /^\d{4}-(0[1-9]|1[0-2])/.test(tanggalParam) ? tanggalParam.slice(0, 7) : hariIni.slice(0, 7)
      : /^\d{4}-\d{2}-\d{2}$/.test(tanggalParam) ? tanggalParam : hariIni;
  const jenjangParam = params.get("jenjang") ?? "";
  const jenjang = Object.hasOwn(JENJANG, jenjangParam) ? jenjangParam : "";

  const [data, setData] = useState<Rekap | null>(null);
  const [error, setError] = useState("");
  const [loading, setLoading] = useState(true);

  function ganti(p: { periode?: string; tanggal?: string; jenjang?: string }) {
    // Dari window.location + history.replaceState (sinkron), bukan nilai render + router.replace: dua pilihan
    // beruntun sebelum navigasi selesai (HP lambat) tidak saling menimpa.
    const q = new URLSearchParams({
      periode, tanggal, jenjang, ...Object.fromEntries(new URLSearchParams(window.location.search)), ...p,
    });
    if (!q.get("jenjang")) q.delete("jenjang");
    window.history.replaceState(null, "", `/kurikulum/rekap?${q}`);
  }

  function gantiPeriode(baru: string) {
    // Bulan "2026-11" → minggu: hari ini bila bulannya sama, kalau tidak tanggal 1.
    const t =
      baru === "minggu"
        ? tanggal.slice(0, 7) === hariIni.slice(0, 7) ? hariIni : `${tanggal.slice(0, 7)}-01`
        : tanggal.slice(0, 7);
    ganti({ periode: baru, tanggal: t });
  }

  useEffect(() => {
    let batal = false;
    const q = new URLSearchParams({
      periode,
      tanggal: periode === "bulan" ? `${tanggal}-01` : tanggal,
    });
    if (jenjang) q.set("jenjang", jenjang);
    // eslint-disable-next-line react-hooks/set-state-in-effect
    setLoading(true);
    setError("");
    api<Rekap>(`/kurikulum/rekap?${q}`)
      .then((res) => { if (!batal) setData(res.data); })
      .catch((err) => { if (!batal) { setData(null); setError(err instanceof Error ? err.message : "Gagal memuat"); } })
      .finally(() => { if (!batal) setLoading(false); });
    return () => { batal = true; };
  }, [periode, tanggal, jenjang]);

  const input = "h-11 w-full rounded-lg border border-gray-300 px-3 text-base focus:border-emerald-500 focus:outline-none focus:ring-2 focus:ring-emerald-500";
  const bulanan = data ? data.periode === "bulan" : periode === "bulan";

  function hrefSantri(b: Baris, d: Rekap): string {
    const q = new URLSearchParams({ dari: d.dari, sampai: d.sampai });
    if (d.jenjang) q.set("jenjang", d.jenjang);
    q.set(d.tingkat === "kelompok" ? "kelompok_id" : "desa_id", String(b.id));
    // Filter rekap ini, untuk tautan "← Rekap" di halaman santri (bukan router.back: bisa keluar dari aplikasi).
    q.set("kembali", params.toString());
    return `/kurikulum/rekap/santri?${q}`;
  }

  return (
    <div className="space-y-4">
      <h2 className="text-xl font-bold text-gray-900">Rekap Kurikulum</h2>

      <div className="flex flex-wrap items-end gap-3">
        <div className="min-w-0 w-full sm:w-40">
          <label className="mb-1 block text-xs font-medium text-gray-600" htmlFor="rkk-periode">Periode</label>
          <select id="rkk-periode" className={input} value={periode} onChange={(e) => gantiPeriode(e.target.value)}>
            <option value="bulan">Bulan</option>
            <option value="minggu">Minggu</option>
          </select>
        </div>
        <div className="min-w-0 w-full sm:w-48">
          <label className="mb-1 block text-xs font-medium text-gray-600" htmlFor="rkk-tanggal">
            {periode === "bulan" ? "Bulan" : "Tanggal dalam minggu"}
          </label>
          <input
            id="rkk-tanggal"
            type={periode === "bulan" ? "month" : "date"}
            className={input}
            value={tanggal}
            onChange={(e) => { if (e.target.value) ganti({ tanggal: e.target.value }); }}
          />
        </div>
        <div className="min-w-0 w-full sm:w-56">
          <label className="mb-1 block text-xs font-medium text-gray-600" htmlFor="rkk-jenjang">Jenjang</label>
          <select id="rkk-jenjang" className={input} value={jenjang} onChange={(e) => ganti({ jenjang: e.target.value })}>
            <option value="">Semua jenjang</option>
            {Object.entries(JENJANG).map(([v, l]) => (
              <option key={v} value={v}>{l}</option>
            ))}
          </select>
        </div>
      </div>

      {error && <p className="rounded bg-red-50 p-2 text-sm text-red-700">{error}</p>}
      {loading && <p className="text-sm text-gray-600">Memuat…</p>}

      {data && (
        <>
          <p className="text-sm text-gray-700" data-rentang>
            {rentangTanggal(data.dari, data.sampai, data.periode === "minggu")}
          </p>
          <ul className="flex flex-wrap gap-2 text-xs" aria-label="Legenda kategori">
            {LEGENDA.map((l) => (
              <li key={l.k}>
                <span data-kategori={l.k} className={`inline-block rounded px-1.5 py-0.5 font-semibold ${KATEGORI_NILAI_KELAS[l.k]}`}>
                  {l.teks}
                </span>
              </li>
            ))}
          </ul>
          {data.periode === "minggu" && (
            <p className="text-xs text-gray-600">
              Periode minggu: nilai dari penilaian halaman buku; kehadiran &amp; materi hanya bulanan.
            </p>
          )}

          {data.baris.length === 0 ? (
            <p className="text-sm text-gray-600">Tidak ada kelompok dalam cakupan akun ini.</p>
          ) : (
            // relative: tanpa ini span sr-only (absolute) di sel angka lolos dari klip dan melebarkan halaman HP.
            <div className="relative overflow-x-auto rounded-xl border border-gray-200 bg-white">
              <table className="w-full text-sm" aria-label="Rekap kurikulum">
                <thead className="bg-gray-50 text-left text-xs text-gray-600">
                  <tr>
                    <th className="sticky left-0 w-40 min-w-[10rem] max-w-[10rem] bg-gray-50 p-2 lg:w-auto lg:min-w-[16rem] lg:max-w-none sm:p-3">
                      {data.tingkat === "desa" ? "Desa" : "Kelompok"}
                    </th>
                    {bulanan && <th className="whitespace-nowrap p-2 sm:p-3">Status lapor</th>}
                    {bulanan && <th className="whitespace-nowrap p-2 text-right sm:p-3">% Hadir</th>}
                    {bulanan && <th className="whitespace-nowrap p-2 text-right sm:p-3">% Materi</th>}
                    <th className="whitespace-nowrap p-2 text-right sm:p-3">Nilai rata</th>
                    <th className="whitespace-nowrap p-2 text-right sm:p-3">% Tuntas</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-gray-100">
                  {data.baris.map((b) => (
                    <tr key={b.id}>
                      <td className="sticky left-0 w-40 min-w-[10rem] max-w-[10rem] bg-white p-0 font-medium text-gray-900 lg:w-auto lg:min-w-[16rem] lg:max-w-none">
                        <Link
                          href={hrefSantri(b, data)}
                          className="block min-h-11 break-words p-2 hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-emerald-500 sm:p-3"
                        >
                          {b.nama}
                        </Link>
                      </td>
                      {bulanan && <td className="whitespace-nowrap p-2 sm:p-3"><StatusLapor b={b} /></td>}
                      {bulanan && <td className="p-2 text-right tabular-nums sm:p-3"><Pil a={b.hadir} /></td>}
                      {bulanan && <td className="p-2 text-right tabular-nums sm:p-3"><Pil a={b.materi} /></td>}
                      <td className="p-2 text-right tabular-nums sm:p-3"><Pil a={b.nilai_rata} /></td>
                      <td className="p-2 text-right tabular-nums sm:p-3"><Pil a={b.tuntas} /></td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </>
      )}
    </div>
  );
}

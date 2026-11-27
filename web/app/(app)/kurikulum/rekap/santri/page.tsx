"use client";

import { Suspense, useEffect, useState } from "react";
import Link from "next/link";
import { useSearchParams } from "next/navigation";
import { api } from "@/lib/api";
import { JENJANG, KATEGORI_NILAI, KATEGORI_NILAI_KELAS, formatAngka, rentangTanggal, tanggalHari } from "@/lib/labels";

interface KelompokOpsi { id: number; nama: string }
interface Riwayat {
  penilaian_id: number;
  tanggal: string;
  halaman: number | null;
  guru_nama: string | null;
  rata: number;
  nilai: { aspek: string; nilai: number }[];
}
interface Santri {
  id: number;
  nama: string;
  rata: number | null;
  kategori: string | null;
  tuntas: boolean | null;
  riwayat: Riwayat[];
}
interface Hasil {
  kelompok: { id: number; nama: string };
  jenjang: string;
  dari: string;
  sampai: string;
  santri: Santri[];
}

const dua = (n: number) => String(n).padStart(2, "0");
const TGL = /^\d{4}-\d{2}-\d{2}$/;

export default function RekapSantriPage() {
  // useSearchParams memaksa render di klien; tanpa Suspense build halaman ini gagal.
  return (
    <Suspense>
      <RekapSantri />
    </Suspense>
  );
}

function RekapSantri() {
  const params = useSearchParams();
  const kembali = params.get("kembali") ?? "";

  const [bawaan] = useState(() => {
    // Tanggal setempat, bukan toISOString(): lihat komentar di rekap/page.tsx.
    const d = new Date();
    const bln = `${d.getFullYear()}-${dua(d.getMonth() + 1)}`;
    const akhir = new Date(d.getFullYear(), d.getMonth() + 1, 0).getDate();
    return { dari: `${bln}-01`, sampai: `${bln}-${dua(akhir)}` };
  });

  const desaId = params.get("desa_id") ?? "";
  const kelompokParam = params.get("kelompok_id") ?? "";
  const jenjangParam = params.get("jenjang") ?? "";
  const jenjang = Object.hasOwn(JENJANG, jenjangParam) ? jenjangParam : "";
  const dariParam = params.get("dari") ?? "";
  const sampaiParam = params.get("sampai") ?? "";
  const dari = TGL.test(dariParam) ? dariParam : bawaan.dari;
  const sampai = TGL.test(sampaiParam) ? sampaiParam : bawaan.sampai;

  const [kelompoks, setKelompoks] = useState<KelompokOpsi[] | null>(null);
  const [hasil, setHasil] = useState<Hasil | null>(null);
  const [error, setError] = useState("");
  // Terpisah dari `error`: efek santri mengosongkan `error` tiap muat ulang, galat daftar kelompok jangan ikut hilang.
  const [galatKelompok, setGalatKelompok] = useState("");
  const [loading, setLoading] = useState(false);

  // Akun kelompok: daftar hanya satu, dipilih otomatis (server juga memakai kelompok akun).
  const kelompokId = kelompokParam || (kelompoks && kelompoks.length === 1 ? String(kelompoks[0].id) : "");

  useEffect(() => {
    let batal = false;
    api<KelompokOpsi[]>(`/kelompoks${desaId ? `?desa_id=${encodeURIComponent(desaId)}` : ""}`)
      .then((res) => { if (!batal) { setKelompoks(res.data); setGalatKelompok(""); } })
      .catch((err) => { if (!batal) { setKelompoks([]); setGalatKelompok(err instanceof Error ? err.message : "Gagal memuat kelompok"); } });
    return () => { batal = true; };
  }, [desaId]);

  const lengkap = kelompokId !== "" && jenjang !== "" && dari <= sampai;

  useEffect(() => {
    if (!lengkap) return;
    let batal = false;
    const q = new URLSearchParams({ kelompok_id: kelompokId, jenjang, dari, sampai });
    // eslint-disable-next-line react-hooks/set-state-in-effect
    setLoading(true);
    setError("");
    api<Hasil>(`/kurikulum/rekap/santri?${q}`)
      .then((res) => { if (!batal) setHasil(res.data); })
      .catch((err) => { if (!batal) { setHasil(null); setError(err instanceof Error ? err.message : "Gagal memuat"); } })
      .finally(() => { if (!batal) setLoading(false); });
    return () => { batal = true; };
  }, [lengkap, kelompokId, jenjang, dari, sampai]);

  function ganti(p: Record<string, string>) {
    // Dari window.location + history.replaceState (sinkron), bukan nilai render + router.replace: pilih kelompok
    // lalu jenjang sebelum navigasi pertama selesai (HP lambat) dulu menghapus kelompoknya.
    const q = new URLSearchParams({
      kelompok_id: kelompokId, jenjang, dari, sampai, ...Object.fromEntries(new URLSearchParams(window.location.search)), ...p,
    });
    for (const [k, v] of [...q]) if (!v) q.delete(k);
    window.history.replaceState(null, "", `/kurikulum/rekap/santri?${q}`);
  }

  const input = "h-11 w-full rounded-lg border border-gray-300 px-3 text-base focus:border-emerald-500 focus:outline-none focus:ring-2 focus:ring-emerald-500";
  const tampil = lengkap && hasil && hasil.kelompok.id === Number(kelompokId) && hasil.jenjang === jenjang;

  return (
    <div className="space-y-4">
      {/* Tautan biasa, bukan router.back(): riwayat tab bisa berisi situs lain (dibuka dari WA), dan kembali pun
          tidak memulihkan gulir karena rekap dimuat ulang. `kembali` = filter rekap asal; selalu di jalur ini. */}
      <Link
        href={`/kurikulum/rekap${kembali ? `?${kembali}` : ""}`}
        className="inline-flex min-h-11 items-center text-sm font-medium text-emerald-700 hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-500"
      >
        ← Rekap
      </Link>

      <div className="flex flex-wrap items-end gap-3">
        <div className="min-w-0 w-full sm:w-64">
          <label className="mb-1 block text-xs font-medium text-gray-600" htmlFor="rks-kelompok">Kelompok</label>
          <select id="rks-kelompok" className={input} value={kelompokId} onChange={(e) => ganti({ kelompok_id: e.target.value })}>
            <option value="">Pilih kelompok</option>
            {(kelompoks ?? []).map((k) => (
              <option key={k.id} value={k.id}>{k.nama}</option>
            ))}
          </select>
        </div>
        <div className="min-w-0 w-full sm:w-56">
          <label className="mb-1 block text-xs font-medium text-gray-600" htmlFor="rks-jenjang">Jenjang</label>
          <select id="rks-jenjang" className={input} value={jenjang} onChange={(e) => ganti({ jenjang: e.target.value })}>
            <option value="">Pilih jenjang</option>
            {Object.entries(JENJANG).map(([v, l]) => (
              <option key={v} value={v}>{l}</option>
            ))}
          </select>
        </div>
        <div className="min-w-0 w-full sm:w-40">
          <label className="mb-1 block text-xs font-medium text-gray-600" htmlFor="rks-dari">Dari</label>
          <input id="rks-dari" type="date" className={input} value={dari} onChange={(e) => { if (e.target.value) ganti({ dari: e.target.value }); }} />
        </div>
        <div className="min-w-0 w-full sm:w-40">
          <label className="mb-1 block text-xs font-medium text-gray-600" htmlFor="rks-sampai">Sampai</label>
          <input id="rks-sampai" type="date" className={input} value={sampai} onChange={(e) => { if (e.target.value) ganti({ sampai: e.target.value }); }} />
        </div>
      </div>

      {galatKelompok && <p className="rounded bg-red-50 p-2 text-sm text-red-700">{galatKelompok}</p>}
      {error && <p className="rounded bg-red-50 p-2 text-sm text-red-700">{error}</p>}
      {!lengkap && (
        <p className="text-sm text-gray-600">
          {dari > sampai ? "Tanggal \"Dari\" tidak boleh sesudah \"Sampai\"." : "Pilih kelompok dan jenjang."}
        </p>
      )}
      {lengkap && loading && <p className="text-sm text-gray-600">Memuat…</p>}

      {tampil && (
        <>
          <div>
            <h2 className="break-words text-xl font-bold text-gray-900">
              {hasil.kelompok.nama} · {JENJANG[hasil.jenjang] ?? hasil.jenjang}
            </h2>
            <p className="text-sm text-gray-700">{rentangTanggal(hasil.dari, hasil.sampai)}</p>
          </div>

          {hasil.santri.length === 0 ? (
            <p className="text-sm text-gray-600">
              Belum ada santri di jenjang ini.{" "}
              <Link href="/jamaah" className="font-medium text-emerald-700 underline focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-500">
                Data Jamaah
              </Link>
            </p>
          ) : (
            <ul className="divide-y divide-gray-100 rounded-xl border border-gray-200 bg-white">
              {hasil.santri.map((s) => (
                <li key={s.id}>
                  <details>
                    <summary className="flex min-h-11 cursor-pointer flex-wrap items-center gap-x-3 gap-y-1 p-3 text-sm focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-emerald-500">
                      <span className="min-w-0 flex-1 basis-40 break-words font-medium text-gray-900">{s.nama}</span>
                      {s.rata !== null && s.kategori ? (
                        <span
                          data-kategori={s.kategori}
                          title={KATEGORI_NILAI[s.kategori]}
                          className={`inline-block rounded px-1.5 py-0.5 text-xs font-semibold tabular-nums ${KATEGORI_NILAI_KELAS[s.kategori]}`}
                        >
                          {formatAngka(s.rata)}
                          <span className="sr-only"> ({KATEGORI_NILAI[s.kategori]})</span>
                        </span>
                      ) : (
                        <span className="text-gray-500">–</span>
                      )}
                      {s.tuntas === true && <span className="text-emerald-700">Tuntas</span>}
                      {s.tuntas === false && <span className="text-red-700">Belum tuntas</span>}
                      {s.tuntas === null && <span className="text-gray-500">Belum dinilai</span>}
                      <span className="text-xs text-gray-600">{s.riwayat.length} lembar</span>
                    </summary>
                    <ul className="space-y-2 border-t border-gray-100 bg-gray-50 p-3 text-sm">
                      {s.riwayat.length === 0 && <li className="text-gray-600">Belum ada nilai pada rentang ini.</li>}
                      {s.riwayat.map((r) => (
                        <li key={r.penilaian_id} className="break-words">
                          <p className="text-gray-900">
                            <span className="font-medium">{tanggalHari(r.tanggal)}</span>
                            {r.halaman !== null && <span> · hal. {r.halaman}</span>}
                            {r.guru_nama && <span className="text-gray-600"> · {r.guru_nama}</span>}
                            <span className="ml-2 font-semibold tabular-nums">{formatAngka(r.rata)}</span>
                          </p>
                          <p className="text-xs tabular-nums text-gray-700">
                            {r.nilai.map((n) => `${n.aspek} ${formatAngka(n.nilai)}`).join(" · ")}
                          </p>
                        </li>
                      ))}
                    </ul>
                  </details>
                </li>
              ))}
            </ul>
          )}
        </>
      )}
    </div>
  );
}

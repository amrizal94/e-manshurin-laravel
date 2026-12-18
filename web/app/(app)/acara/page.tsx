"use client";

import { useEffect, useState } from "react";
import { api, unduh } from "@/lib/api";
import { useRoleGuard } from "@/lib/useRoleGuard";

interface Peserta {
  nama: string;
  peran: "koordinator" | "mt" | "ms" | "ppg";
  konfirmasi_at: string | null;
  hadir_at: string | null;
}

interface Kelompok {
  id: number;
  desa: string;
  nama: string;
  koordinator: Peserta[];
  mt_ms: Peserta[];
}

interface RekapAcara {
  acara: { nama: string; tanggal: string; konfirmasi?: boolean };
  slot?: { key: "koordinator" | "mt_ms"; label: string }[];
  kelompok: Kelompok[];
  ppg: Peserta[];
}

const ROLE = ["super_admin", "admin"];
const SLOT = [
  { key: "koordinator", label: "Koordinator GG" },
  { key: "mt_ms", label: "MT/MS" },
] as const;
const TANGGAL = new Intl.DateTimeFormat("id-ID", { dateStyle: "full", timeZone: "UTC" });
const JAM = new Intl.DateTimeFormat("en-GB", { timeZone: "Asia/Jakarta", hour: "2-digit", minute: "2-digit" });
const TOMBOL = "rounded-lg border border-gray-300 px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50 disabled:opacity-50";
const PANEL = "rounded-xl border border-gray-200 bg-white";

function jam(waktu: string | null) {
  return waktu ? JAM.format(new Date(waktu)) : "—";
}

function IsiSlot({ peserta }: { peserta: Peserta[] }) {
  if (peserta.length === 0) return <span className="text-sm text-gray-500">Belum</span>;

  return (
    <ul className="space-y-1.5 text-sm">
      {peserta.map((orang, i) => (
        <li key={i} className="space-y-0.5">
          <div className="break-words font-medium text-gray-900">
            {orang.nama}
            {(orang.peran === "mt" || orang.peran === "ms") && (
              <span className="font-normal text-gray-500"> · {orang.peran.toUpperCase()}</span>
            )}
          </div>
          {orang.hadir_at ? (
            <span className="rounded bg-emerald-50 px-2 py-0.5 text-xs font-medium text-emerald-700">Hadir {jam(orang.hadir_at)}</span>
          ) : (
            <span className="rounded bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-700">Konfirmasi</span>
          )}
        </li>
      ))}
    </ul>
  );
}

export default function AcaraPage() {
  useRoleGuard(ROLE);
  const [data, setData] = useState<RekapAcara | null>(null);
  const [tampilPpg, setTampilPpg] = useState(false);
  const [loading, setLoading] = useState(true);
  const [mengunduh, setMengunduh] = useState(false);
  const [error, setError] = useState("");

  async function muat() {
    setLoading(true);
    setError("");
    try {
      const res = await api<RekapAcara>("/acara/rekap");
      setData(res.data);
    } catch (err) {
      setError(err instanceof Error ? err.message : "Gagal memuat");
    } finally {
      setLoading(false);
    }
  }

  useEffect(() => {
    Promise.resolve().then(() => {
      const user = JSON.parse(localStorage.getItem("user") ?? "null");
      setTampilPpg(!!user && !user.desa_id && !user.kelompok_id);
      void muat();
    });
  }, []);

  async function unduhCsv() {
    setError("");
    setMengunduh(true);
    try {
      await unduh("/acara/ekspor", "absensi-acara.csv");
    } catch (err) {
      setError(err instanceof Error ? err.message : "Gagal mengunduh");
    } finally {
      setMengunduh(false);
    }
  }

  const perDesa = new Map<string, Kelompok[]>();
  for (const kelompok of data?.kelompok ?? []) {
    const daftar = perDesa.get(kelompok.desa);
    if (daftar) daftar.push(kelompok);
    else perDesa.set(kelompok.desa, [kelompok]);
  }
  const slotAktif = data?.slot ?? SLOT;
  const slot = data?.kelompok.flatMap((kelompok) => slotAktif.map(({ key }) => kelompok[key])) ?? [];
  const jumlahKonfirmasi = slot.filter((orang) => orang.some((p) => p.konfirmasi_at)).length;
  const jumlahHadir = slot.filter((orang) => orang.some((p) => p.hadir_at)).length;
  const kelompokLengkap = data?.kelompok.filter((kelompok) =>
    slotAktif.every(({ key }) => kelompok[key].some((p) => p.hadir_at))
  ).length ?? 0;

  const ringkasan = [
    ...(data?.acara.konfirmasi === false ? [] : [{ label: "Slot terkonfirmasi", nilai: `${jumlahKonfirmasi}/${slot.length}` }]),
    { label: "Slot hadir", nilai: `${jumlahHadir}/${slot.length}` },
    { label: "Kelompok lengkap hadir", nilai: `${kelompokLengkap}/${data?.kelompok.length ?? 0}` },
  ];
  if (data && tampilPpg) {
    ringkasan.push({
      label: "PPG konfirmasi / hadir",
      nilai: `${data.ppg.filter((p) => p.konfirmasi_at).length} / ${data.ppg.filter((p) => p.hadir_at).length}`,
    });
  }

  return (
    <div className="space-y-5">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h2 className="text-xl font-bold text-gray-900">{data?.acara.nama ?? "Absensi Acara"}</h2>
          {data && <p className="mt-1 text-sm text-gray-500">{TANGGAL.format(new Date(data.acara.tanggal))}</p>}
        </div>
        <div className="flex flex-wrap gap-2">
          <button type="button" className={TOMBOL} onClick={muat} disabled={loading}>
            {loading ? "Memuat..." : "Muat ulang"}
          </button>
          <button type="button" onClick={unduhCsv} disabled={mengunduh || !data}
            className="rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-700 disabled:opacity-50">
            {mengunduh ? "Menyiapkan..." : "Unduh CSV"}
          </button>
        </div>
      </div>

      {error && <p role="alert" className="rounded bg-red-50 p-2 text-sm text-red-700">{error}</p>}

      {data && (
        <>
          <dl className="grid grid-cols-2 gap-3 xl:grid-cols-4">
            {ringkasan.map(({ label, nilai }) => (
              <div key={label} className={`${PANEL} p-3 sm:p-4`}>
                <dt className="text-sm text-gray-500">{label}</dt>
                <dd className="mt-1 text-xl font-semibold text-gray-900">{nilai}</dd>
              </div>
            ))}
          </dl>

          <p className="text-xs text-gray-500">Jam dalam WIB</p>
          {perDesa.size === 0 && <p className="text-sm text-gray-500">Belum ada kelompok dalam cakupan akun.</p>}
          {Array.from(perDesa, ([desa, kelompok]) => (
            <section key={desa} className="space-y-2">
              <h3 className="font-semibold text-gray-900">Desa {desa}</h3>
              <div className="space-y-2 sm:hidden">
                {kelompok.map((item) => (
                  <article key={item.id} className={`${PANEL} p-3`}>
                    <h4 className="font-semibold text-gray-900">{item.nama}</h4>
                    <dl className="mt-3 grid grid-cols-2 gap-3">
                      {slotAktif.map(({ key, label }) => (
                        <div key={key} className="min-w-0">
                          <dt className="mb-1 text-xs font-medium text-gray-500">{label}</dt>
                          <dd><IsiSlot peserta={item[key]} /></dd>
                        </div>
                      ))}
                    </dl>
                  </article>
                ))}
              </div>
              <div className={`${PANEL} hidden overflow-x-auto sm:block`}>
                <table aria-label={`Absensi Desa ${desa}`} className="w-full table-fixed text-sm">
                  <thead className="bg-gray-50 text-left text-xs text-gray-500">
                    <tr>
                      <th scope="col" className="w-1/4 p-3">Kelompok</th>
                      {slotAktif.map(({ key, label }) => <th key={key} scope="col" className="p-3">{label}</th>)}
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-gray-100">
                    {kelompok.map((item) => (
                      <tr key={item.id} className="align-top">
                        <th scope="row" className="break-words p-3 text-left font-medium text-gray-900">{item.nama}</th>
                        {slotAktif.map(({ key }) => <td key={key} className="p-3"><IsiSlot peserta={item[key]} /></td>)}
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </section>
          ))}

          {tampilPpg && (
            <section className="space-y-2">
              <h3 className="font-semibold text-gray-900">Pengurus PPG</h3>
              <div className={`${PANEL} overflow-x-auto`}>
                <table aria-label="Absensi Pengurus PPG" className="w-full text-sm">
                  <thead className="bg-gray-50 text-left text-xs text-gray-500">
                    <tr>
                      <th scope="col" className="p-3">Nama</th>
                      <th scope="col" className="w-1/4 p-3">Konfirmasi</th>
                      <th scope="col" className="w-1/4 p-3">Hadir</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-gray-100">
                    {data.ppg.map((orang, i) => (
                      <tr key={i}>
                        <th scope="row" className="break-all p-3 text-left font-medium text-gray-900">{orang.nama}</th>
                        <td className="p-3 text-gray-700">{jam(orang.konfirmasi_at)}</td>
                        <td className="p-3 text-gray-700">{jam(orang.hadir_at)}</td>
                      </tr>
                    ))}
                    {data.ppg.length === 0 && (
                      <tr><td colSpan={3} className="p-3 text-gray-500">Belum ada pengurus PPG tercatat.</td></tr>
                    )}
                  </tbody>
                </table>
              </div>
            </section>
          )}
        </>
      )}
    </div>
  );
}

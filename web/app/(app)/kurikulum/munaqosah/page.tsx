"use client";

import { Suspense, useEffect, useState } from "react";
import { useSearchParams } from "next/navigation";
import { api, unduh } from "@/lib/api";

interface Kelompok { id: number; nama: string; desa_id: number; desa: string }
interface Rincian {
  jenjang: string;
  status: "Sudah lapor" | "Belum lapor";
  peserta: number | null;
  lulus: number | null;
  mengulang: number | null;
  tidak_hadir: number | null;
  catatan: string | null;
  diperbarui: string | null;
}
interface Baris extends Kelompok {
  jumlah: number;
  status: "Lengkap" | "Sebagian" | "Belum lapor";
  belum: string[];
  rincian: Rincian[];
}

const label = {
  kelompok: "Kelompok", lengkap: "Lengkap", sebagian: "Sebagian", belum_lapor: "Belum lapor",
  peserta: "Peserta", lulus: "Lulus", mengulang: "Mengulang", tidak_hadir: "Tidak hadir",
};
interface Rekap {
  tahun_pelajaran: string;
  semester: number;
  pilihan_tp: string[];
  pilihan_kelompok: Kelompok[];
  ringkasan: Record<keyof typeof label, number>;
  baris: Baris[];
}

const jalur = "/kurikulum/munaqosah";
const pilih = "mt-1 block w-full rounded-lg border border-gray-300 bg-white p-2 text-gray-900";
const memuat = <p role="status" className="text-gray-500">Memuat rekap munaqosah…</p>;

export default function MunaqosahPage() {
  return <Suspense fallback={memuat}><Munaqosah /></Suspense>;
}

function Munaqosah() {
  const params = useSearchParams();
  const query = params.toString();
  const [hasil, setHasil] = useState<{ query: string; data?: Rekap; error?: string }>();
  const [mengunduh, setMengunduh] = useState(false);
  const [gagal, setGagal] = useState("");

  useEffect(() => {
    let aktif = true;
    api<Rekap>(`${jalur}?${query}`)
      .then(({ data }) => { if (aktif) setHasil({ query, data }); })
      .catch((err) => { if (aktif) setHasil({ query, error: err.message }); });
    return () => { aktif = false; };
  }, [query]);

  if (hasil?.query !== query) return memuat;
  if (!hasil.data) return (
    <p role="alert" className="text-red-600">
      Gagal memuat rekap. {hasil.error} <button className="underline" onClick={() => window.location.reload()}>Coba lagi</button>
    </p>
  );

  const data = hasil.data;
  const tp = data.tahun_pelajaran;
  const desa = params.get("desa_id") ?? "";
  const kelompok = params.get("kelompok_id") ?? "";
  const daftarDesa = new Map(data.pilihan_kelompok.map((k) => [k.desa_id, k.desa]));
  const pilihan = data.pilihan_kelompok.filter((k) => !desa || String(k.desa_id) === desa);
  const belum = data.baris.filter((k) => k.belum.length > 0);

  // Sertakan periode jawaban API juga saat halaman dibuka tanpa parameter.
  function filter(ubah: Record<string, string> = {}) {
    const q = new URLSearchParams({
      tahun_pelajaran: tp, semester: String(data.semester), desa_id: desa, kelompok_id: kelompok, ...ubah,
    });
    if (!q.get("desa_id")) q.delete("desa_id");
    if (!q.get("kelompok_id")) q.delete("kelompok_id");
    return q;
  }

  function ganti(ubah: Record<string, string>) {
    setGagal("");
    window.history.replaceState(null, "", `${jalur}?${filter(ubah)}`);
  }

  async function excel() {
    setMengunduh(true);
    setGagal("");
    try {
      await unduh(`${jalur}/ekspor?${filter()}`, `munaqosah-${tp.replace("/", "-")}-semester-${data.semester}.xlsx`);
    } catch (err) {
      setGagal(err instanceof Error ? err.message : "Gagal mengunduh Excel.");
    } finally {
      setMengunduh(false);
    }
  }

  return (
    <div className="space-y-5">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <h2 className="judul-hud text-xl text-gray-900">Rekap Munaqosah</h2>
        <button onClick={excel} disabled={mengunduh || !data.baris.length}
          className="rounded-lg bg-emerald-700 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">
          {mengunduh ? "Mengunduh…" : "Unduh Excel"}
        </button>
      </div>
      {gagal && <p role="alert" className="text-red-600">{gagal}</p>}

      <div className="grid grid-cols-2 gap-3 text-sm text-gray-600 lg:grid-cols-4">
        <label>Tahun pelajaran
          <select className={pilih} value={tp} onChange={(e) => ganti({ tahun_pelajaran: e.target.value })}>
            {data.pilihan_tp.map((t) => <option key={t}>{t}</option>)}
          </select>
        </label>
        <label>Semester
          <select className={pilih} value={data.semester} onChange={(e) => ganti({ semester: e.target.value })}>
            <option>1</option><option>2</option>
          </select>
        </label>
        <label>Desa
          <select className={pilih} value={desa} onChange={(e) => ganti({ desa_id: e.target.value, kelompok_id: "" })}>
            <option value="">Semua desa</option>
            {Array.from(daftarDesa, ([id, nama]) => <option key={id} value={id}>{nama}</option>)}
          </select>
        </label>
        <label>Kelompok
          <select className={pilih} value={kelompok} onChange={(e) => ganti({ kelompok_id: e.target.value })}>
            <option value="">Semua kelompok</option>
            {pilihan.map((k) => <option key={k.id} value={k.id}>{k.nama}{!desa && ` · ${k.desa}`}</option>)}
          </select>
        </label>
      </div>

      {!data.baris.length ? <p className="text-gray-500">Tidak ada kelompok untuk filter ini.</p> : <>
        <dl className="grid grid-cols-2 gap-3 sm:grid-cols-4">
          {(Object.keys(label) as (keyof typeof label)[]).map((key) => (
            <div key={key} className="rounded-xl border border-gray-200 bg-white p-3">
              <dt className="text-sm text-gray-600">{label[key]}</dt>
              <dd className="angka-hud mt-1 text-2xl text-gray-900">{data.ringkasan[key]}</dd>
            </div>
          ))}
        </dl>
        <p className="text-sm text-gray-600">
          Kelompok lengkap jika ketujuh jenjang sudah lapor. ✓ = sudah lapor, – = belum lapor. Di rincian, angka 0 berarti sudah dilaporkan dengan 0 peserta.
          Total termasuk laporan sebagian. Pilih nama kelompok untuk melihat rincian.
        </p>
        <section className="rounded-xl border border-gray-200 bg-white p-4 text-sm text-gray-700">
          <h3 className="mb-2 font-semibold">Belum lengkap ({belum.length})</h3>
          {belum.length === 0 ? <p>Semua kelompok sudah lengkap.</p> : (
            <ul className="divide-y divide-gray-200">
              {belum.map((k) => <li key={k.id} className="py-2">
                <strong>{k.desa} · {k.nama}</strong> — {k.belum.join(", ")}
              </li>)}
            </ul>
          )}
        </section>
        <div className="relative overflow-x-auto rounded-xl border border-gray-200 bg-white">
          <table className="w-full whitespace-nowrap text-center text-sm text-gray-700">
            <thead className="bg-gray-50">
              <tr>
                <th className="p-3 text-left">Desa</th><th className="p-3 text-left">Kelompok</th>
                {data.baris[0].rincian.map((r) => <th className="p-2" key={r.jenjang}>{r.jenjang}</th>)}
                <th className="p-3">Progres</th><th className="p-3">Status</th>
              </tr>
            </thead>
            <tbody>{data.baris.map((k) => <Status key={k.id} k={k} />)}</tbody>
          </table>
        </div>
      </>}
    </div>
  );
}

function Status({ k }: { k: Baris }) {
  const [buka, setBuka] = useState(false);
  return (
    <>
      <tr className="border-t border-gray-200">
        <td className="p-3 text-left">{k.desa}</td>
        <th className="text-left">
          <button className="p-3 text-emerald-700" aria-expanded={buka} onClick={() => setBuka(!buka)}>
            {buka ? "▾" : "▸"} {k.nama}
          </button>
        </th>
        {k.rincian.map((r) => (
          <td key={r.jenjang} title={r.status} className={r.peserta === null ? "text-gray-500" : "font-semibold text-emerald-700"}>
            <span aria-hidden="true">{r.peserta === null ? "–" : "✓"}</span>
            <span className="sr-only">{r.status}</span>
          </td>
        ))}
        <td>{k.jumlah}/{k.rincian.length}</td>
        <td className={k.status === "Belum lapor" ? "text-red-700" : k.status === "Sebagian" ? "text-amber-800" : "text-emerald-700"}>{k.status}</td>
      </tr>
      {buka && (
        <tr><td colSpan={k.rincian.length + 4} className="bg-gray-50 p-3">
          <table className="w-full text-right tabular-nums">
            <thead><tr>
              <th className="text-left">Jenjang</th><th>Peserta</th><th>Lulus</th><th>Mengulang</th><th>Tidak hadir</th>
              <th className="px-4 text-left">Catatan</th><th>Diperbarui (WIB)</th>
            </tr></thead>
            <tbody>{k.rincian.map((r) => (
              <tr key={r.jenjang}>
                <th className="py-1 text-left font-normal">{r.jenjang}</th>
                <td>{r.peserta ?? "–"}</td><td>{r.lulus ?? "–"}</td><td>{r.mengulang ?? "–"}</td><td>{r.tidak_hadir ?? "–"}</td>
                <td className="max-w-xs px-4 text-left whitespace-pre-wrap break-words">{r.catatan}</td>
                <td>{r.diperbarui}</td>
              </tr>
            ))}</tbody>
          </table>
        </td></tr>
      )}
    </>
  );
}

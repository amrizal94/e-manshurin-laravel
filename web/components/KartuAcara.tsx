"use client";

import Link from "next/link";
import { useEffect, useState } from "react";
import { BASE, type ApiResponse } from "@/lib/api";

type Peserta = { konfirmasi_at: string | null; hadir_at: string | null };
type RekapAcara = {
  acara: { tanggal: string; konfirmasi?: boolean };
  slot?: { key: "koordinator" | "mt_ms"; label: string }[];
  kelompok: { id: number; desa: string; nama: string; koordinator: Peserta[]; mt_ms: Peserta[] }[];
};

const SLOT = [{ key: "koordinator", label: "GG" }, { key: "mt_ms", label: "MT/MS" }] as const;
const STATUS = [
  { nama: "Hadir", simbol: "✓", batang: "bg-emerald-500", pil: "bg-emerald-50 text-emerald-700" },
  { nama: "Konfirmasi", simbol: "●", batang: "bg-blue-500", pil: "bg-blue-50 text-blue-800" },
  { nama: "Belum", simbol: "–", batang: "bg-gray-300", pil: "bg-gray-100 text-gray-700" },
] as const;
const HARI_JAKARTA = new Intl.DateTimeFormat("sv-SE", { timeZone: "Asia/Jakarta" });
const TANGGAL = new Intl.DateTimeFormat("id-ID", { day: "numeric", month: "short", timeZone: "UTC" });

export default function KartuAcara() {
  const [data, setData] = useState<RekapAcara | null>(null);

  useEffect(() => {
    const controller = new AbortController();
    async function muat() {
      const user = JSON.parse(localStorage.getItem("user") ?? "null") as { roles?: { name: string }[] } | null;
      if (!user?.roles?.some(({ name }) => name === "super_admin" || name === "admin")) return;

      const token = localStorage.getItem("token");
      // Permintaan tambahan ini tidak perlu mengalihkan dashboard jika gagal.
      const res = await fetch(`${BASE}/acara/rekap`, {
        headers: { Accept: "application/json", ...(token ? { Authorization: `Bearer ${token}` } : {}) },
        signal: controller.signal,
      });
      if (!res.ok) return;
      const rekap = await res.json() as ApiResponse<RekapAcara>;
      if (rekap.success && !controller.signal.aborted) setData(rekap.data);
    }
    void muat().catch(() => {});
    return () => controller.abort();
  }, []);

  if (!data?.kelompok?.length) return null;
  const tanggal = new Date(data.acara?.tanggal);
  const selisihHari = (Date.parse(HARI_JAKARTA.format(new Date())) - tanggal.getTime()) / 86_400_000;
  if (!Number.isFinite(selisihHari) || selisihHari > 7) return null;

  const slotAktif = data.slot ?? SLOT;
  const fokusHadir = data.acara.konfirmasi === false || selisihHari >= 0;
  const kelompok = data.kelompok.map((klp) => {
    const slot = slotAktif.map(({ key, label }) => {
      const orang = klp[key];
      const hadir = orang.some((p) => p.hadir_at);
      const status = hadir ? STATUS[0] : orang.length ? STATUS[1] : STATUS[2];
      return { label, status, selesai: fokusHadir ? hadir : orang.some((p) => p.konfirmasi_at) };
    });
    return { ...klp, slot, selesai: slot.filter((s) => s.selesai).length };
  });
  const slot = kelompok.flatMap((klp) => klp.slot);
  const selesai = slot.filter((s) => s.selesai).length;
  const lengkap = kelompok.filter((klp) => klp.selesai === slotAktif.length).length;
  const statusSlot = STATUS.map((status) => ({ ...status, jumlah: slot.filter((s) => s.status === status).length }));
  const perDesa = new Map<string, typeof kelompok>();
  for (const klp of kelompok) {
    const daftar = perDesa.get(klp.desa);
    if (daftar) daftar.push(klp);
    else perDesa.set(klp.desa, [klp]);
  }
  const desa = Array.from(perDesa, ([nama, daftar]) => ({
    nama, daftar, lengkap: daftar.filter((klp) => klp.selesai === slotAktif.length).length,
    selesai: daftar.reduce((jumlah, klp) => jumlah + klp.selesai, 0), total: daftar.length * slotAktif.length,
  })).sort((a, b) => a.selesai / a.total - b.selesai / b.total);

  return (
    <section className="space-y-3 rounded-xl border border-gray-200 bg-white p-4">
      <div className="flex flex-wrap items-center justify-between gap-x-3 gap-y-1">
        <h3 className="text-xs font-semibold uppercase tracking-widest text-gray-900">
          Absensi Acara <time dateTime={data.acara.tanggal} className="whitespace-nowrap text-gray-500">· {TANGGAL.format(tanggal)}</time>
        </h3>
        <Link href="/acara" className="text-sm font-medium text-blue-800 hover:underline">Detail nama →</Link>
      </div>
      <div>
        <p className="text-sm text-gray-600"><span className="angka-hud mr-2 text-3xl text-gray-900">{selesai}/{slot.length}</span>{fokusHadir ? "Hadir" : "Terkonfirmasi"}</p>
        <p className="mt-1 text-xs text-gray-500">{lengkap}/{kelompok.length} kelompok lengkap · {slot.length - selesai} slot {fokusHadir ? "belum hadir" : "belum terkonfirmasi"}</p>
      </div>
      <div>
        <div aria-hidden="true" className="flex h-1.5 overflow-hidden rounded-full">
          {statusSlot.map(({ nama, batang, jumlah }) => <div key={nama} className={batang} style={{ flexGrow: jumlah }} />)}
        </div>
        <ul className="mt-2 flex flex-wrap gap-x-3 gap-y-1 text-xs text-gray-600">
          {statusSlot.map(({ nama, simbol, jumlah }) => <li key={nama}>{simbol} {nama} {jumlah}</li>)}
        </ul>
      </div>
      <div className="space-y-1">
        {desa.map(({ nama, daftar, lengkap, selesai, total }) => (
          <details key={nama} className="rounded-lg bg-gray-50 px-2 text-sm text-gray-700">
            <summary className="cursor-pointer py-2">
              <span className="inline-flex w-[calc(100%_-_1.75em)] items-baseline justify-between gap-2 align-top">
                <span className="min-w-0 break-words font-medium">Desa {nama}</span>
                <span className="shrink-0 text-xs tabular-nums text-gray-500">{lengkap}/{daftar.length} klp · {selesai}/{total}</span>
              </span>
            </summary>
            <ul className="divide-y divide-gray-100">
              {daftar.map((klp) => (
                <li key={klp.id} className="flex items-center gap-2 py-1.5">
                  <span className="min-w-0 flex-1 break-words">{klp.nama}</span>
                  {klp.slot.map(({ label, status }) => (
                    <span key={label} className={`shrink-0 rounded px-1.5 py-0.5 text-xs ${status.pil}`}>
                      {label} <span aria-hidden="true">{status.simbol}</span><span className="sr-only"> {status.nama}</span>
                    </span>
                  ))}
                </li>
              ))}
            </ul>
          </details>
        ))}
      </div>
    </section>
  );
}

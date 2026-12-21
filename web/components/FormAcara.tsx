"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import dynamic from "next/dynamic";
import QRCode from "qrcode";
import { api, ApiError, type ApiResponse } from "@/lib/api";
import { useKonfirmasi } from "@/components/Konfirmasi";

const PetaAcara = dynamic(() => import("./PetaAcara"), { ssr: false, loading: () => <p className="h-52 text-sm text-gray-500">Memuat peta...</p> });

export interface Acara {
  kode: string;
  nama: string;
  daerah_id: number | null;
  daerah: string | null;
  tanggal: string;
  konfirmasi_mulai: string;
  hadir_mulai: string;
  konfirmasi: boolean;
  peran: "mt" | null;
  lat: number | null;
  lng: number | null;
  radius_m: number;
  penutup: string | null;
  peserta: number;
  status: "akan_datang" | "berjalan" | "lewat";
}

export interface MetaAcara {
  wa_hadir: string;
  daerah: { id: number; nama: string }[];
}

const TOMBOL = "rounded-lg border border-gray-300 px-3 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50 disabled:opacity-50";
const UTAMA = "rounded-lg bg-emerald-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-emerald-700 disabled:opacity-50";
const INPUT = "mt-1 block w-full min-w-0 rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-900";
const TANGGAL = new Intl.DateTimeFormat("id-ID", { dateStyle: "medium", timeZone: "UTC" });
const tanggalPendek = (t: string) => t ? TANGGAL.format(new Date(t)) : "-";
const LANGKAH = ["Acara", "Jadwal", "Lokasi"];
const KOLOM = [["nama", "daerah_id", "peran"], ["tanggal", "konfirmasi", "konfirmasi_mulai", "hadir_mulai"], ["lat", "lng", "radius_m", "penutup"]];

export default function FormAcara({ acara, meta, selesai, dihapus, batal }: {
  acara: Acara | null; meta: MetaAcara; selesai: (acara: Acara) => void; dihapus: () => void; batal: () => void;
}) {
  const tanya = useKonfirmasi();
  const [form, setForm] = useState({
    nama: acara?.nama ?? "", daerah_id: acara?.daerah_id?.toString() ?? "",
    peran: acara?.peran ?? "", tanggal: acara?.tanggal ?? "", konfirmasi: acara?.konfirmasi ?? false,
    konfirmasi_mulai: acara?.konfirmasi_mulai ?? "", hadir_mulai: acara?.hadir_mulai ?? "19:30",
    lat: acara?.lat ?? null, lng: acara?.lng ?? null, radius_m: String(acara?.radius_m ?? 200), penutup: acara?.penutup ?? "",
  });
  const [langkah, setLangkah] = useState(0);
  const [terisi, setTerisi] = useState(acara ? LANGKAH.length : 0); // ubah acara: semua langkah langsung bisa dibuka
  const [galat, setGalat] = useState<Record<string, string[]>>({});
  const [pesan, setPesan] = useState("");
  const [url, setUrl] = useState("");
  const [lokasiError, setLokasiError] = useState("");
  const [perkiraan, setPerkiraan] = useState(false);
  const [mencari, setMencari] = useState(false);
  const [menyimpan, setMenyimpan] = useState(false);

  function isi<K extends keyof typeof form>(kolom: K, nilai: typeof form[K]) {
    setForm((lama) => ({ ...lama, [kolom]: nilai }));
    setGalat((lama) => ({ ...lama, [kolom]: [] }));
  }

  const pilih = useCallback((lat: number, lng: number) => {
    setForm((lama) => ({ ...lama, lat, lng }));
    setGalat((lama) => ({ ...lama, lat: [], lng: [] }));
    setLokasiError("");
    setPerkiraan(false);
  }, []);

  function lokasiSaya() {
    if (!navigator.geolocation) {
      setLokasiError("Perangkat tidak mendukung lokasi.");
      return;
    }
    setMencari(true);
    setLokasiError("");
    navigator.geolocation.getCurrentPosition(({ coords }) => {
      pilih(coords.latitude, coords.longitude);
      setMencari(false);
    }, () => {
      setLokasiError("Lokasi tidak ditemukan. Izinkan akses lokasi atau gunakan peta.");
      setMencari(false);
    }, { enableHighAccuracy: true, timeout: 10000 });
  }

  async function pakaiLink() {
    setMencari(true);
    setLokasiError("");
    try {
      const titik = await api(`/acara/titik?url=${encodeURIComponent(url)}`) as ApiResponse<unknown> & { lat: number; lng: number; perkiraan?: boolean };
      pilih(titik.lat, titik.lng);
      setPerkiraan(!!titik.perkiraan);
    } catch (err) {
      setLokasiError(err instanceof Error ? err.message : "Link tidak terbaca.");
    } finally {
      setMencari(false);
    }
  }

  function validasi() {
    const hasil: Record<string, string[]> = {};
    if (!form.nama.trim()) hasil.nama = ["Nama acara wajib diisi."];
    if (!form.daerah_id) hasil.daerah_id = ["Pilih daerah."];
    if (!form.tanggal) hasil.tanggal = ["Pilih tanggal acara."];
    if (form.konfirmasi && (!form.konfirmasi_mulai || form.konfirmasi_mulai > form.tanggal)) hasil.konfirmasi_mulai = ["Mulai konfirmasi harus pada atau sebelum tanggal acara."];
    if (!form.hadir_mulai) hasil.hadir_mulai = ["Isi jam buka daftar hadir."];
    if (form.lat === null || form.lng === null) hasil.lat = ["Pilih titik lokasi acara."];
    if (!Number.isInteger(Number(form.radius_m)) || Number(form.radius_m) < 50 || Number(form.radius_m) > 1000) hasil.radius_m = ["Jarak harus antara 50 dan 1000 meter."];
    return hasil;
  }

  function lanjut() {
    const hasil = validasi();
    const salah = Object.fromEntries(Object.entries(hasil).filter(([kolom]) => KOLOM[langkah].includes(kolom)));
    setGalat(salah);
    if (Object.keys(salah).length) return;
    setTerisi(Math.max(terisi, langkah + 1));
    setLangkah(langkah + 1);
  }

  async function simpan() {
    const hasil = validasi();
    if (Object.keys(hasil).length) {
      setGalat(hasil);
      setLangkah(KOLOM.findIndex((daftar) => daftar.some((kolom) => hasil[kolom])));
      return;
    }
    setMenyimpan(true);
    setPesan("");
    try {
      const res = await api<Acara>(acara ? `/acara/${encodeURIComponent(acara.kode)}` : "/acara", {
        method: acara ? "PATCH" : "POST",
        body: JSON.stringify({ ...form, daerah_id: Number(form.daerah_id), peran: form.peran || null, radius_m: Number(form.radius_m) }),
      });
      selesai(res.data);
    } catch (err) {
      if (err instanceof ApiError && err.errors) {
        setGalat(err.errors);
        const salah = KOLOM.findIndex((daftar) => daftar.some((kolom) => err.errors?.[kolom]));
        if (salah >= 0) setLangkah(salah);
        else setPesan(err.message);
      } else setPesan(err instanceof Error ? err.message : "Gagal menyimpan acara.");
    } finally {
      setMenyimpan(false);
    }
  }

  async function hapus() {
    if (!acara) return;
    setMenyimpan(true);
    setPesan("");
    try {
      // Dibaca ulang: bot bisa menambah peserta selama formulir terbuka.
      const peserta = (await api<Acara[]>("/acara")).data.find((a) => a.kode === acara.kode)?.peserta;
      if (peserta === undefined) return dihapus();
      const setuju = await tanya({
        pesan: `Hapus acara "${acara.nama}"?`,
        keterangan: peserta
          ? `${peserta} orang yang sudah tercatat di acara ini ikut terhapus dan tidak bisa dikembalikan. Bot berhenti melayani acara ini.`
          : "Belum ada peserta yang tercatat. Bot berhenti melayani acara ini.",
        bahaya: true,
      });
      if (!setuju) return;
      await api(`/acara/${encodeURIComponent(acara.kode)}?peserta=${peserta}`, { method: "DELETE" });
      dihapus();
    } catch (err) {
      setPesan(err instanceof Error ? err.message : "Gagal menghapus acara.");
    } finally {
      setMenyimpan(false);
    }
  }

  const salah = (kolom: string) => galat[kolom]?.length ? <p role="alert" className="mt-1 text-xs text-red-700">{galat[kolom][0]}</p> : null;

  return (
    <section className="min-w-0 space-y-4 rounded-xl border border-gray-200 bg-white p-3 sm:p-4">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h3 className="font-semibold text-gray-900">{acara ? "Ubah acara" : "Buat acara baru"}</h3>
        <div className="flex items-center gap-2"><span className="text-xs text-emerald-700">Langkah {langkah + 1} dari 3</span><button type="button" className="text-xs text-gray-600 underline" onClick={batal} disabled={menyimpan}>Tutup</button></div>
      </div>
      <div className="grid grid-cols-3 gap-1.5">
        {LANGKAH.map((judul, i) => <button key={judul} type="button" disabled={i > terisi || menyimpan} onClick={() => setLangkah(i)} aria-current={i === langkah ? "step" : undefined} className={`rounded-lg border p-2 text-left text-xs ${i === langkah ? "border-emerald-600 bg-emerald-50 font-semibold text-emerald-900" : "border-gray-200 text-gray-600"}`}>
          {i + 1}. {judul}<span className="block text-[10px] font-normal">{i === langkah ? "Sedang dibuka" : i < terisi ? "Selesai diisi" : "Berikutnya"}</span>
        </button>)}
      </div>
      {langkah > 0 && <div className="divide-y divide-gray-200 rounded-lg border border-gray-200 bg-gray-50 px-3 text-xs text-gray-600">
        <div className="flex items-start justify-between gap-2 py-2"><p className="min-w-0 break-words"><strong>Acara.</strong> {form.nama} · {meta.daerah.find((d) => String(d.id) === form.daerah_id)?.nama} · {form.peran ? "Hanya MT" : "Semua peran"}</p><button type="button" className="text-emerald-700 underline" onClick={() => setLangkah(0)}>Ubah</button></div>
        {langkah > 1 && <div className="flex items-start justify-between gap-2 py-2"><p><strong>Jadwal.</strong> {tanggalPendek(form.tanggal)} · {form.hadir_mulai} WIB{form.konfirmasi && ` · Konfirmasi mulai ${tanggalPendek(form.konfirmasi_mulai)}`}</p><button type="button" className="text-emerald-700 underline" onClick={() => setLangkah(1)}>Ubah</button></div>}
      </div>}
      <fieldset disabled={menyimpan} className="min-w-0 space-y-4 text-sm font-medium text-gray-800">
        {langkah === 0 && <>
          <label className="block">
            Nama acara
            <input className={INPUT} value={form.nama} maxLength={150} onChange={(e) => isi("nama", e.target.value)} />
            {salah("nama")}
          </label>
          <label className="block">
            Daerah
            <select className={INPUT} value={form.daerah_id} onChange={(e) => isi("daerah_id", e.target.value)}>
              <option value="">Pilih daerah</option>
              {meta.daerah.map((d) => <option key={d.id} value={d.id}>{d.nama}</option>)}
            </select>
            {salah("daerah_id")}
          </label>
          <div className="space-y-2">
            Yang boleh hadir
            {(["", "mt"] as const).map((peran) => (
              <label key={peran} className="flex items-center justify-between rounded-lg border border-gray-300 p-3">
                <span>{peran ? "Hanya MT" : "Semua peran"}</span>
                <input type="radio" name="peran" checked={form.peran === peran} onChange={() => isi("peran", peran)} className="accent-emerald-600" />
              </label>
            ))}
            {salah("peran")}
          </div>
        </>}
        {langkah === 1 && <>
          <label className="block">
            Tanggal acara
            <input type="date" className={INPUT} value={form.tanggal} onChange={(e) => isi("tanggal", e.target.value)} />
            {salah("tanggal")}
          </label>
          <label className="flex items-center justify-between gap-2 rounded-lg border border-gray-200 p-3">
            <span>Konfirmasi sebelum hari H</span>
            <input type="checkbox" role="switch" checked={form.konfirmasi} onChange={(e) => isi("konfirmasi", e.target.checked)} className="h-5 w-5 accent-emerald-600" />
          </label>
          {salah("konfirmasi")}
          {form.konfirmasi && <label className="block">
            Mulai konfirmasi
            <input type="date" className={INPUT} value={form.konfirmasi_mulai} max={form.tanggal} onChange={(e) => isi("konfirmasi_mulai", e.target.value)} />
            {salah("konfirmasi_mulai")}
          </label>}
          <label className="block">
            Jam buka daftar hadir (WIB)
            <input type="time" className={INPUT} value={form.hadir_mulai} onChange={(e) => isi("hadir_mulai", e.target.value)} />
            {salah("hadir_mulai")}
          </label>
        </>}
        {langkah === 2 && <>
          <div className="space-y-2">
            <h4 className="font-semibold">Titik lokasi acara</h4><p className="text-xs font-normal text-gray-500">Gunakan lokasi sekarang atau ketuk peta untuk memilih titik.</p>
            <button type="button" disabled={mencari} onClick={lokasiSaya} className="w-full rounded-lg border-2 border-emerald-600 bg-emerald-50 px-2 py-3 font-semibold text-emerald-800 disabled:opacity-50">{mencari ? "Mencari lokasi..." : "Pakai lokasi saya sekarang"}</button>
            <PetaAcara lat={form.lat} lng={form.lng} jarak={Number(form.radius_m)} pilih={pilih} />
            <p className="text-xs text-gray-500">{form.lat === null || form.lng === null ? "Belum ada titik pilihan" : "Titik lokasi dipilih. Geser penanda untuk menyesuaikan."}</p>{salah("lat")}{salah("lng")}
            <details className="rounded-lg border border-gray-200 bg-gray-50 p-3">
              <summary className="cursor-pointer text-xs">Tidak sedang di lokasi? Tempel link Google Maps</summary>
              <label className="mt-2 block text-xs">
                Link Google Maps
                <input className={INPUT} value={url} onChange={(e) => setUrl(e.target.value)} placeholder="https://maps.app.goo.gl/..." />
              </label>
              <button type="button" className={`${TOMBOL} mt-2 w-full`} disabled={!url.trim() || mencari} onClick={pakaiLink}>Pakai link</button>
            </details>
            {perkiraan && <p role="alert" className="rounded-lg border border-amber-300 bg-amber-50 p-2 text-xs text-amber-900">Titik dari link ini perkiraan. Periksa di peta, lalu geser penanda tepat ke tempat acara.</p>}
            {lokasiError && <p role="alert" className="text-xs text-red-700">{lokasiError}</p>}
          </div>
          <div className="space-y-2">
            <h4>Jarak maksimal dari titik</h4>
            <div className="grid grid-cols-4 gap-1.5">
              {[100, 200, 300, 500].map((m) => (
                <button key={m} type="button" onClick={() => isi("radius_m", String(m))} aria-pressed={Number(form.radius_m) === m}
                  className={`rounded-lg border px-1 py-2 text-xs ${Number(form.radius_m) === m ? "border-emerald-600 bg-emerald-50 text-emerald-800" : "border-gray-300"}`}>
                  {m} m
                </button>
              ))}
            </div>
            <label className="flex items-center gap-2">
              <input type="number" min={50} max={1000} className={`${INPUT} max-w-24`} value={form.radius_m} onChange={(e) => isi("radius_m", e.target.value)} aria-label="Jarak maksimal dalam meter" />
              <span className="text-xs font-normal text-gray-500">meter dari titik lokasi (bawaan 200 m)</span>
            </label>
            {salah("radius_m")}
          </div>
          <label className="block">
            Pesan penutup <span className="font-normal text-gray-500">(opsional)</span>
            <textarea className={INPUT} rows={3} maxLength={500} value={form.penutup} onChange={(e) => isi("penutup", e.target.value)} />
            {salah("penutup")}
          </label>
        </>}
      </fieldset>
      {pesan && <p role="alert" className="text-sm text-red-700">{pesan}</p>}
      <div className="flex gap-2">
        {langkah > 0 && <button type="button" className={TOMBOL} disabled={menyimpan} onClick={() => setLangkah(langkah - 1)}>Sebelumnya</button>}
        <button type="button" className={`${UTAMA} flex-1`} disabled={menyimpan || mencari} onClick={langkah === 2 ? simpan : lanjut}>{menyimpan ? "Menyimpan..." : langkah === 2 ? "Simpan acara" : "Selanjutnya"}</button>
      </div>
      {acara && <div className="border-t border-gray-200 pt-3 text-xs">
        <button type="button" className="font-semibold text-red-700 underline disabled:opacity-50" disabled={menyimpan} onClick={hapus}>Hapus acara</button>
      </div>}
    </section>
  );
}

export function BahanPoster({ nama, tautan }: { nama: string; tautan: string }) {
  const kanvas = useRef<HTMLCanvasElement>(null);
  const [pesan, setPesan] = useState("");
  useEffect(() => {
    if (kanvas.current) void QRCode.toCanvas(kanvas.current, tautan, { width: 320, margin: 4 }).catch(() => setPesan("QR gagal dibuat."));
  }, [tautan]);

  async function salin() {
    try {
      await navigator.clipboard.writeText(tautan);
      setPesan("Tautan disalin.");
    } catch {
      setPesan("Salin tautan langsung dari alamat di atas.");
    }
  }

  function unduhQr() {
    if (!kanvas.current) return;
    const a = document.createElement("a");
    a.href = kanvas.current.toDataURL("image/png");
    a.download = "qr-hadir-acara.png";
    a.click();
  }

  return <section className="space-y-3 rounded-xl border border-gray-200 bg-white p-3 sm:p-4">
    <div className="flex items-start justify-between gap-2"><div className="min-w-0"><h3 className="font-semibold">Bahan poster</h3><p className="break-words text-xs text-gray-500">{nama}</p></div><span className="rounded bg-emerald-50 px-2 py-1 text-xs text-emerald-700">Tersimpan</span></div>
    <div className="flex flex-wrap items-center gap-3 rounded-lg border border-gray-200 bg-gray-50 p-3"><canvas ref={kanvas} aria-label="QR WhatsApp HADIR" className="h-28! w-28! rounded bg-white" /><div className="min-w-0 flex-1 text-xs text-gray-600">Tautan WhatsApp<a href={tautan} className="mt-1 block break-all rounded border border-gray-200 bg-white p-2 text-emerald-800">{tautan}</a></div></div>
    <p className="text-xs text-gray-600">Masukkan QR atau tautan ini ke poster agar peserta dapat mengirim pesan HADIR melalui WhatsApp.</p>
    <div className="grid grid-cols-2 gap-2">
      <button type="button" className={TOMBOL} onClick={salin}>Salin tautan</button>
      <button type="button" className={UTAMA} onClick={unduhQr}>Unduh QR</button>
    </div>
    {pesan && <p role="status" className="text-xs text-gray-600">{pesan}</p>}
  </section>;
}

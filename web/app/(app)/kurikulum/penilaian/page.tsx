"use client";

import { Suspense, useCallback, useEffect, useRef, useState } from "react";
import Link from "next/link";
import { useRouter, useSearchParams } from "next/navigation";
import { api, ApiError } from "@/lib/api";
import { JENJANG } from "@/lib/labels";
import { AMBANG_TAJAM, AMBANG_TERANG, siapkanFoto } from "@/lib/kualitasFoto";

/**
 * Ditulis sebelum kamera dibuka, dihapus begitu fotonya sampai ke halaman. Kamera bawaan
 * memindahkan Chrome ke latar sama seperti galeri, dan Android bisa membunuh tabnya di
 * sana tanpa jejak: kalau tandanya masih ada saat halaman dimuat, itulah yang terjadi.
 */
const TANDA_FOTO = "kurikulum-foto-dibuka";

type StatusPenilaian = "membaca" | "perlu_cek" | "gagal" | "tersimpan";

interface Santri {
  id: number;
  nama: string;
  penilaian: { id: number; status: StatusPenilaian } | null;
  halaman_terakhir: { nomor: number; tanggal: string } | null;
}

/** Keadaan yang cuma ada di browser ini: foto sedang disiapkan/dikirim, atau gagal dikirim. */
type Lokal = { mengirim: boolean; galat?: string; berkas?: File };

interface Ragu {
  santri: Santri;
  berkas: File;
  url: string;
  jenis: "buram" | "gelap";
}

const BULAN = ["Jan", "Feb", "Mar", "Apr", "Mei", "Jun", "Jul", "Agu", "Sep", "Okt", "Nov", "Des"];

/** Jam lokal HP, bukan toISOString(): itu UTC dan salah hari sebelum 07.00 WIB. */
function hariIni() {
  const d = new Date();

  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, "0")}-${String(d.getDate()).padStart(2, "0")}`;
}

function tglPendek(t: string) {
  const [, m, d] = t.slice(0, 10).split("-");

  return `${Number(d)} ${BULAN[Number(m) - 1] ?? ""}`.trim();
}

function IkonKamera() {
  return (
    <svg viewBox="0 0 24 24" aria-hidden="true" className="h-5 w-5" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
      <path d="M4 8h3l2-3h6l2 3h3v11H4z" />
      <circle cx="12" cy="13" r="3.5" />
    </svg>
  );
}

function IkonPanah({ arah }: { arah: "kiri" | "kanan" }) {
  return (
    <svg viewBox="0 0 24 24" aria-hidden="true" className="h-5 w-5" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
      <path d={arah === "kiri" ? "M15 18l-6-6 6-6" : "M9 6l6 6-6 6"} />
    </svg>
  );
}

export default function PenilaianPage() {
  // useSearchParams memaksa render di klien; tanpa Suspense build halaman ini gagal.
  return (
    <Suspense>
      <Penilaian />
    </Suspense>
  );
}

const KELAS_ISIAN =
  "block h-11 w-full rounded-lg border border-gray-300 bg-white px-3 text-base text-gray-900 focus:outline-none focus:ring-2 focus:ring-emerald-500";

function Penilaian() {
  const router = useRouter();
  const params = useSearchParams();
  // Disimpan di alamat, bukan di state: tab yang dibunuh Android waktu kamera terbuka,
  // dan tombol Kembali dari layar cek, mendarat di daftar yang sama.
  const jenjang = (params.get("jenjang") ?? "") in JENJANG ? (params.get("jenjang") ?? "") : "";
  const tglParam = params.get("tanggal") ?? "";
  const tanggal = /^\d{4}-\d{2}-\d{2}$/.test(tglParam) ? tglParam : hariIni();
  const kunci = `${jenjang}|${tanggal}`;

  const [daftar, setDaftar] = useState<Santri[] | null>(null);
  const [memuat, setMemuat] = useState(false);
  const [galat, setGalat] = useState("");
  const [putaran, setPutaran] = useState(0);
  const [lokal, setLokal] = useState<Record<number, Lokal>>({});
  const [guru, setGuru] = useState("");
  const [galatGuru, setGalatGuru] = useState("");
  const [galeri, setGaleri] = useState(false);
  const [terputus, setTerputus] = useState("");
  const [ragu, setRagu] = useState<Ragu | null>(null);

  const kunciRef = useRef(kunci);
  const kunciGuruRef = useRef("");
  const guruRef = useRef<HTMLInputElement>(null);
  const inputRef = useRef<HTMLInputElement>(null);
  const pilihRef = useRef<Santri | null>(null);
  const raguRef = useRef<Ragu | null>(null);

  useEffect(() => {
    kunciRef.current = kunci;
  }, [kunci]);

  useEffect(() => {
    raguRef.current = ragu;
  }, [ragu]);

  // Alamat sementara menahan foto 2400 px di memori sampai dilepas.
  useEffect(() => () => {
    if (raguRef.current) URL.revokeObjectURL(raguRef.current.url);
  }, []);

  useEffect(() => {
    // Ditunda satu putaran: storage tidak ada saat render di server.
    Promise.resolve().then(() => {
      try {
        const user = JSON.parse(localStorage.getItem("user") ?? "null");
        kunciGuruRef.current = `kurikulum-guru:${user?.id ?? ""}`;
        setGuru(localStorage.getItem(kunciGuruRef.current) ?? "");
      } catch {
        // penyimpanan diblokir -- nama guru cuma tidak diingat
      }
      try {
        const tanda = sessionStorage.getItem(TANDA_FOTO);
        if (tanda) {
          sessionStorage.removeItem(TANDA_FOTO);
          setTerputus(JSON.parse(tanda)?.nama ?? "santri");
        }
      } catch {
        // idem
      }
    });
  }, []);

  function hapusTanda() {
    try {
      sessionStorage.removeItem(TANDA_FOTO);
    } catch {
      // diabaikan, sama seperti saat menulisnya
    }
  }

  // Pemilih ditutup tanpa memilih: tidak ada onChange, jadi tanda harus dihapus di sini
  // supaya tidak terbaca sebagai "halaman dibunuh" pada pemuatan berikutnya.
  useEffect(() => {
    const el = inputRef.current;
    el?.addEventListener("cancel", hapusTanda);

    return () => el?.removeEventListener("cancel", hapusTanda);
  }, []);

  const muat = useCallback(async () => {
    if (!jenjang) return;
    const k = kunci;
    try {
      const r = await api<Santri[]>(
        `/kurikulum/penilaian/santri?jenjang=${encodeURIComponent(jenjang)}&tanggal=${tanggal}`
      );
      // Jawaban usang: jenjang/tanggal sudah berganti selagi menunggu.
      if (kunciRef.current !== k) return;
      setDaftar(r.data);
      setGalat("");
    } catch (e) {
      if (kunciRef.current !== k) return;
      setGalat(e instanceof Error ? e.message : "Gagal memuat daftar santri");
    } finally {
      if (kunciRef.current === k) {
        setMemuat(false);
        setPutaran((p) => p + 1);
      }
    }
  }, [jenjang, tanggal, kunci]);

  useEffect(() => {
    Promise.resolve().then(() => {
      setDaftar(null);
      setGalat("");
      setLokal({});
      setMemuat(!!jenjang);
      if (jenjang) muat();
    });
  }, [jenjang, muat]);

  const berjalan =
    !!jenjang &&
    (!!daftar?.some((s) => s.penilaian?.status === "membaca") ||
      Object.values(lokal).some((l) => l.mengirim));

  // Berantai, bukan setInterval: permintaan berikutnya baru dijadwalkan sesudah yang
  // sebelumnya selesai (putaran naik), jadi tidak pernah menumpuk di sinyal lemah.
  useEffect(() => {
    if (!berjalan) return;
    const t = setTimeout(muat, 3000);

    return () => clearTimeout(t);
  }, [berjalan, putaran, muat]);

  function ganti(j: string, t: string) {
    router.replace(`/kurikulum/penilaian?jenjang=${j}&tanggal=${t}`);
  }

  function ubahGuru(v: string) {
    setGuru(v);
    setGalatGuru("");
    try {
      localStorage.setItem(kunciGuruRef.current || "kurikulum-guru:", v);
    } catch {
      // idem
    }
  }

  function setLok(id: number, v: Lokal | null) {
    setLokal((l) => {
      const n = { ...l };
      if (v) n[id] = v;
      else delete n[id];

      return n;
    });
  }

  function perluGuru() {
    if (guru.trim()) return true;
    setGalatGuru("Isi nama guru dulu.");
    guruRef.current?.focus();

    return false;
  }

  /** Tidak memblokir layar: guru bisa langsung memotret santri berikutnya. */
  async function kirimKe(s: Santri, berkas: File | null) {
    const k = kunci;
    setLok(s.id, { mengirim: true });
    try {
      const body = new FormData();
      body.append("jenjang", jenjang);
      body.append("tanggal", tanggal);
      body.append("guru_nama", guru.trim());
      body.append("jamaah_id", String(s.id));
      if (berkas) body.append("foto", berkas, berkas.name);
      const r = await api<{ id: number; status: string }>("/kurikulum/penilaian", { method: "POST", body });
      if (!berkas) {
        setLok(s.id, null);
        router.push(`/kurikulum/penilaian/${r.data.id}`);

        return;
      }
      // Daftar dulu, baru tanda lokal dilepas: urutan terbalik membuat baris sempat tampil "Belum".
      if (kunciRef.current === k) await muat();
      setLok(s.id, null);
    } catch (e) {
      // Sinyal/VPN putus = TypeError "Failed to fetch" tanpa jawaban server: fotonya ditahan
      // untuk Kirim ulang (uji HP 27 Nov: dua kiriman hilang waktu jaringan HP putus).
      // 422/403 ditolak server; mengirim ulang berkas yang sama tidak akan mengubah apa-apa.
      const ulang = !(e instanceof ApiError) || e.status >= 500;
      setLok(s.id, {
        mengirim: false,
        galat: e instanceof ApiError ? e.message : "Gagal mengirim, sinyal putus? Fotonya masih ada, ketuk Kirim ulang.",
        berkas: ulang && berkas ? berkas : undefined,
      });
    }
  }

  function bukaPemilih(s: Santri) {
    pilihRef.current = s;
    try {
      sessionStorage.setItem(TANDA_FOTO, JSON.stringify({ nama: s.nama }));
    } catch {
      // cuma kehilangan penjelasannya
    }
    // Harus di dalam handler klik (aktivasi pengguna), kalau tidak diblokir browser.
    inputRef.current?.click();
  }

  function ketukFoto(s: Santri) {
    if (!perluGuru()) return;
    setLok(s.id, null);
    bukaPemilih(s);
  }

  function isiManual(s: Santri) {
    if (!perluGuru()) return;
    kirimKe(s, null);
  }

  async function fotoDipilih(e: React.ChangeEvent<HTMLInputElement>) {
    const file = e.target.files?.[0];
    e.target.value = "";
    hapusTanda();
    const s = pilihRef.current;
    if (!file || !s) return;

    setLok(s.id, { mengirim: true });
    try {
      const m = await siapkanFoto(file);
      const jenis = m.ketajaman < AMBANG_TAJAM ? "buram" : m.kecerahan < AMBANG_TERANG ? "gelap" : null;
      if (jenis) {
        setLok(s.id, null);
        setRagu({ santri: s, berkas: m.berkas, url: URL.createObjectURL(m.berkas), jenis });

        return;
      }
      await kirimKe(s, m.berkas);
    } catch (err) {
      setLok(s.id, { mengirim: false, galat: err instanceof Error ? err.message : "Gagal menyiapkan foto" });
    }
  }

  function tutupRagu() {
    if (ragu) URL.revokeObjectURL(ragu.url);
    setRagu(null);
  }

  // Satu pemilih untuk seluruh halaman, di posisi yang sama (anak pertama fragmen) pada
  // kedua layar: React mempertahankan node-nya, jadi "Foto ulang" di layar foto kurang
  // jelas masih punya input untuk di-klik, dan listener `cancel` tidak hilang.
  const pemilih = (
    <input
      ref={inputRef}
      type="file"
      accept="image/*"
      capture={galeri ? undefined : "environment"}
      className="hidden"
      onChange={fotoDipilih}
    />
  );

  if (ragu) {
    const { santri, url, jenis, berkas } = ragu;

    return (
      <>
      {pemilih}
      <div className="mx-auto max-w-3xl space-y-4">
        <div className="flex items-center gap-2">
          <button
            type="button"
            onClick={tutupRagu}
            aria-label="Batal, kembali ke daftar santri"
            className="flex h-11 w-11 items-center justify-center rounded-lg text-gray-700 hover:bg-gray-100 focus:outline-none focus:ring-2 focus:ring-emerald-500"
          >
            <IkonPanah arah="kiri" />
          </button>
          <div className="min-w-0">
            <h2 className="break-words text-xl font-bold text-gray-900">{santri.nama}</h2>
            <p className="text-sm text-gray-500">{JENJANG[jenjang]} · foto belum dikirim</p>
          </div>
        </div>

        {/* eslint-disable-next-line @next/next/no-img-element */}
        <img src={url} alt={`Pratinjau foto halaman buku ${santri.nama}`} className="h-[40vh] w-full rounded-lg border border-gray-200 object-contain" />

        <div role="alert" className="space-y-3 rounded-lg border border-amber-300 bg-amber-50 p-4">
          <h3 className="text-base font-semibold text-amber-900">
            {jenis === "buram" ? "Foto buram, ulangi?" : "Foto gelap, ulangi?"}
          </h3>
          <p className="text-sm text-amber-900">
            {jenis === "buram"
              ? "Angka nilai dan nomor halaman bisa salah terbaca. Tahan HP diam sampai kamera fokus, lalu jepret lagi."
              : "Angka nilai bisa tidak terbaca. Pindah ke dekat lampu, atau nyalakan lampu kilat kamera."}
          </p>
          <div className="flex flex-col items-center gap-2">
            <button
              type="button"
              onClick={() => {
                tutupRagu();
                bukaPemilih(santri);
              }}
              className="h-11 w-full rounded-lg bg-emerald-700 px-4 font-semibold text-white hover:bg-emerald-800 focus:outline-none focus:ring-2 focus:ring-emerald-500"
            >
              Foto ulang
            </button>
            <button
              type="button"
              onClick={() => {
                tutupRagu();
                kirimKe(santri, berkas);
              }}
              className="min-h-11 text-sm font-medium text-emerald-700 underline focus:outline-none focus:ring-2 focus:ring-emerald-500"
            >
              Kirim saja
            </button>
          </div>
        </div>
      </div>
      </>
    );
  }

  const hitung = { cek: 0, gagal: 0, membaca: 0, tersimpan: 0, belum: 0 };
  for (const s of daftar ?? []) {
    const st = s.penilaian?.status;
    if (st === "perlu_cek") hitung.cek++;
    else if (st === "gagal") hitung.gagal++;
    else if (st === "membaca") hitung.membaca++;
    else if (st === "tersimpan") hitung.tersimpan++;
    else hitung.belum++;
  }
  const berikut = daftar?.find((s) => s.penilaian?.status === "perlu_cek");

  return (
    <>
    {pemilih}
    <div className="mx-auto max-w-3xl space-y-4">
      <h2 className="text-xl font-bold text-gray-900">Penilaian halaman buku</h2>

      {terputus && (
        <p className="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900">
          Halaman ini sempat ditutup HP waktu memotret {terputus}, fotonya belum terkirim. Foto lagi.
        </p>
      )}

      <div className="grid grid-cols-2 gap-3 md:grid-cols-[1.3fr_1fr_1fr]">
        <div className="col-span-2 md:col-span-1">
          <label htmlFor="p-jenjang" className="mb-1 block text-xs font-semibold text-gray-600">Jenjang</label>
          <select id="p-jenjang" value={jenjang} onChange={(e) => ganti(e.target.value, tanggal)} className={KELAS_ISIAN}>
            <option value="">Pilih jenjang</option>
            {Object.entries(JENJANG).map(([k, v]) => (
              <option key={k} value={k}>{v}</option>
            ))}
          </select>
        </div>
        <div>
          <label htmlFor="p-tanggal" className="mb-1 block text-xs font-semibold text-gray-600">Tanggal</label>
          <input
            id="p-tanggal"
            type="date"
            value={tanggal}
            onChange={(e) => e.target.value && ganti(jenjang, e.target.value)}
            className={KELAS_ISIAN}
          />
        </div>
        <div>
          <label htmlFor="p-guru" className="mb-1 block text-xs font-semibold text-gray-600">Nama guru</label>
          <input
            id="p-guru"
            ref={guruRef}
            value={guru}
            onChange={(e) => ubahGuru(e.target.value)}
            autoComplete="name"
            aria-describedby={galatGuru ? "p-guru-galat" : undefined}
            className={KELAS_ISIAN}
          />
        </div>
      </div>
      {galatGuru && (
        <p id="p-guru-galat" className="text-sm text-red-700">{galatGuru}</p>
      )}

      {!jenjang && <p className="text-sm text-gray-500">Pilih jenjang untuk melihat daftar santri.</p>}
      {memuat && !daftar && <p className="text-sm text-gray-500">Memuat daftar santri…</p>}

      {galat && (
        <p role="alert" className="text-sm text-red-700">
          {galat}{" "}
          <button type="button" onClick={muat} className="min-h-11 font-medium underline">Coba lagi</button>
        </p>
      )}

      {daftar && daftar.length === 0 && (
        <div className="rounded-lg border border-gray-200 bg-white p-4 text-center">
          <p className="text-gray-700">Belum ada santri di jenjang ini</p>
          <Link href="/jamaah" className="mt-1 inline-block min-h-11 py-2 text-sm font-medium text-emerald-700 underline">
            Atur jenjang santri di Data Jamaah
          </Link>
        </div>
      )}

      {daftar && daftar.length > 0 && (
        <>
          <p className="flex flex-wrap items-center gap-x-2 gap-y-1 text-sm text-gray-600 tabular-nums" aria-live="polite">
            <span>{daftar.length} santri</span>
            {hitung.cek > 0 && (
              <span className="rounded-full border border-amber-300 bg-amber-50 px-2 py-0.5 text-amber-800">{hitung.cek} perlu cek</span>
            )}
            {hitung.gagal > 0 && (
              <span className="rounded-full bg-red-50 px-2 py-0.5 text-red-700">{hitung.gagal} tak terbaca</span>
            )}
            {hitung.membaca > 0 && <span>{hitung.membaca} dibaca</span>}
            <span>{hitung.tersimpan} tersimpan</span>
            <span>{hitung.belum} belum</span>
          </p>
          <p className="text-xs text-gray-500">
            Foto = potret halaman buku yang sudah dinilai. Ketuk nama untuk mengisi tanpa foto.
          </p>
          <label className="flex min-h-11 items-center gap-2 text-xs text-gray-600">
            <input type="checkbox" checked={galeri} onChange={(e) => setGaleri(e.target.checked)} className="h-4 w-4" />
            Ambil dari galeri
          </label>

          <ol className="overflow-hidden rounded-lg border border-gray-200 bg-white">
            {daftar.map((s, i) => {
              const l = lokal[s.id];
              const st = l?.mengirim ? "mengirim" : (s.penilaian?.status ?? "belum");
              const hal = s.halaman_terakhir;
              const teksStatus: Record<string, string> = {
                belum: "Belum",
                mengirim: "Mengirim…",
                membaca: "Membaca foto…",
                perlu_cek: "Perlu cek",
                gagal: "Foto tak terbaca",
                tersimpan: hal ? `Tersimpan hal. ${hal.nomor}` : "Tersimpan",
              };
              const warna =
                st === "perlu_cek" ? "text-amber-800" : st === "gagal" ? "text-red-700" : st === "tersimpan" ? "text-emerald-700" : "text-gray-600";
              const latar = st === "perlu_cek" ? "bg-amber-50" : st === "gagal" ? "bg-red-50" : "";
              const isi = (
                <>
                  <span className="break-words font-semibold text-gray-900">{s.nama}</span>
                  <span className="flex flex-wrap items-baseline gap-x-2">
                    <span className={`text-sm font-medium ${warna}`}>{teksStatus[st]}</span>
                    <span className="text-xs text-gray-500 tabular-nums">
                      {hal ? `terakhir hal. ${hal.nomor} · ${tglPendek(hal.tanggal)}` : "belum pernah"}
                    </span>
                  </span>
                  {l?.galat && <span className="text-sm text-red-700">{l.galat}</span>}
                </>
              );
              const kelasInfo = "grid min-h-[60px] w-full content-center gap-0.5 px-3 py-2 text-left";
              // Tersimpan/membaca/mengirim tidak bisa diketuk: tidak ada yang bisa dikerjakan.
              const bukaCek = (st === "perlu_cek" || st === "gagal") && s.penilaian;

              return (
                <li key={s.id} className={`grid grid-cols-[36px_minmax(0,1fr)_auto] border-t border-gray-200 first:border-t-0 ${latar}`}>
                  <span className="grid place-items-center border-r-[3px] border-double border-gray-300 text-xs text-gray-500 tabular-nums">
                    {i + 1}
                  </span>
                  {bukaCek ? (
                    <Link href={`/kurikulum/penilaian/${s.penilaian!.id}`} className={`${kelasInfo} hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-inset focus:ring-emerald-500`}>
                      {isi}
                    </Link>
                  ) : st === "belum" ? (
                    <button type="button" onClick={() => isiManual(s)} className={`${kelasInfo} hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-inset focus:ring-emerald-500`}>
                      {isi}
                      <span className="sr-only">, isi tanpa foto</span>
                    </button>
                  ) : (
                    <div className={kelasInfo}>{isi}</div>
                  )}
                  <span className="flex items-center py-2 pl-1 pr-2">
                    {l?.berkas ? (
                      <button
                        type="button"
                        onClick={() => kirimKe(s, l.berkas!)}
                        aria-label={`Kirim ulang foto ${s.nama}`}
                        className="inline-flex h-11 min-w-20 items-center justify-center rounded-lg border border-gray-300 bg-white px-3 text-sm font-semibold text-emerald-700 hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-emerald-500"
                      >
                        Kirim ulang
                      </button>
                    ) : st === "perlu_cek" && s.penilaian ? (
                      <Link
                        href={`/kurikulum/penilaian/${s.penilaian.id}`}
                        aria-label={`Cek halaman ${s.nama}`}
                        className="inline-flex h-11 min-w-20 items-center justify-center gap-1 rounded-lg border border-amber-300 bg-white px-3 text-sm font-semibold text-amber-800 focus:outline-none focus:ring-2 focus:ring-emerald-500"
                      >
                        Cek <IkonPanah arah="kanan" />
                      </Link>
                    ) : st === "belum" || st === "tersimpan" || st === "gagal" ? (
                      <button
                        type="button"
                        onClick={() => ketukFoto(s)}
                        aria-label={`Foto halaman ${s.nama}`}
                        className="inline-flex h-11 min-w-20 items-center justify-center gap-1.5 rounded-lg border border-gray-300 bg-white px-3 text-sm font-semibold text-emerald-700 hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-emerald-500"
                      >
                        <IkonKamera /> Foto
                      </button>
                    ) : null}
                  </span>
                </li>
              );
            })}
          </ol>

          {/* fixed, bukan sticky: <main> di layout ber-overflow-x-auto (tabel lebar halaman lain),
              jadi ia kontainer gulir yang tingginya ikut isi, dan sticky di dalamnya tak pernah menempel. */}
          <div aria-hidden="true" className="h-32" />
          <div className="fixed inset-x-0 bottom-0 z-10 border-t border-gray-200 bg-white px-4 pb-4 pt-3 print:hidden sm:px-6 lg:left-56">
            <div className="mx-auto max-w-3xl">
            {berikut && (
              <Link
                href={`/kurikulum/penilaian/${berikut.penilaian!.id}`}
                className="flex h-11 w-full max-w-[420px] items-center justify-center rounded-lg bg-emerald-700 px-4 font-semibold text-white hover:bg-emerald-800 focus:outline-none focus:ring-2 focus:ring-emerald-500"
              >
                Cek {hitung.cek} halaman
              </Link>
            )}
            <p className="mt-2 text-sm text-gray-600 empty:hidden">
              {[
                hitung.membaca > 0 ? `${hitung.membaca} foto masih dibaca, daftar diperbarui sendiri.` : "",
                !berikut && hitung.membaca === 0 ? "Semua foto hari ini sudah dicek." : "",
              ]
                .filter(Boolean)
                .join(" ")}
            </p>
            </div>
          </div>
        </>
      )}
    </div>
    </>
  );
}

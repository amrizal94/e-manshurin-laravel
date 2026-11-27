"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import Link from "next/link";
import { useParams, useRouter } from "next/navigation";
import { api, ApiError, BASE } from "@/lib/api";
import { JENJANG } from "@/lib/labels";

type StatusPenilaian = "membaca" | "perlu_cek" | "gagal" | "tersimpan";

interface Detail {
  id: number;
  status: StatusPenilaian;
  galat: string | null;
  jenjang: string;
  tanggal: string;
  guru_nama: string;
  ada_foto: boolean;
  santri: { id: number; nama: string } | null;
  halaman: number | null;
  nilai: { aspek: string; nilai: number }[];
  hasil: null | {
    halaman: number | null;
    halaman_yakin: boolean;
    total_halaman: number | null;
    bagian: { judul: string | null; nilai: number | null; yakin: boolean }[];
  };
  peringatan: { buku_beda: { total_terbaca: number; total_buku: number } | null };
  buku: { total_halaman: number | null; judul: Record<string, string[]> };
  tersimpan_lain: { halaman: number; tanggal: string; nilai: { aspek: string; nilai: number }[] }[];
}

interface Santri {
  id: number;
  nama: string;
  penilaian: { id: number; status: StatusPenilaian } | null;
}

/** nilai/judul satu bagian. `awal` = isi saat dibaca, untuk menandai yang sudah dikoreksi. */
interface Baris {
  k: number;
  judul: string;
  nilai: string;
  awal: string;
  ragu: boolean;
}

type Ket = "manual" | "kaki" | "judul" | "ragu" | "tanpaHal" | "tersimpan";

interface Isian {
  hal: string;
  halAwal: string;
  halRagu: boolean;
  rows: Baris[];
  ket: Ket;
  bukuBeda: boolean;
  mengerti: string[];
}

const BULAN = ["Jan", "Feb", "Mar", "Apr", "Mei", "Jun", "Jul", "Agu", "Sep", "Okt", "Nov", "Des"];
const HARI = ["Minggu", "Senin", "Selasa", "Rabu", "Kamis", "Jumat", "Sabtu"];
const KUNCI_CATATAN = "kurikulum-tersimpan";

function tglPendek(t: string) {
  const [, m, d] = t.slice(0, 10).split("-");

  return `${Number(d)} ${BULAN[Number(m) - 1] ?? ""}`.trim();
}

function hariTgl(t: string) {
  const [y, m, d] = t.slice(0, 10).split("-").map(Number);

  return `${HARI[new Date(y, m - 1, d).getDay()]}, ${tglPendek(t)}`;
}

let hitungKunci = 0;
const kunciBaru = () => ++hitungKunci;

function barisBaru(judul: string, nilai = "", ragu = false): Baris {
  return { k: kunciBaru(), judul, nilai, awal: nilai, ragu };
}

function isianKosong(): Isian {
  return { hal: "", halAwal: "", halRagu: false, rows: [], ket: "manual", bukuBeda: false, mengerti: [] };
}

function bangunIsian(d: Detail): Isian {
  if (d.status === "tersimpan") {
    return {
      hal: d.halaman != null ? String(d.halaman) : "",
      halAwal: d.halaman != null ? String(d.halaman) : "",
      halRagu: false,
      rows: d.nilai.map((n) => barisBaru(n.aspek, String(n.nilai))),
      ket: "tersimpan",
      bukuBeda: false,
      mengerti: [],
    };
  }
  const h = d.hasil;
  if (!h) return isianKosong();
  const hal = h.halaman != null ? String(h.halaman) : "";

  return {
    hal,
    halAwal: hal,
    halRagu: h.halaman != null && !h.halaman_yakin,
    rows: h.bagian.map((b) => barisBaru(b.judul ?? "", b.nilai != null ? String(b.nilai) : "", !b.yakin)),
    ket: h.halaman == null ? "tanpaHal" : !h.halaman_yakin ? "ragu" : h.total_halaman ? "kaki" : "judul",
    bukuBeda: true,
    mengerti: [],
  };
}

/** Judul ikut daftar buku; nilai (dan tanda ragu) per urutan tetap, baris lebih tetap ada. */
function susunUlang(rows: Baris[], daftar: string[]): Baris[] {
  return [...daftar.map((j, i) => (rows[i] ? { ...rows[i], judul: j } : barisBaru(j))), ...rows.slice(daftar.length)];
}

const nilaiSah = (v: string) => /^\d{1,3}$/.test(v) && Number(v) >= 10 && Number(v) <= 100;
const halSah = (v: string) => /^\d{1,3}$/.test(v) && Number(v) >= 1 && Number(v) <= 999;

function IkonPanah() {
  return (
    <svg viewBox="0 0 24 24" aria-hidden="true" className="h-5 w-5" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
      <path d="M15 18l-6-6 6-6" />
    </svg>
  );
}

function IkonX() {
  return (
    <svg viewBox="0 0 24 24" aria-hidden="true" className="h-5 w-5" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round">
      <path d="M7 7l10 10M17 7L7 17" />
    </svg>
  );
}

const FOKUS = "focus:outline-none focus:ring-2 focus:ring-emerald-500";
const TOMBOL_UTAMA = `h-11 rounded-lg bg-emerald-700 px-4 text-base font-semibold text-white hover:bg-emerald-800 disabled:cursor-not-allowed disabled:opacity-50 ${FOKUS}`;
const TOMBOL_DUA = `h-11 rounded-lg border border-gray-300 bg-white px-4 text-base font-semibold text-gray-900 hover:bg-gray-50 ${FOKUS}`;
const TAUTAN = `min-h-11 text-sm font-semibold text-emerald-700 underline underline-offset-4 ${FOKUS}`;

export default function CekHalamanPage() {
  const { id } = useParams<{ id: string }>();

  // key: pindah ke santri berikutnya memakai komponen yang sama; tanpa ini isian lama terbawa.
  return <CekHalaman key={id} id={Number(id)} />;
}

function CekHalaman({ id }: { id: number }) {
  const router = useRouter();
  const [d, setD] = useState<Detail | null>(null);
  const [galatMuat, setGalatMuat] = useState("");
  const [putaran, setPutaran] = useState(0);
  const [antrean, setAntrean] = useState<Santri[] | null>(null);
  const [isian, setIsian] = useState<Isian | null>(null);
  const [foto, setFoto] = useState<{ status: "muat" | "ada" | "tak" | "galat"; url: string; galat: string }>({
    status: "muat",
    url: "",
    galat: "",
  });
  const [catatan, setCatatan] = useState("");
  const [menyimpan, setMenyimpan] = useState(false);
  const [galatSimpan, setGalatSimpan] = useState("");
  const [fokusK, setFokusK] = useState(0);

  const dialogRef = useRef<HTMLDialogElement>(null);
  const isiRef = useRef<HTMLDivElement>(null);

  const ambil = useCallback(async () => {
    try {
      const r = await api<Detail>(`/kurikulum/penilaian/${id}`);
      setD(r.data);
      setGalatMuat("");
      if (r.data.status !== "membaca" && r.data.status !== "gagal") {
        setIsian((f) => f ?? bangunIsian(r.data));
      }
    } catch (e) {
      setGalatMuat(e instanceof Error ? e.message : "Gagal memuat penilaian");
    } finally {
      setPutaran((p) => p + 1);
    }
  }, [id]);

  useEffect(() => {
    // Ditunda satu putaran: sessionStorage tidak ada saat render di server.
    Promise.resolve().then(() => {
      ambil();
      try {
        const t = sessionStorage.getItem(KUNCI_CATATAN);
        if (t) {
          sessionStorage.removeItem(KUNCI_CATATAN);
          const j = JSON.parse(t) as { nama?: string; hal?: number };
          if (j?.nama) setCatatan(`Tersimpan: ${j.nama}, hal. ${j.hal}.`);
        }
      } catch {
        // penyimpanan diblokir: cuma kehilangan catatannya
      }
    });
  }, [ambil]);

  // Berantai, bukan setInterval: permintaan berikutnya baru dijadwalkan setelah yang lalu selesai.
  const membaca = d?.status === "membaca";
  useEffect(() => {
    if (!membaca) return;
    const t = setTimeout(ambil, 3000);

    return () => clearTimeout(t);
  }, [membaca, putaran, ambil]);

  const jenjang = d?.jenjang;
  const tanggal = d?.tanggal;
  const urlDaftar = jenjang && tanggal ? `/kurikulum/penilaian?jenjang=${jenjang}&tanggal=${tanggal}` : "/kurikulum/penilaian";

  useEffect(() => {
    if (!jenjang || !tanggal) return;
    let batal = false;
    api<Santri[]>(`/kurikulum/penilaian/santri?jenjang=${encodeURIComponent(jenjang)}&tanggal=${tanggal}`)
      .then((r) => !batal && setAntrean(r.data))
      .catch(() => {
        // tanpa antrean: tombolnya jatuh ke "kembali ke daftar"
      });

    return () => {
      batal = true;
    };
  }, [jenjang, tanggal]);

  const adaFoto = d?.ada_foto;
  useEffect(() => {
    if (adaFoto === undefined) return;
    if (!adaFoto) {
      Promise.resolve().then(() => setFoto({ status: "tak", url: "", galat: "" }));

      return;
    }
    let batal = false;
    let url = "";
    (async () => {
      try {
        const token = localStorage.getItem("token");
        const res = await fetch(`${BASE}/kurikulum/penilaian/${id}/foto`, {
          headers: token ? { Authorization: `Bearer ${token}` } : {},
        });
        if (batal) return;
        if (res.status === 403) return setFoto({ status: "galat", url: "", galat: "Foto hanya bisa dibuka akun kelompok ini." });
        if (res.status === 404) return setFoto({ status: "tak", url: "", galat: "" });
        if (!res.ok) throw new Error();
        url = URL.createObjectURL(await res.blob());
        if (batal) return URL.revokeObjectURL(url);
        setFoto({ status: "ada", url, galat: "" });
      } catch {
        if (!batal) setFoto({ status: "galat", url: "", galat: "Foto tidak bisa dimuat. Muat ulang halaman ini." });
      }
    })();

    return () => {
      batal = true;
      if (url) URL.revokeObjectURL(url);
    };
  }, [adaFoto, id]);

  // Baris yang baru ditambah langsung difokuskan, setelah React memasangnya.
  useEffect(() => {
    if (!fokusK) return;
    isiRef.current?.querySelector<HTMLTextAreaElement>(`[data-judul="${fokusK}"]`)?.focus();
  }, [fokusK]);

  function ubah(fn: (f: Isian) => Isian) {
    setIsian((f) => (f ? fn(f) : f));
  }

  function ubahHal(v: string) {
    const h = v.replace(/\D/g, "");
    ubah((f) => {
      const daftar = h ? d?.buku.judul[String(Number(h))] : undefined;

      return { ...f, hal: h, halRagu: false, rows: daftar ? susunUlang(f.rows, daftar) : f.rows };
    });
  }

  function ubahBaris(k: number, p: Partial<Baris>) {
    ubah((f) => ({ ...f, rows: f.rows.map((r) => (r.k === k ? { ...r, ...p } : r)) }));
  }

  function tambah() {
    const b = barisBaru(`Hal. ${isian?.hal || "?"} bagian ${(isian?.rows.length ?? 0) + 1}`);
    ubah((f) => ({ ...f, rows: [...f.rows, b] }));
    setFokusK(b.k);
  }

  function mengerti(kunci: string) {
    ubah((f) => ({ ...f, mengerti: [...f.mengerti, kunci] }));
  }

  function tunjukkan() {
    const el = isiRef.current?.querySelector<HTMLElement>("[data-tanda]");
    if (!el) return;
    el.scrollIntoView({ block: "center", behavior: "smooth" });
    el.focus({ preventScroll: true });
  }

  function buka() {
    dialogRef.current?.showModal();
  }

  // ponytail: foto ulang lewat daftar (alur kamera T12), satu ketukan lebih; pindah ke sini bila guru mengeluh
  const fotoUlang = (label: string) => (
    <Link href={urlDaftar} className={`inline-flex items-center ${TAUTAN}`}>{label}</Link>
  );

  // ---- turunan dari isian ----
  const rows = isian?.rows ?? [];
  const halNum = Number(isian?.hal ?? "");
  const halGalat = !!isian && !halSah(isian.hal);
  const halTanda = !!isian && (isian.halRagu || halGalat);
  const hitungJudul = new Map<string, number>();
  for (const r of rows) {
    const j = r.judul.trim().toLowerCase();
    if (j) hitungJudul.set(j, (hitungJudul.get(j) ?? 0) + 1);
  }
  const judulGalat = (r: Baris) => !r.judul.trim() || (hitungJudul.get(r.judul.trim().toLowerCase()) ?? 0) > 1;
  const nilaiGalat = (r: Baris) => !nilaiSah(r.nilai);
  const nTandaNilai = rows.filter((r) => r.ragu || nilaiGalat(r)).length;
  const nTandaJudul = rows.filter(judulGalat).length;

  const sudah = isian && halSah(isian.hal) ? d?.tersimpan_lain.find((t) => t.halaman === halNum) : undefined;
  const peringatan: { kunci: string; teks: React.ReactNode }[] = [];
  const bb = d?.peringatan.buku_beda;
  const label = JENJANG[d?.jenjang ?? ""] ?? d?.jenjang ?? "";
  if (isian?.bukuBeda && bb) {
    peringatan.push({
      kunci: "buku",
      teks: (
        <>
          <strong>Buku beda?</strong> Kaki halaman tertulis “{isian.halAwal} / {bb.total_terbaca}”, buku {label} di aplikasi {bb.total_buku} halaman.
          Pastikan ini buku {label} dan judul bagian di bawah benar.
        </>
      ),
    });
  }
  if (sudah) {
    peringatan.push({
      kunci: `hal:${halNum}`,
      teks: (
        <>
          <strong>Hal. {sudah.halaman} sudah dinilai {tglPendek(sudah.tanggal)}: {sudah.nilai.map((n) => n.nilai).join(", ")}.</strong>{" "}
          Simpan = nilai lama diganti.
        </>
      ),
    });
  }
  const nPeringatan = peringatan.filter((p) => !isian?.mengerti.includes(p.kunci)).length;

  const daftarGalat: string[] = [];
  for (const r of rows) {
    if (!nilaiGalat(r)) continue;
    daftarGalat.push(`${r.judul.trim() || "Bagian tanpa judul"}: ${r.nilai === "" ? "kosong" : `${r.nilai} di luar 10–100`}`);
  }
  if (halGalat) daftarGalat.push(`Halaman ${isian?.hal ? `${isian.hal} di luar 1–999` : "kosong"}`);
  const sudahDilapor = new Set<string>();
  for (const r of rows) {
    const j = r.judul.trim().toLowerCase();
    if (j && (hitungJudul.get(j) ?? 0) > 1 && !sudahDilapor.has(j)) {
      sudahDilapor.add(j);
      daftarGalat.push(`Judul sama dua kali: ${r.judul.trim()}`);
    }
  }

  const sisa: string[] = [];
  if (halTanda) sisa.push("halaman");
  if (nTandaNilai) sisa.push(`${nTandaNilai} nilai`);
  if (nTandaJudul) sisa.push(`${nTandaJudul} judul`);
  if (nPeringatan) sisa.push(`${nPeringatan} peringatan`);

  const berikut = antrean?.find((s) => s.penilaian?.status === "perlu_cek" && s.penilaian.id !== id);
  const dalamAntrean = (antrean ?? []).filter((s) => s.penilaian?.status === "perlu_cek");
  const ke = dalamAntrean.findIndex((s) => s.penilaian?.id === id);
  const nonaktif = sisa.length > 0 || rows.length === 0 || menyimpan;
  const alasan = sisa.length
    ? `Belum dicek: ${sisa.join(", ")}.`
    : rows.length === 0
      ? "Tambah minimal satu bagian."
      : berikut
        ? `Berikutnya: ${berikut.nama}`
        : "";

  async function simpan() {
    if (!isian || nonaktif) return;
    setMenyimpan(true);
    setGalatSimpan("");
    try {
      await api(`/kurikulum/penilaian/${id}`, {
        method: "PUT",
        body: JSON.stringify({
          halaman: Number(isian.hal),
          nilai: isian.rows.map((r) => ({ aspek: r.judul.trim(), nilai: Number(r.nilai) })),
        }),
      });
    } catch (e) {
      setGalatSimpan(e instanceof ApiError ? e.message : "Gagal menyimpan, sinyal putus? Isian masih ada, ketuk Simpan lagi.");
      setMenyimpan(false);

      return;
    }
    try {
      sessionStorage.setItem(KUNCI_CATATAN, JSON.stringify({ nama: d?.santri?.nama ?? "Santri", hal: Number(isian.hal) }));
    } catch {
      // cuma kehilangan catatannya
    }
    let tujuan = urlDaftar;
    try {
      const r = await api<Santri[]>(`/kurikulum/penilaian/santri?jenjang=${encodeURIComponent(d!.jenjang)}&tanggal=${d!.tanggal}`);
      const s = r.data.find((x) => x.penilaian?.status === "perlu_cek" && x.penilaian.id !== id);
      if (s?.penilaian) tujuan = `/kurikulum/penilaian/${s.penilaian.id}`;
    } catch {
      // daftar tak terjangkau: kembali ke daftar
    }
    router.push(tujuan);
  }

  const nama = d?.santri?.nama ?? "Santri";
  const tampilFormulir = !!isian && d?.status !== "membaca";
  const tampilGagal = d?.status === "gagal" && !isian;
  const kotakFoto = "relative flex h-[40vh] w-full items-center justify-center overflow-hidden rounded-lg border border-gray-200 bg-gray-50 lg:h-[calc(100vh-15rem)]";

  let ketTeks = "";
  if (isian) {
    if (isian.hal !== isian.halAwal || isian.ket === "manual") ketTeks = "Ketik nomor di kaki halaman, judul bagian diambil dari daftar buku.";
    else if (isian.ket === "kaki") ketTeks = `Terbaca dari kaki halaman “${isian.halAwal} / ${d?.hasil?.total_halaman}”.`;
    else if (isian.ket === "judul") ketTeks = "Terbaca dari judul bagian di foto.";
    else if (isian.ket === "ragu") ketTeks = "Perkiraan, cocokkan dengan foto.";
    else if (isian.ket === "tanpaHal") ketTeks = "Nomor halaman tak terbaca. Ketik dari kaki halaman.";
  }

  const sel = (tanda: string) =>
    tanda === "ragu"
      ? "border-amber-300 bg-amber-50 text-amber-800 font-semibold"
      : tanda === "galat"
        ? "border-2 border-red-500 bg-red-50 text-red-700 font-semibold"
        : tanda === "koreksi"
          ? "border-gray-300 text-emerald-700 font-bold"
          : "border-gray-300 text-gray-900";

  return (
    <>
      {/* Satu <dialog> di posisi yang sama pada semua cabang, supaya ref-nya tak pernah null. */}
      <dialog ref={dialogRef} aria-label="Foto diperbesar" className="m-0 h-screen max-h-none w-screen max-w-none bg-[#1c1917] p-0 text-white backdrop:bg-black">
        <div className="flex h-full flex-col">
          <div className="flex items-center justify-between gap-2 px-4 py-2">
            <span className="text-sm">Geser untuk melihat bagian lain</span>
            <button
              type="button"
              onClick={() => dialogRef.current?.close()}
              className="min-h-11 rounded-lg border border-white/40 px-4 font-semibold focus:outline-none focus:ring-2 focus:ring-emerald-500"
            >
              Tutup
            </button>
          </div>
          <div className="min-h-0 flex-1 overflow-auto">
            {foto.url && (
              // eslint-disable-next-line @next/next/no-img-element
              <img src={foto.url} alt={`Foto halaman buku ${nama}, ukuran asli`} className="max-w-none" />
            )}
          </div>
        </div>
      </dialog>

      <div className="mx-auto max-w-3xl space-y-4 lg:max-w-6xl">
        {galatMuat && !d && (
          <div role="alert" className="space-y-2 rounded-lg bg-red-50 p-4">
            <p className="text-red-700">{galatMuat}</p>
            <Link href="/kurikulum/penilaian" className={`inline-flex items-center ${TAUTAN}`}>Kembali ke daftar santri</Link>
          </div>
        )}
        {!galatMuat && !d && <p className="text-sm text-gray-500">Memuat…</p>}

        {d && (
          <>
            <div className="flex items-start gap-2">
              <Link
                href={urlDaftar}
                aria-label="Kembali ke daftar santri"
                className={`-ml-2 flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-gray-700 hover:bg-gray-100 ${FOKUS}`}
              >
                <IkonPanah />
              </Link>
              <div className="min-w-0 pt-2">
                <h1 className="break-words text-xl font-bold leading-tight text-gray-900">{nama}</h1>
                <p className="text-sm text-gray-600">
                  {label} · {hariTgl(d.tanggal)}
                  {d.status === "perlu_cek" && ke >= 0 ? ` · cek ${ke + 1} dari ${dalamAntrean.length}` : ""}
                </p>
              </div>
            </div>

            {catatan && <p role="status" className="text-sm font-semibold text-emerald-700">{catatan}</p>}
            {galatMuat && (
              <p role="alert" className="text-sm text-red-700">{galatMuat}</p>
            )}

            <div className="grid gap-4 lg:grid-cols-[2fr_3fr] lg:items-start lg:gap-6">
              <div className="space-y-1">
                {membaca && <p role="status" className="text-sm font-semibold text-gray-900">Membaca foto… biasanya ±20 detik</p>}
                {d.ada_foto && foto.status === "ada" && (
                  <button
                    type="button"
                    onClick={buka}
                    aria-label="Perbesar foto"
                    className={`${kotakFoto} cursor-zoom-in p-0 ${FOKUS} ${membaca ? "opacity-50" : ""}`}
                  >
                    {/* eslint-disable-next-line @next/next/no-img-element */}
                    <img src={foto.url} alt={`Foto halaman buku ${nama}`} className="h-full w-full object-contain" />
                  </button>
                )}
                {d.ada_foto && foto.status === "muat" && <div aria-hidden="true" className={`${kotakFoto} ${membaca ? "opacity-50" : ""}`} />}
                {d.ada_foto && foto.status === "galat" && (
                  <div className="rounded-lg border border-gray-200 bg-gray-50 p-4 text-sm text-gray-700">{foto.galat}</div>
                )}
                {(!d.ada_foto || foto.status === "tak") && (
                  <div className="grid justify-items-start gap-1 rounded-lg border border-dashed border-gray-300 p-4 text-gray-600">
                    <p>Diisi tanpa foto. Ketik halaman dan nilai dari buku santri.</p>
                    {fotoUlang("Ambil foto saja")}
                  </div>
                )}
                {d.ada_foto && foto.status !== "tak" && d.status !== "membaca" && !tampilGagal && fotoUlang("Foto ulang")}
              </div>

              <div ref={isiRef}>
                {tampilGagal && (
                  <div role="alert" className="rounded-lg bg-red-50 p-4">
                    <h2 className="mb-1 text-base font-semibold text-red-700">Foto tidak terbaca</h2>
                    <p className="mb-4 text-gray-900">{d.galat ?? "Foto tidak bisa dibaca."}</p>
                    <div className="grid gap-2 sm:grid-cols-2">
                      <Link href={urlDaftar} className={`flex items-center justify-center ${TOMBOL_UTAMA}`}>Foto ulang</Link>
                      <button type="button" onClick={() => setIsian(isianKosong())} className={TOMBOL_DUA}>Isi manual</button>
                    </div>
                  </div>
                )}

                {tampilFormulir && isian && (
                  <div className="space-y-3">
                    <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
                      <label htmlFor="c-hal" className="text-base font-semibold text-gray-900">Halaman</label>
                      <input
                        id="c-hal"
                        inputMode="numeric"
                        pattern="[0-9]*"
                        maxLength={3}
                        value={isian.hal}
                        onChange={(e) => ubahHal(e.target.value)}
                        onBlur={() => isian.halRagu && ubah((f) => ({ ...f, halRagu: false }))}
                        data-tanda={halTanda ? "" : undefined}
                        aria-invalid={halGalat}
                        className={`h-11 w-[88px] rounded-lg border px-2.5 text-right text-base tabular-nums ${FOKUS} ${sel(halGalat ? "galat" : isian.halRagu ? "ragu" : "")}`}
                      />
                      {d.buku.total_halaman ? <span className="text-gray-600 tabular-nums">dari {d.buku.total_halaman}</span> : null}
                      {ketTeks && <p className="basis-full text-xs text-gray-600">{ketTeks}</p>}
                    </div>

                    {peringatan.length > 0 ? (
                      <div className="space-y-3">
                        {peringatan.map((p) => {
                          const dibaca = isian.mengerti.includes(p.kunci);

                          return (
                            <div
                              key={p.kunci}
                              role="status"
                              className={`flex flex-wrap items-center gap-x-3 gap-y-2 rounded-lg border p-3 ${
                                dibaca ? "border-gray-200 text-gray-600" : "border-amber-300 bg-amber-50 text-amber-800"
                              }`}
                            >
                              <p className="min-w-[200px] flex-1 text-sm">{p.teks}</p>
                              {!dibaca && (
                                <button
                                  type="button"
                                  data-tanda=""
                                  onClick={() => mengerti(p.kunci)}
                                  className={`h-11 rounded-lg border border-amber-300 bg-white px-4 font-semibold text-amber-800 ${FOKUS}`}
                                >
                                  Mengerti
                                </button>
                              )}
                            </div>
                          );
                        })}
                      </div>
                    ) : null}

                    <div className="overflow-hidden rounded-lg border border-gray-200 bg-white">
                      <table className="w-full table-fixed border-separate border-spacing-0">
                        <thead>
                          <tr className="bg-gray-50 text-xs font-semibold text-gray-600">
                            <th scope="col" className="border-r-[3px] border-double border-gray-300 p-2 text-left">Bagian</th>
                            <th scope="col" className="w-[76px] p-2 text-right">Nilai</th>
                            <th scope="col" className="w-11 p-0"><span className="sr-only">Hapus</span></th>
                          </tr>
                        </thead>
                        <tbody>
                          {rows.length === 0 && isian.hal === "" && (
                            <tr><td colSpan={3} className="border-t border-gray-200 p-3 text-sm text-gray-500">Ketik halaman dulu.</td></tr>
                          )}
                          {rows.map((r) => {
                            const tn = r.ragu ? "ragu" : nilaiGalat(r) ? "galat" : r.nilai !== r.awal ? "koreksi" : "";

                            return (
                              <tr key={r.k}>
                                <td className="border-t border-r-[3px] border-double border-gray-200 border-r-gray-300 p-0">
                                  <textarea
                                    rows={1}
                                    maxLength={80}
                                    value={r.judul}
                                    aria-label="Judul bagian"
                                    data-judul={r.k}
                                    data-tanda={judulGalat(r) ? "" : undefined}
                                    onChange={(e) => ubahBaris(r.k, { judul: e.target.value.replace(/\n/g, " ") })}
                                    className={`block min-h-11 w-full resize-none overflow-hidden border-0 px-2.5 py-2.5 text-base leading-6 [field-sizing:content] ${FOKUS} focus:ring-inset ${
                                      judulGalat(r) ? "bg-red-50 text-red-700" : "bg-transparent text-gray-900"
                                    }`}
                                  />
                                </td>
                                <td className="border-t border-gray-200 p-0">
                                  <input
                                    inputMode="numeric"
                                    pattern="[0-9]*"
                                    maxLength={3}
                                    value={r.nilai}
                                    aria-label={`Nilai ${r.judul.trim() || "bagian"}`}
                                    data-tanda={tn === "ragu" || tn === "galat" ? "" : undefined}
                                    aria-invalid={tn === "galat"}
                                    onChange={(e) => ubahBaris(r.k, { nilai: e.target.value.replace(/\D/g, ""), ragu: false })}
                                    onBlur={() => r.ragu && ubahBaris(r.k, { ragu: false })}
                                    className={`block h-11 w-full rounded-none border px-2.5 text-right text-base tabular-nums focus:relative ${FOKUS} focus:ring-inset ${sel(tn)}`}
                                  />
                                </td>
                                <td className="border-t border-gray-200 p-0">
                                  <button
                                    type="button"
                                    aria-label="Hapus bagian ini"
                                    onClick={() => ubah((f) => ({ ...f, rows: f.rows.filter((x) => x.k !== r.k) }))}
                                    className={`flex h-11 w-11 items-center justify-center text-gray-500 hover:text-gray-900 ${FOKUS} focus:ring-inset`}
                                  >
                                    <IkonX />
                                  </button>
                                </td>
                              </tr>
                            );
                          })}
                        </tbody>
                      </table>
                    </div>

                    <ul aria-live="polite" className="space-y-0.5 text-sm font-medium text-red-700 empty:hidden">
                      {daftarGalat.map((g) => <li key={g}>{g}</li>)}
                    </ul>

                    <button type="button" onClick={tambah} className={TAUTAN}>Tambah bagian</button>
                  </div>
                )}
              </div>
            </div>

            {tampilFormulir && (
              <>
                {/* fixed, bukan sticky: <main> di layout ber-overflow-x-auto, jadi sticky di dalamnya tak pernah menempel. */}
                <div aria-hidden="true" className="h-40" />
                <div className="fixed inset-x-0 bottom-0 z-10 border-t border-gray-200 bg-white px-4 pb-4 pt-3 print:hidden sm:px-6 lg:left-56">
                  <div className="mx-auto max-w-3xl lg:max-w-6xl">
                    {galatSimpan && <p role="alert" className="mb-2 text-sm text-red-700">{galatSimpan}</p>}
                    <button
                      type="button"
                      onClick={simpan}
                      disabled={nonaktif}
                      aria-describedby="c-alasan"
                      className={`w-full max-w-[420px] ${TOMBOL_UTAMA}`}
                    >
                      {menyimpan ? "Menyimpan…" : berikut ? "Simpan & santri berikutnya" : "Simpan & kembali ke daftar"}
                    </button>
                    <p id="c-alasan" className="mt-2 text-sm text-gray-600 empty:hidden">
                      {alasan}
                      {sisa.length > 0 && (
                        <>
                          {" "}
                          <button type="button" onClick={tunjukkan} className="font-semibold text-emerald-700 underline underline-offset-4 focus:outline-none focus:ring-2 focus:ring-emerald-500">
                            Tunjukkan
                          </button>
                        </>
                      )}
                    </p>
                  </div>
                </div>
              </>
            )}
          </>
        )}
      </div>
    </>
  );
}

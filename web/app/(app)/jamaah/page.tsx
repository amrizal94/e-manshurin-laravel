"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import Link from "next/link";
import { api, unduh } from "@/lib/api";
import { useKonfirmasi } from "@/components/Konfirmasi";
import { JENJANG, JENJANG_PER_KATEGORI, KATEGORI_USIA, STATUS_KK } from "@/lib/labels";
import { Pagination } from "@/components/Pagination";
import { useRoleGuard } from "@/lib/useRoleGuard";

interface Kelompok { id: number; nama: string; desa?: { nama: string } }
interface Jamaah {
  id: number;
  nama_lengkap: string;
  nama_panggilan: string | null;
  jenis_kelamin: "L" | "P";
  tempat_lahir: string | null;
  tanggal_lahir: string | null;
  usia: number | null;
  alamat: string | null;
  no_hp: string | null;
  kelompok_id: number;
  kelompok?: { nama: string; desa?: { nama: string } };
  kategori_usia: string;
  jenjang: string | null;
  pekerjaan: string | null;
  status_mubaligh: boolean;
  pengurus_4s: boolean;
  status_kk: string | null;
  kode_keluarga: string | null;
  kepala_keluarga_id: number | null;
  kepala_keluarga?: { id: number; nama_lengkap: string } | null;
  aktif: boolean;
  keterangan_tidak_aktif: string | null;
  photos_count?: number;
}

interface Keluarga {
  kunci: string;
  kode_keluarga: string | null;
  kepala_keluarga_id: number | null;
  kelompok_id: number;
  anggota: Jamaah[];
  masalah: string[];
}

type Mode = "orang" | "keluarga";

const PER_PAGE = 25;

/**
 * Urutan baca susunan rumah. Menurut abjad, anak umur 9 tahun bisa berdiri di atas
 * bapaknya — susunannya jadi harus dieja, bukan dilihat.
 */
const URUT_KK = Object.keys(STATUS_KK);

function anggotaTerurut(k: Keluarga): Jamaah[] {
  const urut = (j: Jamaah) => {
    const i = j.status_kk ? URUT_KK.indexOf(j.status_kk) : -1;

    return i < 0 ? URUT_KK.length : i; // yang belum diisi status KK-nya jatuh ke bawah
  };

  return [...k.anggota].sort((a, b) => urut(a) - urut(b) || a.nama_lengkap.localeCompare(b.nama_lengkap));
}

/** Cukup untuk memutuskan kartu ini perlu dibuka atau tidak. */
function ringkasKeluarga(k: Keluarga): string {
  const l = k.anggota.filter((j) => j.jenis_kelamin === "L").length;
  const p = k.anggota.length - l;
  const kelompok = k.anggota[0]?.kelompok;

  return [
    `${k.anggota.length} anggota`,
    `${l}L ${p}P`,
    kelompok ? kelompok.nama + (kelompok.desa ? ` — ${kelompok.desa.nama}` : "") : null,
  ].filter(Boolean).join(" · ");
}

/** Nama kartu keluarga: kepala keluarganya, kalau belum ada baru anggota mana saja. */
function namaKeluarga(k: Keluarga): string {
  const kepala = k.anggota.find((j) => j.id === k.kepala_keluarga_id);
  if (kepala) return `Keluarga ${kepala.nama_lengkap}`;

  return k.anggota.length === 1 ? k.anggota[0].nama_lengkap : `Keluarga ${k.anggota[0]?.nama_lengkap ?? "—"}`;
}

/**
 * Mode daftar yang terakhir dipakai. Melengkapi data KK itu pekerjaan berjam-jam;
 * kembali ke mode per orang tiap kali halaman dibuka bikin pekerjaan itu dimulai
 * ulang terus. Di browser, bukan di database — ini preferensi alat kerja.
 */
const MODE = "jamaah-mode-daftar";
/** Nilai select massal untuk "kosongkan jenjang"; "" berarti belum memilih. */
const KOSONGKAN = "__kosong";

function bacaMode(): Mode {
  if (typeof window === "undefined") return "orang";

  return localStorage.getItem(MODE) === "keluarga" ? "keluarga" : "orang";
}

/**
 * Kelompok dan kategori yang terakhir dipakai menambah jamaah. Petugas biasanya
 * mendata satu kelompok berturut-turut, dan form yang selalu mulai dari kelompok
 * pertama menurut abjad bukan cuma merepotkan: yang lupa menggantinya menyimpan
 * jamaah ke kelompok yang salah tanpa peringatan.
 *
 * Disimpan di browser, bukan di database — ini preferensi alat kerja, dan satu akun
 * bisa dipakai bergantian di beberapa perangkat.
 */
const TERAKHIR = "jamaah-input-terakhir";

function bacaTerakhir(): { kelompok_id?: number; kategori_usia?: string } {
  if (typeof window === "undefined") return {};
  try {
    return JSON.parse(localStorage.getItem(TERAKHIR) ?? "{}");
  } catch {
    return {};
  }
}

const KOSONG = {
  nama_lengkap: "", nama_panggilan: "", jenis_kelamin: "L", tempat_lahir: "",
  tanggal_lahir: "", alamat: "", no_hp: "", kelompok_id: 0, kategori_usia: "remaja", jenjang: "",
  pekerjaan: "", status_mubaligh: false, pengurus_4s: false, status_kk: "", kode_keluarga: "",
  kepala_keluarga_id: "" as number | "", aktif: true, keterangan_tidak_aktif: "",
};

export default function JamaahPage() {
  const tanya = useKonfirmasi();
  useRoleGuard(["super_admin", "admin"]);
  const [rows, setRows] = useState<Jamaah[]>([]);
  const [keluargas, setKeluargas] = useState<Keluarga[]>([]);
  const [mode, setMode] = useState<Mode>("orang");
  const [tanpaKeluarga, setTanpaKeluarga] = useState(false);
  const [belumMasuk, setBelumMasuk] = useState(0);
  // Kartu yang lipatannya diubah tangan. Yang tidak ada di sini ikut aturan bawaan:
  // keluarga bermasalah terbuka sendiri, yang sudah beres tetap terlipat.
  const [lipatan, setLipatan] = useState<Record<string, boolean>>({});
  const [pilihan, setPilihan] = useState<number[]>([]);
  const [kepalaTujuan, setKepalaTujuan] = useState("");
  const [statusBorongan, setStatusBorongan] = useState("");
  const [kepalaKeluargas, setKepalaKeluargas] = useState<Jamaah[]>([]);
  // Kepala keluarga yang sedang terpasang, disimpan terpisah supaya rujukan ke kelompok
  // lain tidak hilang dari pilihan waktu daftarnya disaring per kelompok.
  const [kepalaAsal, setKepalaAsal] = useState<{ id: number; nama_lengkap: string } | null>(null);
  const [versiKepala, setVersiKepala] = useState(0);
  const [kelompoks, setKelompoks] = useState<Kelompok[]>([]);
  const [search, setSearch] = useState("");
  const [searchDebounced, setSearchDebounced] = useState("");
  const [filterKelompok, setFilterKelompok] = useState("");
  const [filterKategori, setFilterKategori] = useState("");
  const [filterJenjang, setFilterJenjang] = useState("");
  const [jenjangMassal, setJenjangMassal] = useState("");
  const [hanya4s, setHanya4s] = useState(false);
  // Tiga ini terutama diisi link dashboard, dan sengaja tampil sebagai kontrol biasa:
  // saringan yang tidak kelihatan membuat daftar tampak kurang tanpa sebab.
  const [filterJk, setFilterJk] = useState("");
  const [filterAktif, setFilterAktif] = useState("");
  const [hanyaMubaligh, setHanyaMubaligh] = useState(false);
  // Disaring lewat satu jamaah, bukan lewat kodenya: keluarga yang datanya dari form
  // lama belum punya kode, dan server yang memutuskan sisi mana yang dipakai.
  const [keluarga, setKeluarga] = useState<{ id: number; nama: string } | null>(null);
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState(1);
  const [total, setTotal] = useState(0);
  const [error, setError] = useState("");
  const [loading, setLoading] = useState(true);
  const [mengunduh, setMengunduh] = useState(false);
  const [form, setForm] = useState<typeof KOSONG | null>(null);
  const [tersimpan, setTersimpan] = useState("");
  const namaRef = useRef<HTMLInputElement>(null);
  const [editId, setEditId] = useState<number | null>(null);

  const pertamaCari = useRef(true);

  useEffect(() => {
    // Efek ini ikut jalan saat halaman baru dimuat, dan setPage(1) di dalamnya menimpa
    // nomor halaman yang baru dibaca dari alamat -- 300 ms sesudahnya, jadi saringannya
    // selamat tapi halamannya balik ke 1. Melewati putaran pertama aman karena kotak
    // cari tidak dipulihkan dari alamat: search dan searchDebounced sama-sama kosong.
    if (pertamaCari.current) {
      pertamaCari.current = false;

      return;
    }

    const t = setTimeout(() => {
      setSearchDebounced(search);
      setPage(1);
    }, 300);
    return () => clearTimeout(t);
  }, [search]);

  /**
   * Saringan tampilan Per Orang, dipakai daftar dan tombol unduh. Satu sumber supaya isi
   * berkas selalu sama dengan yang sedang dilihat di layar.
   */
  const paramOrang = useCallback(() => {
    const params = new URLSearchParams();
    if (searchDebounced) params.set("search", searchDebounced);
    if (filterKelompok) params.set("kelompok_id", filterKelompok);
    if (filterKategori) params.set("kategori_usia", filterKategori);
    if (filterJenjang) params.set("jenjang", filterJenjang);
    if (hanya4s) params.set("pengurus_4s", "1");
    if (filterJk) params.set("jenis_kelamin", filterJk);
    if (filterAktif) params.set("aktif", filterAktif);
    if (hanyaMubaligh) params.set("status_mubaligh", "1");
    if (keluarga) params.set("keluarga_id", String(keluarga.id));

    return params;
  }, [searchDebounced, filterKelompok, filterKategori, filterJenjang, hanya4s, filterJk, filterAktif,
    hanyaMubaligh, keluarga]);

  const reload = useCallback(() => {
    Promise.resolve().then(() => setLoading(true)); // defer 1 microtask: react-hooks/set-state-in-effect gak suka setState sinkron di body effect

    if (mode === "keluarga") {
      const params = new URLSearchParams({ page: String(page) });
      if (searchDebounced) params.set("search", searchDebounced);
      if (filterKelompok) params.set("kelompok_id", filterKelompok);
      if (tanpaKeluarga) params.set("tanpa_keluarga", "1");
      api<{ data: Keluarga[]; last_page: number; total: number; belum_masuk_keluarga: number }>(`/jamaahs/keluarga?${params}`)
        .then((res) => {
          setKeluargas(res.data.data);
          setLastPage(res.data.last_page);
          setTotal(res.data.total);
          setBelumMasuk(res.data.belum_masuk_keluarga);
          if (page > res.data.last_page) setPage(res.data.last_page);
        })
        .catch((err) => setError(err.message))
        .finally(() => setLoading(false));

      return;
    }

    const params = paramOrang();
    params.set("page", String(page));
    api<{ data: Jamaah[]; last_page: number; total: number }>(`/jamaahs?${params}`)
      .then((res) => {
        setRows(res.data.data);
        setLastPage(res.data.last_page);
        setTotal(res.data.total);
        // Menghapus baris terakhir di halaman terakhir menyisakan nomor halaman yang
        // sudah tidak ada isinya — tampak seperti data habis. Mundur ke halaman terakhir.
        if (page > res.data.last_page) setPage(res.data.last_page);
      })
      .catch((err) => setError(err.message))
      .finally(() => setLoading(false));
  }, [mode, tanpaKeluarga, searchDebounced, filterKelompok, paramOrang, page]);

  /**
   * Kepala keluarga diambil per kelompok yang sedang dipilih di form, bukan sekaligus.
   * Dengan 7000 jamaah, kepala keluarganya sekitar 1750 — satu daftar utuh berarti yang
   * ke-1001 hilang tanpa pesan, dan menggulir 1750 pilihan bukan cara kerja.
   *
   * Lepas dari pagination dan filter tabel: kalau diambil dari `rows`, KK yang kebetulan
   * ada di halaman lain jadi tidak bisa dipilih.
   */
  // Kelompok yang menentukan daftar kepala keluarga: yang di form kalau form terbuka,
  // kalau tidak yang sedang disaring di daftar — dipakai penyambungan borongan.
  const kelompokForm = form?.kelompok_id || Number(filterKelompok) || 0;

  useEffect(() => {
    if (!kelompokForm) {
      Promise.resolve().then(() => setKepalaKeluargas([]));

      return;
    }
    api<{ data: Jamaah[] }>(`/jamaahs?status_kk=kepala_keluarga&kelompok_id=${kelompokForm}&per_page=200`)
      .then((res) => setKepalaKeluargas(res.data.data))
      .catch(() => {});
  }, [kelompokForm, versiKepala]);

  useEffect(() => {
    // Dibaca dari location, bukan useSearchParams: halaman ini dipraserender, dan hook
    // itu menuntut pembungkus Suspense demi satu tanda centang.
    const url = new URLSearchParams(window.location.search);
    const dariDashboard = url.has("tanpa_keluarga");
    // Angka dashboard dihitung per orang; kalau mode tersimpannya Per Keluarga,
    // saringan ini tidak berlaku dan jumlahnya tidak akan cocok.
    const saringanOrang = ["kategori_usia", "jenjang", "jenis_kelamin", "aktif", "status_mubaligh"]
      .some((k) => url.has(k));

    Promise.resolve().then(() => {
      setMode(dariDashboard ? "keluarga" : saringanOrang ? "orang" : bacaMode());
      if (dariDashboard) setTanpaKeluarga(true);
      setFilterKategori(url.get("kategori_usia") ?? "");
      setFilterJenjang(url.get("jenjang") ?? "");
      setFilterJk(url.get("jenis_kelamin") ?? "");
      setFilterAktif(url.get("aktif") ?? "");
      setHanyaMubaligh(url.has("status_mubaligh"));
      // Nomor halaman ikut: menata foto wajah itu menurun satu daftar, dan kembali ke
      // halaman 1 sama menjengkelkannya dengan kehilangan saringannya.
      if (url.has("page")) setPage(Math.max(1, Number(url.get("page")) || 1));
    });
  }, []);

  /**
   * Saringan ditulis balik ke alamat.
   *
   * Halaman ini sudah membaca saringan dari alamat sejak tautan dashboard dibuat, tapi
   * tidak pernah menuliskannya kembali. Akibatnya alamatnya tetap "/jamaah" polos: masuk
   * ke halaman foto wajah lalu kembali, saringannya hilang dan petugas harus menyusunnya
   * ulang — puluhan kali, karena foto wajah ditata satu per satu.
   *
   * replaceState, bukan pushState: mengetik di kotak cari jangan sampai menumpuk puluhan
   * langkah di riwayat browser. Entri yang sekarang diperbarui di tempat, jadi tombol
   * Kembali dari halaman foto mendarat di daftar yang sama persis.
   */
  const pertamaKali = useRef(true);

  useEffect(() => {
    // Lewati putaran pertama: saringan dari alamat baru dipasang sesudah ini, dan
    // menulis lebih dulu justru menghapus apa yang sedang dibaca.
    if (pertamaKali.current) {
      pertamaKali.current = false;

      return;
    }

    const params = mode === "keluarga"
      ? new URLSearchParams([
        ...(searchDebounced ? [["search", searchDebounced]] : []),
        ...(filterKelompok ? [["kelompok_id", filterKelompok]] : []),
        ...(tanpaKeluarga ? [["tanpa_keluarga", "1"]] : []),
      ] as [string, string][])
      : paramOrang();

    if (page > 1) params.set("page", String(page));

    const kueri = params.toString();
    window.history.replaceState(null, "", kueri ? `?${kueri}` : window.location.pathname);
  }, [mode, tanpaKeluarga, searchDebounced, filterKelompok, paramOrang, page]);

  useEffect(reload, [reload]);
  useEffect(() => {
    api<Kelompok[]>("/kelompoks").then((res) => setKelompoks(res.data)).catch(() => {});
  }, []);

  function ubahFilterKelompok(v: string) {
    setFilterKelompok(v);
    setPage(1);
    setPilihan([]);
  }

  function pilih(id: number) {
    setPilihan(pilihan.includes(id) ? pilihan.filter((x) => x !== id) : [...pilihan, id]);
  }

  /**
   * Menyambungkan yang dicentang ke satu kepala keluarga dalam satu tindakan. Sesudah
   * impor massal ada ribuan orang yang perlu disambungkan; satu per satu lewat form
   * berarti empat kali buka-tutup untuk satu rumah.
   */
  async function sambungkan() {
    if (pilihan.length === 0 || !kepalaTujuan) return;
    setError("");
    try {
      const res = await api<unknown>("/jamaahs/sambung-keluarga", {
        method: "POST",
        body: JSON.stringify({
          jamaah_ids: pilihan,
          kepala_keluarga_id: Number(kepalaTujuan),
          status_kk: statusBorongan || null,
        }),
      });
      setTersimpan(res.message);
      setPilihan([]);
      setKepalaTujuan("");
      setStatusBorongan("");
      reload();
    } catch (err) {
      setError(err instanceof Error ? err.message : "Gagal menyambungkan");
    }
  }

  /** Saringan yang sedang aktif, bukan halaman yang sedang dibuka: yang diunduh semuanya. */
  async function unduhExcel() {
    setError("");
    setMengunduh(true);
    try {
      await unduh(`/jamaahs/ekspor?${paramOrang()}`);
    } catch (err) {
      setError(err instanceof Error ? err.message : "Gagal mengunduh");
    } finally {
      setMengunduh(false);
    }
  }

  function ubahFilterKategori(v: string) {
    setFilterKategori(v);
    // Jenjang yang tak cocok lagi dengan kategori baru dikosongkan, bukan dibiarkan
    // menyaring daftar jadi kosong tanpa sebab.
    if (v && filterJenjang && !(JENJANG_PER_KATEGORI[v] ?? []).includes(filterJenjang)) setFilterJenjang("");
    setPage(1);
  }

  /** Mengatur jenjang semua yang dicentang lewat satu PATCH; gagal = pilihan tetap, pesan tampil. */
  async function aturJenjang() {
    if (pilihan.length === 0) return;
    setError("");
    setTersimpan("");
    try {
      const res = await api<unknown>("/jamaahs/jenjang", {
        method: "PATCH",
        body: JSON.stringify({ ids: pilihan, jenjang: jenjangMassal === KOSONGKAN ? null : jenjangMassal }),
      });
      setTersimpan(res.message);
      setPilihan([]);
      setJenjangMassal("");
      reload();
    } catch (err) {
      setError(err instanceof Error ? err.message : "Gagal mengatur jenjang");
    }
  }

  function ubahMode(v: Mode) {
    setMode(v);
    setPage(1);
    setPilihan([]);
    setKeluarga(null); // penyaring satu keluarga tidak ada artinya di tampilan per keluarga
    localStorage.setItem(MODE, v);
  }

  /**
   * Membuka form tambah dengan kode keluarga, kepala keluarga, dan kelompoknya sudah
   * terisi — itu inti pekerjaannya, bukan mengetik ulang tiga isian yang sudah jelas.
   * Status KK ditebak "anak" karena itu yang paling sering ditambahkan; tetap bisa diganti.
   */
  function tambahAnggota(k: Keluarga) {
    setEditId(null);
    setTersimpan("");
    setKepalaAsal(null);
    setForm({
      ...bawaanBaru(),
      kelompok_id: k.kelompok_id,
      kode_keluarga: k.kode_keluarga ?? "",
      kepala_keluarga_id: k.kepala_keluarga_id ?? "",
      status_kk: "anak",
    });
  }

  function lihatKeluarga(j: Jamaah) {
    setKeluarga({ id: j.id, nama: j.nama_lengkap });
    setPage(1);
  }

  function buka(j?: Jamaah) {
    setEditId(j?.id ?? null);
    setTersimpan("");
    setKepalaAsal(j?.kepala_keluarga ?? null);
    setForm(j ? {
      nama_lengkap: j.nama_lengkap, nama_panggilan: j.nama_panggilan ?? "",
      jenis_kelamin: j.jenis_kelamin, tempat_lahir: j.tempat_lahir ?? "",
      tanggal_lahir: j.tanggal_lahir?.slice(0, 10) ?? "", alamat: j.alamat ?? "",
      no_hp: j.no_hp ?? "", kelompok_id: j.kelompok_id, kategori_usia: j.kategori_usia,
      jenjang: j.jenjang ?? "",
      pekerjaan: j.pekerjaan ?? "", status_mubaligh: j.status_mubaligh,
      pengurus_4s: j.pengurus_4s,
      status_kk: j.status_kk ?? "", kode_keluarga: j.kode_keluarga ?? "",
      kepala_keluarga_id: j.kepala_keluarga_id ?? "",
      aktif: j.aktif, keterangan_tidak_aktif: j.keterangan_tidak_aktif ?? "",
    } : bawaanBaru());
  }

  /** Filter tabel menang atas ingatan: daftar yang sedang disaring ke satu kelompok
   *  adalah niat yang paling jelas saat itu juga. */
  function bawaanBaru(): typeof KOSONG {
    const terakhir = bacaTerakhir();

    return {
      ...KOSONG,
      kelompok_id: Number(filterKelompok) || terakhir.kelompok_id || kelompoks[0]?.id || 0,
      kategori_usia: filterKategori || terakhir.kategori_usia || KOSONG.kategori_usia,
      jenjang: "",
    };
  }

  /**
   * Peringatan, bukan larangan. Dua orang memang boleh senama — di data yang ada pun
   * sudah ada beberapa pasang — tapi satu orang jangan sampai didaftarkan dua kali.
   * Jadi petugas dikonfirmasi dulu dan tetap boleh melanjutkan.
   */
  async function kembarDiabaikan(): Promise<boolean> {
    if (!form) return true;
    const nama = form.nama_lengkap.trim();
    let kembar: Jamaah[] = [];
    try {
      const res = await api<{ data: Jamaah[] }>(`/jamaahs?search=${encodeURIComponent(nama)}&per_page=100`);
      kembar = res.data.data.filter(
        (j) => j.id !== editId && j.nama_lengkap.trim().toLowerCase() === nama.toLowerCase()
      );
    } catch {
      return true; // gagal memeriksa jangan sampai menghalangi penyimpanan
    }

    if (kembar.length === 0) return true;

    const dimana = kembar.map((j) => j.kelompok?.nama ?? "kelompok lain").join(", ");

    return tanya({
      pesan: `Sudah ada jamaah bernama "${nama}" di ${dimana}.`,
      keterangan: "Yakin ini orang yang berbeda? Satu orang yang terdaftar dua kali akan muncul dua kali juga di daftar peserta dan rekap.",
      tombol: "Orang berbeda",
    });
  }

  async function simpan(e: React.SyntheticEvent, lanjut = false) {
    e.preventDefault();
    if (!form) return;
    setError("");
    setTersimpan("");
    if (!(await kembarDiabaikan())) return;
    const body = JSON.stringify({
      ...form,
      nama_panggilan: form.nama_panggilan || null,
      tempat_lahir: form.tempat_lahir || null,
      tanggal_lahir: form.tanggal_lahir || null,
      alamat: form.alamat || null,
      no_hp: form.no_hp || null,
      pekerjaan: form.pekerjaan || null,
      status_kk: form.status_kk || null,
      kode_keluarga: form.kode_keluarga || null,
      kepala_keluarga_id: form.kepala_keluarga_id || null,
      // Selalu dikirim: kosong atau tak cocok dengan kategori = null, bukan opsi pertama.
      jenjang: (JENJANG_PER_KATEGORI[form.kategori_usia] ?? []).includes(form.jenjang) ? form.jenjang : null,
      keterangan_tidak_aktif: form.keterangan_tidak_aktif || null,
    });
    try {
      await api(editId ? `/jamaahs/${editId}` : "/jamaahs", {
        method: editId ? "PUT" : "POST",
        body,
      });
      // Yang diingat cuma dari penambahan: mengedit jamaah lama bisa dari kelompok
      // mana saja, dan itu tidak boleh menggeser bawaan untuk data berikutnya.
      if (!editId) {
        localStorage.setItem(
          TERAKHIR,
          JSON.stringify({ kelompok_id: form.kelompok_id, kategori_usia: form.kategori_usia })
        );
      }

      if (lanjut) {
        setTersimpan(`"${form.nama_lengkap}" tersimpan.`);
        setForm({ ...bawaanBaru(), kelompok_id: form.kelompok_id, kategori_usia: form.kategori_usia });
        namaRef.current?.focus();
      } else {
        setForm(null);
      }
      reload();
      setVersiKepala((v) => v + 1); // KK baru harus langsung bisa dipilih tanpa refresh halaman
    } catch (err) {
      setError(err instanceof Error ? err.message : "Gagal menyimpan");
    }
  }

  async function hapus(j: Jamaah) {
    if (!(await tanya({ pesan: `Hapus jamaah "${j.nama_lengkap}"?`, keterangan: "Foto wajah dan riwayat absensinya ikut terhapus.", bahaya: true }))) return;
    try {
      await api(`/jamaahs/${j.id}`, { method: "DELETE" });
      reload();
      setVersiKepala((v) => v + 1);
    } catch (err) {
      setError(err instanceof Error ? err.message : "Gagal menghapus");
    }
  }

  const input = "w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none";
  const label = "mb-1 block text-xs font-medium text-gray-600";

  return (
    <div className="space-y-4">
      <div className="flex items-center justify-between">
        <h2 className="text-xl font-bold text-gray-900">Data Jamaah</h2>
        <div className="flex gap-2">
          <Link
            href="/jamaah/impor"
            className="rounded-lg border border-gray-300 px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50"
          >Impor CSV</Link>
          {/* Hanya di Per Orang: tampilan Per Keluarga punya saringan sendiri, dan tombol
              yang mengunduh sesuatu yang berbeda dengan layar lebih buruk daripada tidak ada. */}
          {mode === "orang" && (
            <button
              onClick={unduhExcel}
              disabled={mengunduh}
              className="rounded-lg border border-gray-300 px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50 disabled:opacity-50"
            >{mengunduh ? "Menyiapkan..." : `Unduh Excel (${total})`}</button>
          )}
          <button
            onClick={() => buka()}
            className="rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-700"
          >+ Tambah Jamaah</button>
        </div>
      </div>

      {error && <p className="rounded bg-red-50 p-2 text-sm text-red-700">{error}</p>}

      <div className="inline-flex rounded-lg border border-gray-300 p-0.5">
        {([["orang", "Per Orang"], ["keluarga", "Per Keluarga"]] as [Mode, string][]).map(([v, l]) => (
          <button key={v} onClick={() => ubahMode(v)} aria-pressed={mode === v}
            className={`rounded-md px-3 py-1.5 text-sm ${mode === v
              ? "bg-emerald-600 font-semibold text-white"
              : "text-gray-600 hover:bg-gray-50"}`}>{l}</button>
        ))}
      </div>

      <div className="flex flex-col gap-2 sm:flex-row sm:flex-wrap">
        <input
          placeholder="Cari nama atau kode keluarga..."
          value={search}
          onChange={(e) => setSearch(e.target.value)}
          className="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none sm:w-64"
        />
        <select
          aria-label="Filter kelompok"
          value={filterKelompok}
          onChange={(e) => ubahFilterKelompok(e.target.value)}
          className="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none sm:w-48"
        >
          <option value="">Semua Kelompok</option>
          {kelompoks.map((k) => (
            <option key={k.id} value={k.id}>{k.nama}{k.desa ? ` — ${k.desa.nama}` : ""}</option>
          ))}
        </select>
        {mode === "orang" && (
          <select
            aria-label="Filter kategori usia"
            value={filterKategori}
            onChange={(e) => ubahFilterKategori(e.target.value)}
            className="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none sm:w-48"
          >
            <option value="">Semua Kategori</option>
            {Object.entries(KATEGORI_USIA).map(([v, l]) => (
              <option key={v} value={v}>{l}</option>
            ))}
          </select>
        )}
        {mode === "orang" && (
          <select
            aria-label="Filter jenjang"
            value={filterJenjang}
            onChange={(e) => { setFilterJenjang(e.target.value); setPage(1); }}
            className="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none sm:w-48"
          >
            <option value="">Semua Jenjang</option>
            {(filterKategori ? (JENJANG_PER_KATEGORI[filterKategori] ?? []) : Object.keys(JENJANG)).map((v) => (
              <option key={v} value={v}>{JENJANG[v]}</option>
            ))}
          </select>
        )}
        {mode === "orang" && (
          <div className="grid grid-cols-2 gap-2 sm:flex">
            <select
              aria-label="Filter jenis kelamin"
              value={filterJk}
              onChange={(e) => { setFilterJk(e.target.value); setPage(1); }}
              className="rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none sm:w-40"
            >
              <option value="">Laki & Perempuan</option>
              <option value="L">Laki-laki</option>
              <option value="P">Perempuan</option>
            </select>
            <select
              aria-label="Filter status aktif"
              value={filterAktif}
              onChange={(e) => { setFilterAktif(e.target.value); setPage(1); }}
              className="rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none sm:w-36"
            >
              <option value="">Semua Status</option>
              <option value="1">Aktif</option>
              <option value="0">Tidak Aktif</option>
            </select>
          </div>
        )}
        {mode === "orang" && (
          <div className="flex gap-2">
            {([
              ["Pengurus 4S", hanya4s, setHanya4s],
              ["Mubaligh", hanyaMubaligh, setHanyaMubaligh],
            ] as const).map(([label, nyala, ubah]) => (
              <button
                key={label}
                onClick={() => { ubah(!nyala); setPage(1); }}
                aria-pressed={nyala}
                className={`rounded-lg border px-3 py-2 text-sm ${nyala
                  ? "border-emerald-500 bg-emerald-50 font-semibold text-emerald-900"
                  : "border-gray-300 text-gray-700 hover:bg-gray-50"}`}>
                {label}
              </button>
            ))}
          </div>
        )}
        {mode === "keluarga" && (
          <button
            onClick={() => { setTanpaKeluarga(!tanpaKeluarga); setPage(1); }}
            aria-pressed={tanpaKeluarga}
            className={`rounded-lg border px-3 py-2 text-sm ${tanpaKeluarga
              ? "border-amber-500 bg-amber-50 font-semibold text-amber-900"
              : "border-gray-300 text-gray-700 hover:bg-gray-50"}`}>
            Belum masuk keluarga ({belumMasuk})
          </button>
        )}
      </div>

      {keluarga && (
        <div className="flex items-center gap-2 rounded-lg bg-emerald-50 px-3 py-2 text-sm text-emerald-800">
          <span>Menampilkan satu keluarga: <strong>{keluarga.nama}</strong></span>
          <button onClick={() => { setKeluarga(null); setPage(1); }}
            className="ml-auto font-semibold hover:underline">Tampilkan semua</button>
        </div>
      )}

      {mode === "keluarga" && tanpaKeluarga && (
        filterKelompok ? (
          <div className="rounded-lg border border-emerald-200 bg-emerald-50 p-3">
            <p className="text-sm font-medium text-emerald-900">
              {pilihan.length === 0
                ? "Centang beberapa orang, lalu sambungkan sekaligus ke satu kepala keluarga."
                : `${pilihan.length} orang dipilih`}
            </p>
            {pilihan.length > 0 && (
              <div className="mt-2 flex flex-wrap items-end gap-2">
                <select aria-label="Kepala keluarga tujuan" value={kepalaTujuan}
                  onChange={(e) => setKepalaTujuan(e.target.value)}
                  className="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm sm:w-64">
                  <option value="">Pilih kepala keluarga...</option>
                  {kepalaKeluargas.map((r) => (
                    <option key={r.id} value={r.id}>{r.nama_lengkap}</option>
                  ))}
                </select>
                <select aria-label="Status KK borongan" value={statusBorongan}
                  onChange={(e) => setStatusBorongan(e.target.value)}
                  className="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm sm:w-48">
                  <option value="">Status KK: biarkan</option>
                  {Object.entries(STATUS_KK).filter(([v]) => v !== "kepala_keluarga").map(([v, l]) => (
                    <option key={v} value={v}>{l}</option>
                  ))}
                </select>
                <button onClick={sambungkan} disabled={!kepalaTujuan}
                  className="rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-700 disabled:bg-gray-300">
                  Sambungkan
                </button>
                <button onClick={() => setPilihan([])}
                  className="rounded-lg border border-gray-300 px-3 py-2 text-sm text-gray-700 hover:bg-white">Batal</button>
              </div>
            )}
          </div>
        ) : (
          // Dibatasi satu kelompok: kepala keluarga tujuannya diambil per kelompok, dan
          // menyambungkan orang dari beberapa kelompok sekaligus hampir selalu salah pilih.
          <p className="rounded-lg bg-gray-50 p-3 text-sm text-gray-600">
            Pilih satu kelompok dulu untuk menyambungkan beberapa orang sekaligus.
          </p>
        )
      )}

      {mode === "orang" && (
        <div className="rounded-lg border border-emerald-200 bg-emerald-50 p-3">
          <p className="text-sm font-medium text-emerald-900">
            {pilihan.length === 0
              ? "Centang beberapa santri, lalu atur jenjangnya sekaligus."
              : `${pilihan.length} orang dipilih`}
          </p>
          <div className="mt-2 flex flex-wrap items-center gap-2">
            <button onClick={() => setPilihan([...new Set([...pilihan, ...rows.map((r) => r.id)])])}
              className="rounded-lg border border-gray-300 px-3 py-2 text-sm text-gray-700 hover:bg-white">
              Pilih semua di halaman
            </button>
            {pilihan.length > 0 && (
              <>
                <select aria-label="Jenjang tujuan" value={jenjangMassal}
                  onChange={(e) => setJenjangMassal(e.target.value)}
                  className="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm sm:w-56">
                  {/* Bawaan kosong = belum memilih, bukan "kosongkan": sekali klik tak boleh menghapus jenjang semua yang dicentang. */}
                  <option value="" disabled>Pilih jenjang tujuan</option>
                  <option value={KOSONGKAN}>— Kosongkan jenjang —</option>
                  {Object.entries(JENJANG).map(([v, l]) => (
                    <option key={v} value={v}>{l}</option>
                  ))}
                </select>
                <button onClick={aturJenjang} disabled={!jenjangMassal}
                  className="h-11 rounded-lg bg-emerald-700 px-4 text-sm font-semibold text-white hover:bg-emerald-800 disabled:cursor-not-allowed disabled:opacity-50">
                  Atur jenjang
                </button>
                <button onClick={() => setPilihan([])}
                  className="rounded-lg border border-gray-300 px-3 py-2 text-sm text-gray-700 hover:bg-white">Batal</button>
              </>
            )}
          </div>
        </div>
      )}

      {tersimpan && (
        <p className="rounded bg-emerald-50 p-2 text-sm text-emerald-800">{tersimpan}</p>
      )}

      {mode === "keluarga" && (
        <div className="space-y-3">
          {loading && (
            <p className="rounded-xl border border-gray-200 bg-white p-6 text-center text-gray-400">Memuat...</p>
          )}
          {!loading && keluargas.length === 0 && (
            <p className="rounded-xl border border-gray-200 bg-white p-6 text-center text-gray-400">
              {tanpaKeluarga ? "Semua jamaah sudah masuk keluarga" : "Belum ada data"}
            </p>
          )}
          {keluargas.map((k) => {
            // Yang sudah beres tidak perlu dibuka; yang bermasalah justru itu pekerjaannya.
            const terbuka = lipatan[k.kunci] ?? k.masalah.length > 0;

            return (
            <div key={k.kunci} className="rounded-xl border border-gray-200 bg-white p-4">
              <div className="flex min-w-0 items-start gap-2">
                {tanpaKeluarga && filterKelompok && k.anggota.length === 1 && (
                  <input type="checkbox" className="mt-1"
                    aria-label={`Pilih ${k.anggota[0].nama_lengkap}`}
                    checked={pilihan.includes(k.anggota[0].id)}
                    onChange={() => pilih(k.anggota[0].id)} />
                )}
                <button type="button" aria-expanded={terbuka}
                  onClick={() => setLipatan({ ...lipatan, [k.kunci]: !terbuka })}
                  className="flex min-w-0 flex-1 items-start gap-2 text-left">
                  <span className={`mt-1 shrink-0 text-xs text-gray-400 transition-transform ${terbuka ? "rotate-90" : ""}`}>▶</span>
                  <span className="min-w-0">
                    <span className="block font-medium text-gray-900">
                      {/* Dinamai menurut kepala keluarganya; anggota[0] cuma yang paling awal
                          menurut abjad, dan itu sering anaknya. */}
                      {namaKeluarga(k)}
                    </span>
                    <span className="block text-xs text-gray-400">{ringkasKeluarga(k)}</span>
                  </span>
                </button>
              </div>

              {k.masalah.map((m) => (
                <p key={m} className="mt-2 rounded bg-amber-50 px-2 py-1 text-xs text-amber-900">{m}</p>
              ))}

              {terbuka && (
              <>
              <div className="mt-3">
                <button onClick={() => tambahAnggota(k)}
                  className="rounded-lg border border-emerald-600 px-3 py-1.5 text-xs font-semibold text-emerald-700 hover:bg-emerald-50">
                  + Tambah anggota
                </button>
              </div>

              <ul className="mt-3 divide-y divide-gray-100 border-t border-gray-100">
                {anggotaTerurut(k).map((j) => (
                  <li key={j.id} className="flex flex-wrap items-center gap-x-3 gap-y-1 py-2 text-sm">
                    <span className="font-medium text-gray-900">{j.nama_lengkap}</span>
                    <span className={`rounded px-2 py-0.5 text-xs ${j.status_kk
                      ? "bg-gray-100 text-gray-600"
                      : "bg-amber-50 text-amber-800"}`}>
                      {j.status_kk ? STATUS_KK[j.status_kk] : "status KK belum diisi"}
                    </span>
                    <span className="text-xs text-gray-400">
                      {j.jenis_kelamin} · {j.usia ?? "-"} th · {KATEGORI_USIA[j.kategori_usia]}
                    </span>
                    <span className="ml-auto flex gap-3 text-xs">
                      <Link href={`/jamaah/${j.id}/wajah`} className="font-semibold text-emerald-600 hover:text-emerald-800">Wajah</Link>
                      <button onClick={() => buka(j)} className="text-gray-400 hover:text-gray-700">Edit</button>
                      <button onClick={() => hapus(j)} className="text-red-400 hover:text-red-700">Hapus</button>
                    </span>
                  </li>
                ))}
              </ul>
              </>
              )}
            </div>
            );
          })}
        </div>
      )}

      {mode === "orang" && (
      <>
      <div className="space-y-2 sm:hidden">
        {loading && (
          <p className="rounded-xl border border-gray-200 bg-white p-6 text-center text-gray-400">Memuat...</p>
        )}
        {!loading && rows.length === 0 && (
          <p className="rounded-xl border border-gray-200 bg-white p-6 text-center text-gray-400">Belum ada data</p>
        )}
        {rows.map((j, i) => (
          <div key={j.id} className="rounded-xl border border-gray-200 bg-white p-3">
            <div className="flex items-start justify-between gap-2">
              <input type="checkbox" aria-label={`Pilih ${j.nama_lengkap}`}
                className="mt-1 h-5 w-5 shrink-0 accent-emerald-600"
                checked={pilihan.includes(j.id)} onChange={() => pilih(j.id)} />
              <div className="min-w-0 flex-1">
                <p className="break-words font-medium text-gray-900">
                  {(page - 1) * PER_PAGE + i + 1}. {j.nama_lengkap}
                </p>
                <p className="text-xs text-gray-500">
                  {j.jenis_kelamin} · {j.usia ?? "-"} th · {KATEGORI_USIA[j.kategori_usia]}
                </p>
                <p className="text-xs text-gray-500">
                  Jenjang: {j.jenjang ? JENJANG[j.jenjang] ?? j.jenjang : "—"}
                </p>
                <p className="text-xs text-gray-400">
                  {j.kelompok?.nama}
                  {j.kelompok?.desa && ` — ${j.kelompok.desa.nama}`}
                </p>
              </div>
              {j.aktif ? (
                <span className="shrink-0 rounded bg-emerald-50 px-2 py-0.5 text-xs text-emerald-700">Aktif</span>
              ) : (
                <span className="shrink-0 rounded bg-gray-100 px-2 py-0.5 text-xs text-gray-500" title={j.keterangan_tidak_aktif ?? ""}>Tidak Aktif</span>
              )}
            </div>
            <div className="mt-2 flex items-center justify-between border-t border-gray-100 pt-2 text-xs">
              <span className="text-gray-400">Foto: {j.photos_count ?? 0}</span>
              <div className="flex gap-3">
                <button onClick={() => lihatKeluarga(j)} className="text-gray-400 hover:text-gray-700">Keluarga</button>
                <Link href={`/jamaah/${j.id}/wajah`} className="font-semibold text-emerald-600 hover:text-emerald-800">Wajah</Link>
                <button onClick={() => buka(j)} className="text-gray-400 hover:text-gray-700">Edit</button>
                <button onClick={() => hapus(j)} className="text-red-400 hover:text-red-700">Hapus</button>
              </div>
            </div>
          </div>
        ))}
      </div>

      <div className="hidden overflow-x-auto rounded-xl border border-gray-200 bg-white sm:block">
        <table className="w-full text-sm">
          <thead className="bg-gray-50 text-left text-xs text-gray-500">
            <tr>
              <th className="p-3"></th>
              <th className="p-3">No</th>
              <th className="p-3">Nama</th>
              <th className="p-3">L/P</th>
              <th className="p-3">Usia</th>
              <th className="p-3">Kategori</th>
              <th className="p-3">Jenjang</th>
              <th className="p-3">Kelompok</th>
              <th className="p-3">Foto</th>
              <th className="p-3">Status</th>
              <th className="p-3"></th>
            </tr>
          </thead>
          <tbody className="divide-y divide-gray-100">
            {rows.map((j, i) => (
              <tr key={j.id}>
                <td className="p-3">
                  <input type="checkbox" aria-label={`Pilih ${j.nama_lengkap}`}
                    className="h-4 w-4 accent-emerald-600"
                    checked={pilihan.includes(j.id)} onChange={() => pilih(j.id)} />
                </td>
                <td className="p-3 text-gray-400">{(page - 1) * PER_PAGE + i + 1}</td>
                <td className="p-3 font-medium text-gray-900">{j.nama_lengkap}</td>
                <td className="p-3">{j.jenis_kelamin}</td>
                <td className="p-3">{j.usia ?? "-"}</td>
                <td className="p-3">{KATEGORI_USIA[j.kategori_usia]}</td>
                <td className="p-3">{j.jenjang ? JENJANG[j.jenjang] ?? j.jenjang : "—"}</td>
                <td className="p-3">
                  {j.kelompok?.nama}
                  {j.kelompok?.desa && <span className="text-gray-400"> — {j.kelompok.desa.nama}</span>}
                </td>
                <td className="p-3">{j.photos_count ?? 0}</td>
                <td className="p-3">
                  {j.aktif ? (
                    <span className="rounded bg-emerald-50 px-2 py-0.5 text-xs text-emerald-700">Aktif</span>
                  ) : (
                    <span className="rounded bg-gray-100 px-2 py-0.5 text-xs text-gray-500" title={j.keterangan_tidak_aktif ?? ""}>Tidak Aktif</span>
                  )}
                </td>
                <td className="p-3 text-right">
                  <button onClick={() => lihatKeluarga(j)} className="mr-2 text-xs text-gray-400 hover:text-gray-700">Keluarga</button>
                  <Link href={`/jamaah/${j.id}/wajah`} className="mr-2 text-xs font-semibold text-emerald-600 hover:text-emerald-800">Wajah</Link>
                  <button onClick={() => buka(j)} className="mr-2 text-xs text-gray-400 hover:text-gray-700">Edit</button>
                  <button onClick={() => hapus(j)} className="text-xs text-red-400 hover:text-red-700">Hapus</button>
                </td>
              </tr>
            ))}
            {!loading && rows.length === 0 && (
              <tr><td colSpan={11} className="p-6 text-center text-gray-400">Belum ada data</td></tr>
            )}
            {loading && (
              <tr><td colSpan={11} className="p-6 text-center text-gray-400">Memuat...</td></tr>
            )}
          </tbody>
        </table>
      </div>
      </>
      )}

      {total > 0 && (
        <div className="flex items-center justify-between text-sm text-gray-500">
          <span>
            Menampilkan {(page - 1) * PER_PAGE + 1}–{Math.min(page * PER_PAGE, total)} dari {total}{" "}
            {mode === "keluarga" ? "keluarga" : "jamaah"}
          </span>
          <Pagination page={page} lastPage={lastPage} onChange={setPage} />
        </div>
      )}

      {form && (
        <div className="fixed inset-0 z-10 flex items-start justify-center overflow-y-auto bg-black/30 p-4">
          <form onSubmit={simpan} className="my-8 w-full max-w-2xl space-y-4 rounded-xl bg-white p-6 shadow-xl">
            <h3 className="text-lg font-bold text-gray-900">{editId ? "Edit" : "Tambah"} Jamaah</h3>

            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
              <div className="sm:col-span-2">
                <label className={label} htmlFor="f-nama_lengkap">Nama Lengkap *</label>
                <input id="f-nama_lengkap" ref={namaRef} required className={input} value={form.nama_lengkap}
                  onChange={(e) => setForm({ ...form, nama_lengkap: e.target.value })} />
              </div>
              <div>
                <label className={label} htmlFor="f-nama_panggilan">Nama Panggilan</label>
                <input id="f-nama_panggilan" className={input} value={form.nama_panggilan}
                  onChange={(e) => setForm({ ...form, nama_panggilan: e.target.value })} />
              </div>
              <div>
                <label className={label} htmlFor="f-jenis_kelamin">Jenis Kelamin *</label>
                <select id="f-jenis_kelamin" className={input} value={form.jenis_kelamin}
                  onChange={(e) => setForm({ ...form, jenis_kelamin: e.target.value })}>
                  <option value="L">Laki-laki</option>
                  <option value="P">Perempuan</option>
                </select>
              </div>
              <div>
                <label className={label} htmlFor="f-tempat_lahir">Tempat Lahir</label>
                <input id="f-tempat_lahir" className={input} value={form.tempat_lahir}
                  onChange={(e) => setForm({ ...form, tempat_lahir: e.target.value })} />
              </div>
              <div>
                <label className={label} htmlFor="f-tanggal_lahir">Tanggal Lahir</label>
                <input id="f-tanggal_lahir" type="date" className={input} value={form.tanggal_lahir}
                  onChange={(e) => setForm({ ...form, tanggal_lahir: e.target.value })} />
              </div>
              <div className="sm:col-span-2">
                <label className={label} htmlFor="f-alamat">Alamat</label>
                <textarea id="f-alamat" className={input} rows={2} value={form.alamat}
                  onChange={(e) => setForm({ ...form, alamat: e.target.value })} />
              </div>
              <div>
                <label className={label} htmlFor="f-no_hp">No. HP</label>
                <input id="f-no_hp" className={input} value={form.no_hp}
                  onChange={(e) => setForm({ ...form, no_hp: e.target.value })} />
              </div>
              <div>
                <label className={label} htmlFor="f-kelompok_id">Kelompok *</label>
                <select id="f-kelompok_id" required className={input} value={form.kelompok_id}
                  onChange={(e) => setForm({ ...form, kelompok_id: Number(e.target.value) })}>
                  {kelompoks.map((k) => (
                    <option key={k.id} value={k.id}>{k.nama}{k.desa ? ` — ${k.desa.nama}` : ""}</option>
                  ))}
                </select>
              </div>
              <div>
                <label className={label} htmlFor="f-kategori_usia">Kategori Usia *</label>
                <select id="f-kategori_usia" className={input} value={form.kategori_usia}
                  onChange={(e) => {
                    const k = e.target.value;
                    const cocok = (JENJANG_PER_KATEGORI[k] ?? []).includes(form.jenjang);
                    setForm({ ...form, kategori_usia: k, jenjang: cocok ? form.jenjang : "" });
                  }}>
                  {Object.entries(KATEGORI_USIA).map(([v, l]) => (
                    <option key={v} value={v}>{l}</option>
                  ))}
                </select>
              </div>
              <div>
                <label className={label} htmlFor="f-jenjang">Jenjang</label>
                <select id="f-jenjang" className={input} value={form.jenjang}
                  disabled={!JENJANG_PER_KATEGORI[form.kategori_usia]}
                  onChange={(e) => setForm({ ...form, jenjang: e.target.value })}>
                  <option value="">— Tanpa jenjang —</option>
                  {(JENJANG_PER_KATEGORI[form.kategori_usia] ?? []).map((v) => (
                    <option key={v} value={v}>{JENJANG[v]}</option>
                  ))}
                </select>
              </div>
              <div>
                <label className={label} htmlFor="f-pekerjaan">Pekerjaan</label>
                <input id="f-pekerjaan" className={input} value={form.pekerjaan}
                  onChange={(e) => setForm({ ...form, pekerjaan: e.target.value })} />
              </div>
              <div>
                <label className={label} htmlFor="f-status_kk">Status KK</label>
                <select id="f-status_kk" className={input} value={form.status_kk}
                  onChange={(e) => setForm({
                    ...form,
                    status_kk: e.target.value,
                    kepala_keluarga_id: e.target.value === "kepala_keluarga" ? "" : form.kepala_keluarga_id,
                  })}>
                  <option value="">-</option>
                  {Object.entries(STATUS_KK).map(([v, l]) => (
                    <option key={v} value={v}>{l}</option>
                  ))}
                </select>
              </div>
              {/* Kode keluarga tidak diisi lewat form. Milik jalur impor saja: dua kelompok
                  yang kebetulan mengetik kode sama akan menempelkan dua keluarga berbeda
                  jadi satu. Nilainya tetap ikut terkirim apa adanya lewat form.kode_keluarga
                  supaya keluarga hasil impor tidak kehilangan kodenya waktu diedit. */}
              <div>
                <label className={label} htmlFor="f-kepala_keluarga_id">Kepala Keluarga</label>
                <select id="f-kepala_keluarga_id" className={input} value={form.kepala_keluarga_id}
                  disabled={form.status_kk === "kepala_keluarga"}
                  onChange={(e) => setForm({ ...form, kepala_keluarga_id: e.target.value ? Number(e.target.value) : "" })}>
                  <option value="">- (bukan anggota keluarga siapa pun)</option>
                  {/* Daftarnya disaring per kelompok, jadi kepala keluarga di kelompok lain
                      harus tetap dipertahankan — kalau tidak, mengedit jamaah seperti itu
                      diam-diam melepas rujukannya. */}
                  {kepalaAsal && !kepalaKeluargas.some((r) => r.id === kepalaAsal.id) && (
                    <option value={kepalaAsal.id}>{kepalaAsal.nama_lengkap} — kelompok lain</option>
                  )}
                  {kepalaKeluargas.filter((r) => r.id !== editId).map((r) => (
                    <option key={r.id} value={r.id}>
                      {r.nama_lengkap}{r.kelompok?.nama ? ` — ${r.kelompok.nama}` : ""}
                    </option>
                  ))}
                </select>
                {form.status_kk === "kepala_keluarga" ? (
                  <p className="mt-1 text-xs text-gray-400">Kepala keluarga tidak bisa jadi anggota keluarga lain</p>
                ) : (
                  <p className="mt-1 text-xs text-gray-400">Yang tampil kepala keluarga di kelompok yang dipilih di atas</p>
                )}
              </div>
              <div className="sm:col-span-2 flex flex-wrap gap-6">
                <label className="flex items-center gap-2 text-sm text-gray-700">
                  <input type="checkbox" checked={form.status_mubaligh}
                    onChange={(e) => setForm({ ...form, status_mubaligh: e.target.checked })} />
                  Mubaligh
                </label>
                <label className="flex items-center gap-2 text-sm text-gray-700">
                  <input type="checkbox" checked={form.pengurus_4s}
                    onChange={(e) => setForm({ ...form, pengurus_4s: e.target.checked })} />
                  Pengurus 4S
                </label>
                <label className="flex items-center gap-2 text-sm text-gray-700">
                  <input type="checkbox" checked={form.aktif}
                    onChange={(e) => setForm({ ...form, aktif: e.target.checked })} />
                  Aktif
                </label>
              </div>
              {!form.aktif && (
                <div className="sm:col-span-2">
                  <label className={label} htmlFor="f-keterangan_tidak_aktif">Keterangan Tidak Aktif</label>
                  <input id="f-keterangan_tidak_aktif" className={input} value={form.keterangan_tidak_aktif}
                    onChange={(e) => setForm({ ...form, keterangan_tidak_aktif: e.target.value })} />
                </div>
              )}
            </div>

            <div className="flex flex-wrap items-center justify-end gap-2">
              {tersimpan && <span className="mr-auto text-sm text-emerald-700">{tersimpan}</span>}
              <button type="button" onClick={() => setForm(null)}
                className="rounded-lg border border-gray-300 px-4 py-2 text-sm text-gray-700 hover:bg-gray-50">Batal</button>
              {/* Mendata satu kelompok berarti puluhan kali buka-tutup modal kalau form
                  selalu ditutup. Kelompok dan kategorinya ditahan, namanya dikosongkan. */}
              {!editId && (
                <button type="button" onClick={(e) => {
                  // type=button melewati validasi bawaan form, jadi dipanggil sendiri —
                  // tanpa ini nama yang kosong baru ditolak setelah sampai server.
                  if (e.currentTarget.form?.reportValidity() === false) return;
                  simpan(e, true);
                }}
                  className="rounded-lg border border-emerald-600 px-4 py-2 text-sm font-semibold text-emerald-700 hover:bg-emerald-50">Simpan &amp; Tambah Lagi</button>
              )}
              <button type="submit"
                className="rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-700">Simpan</button>
            </div>
          </form>
        </div>
      )}
    </div>
  );
}

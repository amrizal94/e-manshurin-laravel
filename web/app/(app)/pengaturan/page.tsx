"use client";

import { useEffect, useState } from "react";
import { api } from "@/lib/api";
import { buangKalimat, isiTemplate, segarkanSuara, ucapkan } from "@/lib/suara";
import { bolehUbahPengaturan, useRoleGuard } from "@/lib/useRoleGuard";

const JAM_BERIKUTNYA = "{jam_berikutnya}";

/** Nilai contoh untuk tombol coba dengar — dibaca, bukan disimpan. */
const CONTOH = {
  doa: "Alhamdulillah, Jazakallahu Khoiro",
  sapaan: "Mas",
  nama: "Fauzan",
  jam_berikutnya: "19.30",
};

const KARTU = [
  {
    key: "wa_reply_template",
    judul: "Balasan WA Izin",
    placeholder: ["{nama}", "{keterangan}", "{kegiatan}"],
    suara: false,
    catatan: "",
  },
  {
    key: "suara_absen",
    judul: "Suara Setelah Absen",
    placeholder: ["{doa}", "{sapaan}", "{nama}"],
    suara: true,
    catatan:
      "{doa} berisi Jazakallahu/Jazakillahu Khoiro sesuai jenis kelamin, {sapaan} berisi Dek, Mas, Mbak, Pak, atau Bu sesuai umur.",
  },
  {
    key: "koordinat",
    judul: "Koordinat Masjid",
    placeholder: [],
    suara: false,
    catatan:
      "Dipakai kiosk menghitung jadwal sholat di perangkatnya sendiri, tanpa internet. Isi lintang,bujur — ambil dari Google Maps: klik kanan titik masjid, angka yang muncul paling atas. Selisih beberapa kilometer tidak mengubah menitnya.",
  },
  {
    key: "suara_idle",
    judul: "Suara di Luar Jam Kegiatan",
    placeholder: ["{sapaan}", "{nama}", JAM_BERIKUTNYA],
    suara: true,
    catatan:
      "Kalimat yang memuat {jam_berikutnya} tidak dibacakan kalau hari itu sudah tidak ada jadwal lagi.",
  },
  {
    key: "suara_sudah_absen",
    judul: "Suara Kalau Sudah Absen",
    placeholder: ["{sapaan}", "{nama}"],
    suara: true,
    catatan:
      "Dibacakan saat orang yang sama memindai lagi padahal absennya sudah tercatat. Bawaannya tanpa nama supaya cukup satu berkas rekaman; kalau diberi {sapaan} atau {nama}, kalimat itu dibacakan suara bawaan perangkat sampai berkasnya dibangun.",
  },
  {
    key: "suara_tak_dikenal",
    judul: "Suara Kalau Wajah Belum Dikenali",
    placeholder: [],
    suara: true,
    catatan:
      "Tanpa nama, dan sebaiknya tetap begitu: pengenalan wajah kadang gagal, jadi kalimatnya lebih baik menyebut batas sistemnya daripada menyatakan orangnya tidak terdaftar. Tidak dibacakan di luar jam kegiatan — yang lewat di depan kamera saat itu orang berjalan, bukan orang mau absen.",
  },
  {
    key: "suara_gagal",
    judul: "Suara Kalau Gagal",
    placeholder: [],
    suara: true,
    catatan: "Dibacakan kalau wajah tidak terdeteksi atau layanan wajahnya sedang mati.",
  },
] as const;

const BOT_WA = [
  { key: "bot_wa_aktif", judul: "Bot percakapan", tipe: "checkbox" },
  { key: "pengingat_aktif", judul: "Pengingat terjadwal", tipe: "checkbox" },
  { key: "pengingat_tanggal", judul: "Tanggal pengingat", tipe: "text", catatan: "Tanggal 1–28, dipisah koma. Tanggal terbesar memakai teks terakhir." },
  { key: "pengingat_jam", judul: "Jam pengingat (waktu lokal)", tipe: "time" },
  { key: "batas_lapor_tgl", judul: "Tanggal batas lapor", tipe: "number" },
  { key: "pengingat_teks", judul: "Teks pengingat", tipe: "textarea" },
  { key: "pengingat_teks_akhir", judul: "Teks pengingat terakhir", tipe: "textarea" },
  { key: "pengingat_nomor_uji", judul: "Nomor WA uji", tipe: "tel", catatan: "Kosongkan untuk mengirim ke koordinator. Jika diisi, satu pesan per kelompok dikirim ke nomor uji." },
] as const;

export default function PengaturanPage() {
  useRoleGuard(["super_admin", "admin"], bolehUbahPengaturan);
  const [isi, setIsi] = useState<Record<string, string>>({});
  const [pesan, setPesan] = useState("");
  const [error, setError] = useState("");
  const [menyimpan, setMenyimpan] = useState("");

  useEffect(() => {
    api<Record<string, string>>("/settings")
      .then((res) => setIsi(res.data))
      .catch((err) => setError(err.message));
  }, []);

  // Daftar suara sering masih kosong saat halaman baru dimuat, jadi ditunggu lewat
  // voiceschanged — kalau tidak, coba dengar yang pertama memakai suara asing.
  useEffect(() => {
    if (typeof window === "undefined" || !("speechSynthesis" in window)) return;
    segarkanSuara();
    window.speechSynthesis.addEventListener("voiceschanged", segarkanSuara);
    return () => window.speechSynthesis.removeEventListener("voiceschanged", segarkanSuara);
  }, []);

  async function simpan(key: string) {
    setMenyimpan(key);
    setError("");
    setPesan("");
    try {
      await api(`/settings/${key}`, { method: "PUT", body: JSON.stringify({ value: isi[key] ?? "" }) });
      setPesan("Pengaturan disimpan");
    } catch (err) {
      setError(err instanceof Error ? err.message : "Gagal menyimpan");
    } finally {
      setMenyimpan("");
    }
  }

  function tombolSimpan(key: string) {
    return (
      <button
        onClick={() => simpan(key)}
        disabled={menyimpan === key || isi[key] === undefined}
        className="rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-700 disabled:opacity-50"
      >
        {menyimpan === key ? "Menyimpan..." : "Simpan"}
      </button>
    );
  }

  return (
    <div className="max-w-xl space-y-4">
      <h2 className="text-xl font-bold text-gray-900">Pengaturan</h2>

      {error && <p className="rounded bg-red-50 p-2 text-sm text-red-700">{error}</p>}
      {pesan && <p className="rounded bg-emerald-50 p-2 text-sm text-emerald-700">{pesan}</p>}

      <section aria-labelledby="bot-wa" className="space-y-4 rounded-xl border border-gray-200 bg-white p-4">
        <h3 id="bot-wa" className="text-sm font-semibold text-gray-900">Bot laporan WA</h3>
        {BOT_WA.map((setelan) => {
          const { key, judul, tipe } = setelan;
          const ubah = (value: string) => setIsi((s) => ({ ...s, [key]: value }));
          const input = {
            id: key,
            value: isi[key] ?? "",
            onChange: (e: React.ChangeEvent<HTMLInputElement | HTMLTextAreaElement>) => ubah(e.target.value),
            className: "w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none",
          };

          return (
            <div key={key} className="space-y-2 border-t border-gray-100 pt-3">
              {tipe === "checkbox" ? (
                <label className="flex items-center gap-2 text-sm font-medium text-gray-900">
                  <input type="checkbox" role="switch" checked={isi[key] === "1"} disabled={isi[key] === undefined}
                    onChange={(e) => ubah(e.target.checked ? "1" : "0")} />
                  {judul}
                </label>
              ) : (
                <>
                  <label htmlFor={key} className="block text-sm font-medium text-gray-900">{judul}</label>
                  {"catatan" in setelan && <p className="text-xs text-gray-500">{setelan.catatan}</p>}
                  {tipe === "textarea" ? (
                    <>
                      <p className="text-xs text-gray-500">
                        Wajib memuat <code>{"{kelompok}"}</code> dan <code>{"{bulan}"}</code>. Tanggal batas lapor tersedia sebagai <code>{"{batas}"}</code>.
                      </p>
                      <textarea {...input} rows={3} maxLength={500} />
                    </>
                  ) : (
                    <input {...input} type={tipe} min={tipe === "number" ? 1 : undefined} max={tipe === "number" ? 28 : undefined} />
                  )}
                </>
              )}
              {tombolSimpan(key)}
            </div>
          );
        })}
      </section>

      {KARTU.map((kartu) => (
        <div key={kartu.key} className="space-y-3 rounded-xl border border-gray-200 bg-white p-4">
          <h3 className="text-sm font-semibold text-gray-900">{kartu.judul}</h3>

          <p className="text-xs text-gray-500">
            Placeholder tersedia:{" "}
            {kartu.placeholder.map((p, i) => (
              <span key={p}>
                {i > 0 && ", "}
                <code>{p}</code>
              </span>
            ))}
          </p>
          {kartu.catatan && <p className="text-xs text-gray-500">{kartu.catatan}</p>}

          <textarea
            rows={3}
            aria-label={kartu.judul}
            value={isi[kartu.key] ?? ""}
            onChange={(e) => setIsi((s) => ({ ...s, [kartu.key]: e.target.value }))}
            className="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none"
          />

          <div className="flex flex-wrap gap-2">
            {tombolSimpan(kartu.key)}

            {/* Teks ini tidak pernah dibaca mata, cuma didengar: koma yang kurang atau
                istilah yang dilafalkan aneh hanya ketahuan dengan mendengarkannya. */}
            {kartu.suara && (
              <button
                onClick={() => ucapkan(isiTemplate(isi[kartu.key] ?? "", CONTOH))}
                className="rounded-lg border border-emerald-600 px-4 py-2 text-sm font-semibold text-emerald-700 hover:bg-emerald-50"
              >
                🔊 Coba Dengar
              </button>
            )}

            {kartu.key === "suara_idle" && (
              <button
                onClick={() =>
                  ucapkan(isiTemplate(buangKalimat(isi[kartu.key] ?? "", JAM_BERIKUTNYA), CONTOH))
                }
                className="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium text-gray-600 hover:bg-gray-50"
              >
                Coba tanpa jadwal berikutnya
              </button>
            )}
          </div>
        </div>
      ))}
    </div>
  );
}

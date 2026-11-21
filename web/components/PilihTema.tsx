"use client";

import { useEffect, useState } from "react";
import { bacaTema, simpanTema, terapkanTema, type Tema } from "@/lib/tema";

const PILIHAN: { nilai: Tema; label: string }[] = [
  { nilai: "terang", label: "Terang" },
  { nilai: "gelap", label: "Gelap" },
  { nilai: "sistem", label: "Ikut HP" },
];

export default function PilihTema() {
  // Pembaca awal yang malas, bukan useEffect: nilainya dibaca dari sumber yang sama
  // dengan skrip di <head>, jadi tombol yang tersorot sudah benar sejak gambar pertama.
  const [tema, setTema] = useState<Tema>(() =>
    typeof window === "undefined" ? "terang" : bacaTema()
  );

  useEffect(() => {
    if (tema !== "sistem") return;
    // "Ikut HP" harus ikut berubah saat HP-nya ganti mode, tanpa muat ulang halaman.
    const mq = window.matchMedia("(prefers-color-scheme: dark)");
    const ikut = () => terapkanTema("sistem");
    mq.addEventListener("change", ikut);
    return () => mq.removeEventListener("change", ikut);
  }, [tema]);

  return (
    <div className="m-2 flex gap-1 rounded-lg border border-gray-200 p-1 print:hidden">
      {PILIHAN.map((p) => (
        <button
          key={p.nilai}
          type="button"
          onClick={() => {
            setTema(p.nilai);
            simpanTema(p.nilai);
          }}
          aria-pressed={tema === p.nilai}
          // Server tidak tahu pilihan pengguna, jadi sorotan hasil render server boleh
          // beda dengan yang di layar; yang sudah ada di DOM-lah yang benar.
          suppressHydrationWarning
          className={`flex-1 rounded px-2 py-1.5 text-xs font-medium ${
            tema === p.nilai
              ? "bg-emerald-50 text-emerald-700"
              : "text-gray-500 hover:bg-gray-100"
          }`}
        >
          {p.label}
        </button>
      ))}
    </div>
  );
}

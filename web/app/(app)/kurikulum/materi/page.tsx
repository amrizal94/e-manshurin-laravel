"use client";

import { useEffect, useState } from "react";
import { api } from "@/lib/api";

interface Materi { judul: string; keterangan: string; jenis: string; url: string }

export default function MateriPage() {
  const [daftar, setDaftar] = useState<Materi[]>();
  const [galat, setGalat] = useState("");

  useEffect(() => {
    api<Materi[]>("/kurikulum/materi")
      .then(({ data }) => setDaftar(data))
      .catch((err) => setGalat(err.message));
  }, []);

  return (
    <div className="max-w-3xl space-y-4">
      <div>
        <h2 className="text-xl font-bold text-gray-900">Materi &amp; Panduan</h2>
        <p className="mt-1 text-sm text-gray-600">
          Bisa juga lewat WA E-Manshurin: ketik <strong>materi</strong>, atau <strong>raport</strong> untuk panduan nilai raport.
        </p>
      </div>
      {galat ? (
        <p role="alert" className="text-red-600">
          Gagal memuat materi. {galat} <button className="underline" onClick={() => window.location.reload()}>Coba lagi</button>
        </p>
      ) : !daftar ? (
        <p role="status" className="text-gray-500">Memuat materi…</p>
      ) : (
        <ul className="rounded-xl border border-gray-200 bg-white">
          {daftar.map((m) => (
            <li key={m.url} className="flex items-center gap-4 border-t border-gray-200 p-4 first:border-t-0">
              <div className="min-w-0 flex-1">
                <h3 className="font-semibold text-gray-900">{m.judul}</h3>
                <p className="mt-1 text-sm text-gray-600">{m.keterangan}</p>
                <p className="mt-1 text-xs text-gray-500">{m.jenis}</p>
              </div>
              <a
                href={m.url} target="_blank" rel="noopener noreferrer" aria-label={`Buka ${m.judul} (tab baru)`}
                className="inline-flex h-11 shrink-0 items-center rounded-lg bg-emerald-700 px-4 text-sm font-semibold text-white hover:bg-emerald-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-emerald-500 focus-visible:ring-offset-2"
              >
                Buka
              </a>
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}

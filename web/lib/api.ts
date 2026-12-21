export const BASE = process.env.NEXT_PUBLIC_API_URL ?? "http://localhost:8000/api";

export interface ApiResponse<T, M = unknown> {
  success: boolean;
  message: string;
  data: T;
  meta?: M;
}

export class ApiError extends Error {
  constructor(message: string, public status: number, public errors?: Record<string, string[]>) {
    super(message);
  }
}

// Kiosk absen-wajah jalan berjam-jam tanpa reload — 401 di tengah sesi tak boleh langsung
// membuang halaman ke /login (kamera mati mendadak), biarkan halaman itu sendiri yang menampilkan overlay.
function isKioskPath(pathname: string): boolean {
  return /^\/absen-wajah/.test(pathname) || /^\/kegiatan\/\d+\/absen-wajah/.test(pathname);
}

/**
 * Unduh berkas dari endpoint yang butuh token. `<a href>` biasa tidak bisa: tokennya di
 * localStorage, bukan cookie, jadi permintaannya sampai tanpa Authorization.
 */
export async function unduh(path: string, namaFile?: string): Promise<void> {
  const token = localStorage.getItem("token");
  const res = await fetch(`${BASE}${path}`, {
    headers: token ? { Authorization: `Bearer ${token}` } : {},
  });

  if (!res.ok) throw new ApiError(`Gagal mengunduh (HTTP ${res.status})`, res.status);

  // Nama dari server kalau ada: yang tahu isi berkasnya server, dan nama kedua di sisi
  // klien pasti lambat laun berbeda dengan isinya. Di dev beda origin, header ini tidak
  // terbaca — makanya nama cadangannya tetap dipakai.
  const dariServer = /filename="?([^";]+)"?/.exec(res.headers.get("Content-Disposition") ?? "")?.[1];

  const url = URL.createObjectURL(await res.blob());
  const a = document.createElement("a");
  a.href = url;
  a.download = dariServer ?? namaFile ?? "unduhan";
  a.click();
  URL.revokeObjectURL(url);
}

export async function api<T = unknown, M = unknown>(
  path: string,
  opts: RequestInit = {}
): Promise<ApiResponse<T, M>> {
  const token =
    typeof window !== "undefined" ? localStorage.getItem("token") : null;

  const res = await fetch(`${BASE}${path}`, {
    ...opts,
    headers: {
      Accept: "application/json",
      ...(opts.body instanceof FormData
        ? {}
        : { "Content-Type": "application/json" }),
      ...(token ? { Authorization: `Bearer ${token}` } : {}),
      ...opts.headers,
    },
  });

  if (res.status === 401 && typeof window !== "undefined" && path !== "/auth/login") {
    localStorage.removeItem("token");
    if (!isKioskPath(window.location.pathname)) {
      window.location.href = "/login";
    }
  }

  const json = (await res.json().catch(() => null)) as (ApiResponse<T, M> & { errors?: Record<string, string[]> }) | null;

  if (!res.ok || !json || json.success === false) {
    throw new ApiError(json?.message ?? `HTTP ${res.status}`, res.status, json?.errors);
  }

  return json;
}

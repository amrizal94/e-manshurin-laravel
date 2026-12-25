"use client";

import { useEffect, useRef, useState } from "react";
import Image from "next/image";
import Link from "next/link";
import { usePathname, useRouter } from "next/navigation";
import { PenyediaKonfirmasi, useKonfirmasi } from "@/components/Konfirmasi";
import { api } from "@/lib/api";
import { bolehUbahPengaturan } from "@/lib/useRoleGuard";
import PilihTema from "@/components/PilihTema";

interface StoredUser {
  name: string;
  roles?: { name: string }[];
  daerah_id?: number | null;
}

interface GrupNav {
  id: string;
  label: string;
  ikon: React.ReactNode;
  items: { href: string; label: string; roles?: string[] }[];
}

const PERAN_ADMIN = ["super_admin", "admin"];
const GRUP_NAV: GrupNav[] = [
  {
    id: "kegiatan",
    label: "Kegiatan & Absensi",
    ikon: (
      <>
        <rect x="3" y="5" width="18" height="16" rx="2" />
        <path d="M7 3v4m10-4v4M3 10h18M8 15l3 3 5-5" />
      </>
    ),
    items: [
      { href: "/kegiatan", label: "Kegiatan" },
      { href: "/absen-wajah", label: "Absen Wajah" },
      { href: "/acara", label: "Absensi Acara", roles: PERAN_ADMIN },
      { href: "/rekap", label: "Rekap Kehadiran" },
    ],
  },
  {
    id: "kurikulum",
    label: "Kurikulum",
    ikon: <path d="M12 6Q7 3 2 5v14q5-2 10 1 5-3 10-1V5q-5-2-10 1v14" />,
    items: [
      { href: "/kurikulum/penilaian", label: "Penilaian" },
      { href: "/kurikulum/munaqosah", label: "Munaqosah" },
      { href: "/kurikulum/laporan", label: "Laporan Bulanan" },
      { href: "/kurikulum/rekap", label: "Rekap Kurikulum" },
      { href: "/kurikulum/materi", label: "Materi & Panduan" },
    ],
  },
  {
    id: "jadwal",
    label: "Jadwal",
    ikon: (
      <>
        <circle cx="12" cy="12" r="9" />
        <path d="M12 6v6l4 2" />
      </>
    ),
    items: [
      { href: "/jadwal-rutin", label: "Jadwal Rutin", roles: PERAN_ADMIN },
      { href: "/jadwal-sholat", label: "Jadwal Sholat", roles: PERAN_ADMIN },
    ],
  },
  {
    id: "jamaah",
    label: "Jamaah",
    ikon: (
      <>
        <circle cx="9" cy="8" r="4" />
        <path d="M2 21v-2a5 5 0 0 1 5-5h4a5 5 0 0 1 5 5v2M16 4a4 4 0 0 1 0 8M18 14a5 5 0 0 1 4 5v2" />
      </>
    ),
    items: [
      { href: "/struktur", label: "Struktur", roles: PERAN_ADMIN },
      { href: "/jamaah", label: "Data Jamaah", roles: PERAN_ADMIN },
    ],
  },
  {
    id: "admin",
    label: "Admin",
    ikon: <path d="M12 2q4 3 8 3v7q0 6-8 10-8-4-8-10V5q4 0 8-3zM9 12l2 2 4-5" />,
    items: [
      { href: "/pengguna", label: "Pengguna", roles: PERAN_ADMIN },
      { href: "/pengaturan", label: "Pengaturan", roles: PERAN_ADMIN },
      { href: "/activity-log", label: "Log Aktivitas", roles: ["super_admin"] },
    ],
  },
];

function IkonNav({ children, className }: { children: React.ReactNode; className: string }) {
  return (
    <svg
      aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor"
      strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round"
      className={`shrink-0 ${className}`}
    >
      {children}
    </svg>
  );
}

const TAUTAN_AKTIF = "bg-emerald-50 font-bold text-emerald-700 after:ml-auto after:size-1.5 after:shrink-0 after:rounded-full after:bg-current";

function Navigasi({ user, pathname }: { user: StoredUser | null; pathname: string }) {
  const roleNames = user?.roles?.map((r) => r.name) ?? [];
  const grup = GRUP_NAV.map((g) => ({
    ...g,
    items: g.items.filter(
      (item) =>
        (!item.roles || item.roles.some((r) => roleNames.includes(r))) &&
        (item.href !== "/pengaturan" || bolehUbahPengaturan(user))
    ),
  })).filter((g) => g.items.length > 0);

  const aktif = (href: string) => pathname === href || pathname.startsWith(`${href}/`);
  const dashboardAktif = aktif("/dashboard");
  const grupAktif = grup.find((g) => g.items.some((item) => aktif(item.href)))?.id;
  const ringkas = user !== null && grup.length <= 2;
  const awal = ringkas ? grup.map((g) => g.id) : grupAktif ? [grupAktif] : [];
  const [menu, setMenu] = useState({ pathname, ringkas, grupAktif, terbuka: awal });
  const navRef = useRef<HTMLElement>(null);

  // Peran baru diketahui setelah sesi dimuat (grup halaman aktif bisa baru muncul). Sesuaikan juga saat pindah halaman.
  if (menu.ringkas !== ringkas || menu.pathname !== pathname || menu.grupAktif !== grupAktif) {
    const terbuka = ringkas && menu.ringkas
      ? grup.filter((g) => g.id === grupAktif || menu.terbuka.includes(g.id)).map((g) => g.id)
      : awal;
    setMenu({ pathname, ringkas, grupAktif, terbuka });
  }

  useEffect(() => {
    navRef.current?.querySelector('a[aria-current="page"]')?.scrollIntoView({ block: "nearest" });
  }, [pathname, user]);

  function toggle(id: string) {
    const terbuka = menu.terbuka.includes(id)
      ? menu.terbuka.filter((i) => i !== id)
      : ringkas ? [...menu.terbuka, id] : [id];
    setMenu({ ...menu, terbuka });
  }

  return (
    <nav ref={navRef} aria-label="Navigasi utama" className="min-h-0 flex-1 overflow-y-auto p-2 text-sm">
      <Link
        href="/dashboard"
        aria-current={dashboardAktif ? "page" : undefined}
        className={`flex min-h-12 items-center gap-3 rounded-lg px-3 lg:min-h-9 ${
          dashboardAktif ? TAUTAN_AKTIF : "font-semibold text-gray-900 hover:bg-gray-100"
        }`}
      >
        <IkonNav className={dashboardAktif ? "size-5" : "size-5 text-gray-500"}>
          <rect x="3" y="3" width="7" height="7" rx="1.5" />
          <rect x="14" y="3" width="7" height="7" rx="1.5" />
          <rect x="3" y="14" width="7" height="7" rx="1.5" />
          <rect x="14" y="14" width="7" height="7" rx="1.5" />
        </IkonNav>
        Dashboard
      </Link>
      {grup.map((g) => {
        const id = `nav-${g.id}`;
        const buka = menu.terbuka.includes(g.id);
        const memuatAktif = g.id === grupAktif;
        const warnaIkon = memuatAktif ? "" : "text-gray-500";
        return (
          <div key={g.id} className="border-t border-gray-200">
            <button
              type="button"
              id={`judul-${id}`}
              aria-expanded={buka}
              aria-controls={id}
              onClick={() => toggle(g.id)}
              className={`flex min-h-12 w-full items-center gap-2 rounded-lg px-2 text-left font-semibold lg:min-h-10 ${
                memuatAktif ? "text-emerald-700" : "text-gray-900"
              } ${memuatAktif && !buka ? "bg-emerald-50" : "hover:bg-gray-100"}`}
            >
              <IkonNav className={`size-5 ${warnaIkon}`}>{g.ikon}</IkonNav>
              {g.label}
              <IkonNav className={`ml-auto size-4 ${warnaIkon} ${buka ? "rotate-180" : ""}`}>
                <path d="M6 9l6 6 6-6" />
              </IkonNav>
            </button>
            <div id={id} role="group" aria-labelledby={`judul-${id}`} hidden={!buka} className="mb-2 ml-4 border-l-[3px] border-double border-gray-300 pl-2 lg:mb-1">
              {g.items.map(({ href, label }) => {
                const dipilih = aktif(href);
                return (
                  <Link
                    key={href}
                    href={href}
                    aria-current={dipilih ? "page" : undefined}
                    className={`flex min-h-11 items-center gap-3 rounded-lg px-3 text-[15px] lg:min-h-9 lg:text-sm ${
                      dipilih ? TAUTAN_AKTIF : "font-medium text-gray-700 hover:bg-gray-100"
                    }`}
                  >
                    {label}
                  </Link>
                );
              })}
            </div>
          </div>
        );
      })}
    </nav>
  );
}

/** Penyedia dialog dipasang di luar kerangkanya — kerangka itu sendiri ikut memakainya. */
export default function AppLayout({ children }: { children: React.ReactNode }) {
  return (
    <PenyediaKonfirmasi>
      <Kerangka>{children}</Kerangka>
    </PenyediaKonfirmasi>
  );
}

function Kerangka({ children }: { children: React.ReactNode }) {
  const router = useRouter();
  const pathname = usePathname();
  const [user, setUser] = useState<StoredUser | null>(null);
  const [navOpen, setNavOpen] = useState(false);

  useEffect(() => {
    const token = localStorage.getItem("token");
    if (!token) {
      router.replace("/login");
      return;
    }
    const stored = localStorage.getItem("user");
    // defer 1 microtask: react-hooks/set-state-in-effect gak suka setState sinkron di body effect
    if (stored) Promise.resolve().then(() => setUser(JSON.parse(stored)));
  }, [router]);

  useEffect(() => {
    Promise.resolve().then(() => setNavOpen(false));
  }, [pathname]);

  const tanya = useKonfirmasi();

  async function logout() {
    if (!(await tanya({ pesan: "Keluar dari E-Manshurin?", tombol: "Keluar" }))) return;
    try {
      await api("/auth/logout", { method: "POST" });
    } catch {
      // token sudah tidak valid pun tetap lanjut bersihkan sesi lokal
    }
    localStorage.removeItem("token");
    localStorage.removeItem("user");
    router.replace("/login");
  }

  return (
    <div className="flex min-h-screen">
      {navOpen && (
        <div
          className="fixed inset-0 z-20 bg-black/30 lg:hidden"
          onClick={() => setNavOpen(false)}
        />
      )}

      <aside
        className={`fixed inset-y-0 left-0 z-30 flex w-64 -translate-x-full flex-col border-r border-gray-200 bg-white transition-transform duration-200 print:hidden lg:sticky lg:top-0 lg:z-auto lg:h-screen lg:w-56 lg:translate-x-0 ${
          navOpen ? "translate-x-0" : ""
        }`}
      >
        <div className="flex items-center gap-2 border-b border-gray-200 p-4">
          <Image src="/logo.png" alt="" width={32} height={32} className="rounded-full bg-white p-0.5 ring-1 ring-[color:var(--garis)]" />
          <div className="min-w-0">
            <h1 className="judul-hud whitespace-nowrap text-sm text-gray-900">E-Manshurin</h1>
            <p className="truncate text-xs text-gray-500">{user?.name}</p>
          </div>
        </div>
        <Navigasi user={user} pathname={pathname} />
        <PilihTema />
        <button
          onClick={logout}
          className="m-2 rounded-lg px-3 py-2 text-left text-sm font-medium text-red-600 hover:bg-red-50"
        >
          Keluar
        </button>
      </aside>

      <div className="flex min-w-0 flex-1 flex-col">
        <div className="flex items-center gap-3 border-b border-gray-200 bg-white p-4 print:hidden lg:hidden">
          <button
            onClick={() => setNavOpen(true)}
            aria-label="Buka menu"
            className="rounded-lg border border-gray-300 p-2 text-gray-600 hover:bg-gray-50"
          >
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" className="h-5 w-5">
              <line x1="4" y1="6" x2="20" y2="6" />
              <line x1="4" y1="12" x2="20" y2="12" />
              <line x1="4" y1="18" x2="20" y2="18" />
            </svg>
          </button>
          <Image src="/logo.png" alt="" width={28} height={28} className="rounded-full bg-white p-0.5 ring-1 ring-[color:var(--garis)]" />
          <h1 className="judul-hud text-sm text-gray-900">E-Manshurin</h1>
        </div>

        <main className="flex-1 overflow-x-auto p-4 sm:p-6">{children}</main>
      </div>
    </div>
  );
}

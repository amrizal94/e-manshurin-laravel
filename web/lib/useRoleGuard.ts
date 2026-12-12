"use client";

import { useEffect } from "react";
import { useRouter } from "next/navigation";

interface StoredUser {
  roles?: { name: string }[];
  daerah_id?: number | null;
}

/** Setelan berlaku untuk semua wilayah: hanya super admin dan admin tingkat daerah (sama dengan API). */
export function bolehUbahPengaturan(user: StoredUser | null): boolean {
  const roles = user?.roles?.map((r) => r.name) ?? [];
  return roles.includes("super_admin") || (roles.includes("admin") && !!user?.daerah_id);
}

/** Defense-in-depth: redirect ke dashboard kalau role gak diizinkan. Backend tetap sumber otoritas asli. */
export function useRoleGuard(allowed: string[], syarat?: (user: StoredUser) => boolean) {
  const router = useRouter();

  useEffect(() => {
    const stored = localStorage.getItem("user");
    if (!stored) return;
    const user = JSON.parse(stored) as StoredUser;
    const roles = (user.roles ?? []).map((r) => r.name);
    if (roles.length && (!allowed.some((r) => roles.includes(r)) || (syarat && !syarat(user)))) {
      router.replace("/dashboard");
    }
  }, [router, allowed, syarat]);
}

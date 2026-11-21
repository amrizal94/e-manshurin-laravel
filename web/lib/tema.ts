export type Tema = "terang" | "gelap" | "sistem";

const KUNCI = "tema";
const GELAP_SISTEM = "(prefers-color-scheme: dark)";

/*
 * Disisipkan apa adanya di <head> (lihat app/layout.tsx) dan jalan selagi browser masih
 * mengurai HTML — sebelum gambar pertama. Kalau kelasnya baru dipasang React, halaman
 * sempat terlihat terang sekejap lalu berkedip jadi gelap.
 *
 * Bawaannya terang: yang belum pernah memilih dapat tampilan terang, bukan ikut tema HP.
 */
export const SKRIP_TEMA = `(function(){try{var t=localStorage.getItem("${KUNCI}")||"terang";if(t==="gelap"||(t==="sistem"&&matchMedia("${GELAP_SISTEM}").matches))document.documentElement.classList.add("gelap")}catch(e){}})()`;

/** Dibaca dengan cara yang sama persis seperti SKRIP_TEMA, supaya tombolnya tidak salah sorot. */
export function bacaTema(): Tema {
  try {
    const t = localStorage.getItem(KUNCI);
    if (t === "terang" || t === "gelap" || t === "sistem") return t;
  } catch {
    // Mode penyamaran atau penyimpanan diblokir: pakai bawaan saja.
  }
  return "terang";
}

export function terapkanTema(tema: Tema) {
  const gelap =
    tema === "gelap" || (tema === "sistem" && window.matchMedia(GELAP_SISTEM).matches);
  document.documentElement.classList.toggle("gelap", gelap);
}

export function simpanTema(tema: Tema) {
  try {
    localStorage.setItem(KUNCI, tema);
  } catch {
    // Pilihannya tetap berlaku untuk kunjungan ini, cuma tidak diingat.
  }
  terapkanTema(tema);
}

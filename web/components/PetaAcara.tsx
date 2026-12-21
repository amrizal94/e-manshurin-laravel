"use client";

import { useEffect, useRef } from "react";
import L from "leaflet";
import "leaflet/dist/leaflet.css";

export default function PetaAcara({ lat, lng, jarak, pilih }: {
  lat: number | null; lng: number | null; jarak: number; pilih: (lat: number, lng: number) => void;
}) {
  const wadah = useRef<HTMLDivElement>(null);
  const peta = useRef<L.Map | null>(null);
  const penanda = useRef<L.Marker | null>(null);
  const lingkaran = useRef<L.Circle | null>(null);

  useEffect(() => {
    if (!wadah.current) return;
    // Tanpa animasi zoom: pindah langkah saat animasi jalan melempar galat _leaflet_pos.
    const map = L.map(wadah.current, { zoomAnimation: false }).setView([-7.84, 112.06], 13);
    L.tileLayer("https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png", {
      attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>',
      maxZoom: 19,
    }).addTo(map);
    map.on("click", (e: L.LeafletMouseEvent) => {
      const posisi = e.latlng.wrap();
      pilih(posisi.lat, posisi.lng);
    });
    peta.current = map;
    return () => {
      map.remove();
      peta.current = null;
      penanda.current = null;
      lingkaran.current = null;
    };
  }, [pilih]);

  useEffect(() => {
    const map = peta.current;
    if (!map || lat === null || lng === null) return;
    const titik = L.latLng(lat, lng);
    if (!penanda.current) {
      penanda.current = L.marker(titik, {
        draggable: true,
        icon: L.divIcon({ className: "rounded-full border-2 border-white bg-emerald-600 shadow-lg", iconSize: [18, 18] }),
      }).addTo(map);
      penanda.current.on("dragend", () => {
        const posisi = penanda.current!.getLatLng().wrap();
        pilih(posisi.lat, posisi.lng);
      });
      lingkaran.current = L.circle(titik, { color: "#059669", fillOpacity: 0.16 }).addTo(map);
      map.setView(titik, 16);
    } else if (!penanda.current.getLatLng().equals(titik)) {
      penanda.current.setLatLng(titik);
      map.panTo(titik);
    }
    lingkaran.current?.setLatLng(titik).setRadius(Math.min(1000, Math.max(0, jarak || 0)));
  }, [lat, lng, jarak, pilih]);

  return <div ref={wadah} aria-label="Peta lokasi acara" className="relative z-0 h-52 w-full rounded-lg border border-gray-200" />;
}

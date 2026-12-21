@if ($orang->hadir_at)
    <span class="hadir">Hadir {{ $orang->hadir_at->setTimezone($zona)->format('H:i') }}</span>
    @if ($orang->hadir_lat !== null && $orang->hadir_lng !== null)
        <a href="https://maps.google.com/?q={{ $orang->hadir_lat }},{{ $orang->hadir_lng }}">lokasi{{ ($acara['lokasi'] ?? null) ? ' ±'.round(\App\Support\AbsenAcaraWa::jarak($orang->hadir_lat, $orang->hadir_lng, $acara)).' m' : '' }}</a>
    @endif
@else
    <span class="konfirmasi">Konfirmasi</span>
@endif

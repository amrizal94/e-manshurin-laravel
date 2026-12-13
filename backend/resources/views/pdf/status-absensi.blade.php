@if ($orang->hadir_at)
    <span class="hadir">Hadir {{ $orang->hadir_at->setTimezone($zona)->format('H:i') }}</span>
@else
    <span class="konfirmasi">Konfirmasi</span>
@endif

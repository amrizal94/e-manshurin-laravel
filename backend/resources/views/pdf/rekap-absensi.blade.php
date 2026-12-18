<!doctype html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>{{ $nama }}</title>
    <style>
        @page { margin: 10mm; }
        body { margin: 0; font-family: "DejaVu Sans", sans-serif; font-size: 13pt; color: #172330; }
        table { width: 100%; table-layout: fixed; border-collapse: collapse; margin-bottom: 10pt; }
        tr { page-break-inside: avoid; }
        th, td { padding: 5pt 7pt; text-align: left; vertical-align: top; overflow-wrap: break-word; }
        thead { display: table-header-group; }
        .judul { font-size: 18pt; font-weight: bold; padding: 0 0 3pt; }
        .tanggal { padding: 0; }
        .ringkasan td { width: 33.33%; text-align: center; background: #eceff2; border: 2pt solid white; }
        .angka { font-size: 16pt; font-weight: bold; }
        .bagian th { background: #213449; color: #fff; }
        .kolom th { background: #e9eef3; }
        .kelompok { width: 24%; }
        .slot, .status { width: 38%; }
        .nama { width: 62%; }
        .data { table-layout: auto; }
        .data td { border: 1pt solid #e1e6ec; }
        .data tbody tr:nth-child(even) { background: #f7f9fb; }
        .data td.belum { color: #5f6874; font-style: italic; background: #f1f3f5; }
        .hadir { color: #17613b; font-weight: bold; }
        .konfirmasi { color: #20487a; }
        .jarak { margin-top: 4pt; }
    </style>
</head>
<body>
    <table>
        <tr><td class="judul">{{ $nama }}</td></tr>
        <tr><td class="tanggal">{{ $tanggal }} · dibuat {{ $dibuat }}</td></tr>
    </table>

    <table class="ringkasan">
        <tr>
            @foreach ($ringkasan as $label => $angka)
                <td>{{ $label }}<br><span class="angka">{{ $angka }}</span></td>
            @endforeach
        </tr>
    </table>

    @foreach ($desa as $bagian)
        <table class="data">
            <thead>
                <tr class="bagian">
                    <th colspan="{{ 1 + count($slot) }}">Desa {{ $bagian['nama'] }} · {{ $bagian['lengkap'] }}/{{ $bagian['kelompok']->count() }} kelompok lengkap</th>
                </tr>
                <tr class="kolom">
                    <th class="kelompok">Kelompok</th>
                    @foreach ($slot as $label)
                        <th class="slot">{{ $label }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @forelse ($bagian['kelompok'] as $kelompok)
                    <tr>
                        <td>{{ $kelompok['nama'] }}</td>
                        @foreach ($slot as $kunci => $label)
                            @if ($kelompok[$kunci]->isEmpty())
                                <td class="belum">Belum</td>
                            @else
                                <td>
                                    @foreach ($kelompok[$kunci] as $orang)
                                        <div @class(['jarak' => !$loop->first])>
                                            <strong>{{ $orang->nama }}</strong><br>
                                            @include('pdf.status-absensi')
                                        </div>
                                    @endforeach
                                </td>
                            @endif
                        @endforeach
                    </tr>
                @empty
                    <tr><td colspan="{{ 1 + count($slot) }}">Belum ada kelompok</td></tr>
                @endforelse
            </tbody>
        </table>
    @endforeach

    <table class="data">
        <thead>
            <tr class="bagian"><th colspan="2">Pengurus PPG</th></tr>
            <tr class="kolom"><th class="nama">Nama</th><th class="status">Status</th></tr>
        </thead>
        <tbody>
            @forelse ($ppg as $orang)
                <tr>
                    <td><strong>{{ $orang->nama }}</strong></td>
                    <td>@include('pdf.status-absensi')</td>
                </tr>
            @empty
                <tr><td colspan="2" class="belum">Belum</td></tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>

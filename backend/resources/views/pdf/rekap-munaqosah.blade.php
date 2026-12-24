@php
    $s = $rekap['ringkasan'];
    $kosong = $masuk = [];
    foreach ($rekap['baris'] as $g) {
        if ($g['status'] === 'Belum lapor') {
            $kosong[$g['desa_id']][] = $g;
        } else {
            $masuk[] = $g;
        }
    }
    $hasil = ['peserta' => 'Peserta', 'lulus' => 'Lulus', 'mengulang' => 'Mengulang', 'tidak_hadir' => 'Tidak hadir'];
    $status = ['kelompok' => 'Kelompok', 'belum_lapor' => 'Belum lapor', 'sebagian' => 'Sebagian', 'lengkap' => 'Lengkap'];
@endphp
<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<title>Rekap Munaqosah</title>
<style>
@page { size: A4 portrait; margin: 10mm; }
body { margin:0; font:11pt/1.24 "DejaVu Sans"; color:#213449; }
table { width:100%; border-collapse:collapse; table-layout:fixed; }
thead { display:table-header-group; }
tr { page-break-inside:avoid; }
th, td { padding:3pt 5pt; text-align:left; vertical-align:top; overflow-wrap:break-word; border-bottom:0.6pt solid #ccd6df; }
th { background:#e9eef3; }
.mast td { vertical-align:bottom; padding:0 0 6pt; border-bottom:2pt solid #213449; }
.title { font-size:20pt; font-weight:bold; }
.right, .detail td, .detail th { text-align:right; }
.summary { margin-top:8pt; }
.summary td { text-align:center; background:#e9eef3; padding:5pt 0; border:1pt solid white; }
.summary b { display:block; font-size:16pt; }
.summary .results td { background:white; border-bottom:1pt solid #ccd6df; }
.green { color:#17613b; }
.heading { font-size:13pt; font-weight:bold; margin:12pt 0 5pt; page-break-after:avoid; }
.band, .detail .band { background:#213449; color:white; text-align:left; font-size:12pt; }
.detail { margin-bottom:9pt; page-break-inside:avoid; }
.detail .left { text-align:left; }
.note { font-size:11pt; font-weight:normal; line-height:1.35; }
.missing { background:#f3f6f9; }
</style>
</head>
<body>
<table class="mast"><tr>
<td style="width:60%"><span class="title">Rekap Munaqosah</span><br>
Tahun pelajaran {{ $rekap['tahun_pelajaran'] }} &nbsp; | &nbsp; Semester {{ $rekap['semester'] }}</td>
<td class="right">Dibuat {{ $dibuat }}</td>
</tr></table>
<table class="summary">
@foreach ([$status, $hasil] as $i => $kolom)
<tr class="{{ $i ? 'results' : '' }}">
@foreach ($kolom as $k => $label)
<td><b class="{{ in_array($k, ['lengkap', 'lulus'], true) ? 'green' : '' }}">{{ $s[$k] }}</b>{{ $label }}</td>
@endforeach
</tr>
@endforeach
</table>
@if ($kosong)
<div class="heading">Kelompok yang belum lapor</div>
<table>
<thead><tr><th class="band" style="width:26%">Desa</th><th class="band">Kelompok belum lapor</th></tr></thead>
<tbody>
@foreach ($kosong as $desa)
@foreach (array_chunk($desa, 6) as $bagian)
<tr><td>{{ $bagian[0]['desa'] }}</td><td>{{ implode(', ', array_column($bagian, 'nama')) }}</td></tr>
@endforeach
@endforeach
</tbody></table>
@endif
@if ($masuk)
<div class="heading">Hasil jenjang yang sudah lapor</div>
@foreach ($masuk as $g)
<table class="detail">
<thead>
<tr><th class="band" colspan="5">{{ $g['nama'] }} <span class="note"> &nbsp; | &nbsp; Desa {{ $g['desa'] }} &nbsp; | &nbsp; {{ $g['status'] }} ({{ $g['jumlah'] }} dari {{ count($g['rincian']) }} jenjang)</span></th></tr>
<tr><th class="left" style="width:23%">Jenjang</th>
@foreach ($hasil as $label)
<th>{{ $label }}</th>
@endforeach
</tr></thead>
<tbody>
@foreach ($g['rincian'] as $j)
@continue($j['status'] !== 'Sudah lapor')
<tr><td class="left">{{ $j['jenjang'] }}</td>
@foreach ($hasil as $k => $label)
<td>{{ $j[$k] ?? '–' }}</td>
@endforeach
</tr>
@if (trim((string) $j['catatan']) !== '')
<tr><td colspan="5" class="left note"><b>Catatan {{ $j['jenjang'] }}</b> &nbsp; {!! nl2br(e($j['catatan'])) !!}</td></tr>
@endif
@endforeach
@if ($g['belum'])
<tr><td colspan="5" class="left missing"><b>Belum lapor</b> &nbsp; {{ implode(', ', $g['belum']) }}</td></tr>
@endif
</tbody></table>
@endforeach
@endif
</body></html>

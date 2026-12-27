<!DOCTYPE html>
<html lang="mk">
<head>
<meta charset="utf-8">
<title>{{ $o->naslov }}</title>
<style>
@page { size: A4 {{ $o->polozen ? 'landscape' : 'portrait' }}; margin: 12mm 11mm 13mm; }
* { box-sizing: border-box; }
body { font: 9pt/1.35 "Segoe UI", Arial, sans-serif; color: #111; margin: 0; }
.firma { display: flex; justify-content: space-between; border-bottom: 1px solid #111; padding-bottom: 3px; font-size: 8pt; }
h1 { font-size: 14pt; margin: 10px 0 1px; }
.pod { color: #444; margin: 0 0 8px; }
h2 { font-size: 10.5pt; margin: 12px 0 4px; break-after: avoid; }
p { margin: 0 0 4px; }
table { width: 100%; border-collapse: collapse; margin-bottom: 6px; font-size: {{ $o->polozen ? '7.5pt' : '8.5pt' }}; }
thead { display: table-header-group; }
tr { break-inside: avoid; }
th { text-align: left; border-bottom: 1px solid #111; padding: 2px 4px; vertical-align: bottom; font-weight: 600; }
td { padding: 2px 4px; border-bottom: .5px solid #ccc; vertical-align: top; }
.d { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
.b td { font-weight: 600; background: #f2f2f2; }
tr.z td { font-weight: 700; border-top: 1px solid #111; border-bottom: 1px solid #111; }
.nova { break-before: page; }
.potpisi { display: flex; gap: 14mm; margin-top: 16mm; break-inside: avoid; }
.potpisi div { flex: 1; border-top: 1px solid #111; text-align: center; padding-top: 2px; font-size: 8pt; }
.zab { font-size: 8pt; color: #333; margin-top: 6px; }
</style>
</head>
<body>
@php
    $broj = fn ($v, $t) => match (true) {
        $v === null || $v === '' => '',
        $t === 'money' && is_numeric($v) => number_format((float) $v, 2, ',', '.'),
        $t === 'int' && is_numeric($v) => number_format((float) $v, 0, ',', '.'),
        $t === 'pct' && is_numeric($v) => rtrim(rtrim(number_format((float) $v, 2, ',', '.'), '0'), ','),
        $t === 'rate' && is_numeric($v) => number_format((float) $v, 4, ',', '.'),
        $t === 'date' => date('d.m.Y', strtotime($v)),
        default => $v,
    };
    $desno = ['money', 'int', 'pct', 'rate', 'right'];
@endphp
<div class="firma"><span><b>{{ $firm->name }}</b>@if ($firm->address), {{ $firm->address }}@endif</span><span>@if ($firm->tax_id)ЕДБ {{ $firm->tax_id }}@endif</span></div>
<h1>{{ $o->naslov }}</h1>
<p class="pod">{{ $o->podnaslov }}</p>
@foreach ($o->delovi as $d)
<div @class(['nova' => $d['page_break']])>
    @if ($d['title'])<h2>{{ $d['title'] }}</h2>@endif
    @foreach ($d['text'] as $t) @if ($t !== '')<p>{{ $t }}</p>@endif @endforeach
    @if ($d['rows'] || $d['totals'])
    <table>
        @if (implode('', array_column($d['columns'], 'text')) !== '')
        <thead><tr>@foreach ($d['columns'] as $k)<th @class(['d' => in_array($k['type'], $desno, true)])>{{ $k['text'] }}</th>@endforeach</tr></thead>
        @endif
        <tbody>
        @foreach ($d['rows'] as $r)
            <tr @class(['b' => ! empty($r['_b'])])>@foreach ($d['columns'] as $k)<td @class(['d' => in_array($k['type'], $desno, true)])>{{ $broj($r[$k['key']] ?? null, $k['type']) }}</td>@endforeach</tr>
        @endforeach
        @if ($d['totals'])
            <tr class="z">@foreach ($d['columns'] as $k)<td @class(['d' => in_array($k['type'], $desno, true)])>{{ $broj($d['totals'][$k['key']] ?? null, $k['type']) }}</td>@endforeach</tr>
        @endif
        </tbody>
    </table>
    @endif
    @if ($d['signatures'])<div class="potpisi">@foreach ($d['signatures'] as $p)<div>{{ $p }}</div>@endforeach</div>@endif
</div>
@endforeach
@foreach ($o->zabeleski as $z)<p class="zab">{{ $z }}</p>@endforeach
@if ($o->potpisi)<div class="potpisi">@foreach ($o->potpisi as $p)<div>{{ $p }}</div>@endforeach</div>@endif
</body>
</html>

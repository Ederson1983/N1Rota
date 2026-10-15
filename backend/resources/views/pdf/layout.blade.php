<!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<title>{{ $title }}</title>
<style>
    @page { margin: 104px 40px 56px 40px; }
    body { font-family: 'DejaVu Sans', sans-serif; font-size: 9.5pt; color: #1D2436; }
    header { position: fixed; top: -84px; left: 0; right: 0; height: 64px; border-bottom: 2px solid #F5A623; }
    footer { position: fixed; bottom: -36px; left: 0; right: 0; height: 20px; border-top: 1px solid #DCE3EB; font-size: 7.5pt; color: #6B7280; padding-top: 6px; }
    .brand { font-size: 15pt; font-weight: bold; color: #0F1117; }
    .brand-mark { display: inline-block; width: 14px; height: 14px; background: #F5A623; border-radius: 3px; margin-right: 6px; }
    .header-meta { position: absolute; right: 0; top: 0; text-align: right; font-size: 8pt; color: #4B5563; line-height: 1.45; }
    .section { page-break-inside: avoid; }
    h1 { font-size: 14pt; margin: 0 0 4px; color: #0F1117; }
    h2 { font-size: 10.5pt; margin: 18px 0 6px; padding-bottom: 3px; border-bottom: 1px solid #DCE3EB; color: #0F1117; }
    .lead { color: #4B5563; margin: 0 0 12px; }
    table { width: 100%; border-collapse: collapse; }
    th, td { padding: 4px 6px; text-align: left; vertical-align: top; }
    th { font-size: 8pt; color: #4B5563; border-bottom: 1px solid #DCE3EB; }
    td { border-bottom: 1px solid #F0F2F5; }
    td.num, th.num { text-align: right; white-space: nowrap; }
    tr { page-break-inside: avoid; }
    .kpis td { width: 25%; border: 1px solid #DCE3EB; padding: 8px; }
    .kpi-label { font-size: 7.5pt; color: #4B5563; }
    .kpi-value { font-size: 12pt; font-weight: bold; }
    .pos { color: #15803D; } .neg { color: #B91C1C; }
    .total td { font-weight: bold; border-top: 1px solid #1D2436; }
    .notes { margin-top: 18px; font-size: 8pt; color: #4B5563; }
    .notes li { margin-bottom: 3px; }
    .muted { color: #6B7280; }
    table.compact th, table.compact td { font-size: 7.5pt; padding: 3px 4px; }
    thead { display: table-header-group; }
</style>
</head>
<body>
<header>
    <div class="brand"><span class="brand-mark"></span>N1Rota</div>
    <div class="header-meta">@yield('meta')</div>
</header>
<footer>
    N1Rota · NISSITECH Soluções em Software LTDA. · CNPJ 67.935.753/0001-60 · Emitido em {{ $issuedAt }}
</footer>
<main>
    @yield('content')
</main>
</body>
</html>

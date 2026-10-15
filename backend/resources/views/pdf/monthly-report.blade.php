@extends('pdf.layout')

@section('meta')
    {{ $ownerName }}<br>
    Perfil: {{ $profileLabel }}<br>
    Período: {{ $periodRange }}
@endsection

@section('content')
    <h1>{{ $title }}</h1>
    <p class="lead">Resumo financeiro de {{ $periodLabel }} · {{ $profileLabel }}</p>

    <table class="kpis">
        <tr>
            @foreach ($kpis as [$label, $value, $tone])
                <td><div class="kpi-label">{{ $label }}</div><div class="kpi-value {{ $tone }}">{{ $value }}</div></td>
            @endforeach
        </tr>
    </table>

    <div class="section">
    <h2>Balanço do mês</h2>
    <table>
        @foreach ($balance as [$label, $value])
            <tr><td>{{ $label }}</td><td class="num">{{ $value }}</td></tr>
        @endforeach
        <tr class="total"><td>Saldo final</td><td class="num">{{ $finalBalance }}</td></tr>
    </table>
    </div>

    <div class="section">
    <h2>Desempenho</h2>
    <table>
        @foreach ($performance as [$label, $value])
            <tr><td>{{ $label }}</td><td class="num">{{ $value }}</td></tr>
        @endforeach
    </table>
    </div>

    <div class="section">
    <h2>Recebido por plataforma</h2>
    @if ($platforms === [])
        <p class="muted">Sem ganhos registrados no mês.</p>
    @else
        <table>
            @foreach ($platforms as [$label, $value])
                <tr><td>{{ $label }}</td><td class="num">{{ $value }}</td></tr>
            @endforeach
        </table>
    @endif
    </div>

    <div class="section">
    <h2>Custos operacionais por categoria</h2>
    @if ($categories === [])
        <p class="muted">Sem custos registrados no mês.</p>
    @else
        <table>
            @foreach ($categories as [$label, $value])
                <tr><td>{{ $label }}</td><td class="num">{{ $value }}</td></tr>
            @endforeach
        </table>
    @endif
    </div>

    <div class="section">
    <h2>Compromissos</h2>
    <table>
        @foreach ($commitments as [$label, $value])
            <tr><td>{{ $label }}</td><td class="num">{{ $value }}</td></tr>
        @endforeach
    </table>
    </div>

    <div class="section">
    <h2>Comparação com {{ $previousLabel }}</h2>
    <table>
        <tr><th>Indicador</th><th class="num">{{ $periodLabel }}</th><th class="num">{{ $previousLabel }}</th><th class="num">Variação</th></tr>
        @foreach ($comparison as [$label, $current, $previous, $delta])
            <tr><td>{{ $label }}</td><td class="num">{{ $current }}</td><td class="num">{{ $previous }}</td><td class="num">{{ $delta }}</td></tr>
        @endforeach
    </table>
    </div>

    <div class="notes">
        <strong>Observações</strong>
        <ul>
            @foreach ($notes as $note)
                <li>{{ $note }}</li>
            @endforeach
        </ul>
    </div>
@endsection

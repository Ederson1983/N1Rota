@extends('pdf.layout')

@section('meta')
    {{ $account[0][1] }}<br>
    {{ $account[1][1] }}
@endsection

@section('content')
    <h1>{{ $title }}</h1>
    <p class="lead">Todos os dados que você registrou no N1Rota até {{ $issuedAt }}. Guarde este arquivo em local seguro: ele contém informações pessoais e financeiras.</p>

    <div class="section">
    <h2>Conta</h2>
    <table>
        @foreach ($account as [$label, $value])
            <tr><td style="width: 30%">{{ $label }}</td><td>{{ $value }}</td></tr>
        @endforeach
    </table>
    </div>

    @foreach ($sections as $section)
        <h2>{{ $section['title'] }} <span class="muted">({{ count($section['rows']) }})</span></h2>
        @if ($section['rows'] === [])
            <p class="muted">Nenhum registro.</p>
        @else
            <table class="compact">
                <thead><tr>@foreach ($section['headers'] as $header)<th>{{ $header }}</th>@endforeach</tr></thead>
                <tbody>
                    @foreach ($section['rows'] as $row)
                        <tr>@foreach ($row as $cell)<td>{{ $cell }}</td>@endforeach</tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    @endforeach

    <div class="section">
    <h2>Solicitações de privacidade</h2>
    @if ($requests === [])
        <p class="muted">Nenhuma solicitação anterior.</p>
    @else
        <table>
            <tr><th>Solicitação</th><th>Data</th><th>Situação</th></tr>
            @foreach ($requests as [$type, $date, $status])
                <tr><td>{{ $type }}</td><td>{{ $date }}</td><td>{{ $status }}</td></tr>
            @endforeach
        </table>
    @endif
    </div>

    <div class="notes">
        Controladora dos dados: NISSITECH Soluções em Software LTDA., CNPJ 67.935.753/0001-60.
        Dúvidas sobre os seus dados: nissilab.tech@gmail.com.
    </div>
@endsection

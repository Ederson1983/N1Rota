@extends('pdf.layout')

@section('meta')
    {{ $name }}<br>
    {{ $email }}
@endsection

@section('content')
    <h1>{{ $title }}</h1>
    <p class="lead">Documentos legais do N1Rota aceitos por {{ $name }}. O código de verificação (SHA-256) identifica o texto exato de cada versão aceita.</p>

    <table>
        <tr><th>Documento</th><th>Onde</th><th>Data</th></tr>
        @foreach ($rows as $row)
            <tr>
                <td>{{ $row['document'] }}<br><span class="muted" style="font-size: 7pt">{{ $row['hash'] }}</span></td>
                <td>{{ $row['context'] }}</td>
                <td>{{ $row['accepted_at'] }}</td>
            </tr>
        @endforeach
    </table>

    <div class="notes">
        Controladora dos dados: NISSITECH Soluções em Software LTDA., CNPJ 67.935.753/0001-60. Dúvidas: nissilab.tech@gmail.com.
    </div>
@endsection

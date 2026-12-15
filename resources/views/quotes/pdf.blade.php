<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <title>Orçamento {{ $quote->number }}</title>
    <style>
        @page { margin: 36px; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 11px; color: #263238; }
        h1 { font-size: 22px; margin-bottom: 4px; }
        h2 { font-size: 14px; margin-top: 24px; border-bottom: 1px solid #ddd; padding-bottom: 6px; }
        p { line-height: 1.6; }
        .multiline { white-space: pre-wrap; overflow-wrap: break-word; }
        .muted { color: #607080; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        th, td { text-align: left; padding: 9px; border-bottom: 1px solid #ddd; overflow-wrap: break-word; }
        th { background: #f1f4f6; }
        tr { page-break-inside: avoid; }
        .position { width: 40px; }
        .total { font-size: 17px; text-align: right; margin-top: 24px; }
    </style>
</head>
<body>
    <h1>Orçamento de serviços</h1>
    <p class="muted">{{ $quote->number }} · Versão {{ $version->version_number }}</p>
    <h2>Cliente</h2>
    <p>
        <strong>{{ $version->client_snapshot['name'] ?? 'Não informado' }}</strong><br>
        CPF/CNPJ: {{ $version->client_snapshot['document'] ?? 'Não informado' }}<br>
        E-mail: {{ $version->client_snapshot['email'] ?? 'Não informado' }}<br>
        Telefone: {{ $version->client_snapshot['phone'] ?? 'Não informado' }}
    </p>
    <p class="multiline">Endereço do cliente: {{ $version->client_snapshot['address'] ?? 'Não informado' }}</p>
    <h2>Local do serviço</h2>
    <p class="multiline">{{ $version->service_address }}</p>
    <h2>Descrição do serviço</h2>
    <p class="multiline">{{ $version->description }}</p>
    @if ($version->items->isNotEmpty())
        <h2>Serviços incluídos</h2>
        <table>
            <thead><tr><th class="position">Item</th><th>Descrição</th></tr></thead>
            <tbody>
                @foreach ($version->items as $item)
                    <tr><td class="position">{{ $loop->iteration }}</td><td class="multiline">{{ $item->description }}</td></tr>
                @endforeach
            </tbody>
        </table>
    @endif
    <p class="total"><strong>Valor total: R$ {{ number_format(intdiv($version->total_cents, 100), 0, ',', '.') }},{{ str_pad((string) ($version->total_cents % 100), 2, '0', STR_PAD_LEFT) }}</strong></p>
    <h2>Condições de pagamento</h2>
    <p class="multiline">{{ $version->payment_terms ?? 'Não informadas' }}</p>
    <p class="muted">Este orçamento não é uma nota fiscal nem um comprovante de pagamento.</p>
</body>
</html>

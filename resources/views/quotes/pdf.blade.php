<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <title>Orçamento {{ $quote->number }}</title>
</head>
<body>
    @include('quotes.document-footer', ['documentTitle' => 'Orçamento de serviços'])
    @include('quotes.document-header', ['documentTitle' => 'Orçamento de serviços'])

    <h2 class="section-title"><span class="sec-num">01</span> Dados do cliente e local da prestação</h2>
    <div class="client-box">
        <table class="client-grid">
            <tr><td colspan="2"><strong>Cliente:</strong> {{ $version->client_snapshot['name'] ?? 'Não informado' }}</td></tr>
            <tr>
                <td><strong>CPF/CNPJ:</strong> {{ $version->client_snapshot['document'] ?? 'Não informado' }}</td>
                <td><strong>Telefone:</strong> {{ $version->client_snapshot['phone'] ?? 'Não informado' }}</td>
            </tr>
            <tr><td colspan="2"><strong>E-mail:</strong> {{ $version->client_snapshot['email'] ?? 'Não informado' }}</td></tr>
        </table>
        <p class="multiline"><strong>Endereço do cliente:</strong> {{ $version->client_snapshot['address'] ?? 'Não informado' }}</p>
        <p class="multiline"><strong>Local do serviço:</strong> {{ $version->service_address }}</p>
    </div>

    <h2 class="section-title"><span class="sec-num">02</span> Descrição do serviço</h2>
    <p class="multiline">{{ $version->description }}</p>
    @if ($version->items->isNotEmpty())
        <p><strong>Serviços incluídos</strong></p>
        <table class="data-table">
            <colgroup><col style="width: 8%;"><col style="width: 92%;"></colgroup>
            <thead><tr><th class="position">Item</th><th>Descrição</th></tr></thead>
            <tbody>
                @foreach ($version->items as $item)
                    <tr><td class="position">{{ $loop->iteration }}</td><td class="multiline">{{ $item->description }}</td></tr>
                @endforeach
            </tbody>
        </table>
    @endif
    <h2 class="section-title"><span class="sec-num">03</span> Resumo financeiro</h2>
    <table class="summary">
        <tr>
            <td>Valor total</td>
            <td class="amount">R$ {{ number_format(intdiv($version->total_cents, 100), 0, ',', '.') }},{{ str_pad((string) ($version->total_cents % 100), 2, '0', STR_PAD_LEFT) }}</td>
        </tr>
    </table>

    <h2 class="section-title"><span class="sec-num">04</span> Condições de pagamento</h2>
    <p class="multiline">{{ $version->payment_terms ?? 'Não informadas' }}</p>

    <h2 class="section-title"><span class="sec-num">05</span> Assinaturas</h2>
    <table class="signatures">
        <tr>
            <td><div class="signature-line"><strong>Prestador de serviços</strong></div><span class="muted">Responsável pelo orçamento</span></td>
            <td class="spacer"></td>
            <td><div class="signature-line"><strong>Cliente (de acordo)</strong></div><span class="muted">{{ $version->client_snapshot['name'] ?? 'Não informado' }}</span></td>
        </tr>
    </table>
    <p class="notice">Este orçamento não é uma nota fiscal nem um comprovante de pagamento.</p>
</body>
</html>

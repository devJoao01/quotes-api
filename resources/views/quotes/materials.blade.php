<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <title>Lista de materiais - {{ $quote->number }}</title>
</head>
<body>
    @include('quotes.document-footer', ['documentTitle' => 'Lista de materiais'])
    @include('quotes.document-header', ['documentTitle' => 'Lista de materiais'])

    <h2 class="section-title"><span class="sec-num">01</span> Materiais relacionados ao orçamento</h2>

    @if ($materials->isNotEmpty())
        <table class="data-table">
            <colgroup><col style="width: 8%;"><col style="width: 30%;"><col style="width: 62%;"></colgroup>
            <thead>
                <tr>
                    <th class="position">Item</th>
                    <th class="material-name">Material</th>
                    <th>Descrição</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($materials as $material)
                    <tr>
                        <td class="position">{{ $loop->iteration }}</td>
                        <td class="multiline">{{ $material->name }}</td>
                        <td class="multiline">{{ $material->description ?? 'Não informada' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @else
        <p class="empty-state">Nenhum material informado.</p>
    @endif

    <p class="notice">Lista de materiais referente ao orçamento indicado no cabeçalho. Este documento não é uma nota fiscal nem um comprovante de pagamento.</p>
</body>
</html>

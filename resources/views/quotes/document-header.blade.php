<style>{!! file_get_contents(resource_path('css/document-styles.css')) !!}</style>

<table class="doc-header">
    <tr>
        <td class="brand">
            <div class="brand-title">Orçaê</div>
            <div class="brand-subtitle">Gestão de serviços e orçamentos</div>
        </td>
        <td class="meta">
            <div class="kicker">{{ $documentTitle }}</div>
            <div class="quote-number">{{ $quote->number }}</div>
            @isset($version)
                <div class="muted">Versão {{ $version->version_number }} · {{ $version->created_at?->format('d/m/Y') }}</div>
            @else
                <div class="muted">Referente ao orçamento de {{ $quote->created_at?->format('d/m/Y') }}</div>
            @endisset
        </td>
    </tr>
</table>

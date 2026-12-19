<?php

return [
    'approval_link_ttl_minutes' => 10080,
    'whatsapp' => [
        'enabled' => env('QUOTE_WHATSAPP_ENABLED', false),
        'template' => env('QUOTE_WHATSAPP_TEMPLATE', 'orcamento_disponivel'),
        'pdf_template' => env('QUOTE_WHATSAPP_PDF_TEMPLATE'),
        'materials_template' => env('QUOTE_WHATSAPP_MATERIALS_TEMPLATE'),
        'language' => env('QUOTE_WHATSAPP_LANGUAGE', 'pt_BR'),
    ],
];

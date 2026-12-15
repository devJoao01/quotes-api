<?php

declare(strict_types=1);

namespace Tests\Feature;

use Barryvdh\DomPDF\Facade\Pdf;
use Tests\TestCase;

class PdfConfigurationTest extends TestCase
{
    public function test_pdf_uses_a4_unicode_font_and_disables_external_content_and_scripts(): void
    {
        $options = Pdf::getDomPDF()->getOptions();

        $this->assertSame('a4', $options->getDefaultPaperSize());
        $this->assertSame('portrait', $options->getDefaultPaperOrientation());
        $this->assertSame('DejaVu Sans', $options->getDefaultFont());
        $this->assertFalse($options->isRemoteEnabled());
        $this->assertFalse($options->isPhpEnabled());
        $this->assertFalse($options->isJavascriptEnabled());
        $this->assertDirectoryIsWritable($options->getFontDir());
        $this->assertDirectoryIsWritable($options->getFontCache());
    }

    public function test_it_renders_a_pdf_with_portuguese_text_without_database_access(): void
    {
        $output = Pdf::loadHTML('<!DOCTYPE html><html lang="pt-BR"><head><meta charset="UTF-8"></head><body><h1>Orçamento — João</h1><p>Descrição do serviço e condições de pagamento.</p></body></html>')->output();

        $this->assertStringStartsWith('%PDF-', $output);
        $this->assertStringContainsString('%%EOF', $output);
        $this->assertGreaterThan(1000, strlen($output));
    }
}

<?php

namespace App\Support\Pdf;

use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gera PDFs a partir de views Blade (relatórios, cópia dos dados, aceites).
 *
 * Recursos remotos e PHP embutido ficam desligados: o documento só usa o que
 * está na própria view. A numeração "Página X de Y" é desenhada no rodapé.
 */
final class PdfRenderer
{
    /** @param  array<string, mixed>  $data */
    public function render(string $view, array $data, string $orientation = 'portrait'): string
    {
        $options = new Options;
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setDefaultFont('DejaVu Sans');
        $options->setChroot(resource_path('views/pdf'));
        $options->setTempDir(storage_path('framework/cache'));
        $options->setFontCache(storage_path('framework/cache'));

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml(View::make($view, $data)->render(), 'UTF-8');
        $dompdf->setPaper('A4', $orientation);
        $dompdf->render();

        $canvas = $dompdf->getCanvas();
        $font = $dompdf->getFontMetrics()->getFont('DejaVu Sans');
        $canvas->page_text(
            $canvas->get_width() - 120,
            $canvas->get_height() - 28,
            'Página {PAGE_NUM} de {PAGE_COUNT}',
            $font,
            7.5,
            [0.42, 0.45, 0.5],
        );

        return (string) $dompdf->output();
    }

    /** @param  array<string, mixed>  $data */
    public function download(string $view, array $data, string $filename, string $orientation = 'portrait'): Response
    {
        return new Response($this->render($view, $data, $orientation), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}

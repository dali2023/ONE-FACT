<?php

namespace App\Service;

use App\Entity\CommercialDocument;
use Dompdf\Dompdf;
use Dompdf\Options;
use Twig\Environment;

class PdfService
{
    /** Pas de recherche (px) pour l'ajustement vertical du tableau des lignes. */
    private const FILL_STEP = 16;
    /** Budget vertical maximal ajouté au tableau des lignes (px). */
    private const FILL_MAX = 1024;

    public function __construct(private readonly Environment $twig)
    {
    }

    /**
     * Rend le PDF d'un document. Le tableau des lignes est agrandi (hauteur des lignes
     * et espace de remplissage) autant que possible sans faire déborder le document
     * sur une page supplémentaire, afin que le document occupe toute la page.
     *
     * @param array{paid: float, credited: float, balance: float, settled: bool}|null $settlement
     * @param array<string, mixed> $context Variables Twig additionnelles (BL sources, avoirs imputés…)
     */
    public function renderDocument(CommercialDocument $doc, ?array $settlement = null, array $context = []): string
    {
        $data = array_merge([
            'doc' => $doc,
            'company' => $doc->company,
            'settlement' => $settlement,
            'sourceDeliveries' => [],
            'imputedCredits' => [],
            'generatedAt' => new \DateTimeImmutable(),
        ], $context);

        [$baselinePdf, $baselinePages] = $this->render($data, 0);
        if ($baselinePages < 1) {
            return $baselinePdf;
        }

        // Recherche dichotomique sur le budget de remplissage (par pas de FILL_STEP px) :
        // on garde le plus grand budget qui n'ajoute aucune page au document.
        $steps = intdiv(self::FILL_MAX, self::FILL_STEP);
        $lo = 0;
        $hi = $steps;
        $bestPdf = $baselinePdf;
        while ($lo <= $hi) {
            $mid = intdiv($lo + $hi, 2);
            if ($mid === 0) {
                $lo = 1;
                continue;
            }
            [$candidatePdf, $candidatePages] = $this->render($data, $mid * self::FILL_STEP);
            if ($candidatePages <= $baselinePages) {
                $bestPdf = $candidatePdf;
                $lo = $mid + 1;
            } else {
                $hi = $mid - 1;
            }
        }

        return $bestPdf;
    }

    /** Rend un gabarit Twig quelconque en PDF A4 (états, listes). */
    public function renderTemplate(string $template, array $data, string $orientation = 'landscape'): string
    {
        $options = new Options();
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isRemoteEnabled', false);
        $options->set('isHtml5ParserEnabled', true);
        $options->set('chroot', false);
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($this->twig->render($template, $data), 'UTF-8');
        $dompdf->setPaper('A4', $orientation);
        $dompdf->render();

        return (string) $dompdf->output();
    }

    /**
     * @param array<string, mixed> $data
     * @return array{0: string, 1: int}
     */
    private function render(array $data, int $fillBudget): array
    {
        $html = $this->twig->render('document/pdf.html.twig', $data + ['fillBudget' => $fillBudget]);

        $options = new Options();
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isRemoteEnabled', false);
        $options->set('isHtml5ParserEnabled', true);
        $options->set('chroot', false);

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        return [(string) $dompdf->output(), (int) $dompdf->getCanvas()->get_page_count()];
    }
}

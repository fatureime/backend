<?php

namespace App\Service;

use App\Entity\Contract;
use Dompdf\Dompdf;
use Dompdf\Options;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Renders contract templates (WYSIWYG HTML with {{variables}}) to PDF via Dompdf
 * and stores the result on disk so it can be re-downloaded and regenerated.
 */
class ContractPdfService
{
    private const PRINT_CSS = <<<'CSS'
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 12px; line-height: 1.6; color: #1a1a1a; }
        h1, h2, h3 { line-height: 1.3; }
        table { border-collapse: collapse; width: 100%; }
        td, th { border: 1px solid #999; padding: 4px 6px; font-size: 11px; }
        p { margin: 0 0 8px 0; }
        CSS;

    public function __construct(
        private ContractVariableService $variableService,
        private ParameterBagInterface $parameterBag,
        private Filesystem $filesystem,
    ) {
    }

    /**
     * Render the contract HTML with variables substituted (for live preview).
     */
    public function renderHtml(Contract $contract, bool $preview = false): string
    {
        $template = $contract->getTemplate();
        $body = $preview
            ? $this->variableService->renderPreview($template->getContent(), $contract->getVariables())
            : $this->variableService->render($template->getContent(), $contract->getVariables());

        return '<!DOCTYPE html><html><head><meta charset="UTF-8">'
            .'<style>'.self::PRINT_CSS.'</style></head><body>'
            .$body
            .'</body></html>';
    }

    /**
     * Generate the PDF for a contract and store it at var/contracts/{id}.pdf.
     *
     * @return string absolute path of the written PDF
     */
    public function generateAndStorePdf(Contract $contract): string
    {
        $options = new Options();
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isRemoteEnabled', true);
        $options->set('isHtml5ParserEnabled', true);
        $options->set('isPhpEnabled', false);

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($this->renderHtml($contract));
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        $dir = $this->getStorageDir();
        $this->filesystem->mkdir($dir);

        $path = $dir.'/contract-'.$contract->getId().'.pdf';
        file_put_contents($path, $dompdf->output());

        return $path;
    }

    /**
     * Stream the stored PDF as a download response.
     */
    public function createDownloadResponse(Contract $contract): Response
    {
        $path = $contract->getPdfPath();
        if (!$path || !is_file($path)) {
            $path = $this->generateAndStorePdf($contract);
        }

        $response = new StreamedResponse(function () use ($path) {
            readfile($path);
        });
        $response->headers->set('Content-Type', 'application/pdf');
        $response->headers->set('Content-Disposition', $this->contentDisposition($contract));
        $response->headers->set('Cache-Control', 'private, max-age=0');

        return $response;
    }

    /**
     * "Kontrata e shitjes (bleresi=Agron, cmimi=1250).pdf" — readable title
     * with spaces, filled {{variables}} in parentheses.
     */
    private function contentDisposition(Contract $contract): string
    {
        $vars = [];
        foreach ($contract->getVariables() as $name => $value) {
            if (trim((string) $value) !== '') {
                $vars[] = $name.'='.$value;
            }
        }
        $base = trim($contract->getTitle()) ?: 'kontrata-'.$contract->getId();
        if ($vars) {
            $base .= ' ('.implode(', ', $vars).')';
        }
        $filename = $this->sanitizeFilename($base).'.pdf';

        // RFC 5987 encoding for non-ASCII (Albanian) characters
        return sprintf(
            "attachment; filename=\"%s\"; filename*=UTF-8''%s",
            $filename,
            rawurlencode($filename)
        );
    }

    public function deletePdf(Contract $contract): void
    {
        $path = $contract->getPdfPath();
        if ($path && is_file($path)) {
            $this->filesystem->remove($path);
        }
    }

    private function getStorageDir(): string
    {
        return $this->parameterBag->get('kernel.project_dir').'/var/contracts';
    }

    /**
     * Keep unicode letters (Albanian ë, ç, ...), spaces, parentheses and
     * punctuation; only strip characters that are invalid in filenames.
     */
    private function sanitizeFilename(string $filename): string
    {
        $filename = preg_replace('/[\/\\\\\?%\*:\|"<>\x00-\x1f]/', '', $filename) ?? $filename;
        $filename = preg_replace('/\s+/', ' ', $filename) ?? $filename;

        return trim($filename, " \t.-");
    }
}

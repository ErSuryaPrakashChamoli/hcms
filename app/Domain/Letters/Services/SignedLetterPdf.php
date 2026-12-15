<?php

namespace App\Domain\Letters\Services;

use App\Domain\Letters\Models\Letter;
use Illuminate\Support\Facades\File;
use Mpdf\Mpdf;

/**
 * Documents and letters — the signed copy of a letter signed with HumIQ e-sign: one PDF, made by mPDF on the server, with
 * the letter as issued and then the evidence certificate page (letter number, the SHA-256 of the issued letter, each
 * signer's name, role, time, IP address, browser and consent). A written letter prints as its page; a Word letter prints
 * its text (its layout stays in the issued Word file, whose hash the certificate names).
 *
 * The letter's HTML is the author's sanitised HTML; before mPDF reads it, every picture that is not embedded (a data URI)
 * and every external style or link is taken out, so making the PDF never fetches a URL or reads a server file.
 */
final class SignedLetterPdf
{
    public function __construct(private readonly Letters $letters) {}

    /** @param  array<string, mixed>  $certificate  LetterSigning::certificate() */
    public function render(Letter $letter, array $certificate): string
    {
        $temp = storage_path('framework/cache/mpdf');
        File::ensureDirectoryExists($temp);

        $pdf = new Mpdf(['mode' => 'utf-8', 'format' => 'A4', 'margin_left' => 15, 'margin_right' => 15, 'margin_top' => 15, 'margin_bottom' => 15,
            'default_font' => 'dejavusans', 'tempDir' => $temp]);
        $pdf->SetTitle($letter->number.' · signed');
        $pdf->SetAuthor((string) ($letter->context['company']['name'] ?? ''));
        $pdf->SetCreator('HumIQ');
        $pdf->WriteHTML(self::offline($this->letterPage($letter)));
        $pdf->AddPage();
        $pdf->WriteHTML(self::certificatePage($certificate));

        return $pdf->Output('', 'S');
    }

    private function letterPage(Letter $letter): string
    {
        if (! $letter->isDocx()) {
            return $this->letters->html($letter);
        }
        $company = e((string) ($letter->context['company']['name'] ?? ''));

        return '<!doctype html><html><head><meta charset="utf-8"></head><body><p><strong>'.$company.'</strong> · '.e($letter->number).'</p><h2>'.e($letter->subject).'</h2><div>'
            .nl2br(e((string) $letter->body)).'</div></body></html>';
    }

    /**
     * The evidence certificate (escaped throughout).
     *
     * @param  array<string, mixed>  $c
     */
    public static function certificatePage(array $c): string
    {
        $row = fn (string $label, mixed $value) => '<tr><td style="width:34%;color:#555;padding:3px 8px 3px 0;vertical-align:top">'.e($label).'</td><td style="padding:3px 0;vertical-align:top">'.e((string) ($value ?? '—')).'</td></tr>';
        $facts = $row('Letter', ($c['letter_number'] ?? '').' · '.($c['subject'] ?? ''))
            .$row('Employee', $c['employee'] ?? null)
            .$row('Signing method', $c['method'] ?? null)
            .$row('Request', $c['request'] ?? null)
            .$row('Sent for signing', ($c['started_at'] ?? '').(filled($c['started_by'] ?? null) ? ' by '.$c['started_by'] : ''))
            .$row('Completed', $c['completed_at'] ?? null)
            .$row('Issued letter SHA-256', $c['document_sha256'] ?? null)
            .$row('Issued file', $c['document_name'] ?? null);

        $signers = '';
        foreach ((array) ($c['signers'] ?? []) as $s) {
            $signers .= '<div style="border:1px solid #ccc;padding:8px;margin:0 0 8px 0"><table style="width:100%;border-collapse:collapse;font-size:9pt">'
                .$row('Signer '.($s['position'] ?? ''), ($s['name'] ?? '').' · '.($s['role'] ?? ''))
                .$row('E-mail', $s['email'] ?? null)
                .$row('Typed name', $s['typed_name'] ?? null)
                .$row('Signed at', $s['signed_at'] ?? null)
                .$row('IP address', $s['ip'] ?? null)
                .$row('Browser', $s['user_agent'] ?? null)
                .$row('Consent ('.($s['consent_version'] ?? '—').')', $s['consent_text'] ?? null)
                .$row('Letter SHA-256 signed', $s['document_sha256'] ?? null)
                .'</table></div>';
        }

        return '<!doctype html><html><head><meta charset="utf-8"></head><body style="font-family:dejavusans;font-size:10pt;color:#111">'
            .'<h2 style="margin:0 0 4px 0">Certificate of electronic signature</h2>'
            .'<p style="color:#555;margin:0 0 12px 0">Recorded by HumIQ. Each signer read the letter, typed their name and agreed to sign electronically.</p>'
            .'<table style="width:100%;border-collapse:collapse;font-size:9pt;margin-bottom:12px">'.$facts.'</table>'
            .'<h3 style="margin:8px 0">Signatures, in order</h3>'.$signers
            .'<p style="color:#555;font-size:8pt;margin-top:12px">The SHA-256 of this signed file is kept in HumIQ with the signing request and can be checked against this copy.</p>'
            .'</body></html>';
    }

    /** Takes out what would make mPDF fetch something: pictures not embedded, links to style sheets, url() outside data URIs. */
    public static function offline(string $html): string
    {
        $html = (string) preg_replace('/<img\b(?![^>]*\bsrc\s*=\s*["\']?data:image\/(?:png|jpe?g|gif);base64,)[^>]*>/i', '', $html);
        $html = (string) preg_replace('/<link\b[^>]*>/i', '', $html);
        $html = (string) preg_replace('/@import[^;]*;/i', '', $html);
        $html = (string) preg_replace('/<(script|iframe|object|embed)\b[^>]*>.*?<\/\1>/is', '', $html);

        return (string) preg_replace('/url\(\s*(?![\'"]?data:)[^)]*\)/i', 'none', $html);
    }
}

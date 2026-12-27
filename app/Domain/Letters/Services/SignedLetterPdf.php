<?php

namespace App\Domain\Letters\Services;

use App\Domain\Employment\Models\Employee;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Letters\Models\Letter;
use App\Domain\Letters\Models\LetterSigner;
use App\Domain\Payroll\Services\PayslipPdf;
use App\Support\Tenancy\ViewerClock;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mpdf\Mpdf;
use RuntimeException;
use setasign\Fpdi\PdfParser\StreamReader;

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

    /**
     * @param  array<string, mixed>  $certificate  LetterSigning::certificate()
     * @param  iterable<LetterSigner>  $signers  whose signatures print under the letter
     * @param  array<string, string|null>|null  $authority  LetterAuthority::under(): printed before the employee's signature
     */
    public function render(Letter $letter, array $certificate, iterable $signers = [], ?array $authority = null): string
    {
        $temp = storage_path('framework/cache/mpdf');
        File::ensureDirectoryExists($temp);

        $pdf = new Mpdf(['mode' => 'utf-8', 'format' => 'A4', 'margin_left' => 15, 'margin_right' => 15, 'margin_top' => 15, 'margin_bottom' => 15,
            'default_font' => 'dejavusans', 'tempDir' => $temp]);
        $pdf->SetTitle($letter->number.' · signed');
        $pdf->SetAuthor((string) ($letter->context['company']['name'] ?? ''));
        $pdf->SetCreator('HumIQ');
        $pdf->WriteHTML(self::offline($this->letterPage($letter)));
        if ($authority !== null) {
            $pdf->WriteHTML(self::authority($authority));
        }
        foreach ($signers as $signer) {
            if ($signer->isEmployee() && $signer->signature_kind !== null) {
                $pdf->WriteHTML(self::acceptance($signer));
            }
        }
        $pdf->AddPage();
        $pdf->WriteHTML(self::certificatePage($certificate));

        return $pdf->Output('', 'S');
    }

    /** @param  array<string, string|null>  $authority */
    private static function authority(array $authority): string
    {
        return '<div style="page-break-inside:avoid;margin-top:10mm;font-family:dejavusans;font-size:9.5pt;color:#111">'
            .(filled($authority['company']) ? '<p>For '.e($authority['company']).'</p>' : '')
            .($authority['image'] !== null ? '<div><img src="'.e($authority['image']).'" style="height:16mm" alt="Signature"></div>' : '')
            .'<div style="border-top:1px solid #111;width:75mm;padding-top:1mm"><strong>'.e($authority['name']).'</strong>'
            .(filled($authority['designation']) ? '<br>'.e($authority['designation']) : '').'</div></div>';
    }

    /** The employee's signature under the letter, kept together on one page. */
    private static function acceptance(LetterSigner $signer): string
    {
        $image = null;
        if ($signer->signature_kind === 'drawn' && filled($signer->signature_path)) {
            $image = Storage::disk($signer->signature_disk ?: config('humiq.documents.disk'))->get($signer->signature_path)
                ?? throw new RuntimeException('The signature is missing.');
        }
        $mark = $image !== null
            ? '<img src="data:image/png;base64,'.base64_encode($image).'" style="height:18mm" alt="Signature">'
            : '<span style="font-family:dejavuserif;font-style:italic;font-size:18pt">'.e((string) $signer->typed_name).'</span>';

        return '<div style="page-break-inside:avoid;margin-top:10mm;font-family:dejavusans;font-size:9.5pt;color:#111"><p>'.e((string) $signer->consent_text).'</p>'
            .'<div>'.$mark.'</div><div style="border-top:1px solid #111;width:75mm;padding-top:1mm"><strong>'.e($signer->name).'</strong><br>'
            .e((string) ViewerClock::at($signer->signed_at)?->format('j M Y, H:i')).'</div></div>';
    }

    /** The same PDF, opened with a password (128-bit, as payslips): printing is allowed, changing it is not. */
    public function protect(string $content, string $password): string
    {
        $temp = storage_path('framework/cache/mpdf');
        File::ensureDirectoryExists($temp);
        $pdf = new Mpdf(['mode' => 'utf-8', 'format' => 'A4', 'margin_left' => 0, 'margin_right' => 0, 'margin_top' => 0, 'margin_bottom' => 0, 'tempDir' => $temp]);
        $pdf->SetCreator('HumIQ');
        $pdf->SetProtection(['print', 'print-highres'], $password, Str::random(32), 128);
        $pages = $pdf->setSourceFile(StreamReader::createByString($content));
        for ($page = 1; $page <= $pages; $page++) {
            $template = $pdf->importPage($page);
            $size = $pdf->getTemplateSize($template);
            $pdf->AddPageByArray(['orientation' => $size['orientation'], 'sheet-size' => [min($size['width'], $size['height']), max($size['width'], $size['height'])]]);
            $pdf->useTemplate($template);
        }

        return $pdf->Output('', 'S');
    }

    /** The password of an employee's own copy: the payslip rule (PayslipPdf). */
    public static function passwordFor(int $employeeId): string
    {
        $employee = self::employee($employeeId);

        return PayslipPdf::passwordFrom((string) $employee->person?->full_name, (string) $employee->statutoryDetail?->pan, (string) $employee->employee_code);
    }

    /** How this employee's password is made, never the password itself. */
    public static function passwordRule(int $employeeId): string
    {
        return 'It opens with a password: the first four letters of your name in capitals, then the last four characters of your '
            .(filled(self::employee($employeeId)->statutoryDetail?->pan) ? 'PAN.' : 'employee code.');
    }

    private static function employee(int $id): Employee
    {
        return Employee::query()->withoutGlobalScope(AccessScope::class)->with(['person', 'statutoryDetail'])->findOrFail($id);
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
            .(filled($c['authority'] ?? null) ? $row('Signing authority', $c['authority']) : '')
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
                .(filled($s['signature'] ?? null) ? $row('Signature', $s['signature']) : '')
                .(filled($s['code_verified_at'] ?? null) ? $row('E-mailed code entered', $s['code_verified_at']) : '')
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

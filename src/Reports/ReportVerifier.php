<?php

declare(strict_types=1);

namespace Chronicle\Reports;

use Chronicle\Exceptions\SigningKeyUnusableException;
use Chronicle\Exceptions\UnknownSigningKeyException;
use Chronicle\Signing\KeyRing;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Verifies a compliance report file: that it is as Chronicle wrote it, and
 * signed by a key of the key ring.
 *
 * The signature covers the signed data only, not the page around it. So the
 * page is rendered again from the signed data and compared with the file.
 * Whether the numbers are those of the ledger is not checked.
 */
class ReportVerifier
{
    private const HASH_ROW = 'Report hash (SHA-256)';

    public function __construct(
        protected ComplianceReport $reports,
        protected KeyRing $keyRing,
    ) {
        //
    }

    public function verify(string $path): ReportVerificationResult
    {
        $html = is_file($path) && is_readable($path) ? file_get_contents($path) : false;

        if ($html === false) {
            return $this->notAReport('it cannot be read');
        }

        $rows = $this->rows($html);
        $reportHash = $rows[self::HASH_ROW] ?? null;
        $algorithm = $this->signatureField($html, 'Algorithm');
        $keyId = $this->signatureField($html, 'Key ID');
        $signature = $this->signatureField($html, 'Signature');

        if ($reportHash === null || $algorithm === null || $keyId === null || $signature === null) {
            return $this->notAReport('it is not a Chronicle compliance report');
        }

        // The page shows a dash for a provider without a key id.
        $keyId = $keyId === '-' ? null : $keyId;
        $signedData = $this->firstMatch('~<pre id="signed-data">(.*?)</pre>~s', $html);
        $signatureCheck = $this->checkSignature($reportHash, $signature, $algorithm, $keyId);

        if ($signedData === null) {
            return new ReportVerificationResult([
                $signatureCheck,
                new ReportCheck(ReportCheckType::SignedData, null),
            ]);
        }

        try {
            $rendered = $this->reports->render($signedData, $signature, $algorithm, $keyId);
            $differences = $this->differences($rows, $this->rows($rendered));
        } catch (InvalidArgumentException) {
            $rendered = null;
            $differences = ['the signed data is not that of a report'];
        }

        $hashMatches = hash_equals(hash('sha256', $signedData), $reportHash);
        $valuesMatch = $differences === [];

        return new ReportVerificationResult([
            new ReportCheck(ReportCheckType::ReportHash, $hashMatches),
            new ReportCheck(ReportCheckType::Values, $valuesMatch, $valuesMatch ? null : implode('; ', $differences)),
            $signatureCheck,
            // After another failure the pages differ anyway.
            new ReportCheck(ReportCheckType::Page, $hashMatches && $valuesMatch ? $rendered === $html : null),
        ]);
    }

    protected function checkSignature(string $reportHash, string $signature, string $algorithm, ?string $keyId): ReportCheck
    {
        $key = $this->short($algorithm).', '.($keyId === null ? 'no key id' : 'key '.$this->short($keyId));

        try {
            $provider = $this->keyRing->resolve($algorithm, $keyId);
            $valid = SigningKeyUnusableException::verifying($provider, $reportHash, $signature);
        } catch (UnknownSigningKeyException) {
            return new ReportCheck(ReportCheckType::Signature, false, "no key for $key in the key ring");
        } catch (SigningKeyUnusableException $e) {
            // The key is ours and the report's data may be fine: not checked, not failed.
            return new ReportCheck(ReportCheckType::Signature, null, $e->getMessage());
        }

        return $valid
            ? new ReportCheck(ReportCheckType::Signature, true, $key)
            : new ReportCheck(ReportCheckType::Signature, false, "not valid ($key)");
    }

    /**
     * How the values on the page differ from those of the signed data.
     *
     * @param  array<string, string>  $shown
     * @param  array<string, string>  $signed
     * @return list<string>
     */
    private function differences(array $shown, array $signed): array
    {
        unset($shown[self::HASH_ROW], $signed[self::HASH_ROW]);
        $differences = [];

        foreach ($signed as $label => $value) {
            if (! isset($shown[$label])) {
                $differences[] = "$label is not on the page";
            } elseif ($shown[$label] !== $value) {
                $differences[] = "$label is {$this->short($shown[$label])} on the page, {$this->short($value)} in the signed data";
            }
        }

        foreach (array_diff_key($shown, $signed) as $label => $value) {
            $differences[] = $this->short((string) $label).' is on the page, but not in the signed data';
        }

        return $differences;
    }

    /**
     * The rows of the table by label. Of two with the same label the first
     * counts; the page as a whole is compared too.
     *
     * @return array<string, string>
     */
    private function rows(string $html): array
    {
        preg_match_all('~<tr><th class="label">(.*?)</th><td>(.*?)</td></tr>~s', $html, $matches, PREG_SET_ORDER);

        $rows = [];

        foreach ($matches as [, $label, $value]) {
            $rows[$this->text($label)] ??= $this->text($value);
        }

        return $rows;
    }

    private function signatureField(string $html, string $label): ?string
    {
        return $this->firstMatch('~<b>'.$label.':</b> (.*?)</div>~s', $html);
    }

    private function firstMatch(string $pattern, string $html): ?string
    {
        return preg_match($pattern, $html, $matches) === 1 ? $this->text($matches[1]) : null;
    }

    private function text(string $html): string
    {
        return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML401, 'UTF-8');
    }

    private function short(string $text): string
    {
        return Str::limit($text, 100);
    }

    private function notAReport(string $reason): ReportVerificationResult
    {
        return new ReportVerificationResult([new ReportCheck(ReportCheckType::File, false, $reason)]);
    }
}

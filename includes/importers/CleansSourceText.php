<?php
/**
 * SalesDesk — cleaning a brand site's car descriptions (Hatfield 0046, CFAO 0047).
 *
 * cleanText() drops the sentences that send the buyer straight to the dealership (phone numbers, email and web
 * addresses, "contact …", "call us", "WhatsApp", "SMS"), so enquiries come through the broker's desk. It works by
 * sentence, because brand descriptions are often one long paragraph, and treats non-breaking and other odd spaces as
 * spaces so sentences split and phone numbers are recognised.
 */

declare(strict_types=1);

trait CleansSourceText
{
    public static function cleanText(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }
        $text = html_entity_decode(strip_tags(str_replace(["\r\n", "\r", '<br>', '<br/>', '<br />'], "\n", $text)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = (string) preg_replace('/[\x{00A0}\x{2007}\x{202F}\x{2009}\x{200A}\x{3000}\t]+/u', ' ', $text);
        $text = (string) preg_replace('/[\x{200B}\x{FEFF}]/u', '', $text);
        $out  = [];
        foreach (explode("\n", $text) as $line) {
            $keep = [];
            foreach (preg_split('/(?<=[.!?])\s+/u', trim($line)) ?: [] as $s) {
                $s = trim($s);
                if ($s === '' || preg_match('/(?:\+27|\b0)[\s\-]?\d{2}[\s\-]?\d{3}[\s\-]?\d{4}\b/', $s)
                    || preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $s)
                    || preg_match('~https?://|www\.~i', $s)
                    || preg_match('/\bcontact\b|\bget in touch\b|\bask for\b|^call\b|\bcall (?:us|me|now|the)\b|\bwhats ?app\b|\bsms\b/i', $s)) {
                    continue;
                }
                $keep[] = $s;
            }
            $out[] = implode(' ', $keep);
        }
        $clean = trim((string) preg_replace("/\n{3,}/", "\n\n", implode("\n", $out)));
        return $clean !== '' ? $clean : null;
    }

    /** Lower-case letters and digits only, for comparing lines. */
    private static function plain(string $s): string
    {
        return (string) preg_replace('/[^a-z0-9]+/', '', mb_strtolower($s));
    }
}

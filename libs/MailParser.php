<?php

declare(strict_types=1);

/**
 * Pure parser for the tank level notification mails. No Symcon functions are used here.
 *
 * Expected text (German, fixed wording):
 *   ... letzte Messung am 15.03.2025 08:30:00.
 *   Das letzte gemessene Volumen hat 50 % erreicht.
 *   Das entspricht 1000 l von 2000 l.
 *
 * The text may arrive as plain text, as HTML, or as a raw MIME body (multipart, quoted-printable,
 * base64, forwarded mails, mails attached to mails). Plain text parts are tried before HTML parts.
 */
class TankLevelMailParser
{
    /**
     * @return array|null ['Timestamp' => int, 'Percent' => float, 'Liters' => float, 'Capacity' => float]
     */
    public static function Parse(string $text, string $contentType = '', ?DateTimeZone $timeZone = null): ?array
    {
        $plain = [];
        $html = [];
        foreach (self::MimeParts($text) as $part) {
            if (strpos($part['type'], 'html') !== false) {
                $html[] = $part['body'];
            } else {
                $plain[] = $part['body'];
            }
        }

        $candidates = [];
        foreach ($plain as $body) {
            $candidates[] = [$body, 'text/plain'];
        }
        foreach ($html as $body) {
            $candidates[] = [$body, 'text/html'];
        }
        $candidates[] = [$text, $contentType];
        if (preg_match('/=[0-9A-F]{2}|=\r?\n/', $text)) {
            // Quoted-printable that was not decoded (soft line breaks, encoded umlauts).
            $candidates[] = [quoted_printable_decode($text), $contentType];
        }

        foreach ($candidates as [$body, $type]) {
            $result = self::ParseNormalized(self::Normalize($body, $type), $timeZone);
            if ($result !== null) {
                return $result;
            }
        }

        return null;
    }

    private static function ParseNormalized(string $text, ?DateTimeZone $timeZone): ?array
    {
        $timePattern = '/letzte\s+Messung\s+am\s+(\d{1,2})\.(\d{1,2})\.(\d{4})\s+(\d{1,2}):(\d{2})(?::(\d{2}))?/iu';
        $percentPattern = '/Volumen\s+hat\s+([0-9][0-9.,]*)\s*%/iu';
        $litersPattern = '/entspricht\s+([0-9][0-9.,]*)\s*(?:Liter|[lI])\s+von\s+([0-9][0-9.,]*)\s*(?:Liter|[lI])(?![[:alpha:]])/iu';

        if (!preg_match($timePattern, $text, $time)
            || !preg_match($percentPattern, $text, $percent)
            || !preg_match($litersPattern, $text, $liters)) {
            return null;
        }

        $timestamp = self::BuildTimestamp(
            (int) $time[3],
            (int) $time[2],
            (int) $time[1],
            (int) $time[4],
            (int) $time[5],
            isset($time[6]) && $time[6] !== '' ? (int) $time[6] : 0,
            $timeZone
        );
        $percentValue = self::ParseNumber($percent[1]);
        $litersValue = self::ParseNumber($liters[1]);
        $capacityValue = self::ParseNumber($liters[2]);

        if ($timestamp === null || $percentValue === null || $litersValue === null || $capacityValue === null) {
            return null;
        }
        if ($percentValue < 0 || $percentValue > 100 || $litersValue < 0 || $capacityValue <= 0) {
            return null;
        }

        return [
            'Timestamp' => $timestamp,
            'Percent'   => $percentValue,
            'Liters'    => $litersValue,
            'Capacity'  => $capacityValue,
        ];
    }

    /**
     * Turns plain text or HTML into one line of single-spaced text without quote markers.
     */
    public static function Normalize(string $text, string $contentType = ''): string
    {
        $text = self::ToUtf8($text);
        if (stripos($contentType, 'html') !== false || preg_match('/<[a-z!\/][^>]*>/i', $text)) {
            $text = preg_replace('/<\s*(br|\/p|\/div|\/tr|\/li)[^>]*>/i', "\n", $text);
            $text = strip_tags($text);
            $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        // Forwarded mails often prefix every line with quote markers.
        $text = preg_replace('/^[ \t>]+/m', '', $text);
        // Collapse all whitespace including non-breaking spaces.
        $collapsed = preg_replace('/[\s\x{00A0}]+/u', ' ', $text);
        if ($collapsed === null) {
            $collapsed = preg_replace('/\s+/', ' ', $text);
        }

        return trim((string) $collapsed);
    }

    /**
     * Finds the text parts of a raw MIME body, decoded to UTF-8. The top-level headers are
     * usually missing (the mail client only hands over the body), so the boundary is taken from
     * the first boundary line. Nested multiparts and attached mails are followed.
     *
     * @return array[] list of ['type' => string, 'body' => string]
     */
    private static function MimeParts(string $raw, int $depth = 0): array
    {
        if ($depth > 6) {
            return [];
        }
        // A complete mail or a single part: a header block, a blank line, then the body.
        if (preg_match('/\A\s*(?:[A-Za-z][A-Za-z0-9-]*:[^\r\n]*\r?\n(?:[ \t][^\r\n]*\r?\n)*)+\r?\n/', $raw)) {
            return self::PartsFromEntity(ltrim($raw), $depth);
        }
        if (!preg_match('/^--([^\s]{3,})[ \t]*\r?\n(?=[A-Za-z][A-Za-z-]*:)/m', $raw, $match)) {
            return [];
        }

        $segments = preg_split('/^--' . preg_quote($match[1], '/') . '(?:--)?[ \t]*\r?$/m', $raw);
        if ($segments === false) {
            return [];
        }
        array_shift($segments); // text before the first boundary

        $parts = [];
        foreach ($segments as $segment) {
            $segment = ltrim($segment, "\r\n");
            if (trim($segment) !== '') {
                $parts = array_merge($parts, self::PartsFromEntity($segment, $depth));
            }
        }

        return $parts;
    }

    private static function PartsFromEntity(string $entity, int $depth): array
    {
        $split = preg_split('/\r?\n\r?\n/', $entity, 2);
        $headerBlock = $split[0];
        $body = $split[1] ?? '';
        if (!preg_match('/\A[A-Za-z][A-Za-z0-9-]*:/', $headerBlock)) {
            $headerBlock = '';
            $body = $entity;
        }

        $headers = self::ParseHeaders($headerBlock);
        $contentType = $headers['content-type'] ?? 'text/plain';
        $type = strtolower(trim(explode(';', $contentType)[0]));

        if (strpos($type, 'multipart/') === 0) {
            return self::MimeParts($body, $depth + 1);
        }
        if ($type === 'message/rfc822') {
            return self::PartsFromEntity(ltrim($body), $depth + 1);
        }
        if (strpos($type, 'text/') !== 0) {
            return []; // attachments such as images or PDFs
        }

        $encoding = strtolower(trim($headers['content-transfer-encoding'] ?? ''));
        if ($encoding === 'quoted-printable') {
            $body = quoted_printable_decode($body);
        } elseif ($encoding === 'base64') {
            $body = (string) base64_decode((string) preg_replace('/\s+/', '', $body));
        }

        $charset = preg_match('/charset\s*=\s*"?([^";\s]+)/i', $contentType, $match) ? strtolower($match[1]) : '';
        if (in_array($charset, ['iso-8859-1', 'iso-8859-15', 'latin1', 'windows-1252', 'cp1252'], true)) {
            $body = self::Latin1ToUtf8($body);
        }

        return [['type' => $type, 'body' => $body]];
    }

    /**
     * @return string[] lower case header name => unfolded value
     */
    private static function ParseHeaders(string $block): array
    {
        $headers = [];
        $unfolded = preg_replace('/\r?\n[ \t]+/', ' ', $block);
        foreach (preg_split('/\r?\n/', (string) $unfolded) as $line) {
            $position = strpos($line, ':');
            if ($position !== false && $position > 0) {
                $headers[strtolower(trim(substr($line, 0, $position)))] = trim(substr($line, $position + 1));
            }
        }

        return $headers;
    }

    /**
     * Bodies in a legacy 8-bit charset (ISO-8859-1) are converted; valid UTF-8 stays untouched.
     */
    private static function ToUtf8(string $text): string
    {
        if (preg_match('//u', $text)) {
            return $text;
        }

        return self::Latin1ToUtf8($text);
    }

    public static function Latin1ToUtf8(string $text): string
    {
        return (string) preg_replace_callback('/[\x80-\xFF]/', function (array $match): string {
            $byte = ord($match[0]);

            return chr(0xC0 | ($byte >> 6)) . chr(0x80 | ($byte & 0x3F));
        }, $text);
    }

    /**
     * Understands "1500", "1.500", "1,500.5" and "1.500,5" (last separator is the decimal one,
     * a lone dot followed by exactly three digits is a thousands separator).
     */
    public static function ParseNumber(string $value): ?float
    {
        $value = rtrim(trim($value), '.,');
        if ($value === '') {
            return null;
        }

        $hasComma = strpos($value, ',') !== false;
        $hasDot = strpos($value, '.') !== false;

        if ($hasComma && $hasDot) {
            if (strrpos($value, ',') > strrpos($value, '.')) {
                $value = str_replace(['.', ','], ['', '.'], $value);
            } else {
                $value = str_replace(',', '', $value);
            }
        } elseif ($hasComma) {
            $value = str_replace(',', '.', $value);
        } elseif ($hasDot && preg_match('/^\d{1,3}(\.\d{3})+$/', $value)) {
            $value = str_replace('.', '', $value);
        }

        return is_numeric($value) ? (float) $value : null;
    }

    private static function BuildTimestamp(int $year, int $month, int $day, int $hour, int $minute, int $second, ?DateTimeZone $timeZone): ?int
    {
        if (!checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $second > 59) {
            return null;
        }
        if ($timeZone === null) {
            $timeZone = new DateTimeZone(date_default_timezone_get());
        }
        $date = new DateTime('now', $timeZone);
        $date->setDate($year, $month, $day);
        $date->setTime($hour, $minute, $second);

        return $date->getTimestamp();
    }
}

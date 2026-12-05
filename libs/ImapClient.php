<?php

declare(strict_types=1);

class TankLevelImapException extends RuntimeException
{
}

class TankLevelImapAuthException extends TankLevelImapException
{
}

class TankLevelImapFolderException extends TankLevelImapException
{
}

/**
 * Small read-only IMAP client on plain sockets. It only ever sends these commands: AUTHENTICATE/LOGIN,
 * STARTTLS, LIST, EXAMINE (read-only), UID SEARCH, UID FETCH with BODY.PEEK and LOGOUT. It never
 * selects a folder for writing and never changes flags, moves, copies or deletes anything.
 * The password is only written to the socket and is never part of an exception message.
 */
class TankLevelImapClient
{
    public const SECURITY_NONE = 0;
    public const SECURITY_SSL = 1;
    public const SECURITY_STARTTLS = 2;

    private const MAX_LITERAL_BYTES = 33554432;
    private const FETCH_CHUNK = 100;
    private const HEADER_FIELDS = 'FROM TO CC SUBJECT DELIVERED-TO X-ORIGINAL-TO ENVELOPE-TO';

    private $host;
    private $port;
    private $security;
    private $verifyPeer;
    private $timeout;
    private $stream = null;
    private $counter = 0;
    private $debug = null;

    public function __construct(string $host, int $port, int $security, bool $verifyPeer, int $timeoutSeconds = 15)
    {
        $this->host = $host;
        $this->port = $port;
        $this->security = $security;
        $this->verifyPeer = $verifyPeer;
        $this->timeout = max(1, $timeoutSeconds);
    }

    /**
     * @param callable|null $debug function (string $topic, string $text) for diagnostic output; never receives the password
     */
    public function SetDebug(?callable $debug): void
    {
        $this->debug = $debug;
    }

    private function Debug(string $text): void
    {
        if ($this->debug !== null) {
            call_user_func($this->debug, 'Imap', $text);
        }
    }

    public function Connect(): void
    {
        $names = [self::SECURITY_NONE => 'no encryption', self::SECURITY_SSL => 'SSL/TLS', self::SECURITY_STARTTLS => 'STARTTLS'];
        $this->Debug(sprintf('Connecting to %s:%d (%s)', $this->host, $this->port, $names[$this->security] ?? 'unknown'));
        $scheme = $this->security === self::SECURITY_SSL ? 'ssl' : 'tcp';
        $context = stream_context_create([
            'ssl' => [
                'verify_peer'       => $this->verifyPeer,
                'verify_peer_name'  => $this->verifyPeer,
                'allow_self_signed' => !$this->verifyPeer,
                'SNI_enabled'       => true,
                'peer_name'         => $this->host,
            ],
        ]);

        $errorNumber = 0;
        $errorText = '';
        $stream = @stream_socket_client($scheme . '://' . $this->host . ':' . $this->port, $errorNumber, $errorText, $this->timeout, STREAM_CLIENT_CONNECT, $context);
        if ($stream === false) {
            $this->Debug('Connection failed: ' . ($errorText !== '' ? $errorText : 'error ' . $errorNumber));
            throw new TankLevelImapException('Cannot connect: ' . ($errorText !== '' ? $errorText : 'error ' . $errorNumber));
        }
        stream_set_timeout($stream, $this->timeout);
        $this->stream = $stream;

        $greeting = $this->ReadLine();
        if (stripos($greeting, '* OK') !== 0 && stripos($greeting, '* PREAUTH') !== 0) {
            throw new TankLevelImapException('Unexpected greeting from the server');
        }
        $this->Debug('Connected, server greeting: ' . substr(trim($greeting), 0, 120));

        if ($this->security === self::SECURITY_STARTTLS) {
            $this->Command('STARTTLS');
            if (!@stream_socket_enable_crypto($this->stream, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                $this->Debug('TLS handshake failed (certificate not accepted or no TLS support)');
                throw new TankLevelImapException('TLS handshake failed');
            }
            $this->Debug('Encryption started (STARTTLS)');
        }
    }

    public function Login(string $user, string $password): void
    {
        $this->Debug('Logging in as ' . $user . ' (AUTHENTICATE PLAIN)');
        $tag = $this->NextTag();
        $this->Write($tag . ' AUTHENTICATE PLAIN');
        $response = $this->ReadResponses($tag, true);
        if ($response['continuation']) {
            $this->Write(base64_encode("\0" . $user . "\0" . $password));
            $response = $this->ReadResponses($tag);
        }
        if ($response['status'] === 'OK') {
            $this->Debug('Login accepted');

            return;
        }
        $this->Debug('AUTHENTICATE PLAIN was refused (' . $response['text'] . '), trying LOGIN');

        // Fall back to LOGIN for servers without AUTH=PLAIN.
        $tag = $this->NextTag();
        $this->Write($tag . ' LOGIN ' . $this->Quote($user) . ' ' . $this->Quote($password));
        $response = $this->ReadResponses($tag);
        if ($response['status'] !== 'OK') {
            $this->Debug('Login refused: ' . $response['text']);
            throw new TankLevelImapAuthException('Login failed: ' . $response['text']);
        }
        $this->Debug('Login accepted');
    }

    /**
     * Opens a folder read-only.
     *
     * @return array ['UidValidity' => int, 'Exists' => int]
     */
    public function Examine(string $folder): array
    {
        $tag = $this->NextTag();
        $this->Write($tag . ' EXAMINE ' . $this->Quote($this->EncodeFolder($folder)));
        $response = $this->ReadResponses($tag);
        if ($response['status'] !== 'OK') {
            $this->Debug(sprintf('Folder "%s" cannot be opened: %s', $folder, $response['text']));
            throw new TankLevelImapFolderException('Folder not readable: ' . $response['text']);
        }

        $state = ['UidValidity' => 0, 'Exists' => 0];
        foreach ($response['untagged'] as $item) {
            if (preg_match('/^\* (\d+) EXISTS/i', $item['text'], $match)) {
                $state['Exists'] = (int) $match[1];
            }
            if (preg_match('/\[UIDVALIDITY (\d+)\]/i', $item['text'], $match)) {
                $state['UidValidity'] = (int) $match[1];
            }
        }
        $this->Debug(sprintf('Folder "%s" opened read-only (EXAMINE): %d mails, UIDVALIDITY %d', $folder, $state['Exists'], $state['UidValidity']));

        return $state;
    }

    /**
     * @return int[] ascending UIDs that are greater than $uid
     */
    public function UidSearchAfter(int $uid): array
    {
        // "n:*" always includes the newest mail, even if its UID is smaller than n, so filter again.
        $untagged = $this->Command('UID SEARCH UID ' . ($uid + 1) . ':*');
        $found = [];
        foreach ($untagged as $item) {
            if (preg_match('/^\* SEARCH((?: \d+)*)/i', $item['text'], $match)) {
                foreach (preg_split('/\s+/', trim($match[1])) as $number) {
                    if ($number !== '' && (int) $number > $uid) {
                        $found[(int) $number] = (int) $number;
                    }
                }
            }
        }
        ksort($found);
        $this->Debug(sprintf('UID SEARCH after UID %d: %d mail(s)%s', $uid, count($found), count($found) > 0 ? ', UIDs ' . $this->Range(array_values($found)) : ''));

        return array_values($found);
    }

    /**
     * Fetches flags and the interesting header lines without marking the mails as read.
     *
     * @param int[] $uids
     * @return array uid => ['Flags' => string[], 'Header' => string]
     */
    public function FetchMeta(array $uids): array
    {
        $result = [];
        foreach (array_chunk(array_values($uids), self::FETCH_CHUNK) as $chunk) {
            $untagged = $this->Command('UID FETCH ' . implode(',', $chunk) . ' (UID FLAGS BODY.PEEK[HEADER.FIELDS (' . self::HEADER_FIELDS . ')])');
            foreach ($untagged as $item) {
                if (!preg_match('/^\* \d+ FETCH/i', $item['text']) || !preg_match('/\bUID (\d+)/i', $item['text'], $uidMatch)) {
                    continue;
                }
                $flags = [];
                if (preg_match('/FLAGS \(([^)]*)\)/i', $item['text'], $flagMatch) && trim($flagMatch[1]) !== '') {
                    $flags = preg_split('/\s+/', trim($flagMatch[1]));
                }
                $result[(int) $uidMatch[1]] = ['Flags' => $flags, 'Header' => $item['literals'][0] ?? ''];
            }
        }
        $this->Debug(sprintf('Headers and flags fetched for %d of %d mail(s)', count($result), count($uids)));

        return $result;
    }

    /**
     * Fetches the complete raw mail without setting the \Seen flag.
     */
    public function FetchBody(int $uid): string
    {
        $untagged = $this->Command('UID FETCH ' . $uid . ' (BODY.PEEK[])');
        foreach ($untagged as $item) {
            if (preg_match('/^\* \d+ FETCH/i', $item['text']) && isset($item['literals'][0])
                && (!preg_match('/\bUID (\d+)/i', $item['text'], $match) || (int) $match[1] === $uid)) {
                $this->Debug(sprintf('UID %d: %d bytes downloaded (BODY.PEEK, mail stays unread)', $uid, strlen($item['literals'][0])));

                return $item['literals'][0];
            }
        }

        $this->Debug(sprintf('UID %d: the server returned no mail text', $uid));
        throw new TankLevelImapException('Mail not available');
    }

    /**
     * @return string[] folder names
     */
    public function ListFolders(): array
    {
        $names = [];
        foreach ($this->Command('LIST "" "*"') as $item) {
            if (preg_match('/^\* LIST \([^)]*\) (?:"(?:[^"\\\\]|\\\\.)*"|NIL) (?:"((?:[^"\\\\]|\\\\.)*)"|(\S+))\s*$/i', $item['text'], $match)) {
                $name = $match[1] !== '' ? stripcslashes($match[1]) : ($match[2] ?? '');
                $names[] = $this->DecodeFolder($name);
            }
        }
        $this->Debug(sprintf('LIST: %d folder(s)', count($names)));

        return $names;
    }

    public function Logout(): void
    {
        if ($this->stream === null) {
            return;
        }
        try {
            $tag = $this->NextTag();
            $this->Write($tag . ' LOGOUT');
            $this->ReadResponses($tag);
        } catch (Throwable $e) {
            // The connection is closed anyway.
        }
        @fclose($this->stream);
        $this->stream = null;
    }

    private function Command(string $command): array
    {
        $tag = $this->NextTag();
        $this->Write($tag . ' ' . $command);
        $response = $this->ReadResponses($tag);
        if ($response['status'] !== 'OK') {
            throw new TankLevelImapException($response['status'] . ' ' . $response['text']);
        }

        return $response['untagged'];
    }

    /**
     * @param int[] $uids ascending
     */
    private function Range(array $uids): string
    {
        if (count($uids) <= 6) {
            return implode(', ', $uids);
        }

        return $uids[0] . ' ... ' . $uids[count($uids) - 1];
    }

    private function NextTag(): string
    {
        $this->counter++;

        return 'T' . $this->counter;
    }

    private function Write(string $line): void
    {
        if ($this->stream === null || @fwrite($this->stream, $line . "\r\n") === false) {
            throw new TankLevelImapException('Connection lost while writing');
        }
    }

    /**
     * Reads untagged responses until the tagged answer (or, if allowed, a continuation request) arrives.
     */
    private function ReadResponses(string $tag, bool $allowContinuation = false): array
    {
        $untagged = [];
        while (true) {
            $line = $this->ReadLine();
            if (strncmp($line, $tag . ' ', strlen($tag) + 1) === 0) {
                if (!preg_match('/^' . preg_quote($tag, '/') . ' (OK|NO|BAD)\b\s*(.*)$/is', $line, $match)) {
                    throw new TankLevelImapException('Unexpected answer from the server');
                }

                return ['status' => strtoupper($match[1]), 'text' => trim($match[2]), 'untagged' => $untagged, 'continuation' => false];
            }
            if ($allowContinuation && isset($line[0]) && $line[0] === '+') {
                return ['status' => '+', 'text' => trim(substr($line, 1)), 'untagged' => $untagged, 'continuation' => true];
            }
            if (strncmp($line, '* ', 2) === 0) {
                $untagged[] = $this->ReadUntagged($line);
            }
        }
    }

    /**
     * Reads one untagged response including literals. Literals are replaced in the text by a
     * marker and returned separately, so header contents can never be mistaken for protocol text.
     */
    private function ReadUntagged(string $line): array
    {
        $text = '';
        $literals = [];
        while (true) {
            if (preg_match('/\{(\d+)\+?\}\r?\n$/', $line, $match)) {
                $text .= substr($line, 0, strlen($line) - strlen($match[0])) . "\x01" . count($literals) . "\x02";
                $literals[] = $this->ReadBytes((int) $match[1]);
                $line = $this->ReadLine();
                continue;
            }
            $text .= rtrim($line, "\r\n");

            return ['text' => $text, 'literals' => $literals];
        }
    }

    private function ReadLine(): string
    {
        if ($this->stream === null) {
            throw new TankLevelImapException('Not connected');
        }
        $line = fgets($this->stream);
        if ($line === false) {
            $meta = stream_get_meta_data($this->stream);
            throw new TankLevelImapException(!empty($meta['timed_out']) ? 'Timeout while reading' : 'Connection closed by the server');
        }

        return $line;
    }

    private function ReadBytes(int $length): string
    {
        if ($length > self::MAX_LITERAL_BYTES) {
            throw new TankLevelImapException('Mail too large');
        }
        $data = '';
        while (strlen($data) < $length) {
            $chunk = fread($this->stream, $length - strlen($data));
            if ($chunk === false || $chunk === '') {
                $meta = stream_get_meta_data($this->stream);
                throw new TankLevelImapException(!empty($meta['timed_out']) ? 'Timeout while reading' : 'Connection closed by the server');
            }
            $data .= $chunk;
        }

        return $data;
    }

    private function Quote(string $value): string
    {
        if (preg_match('/[\r\n\0]/', $value)) {
            throw new TankLevelImapException('Invalid character in a value');
        }

        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
    }

    private function EncodeFolder(string $name): string
    {
        if (preg_match('/^[\x20-\x7E]*$/', $name)) {
            return $name;
        }
        if (function_exists('mb_convert_encoding')) {
            return mb_convert_encoding($name, 'UTF7-IMAP', 'UTF-8');
        }

        throw new TankLevelImapException('Folder names with special characters need the mbstring extension');
    }

    private function DecodeFolder(string $name): string
    {
        if (strpos($name, '&') !== false && function_exists('mb_convert_encoding')) {
            return mb_convert_encoding($name, 'UTF-8', 'UTF7-IMAP');
        }

        return $name;
    }
}

/**
 * Reads header blocks and builds the mail description the filters work on.
 */
class TankLevelMailHeaders
{
    /**
     * @param string[] $flags
     * @return array ['UID', 'SenderAddress', 'SenderName', 'Subject', 'Recipient', 'Flags']
     */
    public static function Describe(int $uid, array $flags, string $headerBlock): array
    {
        $headers = self::Parse($headerBlock);

        $from = self::Decode($headers['from'] ?? '');
        $name = '';
        $address = trim($from);
        if (preg_match('/^(.*?)<([^>]*)>/s', $from, $match)) {
            $name = trim($match[1], " \t\"'");
            $address = trim($match[2]);
        }

        $recipients = [];
        foreach (['to', 'cc', 'delivered-to', 'x-original-to', 'envelope-to'] as $field) {
            if (isset($headers[$field])) {
                $recipients[] = self::Decode($headers[$field]);
            }
        }

        return [
            'UID'           => $uid,
            'SenderAddress' => $address,
            'SenderName'    => $name,
            'Subject'       => self::Decode($headers['subject'] ?? ''),
            'Recipient'     => implode(' ', $recipients),
            'Flags'         => $flags,
        ];
    }

    /**
     * @return string[] lower case header name => unfolded value (repeated headers are joined by a space)
     */
    public static function Parse(string $block): array
    {
        $headers = [];
        $unfolded = preg_replace('/\r?\n[ \t]+/', ' ', $block);
        foreach (preg_split('/\r?\n/', (string) $unfolded) as $line) {
            $position = strpos($line, ':');
            if ($position === false || $position === 0) {
                continue;
            }
            $name = strtolower(trim(substr($line, 0, $position)));
            $value = trim(substr($line, $position + 1));
            $headers[$name] = isset($headers[$name]) ? $headers[$name] . ' ' . $value : $value;
        }

        return $headers;
    }

    /**
     * Decodes RFC 2047 encoded words ("=?UTF-8?Q?F=C3=BCllstand?=") to UTF-8.
     */
    public static function Decode(string $value): string
    {
        if (strpos($value, '=?') === false) {
            return $value;
        }
        // Whitespace between two encoded words is not part of the text.
        $value = (string) preg_replace('/\?=\s+=\?/', '?==?', $value);

        return (string) preg_replace_callback('/=\?([^?\s]+)\?([bBqQ])\?([^?]*)\?=/', function (array $match): string {
            if (strtoupper($match[2]) === 'B') {
                $text = (string) base64_decode($match[3]);
            } else {
                $text = quoted_printable_decode(str_replace('_', ' ', $match[3]));
            }
            $charset = strtolower($match[1]);
            if ($charset === 'utf-8' || $charset === 'us-ascii') {
                return $text;
            }
            if (in_array($charset, ['iso-8859-1', 'iso-8859-15', 'latin1', 'windows-1252', 'cp1252'], true)) {
                return TankLevelMailParser::Latin1ToUtf8($text);
            }
            if (function_exists('mb_convert_encoding')) {
                $converted = @mb_convert_encoding($text, 'UTF-8', $charset);
                if (is_string($converted)) {
                    return $converted;
                }
            }

            return $text;
        }, $value);
    }
}

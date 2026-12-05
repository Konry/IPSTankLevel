<?php

declare(strict_types=1);

require_once __DIR__ . '/ImapClient.php';

/**
 * Where the mails come from. Both sources only ever read.
 */
interface TankLevelMailSource
{
    /**
     * Connects and prepares reading.
     *
     * @return array ['UidValidity' => int] (0 if the source has no such thing)
     */
    public function Open(): array;

    /**
     * @return int number of mails with a UID greater than $afterUid, matching or not
     */
    public function CountAfter(int $afterUid): int;

    /**
     * @return array[] up to $limit mails with a UID greater than $afterUid, ascending, each with
     *                 UID, SenderAddress, SenderName, Subject, Recipient and Flags
     */
    public function ListMeta(int $afterUid, int $limit): array;

    /**
     * @return array ['Text' => string, 'ContentType' => string]
     */
    public function FetchBody(int $uid): array;

    public function Close(): void;
}

/**
 * Reads through Symcon's built-in IMAP instance (it only sees the inbox of its account).
 */
class TankLevelSymconImapSource implements TankLevelMailSource
{
    private $instanceID;
    private $mails = [];
    private $debug;

    /**
     * @param callable|null $debug function (string $topic, string $text)
     */
    public function __construct(int $instanceID, ?callable $debug = null)
    {
        $this->instanceID = $instanceID;
        $this->debug = $debug;
    }

    public function Open(): array
    {
        $list = self::Quiet(function () {
            return IMAP_GetCachedMails($this->instanceID);
        });
        if (!is_array($list)) {
            throw new TankLevelImapException('Unexpected answer from the IMAP instance');
        }

        $this->mails = [];
        foreach ($list as $mail) {
            $uid = (int) ($mail['UID'] ?? 0);
            if ($uid > 0) {
                $mail['UID'] = $uid;
                $this->mails[$uid] = $mail;
            }
        }
        ksort($this->mails);
        if ($this->debug !== null) {
            call_user_func($this->debug, 'Imap', sprintf('Symcon IMAP instance %d: %d mail(s) in its cache', $this->instanceID, count($this->mails)));
        }

        return ['UidValidity' => 0];
    }

    public function CountAfter(int $afterUid): int
    {
        $count = 0;
        foreach (array_keys($this->mails) as $uid) {
            if ($uid > $afterUid) {
                $count++;
            }
        }

        return $count;
    }

    public function ListMeta(int $afterUid, int $limit): array
    {
        $result = [];
        foreach ($this->mails as $uid => $mail) {
            if ($uid > $afterUid) {
                $result[] = $mail;
                if (count($result) >= $limit) {
                    break;
                }
            }
        }

        return $result;
    }

    public function FetchBody(int $uid): array
    {
        $mail = self::Quiet(function () use ($uid) {
            return IMAP_GetMailEx($this->instanceID, (string) $uid);
        });
        if (!is_array($mail)) {
            throw new TankLevelImapException('Mail not available');
        }

        $text = (string) ($mail['Text'] ?? '');
        $type = (string) ($mail['ContentType'] ?? '');
        if ($this->debug !== null) {
            call_user_func($this->debug, 'Imap', sprintf('UID %d: %d bytes of text received, content type "%s"', $uid, strlen($text), $type));
        }

        return ['Text' => $text, 'ContentType' => $type];
    }

    public function Close(): void
    {
    }

    /**
     * Symcon raises warnings ("alerts") when an instance or mail is missing; turn them into exceptions.
     */
    private static function Quiet(callable $call)
    {
        set_error_handler(function (int $number, string $message): bool {
            throw new TankLevelImapException($message);
        });
        try {
            return $call();
        } finally {
            restore_error_handler();
        }
    }
}

/**
 * Reads one folder of an IMAP account over its own read-only connection.
 */
class TankLevelDirectImapSource implements TankLevelMailSource
{
    private $settings;
    private $client = null;
    private $pending = null;

    /**
     * @param array $settings Host, Port, Security, VerifyPeer, User, Password, Folder, optional Debug (function (string $topic, string $text))
     */
    public function __construct(array $settings)
    {
        $this->settings = $settings;
    }

    public function Open(): array
    {
        $client = new TankLevelImapClient(
            (string) $this->settings['Host'],
            (int) $this->settings['Port'],
            (int) $this->settings['Security'],
            (bool) $this->settings['VerifyPeer']
        );
        $client->SetDebug($this->settings['Debug'] ?? null);
        $client->Connect();
        $this->client = $client;
        $client->Login((string) $this->settings['User'], (string) $this->settings['Password']);
        $state = $client->Examine((string) $this->settings['Folder']);
        $this->pending = null;

        return ['UidValidity' => $state['UidValidity']];
    }

    public function CountAfter(int $afterUid): int
    {
        if ($this->pending === null) {
            $this->pending = $this->client->UidSearchAfter($afterUid);
        }

        return count(array_filter($this->pending, function (int $uid) use ($afterUid): bool {
            return $uid > $afterUid;
        }));
    }

    public function ListMeta(int $afterUid, int $limit): array
    {
        if ($this->pending === null) {
            $this->pending = $this->client->UidSearchAfter($afterUid);
        }
        $uids = array_slice(array_values(array_filter($this->pending, function (int $uid) use ($afterUid): bool {
            return $uid > $afterUid;
        })), 0, $limit);
        if (count($uids) === 0) {
            return [];
        }

        $meta = $this->client->FetchMeta($uids);
        $result = [];
        foreach ($uids as $uid) {
            if (isset($meta[$uid])) {
                $result[] = TankLevelMailHeaders::Describe($uid, $meta[$uid]['Flags'], $meta[$uid]['Header']);
            }
        }

        return $result;
    }

    public function FetchBody(int $uid): array
    {
        return ['Text' => $this->client->FetchBody($uid), 'ContentType' => ''];
    }

    /**
     * @return string[] all folder names of the account
     */
    public function ListFolders(): array
    {
        $client = new TankLevelImapClient(
            (string) $this->settings['Host'],
            (int) $this->settings['Port'],
            (int) $this->settings['Security'],
            (bool) $this->settings['VerifyPeer']
        );
        $client->SetDebug($this->settings['Debug'] ?? null);
        $client->Connect();
        try {
            $client->Login((string) $this->settings['User'], (string) $this->settings['Password']);

            return $client->ListFolders();
        } finally {
            $client->Logout();
        }
    }

    public function Close(): void
    {
        if ($this->client !== null) {
            $this->client->Logout();
            $this->client = null;
        }
    }
}

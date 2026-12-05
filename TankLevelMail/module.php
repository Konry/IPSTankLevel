<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/MailParser.php';
require_once __DIR__ . '/../libs/MailSources.php';

class TankLevelMail extends IPSModule
{
    private const ARCHIVE_MODULE_ID = '{43192F0B-135B-4CE7-A0A7-1475603F3060}';
    private const FAST_POLL_MS = 2000;
    private const TIME_BUDGET_SECONDS = 8.0;
    private const META_CHUNK = 200;
    private const SOURCE_ACCOUNT = 0;
    private const SOURCE_SYMCON = 1;

    public function Create()
    {
        parent::Create();

        $this->RegisterPropertyInteger('Source', self::SOURCE_ACCOUNT);
        $this->RegisterPropertyString('ImapHost', '');
        $this->RegisterPropertyInteger('ImapPort', 993);
        $this->RegisterPropertyInteger('ImapSecurity', TankLevelImapClient::SECURITY_SSL);
        $this->RegisterPropertyBoolean('ImapVerifyPeer', true);
        $this->RegisterPropertyString('ImapUser', '');
        $this->RegisterPropertyString('ImapPassword', '');
        $this->RegisterPropertyString('ImapFolder', 'INBOX');
        $this->RegisterPropertyInteger('ImapInstanceID', 0);
        $this->RegisterPropertyString('SenderFilter', '');
        $this->RegisterPropertyString('SubjectFilter', '');
        $this->RegisterPropertyString('RecipientFilter', '');
        $this->RegisterPropertyString('KeywordFilter', '');
        $this->RegisterPropertyInteger('PollSeconds', 10800);
        $this->RegisterPropertyInteger('MaxMailsPerRun', 50);
        $this->RegisterPropertyBoolean('WriteArchive', true);

        $this->RegisterAttributeInteger('LastUID', 0);
        $this->RegisterAttributeInteger('UidValidity', 0);
        $this->RegisterAttributeString('ConfigHash', '');
        $this->RegisterAttributeBoolean('NeedsReaggregate', false);

        $this->RegisterTimer('Poll', 0, 'TLM_Poll($_IPS[\'TARGET\']);');

        $this->EnsureProfile('TankLevelMail.Percent', ' %', 100.0, 'Gauge');
        $this->EnsureProfile('TankLevelMail.Liters', ' l', 0.0, 'Drops');
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        $this->RegisterVariableFloat('Percent', 'Fill level', 'TankLevelMail.Percent', 10);
        $this->RegisterVariableFloat('Liters', 'Volume', 'TankLevelMail.Liters', 20);
        $this->RegisterVariableFloat('Capacity', 'Capacity', 'TankLevelMail.Liters', 30);
        $this->RegisterVariableInteger('MeasuredAt', 'Measured at', '~UnixTimestamp', 40);

        if (IPS_GetKernelRunlevel() != KR_READY) {
            $this->RegisterMessage(0, IPS_KERNELSTARTED);
            return;
        }

        if (!$this->ConfigurationComplete()) {
            $this->SetTimerInterval('Poll', 0);
            $this->ChangeStatus(104);
            return;
        }

        // Another source, folder or filter may match different mails, so start over.
        // The password is not part of this on purpose.
        $hash = md5(implode('|', [
            $this->ReadPropertyInteger('Source'),
            $this->ReadPropertyInteger('ImapInstanceID'),
            strtolower(trim($this->ReadPropertyString('ImapHost'))),
            $this->ReadPropertyInteger('ImapPort'),
            $this->ReadPropertyString('ImapUser'),
            $this->ReadPropertyString('ImapFolder'),
            strtolower(trim($this->ReadPropertyString('SenderFilter'))),
            strtolower(trim($this->ReadPropertyString('SubjectFilter'))),
            strtolower(trim($this->ReadPropertyString('RecipientFilter'))),
            strtolower(trim($this->ReadPropertyString('KeywordFilter'))),
        ]));
        if ($hash !== $this->ReadAttributeString('ConfigHash')) {
            $this->WriteAttributeString('ConfigHash', $hash);
            $this->WriteAttributeInteger('LastUID', 0);
            $this->WriteAttributeInteger('UidValidity', 0);
        }

        $this->ChangeStatus(102);
        $this->GetArchiveID();
        $this->SetTimerInterval('Poll', self::FAST_POLL_MS);
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        parent::MessageSink($TimeStamp, $SenderID, $Message, $Data);

        if ($Message == IPS_KERNELSTARTED) {
            $this->ApplyChanges();
        }
    }

    /**
     * Reads new mails from the mail source. Called by the timer and by the form button.
     */
    public function Poll()
    {
        if (!$this->ConfigurationComplete()) {
            $this->SendDebug('Poll', 'Not configured: host, user and password (or the IMAP instance) are missing, nothing to do', 0);
            $this->SetTimerInterval('Poll', 0);
            $this->ChangeStatus(104);
            return;
        }

        $fromAccount = $this->ReadPropertyInteger('Source') !== self::SOURCE_SYMCON;
        $this->SendDebug('Poll', sprintf(
            'Run started. Source: %s%s. Saved position: UID %d (UIDVALIDITY %d). At most %d mail(s) per run.',
            $fromAccount ? 'IMAP account' : 'Symcon IMAP instance',
            $fromAccount ? ', folder "' . $this->FolderName() . '"' : '',
            $this->ReadAttributeInteger('LastUID'),
            $this->ReadAttributeInteger('UidValidity'),
            max(1, $this->ReadPropertyInteger('MaxMailsPerRun'))
        ), 0);

        $more = false;
        try {
            $more = $this->ProcessMailbox();
            $this->ChangeStatus(102);
        } catch (TankLevelImapAuthException $e) {
            $this->SendDebug('Poll', 'Error (login): ' . $e->getMessage(), 0);
            $this->ChangeStatus(202);
        } catch (TankLevelImapFolderException $e) {
            $this->SendDebug('Poll', 'Error (folder): ' . $e->getMessage(), 0);
            $this->ChangeStatus(203);
        } catch (Throwable $e) {
            $this->SendDebug('Poll', 'Error: ' . $e->getMessage(), 0);
            $this->ChangeStatus(201);
        }

        $seconds = max(60, $this->ReadPropertyInteger('PollSeconds'));
        $this->SetTimerInterval('Poll', $more ? self::FAST_POLL_MS : $seconds * 1000);
        $this->SendDebug('Poll', sprintf(
            'Run finished, status %d. %s',
            $this->GetStatus(),
            $more ? 'More mails are waiting, next run in 2 s.' : sprintf('Next check in %d s.', $seconds)
        ), 0);
    }

    /**
     * Forgets which mails were seen and reads the whole folder again. Readings that are
     * already in the archive are skipped, so this is safe to repeat.
     */
    public function Rescan()
    {
        $this->WriteAttributeInteger('LastUID', 0);
        $this->SetTimerInterval('Poll', self::FAST_POLL_MS);
    }

    /**
     * Lists the folders of the IMAP account, to find the exact folder name.
     */
    public function ListFolders(): string
    {
        if ($this->ReadPropertyInteger('Source') !== self::SOURCE_ACCOUNT) {
            return 'Only available for the IMAP account source';
        }
        if (!$this->ConfigurationComplete()) {
            return 'Host, user and password are needed';
        }
        $source = $this->CreateSource();
        if (!($source instanceof TankLevelDirectImapSource)) {
            return 'Only available for the IMAP account source';
        }
        try {
            $names = $source->ListFolders();
        } catch (TankLevelImapAuthException $e) {
            return 'Login failed';
        } catch (Throwable $e) {
            return 'Mail source not readable';
        }

        return count($names) > 0 ? implode("\n", $names) : 'No folders';
    }

    /**
     * Lists which flag combinations the mail source reports and how many mails carry each one.
     */
    public function DescribeFlags(): string
    {
        if (!$this->ConfigurationComplete()) {
            return 'Mail source is not configured';
        }
        $source = $this->CreateSource();
        try {
            $source->Open();
            $mails = $source->ListMeta(0, 500);
        } catch (TankLevelImapAuthException $e) {
            return 'Login failed';
        } catch (TankLevelImapFolderException $e) {
            return 'Folder not found';
        } catch (Throwable $e) {
            return 'Mail source not readable';
        } finally {
            $source->Close();
        }
        if (count($mails) === 0) {
            return 'No mails found';
        }

        $counts = [];
        foreach ($mails as $mail) {
            $flags = $mail['Flags'] ?? '';
            $key = trim(is_array($flags) ? implode(' ', $flags) : (string) $flags);
            $key = $key === '' ? '(no flags)' : $key;
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }
        arsort($counts);

        $lines = [sprintf('%d mails, flags as reported:', count($mails))];
        foreach (array_slice($counts, 0, 20, true) as $key => $count) {
            $lines[] = $key . ': ' . $count;
        }

        return implode("\n", $lines);
    }

    protected function CreateSource(): TankLevelMailSource
    {
        $debug = function (string $topic, string $text): void {
            $this->SendDebug($topic, $text, 0);
        };

        if ($this->ReadPropertyInteger('Source') === self::SOURCE_SYMCON) {
            return new TankLevelSymconImapSource($this->ReadPropertyInteger('ImapInstanceID'), $debug);
        }

        $security = $this->ReadPropertyInteger('ImapSecurity');
        $port = $this->ReadPropertyInteger('ImapPort');
        if ($port <= 0) {
            $port = $security === TankLevelImapClient::SECURITY_SSL ? 993 : 143;
        }

        return new TankLevelDirectImapSource([
            'Host'       => trim($this->ReadPropertyString('ImapHost')),
            'Port'       => $port,
            'Security'   => $security,
            'VerifyPeer' => $this->ReadPropertyBoolean('ImapVerifyPeer'),
            'User'       => $this->ReadPropertyString('ImapUser'),
            'Password'   => $this->ReadPropertyString('ImapPassword'),
            'Folder'     => $this->FolderName(),
            'Debug'      => $debug,
        ]);
    }

    private function FolderName(): string
    {
        $folder = trim($this->ReadPropertyString('ImapFolder'));

        return $folder === '' ? 'INBOX' : $folder;
    }

    private function ConfigurationComplete(): bool
    {
        if ($this->ReadPropertyInteger('Source') === self::SOURCE_SYMCON) {
            $imap = $this->ReadPropertyInteger('ImapInstanceID');

            return $imap > 0 && IPS_InstanceExists($imap);
        }

        return trim($this->ReadPropertyString('ImapHost')) !== ''
            && trim($this->ReadPropertyString('ImapUser')) !== ''
            && $this->ReadPropertyString('ImapPassword') !== '';
    }

    private function ProcessMailbox(): bool
    {
        $source = $this->CreateSource();
        try {
            $state = $source->Open();
            $this->CheckUidValidity((int) ($state['UidValidity'] ?? 0));

            return $this->ReadMails($source);
        } finally {
            $source->Close();
        }
    }

    /**
     * A new UIDVALIDITY means the server renumbered the folder, so the remembered position is useless.
     */
    private function CheckUidValidity(int $validity): void
    {
        if ($validity <= 0) {
            return;
        }
        $stored = $this->ReadAttributeInteger('UidValidity');
        if ($stored !== $validity) {
            if ($stored !== 0) {
                $this->WriteAttributeInteger('LastUID', 0);
                $this->LogMessage('The mail folder was renumbered by the server, all mails are read again', KL_MESSAGE);
            }
            $this->WriteAttributeInteger('UidValidity', $validity);
        }
    }

    private function ReadMails(TankLevelMailSource $source): bool
    {
        $lastUid = $this->ReadAttributeInteger('LastUID');
        $sender = $this->SplitFilter($this->ReadPropertyString('SenderFilter'));
        $subject = $this->SplitFilter($this->ReadPropertyString('SubjectFilter'));
        $recipient = $this->SplitFilter($this->ReadPropertyString('RecipientFilter'));
        $keyword = $this->SplitFilter($this->ReadPropertyString('KeywordFilter'));

        $limit = max(1, $this->ReadPropertyInteger('MaxMailsPerRun'));
        $started = microtime(true);
        $readings = [];
        $handled = 0;
        $looked = 0;
        $reachedUid = $lastUid;
        $more = false;
        $failure = null;

        $pending = $source->CountAfter($lastUid);
        $this->SendDebug('Mails', sprintf('%d mail(s) in the folder are newer than the saved position (UID %d) and still have to be looked at', $pending, $lastUid), 0);
        $this->SendDebug('Mails', sprintf(
            'Filters: sender "%s", subject "%s", recipient "%s", keyword "%s" (empty means: not used)',
            implode(' | ', $sender),
            implode(' | ', $subject),
            implode(' | ', $recipient),
            implode(' | ', $keyword)
        ), 0);

        while (true) {
            if ((microtime(true) - $started) > self::TIME_BUDGET_SECONDS) {
                $this->SendDebug('Mails', sprintf('Time budget of %d s for this run is used up, the rest follows in the next run', self::TIME_BUDGET_SECONDS), 0);
                $more = true;
                break;
            }
            $mails = $source->ListMeta($reachedUid, self::META_CHUNK);
            $this->SendDebug('Mails', sprintf('Sender, subject and flags received for %d mail(s) after UID %d', count($mails), $reachedUid), 0);
            if (count($mails) === 0) {
                break;
            }
            foreach ($mails as $mail) {
                $uid = (int) $mail['UID'];
                $label = sprintf('UID %d [%s | %s]', $uid, $this->Shorten((string) ($mail['SenderAddress'] ?? '')), $this->Shorten((string) ($mail['Subject'] ?? '')));
                $mismatch = $this->FilterMismatch($mail, $sender, $subject, $recipient, $keyword);
                if ($mismatch === '') {
                    if ($handled >= $limit) {
                        $this->SendDebug('Mails', sprintf('Limit of %d mail(s) per run reached, the rest follows in the next run', $limit), 0);
                        $more = true;
                        break 2;
                    }
                    if ((microtime(true) - $started) > self::TIME_BUDGET_SECONDS) {
                        $this->SendDebug('Mails', sprintf('Time budget of %d s for this run is used up, the rest follows in the next run', self::TIME_BUDGET_SECONDS), 0);
                        $more = true;
                        break 2;
                    }
                    try {
                        $body = $source->FetchBody($uid);
                    } catch (Throwable $e) {
                        $this->SendDebug('Mails', $label . ': mail could not be read (' . $e->getMessage() . '), the position stays in front of it', 0);
                        $failure = $e;
                        break 2;
                    }
                    $handled++;
                    $text = (string) ($body['Text'] ?? '');
                    $parsed = TankLevelMailParser::Parse($text, (string) ($body['ContentType'] ?? ''));
                    if ($parsed !== null) {
                        $readings[] = $parsed;
                        $this->SendDebug('Mails', sprintf(
                            '%s: reading found, measured %s: %s %% = %s l of %s l',
                            $label,
                            date('d.m.Y H:i:s', $parsed['Timestamp']),
                            $this->Number($parsed['Percent']),
                            $this->Number($parsed['Liters']),
                            $this->Number($parsed['Capacity'])
                        ), 0);
                    } else {
                        $this->SendDebug('Mails', sprintf('%s: no tank level reading in the mail text (%d characters), ignored', $label, strlen($text)), 0);
                    }
                } else {
                    $this->SendDebug('Mails', $label . ': skipped, ' . $mismatch, 0);
                }
                $reachedUid = $uid;
                $looked++;
            }
            if (count($mails) < self::META_CHUNK) {
                break;
            }
        }

        $added = $this->StoreReadings($readings);
        $this->WriteAttributeInteger('LastUID', $reachedUid);

        $this->SendDebug('Mails', sprintf(
            'Summary of this run: looked at %d of %d mail(s), downloaded %d, readings found %d, new in the archive %d. Still to look at: %d. Saved position now UID %d.',
            $looked,
            $pending,
            $handled,
            count($readings),
            $added,
            max(0, $pending - $looked),
            $reachedUid
        ), 0);

        if ($added > 0) {
            $this->LogMessage(sprintf('%d new tank level reading(s) stored', $added), KL_MESSAGE);
        }
        if ($failure !== null) {
            throw $failure;
        }
        if (!$more && $this->ReadAttributeBoolean('NeedsReaggregate')) {
            $this->Reaggregate();
        }

        return $more;
    }

    /**
     * Writes readings to the archive at their measurement time and shows the newest one.
     * Before anything is written the archive itself is asked whether a value at exactly that
     * time exists for the variable; if so, it is skipped. After writing, the values are read back.
     *
     * @return int number of readings that were new
     */
    private function StoreReadings(array $readings): int
    {
        if (count($readings) === 0) {
            return 0;
        }

        // One entry per measurement time, oldest first.
        $byTime = [];
        foreach ($readings as $reading) {
            $byTime[$reading['Timestamp']] = $reading;
        }
        ksort($byTime);
        $times = array_keys($byTime);
        $newest = end($byTime);

        $archive = $this->GetArchiveID();
        if ($archive === 0) {
            $this->SendDebug('Archive', 'Archive is not used (switched off or no archive instance found), only the current values are set', 0);
            if ($newest['Timestamp'] > $this->GetValue('MeasuredAt')) {
                $this->PublishCurrent($newest, 0, $times);
            }

            return count($byTime);
        }
        $this->SendDebug('Archive', sprintf('%d distinct measurement time(s) to check against the archive', count($byTime)), 0);

        $percentID = $this->GetIDForIdent('Percent');
        $litersID = $this->GetIDForIdent('Liters');
        $newPercent = $byTime;
        $newLiters = $byTime;
        foreach ($times as $time) {
            if ($this->ArchiveRows($archive, $percentID, $time) > 0) {
                unset($newPercent[$time]);
                $this->SendDebug('Archive', sprintf('%s: fill level is already in the archive, skipped', date('d.m.Y H:i:s', $time)), 0);
            }
            if ($this->ArchiveRows($archive, $litersID, $time) > 0) {
                unset($newLiters[$time]);
                $this->SendDebug('Archive', sprintf('%s: volume is already in the archive, skipped', date('d.m.Y H:i:s', $time)), 0);
            }
        }

        if ($newest['Timestamp'] > $this->GetValue('MeasuredAt')) {
            $this->PublishCurrent($newest, $archive, $times);
        }

        $this->AddValues($archive, $percentID, $newPercent, 'Percent');
        $this->AddValues($archive, $litersID, $newLiters, 'Liters');

        $new = array_unique(array_merge(array_keys($newPercent), array_keys($newLiters)));
        if (count($new) > 0) {
            $this->WriteAttributeBoolean('NeedsReaggregate', true);
        }

        return count($new);
    }

    /**
     * Number of archive values of a variable at exactly this time. Only a narrow window is
     * asked for, so limits of the archive on large result sets cannot hide a value.
     */
    private function ArchiveRows(int $archive, int $variableID, int $time): int
    {
        $rows = AC_GetLoggedValues($archive, $variableID, $time - 1, $time + 1, 100);
        if (!is_array($rows)) {
            throw new RuntimeException('Archive not readable');
        }
        $count = 0;
        foreach ($rows as $row) {
            if ((int) $row['TimeStamp'] === $time) {
                $count++;
            }
        }

        return $count;
    }

    private function AddValues(int $archive, int $variableID, array $readings, string $field): void
    {
        if (count($readings) === 0) {
            return;
        }
        $rows = [];
        foreach ($readings as $reading) {
            $rows[] = ['TimeStamp' => $reading['Timestamp'], 'Value' => $reading[$field]];
        }
        $this->SendDebug('Archive', sprintf('Writing %d %s value(s) at their measurement times (%s ... %s)', count($rows), $field, date('d.m.Y H:i:s', $rows[0]['TimeStamp']), date('d.m.Y H:i:s', $rows[count($rows) - 1]['TimeStamp'])), 0);
        AC_AddLoggedValues($archive, $variableID, $rows);

        foreach (array_keys($readings) as $time) {
            if ($this->ArchiveRows($archive, $variableID, $time) < 1) {
                $this->SendDebug('Archive', sprintf('%s value at %s could not be read back from the archive', $field, date('d.m.Y H:i:s', $time)), 0);
                throw new RuntimeException('Archive write could not be verified');
            }
        }
        $this->SendDebug('Archive', sprintf('%d %s value(s) written and read back from the archive', count($rows), $field), 0);
    }

    /**
     * Sets the current values. The archive would log them at processing time, so that
     * entry is removed again; the reading is archived at its measurement time instead.
     *
     * @param int[] $protectedTimes measurement times that must never be removed with it
     */
    private function PublishCurrent(array $reading, int $archive, array $protectedTimes): void
    {
        $started = time();
        $this->SetValue('Percent', $reading['Percent']);
        $this->SetValue('Liters', $reading['Liters']);
        $this->SetValue('Capacity', $reading['Capacity']);
        $this->SetValue('MeasuredAt', $reading['Timestamp']);
        $this->SendDebug('Current', sprintf(
            'Current values set: %s %% = %s l of %s l, measured %s',
            $this->Number($reading['Percent']),
            $this->Number($reading['Liters']),
            $this->Number($reading['Capacity']),
            date('d.m.Y H:i:s', $reading['Timestamp'])
        ), 0);

        if ($archive > 0) {
            $finished = time();
            $collides = false;
            foreach ($protectedTimes as $time) {
                if ($time >= $started && $time <= $finished) {
                    $collides = true;
                }
            }
            if (!$collides) {
                AC_DeleteVariableData($archive, $this->GetIDForIdent('Percent'), $started, $finished);
                AC_DeleteVariableData($archive, $this->GetIDForIdent('Liters'), $started, $finished);
                $this->SendDebug('Archive', 'Entry that Symcon logged at processing time was removed again', 0);
            } else {
                $this->SendDebug('Archive', 'Entry at processing time was kept because a reading has exactly that time', 0);
            }
            $this->WriteAttributeBoolean('NeedsReaggregate', true);
        }
    }

    private function Reaggregate(): void
    {
        $archive = $this->GetArchiveID();
        if ($archive > 0) {
            AC_ReAggregateVariable($archive, $this->GetIDForIdent('Percent'));
            AC_ReAggregateVariable($archive, $this->GetIDForIdent('Liters'));
            $this->SendDebug('Archive', 'Archive data of both variables re-aggregated', 0);
        }
        $this->WriteAttributeBoolean('NeedsReaggregate', false);
    }

    /**
     * Returns the archive instance and makes sure both level variables are logged, or 0 if unused.
     */
    private function GetArchiveID(): int
    {
        if (!$this->ReadPropertyBoolean('WriteArchive')) {
            return 0;
        }
        $archives = IPS_GetInstanceListByModuleID(self::ARCHIVE_MODULE_ID);
        if (count($archives) === 0) {
            return 0;
        }
        $archive = (int) $archives[0];

        $changed = false;
        foreach (['Percent', 'Liters'] as $ident) {
            $id = $this->GetIDForIdent($ident);
            if (!AC_GetLoggingStatus($archive, $id)) {
                $this->SendDebug('Archive', 'Logging switched on for ' . $ident, 0);
                AC_SetLoggingStatus($archive, $id, true);
                AC_SetAggregationType($archive, $id, 0);
                $changed = true;
            }
        }
        if ($changed) {
            IPS_ApplyChanges($archive);
        }

        return $archive;
    }

    /**
     * Every filter takes alternatives separated by "|"; a mail passes a filter if it matches any of them.
     *
     * @return string[] lower case alternatives, empty if the filter is not used
     */
    private function SplitFilter(string $filter): array
    {
        $parts = array_map('trim', explode('|', strtolower($filter)));

        return array_values(array_filter($parts, function (string $part): bool {
            return $part !== '';
        }));
    }

    /**
     * @return string empty if the mail passes all filters, otherwise the reason it is skipped
     */
    private function FilterMismatch(array $mail, array $sender, array $subject, array $recipient, array $keyword): string
    {
        $address = trim((string) ($mail['SenderAddress'] ?? ''));
        $name = trim((string) ($mail['SenderName'] ?? ''));
        if (!$this->ContainsAny(strtolower($address . ' ' . $name), $sender)) {
            return sprintf('sender "%s" does not match the sender filter "%s"', $this->Shorten($name !== '' ? $name . ' <' . $address . '>' : $address), implode(' | ', $sender));
        }
        $title = (string) ($mail['Subject'] ?? '');
        if (!$this->ContainsAny(strtolower($title), $subject)) {
            return sprintf('subject "%s" does not match the subject filter "%s"', $this->Shorten($title), implode(' | ', $subject));
        }
        $to = (string) ($mail['Recipient'] ?? '');
        if (!$this->ContainsAny(strtolower($to), $recipient)) {
            return sprintf('recipient "%s" does not match the recipient filter "%s"', $this->Shorten($to), implode(' | ', $recipient));
        }
        $flags = $mail['Flags'] ?? '';
        if (count($keyword) > 0 && !$this->HasKeyword($flags, $keyword)) {
            return sprintf('IMAP flags "%s" do not contain the keyword filter "%s"', is_array($flags) ? implode(' ', $flags) : (string) $flags, implode(' | ', $keyword));
        }

        return '';
    }

    private function Shorten(string $text, int $length = 60): string
    {
        $text = trim((string) preg_replace('/\s+/', ' ', $text));

        return strlen($text) > $length ? substr($text, 0, $length - 3) . '...' : $text;
    }

    private function Number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    private function ContainsAny(string $haystack, array $needles): bool
    {
        if (count($needles) === 0) {
            return true;
        }
        foreach ($needles as $needle) {
            if (strpos($haystack, $needle) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * True if the IMAP flags of a mail contain one of the keywords (whole word, any case, with or without a leading backslash or dollar sign).
     *
     * @param array|string $flags
     * @param string[]     $keywords
     */
    private function HasKeyword($flags, array $keywords): bool
    {
        $tokens = is_array($flags) ? $flags : preg_split('/[\s,;|]+/', (string) $flags);
        $wanted = array_map(function (string $keyword): string {
            return $this->NormalizeFlag($keyword);
        }, $keywords);
        foreach ($tokens as $token) {
            if (in_array($this->NormalizeFlag((string) $token), $wanted, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Servers show custom keywords differently ("tank", "$tank", system flags as "\Seen"), so compare without
     * a leading backslash or dollar sign and without regard to case.
     */
    private function NormalizeFlag(string $flag): string
    {
        return strtolower(ltrim(trim($flag), '\\$'));
    }

    private function ChangeStatus(int $status): void
    {
        if ($this->GetStatus() !== $status) {
            $this->SetStatus($status);
            $this->LogMessage(sprintf('Status changed to %d', $status), KL_MESSAGE);
        }
    }

    private function EnsureProfile(string $name, string $suffix, float $maximum, string $icon): void
    {
        if (!IPS_VariableProfileExists($name)) {
            IPS_CreateVariableProfile($name, VARIABLETYPE_FLOAT);
        }
        IPS_SetVariableProfileText($name, '', $suffix);
        IPS_SetVariableProfileValues($name, 0, $maximum, 0);
        IPS_SetVariableProfileDigits($name, 0);
        IPS_SetVariableProfileIcon($name, $icon);
    }
}

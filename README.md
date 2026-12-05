# Tank Level

IP-Symcon library that reads tank fill level notification mails from a mailbox and turns them into
variables and archive history. The module can connect to an IMAP account on its own (any folder,
read-only) or read through Symcon's built-in IMAP instance.

## Module

**Tank Level Mail** (`TankLevelMail`, prefix `TLM`)

Every mail has the same fixed wording (German):

```
... letzte Messung am 15.03.2025 08:30:00.
Das letzte gemessene Volumen hat 50 % erreicht.
Das entspricht 1000 l von 2000 l.
```

### Variables

| Ident        | Meaning                              |
|--------------|--------------------------------------|
| `Percent`    | Fill level in percent (archived)     |
| `Liters`     | Volume in liters (archived)          |
| `Capacity`   | Tank capacity in liters              |
| `MeasuredAt` | Measurement time of the shown values |

The shown values always belong to the newest **measurement time**, not to the newest mail.

### Setup

1. Add the instance **Tank Level Mail** and choose the *Mail source*.
2. **IMAP account** (default): the module opens its own connection to the mailbox.
   - *Host*, *Port* (993 for SSL/TLS, 143 for STARTTLS or no encryption) and *Security*
     (*SSL/TLS*, *STARTTLS* or *None*). Keep *Verify certificate* on unless the server uses a self-signed certificate.
   - *User* and *Password*. Use an app password where the provider offers one.
   - *Folder*: the folder that holds the tank mails, for example `INBOX` or a subfolder such as `INBOX/Tank`.
     The separator depends on the server. *Show folders* lists the exact folder names of the account.
3. **Symcon IMAP instance** (optional source): select an existing IMAP instance.
   Symcon's IMAP instance only reads the inbox of its account.
4. Optionally set *Sender contains*, *Subject contains* and/or *Recipient contains* so that only the relevant mails are fetched.
   Use the recipient filter when one mailbox receives several addresses (aliases) and only one of them carries the tank mails.
   Each filter accepts several alternatives separated by `|` (a mail passes if it matches any of them).
   Mails that you forward by hand come from the forwarding account, not from the original sender,
   and their subject usually starts with `Fwd:` or `WG:`, so filter on the forwarding account, the recipient or the keyword instead.
   *IMAP keyword* selects mails that carry a given IMAP flag or keyword (for example one set by a server-side mail rule).
   *Show reported mail flags* lists the flag combinations of the mails in the folder.
   The mail text decides in the end: mails without a reading are ignored.
   Readings are also found in forwarded mails (inline forward with header block, quoted lines, HTML-only bodies),
   in raw MIME bodies (multipart, quoted-printable, base64, ISO-8859-1; the plain text part is preferred)
   and in mails that were forwarded as an attachment.

### The IMAP connection is read-only

- The folder is opened with `EXAMINE` and mails are fetched with `BODY.PEEK`. The module never selects a folder for writing,
  never sets or removes flags (mails stay unread), and never moves, copies or deletes anything.
- Only mails that match the filters are downloaded. The position in the folder is remembered per folder
  (highest UID plus UIDVALIDITY). If the server renumbers the folder, all mails are read again; the archive check below
  keeps that from creating duplicates.
- The password is stored in the instance configuration only. It is not written to the log or the debug output,
  and it is not part of the repository. Anyone who can read the instance configuration through the Symcon API can read it,
  so set a password for the Symcon remote access.
- The status shows the problem: *Login failed* (wrong user or password), *Folder not found*, *Mail source not readable*
  (server unreachable, certificate refused, archive not readable).

### History

- All matching mails of the folder are read once, oldest first, in small batches
  (*Mails per run*). Readings are written to the archive with `AC_AddLoggedValues` at their
  measurement time, so the level can be reconstructed as far back as the mails reach.
- **No duplicates, guaranteed by the archive itself.** Before a value is written, the module asks the archive
  (`AC_GetLoggedValues`, a window of one second around the measurement time) for each variable and skips the value
  if one exists at that time. This holds even if the instance lost its memory, after a rescan or when the same mail
  was forwarded twice. After writing, the values are read back; if that fails the status shows an error and the mail
  is tried again at the next run.
- New mails are picked up every *Check interval* seconds (default 10800, which is 3 hours).
  With the Symcon IMAP instance as source, new mails become visible after that instance refreshed its own cache.
  *Check mailbox now* reads right away.
- Large backlogs (hundreds of mails, arriving in any order) are handled in batches until everything is read.
  The order of arrival does not matter, because every reading is stored at its own measurement time.
- *Rescan all mails* starts over, for example after clearing the archive. Changing the source, the account, the folder
  or a filter also starts over (changing only the password does not).
- Switch *Write readings to archive* off to only show the current values.

### Notes

- The measurement time in the mail has no time zone; it is read in the time zone of the Symcon system.
- Status changes are written to the message log. The **Debug** window of the instance shows every run: connection, folder, how many mails are waiting,
  each mail with the reason it was read or skipped, archive checks and writes, and how many mails remain. The password is never written there.

## Functions

- `TLM_Poll(int $InstanceID)` checks the mailbox now.
- `TLM_Rescan(int $InstanceID)` forgets what was read and scans all mails again.
- `TLM_ListFolders(int $InstanceID)` returns the folder names of the IMAP account.
- `TLM_DescribeFlags(int $InstanceID)` returns the flag combinations reported for the mails, with counts.

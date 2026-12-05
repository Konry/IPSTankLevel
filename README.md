# Tank Level

IP-Symcon library that reads tank fill level notification mails through Symcon's built-in IMAP instance
and turns them into variables and archive history.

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

1. Add an IMAP instance in Symcon for the mailbox that receives the (forwarded) mails.
   The IMAP instance only reads the inbox of its account.
2. Add the instance **Tank Level Mail** and select the IMAP instance.
3. Optionally set *Sender contains*, *Subject contains* and/or *Recipient contains* so that only the relevant mails are fetched.
   Use the recipient filter when one mailbox receives several addresses (aliases) and only one of them carries the tank mails.
   It compares against the recipient address that the IMAP instance reports for each mail.
   Each filter accepts several alternatives separated by `|` (a mail passes if it matches any of them).
   Mails that you forward by hand come from the forwarding account, not from the original sender,
   and their subject usually starts with `Fwd:` or `WG:`, so filter on the forwarding account, the recipient or the keyword instead.
   *IMAP keyword* selects mails that carry a given IMAP flag or keyword (for example one set by a server-side mail rule).
   The module looks for the keyword in the flags that the IMAP instance reports per mail; *Show reported mail flags* lists them.
   If a custom keyword does not show up there, the IMAP instance does not expose it and another filter has to be used.
   The mail text decides in the end: mails without a reading are ignored.
   Readings are also found in forwarded mails (inline forward with header block, quoted lines, HTML-only bodies),
   in raw MIME bodies (multipart, quoted-printable, base64, ISO-8859-1; the plain text part is preferred)
   and in mails that were forwarded as an attachment.

### History

- All matching mails the IMAP instance holds are read once, oldest first, in small batches
  (*Mails per run*). Readings are written to the archive with `AC_AddLoggedValues` at their
  measurement time, so the level can be reconstructed as far back as the mails reach.
- Readings are unique by measurement time. Duplicates (for example the same mail forwarded twice)
  and repeated scans do not create double entries.
- New mails are picked up every *Check interval* seconds (default 10800, which is 3 hours).
  The IMAP instance refreshes its own mailbox cache on its own interval; new mails become visible to this module
  after that refresh. *Check mailbox now* reads right away.
- Large backlogs (hundreds of mails, arriving in any order) are handled in batches until everything is read.
  The order of arrival does not matter, because every reading is stored at its own measurement time.
- *Rescan all mails* starts over, for example after clearing the archive. Changing the IMAP instance
  or a filter also starts over.
- Switch *Write readings to archive* off to only show the current values.

### Notes

- The measurement time in the mail has no time zone; it is read in the time zone of the Symcon system.
- Errors are not written to the message log. The instance status shows whether the IMAP instance is readable.

## Functions

- `TLM_Poll(int $InstanceID)` checks the mailbox now.
- `TLM_Rescan(int $InstanceID)` forgets what was read and scans all mails again.
- `TLM_DescribeFlags(int $InstanceID)` returns the flag combinations the IMAP instance reports, with counts.

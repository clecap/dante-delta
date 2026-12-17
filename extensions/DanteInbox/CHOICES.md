# Choices made during implementation (Prompt 1, Part 1: Email)

Decisions I took on my own where CLAUDE-PROMPTS.md left room. Please review.

## Scope
1. **Part 2 (Web Pages) is not implemented**: the section is empty in CLAUDE-PROMPTS.md.

## Configuration / preferences
2. *(Replaced by Changes 1, see below.)* Originally all accounts were entered in one textarea, one line per account.
3. **Security modes**: SSL/TLS (implicit TLS), STARTTLS (required: no fallback to an unencrypted connection), or no encryption (meant for a mail server on the same machine).
4. **Passwords are stored unencrypted** in `user_properties`, like the DanteBackup credentials. Since Changes 1 they are no longer sent to the browser. The help text says they are stored unencrypted and recommends app passwords.
5. **Sender list is per user** and applies to all of that user's accounts ("global" read as "not per account"). It is stored blank-separated, as the spec says; commas and semicolons are tolerated. **Extra:** an entry `@example.org` matches a whole domain.
6. **Right `danteinbox`**, granted to all logged-in users (`user` group). The preferences are only shown to holders, and only their accounts are fetched.
7. **Status display**: the result of the last run (number imported, errors per account) is stored in a hidden user option and shown read-only in the Email subsection.
8. **Section label**: tab `dante` (message `prefs-dante` = "DanteWiki", the tab DanteBackup and DantePresentations already use), subsection `danteinbox-email`. I did not use `prefs-email` to avoid clashing with core's email options. `prefs-dante` is also defined in DanteInbox's i18n, so the tab label exists even without DanteBackup.

## Retrieval
9. **No ext-imap**: PHP 8.4 no longer bundles it, so the extension contains its own minimal IMAP (RFC 3501) and POP3 (RFC 1939) clients on sockets. This avoids a composer dependency outside the extension. Login: IMAP `LOGIN` for ASCII credentials, `AUTHENTICATE PLAIN` otherwise.
10. **Sender filtering**: IMAP narrows the list on the server first (`UID SEARCH OR FROM …`), then the From header is checked exactly. POP3 checks the header via `TOP n 0`, falling back to `RETR`. Non-matching mails are **left untouched**, so they are neither moved nor deleted.
11. **All mails in the mailbox are processed**, read or unread, because processed mails leave the mailbox anyway. `BODY.PEEK` is used so that the read flag is not changed.
12. **Moving (IMAP)**: `UID MOVE` if the server supports it. Otherwise `UID COPY` + `\Deleted` + `UID EXPUNGE`, or plain `EXPUNGE` without UIDPLUS (which also expunges other mails the user flagged as deleted). If the server refuses to create `dantewiki-processed` at top level, `INBOX<delim>dantewiki-processed` is used. The box is subscribed so mail clients show it.
13. **A mail is only moved/deleted after its page was saved.** If saving fails, the mail stays on the server and is retried next run. If moving fails after saving, the mail is imported again next time (a duplicate page). There is no Message-ID based duplicate detection. The same applies when a POP3 session breaks before `QUIT`, since the server then rolls back the deletions.
14. **Per-run limit** `$wgDanteInboxMaxMessagesPerRun = 25` per account, so that web-triggered jobs do not time out. The rest follows in later runs.
15. **MediaWiki mechanism**: a `BeforePageDisplay` hook queues a de-duplicated job at most every `$wgDanteInboxAutoFetchInterval` (900 s), throttled through the local cluster cache. The job checks the persistent time of the last run in the main object stash again. A database `GET_LOCK` prevents cron and job from running at the same time. The cron run ignores the interval.
16. **Pages are created in the name of the user** whose preferences contain the account, and attachments are uploaded by that user. Permissions to edit/upload are not checked again (the job has no session).

## Page layout
17. **Title**: `<Subject> - <Sender> - <YYYY-MM-DD>`, then ` (2)`, ` (3)` … for duplicates.
    * The date is the **date part only**, taken in the **sender's time zone** from the Date header. If that header is missing, the import time is used.
    * The sender is the display name, or the address if there is no name.
    * Characters illegal in titles (`# < > [ ] | { }`, control characters) become blanks. `/` becomes `-` to avoid subpages, `%xx` gets a blank, and `~~~` is broken up.
    * Long subjects are cut at 120 characters with `…`.
    * An empty subject becomes `(no subject)`.
18. **Body**:
    * The `text/plain` part is preferred. HTML-only mails are converted to text (links kept as `text ( url )`). Raw HTML from mails is never put into the wiki, for security reasons.
    * The text is shown in `<pre style="white-space: pre-wrap">`, HTML-escaped. Wiki markup in mails therefore has no effect.
    * Because links inside `<pre>` are not clickable, a **"Links"** section lists the URLs found in the text (maximum 200).
19. **Header table**: From, To, Cc, Subject, Date, Message-ID and the account (without password), each wrapped in `<nowiki>`.
20. **No category on email pages**; the list page serves that purpose.
21. **Attachments**:
    * What counts as an attachment: every non-body part, including inline images and attached mails (`.eml`).
    * File name: `<original name> (email YYYY-MM-DD[, n]).<ext>`. If the original has no extension, one is derived from the MIME type.
    * Uploads go through `UploadBase`, so the wiki's normal checks apply: allowed extensions, MIME verification and size limit. Rejected files are listed on the email page with the reason.
    * Each file gets a description page with the metadata (email page, original name, MIME type, sender, subject, date, Message-ID) and category `Email attachments` (configurable).
    * Image attachments are additionally shown in a `<gallery>`.
22. **List page** `Email:List of generated email pages`: a `* [[Email:…]]` line is **appended at the end** (oldest first), one edit per imported mail. The page is created with a short intro line if it does not exist.

## Other
23. Namespace ids **3100/3101** (not used by the other Dante extensions: 2200–2203, 3000–3011). Subpages are off in the Email namespace.
24. Code lives in namespace `MediaWiki\Extension\DanteInbox` with PSR-4 autoloading (`includes/`). Messages are in English and German.

# Part 1, Changes 1: user-friendly preferences form

25. **MediaWiki's own `cloner` field** (repeatable field groups) is used instead of a self-written JavaScript form.
    * It renders as native OOUI widgets matching the rest of Special:Preferences.
    * "Add an email account" and "Remove this account" work client-side, and also without JavaScript (by reloading the form).
    * No custom JavaScript is needed. A small style module (`modules/ext.danteInbox.preferences.css`) frames each account as a box.
26. **Fields per account**, each with a help text:
    * Name: optional, shown in the status.
    * Collect mails from this account: a checkbox, to pause an account without deleting it. **Extra feature.**
    * Account type: IMAP / POP3.
    * Connection security: SSL/TLS (default), STARTTLS, no encryption.
    * Server.
    * Port: empty means the standard port for the chosen type and security.
    * User name.
    * Password.
    * Mailbox: only shown for IMAP (`hide-if`); empty means INBOX.

    A combined "protocol" selector was avoided; type and security are separate, easy-to-understand choices.
27. **Passwords are never sent to the browser** (password field, not pre-filled). An empty password field keeps the stored password of the account with the **same type, server and user name**. If one of these changes, the password must be entered again; the help text says so. Rows are not matched by position because accounts can be removed or reordered.
28. **Storage format changed to JSON** (a list of rows) in the same preference `danteinbox-accounts`. Old values in the line format are still read and are converted to JSON the next time the preferences are saved. No migration script was needed.
29. **Validation**:
    * Server and user name are required.
    * The port must be between 1 and 65535.
    * The server name must be a valid host name, and control characters are rejected.
    * A new account without a password is accepted by the form. The status then reports "the password is missing" for it, because the form cannot tell a new empty password from "keep the stored one".

    The error messages for single accounts come from the PHP code and are English only.
30. **Sender list as a tag field** (`tagmultiselect`): one tag per address, each checked for email or `@domain` syntax.
31. **Status display**: the time of the last run, then one line per account (its name if given, plus the technical identification without the password).
32. Rows that are completely empty (no server, user name or password) are silently dropped on save.
33. Not done, possible later: a "test connection" button. It would need an API module and JavaScript, and it lets the wiki server connect to arbitrary hosts on request (an SSRF consideration).
34. **Own handling of the "Add an email account" button** (fix for: one click added two accounts).
    * Cause: a MediaWiki 1.43 core bug. `cloner.js` binds its click handler each time the hook `htmlform.enhance` fires. Special:Preferences fires that hook for the whole document and again for the tab panel, so the button got two handlers.
    * Fix: the field uses the subclass `AccountsCloner`, whose create button has the CSS class `danteinbox-cloner-create-button`, which core does not know. `modules/ext.danteInbox.preferences.js` handles it with a single delegated handler that cannot be bound twice.
    * Remove buttons, hide-if and widgets of new rows are still wired by core: the script fires `htmlform.enhance` on the new row only.
    * Without JavaScript the button still works as before (it submits the form, and a row is added server-side).

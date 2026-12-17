# DanteInbox

Gathers incoming material and stores it in the wiki. Currently implemented: **Part 1, Email**.

## Email

* Namespace `Email` (id 3100, talk 3101).
* Preferences tab **DanteWiki**, subsection **Email** (needs right `danteinbox`, granted to group `user`):
  * *Email accounts*: one framed block per account, added with **Add an email account** and removed with **Remove this account**. Each block has these fields, each with a help text:
    * Name (optional)
    * Collect mails from this account (on/off)
    * Account type (IMAP / POP3)
    * Connection security (SSL/TLS, STARTTLS, no encryption)
    * Server
    * Port (empty means the standard port)
    * User name
    * Password: never shown; leave it empty to keep the stored one
    * Mailbox: IMAP only, empty means the inbox
  * *Only accept mails from*: sender addresses entered as tags (or `@domain`), applied to all accounts. Empty means all mails.
  * *Last retrieval*: time of the last run and one status line per account, including errors.
* Storage: `danteinbox-accounts` holds a JSON list of rows `{name, enabled, type, security, host, port, username, password, mailbox}`. Values in the line format of the first version are converted when they are read. `danteinbox-senders` holds a blank-separated list.
* For every mail a page `Email:<Subject> - <Sender> - <YYYY-MM-DD>` (with ` (2)`, ` (3)`, … if needed) is created, containing a header table, the text, a list of the links found in the text and the attachments.
* Attachments are uploaded as `File:<name> (email <YYYY-MM-DD>[, n]).<ext>` with a description page (origin email, sender, date, Message-ID, MIME type) in category `Email attachments`. Attachments rejected by the wiki's upload checks (e.g. file type not in `$wgFileExtensions`) are listed on the email page with the reason.
* Every new page is linked from `Email:List of generated email pages`.
* After successful import: IMAP mails are moved to mailbox `dantewiki-processed` (created if needed, below `INBOX` if the server demands it); POP3 mails are deleted. Mails which could not be imported, or which do not match the sender list, stay untouched.

### Periodic retrieval

* **Cron**: `php /var/www/html/wiki-dir/extensions/DanteInbox/maintenance/fetchEmails.php [--user=Name]`
* **MediaWiki job queue**: page views queue a `danteInboxFetch` job at most every `$wgDanteInboxAutoFetchInterval` seconds; it is executed by the job queue (`$wgJobRunRate` or `runJobs.php`).
* A database lock ensures that cron and job never run concurrently.

### Configuration

| Variable | Default | Meaning |
|---|---|---|
| `$wgDanteInboxAutoFetchInterval` | 900 | Seconds between job-queue triggered runs; 0 disables them |
| `$wgDanteInboxMaxMessagesPerRun` | 25 | Mails imported per account and run |
| `$wgDanteInboxProcessedMailbox` | `dantewiki-processed` | IMAP target mailbox |
| `$wgDanteInboxListPage` | `List of generated email pages` | List page (in namespace Email) |
| `$wgDanteInboxAttachmentCategory` | `Email attachments` | Category of attachment description pages; `''` for none |
| `$wgDanteInboxVerifyTLS` | true | Verify server certificates |
| `$wgDanteInboxTimeout` | 30 | Network timeout in seconds |

### Implementation notes

PHP 8.4 no longer ships `ext-imap`, therefore `includes/ImapClient.php` and `includes/Pop3Client.php` implement the needed protocol subset on plain sockets, and `includes/MimeMessage.php` contains a small MIME parser. Debug output goes to log group `DanteInbox`.

## Bot (ChatGPT conversations)

Namespace `Bot` (id 3102, talk 3103) holds conversations with a language model. Create a page like any wiki page (e.g. visit `Bot:My question` and click *Create*): instead of a text editor, the chat interface appears. Type a question in the footer and press *Send* (or Ctrl+Enter). The question and then the answer are each saved immediately as a normal revision of the page; the page text is JSON (content model `dante-bot`), so history, diffs, watchlists and search work as usual. The footer also holds the settings (model, temperature, max. output tokens, reasoning effort, context length, system prompt) and the token statistics. *Edit source (JSON)* (`action=edit&botsource=1`) opens the normal editor for the raw JSON.

Using the bot requires the right `dantebot` (granted to `user`) and edit permission on the page; answers are rate limited by `$wgRateLimits['dantebot']`.

| Setting | Default | Meaning |
|---|---|---|
| `$wgDanteBotApiUrl` | `https://api.openai.com/v1` | Base URL of an OpenAI compatible Chat Completions API |
| `$wgDanteBotApiKey` | `''` | API key; empty: environment variable `OPENAI_API_KEY` |
| `$wgDanteBotDefaultModel` | `gpt-5-mini` | Model preset of new bot pages |
| `$wgDanteBotModels` | gpt-5, gpt-4.1, gpt-4o families | Suggestions in the model field (the service's own model list is added) |
| `$wgDanteBotDefaultSystemPrompt` | `''` | System prompt preset of new bot pages |
| `$wgDanteBotTimeout` | 300 | Seconds to wait for one answer |

Code: `includes/Bot/` (content model, renderer, edit action, API module `action=dantebot`, HTTP client) and `modules/ext.danteInbox.bot.*`.

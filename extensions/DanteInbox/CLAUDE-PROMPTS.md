# Prompt 1

I need an extension for Mediwiki.

Its tasks are automatable mechanisms of gathering, organizing and storing incoming articles in the Mediawiki.


## Part 1: Email

It introduces a new Namespace Email.

It has a subsection called "Email" in the User Preferences Tab "Dantewiki", where a user can provide login data for an unlimited number of IMAP or POP3 based email accounts.

The functionality includes:
- Retrieving emails from IMAP and POP3 accounts.
- Retrieval may be limited to emails from specific senders by providing a blank separated list of email addresses.
  If no list is supplied, all emails are retrieved. This list shall be global and be applied to all listed accounts.
- Retrieval from IMAP accounts is from inbox. However, a specific mailbox may be provided for the IMAP accounts.
  In this case, only this mailbox is retrieved.  
- After retrieval, a wiki page is created in the Namespace Email.
- The title is the subject of the email followed by the name of the sender (if missing: the email address) 
  followed by the date of sending the email and if necessary followed by a sequential number to distinguish pages
  which otherwise would be identical.
- Email attachments are uploaded as MediaWiki files, adding appropriate meta data.
- For imap accounts: Mails which have been processed shall be moved into the the mailbox dantewiki-processed.
- For pop3 accounts: Mails which have been processed are deleted from the server.
- Retrieval shall be done periodically, by a cron job and by a mediawiki mechanism.
- For every newly generated email a link is placed into the list at page Email: "List of generated email pages"

## Part 1, Changes 1

We need a *much* nicer data entry form in preferences, not some technically encoded garbage but a detailed and user friendly form.





# Part 2: AI-bot Input Collection: WE are having tabs for at least OpenAI (ChatGPT), Claude, Gemini, Grok, Local LLMs

# Part 3: URL Input Collection

# Part 4: Social Media Input Collection

# Part 5: Browser Extension based input collection






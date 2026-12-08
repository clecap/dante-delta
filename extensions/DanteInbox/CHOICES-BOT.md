# Choices made during implementation of BOTS.md (Bot namespace / ChatGPT)

These are decisions I made where BOTS.md left room. Please review them.

## Namespace and storage
1. **Namespace `Bot`** has id **3102**, and `Bot_talk` has **3103** (the next free ids after Email 3100/3101). Subpages are allowed, so conversations can be grouped, e.g. `Bot:Lecture/Week 1`. Talk pages are normal wikitext pages.
2. **Storage**: a new content model **`dante-bot`** is the default model of namespace Bot. Its page text is JSON, saved through the normal revision mechanism (no new tables). Each question, each answer and each settings change creates one revision, so history, diff, rollback, watchlist and recent changes work as usual. The JSON looks like this:
   ```json
   { "settings": { "model", "temperature", "max_tokens", "reasoning_effort", "history", "system" },
     "messages": [ { "role": "user", "content", "time", "user" },
                   { "role": "assistant", "content", "time", "model", "usage": {…}, "duration", "finish_reason" } ] }
   ```
   MediaWiki's JSON handler pretty-prints the text when saving (with tabs), which keeps diffs readable.
3. **Token statistics are not stored as totals.** They are computed from the `usage` of each answer, so a manual edit of the JSON cannot make them inconsistent.
4. **Search** indexes the message texts, not the JSON syntax.

## Views
5. **View and edit/create show the same chat interface.** `action=edit` (and therefore "Create" for new pages) is overridden by the content model. The raw JSON editor can still be reached with `?action=edit&botsource=1`, linked as "Edit source (JSON)" in the footer, so a broken page can be repaired. Saving from that editor goes through core's normal `action=submit`.
6. **Footer**: it sticks to the bottom of the window (`position: sticky`) and contains, from top to bottom:
   * the status line (progress, errors, a "Get answer" button),
   * the question field and the Send button,
   * the settings,
   * a collapsible system prompt,
   * the statistics,
   * links to the source and the version history.
7. **Sending**: the Send button or **Ctrl+Enter** (Cmd+Enter on a Mac). Plain Enter inserts a line break, because questions on a wiki are often long and multi-line. ChatGPT itself uses Enter to send.
8. **Two steps per question**: `op=ask` stores the question, then `op=answer` calls the model and stores the answer. The question is therefore saved and visible before the (possibly slow) answer arrives. If the answer fails (network, quota, wrong model), the question stays on the page and a **"Get answer"** button repeats only the answer step. The button also appears when such a page is opened later.
9. **Errors are not stored** in the page, only shown in the status line. They are neither requests nor answers.
10. **Settings changes are saved immediately** (one revision per change, only if something actually changed), as BOTS.md requires. They are also sent along with every question.
11. **Rendering of answers**: Markdown, via `league/commonmark` (already in `vendor/` through composer.local.json), with GitHub extensions (tables, strike-through, autolinks). Raw HTML in answers is **escaped**, unsafe links (`javascript:` etc.) are dropped, and external links get `rel=nofollow noopener noreferrer` and open in a new tab. Without the library the text is shown as plain text. Questions are always shown as plain text. LaTeX formulas are not rendered.
12. Times are stored in UTC and shown in the **browser's local time** (UTC as tooltip).
13. **Read-only**: the input is disabled, with a note, for users who may not edit the page, users without the right `dantebot`, and when viewing an old revision. Without JavaScript a note is shown.

## Settings offered
14. The settings are:
    * **Model**: a free text field with suggestions. The suggestions are `$wgDanteBotModels` plus the chat-capable models the service lists under `/models`, cached for one day. A free text field was chosen because new models appear faster than any configured list is updated.
    * **Temperature**: empty means the model's default. It is only sent when set, because reasoning models (gpt-5, o-series) reject it.
    * **Max. output tokens**: sent as `max_completion_tokens`, the current name, which reasoning models require. Empty means no limit.
    * **Reasoning effort**: default/minimal/low/medium/high. Only sent when not "default".
    * **Context**: send only the last N messages. Empty means the whole conversation. This limits cost and context size for long conversations. **Extra feature.**
    * **System prompt**. **Extra feature.**
15. **Statistics** shown:
    * messages,
    * input tokens, output tokens, of which reasoning tokens, total tokens,
    * tokens of the last exchange (roughly the size of the next request),
    * total waiting time.

    In addition, each answer shows its own model, tokens, duration, and a note if it was truncated by the token limit or stopped by the content filter.
16. **No cost estimate in money**: prices change often and differ per model. A configured price table would quickly be wrong.

## Service access
17. **API**: OpenAI **Chat Completions** (`/v1/chat/completions`), called through MediaWiki's own HTTP layer (so proxy settings apply), not through the `openai-php/client` package. The base URL is configurable (`$wgDanteBotApiUrl`), so OpenAI-compatible servers such as Ollama, LM Studio or vLLM (the "Local LLMs" of CLAUDE-PROMPTS.md Part 2) work without code changes. Some local servers may not understand `max_completion_tokens` or `reasoning_effort`; leave those settings empty there.
18. **No streaming**: the answer appears when it is complete, and a running seconds counter shows progress meanwhile. Streaming would be possible later, but it would need a different transport than the MediaWiki API.
19. **One wiki-wide API key**: `$wgDanteBotApiKey`, or else the environment variable `OPENAI_API_KEY` (the variable the old DantePresentations experiment used). There are no per-user keys. All usage is therefore billed to the wiki's key. Hence:
20. **Access control**: a new right **`dantebot`** (granted to `user`, i.e. logged-in users), plus normal edit/create permission on the page. A rate limit `$wgRateLimits['dantebot']` applies to answers: 30 per minute for users, 5 per minute for newbies.
21. **Timeouts**: `$wgDanteBotTimeout = 300` s per answer. The API raises the request's wall-clock limit accordingly and ignores a client abort, so an answer is still stored if the browser gives up. The browser then says to reload.
22. **Concurrency**: before the answer is stored the page is read again, and the answer is appended to the newest version. If two people use the same page at the same time, messages can interleave, but nothing is overwritten.
23. **Limits**: a question may have at most 100,000 characters and the system prompt at most 20,000. A page can grow until `$wgMaxArticleSize` (default 2 MB); after that, saving fails with MediaWiki's normal error.
24. **Default model** `gpt-5-mini`: inexpensive and generally available. It can be changed per page or wiki-wide.
25. The **API module** `action=dantebot` has the operations `ask`, `answer`, `settings` and `models`. They are all POST with a CSRF token. The code is in `includes/Bot/` and the browser code in `modules/ext.danteInbox.bot.{js,css}`. The messages are in English and German.

## Not done
* The other providers of CLAUDE-PROMPTS.md Part 2 (Claude, Gemini, Grok as tabs) are not done. BOTS.md asks only for ChatGPT. OpenAI-compatible endpoints are already covered by `$wgDanteBotApiUrl`.
* There is no file or image upload to the model, and no copy button per message.
* The full end-to-end path (a real answer from OpenAI) was **not tested** by me, because the API key is not available here and I did not want to write test pages into the wiki. I tested the following:
  * namespace/content-model registration,
  * rendering of the view and the create/edit view (HTTP 200, no text editor),
  * escaping of HTML and `javascript:` links,
  * loading of the ResourceLoader modules,
  * the API module's permission check.

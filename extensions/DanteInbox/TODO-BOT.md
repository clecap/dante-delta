# Tasks outside of extensions/DanteInbox for the Bot namespace (not done by Claude)

1. **API key**: provide the OpenAI key, either in `DanteSettings.php` (after `wfLoadExtension( 'DanteInbox' );`):
   ```php
   $wgDanteBotApiKey = 'sk-...';   // better: read it from a file outside the web root
   ```
   or as the environment variable `OPENAI_API_KEY` of the web server / PHP-FPM process (e.g. `SetEnv OPENAI_API_KEY ...` in the Apache config, or `env[OPENAI_API_KEY]` in the FPM pool, or the container's environment). Without a key, every question is stored but the answer step reports "No API key configured".

2. **Check for title clashes** with the new namespace `Bot` (id 3102): pages that already exist with a title beginning `Bot:` in the main namespace become unreachable. Check, and if needed fix, with:
   ```
   php /var/www/html/wiki-dir/maintenance/run.php namespaceDupes
   php /var/www/html/wiki-dir/maintenance/run.php namespaceDupes --fix
   ```

3. **Optional – search**: to have Bot pages searched by default, add in `DanteSettings.php` (after loading the extension), like the line for Email:
   ```php
   $wgNamespacesToBeSearchedDefault[3102] = true;
   ```

4. **Optional – settings** in `DanteSettings.php`:
   ```php
   $wgDanteBotDefaultModel = 'gpt-5-mini';
   $wgDanteBotModels = [ 'gpt-5', 'gpt-5-mini', 'gpt-4.1' ];
   $wgDanteBotDefaultSystemPrompt = 'Answer concisely.';
   $wgDanteBotTimeout = 300;
   $wgRateLimits['dantebot']['user'] = [ 30, 60 ];              // answers per 60 s
   $wgGroupPermissions['user']['dantebot'] = false;             // restrict use, e.g. to a dedicated group:
   $wgGroupPermissions['dantebot-users']['dantebot'] = true;
   ```
   For a local LLM with an OpenAI-compatible API (e.g. Ollama): `$wgDanteBotApiUrl = 'http://localhost:11434/v1';` (a dummy key is still needed, e.g. `$wgDanteBotApiKey = 'ollama';`).

5. **Web server timeouts**: answers of reasoning models can take minutes. If the Apache/PHP-FPM/proxy timeout is shorter than `$wgDanteBotTimeout` (300 s), raise it, e.g. Apache `Timeout 330`, FPM `request_terminate_timeout = 330`. (The answer is still saved if the browser connection drops first, as long as PHP keeps running.)

6. **Optional** log output: `$wgDebugLogGroups['DanteInbox'] = '/var/www/html/wiki-dir/log/danteinbox.log';` (the bot logs service errors to the same group as the email import).

7. **Test** after the key is set: open `Bot:Test`, click *Create*, ask a question, and check the version history (one revision for the question, one for the answer).

8. **git**: the new files are inside `extensions/DanteInbox/` (still untracked); add and commit them yourself, e.g.:
   ```
   git add extensions/DanteInbox
   git commit -m "DanteInbox: Bot namespace with ChatGPT conversations"
   ```

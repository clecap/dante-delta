# Tasks outside of extensions/DanteInbox (not done by Claude)


3. **Cron job** in the container / host (as the web server user, e.g. `www-data`), every 15 minutes:
   ```
   */15 * * * * www-data php /var/www/html/wiki-dir/extensions/DanteInbox/maintenance/fetchEmails.php > /dev/null 2>&1
   ```
   If only cron is wanted, set `$wgDanteInboxAutoFetchInterval = 0;` in `DanteSettings.php`.


6. **Optional**: log output of the extension: `$wgDebugLogGroups['DanteInbox'] = '/var/www/html/wiki-dir/log/danteinbox.log';`


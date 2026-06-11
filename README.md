# Todo

Personal todo list with priority drag-reorder and AI-written progress reports.
Grok (xAI) estimates the hours each new item will take, and the report
aggregates those estimates into "hours invested today."

## Files

| File           | What it does                                                   |
| -------------- | -------------------------------------------------------------- |
| `index.html`   | The whole UI (vanilla JS, drag-reorder, fetches `api.php`)     |
| `api.php`      | REST endpoints: list, save, estimate-hours, generate-report    |
| `secrets.php`  | Holds `GROK_API_KEY` and `GROK_MODEL`. **Not committed.**      |
| `data/`        | `todos.json` lives here. **Not committed.**                    |
| `.gitignore`   | Excludes `secrets.php`, `data/`, `*.log`                       |

## Endpoints

- `GET  api.php`                  — returns `{todos: [...]}`
- `POST api.php`                  — body `{todos: [...]}`, replaces full list
- `POST api.php?action=estimate`  — body `{text: "..."}`, returns `{hours, rationale}`
- `GET  api.php?action=report`    — returns `{report: "..."}` (Grok or templated)

If Grok is unavailable or the key is missing, both AI endpoints fall back
gracefully — estimates return `null`, reports use a templated text generator.

## First-time deploy on a new machine

Requires Apache 2.4 with `mod_php` (PHP 8+) and the `curl` PHP extension.

```bash
# 1. Find your DocumentRoot (don't assume /var/www/html — this machine uses /shared/html)
grep -i DocumentRoot /etc/apache2/sites-enabled/*.conf

# 2. Clone into that DocumentRoot
cd /path/to/document-root
git clone <repo-url> todo
cd todo

# 3. Create the data dir and make it writable by Apache
mkdir -p data
# If your user is in the www-data group:
chgrp www-data data && chmod 2775 data
# Otherwise (single-user dev machine):
chmod 777 data

# 4. Create secrets.php from the template below
cp secrets.example.php secrets.php  # or write it by hand
$EDITOR secrets.php                 # paste your xAI key
```

`secrets.php` format:

```php
<?php
define('GROK_API_KEY', 'xai-...');
define('GROK_MODEL', 'grok-3');  // or grok-2-latest, etc.
```

The Grok key is optional. Without it, the app still works — estimates just
won't appear, and reports use templated text.

## Smoke test after deploy

```bash
curl http://localhost/todo/api.php
# expect: {"todos":[]}

curl -X POST -H 'Content-Type: application/json' \
  -d '{"text":"write a blog post"}' \
  'http://localhost/todo/api.php?action=estimate'
# expect: {"hours":3,"rationale":"..."} if Grok is wired
```

If the second command returns `{"hours":null,...}`, check:
- `secrets.php` exists and has a real key (not `xai-REPLACE_ME`)
- `tail -f /var/log/apache2/error.log` while you re-run it — Grok errors are
  logged via `error_log()`

## Updating

Edit files in place — this dir **is** the deployed app. No copy step.

```bash
$EDITOR index.html       # or api.php
git add -p && git commit
# Refresh the browser (Ctrl+Shift+R for a hard refresh)
```

## Accessing from other machines

Apache binds to all interfaces by default, so hit `http://<this-host>/todo/`
from anywhere on your LAN.

## Gotchas worth knowing

- **`crypto.randomUUID()` and non-secure contexts.** Some browsers gate this
  on HTTPS. The client has a fallback, but if you ever see "Add" silently fail,
  check the devtools console.
- **`data/` permissions.** PHP runs as `www-data`. If `data/` isn't writable by
  `www-data`, POSTs return 500 with "write failed". The setgid trick
  (`chmod 2775` + `chgrp www-data`) keeps new files in the right group.
- **Grok model name.** xAI rotates these. If reports stop working after a
  while, check the current model name at https://console.x.ai/ and update
  `GROK_MODEL` in `secrets.php`.
- **Data is the source of truth.** `data/todos.json` is your real list. Back
  it up if you care about it (it's gitignored on purpose).

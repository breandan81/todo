# Priority DAG

Personal todo list with drag-to-reorder priority, Grok-powered hour estimates,
task decomposition into nested subtasks, and AI-written progress reports.

Vanilla HTML/JS frontend, tiny PHP API, JSON file storage. No build step, no
database. Clone into an Apache DocumentRoot and go.

## Features

- **Priority stack** — drag top-level tasks to reorder. Position drives
  MAYDAY / CAUTION / ROUTINE badges.
- **Hour estimates** — Grok guesses focused work time for each new task; shown
  as `~2.5h` badges with rationale on hover.
- **Task decomposition** — click **⫶** on any top-level task to ask Grok to
  break it into 2–8 concrete subtasks (study modules, project phases, etc.).
  The parent stays in the stack; subtasks expand underneath with
  expand/collapse, step numbers, and a `2/5` progress badge.
- **Parent/child sync** — checking the parent toggles all subtasks; completing
  subtasks individually marks the parent done when all are finished. Deleting a
  parent removes its subtasks. Drag-reorder moves the whole block together.
- **Telemetry** — open-task count, items cleared today, estimated hours logged
  today. "Generate Report" asks Grok for a short sitrep (or falls back to
  templated text).
- **Graceful degradation** — without a Grok key, the list still works; estimates
  are skipped and reports use local templates. Decomposition requires Grok.

## Files

| File                | What it does                                              |
| ------------------- | --------------------------------------------------------- |
| `index.html`        | UI: drag-reorder, subtasks, estimates, reports            |
| `api.php`           | REST API: list, save, estimate, decompose, report         |
| `assets/`           | Hero banner and empty-state artwork                       |
| `secrets.php`       | `GROK_API_KEY` and `GROK_MODEL`. **Not committed.**       |
| `secrets.example.php` | Template to copy when setting up `secrets.php`          |
| `data/todos.json`   | Your todo list. **Not committed.**                        |
| `.gitignore`        | Excludes `secrets.php`, `data/`, `*.log`                  |

## Todo schema

Each item in `data/todos.json` is an object:

```json
{
  "id": "id-mq8qvqil-dyx287i5",
  "text": "do another module of gold seal ifr ground school",
  "done": false,
  "createdAt": 1781136830973,
  "doneAt": null,
  "parentId": null,
  "expanded": true,
  "estimateHours": 2.5,
  "estimateRationale": "One IFR ground school module usually needs 2-3 hours...",
  "estimateStatus": "done",
  "decomposeStrategy": null
}
```

| Field               | Meaning                                                   |
| ------------------- | --------------------------------------------------------- |
| `id`                | Unique ID (UUID or fallback)                              |
| `text`              | Task description                                          |
| `done` / `doneAt`   | Completion state and timestamp (ms)                         |
| `parentId`          | `null` for top-level; parent's `id` for subtasks          |
| `expanded`          | Whether subtasks are visible (parents only)               |
| `estimateHours`     | Grok's hour estimate (`null` if unavailable)              |
| `estimateRationale` | One-line explanation for the estimate                     |
| `estimateStatus`    | `"pending"` while estimating, `"done"` when settled       |
| `decomposeStrategy` | Grok's one-line note on how it split the task (optional)  |

Top-level items define stack priority. Subtasks are stored immediately after
their parent in the array but are filtered by `parentId` for display.

## API endpoints

| Method | URL                            | Body / response |
| ------ | ------------------------------ | --------------- |
| `GET`  | `api.php`                      | `{todos: [...]}` |
| `POST` | `api.php`                      | body `{todos: [...]}` → `{ok: true, count: N}` |
| `POST` | `api.php?action=estimate`      | body `{text: "..."}` → `{hours, rationale}` |
| `POST` | `api.php?action=decompose`     | body `{text: "..."}` → `{subtasks: [...], strategy: "..."}` |
| `GET`  | `api.php?action=report`        | `{report: "..."}` |

**Fallbacks when Grok is unavailable:**

- `estimate` → `{hours: null, rationale: "estimation unavailable"}`
- `report` → templated text built from local stats
- `decompose` → HTTP 503 (no local fallback)

## First-time deploy

Requires Apache 2.4 with `mod_php` (PHP 8+) and the PHP `curl` extension.

```bash
# 1. Find your DocumentRoot (don't assume /var/www/html — this machine uses /shared/html)
grep -i DocumentRoot /etc/apache2/sites-enabled/*.conf

# 2. Clone into that DocumentRoot
cd /path/to/document-root
git clone git@github.com:breandan81/todo.git todo
cd todo

# 3. Create the data dir and make it writable by Apache
mkdir -p data
# If your user is in the www-data group:
chgrp www-data data && chmod 2775 data
# Otherwise (single-user dev machine):
chmod 777 data

# 4. Create secrets.php
cp secrets.example.php secrets.php
$EDITOR secrets.php   # paste your xAI key
```

`secrets.php` format:

```php
<?php
define('GROK_API_KEY', 'xai-...');
define('GROK_MODEL', 'grok-3');  // or grok-2-latest, etc.
```

The Grok key is optional for basic list use. Get one at https://console.x.ai/

## Smoke test after deploy

```bash
curl http://localhost/todo/api.php
# expect: {"todos":[]}

curl -X POST -H 'Content-Type: application/json' \
  -d '{"text":"write a blog post"}' \
  'http://localhost/todo/api.php?action=estimate'
# expect: {"hours":3,"rationale":"..."} if Grok is wired

curl -X POST -H 'Content-Type: application/json' \
  -d '{"text":"study for IFR written using goldseal ground school"}' \
  'http://localhost/todo/api.php?action=decompose'
# expect: {"subtasks":["...","..."],"strategy":"..."} if Grok is wired

curl 'http://localhost/todo/api.php?action=report'
# expect: {"report":"..."}
```

If estimate returns `{"hours":null,...}`:

- `secrets.php` exists and has a real key (not `xai-REPLACE_ME`)
- `tail -f /var/log/apache2/error.log` while you re-run — Grok errors are
  logged via `error_log()`

## Updating

This directory **is** the deployed app. Edit in place, commit, refresh the
browser (`Ctrl+Shift+R`).

```bash
$EDITOR index.html   # or api.php
git add -p && git commit && git push
```

## Accessing from other machines

Apache binds to all interfaces by default:

```
http://<this-host>/todo/
```

Works from anywhere on your LAN.

## Gotchas

- **`crypto.randomUUID()` and non-secure contexts.** Some browsers gate this on
  HTTPS. The client has a fallback; if "Add" silently fails, check devtools.
- **`data/` permissions.** PHP runs as `www-data`. If `data/` isn't writable,
  POSTs return 500 with "write failed". The setgid trick (`chmod 2775` +
  `chgrp www-data`) keeps new files in the right group.
- **Grok model name.** xAI rotates these. If AI features stop working, check
  https://console.x.ai/ and update `GROK_MODEL` in `secrets.php`.
- **Decompose is top-level only.** The split button appears on tasks without
  existing subtasks. Re-splitting isn't supported yet — delete subtasks first
  if you want a fresh breakdown.
- **Data is the source of truth.** `data/todos.json` is your real list. Back it
  up if you care about it (gitignored on purpose).
- **Flat splits from older versions.** Tasks decomposed before nested subtasks
  landed are plain siblings with no `parentId`. They still work; re-split if you
  want the expandable parent/child view.
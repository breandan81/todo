<?php
// Tiny todo API. Stores todos in data/todos.json.
//
// Endpoints:
//   GET  api.php               -> { todos: [...] }
//   POST api.php  (JSON body)  -> { todos: [...] }   replaces full list
//   GET  api.php?action=report     -> { report: "..." }
//   POST api.php?action=decompose  -> { subtasks: ["...", ...] }
//
// Later, the report endpoint is where a Grok call goes (server-side, so the
// API key never reaches the browser).

header('Content-Type: application/json');
header('Cache-Control: no-store');

@include __DIR__ . '/secrets.php';

$dataDir  = __DIR__ . '/data';
$dataFile = $dataDir . '/todos.json';

if (!is_dir($dataDir)) {
  @mkdir($dataDir, 0775, true);
}

function read_todos($file) {
  if (!file_exists($file)) return [];
  $raw = file_get_contents($file);
  $j = json_decode($raw, true);
  return is_array($j) ? $j : [];
}

function write_todos($file, $todos) {
  $fp = fopen($file, 'c+');
  if (!$fp) return false;
  if (!flock($fp, LOCK_EX)) { fclose($fp); return false; }
  ftruncate($fp, 0);
  rewind($fp);
  fwrite($fp, json_encode($todos, JSON_PRETTY_PRINT));
  fflush($fp);
  flock($fp, LOCK_UN);
  fclose($fp);
  return true;
}

$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? null;

if ($method === 'GET' && $action === 'report') {
  echo json_encode(['report' => generate_report(read_todos($dataFile))]);
  exit;
}

if ($method === 'GET') {
  echo json_encode(['todos' => read_todos($dataFile)]);
  exit;
}

if ($method === 'POST' && $action === 'estimate') {
  $body = json_decode(file_get_contents('php://input'), true);
  $text = is_array($body) ? trim((string)($body['text'] ?? '')) : '';
  if ($text === '') {
    http_response_code(400);
    echo json_encode(['error' => 'expected {text: "..."}']);
    exit;
  }
  $est = call_grok_estimate($text);
  if ($est === null) {
    // Fallback: leave hours null; client will just not show a badge.
    echo json_encode(['hours' => null, 'rationale' => 'estimation unavailable']);
    exit;
  }
  echo json_encode($est);
  exit;
}

if ($method === 'POST' && $action === 'decompose') {
  $body = json_decode(file_get_contents('php://input'), true);
  $text = is_array($body) ? trim((string)($body['text'] ?? '')) : '';
  if ($text === '') {
    http_response_code(400);
    echo json_encode(['error' => 'expected {text: "..."}']);
    exit;
  }
  $result = call_grok_decompose($text);
  if ($result === null) {
    http_response_code(503);
    echo json_encode(['error' => 'decomposition unavailable (Grok not configured or failed)']);
    exit;
  }
  echo json_encode($result);
  exit;
}

if ($method === 'POST') {
  $body = json_decode(file_get_contents('php://input'), true);
  if (!is_array($body) || !isset($body['todos']) || !is_array($body['todos'])) {
    http_response_code(400);
    echo json_encode(['error' => 'expected {todos: [...]}']);
    exit;
  }
  if (!write_todos($dataFile, $body['todos'])) {
    http_response_code(500);
    echo json_encode(['error' => 'write failed (check data/ writable by www-data)']);
    exit;
  }
  echo json_encode(['ok' => true, 'count' => count($body['todos'])]);
  exit;
}

http_response_code(405);
echo json_encode(['error' => 'method not allowed']);
exit;

// ---- Report generation ----------------------------------------------------
// If GROK_API_KEY is set in secrets.php, use Grok. Otherwise fall back to
// templated text so the app still works.

function grok_key_available() {
  return defined('GROK_API_KEY')
      && GROK_API_KEY !== ''
      && GROK_API_KEY !== 'xai-REPLACE_ME';
}

function call_grok_estimate($text) {
  if (!grok_key_available()) return null;
  $model = defined('GROK_MODEL') ? GROK_MODEL : 'grok-3';
  $ch = curl_init('https://api.x.ai/v1/chat/completions');
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_TIMEOUT => 20,
    CURLOPT_HTTPHEADER => [
      'Authorization: Bearer ' . GROK_API_KEY,
      'Content-Type: application/json',
    ],
    CURLOPT_POSTFIELDS => json_encode([
      'model' => $model,
      'response_format' => ['type' => 'json_object'],
      'messages' => [
        ['role' => 'system', 'content' =>
          "You estimate effort for a personal todo item. Reply with JSON only: "
          . "{\"hours\": <number>, \"rationale\": \"<one short sentence>\"}. "
          . "Be realistic: 'buy groceries' is ~1, 'write a blog post' is ~3, "
          . "'refactor a small module' is ~4, 'learn a new framework end-to-end' is ~20. "
          . "Use fractional hours for quick tasks (0.25, 0.5). Cap at 80. "
          . "Hours mean focused work time, not wall-clock time."],
        ['role' => 'user', 'content' => "Todo: " . $text],
      ],
      'max_tokens' => 150,
      'temperature' => 0.3,
    ]),
  ]);
  $resp = curl_exec($ch);
  $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);
  if (!$resp || $http >= 400) {
    error_log("Grok estimate failed: http=$http body=" . substr((string)$resp, 0, 300));
    return null;
  }
  $j = json_decode($resp, true);
  $content = $j['choices'][0]['message']['content'] ?? null;
  if (!$content) return null;
  $parsed = json_decode($content, true);
  if (!is_array($parsed) || !isset($parsed['hours'])) return null;
  $hours = max(0.0, min(80.0, (float)$parsed['hours']));
  return [
    'hours' => round($hours, 2),
    'rationale' => (string)($parsed['rationale'] ?? ''),
  ];
}

function call_grok_decompose($text) {
  if (!grok_key_available()) return null;
  $model = defined('GROK_MODEL') ? GROK_MODEL : 'grok-3';
  $ch = curl_init('https://api.x.ai/v1/chat/completions');
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_TIMEOUT => 30,
    CURLOPT_HTTPHEADER => [
      'Authorization: Bearer ' . GROK_API_KEY,
      'Content-Type: application/json',
    ],
    CURLOPT_POSTFIELDS => json_encode([
      'model' => $model,
      'response_format' => ['type' => 'json_object'],
      'messages' => [
        ['role' => 'system', 'content' =>
          "You break a personal todo into concrete, actionable subtasks. "
          . "Reply with JSON only: "
          . "{\"subtasks\": [\"<subtask>\", ...], \"strategy\": \"<one short sentence>\"}. "
          . "Rules: "
          . "Produce 2-8 subtasks, each a single clear action the user can check off. "
          . "For courses or study (e.g. ground school, IFR), split into sessions or modules "
          . "with specific goals — not vague 'study more'. "
          . "For projects, split into logical phases (prep, build, test, integrate). "
          . "For errands or one-step tasks, return a single subtask identical to the original "
          . "or 2 tightly scoped steps — do not invent busywork. "
          . "Order subtasks from first-to-do to last. "
          . "Each subtask text should be self-contained (readable without the parent). "
          . "Keep each subtask under 120 characters."],
        ['role' => 'user', 'content' => "Todo to break down: " . $text],
      ],
      'max_tokens' => 500,
      'temperature' => 0.5,
    ]),
  ]);
  $resp = curl_exec($ch);
  $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);
  if (!$resp || $http >= 400) {
    error_log("Grok decompose failed: http=$http body=" . substr((string)$resp, 0, 300));
    return null;
  }
  $j = json_decode($resp, true);
  $content = $j['choices'][0]['message']['content'] ?? null;
  if (!$content) return null;
  $parsed = json_decode($content, true);
  if (!is_array($parsed) || !isset($parsed['subtasks']) || !is_array($parsed['subtasks'])) {
    return null;
  }
  $subtasks = [];
  foreach ($parsed['subtasks'] as $st) {
    $s = trim((string)$st);
    if ($s !== '') $subtasks[] = $s;
  }
  if (count($subtasks) === 0) return null;
  if (count($subtasks) > 12) $subtasks = array_slice($subtasks, 0, 12);
  return [
    'subtasks' => $subtasks,
    'strategy' => (string)($parsed['strategy'] ?? ''),
  ];
}

function call_grok_text($prompt) {
  if (!grok_key_available()) return null;
  $model = defined('GROK_MODEL') ? GROK_MODEL : 'grok-3';
  $ch = curl_init('https://api.x.ai/v1/chat/completions');
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_TIMEOUT => 20,
    CURLOPT_HTTPHEADER => [
      'Authorization: Bearer ' . GROK_API_KEY,
      'Content-Type: application/json',
    ],
    CURLOPT_POSTFIELDS => json_encode([
      'model' => $model,
      'messages' => [
        ['role' => 'system', 'content' =>
          "You write short, witty, encouraging progress reports about a person's todo list. "
          . "Two or three sentences. Be specific to what they accomplished. Avoid generic "
          . "motivational clichés ('keep crushing it', 'you got this'). A little dry humor is welcome."],
        ['role' => 'user', 'content' => $prompt],
      ],
      'max_tokens' => 220,
      'temperature' => 0.8,
    ]),
  ]);
  $resp = curl_exec($ch);
  $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);
  if (!$resp || $http >= 400) {
    error_log("Grok call failed: http=$http body=" . substr((string)$resp, 0, 300));
    return null;
  }
  $j = json_decode($resp, true);
  return $j['choices'][0]['message']['content'] ?? null;
}

function build_grok_prompt($stats) {
  $lines = [];
  $lines[] = "Stats:";
  $lines[] = "- Total todos on the list: {$stats['total']}";
  $lines[] = "- Completed (all time): {$stats['done']}";
  $lines[] = "- Completed today: {$stats['today']}";
  $lines[] = "- Estimated focused hours invested today: {$stats['hours_today']}";
  $lines[] = "- Estimated focused hours invested lifetime (this list): {$stats['hours_total']}";
  $lines[] = "- Estimated focused hours remaining on open items: {$stats['hours_remaining']}";
  if (!empty($stats['recent_items'])) {
    $lines[] = "- Today's completed items (newest first, with estimated hours):";
    foreach (array_slice($stats['recent_items'], 0, 5) as $it) {
      $h = $it['h'] > 0 ? sprintf(' (~%sh)', rtrim(rtrim(number_format($it['h'], 2), '0'), '.')) : '';
      $lines[] = "  - {$it['t']}$h";
    }
  }
  if ($stats['top_remaining']) {
    $lines[] = "- Highest-priority remaining item: \"{$stats['top_remaining']}\"";
  } else {
    $lines[] = "- Nothing remaining.";
  }
  $lines[] = "";
  $lines[] = "Write a short encouraging progress report. Reference the hours invested today if non-trivial. Keep it 2-3 sentences.";
  return implode("\n", $lines);
}

function generate_report($todos) {
  $stats = build_stats($todos);

  // Try Grok first if we have a key; fall back to template on any failure.
  $grok = call_grok_text(build_grok_prompt($stats));
  if ($grok) return $grok;

  $total = $stats['total'];
  $today = $stats['today'];
  $recent = $stats['recent_titles'];
  $topRemaining = $stats['top_remaining'];

  if ($total === 0) {
    return "Empty list, empty mind. Add something to chase.";
  }
  if ($stats['done'] === 0 && $today === 0) {
    $t = $topRemaining ? " Top of the pile: \"$topRemaining\"." : '';
    return "Nothing crossed off yet — fresh slate.$t Pick one and start.";
  }

  $hToday = fmt_hours($stats['hours_today']);
  $hoursPart = $hToday ? " (~$hToday of focused work)" : '';
  $openers = [
    "$today down today$hoursPart.",
    "You knocked out $today today$hoursPart.",
    "$today " . ($today === 1 ? 'task' : 'tasks') . " cleared today$hoursPart.",
    "Today's tally: $today$hoursPart.",
  ];
  if ($today >= 3) {
    $middles = [" That's a real streak.", " Momentum looks good.", " Keep that pace."];
  } elseif ($today === 2) {
    $middles = [" Solid pair.", " Two is a pattern starting."];
  } elseif ($today === 1) {
    $middles = [" One is more than zero — counts.", " First one's the hardest."];
  } else {
    $middles = [" Today was a planning day, maybe.", " Tomorrow's a new chance."];
  }

  $titlePart = '';
  if (!empty($recent)) {
    $highlights = array_map(fn($t) => "\"$t\"", array_slice($recent, 0, 2));
    $titlePart = ' Highlights: ' . implode(', ', $highlights) . '.';
  }

  if ($topRemaining) {
    $closers = [" Next up: \"$topRemaining\".", " On deck: \"$topRemaining\"."];
  } else {
    $closers = [' List is clear — go enjoy something.', ' Nothing left. Take the win.'];
  }

  return $openers[array_rand($openers)]
    . $middles[array_rand($middles)]
    . $titlePart
    . $closers[array_rand($closers)];
}

function children_of($todos, $parentId) {
  $kids = [];
  foreach ($todos as $t) {
    if (($t['parentId'] ?? null) === $parentId) $kids[] = $t;
  }
  return $kids;
}

function is_open_leaf($todos, $t) {
  if (!empty($t['done'])) return false;
  if (!empty($t['parentId'])) return true;
  return count(children_of($todos, $t['id'])) === 0;
}

function build_stats($todos) {
  $total = count($todos);
  $done = 0;
  $today = 0;
  $hoursToday = 0.0;
  $hoursTotal = 0.0;
  $hoursRemaining = 0.0;
  $recentItems = [];   // [{t, at, h}]
  $topRemaining = null;
  $todayStart = strtotime('today');
  foreach ($todos as $t) {
    $h = isset($t['estimateHours']) ? (float)$t['estimateHours'] : 0.0;
    $isChild = !empty($t['parentId']);
    $hasKids = count(children_of($todos, $t['id'])) > 0;
    if (!empty($t['done'])) {
      $done++;
      if ($isChild || !$hasKids) {
        $hoursTotal += $h;
        $doneAt = isset($t['doneAt']) ? intval($t['doneAt'] / 1000) : 0;
        if ($doneAt >= $todayStart) {
          $today++;
          $hoursToday += $h;
          $recentItems[] = ['t' => $t['text'], 'at' => $doneAt, 'h' => $h];
        }
      }
    } else {
      if (is_open_leaf($todos, $t)) {
        $hoursRemaining += $h;
      }
      if ($topRemaining === null && empty($t['parentId'])) {
        $topRemaining = $t['text'];
      }
    }
  }
  usort($recentItems, fn($a, $b) => $b['at'] - $a['at']);
  $recentTitles = array_map(fn($x) => $x['t'], $recentItems);
  return [
    'total' => $total,
    'done' => $done,
    'today' => $today,
    'hours_today' => round($hoursToday, 2),
    'hours_total' => round($hoursTotal, 2),
    'hours_remaining' => round($hoursRemaining, 2),
    'recent_items' => $recentItems,
    'recent_titles' => $recentTitles,
    'top_remaining' => $topRemaining,
  ];
}

function fmt_hours($h) {
  if ($h <= 0) return '';
  if ($h < 1) return round($h * 60) . ' min';
  if ($h < 10) return rtrim(rtrim(number_format($h, 1), '0'), '.') . ' h';
  return round($h) . ' h';
}

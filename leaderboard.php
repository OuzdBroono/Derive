<?php
// Simple global leaderboard for DÉRIVE (best score per pseudo)
// Storage: JSON file on disk (no database)
// Place this file next to your .html as "leaderboard.php"

// ===== Config =====
$DATA_FILE = __DIR__ . '/scores.json';
$MAX_NAME_LEN = 16;
$MIN_NAME_LEN = 3;
$TOP_N = 25;
$MAX_SCORE = 1000000000; // anti-abuse basic cap (1e9)

// Allow CORS if you serve HTML from a different domain (optional)
// header('Access-Control-Allow-Origin: *');

header('Content-Type: application/json; charset=utf-8');

function respond($arr, $code=200){
  http_response_code($code);
  echo json_encode($arr, JSON_UNESCAPED_UNICODE);
  exit;
}

function clean_name($name){
  $name = trim((string)$name);
  if (strlen($name) < 3 || strlen($name) > 16) return null;
  if (!preg_match('/^[A-Za-z0-9_]+$/', $name)) return null;
  return $name;
}

function load_db($file){
  if (!file_exists($file)) return [];
  $raw = @file_get_contents($file);
  if ($raw === false || $raw === '') return [];
  $data = json_decode($raw, true);
  return is_array($data) ? $data : [];
}

function save_db($file, $data){
  // Atomic write
  $tmp = $file . '.tmp';
  $json = json_encode($data, JSON_UNESCAPED_UNICODE);
  if (@file_put_contents($tmp, $json, LOCK_EX) === false) return false;
  return @rename($tmp, $file);
}

function get_sorted_rows($db){
  // $db is keyed by lowercase name
  $rows = array_values($db);
  usort($rows, function($a, $b){
    if ($a['score'] === $b['score']) return $b['updated'] <=> $a['updated'];
    return $b['score'] <=> $a['score'];
  });
  return $rows;
}

$action = $_REQUEST['action'] ?? 'top';

if ($action === 'submit') {
  if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(['ok'=>false, 'error'=>'POST required'], 405);

  $name = clean_name($_POST['name'] ?? '');
  if (!$name) respond(['ok'=>false, 'error'=>'invalid_name'], 400);

  $score = intval($_POST['score'] ?? 0);
  if ($score < 0) $score = 0;
  if ($score > $MAX_SCORE) $score = $MAX_SCORE;

  // Ignore zero scores to avoid polluting, but still return ok
  if ($score <= 0) respond(['ok'=>true, 'stored'=>false, 'reason'=>'score_zero']);

  // Open file with lock to avoid races
  $fp = @fopen($DATA_FILE, 'c+');
  if (!$fp) respond(['ok'=>false, 'error'=>'cannot_open_data'], 500);

  if (!flock($fp, LOCK_EX)) { fclose($fp); respond(['ok'=>false, 'error'=>'cannot_lock'], 500); }

  // Read current
  $size = filesize($DATA_FILE);
  $raw = $size > 0 ? fread($fp, $size) : '';
  $db = $raw ? json_decode($raw, true) : [];
  if (!is_array($db)) $db = [];

  $key = strtolower($name);
  $now = time();

  $prev = $db[$key] ?? null;
  $prevScore = is_array($prev) ? intval($prev['score'] ?? 0) : 0;

  // Keep best score only
  if ($score > $prevScore) {
    $db[$key] = [
      'name' => $name,
      'score' => $score,
      'updated' => $now
    ];
    // Write from start
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($db, JSON_UNESCAPED_UNICODE));
    fflush($fp);
  }

  flock($fp, LOCK_UN);
  fclose($fp);

  respond(['ok'=>true, 'stored'=>($score > $prevScore), 'best'=>$db[$key]['score'] ?? $prevScore]);
}

if ($action === 'top') {
  $db = load_db($DATA_FILE);
  $rows = get_sorted_rows($db);
  $top = array_slice($rows, 0, $TOP_N);

  $out = [];
  $rank = 1;
  foreach ($top as $row){
    $out[] = [
      'rank' => $rank++,
      'name' => $row['name'],
      'score' => intval($row['score']),
      'updated' => intval($row['updated'])
    ];
  }
  respond(['ok'=>true, 'top'=>$out]);
}

if ($action === 'find') {
  $name = clean_name($_GET['name'] ?? '');
  if (!$name) respond(['ok'=>false, 'error'=>'invalid_name'], 400);

  $db = load_db($DATA_FILE);
  $rows = get_sorted_rows($db);

  $key = strtolower($name);
  $foundRow = $db[$key] ?? null;
  if (!$foundRow) respond(['ok'=>true, 'found'=>false]);

  // compute rank
  $rank = 1;
  foreach ($rows as $row){
    if (strtolower($row['name']) === $key) break;
    $rank++;
  }

  // Always also return top for convenience
  $top = array_slice($rows, 0, $TOP_N);
  $outTop = [];
  $r = 1;
  foreach ($top as $row){
    $outTop[] = [
      'rank' => $r++,
      'name' => $row['name'],
      'score' => intval($row['score']),
      'updated' => intval($row['updated'])
    ];
  }

  respond([
    'ok'=>true,
    'found'=>true,
    'name'=>$foundRow['name'],
    'score'=>intval($foundRow['score']),
    'rank'=>$rank,
    'top'=>$outTop
  ]);
}

respond(['ok'=>false, 'error'=>'unknown_action'], 400);

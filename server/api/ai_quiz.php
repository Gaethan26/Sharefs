<?php
declare(strict_types=1);
/* =========================================================================
   Questions générées par l'IA locale pour « Genre tu l'as vu !? »
   - au choix de l'œuvre, make_quiz() sert 5 questions IA jamais vues par les deux joueurs
   - pas encore prêtes et Mac en ligne : réponse 409 « ai_pending », rien n'est enregistré ;
     l'app (www/ai-loader.js) affiche le Snake et relance le choix jusqu'à ce qu'elles soient prêtes
   - Mac éteint, plus de 3 min d'attente ou génération impossible : questions classiques
   ========================================================================= */

const AI_SCHEMA_MARK = __DIR__ . '/.ai-schema-v4';
const AI_HEARTBEAT = __DIR__ . '/.ai-heartbeat';
const AI_POOL_MIN = 15;     // questions minimum par œuvre demandée
const AI_POOL_MAX = 60;     // plafond pour les œuvres très jouées
const AI_WAIT_MAX = 180;    // secondes d'attente maximum avant les questions classiques
const AI_WORKER_ALIVE = 90; // le worker est considéré en ligne s'il a appelé l'API depuis moins de 90 s

function ai_ready(): bool { return is_file(AI_SCHEMA_MARK); }
function ai_worker_alive(): bool { return is_file(AI_HEARTBEAT) && time() - (int) @filemtime(AI_HEARTBEAT) < AI_WORKER_ALIVE; }

/* Connexion séparée, hors de la transaction de la partie : la file d'attente survit au refus « ai_pending » */
function ai_db(): PDO {
  static $pdo = null;
  if ($pdo) return $pdo;
  $pdo = new PDO('mysql:host=' . cfg('db_host', 'localhost') . ';dbname=' . cfg('db_name') . ';charset=utf8mb4',
    cfg('db_user'), cfg('db_pass'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
  $pdo->exec("SET time_zone = '+00:00'");
  return $pdo;
}
function aq(string $sql, array $p = []): PDOStatement { $s = ai_db()->prepare($sql); $s->execute($p); return $s; }

/* Création des tables : appelée par le worker, jamais pendant une partie (un CREATE TABLE validerait la transaction) */
function ai_schema(): void {
  if (ai_ready()) return;
  aq("CREATE TABLE IF NOT EXISTS ai_works (
      work_id VARCHAR(80) NOT NULL PRIMARY KEY, t CHAR(1) NOT NULL DEFAULT '', ti VARCHAR(255) NOT NULL,
      y SMALLINT NULL, c VARCHAR(255) NULL, requests INT NOT NULL DEFAULT 1, requested_at DATETIME NOT NULL,
      generated_at DATETIME NULL, last_added INT NOT NULL DEFAULT 0, wait_since DATETIME NULL, KEY (requested_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
  foreach (['last_added INT NOT NULL DEFAULT 0', 'wait_since DATETIME NULL'] as $col) {
    try { aq("ALTER TABLE ai_works ADD COLUMN $col"); } catch (PDOException $e) { /* colonne déjà là */ }
  }
  aq("CREATE TABLE IF NOT EXISTS ai_questions (
      id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, work_id VARCHAR(80) NOT NULL,
      q VARCHAR(300) NOT NULL, opts TEXT NOT NULL, ans TINYINT UNSIGNED NOT NULL, qhash CHAR(40) NOT NULL,
      created_at DATETIME NOT NULL, UNIQUE KEY (qhash), KEY (work_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
  aq("CREATE TABLE IF NOT EXISTS ai_votes (
      question_id INT UNSIGNED NOT NULL, user_id VARCHAR(64) NOT NULL, vote TINYINT NOT NULL, created_at DATETIME NOT NULL,
      PRIMARY KEY (question_id, user_id), KEY (user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
  aq("CREATE TABLE IF NOT EXISTS ai_seen (
      question_id INT UNSIGNED NOT NULL, user_id VARCHAR(64) NOT NULL, seen_at DATETIME NOT NULL,
      PRIMARY KEY (question_id, user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
  aq("CREATE TABLE IF NOT EXISTS ai_review_notes (
      question_id INT UNSIGNED NOT NULL PRIMARY KEY, reason VARCHAR(20) NOT NULL DEFAULT '', edited TINYINT NOT NULL DEFAULT 0,
      created_at DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
  @file_put_contents(AI_SCHEMA_MARK, date('c'));
}

function ai_work_fields($w): ?array {
  if (!is_array($w)) return null;
  $id = (string) ($w['id'] ?? '');
  $ti = trim((string) ($w['ti'] ?? $w['title'] ?? ''));
  if ($id === '' || $ti === '' || strlen($id) > 80) return null;
  $y = $w['y'] ?? null;
  return [$id, substr((string) ($w['t'] ?? ''), 0, 1), mb_substr($ti, 0, 255),
          is_numeric($y) ? (int) $y : null, mb_substr((string) ($w['c'] ?? ''), 0, 255)];
}

function ai_uids($uids): array {
  return array_values(array_filter(array_map('strval', is_array($uids) ? array_values($uids) : []),
    fn($u) => $u !== '' && strlen($u) <= 64));
}

/* Les œuvres proposées dans une partie passent en file d'attente pour le worker */
function ai_quiz_request(array $works): void {
  foreach ($works as $w) {
    $f = ai_work_fields($w);
    if (!$f) continue;
    aq('INSERT INTO ai_works (work_id, t, ti, y, c, requests, requested_at) VALUES (?, ?, ?, ?, ?, 1, UTC_TIMESTAMP())
        ON DUPLICATE KEY UPDATE requests = requests + (requested_at < UTC_TIMESTAMP() - INTERVAL 5 MINUTE),
        requested_at = UTC_TIMESTAMP()', $f);
  }
}

/* Questions jamais vues par ces joueurs, ni rejetées : par Gaethan (celia review, décisif),
   ou par les joueurs (au moins 2 👎 et plus de 👎 que de 👍, sauf si Gaethan l'a validée) */
const AI_ADMIN = '__admin__';
const AI_REJECTED_SQL = " AND id NOT IN (SELECT question_id FROM ai_votes GROUP BY question_id
  HAVING SUM(user_id = '__admin__' AND vote < 0) > 0
      OR (SUM(user_id = '__admin__' AND vote > 0) = 0 AND SUM(vote < 0) >= 2 AND SUM(vote < 0) > SUM(vote > 0)))";
function ai_unseen_sql(array $uids): array {
  if (!$uids) return [AI_REJECTED_SQL, []];
  return [AI_REJECTED_SQL . ' AND id NOT IN (SELECT question_id FROM ai_seen WHERE user_id IN ('
    . implode(',', array_fill(0, count($uids), '?')) . '))', $uids];
}

function ai_quiz_available(string $workId, array $uids): int {
  [$sql, $p] = ai_unseen_sql($uids);
  return (int) aq('SELECT COUNT(*) FROM ai_questions WHERE work_id = ?' . $sql, array_merge([$workId], $p))->fetchColumn();
}

/* Faut-il faire patienter le joueur (Snake) plutôt que servir des questions classiques ? */
function ai_should_wait(string $workId): bool {
  if (!ai_worker_alive()) return false;
  $w = aq('SELECT wait_since, generated_at, last_added FROM ai_works WHERE work_id = ?', [$workId])->fetch();
  if (!$w) return false;
  $since = $w['wait_since'] ? strtotime($w['wait_since'] . ' UTC') : 0;
  $fresh = !$since || time() - $since > AI_WAIT_MAX + 60;        // nouvelle attente (ou ancienne attente abandonnée)
  if ($fresh && $w['generated_at'] && (int) $w['last_added'] === 0
      && !aq('SELECT 1 FROM ai_questions WHERE work_id = ? LIMIT 1', [$workId])->fetchColumn()) {
    return false;                                                 // déjà tenté sans résultat (pas de fiche) : pas d'attente
  }
  if ($fresh) {
    aq('UPDATE ai_works SET wait_since = UTC_TIMESTAMP() WHERE work_id = ?', [$workId]);
    return true;
  }
  if (time() - $since > AI_WAIT_MAX) return false;                 // trop long : questions classiques
  $gen = $w['generated_at'] ? strtotime($w['generated_at'] . ' UTC') : 0;
  if ($gen >= $since && (int) $w['last_added'] === 0) {             // l'IA a essayé sans rien produire (pas de fiche…)
    aq('UPDATE ai_works SET wait_since = UTC_TIMESTAMP() - INTERVAL ? SECOND WHERE work_id = ?', [AI_WAIT_MAX + 31, $workId]);
    return false;                                                   // attente close, plus prioritaire pour le worker
  }
  return true;
}

/* ---------- Questions qui « s'entrechoquent » : l'une donne la réponse de l'autre ---------- */
const AI_STOP = ['les','des','une','un','la','le','du','de','sur','par','est','son','ses','sa','aux','qui','que','quoi','dans','sous',
  'avec','pour','sans','vers','chez','entre','comme','mais','leur','leurs','elle','elles','cette','celui','celle','tout','tous','plus',
  'moins','tres','bien','etre','avoir','fait','quel','quelle','quels','quelles','pourquoi','comment','ou','il','ils','au','en','et','a',
  'the','and','of','lors','apres','avant','pendant','alors','dont','ce','ces','se','ne','pas','on','y'];
function ai_norm(string $s): string {
  $s = mb_strtolower($s);
  $s = strtr($s, ['à'=>'a','â'=>'a','ä'=>'a','á'=>'a','ã'=>'a','ç'=>'c','é'=>'e','è'=>'e','ê'=>'e','ë'=>'e','î'=>'i','ï'=>'i','í'=>'i',
    'ô'=>'o','ö'=>'o','ó'=>'o','õ'=>'o','ù'=>'u','û'=>'u','ü'=>'u','ú'=>'u','ÿ'=>'y','ñ'=>'n','œ'=>'oe','æ'=>'ae','’'=>"'"]);
  return trim(preg_replace('/[^a-z0-9]+/', ' ', $s));
}
function ai_words(string $s): array {
  return array_values(array_filter(explode(' ', ai_norm($s)), fn($w) => strlen($w) >= 3 && !in_array($w, AI_STOP, true)));
}
/* $a et $b : ['q' => intitulé, 'good' => bonne réponse] */
function ai_collide(array $a, array $b): bool {
  $ga = ai_norm($a['good']); $gb = ai_norm($b['good']);
  if ($ga !== '' && $ga === $gb) return true;                               // même réponse deux fois
  foreach ([[$a, $b], [$b, $a]] as [$x, $y]) {
    $qy = ' ' . ai_norm($y['q']) . ' ';
    $g = ai_norm($x['good']);
    if (strlen($g) >= 4 && strpos($qy, " $g ") !== false) return true;       // la réponse de l'une est écrite dans l'autre
    $w = ai_words($x['good']);
    if ($w && count(array_filter($w, fn($t) => strpos($qy, " $t ") !== false)) / count($w) >= (count($w) <= 2 ? 1 : .75)) return true;
  }
  return false;                                    // les quasi-doublons sont déjà écartés à la génération (Mac)
}

/* Prend $n questions jamais vues par ces joueurs, qui ne se donnent pas la réponse entre elles
   (dans la transaction de la partie : marquées vues seulement si elle aboutit) */
function ai_quiz_take(string $workId, array $uids, int $n = 5): array {
  [$sql, $p] = ai_unseen_sql($uids);
  $n = max(1, min(10, $n));
  $rows = q('SELECT id, q, opts, ans FROM ai_questions WHERE work_id = ?' . $sql . ' ORDER BY RAND() LIMIT 40',
    array_merge([$workId], $p))->fetchAll();
  $out = []; $picked = [];
  foreach ($rows as $r) {
    if (count($out) >= $n) break;
    $opts = json_decode($r['opts'], true);
    if (!is_array($opts) || count($opts) !== 4) continue;
    $good = $opts[(int) $r['ans']];
    $me = ['q' => $r['q'], 'good' => $good];
    foreach ($picked as $o) if (ai_collide($me, $o)) continue 2;            // le questionnaire reste un vrai test
    $picked[] = $me;
    shuffle($opts);                                                          // ordre différent à chaque partie
    $out[] = ['q' => $r['q'], 'opts' => array_values($opts), 'ans' => array_search($good, $opts, true)];
    foreach ($uids as $u) q('INSERT IGNORE INTO ai_seen (question_id, user_id, seen_at) VALUES (?, ?, UTC_TIMESTAMP())', [$r['id'], $u]);
  }
  return $out;
}

/* Remplace make_quiz() : IA d'abord, attente (Snake) si utile, questions classiques en secours */
function ai_make_quiz($work, $picks, $uids, callable $classic): array {
  $ai = [];
  try {
    if (ai_ready()) {
      ai_quiz_request(is_array($picks) && $picks ? $picks : [$work]);
      $f = ai_work_fields($work);
      $u = ai_uids($uids);
      if ($f) {
        if (ai_quiz_available($f[0], $u) < 5 && ai_should_wait($f[0])) fail(409, 'ai_pending');
        aq('UPDATE ai_works SET wait_since = NULL WHERE work_id = ?', [$f[0]]);
        $ai = ai_quiz_take($f[0], $u, 5);
      }
    }
  } catch (HttpError $e) {
    throw $e;
  } catch (Throwable $e) {
    error_log('ai_quiz: ' . $e->getMessage());
    $ai = [];
  }
  if (count($ai) >= 5) return array_slice($ai, 0, 5);
  $cl = $classic();
  return array_merge($ai, array_slice($cl, 0, max(0, count($cl) - count($ai))));
}

/* Pour le worker : d'abord les œuvres qu'un joueur attend, puis les réserves trop petites */
function ai_quiz_pending(int $limit = 3): array {
  ai_schema();
  @touch(AI_HEARTBEAT);
  return aq('SELECT w.work_id, w.t, w.ti, w.y, w.c, COUNT(qq.id) AS have,
        (w.wait_since IS NOT NULL AND w.wait_since > UTC_TIMESTAMP() - INTERVAL ' . (AI_WAIT_MAX + 30) . ' SECOND) AS urgent
      FROM ai_works w LEFT JOIN ai_questions qq ON qq.work_id = w.work_id
      GROUP BY w.work_id, w.t, w.ti, w.y, w.c, w.requests, w.requested_at, w.generated_at, w.wait_since
      HAVING urgent = 1 OR (have < LEAST(?, ? + 5 * w.requests)
        AND (w.generated_at IS NULL OR w.generated_at < UTC_TIMESTAMP() - INTERVAL 30 MINUTE))
      ORDER BY urgent DESC, w.requested_at DESC LIMIT ' . max(1, min(20, $limit)), [AI_POOL_MAX, AI_POOL_MIN])->fetchAll();
}

function ai_qhash(string $workId, string $qt): string {
  return sha1($workId . '|' . preg_replace('/[^a-z0-9]+/', '', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $qt) ?: $qt)));
}

/* ---------- Votes des joueurs (👍/👎) : qualité du service et données d'entraînement du futur modèle ---------- */
/* Parmi les questions d'un questionnaire terminé, celles de Celia que ce joueur a vues (on ne vote que sur ce qu'on a joué) */
function ai_feedback_check(string $workId, array $qs, string $uid): array {
  $out = [];
  foreach (array_slice($qs, 0, 10) as $i => $qt) {
    $qt = ai_clean_text($qt);
    if ($qt === '') continue;
    $r = aq('SELECT qq.id, v.vote FROM ai_questions qq JOIN ai_seen s ON s.question_id = qq.id AND s.user_id = ?
             LEFT JOIN ai_votes v ON v.question_id = qq.id AND v.user_id = ? WHERE qq.qhash = ?',
      [$uid, $uid, ai_qhash($workId, $qt)])->fetch();
    if ($r) $out[] = ['i' => (int) $i, 'vote' => $r['vote'] === null ? 0 : (int) $r['vote']];
  }
  return $out;
}

function ai_feedback_vote(string $workId, string $qt, int $vote, string $uid): bool {
  if (!in_array($vote, [-1, 0, 1], true)) fail(400, 'bad_vote');
  $id = aq('SELECT qq.id FROM ai_questions qq JOIN ai_seen s ON s.question_id = qq.id AND s.user_id = ? WHERE qq.qhash = ?',
    [$uid, ai_qhash($workId, ai_clean_text($qt))])->fetchColumn();
  if (!$id) fail(404, 'unknown_question');
  if ($vote === 0) aq('DELETE FROM ai_votes WHERE question_id = ? AND user_id = ?', [$id, $uid]);
  else aq('REPLACE INTO ai_votes (question_id, user_id, vote, created_at) VALUES (?, ?, ?, UTC_TIMESTAMP())', [$id, $uid, $vote]);
  return true;
}

/* Questions validées pour l'entraînement : validées par Gaethan (celia review),
   ou par les joueurs (au moins un 👍, deux fois plus de 👍 que de 👎) et non rejetées par Gaethan */
function ai_feedback_export(): array {
  $rows = aq("SELECT qq.work_id, w.t, w.ti, qq.q, qq.opts, qq.ans, SUM(v.vote > 0) AS up, SUM(v.vote < 0) AS down,
        SUM(v.user_id = '__admin__' AND v.vote > 0) AS admin_ok, SUM(v.user_id = '__admin__' AND v.vote < 0) AS admin_ko
      FROM ai_questions qq JOIN ai_votes v ON v.question_id = qq.id JOIN ai_works w ON w.work_id = qq.work_id
      GROUP BY qq.id, qq.work_id, w.t, w.ti, qq.q, qq.opts, qq.ans
      HAVING admin_ko = 0 AND (admin_ok > 0 OR (up >= 1 AND up >= 2 * down))
      ORDER BY admin_ok DESC, up DESC LIMIT 20000")->fetchAll();
  foreach ($rows as &$r) { $r['opts'] = json_decode($r['opts'], true); $r['ans'] = (int) $r['ans']; $r['up'] = (int) $r['up']; $r['down'] = (int) $r['down']; }
  return $rows;
}

/* ---------- Revue par Gaethan (celia review, via le worker authentifié par clé) ---------- */
function ai_review_list(int $limit = 20): array {
  $rows = aq("SELECT qq.id, w.t, w.ti, qq.q, qq.opts, qq.ans,
        (SELECT COUNT(*) FROM ai_votes v WHERE v.question_id = qq.id AND v.vote > 0 AND v.user_id <> '__admin__') AS up,
        (SELECT COUNT(*) FROM ai_votes v WHERE v.question_id = qq.id AND v.vote < 0 AND v.user_id <> '__admin__') AS down
      FROM ai_questions qq JOIN ai_works w ON w.work_id = qq.work_id
      WHERE qq.id NOT IN (SELECT question_id FROM ai_votes WHERE user_id = '__admin__')
      ORDER BY (SELECT COUNT(*) FROM ai_votes v WHERE v.question_id = qq.id) DESC, qq.id DESC
      LIMIT " . max(1, min(50, $limit)))->fetchAll();
  foreach ($rows as &$r) { $r['opts'] = json_decode($r['opts'], true); $r['ans'] = (int) $r['ans']; $r['id'] = (int) $r['id']; }
  return $rows;
}

const AI_REASONS = ['question', 'reponse', 'choix', 'facile', 'fuite', 'autre'];
/* Vote décisif de Gaethan. Correction possible avant validation : intitulé, choix, bonne réponse.
   Motif de rejet : question floue, réponse fausse, mauvais choix, trop facile, dévoile une autre question. */
function ai_review_vote(int $id, int $vote, string $reason = '', ?array $edit = null): bool {
  if (!in_array($vote, [-1, 0, 1], true)) fail(400, 'bad_vote');
  $row = aq('SELECT work_id, q, opts, ans FROM ai_questions WHERE id = ?', [$id])->fetch();
  if (!$row) fail(404, 'unknown_question');
  if ($vote === 0) {
    aq('DELETE FROM ai_votes WHERE question_id = ? AND user_id = ?', [$id, AI_ADMIN]);
    aq('DELETE FROM ai_review_notes WHERE question_id = ?', [$id]);
    return true;
  }
  $edited = 0;
  if ($vote === 1 && $edit) {
    $qt = ai_clean_text($edit['q'] ?? $row['q']);
    $opts = array_values(array_map('ai_clean_text', (array) ($edit['opts'] ?? json_decode($row['opts'], true))));
    $ans = $edit['ans'] ?? (int) $row['ans'];
    if (mb_strlen($qt) < 10 || mb_strlen($qt) > 300 || count($opts) !== 4 || !is_int($ans) || $ans < 0 || $ans > 3) fail(400, 'bad_edit');
    if (count(array_unique(array_map('mb_strtolower', $opts))) !== 4) fail(400, 'duplicate_choices');
    foreach ($opts as $o) if ($o === '' || mb_strlen($o) > 120) fail(400, 'bad_edit');
    if (mb_strlen($opts[$ans]) >= 3 && mb_stripos($qt, $opts[$ans]) !== false) fail(400, 'answer_in_question');
    $edited = (int) ($qt !== $row['q'] || $opts !== json_decode($row['opts'], true) || $ans !== (int) $row['ans']);
    if ($edited) {
      try {
        aq('UPDATE ai_questions SET q = ?, opts = ?, ans = ?, qhash = ? WHERE id = ?',
          [$qt, json_encode($opts, JSON_UNESCAPED_UNICODE), $ans, ai_qhash($row['work_id'], $qt), $id]);
      } catch (PDOException $e) { fail(409, 'duplicate_question'); }
    }
  }
  $reason = $vote < 0 && in_array($reason, AI_REASONS, true) ? $reason : '';
  aq('REPLACE INTO ai_votes (question_id, user_id, vote, created_at) VALUES (?, ?, ?, UTC_TIMESTAMP())', [$id, AI_ADMIN, $vote]);
  aq('REPLACE INTO ai_review_notes (question_id, reason, edited, created_at) VALUES (?, ?, ?, UTC_TIMESTAMP())', [$id, $reason, $edited]);
  return true;
}

function ai_review_stats(): array {
  $r = aq("SELECT (SELECT COUNT(*) FROM ai_questions) AS total,
      (SELECT COUNT(DISTINCT question_id) FROM ai_votes WHERE user_id = '__admin__') AS reviewed")->fetch();
  $reasons = [];
  foreach (aq("SELECT reason, COUNT(*) AS n FROM ai_review_notes WHERE reason <> '' GROUP BY reason")->fetchAll() as $x) $reasons[$x['reason']] = (int) $x['n'];
  return ['total' => (int) $r['total'], 'reviewed' => (int) $r['reviewed'], 'validated' => count(ai_feedback_export()),
    'corrected' => (int) aq('SELECT COUNT(*) FROM ai_review_notes WHERE edited = 1')->fetchColumn(), 'reasons' => (object) $reasons];
}

/* Texte brut uniquement : pas de balise ni de caractère de contrôle (défense en profondeur contre l'injection HTML) */
function ai_clean_text($s): string {
  $s = is_scalar($s) ? (string) $s : '';
  if (!mb_check_encoding($s, 'UTF-8')) return '';
  $s = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', strip_tags($s));
  return trim(str_replace(['<', '>'], '', $s));
}

/* Dépôt des questions générées, contrôlées une à une */
function ai_quiz_store(string $workId, array $questions): int {
  ai_schema();
  @touch(AI_HEARTBEAT);
  if (!aq('SELECT 1 FROM ai_works WHERE work_id = ?', [$workId])->fetchColumn()) fail(404, 'unknown_work');
  $added = 0;
  foreach (array_slice($questions, 0, 20) as $x) {
    if (!is_array($x)) continue;
    $qt = ai_clean_text($x['q'] ?? '');
    $opts = array_values(array_map('ai_clean_text', (array) ($x['opts'] ?? [])));
    $ans = $x['ans'] ?? null;
    if (mb_strlen($qt) < 10 || mb_strlen($qt) > 300 || count($opts) !== 4 || !is_int($ans) || $ans < 0 || $ans > 3) continue;
    if (count(array_unique(array_map('mb_strtolower', $opts))) !== 4) continue;
    foreach ($opts as $o) if ($o === '' || mb_strlen($o) > 120) continue 2;
    $good = $opts[$ans];
    if (mb_strlen($good) >= 3 && mb_stripos($qt, $good) !== false) continue;   // réponse dans l'intitulé
    $st = aq('INSERT IGNORE INTO ai_questions (work_id, q, opts, ans, qhash, created_at) VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP())',
      [$workId, $qt, json_encode($opts, JSON_UNESCAPED_UNICODE), $ans, ai_qhash($workId, $qt)]);
    $added += $st->rowCount();
  }
  aq('UPDATE ai_works SET generated_at = UTC_TIMESTAMP(), last_added = ? WHERE work_id = ?', [$added, $workId]);
  return $added;
}

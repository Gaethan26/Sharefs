<?php
declare(strict_types=1);
/* Scénarios serveur du quiz IA (appelé par tests/ia/run.sh) */
[, $api, $kit, $key] = $argv;
chdir($api);
require "$api/lib.php";
require "$api/ai_quiz.php";

$fails = 0;
function ok(bool $c, string $msg): void { global $fails; echo ($c ? "  ✓ " : "  ✗ ") . $msg . "\n"; if (!$c) $fails++; }
function http(string $method, string $action, ?string $key, ?array $body = null): array {
  $h = "Content-Type: application/json\r\n" . ($key ? "X-AI-Key: $key\r\n" : '');
  $ctx = stream_context_create(['http' => ['method' => $method, 'header' => $h, 'ignore_errors' => true,
    'content' => $body === null ? '' : json_encode($body)]]);
  $r = file_get_contents("http://127.0.0.1:18432/api/ai_worker.php?action=$action", false, $ctx);
  preg_match('#HTTP/\S+ (\d+)#', $http_response_header[0] ?? '', $m);
  return [(int) ($m[1] ?? 0), json_decode((string) $r, true)];
}
function worker(string $kit): void { shell_exec('python3 ' . escapeshellarg("$kit/sharefs_worker.py") . ' --once 2>&1'); }
$classic = fn() => array_map(fn($i) => ['q' => "Classique $i", 'opts' => ['a', 'b', 'c', 'd'], 'ans' => 0], range(0, 4));
$picks = [['id' => 'tmdb-movie-1', 't' => 'f', 'ti' => 'Inception', 'y' => 2010, 'c' => 'Nolan'],
          ['id' => 'gb-dune', 't' => 'l', 'ti' => 'Dune', 'y' => 1965, 'c' => 'Herbert'],
          ['id' => 'igdb-9', 't' => 'j', 'ti' => 'Zzz Game', 'y' => 2020, 'c' => 'X']];
$uids = ['a' => 'user-ana', 'b' => 'user-ben'];
/* Choix de l'œuvre comme dans match_tx : transaction, rollback si erreur */
function choose(array $work, array $picks, array $uids, callable $classic): array {
  db()->beginTransaction();
  try { $qs = ai_make_quiz($work, $picks, $uids, $classic); db()->commit(); return ['ok', $qs]; }
  catch (HttpError $e) { db()->rollBack(); return [$e->getMessage(), []]; }
}

ok(choose($picks[0], $picks, $uids, $classic)[1][0]['q'] === 'Classique 0', 'avant installation des tables : questions classiques, aucune erreur');
ok(http('GET', 'pending', null)[0] === 401, 'worker sans clé : refusé (401)');
ok(http('GET', 'pending', 'mauvaise-cle-mauvaise-cle-mauvaise')[0] === 401, 'worker avec une mauvaise clé : refusé (401)');
[$c, $j] = http('GET', 'pending', $key);
ok($c === 200 && is_array($j['works'] ?? null) && ai_ready(), 'worker avec la clé : tables créées, file lisible');

[$r] = choose($picks[0], $picks, $uids, $classic);
ok($r === 'ai_pending', 'Mac en ligne, pas encore de questions : attente (409 ai_pending)');
ok((int) aq('SELECT COUNT(*) FROM ai_works')->fetchColumn() === 3, 'les 3 œuvres proposées restent en file malgré le rollback');
$top = http('GET', 'pending', $key)[1]['works'][0]['work_id'] ?? '';
ok($top === 'tmdb-movie-1', "l'œuvre attendue passe en tête de file du worker");

worker($kit);
[$r, $qs] = choose($picks[0], $picks, $uids, $classic);
$valid = count($qs) === 5 && !array_filter($qs, fn($q) => str_starts_with($q['q'], 'Classique') || count($q['opts']) !== 4 || !isset($q['opts'][$q['ans']]));
ok($r === 'ok' && $valid, 'après génération : 5 questions IA, 4 choix, bonne réponse cohérente');
ok((int) aq('SELECT COUNT(*) FROM ai_seen')->fetchColumn() === 10, 'questions marquées vues pour les deux joueurs');

[$r] = choose($picks[0], $picks, $uids, $classic);
ok($r === 'ai_pending' || ai_quiz_available('tmdb-movie-1', array_values($uids)) >= 5, 'revanche, réserve épuisée pour ce duo : attente de nouvelles questions');
for ($i = 0; $i < 6 && ai_quiz_available('tmdb-movie-1', array_values($uids)) < 5; $i++) worker($kit);
[$r, $qs2] = choose($picks[0], $picks, $uids, $classic);
ok($r === 'ok' && count($qs2) === 5 && !str_starts_with($qs2[0]['q'], 'Classique')
   && !array_intersect(array_column($qs, 'q'), array_column($qs2, 'q')), 'revanche : 5 nouvelles questions IA, aucune déjà vue');

/* Votes 👍/👎 */
$q0 = (string) ($qs2[0]['q'] ?? ''); $q1 = (string) ($qs2[1]['q'] ?? '');
if ($q0 === '' || $q1 === '') { echo "  ✗ votes : pas de questions IA disponibles pour tester\n"; exit(1); }
$chk = ai_feedback_check('tmdb-movie-1', [$q0, $q1, 'Classique 0'], 'user-ana');
ok(array_column($chk, 'i') === [0, 1], 'votes : seules les questions de Celia vues par le joueur sont proposées');
ok(ai_feedback_check('tmdb-movie-1', [$q0], 'user-zoe') === [], 'votes : un joueur qui n\'a pas vu la question ne peut pas la noter');
try { ai_feedback_vote('tmdb-movie-1', $q0, 1, 'user-zoe'); $okz = false; } catch (HttpError $e) { $okz = $e->status === 404; }
ok($okz, 'votes : vote refusé sur une question jamais vue');
ai_feedback_vote('tmdb-movie-1', $q0, 1, 'user-ana'); ai_feedback_vote('tmdb-movie-1', $q0, 1, 'user-ana');
ai_feedback_vote('tmdb-movie-1', $q0, 1, 'user-ben');
ok((int) aq('SELECT COUNT(*) FROM ai_votes')->fetchColumn() === 2, 'votes : un seul vote par joueur et par question');
$before = ai_quiz_available('tmdb-movie-1', ['user-new']);
ai_feedback_vote('tmdb-movie-1', $q1, -1, 'user-ana'); ai_feedback_vote('tmdb-movie-1', $q1, -1, 'user-ben');
ok(ai_quiz_available('tmdb-movie-1', ['user-new']) === $before - 1, 'question rejetée par 2 joueurs : plus jamais servie');
$exp = array_column(ai_feedback_export(), 'q');
ok($exp === [$q0], 'export : seules les questions validées par les joueurs');
shell_exec('python3 ' . escapeshellarg("$kit/sharefs_worker.py") . ' --export 2>&1');
$lines = @file(dirname($kit) . '/dataset/train.jsonl') ?: [];
$ex = json_decode($lines[0] ?? '{}', true);
$ans = json_decode($ex['messages'][2]['content'] ?? '{}', true);
ok(count($lines) === 1 && ($ex['messages'][2]['role'] ?? '') === 'assistant' && ($ans['questions'][0]['question'] ?? '') === $q0
   && count($ans['questions'][0]['fausses'] ?? []) === 3,
   'worker --export : jeu de données prêt pour l\'entraînement (format chat)');
$ctx = stream_context_create(['http' => ['method' => 'POST', 'ignore_errors' => true, 'header' => "Content-Type: application/json\r\n",
  'content' => json_encode(['work_id' => 'tmdb-movie-1', 'q' => $q0, 'vote' => -1])]]);
@file_get_contents('http://127.0.0.1:18432/api/ai_feedback.php?action=vote', false, $ctx);
preg_match('#HTTP/\S+ (\d+)#', $http_response_header[0] ?? '', $m);
ok(in_array((int) ($m[1] ?? 0), [401, 501], true), 'vote sans session de l\'app : refusé');

/* Revue par Gaethan (celia review) */
$list = ai_review_list(50);
$ids = array_column($list, 'id');
$target = (int) aq('SELECT id FROM ai_questions WHERE qhash = ?', [ai_qhash('tmdb-movie-1', $q1)])->fetchColumn();
ok(count($list) > 0 && in_array($target, $ids, true) && isset($list[0]['opts'][3]), 'revue : liste des questions à revoir, avec leurs choix');
ok($list[0]['up'] + $list[0]['down'] > 0, 'revue : les questions déjà votées par les joueurs passent en premier');
ai_review_vote($target, 1);
ok(in_array($q1, array_column(ai_feedback_export(), 'q'), true), 'revue : une question validée par Gaethan part à l\'entraînement, même rejetée par les joueurs');
ok(ai_quiz_available('tmdb-movie-1', ['user-new2']) === $before, 'revue : et elle est de nouveau servie');
$q0id = (int) aq('SELECT id FROM ai_questions WHERE qhash = ?', [ai_qhash('tmdb-movie-1', $q0)])->fetchColumn();
ai_review_vote($q0id, -1);
ok(!in_array($q0, array_column(ai_feedback_export(), 'q'), true) && ai_quiz_available('tmdb-movie-1', ['user-new2']) === $before - 1,
   'revue : une question rejetée par Gaethan n\'est plus servie ni utilisée, même aimée des joueurs');
ok(!in_array($target, array_column(ai_review_list(50), 'id'), true), 'revue : une question déjà revue ne revient pas');
$n0 = (int) aq("SELECT COUNT(*) FROM ai_votes WHERE user_id = '__admin__'")->fetchColumn();
$outp = shell_exec('printf "o\\nn\\n2\\na\\nq\\n" | python3 ' . escapeshellarg("$kit/sharefs_worker.py") . ' --review 2>&1');
ok((int) aq("SELECT COUNT(*) FROM ai_votes WHERE user_id = '__admin__'")->fetchColumn() === $n0 + 1 && str_contains((string) $outp, 'annulé'),
   'celia review : o / n + motif / annuler / quitter au clavier');

/* Corrections et motifs */
$row = aq("SELECT id, q, opts, ans FROM ai_questions WHERE id NOT IN (SELECT question_id FROM ai_votes WHERE user_id = '__admin__') LIMIT 1")->fetch();
$o = json_decode($row['opts'], true); $na = ((int) $row['ans'] + 1) % 4;
[$c] = http('POST', 'review', $key, ['id' => (int) $row['id'], 'vote' => 1, 'edit' => ['q' => $row['q'], 'opts' => $o, 'ans' => $na]]);
$ex = array_values(array_filter(ai_feedback_export(), fn($r) => $r['q'] === $row['q']));
ok($c === 200 && (int) aq('SELECT ans FROM ai_questions WHERE id = ?', [$row['id']])->fetchColumn() === $na && $ex && $ex[0]['ans'] === $na,
   'revue : bonne réponse corrigée, exportée corrigée pour l\'entraînement');
[$c, $j] = http('POST', 'review', $key, ['id' => (int) $row['id'], 'vote' => 1, 'edit' => ['q' => $row['q'], 'opts' => [$o[0], $o[0], $o[2], $o[3]], 'ans' => 0]]);
[$c2, $j2] = http('POST', 'review', $key, ['id' => (int) $row['id'], 'vote' => 1, 'edit' => ['q' => $row['q'] . ' ' . $o[$na], 'opts' => $o, 'ans' => $na]]);
ok($c === 400 && ($j['error'] ?? '') === 'duplicate_choices' && $c2 === 400 && ($j2['error'] ?? '') === 'answer_in_question',
   'revue : correction invalide refusée (choix en double, réponse dans la question)');
$row2 = aq("SELECT id FROM ai_questions WHERE id NOT IN (SELECT question_id FROM ai_votes WHERE user_id = '__admin__') LIMIT 1")->fetchColumn();
http('POST', 'review', $key, ['id' => (int) $row2, 'vote' => -1, 'reason' => 'fuite']);
[, $j] = http('GET', 'review', $key);
ok(($j['stats']['reasons']['fuite'] ?? 0) === 1 && $j['stats']['corrected'] === 1,
   'revue : motifs de rejet et corrections comptés');

/* Questionnaire sans questions qui s'entrechoquent */
aq("INSERT INTO ai_works (work_id, t, ti, requested_at) VALUES ('test-choc', 'f', 'Inception', UTC_TIMESTAMP())");
$mk = fn($q, $g) => ['q' => $q, 'opts' => [$g, "Faux1 $q", "Faux2 $q", "Faux3 $q"], 'ans' => 0];
ai_quiz_store('test-choc', [$mk('Qui conçoit les labyrinthes des rêves ?', 'Ariadne'), $mk("Que fabrique Ariadne pour l'équipe ?", 'Un labyrinthe'),
  $mk('Qui sabote les missions ?', 'Mal'), $mk('Que fait Mal à la fin du film ?', 'Elle saute'), $mk('Quel objet sert de totem ?', 'Une toupie'),
  $mk('Où se déroule le deuxième niveau ?', 'Dans un hôtel'), $mk('Dans quel état est la forteresse ?', 'Enneigée')]);
$bad = 0; $short = 0;
for ($i = 0; $i < 40; $i++) {
  db()->beginTransaction(); $qs = ai_quiz_take('test-choc', ["choc-$i"], 5); db()->rollBack();
  $t = implode(' | ', array_column($qs, 'q'));
  if ((str_contains($t, 'labyrinthes') && str_contains($t, 'fabrique Ariadne')) || (str_contains($t, 'sabote') && str_contains($t, 'Que fait Mal'))) $bad++;
  if (count($qs) !== 5) $short++;
}
ok($bad === 0 && $short === 0, "questionnaire : jamais deux questions qui se donnent la réponse (40 tirages, toujours 5 questions)");
ok(ai_collide(['q' => 'Qui aide Jean-Pierre ?', 'good' => 'Élise'], ['q' => "Que vole Elise ?", 'good' => 'Une clé'])
   && !ai_collide(['q' => 'Qui aide Cobb ?', 'good' => 'Arthur'], ['q' => 'Où vit Mal ?', 'good' => 'À Paris']),
   'questionnaire : détection insensible aux accents, sans faux positif');

$zzz = ['id' => 'igdb-10', 't' => 'j', 'ti' => 'Zzz Two', 'y' => 2021, 'c' => 'X'];
[$r] = choose($zzz, [$zzz], $uids, $classic);
for ($i = 0; $i < 4 && !aq("SELECT generated_at FROM ai_works WHERE work_id = 'igdb-10'")->fetchColumn(); $i++) worker($kit);
[$r2, $qs3] = choose($zzz, [$zzz], $uids, $classic);
ok($r === 'ai_pending' && $r2 === 'ok' && $qs3[0]['q'] === 'Classique 0', 'œuvre sans fiche : attente puis questions classiques');
aq("UPDATE ai_works SET wait_since = NULL WHERE work_id = 'igdb-10'");
[$r3] = choose($zzz, [$zzz], ['x' => 'user-zoe'], $classic);
ok($r3 === 'ok', 'œuvre déjà connue sans fiche : plus jamais d\'attente');

$n = http('POST', 'questions', $key, ['work_id' => 'gb-dune', 'questions' => [
  ['q' => '<img src=x onerror=alert(1)>Qui trahit Paul ?', 'opts' => ['Yueh', '<b>Jessica</b>', 'Leto', 'Gurney'], 'ans' => 0],
  ['q' => 'Qui est Leto dans Dune ?', 'opts' => ['Leto', 'Paul', 'Jessica', 'Stilgar'], 'ans' => 0],
  ['q' => 'Doublon ?', 'opts' => ['a', 'a', 'b', 'c'], 'ans' => 1]]])[1]['added'] ?? -1;
$stored = aq("SELECT q, opts FROM ai_questions WHERE q LIKE '%trahit%'")->fetch();
ok($n === 1 && $stored && !preg_match('/[<>]/', $stored['q'] . $stored['opts']), 'dépôt : balises retirées, réponse dans la question et doublons refusés');
ok(http('POST', 'questions', $key, ['work_id' => 'inconnue', 'questions' => []])[0] === 404, 'dépôt sur une œuvre jamais demandée : refusé (404)');

touch(AI_HEARTBEAT, time() - 600);
$new = ['id' => 'tmdb-movie-77', 't' => 'f', 'ti' => 'Heat', 'y' => 1995, 'c' => 'Mann'];
[$r, $qs4] = choose($new, [$new], $uids, $classic);
ok($r === 'ok' && $qs4[0]['q'] === 'Classique 0', "Mac hors ligne : pas d'attente, questions classiques");

if ($fails) { echo "✗ $fails scénario(s) en échec\n"; exit(1); }

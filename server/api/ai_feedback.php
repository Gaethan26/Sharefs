<?php
declare(strict_types=1);
/* Votes des joueurs sur les questions de Celia (appelé par www/ai-loader.js, avec la session de l'app)
   POST ai_feedback.php?action=check  {"work_id", "qs": ["texte", …]}  → lesquelles sont de Celia et déjà notées
   POST ai_feedback.php?action=vote   {"work_id", "q": "texte", "vote": 1 | -1 | 0} */
require __DIR__ . '/lib.php';
require __DIR__ . '/ai_quiz.php';

if (function_exists('cors')) cors();
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }
try {
  if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fail(405, 'method');
  if (!function_exists('need_user')) { error_log('ai_feedback: need_user() absent de lib.php'); fail(501, 'no_auth'); }
  $u = need_user();
  $uid = is_array($u) ? (string) ($u['id'] ?? '') : (string) $u;
  if ($uid === '' || strlen($uid) > 64) fail(401, 'unauthorized');
  if (!ai_ready()) fail(503, 'not_ready');
  $b = body();
  $work = (string) ($b['work_id'] ?? '');
  if ($work === '' || strlen($work) > 80) fail(400, 'bad_work');
  $action = (string) ($_GET['action'] ?? '');
  if ($action === 'check') out(['ai' => ai_feedback_check($work, array_map('strval', (array) ($b['qs'] ?? [])), $uid)]);
  if ($action === 'vote') out(['ok' => ai_feedback_vote($work, (string) ($b['q'] ?? ''), (int) ($b['vote'] ?? 99), $uid)]);
  fail(404, 'not_found');
} catch (HttpError $e) {
  out(['error' => $e->getMessage()], $e->status);
} catch (Throwable $e) {
  error_log('ai_feedback: ' . $e->getMessage());
  out(['error' => 'server'], 500);
}

<?php
declare(strict_types=1);
/* Point d'entrée du worker IA (Mac) — authentifié par la clé 'ai_worker_key' de config.php
   GET  ai_worker.php?action=pending    œuvres à traiter
   POST ai_worker.php?action=questions  {"work_id": "...", "questions": [{"q", "opts": [4], "ans"}]}
   GET  ai_worker.php?action=export     questions validées par les joueurs (données d'entraînement) */
require __DIR__ . '/lib.php';
require __DIR__ . '/ai_quiz.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
try {
  $key = (string) cfg('ai_worker_key', '');
  if (strlen($key) < 32 || !hash_equals($key, (string) ($_SERVER['HTTP_X_AI_KEY'] ?? ''))) fail(401, 'unauthorized');
  $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
  $action = (string) ($_GET['action'] ?? '');
  if ($method === 'GET' && $action === 'pending') out(['works' => ai_quiz_pending(5)]);
  if ($method === 'GET' && $action === 'export') { ai_schema(); out(['questions' => ai_feedback_export()]); }
  if ($method === 'POST' && $action === 'questions') {
    $b = body();
    out(['added' => ai_quiz_store((string) ($b['work_id'] ?? ''), (array) ($b['questions'] ?? []))]);
  }
  fail(404, 'not_found');
} catch (HttpError $e) {
  out(['error' => $e->getMessage()], $e->status);
} catch (Throwable $e) {
  error_log('ai_worker: ' . $e->getMessage());
  out(['error' => 'server'], 500);
}

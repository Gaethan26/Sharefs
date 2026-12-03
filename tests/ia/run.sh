#!/bin/bash
# Quiz IA (Celia) + Snake d'attente : test de bout en bout, en local, sans toucher à la prod.
# Utilise le vrai server/api/lib.php et ai_quiz.php du dépôt, une base dédiée, un faux Ollama et un faux Wikipédia.
# Prérequis (déjà là pour tests/run.sh) : php, mariadb lancé, python3 + playwright.
#   bash tests/ia/run.sh
set -euo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
ROOT=$(cd "$HERE/../.." && pwd)
KIT=${IA_KIT:-$HOME/sharefs-ia-quiz/questions-oeuvre}
[ -f "$KIT/sharefs_worker.py" ] || { echo "✗ worker introuvable ($KIT) : IA_KIT=/chemin/questions-oeuvre bash tests/ia/run.sh"; exit 1; }
if mysql -uroot -e 'SELECT 1' >/dev/null 2>&1; then MYSQL="mysql -uroot"; else MYSQL="mysql"; fi
T=$(mktemp -d)
cleanup() { kill $(jobs -p) 2>/dev/null || true; rm -rf "$T"
  $MYSQL -e "DROP DATABASE IF EXISTS sharefs_ia_test; DROP USER IF EXISTS 'sf_ia_test'@'localhost'" 2>/dev/null || true; }
trap cleanup EXIT

$MYSQL -e "DROP DATABASE IF EXISTS sharefs_ia_test; CREATE DATABASE sharefs_ia_test CHARACTER SET utf8mb4;
  CREATE USER IF NOT EXISTS 'sf_ia_test'@'localhost' IDENTIFIED BY 'sf_ia_test';
  GRANT ALL ON sharefs_ia_test.* TO 'sf_ia_test'@'localhost';"
mkdir -p "$T/srv/api"
cp "$ROOT/server/api/lib.php" "$ROOT/server/api/ai_quiz.php" "$ROOT/server/api/ai_worker.php" "$ROOT/server/api/ai_feedback.php" "$T/srv/api/"
KEY="test-$(python3 -c 'import secrets;print(secrets.token_urlsafe(32))')"
cat > "$T/srv/api/config.php" <<PHP
<?php return ['db_host'=>'localhost','db_name'=>'sharefs_ia_test','db_user'=>'sf_ia_test','db_pass'=>'sf_ia_test','ai_worker_key'=>'$KEY'];
PHP
cp -R "$KIT" "$T/kit"; rm -rf "$T/kit/model/out/cache" "$T/kit/model/out/history"
python3 - "$T/kit" "$KEY" <<'PY'
import json, sys
k, key = sys.argv[1], sys.argv[2]
c = json.load(open(f"{k}/model/out/config.json")); c.update(ollama="http://127.0.0.1:18431", wiki_api="http://127.0.0.1:18431/w/api.php")
json.dump(c, open(f"{k}/model/out/config.json", "w"))
json.dump({"api": "http://127.0.0.1:18432/api", "key": key, "per_batch": 8, "interval": 2}, open(f"{k}/sharefs_worker.json", "w"))
PY
python3 "$HERE/mock_ai.py" 18431 >/dev/null 2>&1 &
php -S 127.0.0.1:18432 -t "$T/srv" >/dev/null 2>&1 &
sleep 1
echo "▶ serveur : file d'attente, attente (409), questions IA, jamais deux fois, votes, export, sécurité"
php "$HERE/test_ai.php" "$T/srv/api" "$T/kit" "$KEY"
echo "▶ app : Snake « Celia », relance du choix, panneau de votes"
python3 "$HERE/loader_test.py" "$ROOT/www/ai-loader.js"
echo "✓ quiz IA : tous les scénarios passent"

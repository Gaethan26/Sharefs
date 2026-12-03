"""Snake d'attente (www/ai-loader.js) dans Chromium, appelé par tests/ia/run.sh."""
import json, sys
from playwright.sync_api import sync_playwright

src = open(sys.argv[1], encoding="utf-8").read()
PAGE = """<!doctype html><html><head><meta charset="utf-8"><style>:root{--film:#123456;--bg:#0E1222;--ink:#eee}
.on{display:none!important}.up,.left{display:none!important}button{padding:40px}</style></head><body>
<script src="/ai-loader.js"></script><script>
window.go = async () => { const r = await fetch('/api/match/m1/choose', {method:'POST', body: JSON.stringify({id:'tmdb-movie-1'})});
  window.result = {status: r.status, body: await r.json()}; };
</script></body></html>"""
fails = 0
def ok(c, m):
    global fails; print(("  ✓ " if c else "  ✗ ") + m); fails += 0 if c else 1

with sync_playwright() as p:
    b = p.chromium.launch(); pg = b.new_page(viewport={"width": 390, "height": 844}, has_touch=True)
    calls = {"n": 0}
    def choose(route):
        calls["n"] += 1
        if calls["n"] < 3:
            return route.fulfill(status=409, content_type="application/json", body='{"error":"ai_pending"}')
        route.fulfill(status=200, content_type="application/json", body='{"match":{"phase":"quiz"}}')
    pg.route("**/api/match/*/choose", choose)
    pg.route("**/ai-loader.js", lambda r: r.fulfill(status=200, content_type="text/javascript", body=src))
    pg.route("http://test.local/", lambda r: r.fulfill(status=200, content_type="text/html", body=PAGE))
    pg.goto("http://test.local/")
    pg.evaluate("window.go(); 0")          # sans attendre : le Snake doit s'ouvrir pendant la requête
    pg.wait_for_selector(".sf-snake.sf-on", timeout=3000)
    ok("Celia prépare tes questions" in pg.inner_text(".sf-snake"), "Snake affiché : « Celia prépare tes questions… »")
    ok(pg.is_visible(".sf-snake") and pg.is_visible(".sf-pad .sf-u"), "styles de l'app (.on, .up…) sans effet sur le Snake")
    h = pg.eval_on_selector(".sf-pad .sf-l", "e => e.getBoundingClientRect().height")
    ok(44 <= h <= 60, f"boutons tactiles de {h:.0f} px malgré le style global des boutons")
    pg.locator(".sf-pad .sf-d").dispatch_event("pointerdown")
    pg.wait_for_selector(".sf-snake", state="detached", timeout=15000)
    res = pg.evaluate("window.result")
    ok(calls["n"] == 3 and res == {"status": 200, "body": {"match": {"phase": "quiz"}}}, "choix relancé jusqu'aux questions, réponse transmise à app.js")
    pg.route("**/api/match/*/choose", lambda r: r.fulfill(status=409, content_type="application/json", body='{"error":"too_early"}'))
    pg.evaluate("window.go()"); pg.wait_for_timeout(600)
    ok(pg.query_selector(".sf-snake") is None and pg.evaluate("window.result.body.error") == "too_early", "autres erreurs : pas de Snake, transmises telles quelles")
    # --- votes 👍/👎 après un questionnaire
    import time as _t
    seen = {"check": None, "vote": [], "token": None}
    now = _t.strftime("%Y-%m-%dT%H:%M:%SZ", _t.gmtime())
    match = {"match": {"id": "m9", "updated": now, "turns": [{"work": {"id": "tmdb-movie-1", "ti": "Inception"},
             "qs": [{"q": "Qui ouvre les limbes ?"}, {"q": "Classique 0"}]}]}}
    pg.route("**/api/state", lambda r: r.fulfill(status=200, content_type="application/json", body="{}"))
    pg.route("**/api/match/m9", lambda r: r.fulfill(status=200, content_type="application/json", body=json.dumps(match)))
    def fb(route):
        req = route.request; body = json.loads(req.post_data or "{}")
        seen["token"] = req.headers.get("x-sharefs-token")
        if "action=check" in req.url:
            seen["check"] = body; return route.fulfill(status=200, content_type="application/json", body='{"ai":[{"i":0,"vote":0}]}')
        seen["vote"].append(body); route.fulfill(status=200, content_type="application/json", body='{"ok":true}')
    pg.route("**/api/ai_feedback.php*", fb)
    pg.evaluate("fetch('/api/state', {headers: {'X-Sharefs-Token': 'tok123'}}).then(() => fetch('/api/match/m9')); 0")
    pg.wait_for_selector(".sf-fb.sf-on", timeout=8000)
    txt = pg.inner_text(".sf-fb")
    ok("Aide Celia" in txt and "Qui ouvre les limbes" in txt and "Classique" not in txt, "après le questionnaire : panneau de votes, questions de Celia uniquement")
    pg.click(".sf-fb-up")
    pg.wait_for_timeout(400)
    ok(seen["vote"] == [{"work_id": "tmdb-movie-1", "q": "Qui ouvre les limbes ?", "vote": 1}] and seen["token"] == "tok123",
       "👍 envoyé avec la session de l'app")
    ok(pg.get_attribute(".sf-fb-up", "aria-pressed") == "true", "vote visible (bouton enfoncé)")
    pg.click(".sf-fb-done"); pg.wait_for_selector(".sf-fb", state="detached", timeout=3000)
    pg.evaluate("fetch('/api/match/m9'); 0"); pg.wait_for_timeout(3200)
    ok(pg.query_selector(".sf-fb") is None, "même questionnaire : on ne redemande pas")
    b.close()
if fails:
    print(f"✗ {fails} scénario(s) en échec"); sys.exit(1)

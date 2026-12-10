"""Faux Ollama + faux Wikipédia pour tests/ia/run.sh (aucun appel réseau)."""
import json, random, re, sys
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import urlparse, parse_qs

FICHE = ("{t} est une œuvre de test. " * 20 + "\n\n== Synopsis ==\nDom Cobb vole des secrets dans les rêves avec Arthur et Ariadne. " * 8
         + "\n\n== Personnages ==\nCobb, Arthur, Ariadne, Mal, Saito, Eames. " * 10)
NOMS = ["Cobb", "Arthur", "Ariadne", "Mal", "Saito", "Eames", "Fischer", "Browning"]
SUJETS = ["le rêve", "la toupie", "l'avion", "le coffre-fort", "la neige", "l'hôtel", "le train", "la plage", "les limbes",
          "l'ascenseur", "le totem", "la musique", "le café", "Paris", "Mombasa", "la forteresse", "le kick", "le labyrinthe"]
MOTS = ("ombre lanterne horloge miroir valise boussole couloir escalier piano cerf-volant aquarium tunnel carnet parapluie "
        "violon montgolfière phare grenier serrure tableau sablier fontaine marionnette chandelier télescope cerceau "
        "trompette pyramide orchidée locomotive éventail calèche harpe boomerang girouette citadelle").split()
CADRES = ["Pourquoi {0} disparaît-il quand {1} se brise près de {2} ({n}) ?",
          "Quel personnage cache {0} derrière {1} avant la scène de {2} ?",
          "Après l'épisode {n}, qui récupère {0}, {1} et {2} ?",
          "Que révèle {0} sur {1} lorsque {2} tombe dans {3} ?",
          "Qui confie {0} à quelqu'un au moment où {1} s'arrête ({n}) ?",
          "Dans quel lieu {0} et {1} sont-ils échangés contre {2} ?"]
VERBES = ["Qui découvre", "Qui protège", "Qui détruit", "Qui invente", "Qui cache", "Qui retrouve", "Qui imagine", "Qui ouvre"]


BONNES = {}


class H(BaseHTTPRequestHandler):
    def log_message(self, *a): pass

    def out(self, o):
        d = json.dumps(o).encode(); self.send_response(200); self.send_header("Content-Type", "application/json")
        self.end_headers(); self.wfile.write(d)

    def do_GET(self):
        q = parse_qs(urlparse(self.path).query)
        if q.get("list") == ["search"]:
            s = q.get("srsearch", [""])[0]
            return self.out({"query": {"search": [{"title": re.split(r" (film|roman|jeu vidéo|série)", s)[0]}]}})
        t = q.get("titles", [""])[0]
        return self.out({"query": {"pages": {"1": {"extract": "" if "Zzz" in t else FICHE.format(t=t)}}}})

    def do_POST(self):
        b = json.loads(self.rfile.read(int(self.headers["Content-Length"])))
        if "verdicts" in json.dumps(b.get("format")):      # relecture : le relecteur retrouve la bonne réponse (un nom de personnage)
            u = b["messages"][1]["content"].split("QUIZ :\n", 1)[1]; vs = []
            for blk in re.split(r"\n(?=\d+\. )", u):
                opts = re.findall(r"\d\) (.*)", blk); n = int(blk.split(".", 1)[0])
                qt = re.match(r"\d+\. (.*)", blk).group(1).strip()
                vs.append({"n": n, "choix": next((k + 1 for k, o in enumerate(opts) if o == BONNES.get(qt)), 0), "plusieurs": False, "difficulte": 2})
            return self.out({"message": {"content": json.dumps({"verdicts": vs})}})
        u = b["messages"][1]["content"]; n = int(re.search(r"exactement (\d+)", u).group(1)); seed = b["options"]["seed"]
        qs = []
        for i in range(n):
            r = random.Random(seed * 31 + i); bonne = NOMS[i % 8]
            mots = r.sample(MOTS, 4)
            cadre = r.choice(CADRES)
            qt = cadre.format(*mots, n=r.randint(2, 97)); BONNES[qt] = bonne
            qs.append({"question": qt, "bonne": bonne,
                       "fausses": [x for x in NOMS if x != bonne][:3]})
        self.out({"message": {"content": json.dumps({"questions": qs})}})


ThreadingHTTPServer(("127.0.0.1", int(sys.argv[1])), H).serve_forever()

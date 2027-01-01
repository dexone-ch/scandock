#!/usr/bin/env python3
# SPDX-FileCopyrightText: 2026 ScanDock contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Whole way from a simulated scanner to the Nextcloud folder, with failures.

Needs a throwaway Nextcloud: e2e.py <url> <occ command...>
"""
import http.client, http.server, json, os, re, secrets, subprocess, sys, tempfile, threading, time, uuid
import hashlib, base64
from pathlib import Path
from urllib.parse import parse_qsl, quote, unquote, urlsplit

URL, OCC = urlsplit(sys.argv[1]), sys.argv[2:]
RECEIVER = Path(__file__).resolve().parent.parent / "receiver"
sys.path.insert(0, str(RECEIVER))
from tests import imap, program
RUN = secrets.token_hex(3)
PDF = lambda text: b"%PDF-1.4\n" + text.encode() + b"\n%%EOF\n"
ok = failed = 0


def check(name, cond, info=""):
    global ok, failed
    ok, failed = ok + bool(cond), failed + (not cond)
    print(("ok    " if cond else "FEHLER"), name, "" if cond else info, flush=True)


def occ(*args, env=None):
    r = subprocess.run([*OCC, "--no-ansi", *args], capture_output=True, text=True, env={**os.environ, **(env or {})})
    if r.returncode:
        raise SystemExit(f"occ {args[0]}: {r.stdout}{r.stderr}")
    return r.stdout


def http_call(method, path, body=None, headers=None):
    c = http.client.HTTPConnection(URL.hostname, URL.port, timeout=60)
    c.request(method, path, body, {"Host": "localhost", **(headers or {})})
    r = c.getresponse()
    return r.status, r.read()


class Dav:
    def __init__(self, user, pw):
        self.user, self.auth = user, {"Authorization": "Basic " + base64.b64encode(f"{user}:{pw}".encode()).decode()}

    def call(self, method, path, body=None, headers=None):
        return http_call(method, f"/remote.php/dav/files/{self.user}/{quote(path)}", body, {**self.auth, **(headers or {})})

    def list(self, path):
        status, raw = self.call("PROPFIND", path, headers={"Depth": "1"})
        if status != 207:
            return None
        names = [unquote(h).rstrip("/").rsplit("/", 1)[1] for h in re.findall(r"<d:href>([^<]+)</d:href>", raw.decode())]
        return names[1:]


class Proxy(http.server.BaseHTTPRequestHandler):
    mode, drops, uploads = "ok", 0, 0

    def handle_any(self):
        body = self.rfile.read(int(self.headers.get("Content-Length") or 0))
        if Proxy.mode == "down":
            self.close_connection = True
            return
        if Proxy.mode == "html":
            self.send_response(502); self.end_headers(); self.wfile.write(b"<html>Bad gateway"); return
        status, raw = http_call(self.command, self.path, body, {k: v for k, v in self.headers.items() if k.lower() != "host"})
        if self.command == "PUT":
            Proxy.uploads += 1
            if Proxy.mode == "lose-answer":
                Proxy.mode, Proxy.drops = "ok", Proxy.drops + 1
                self.close_connection = True
                return
        self.send_response(status); self.send_header("Content-Length", str(len(raw))); self.end_headers(); self.wfile.write(raw)

    do_GET = do_POST = do_PUT = handle_any
    def log_message(self, *a): pass


def wait(cond, seconds):
    end = time.time() + seconds
    while time.time() < end:
        if cond():
            return True
        time.sleep(0.3)
    return False


# --- set up
owner, other, pw = f"owner{RUN}", f"other{RUN}", secrets.token_urlsafe(16)
for u in (owner, other):
    occ("user:add", "--password-from-env", u, env={"NC_PASS": pw, "OC_PASS": pw})
dav, stranger = Dav(owner, pw), Dav(other, pw)
occ("group:adduser", "admin", owner)
dav.call("MKCOL", "Allgemein"); dav.call("MKCOL", "Fahrzeuge")
added = occ("scandock:receiver:add", "Test " + RUN)
code, first = re.search(r"code: (\S+)", added), re.search(r"Receiver: (\d+)", added)[1]
rid = re.search(r"Receiver: (\d+)", occ("scandock:receiver:add", "Zweiter " + RUN))[1]
box = occ("scandock:inbox:add", first, "Scanner Allgemein", owner, "Allgemein")
share, box_id = re.search(r"path: Scanner\\(\S+)", box)[1], re.search(r"Inbox: (\d+)", box)[1]
box2 = occ("scandock:inbox:add", first, "Scanner Fahrzeuge", owner, "Fahrzeuge")
share2 = re.search(r"path: Scanner\\(\S+)", box2)[1]
foreign = re.search(r"Inbox: (\d+)", occ("scandock:inbox:add", rid, "Fremd", owner, "Allgemein"))[1]

proxy = http.server.ThreadingHTTPServer(("127.0.0.1", 0), Proxy)
threading.Thread(target=proxy.serve_forever, daemon=True).start()
base = f"http://127.0.0.1:{proxy.server_port}"
tmp = tempfile.TemporaryDirectory()
data = Path(tmp.name)
cmd = [sys.executable, "-B", "-m", "scandock_receiver.main", "--data", str(data)]
pair = subprocess.run([*cmd, "pair", base, code[1].lower()], cwd=RECEIVER, capture_output=True, text=True)
check("Kopplung mit Code", pair.returncode == 0, pair.stderr)
check("Zugangsdatei nur für den Besitzer lesbar", oct((data / "receiver.json").stat().st_mode)[-3:] == "600")
again = subprocess.run([*cmd, "pair", base, code[1]], cwd=RECEIVER, capture_output=True, text=True)
check("Code gilt nur einmal", again.returncode == 1)
token = json.loads((data / "receiver.json").read_text())["token"]

logf = open(data / "log", "w")
start = lambda: subprocess.Popen([*cmd, "run"], cwd=RECEIVER, stderr=logf)
proc = start()
inbox, inbox2 = data / "inbox" / share, data / "inbox" / share2
try:
    check("Eingänge werden eingerichtet", wait(lambda: inbox.is_dir() and inbox2.is_dir(), 10))

    # --- normal way
    t = time.time(); (inbox / "SCAN0001.pdf").write_bytes(PDF("eins"))
    arrived = wait(lambda: dav.list("Allgemein"), 20)
    took = time.time() - t
    check(f"Scan kommt an ({took:.1f} s, Ziel 15 s)", arrived and took < 15)
    names = dav.list("Allgemein") or [""]
    check("Dateiname nach Muster", re.fullmatch(r"\d{4}-\d\d-\d\d_\d\d-\d\d-\d\d_Scanner Allgemein\.pdf", names[0]), names)
    check("Inhalt unverändert", dav.call("GET", "Allgemein/" + names[0])[1] == PDF("eins"))
    check("Eingang ist danach leer", not list(inbox.iterdir()))

    # --- several at the same second, slow writing, second inbox, big file
    for i in range(5):
        (inbox / f"serie{i}.pdf").write_bytes(PDF(f"serie{i}"))
    big = b"%PDF-1.4\n" + os.urandom(60 * 1024 * 1024) + b"\n%%EOF\n"
    (inbox2 / "gross.pdf").write_bytes(big)
    with open(inbox / "langsam.pdf", "wb") as f:
        f.write(b"%PDF-1.4\n"); f.flush(); time.sleep(7)
        partial = len(dav.list("Allgemein"))
        f.write(b"seite 2\n%%EOF\n")
    check("5 gleichzeitige Scans, kein Name überschrieben", wait(lambda: len(dav.list("Allgemein")) == 7, 25), dav.list("Allgemein"))
    bodies = [dav.call("GET", "Allgemein/" + n)[1] for n in dav.list("Allgemein")]
    check("Langsamer Scan vollständig", b"%PDF-1.4\nseite 2\n%%EOF\n" in bodies)
    check("Alle Inhalte genau einmal", len(set(bodies)) == 7)
    check("60-MB-Scan im zweiten Ordner", wait(lambda: dav.list("Fahrzeuge"), 20) and dav.call("GET", "Fahrzeuge/" + dav.list("Fahrzeuge")[0])[1] == big)

    # --- failures
    Proxy.mode = "lose-answer"
    (inbox / "verloren.pdf").write_bytes(PDF("verloren"))
    wait(lambda: Proxy.drops == 1, 15)
    n = Proxy.uploads
    check("Verlorene Bestätigung: neuer Versuch", wait(lambda: Proxy.uploads > n and not list((data / "spool").iterdir()), 20))
    check("Verlorene Bestätigung: keine doppelte Datei", len(dav.list("Allgemein")) == 8, dav.list("Allgemein"))

    Proxy.mode = "down"
    (inbox / "ausfall.pdf").write_bytes(PDF("ausfall"))
    wait(lambda: len(list((data / "spool").glob("*.data"))) == 1, 12)
    proc.kill(); proc.wait()
    check("Ausfall und Absturz: Scan bleibt liegen", len(list((data / "spool").glob("*.data"))) == 1)
    Proxy.mode = "html"; proc = start(); time.sleep(3)
    check("Fehlerseite statt Antwort: Scan bleibt liegen", len(list((data / "spool").glob("*.data"))) == 1)
    Proxy.mode = "ok"
    check("Nach dem Ausfall genau einmal angekommen", wait(lambda: len(dav.list("Allgemein")) == 9, 25), dav.list("Allgemein"))

    (inbox / "virus.pdf").write_bytes(b"MZ kein PDF")
    check("Falscher Dateityp wird aufgehoben, nicht abgelegt", wait(lambda: len(list((data / "failed").glob("*.data"))) == 1, 15) and len(dav.list("Allgemein")) == 9)

    def messages():
        _, raw = http_call("GET", "/ocs/v2.php/apps/notifications/api/v2/notifications?format=json", headers={**dav.auth, "OCS-APIRequest": "true", "Accept-Language": "de"})
        return [n["subject"] for n in json.loads(raw)["ocs"]["data"] if n["app"] == "scandock"]
    check("Admins werden über den Fehler informiert", any("virus.pdf" in m for m in messages()), messages())

    # --- target folder is gone for a while
    dav.call("MOVE", "Fahrzeuge", headers={"Destination": f"http://localhost/remote.php/dav/files/{owner}/Umbenannt"})
    (inbox2 / "umbenannt.pdf").write_bytes(PDF("umbenannt"))
    check("Umbenannter Zielordner wird weiter gefunden", wait(lambda: len(dav.list("Umbenannt")) == 2, 20))

    # --- mailbox
    if imap.available():
        mails = imap.Server()
        os.environ["SSL_CERT_FILE"] = str(mails.cert)
        def restart():  # reads the settings at once instead of after a minute
            global proc
            proc.terminate(); proc.wait(10); proc = start()
        def mail_admin(method, path, data=None):
            s, raw = http_call(method, "/index.php/apps/scandock/admin/" + path, json.dumps(data or {}), {**dav.auth, "OCS-APIRequest": "true", "Content-Type": "application/json"})
            return s, json.loads(raw) if raw[:1] in b"{[" else raw
        settings = {"host": "localhost", "port": mails.port, "user": imap.USER, "password": "falsch", "folder": "INBOX", "senders": ["@firma.ch"]}
        new = {"receiverId": int(first), "name": "Mail " + RUN, "path": "Allgemein", "pattern": "{date}_{name}"}
        check("Postfach ohne Absender abgelehnt", mail_admin("POST", "inboxes", {**new, "mail": {**settings, "senders": []}}) == (400, {"error": "mail"}))
        s, answer = mail_admin("POST", "inboxes", {**new, "mail": settings})
        check("Postfach angelegt", s == 200, answer)
        def mailbox():
            return next(i for i in mail_admin("GET", "state")[1]["inboxes"] if i["name"] == "Mail " + RUN)
        restart()
        check("Falsches Passwort wird angezeigt", wait(lambda: mailbox()["mail"]["error"] == "login", 30), mailbox())
        check("Postfach-Passwort steht nicht auf der Adminseite", "password" not in mailbox()["mail"])
        edit = lambda **change: mail_admin("PUT", f"inboxes/{mailbox()['id']}", {"name": "Mail " + RUN, "pattern": "{date}_{name}", "mail": {**settings, **change}})[0]
        check("Anderer Server nur mit neuem Passwort", edit(host="boese.example.org", password="") == 400)
        check("Passwort geändert", edit(password=imap.PASSWORD) == 200)
        restart()
        check("Postfach verbunden", wait(lambda: mailbox()["mail"]["checked"] and not mailbox()["mail"]["error"], 30), mailbox())
        check("Anderer Absender ohne neues Passwort", edit(password="", senders=["rechnung@firma.ch"]) == 200)
        restart()
        mails.deliver(imap.message("boese@firma.ch", ("fremd.pdf", "application/pdf", PDF("fremd"))))
        mails.deliver(imap.message("Lieferant <Rechnung@firma.ch>", ("Rechnung März.pdf", "application/pdf", PDF("rechnung"))))
        want = lambda: [n for n in dav.list("Allgemein") if n.endswith("_Rechnung März.pdf")]
        check("Anhang aus der E-Mail kommt an", wait(want, 30), dav.list("Allgemein"))
        check("Nur vom erlaubten Absender", not [n for n in dav.list("Allgemein") if "fremd" in n])
        for n in want():
            dav.call("DELETE", "Allgemein/" + n)
        check("Postfach entfernt", mail_admin("DELETE", f"inboxes/{mailbox()['id']}")[0] == 200)

        # --- mailbox without a receiver, read by Nextcloud itself
        other_box = "App " + RUN
        def own():
            return next(i for i in mail_admin("GET", "state")[1]["inboxes"] if i["name"] == other_box)
        fetch = lambda: mail_admin("POST", f"inboxes/{own()['id']}/mail") and own()["mail"]["error"]
        change = lambda **c: mail_admin("PUT", f"inboxes/{own()['id']}", {"name": other_box, "pattern": "{name}", "mail": {**settings, "password": "", **c}})[0]
        files = lambda: sorted(dav.list("Mail"))
        dav.call("MKCOL", "Mail")
        direct = {"name": other_box, "path": "Mail", "pattern": "{name}"}
        check("Netzwerkordner nur mit Empfänger", mail_admin("POST", "inboxes", direct)[0] == 400)
        check("Postfach ohne Empfänger angelegt", mail_admin("POST", "inboxes", {**direct, "mail": settings})[0] == 200 and own()["receiverId"] == 0, own())
        check("App: unbekanntes Zertifikat abgelehnt", fetch() == "tls", own())
        occ("security:certificates:import", str(mails.cert))
        try:
            check("App: falsches Passwort wird angezeigt", fetch() == "login", own())
            jobs = re.findall(r"(\d+)\D+FetchMail", occ("background-job:list", "--limit", "500"))
            check("Hintergrundaufgabe ist angemeldet", len(jobs) == 1, jobs)
            job = lambda: occ("background-job:execute", "--force-execute", jobs[0])
            check("Passwort geändert", change(password=imap.PASSWORD) == 200)
            mails.deliver(imap.message("x@firma.ch", ("alt.pdf", "application/pdf", PDF("alt"))))
            before = len(mails.flags())
            job()
            check("App: Postfach verbunden, alte E-Mails bleiben liegen", own()["mail"]["checked"] and not own()["mail"]["error"] and files() == [], (own(), files()))
            large = b"%PDF-1.4\n" + os.urandom(20 * 1024 * 1024)
            mails.deliver(imap.message("Lieferant <Rechnung@firma.ch>", ("Rechnung März.pdf", "application/pdf", PDF("maerz")), ("foto.jpg", "image/jpeg", imap.JPG)))
            mails.deliver(imap.message("\"x@firma.ch\" <boese@evil.com>", ("fremd.pdf", "application/pdf", PDF("fremd"))))
            mails.deliver(b"From: x@firma.ch\r\nContent-Type: multipart/mixed; boundary=\r\nContent-Disposition: ;;=?\r\n\r\n\xff\xfe\x00")
            mails.deliver(imap.message("x@firma.ch", ("gross.pdf", "application/pdf", large)))
            job()
            check("App: Anhänge kommen an, nur vom erlaubten Absender", files() == ["Rechnung März.pdf", "foto.jpg", "gross.pdf"], (files(), own()))
            check("App: Inhalt unverändert", dav.call("GET", "Mail/gross.pdf")[1] == large and dav.call("GET", "Mail/Rechnung März.pdf")[1] == PDF("maerz"))
            flags = mails.flags()
            check("App: E-Mails bleiben ungelesen", len(flags) == before + 4 and not any(b"\\Seen" in f for f in flags[before:]), flags)
            threads = [threading.Thread(target=fetch) for _ in range(3)]
            mails.deliver(imap.message("x@firma.ch", ("parallel.pdf", "application/pdf", PDF("parallel"))))
            [x.start() for x in threads]; [x.join() for x in threads]
            check("App: mehrmals gleichzeitig, nichts doppelt", files() == ["Rechnung März.pdf", "foto.jpg", "gross.pdf", "parallel.pdf"], files())
            dav.call("DELETE", "Mail")
            mails.deliver(imap.message("x@firma.ch", ("wartet.pdf", "application/pdf", PDF("wartet"))))
            check("App: Zielordner fehlt, Postfach bleibt verbunden", fetch() is None and own()["path"] is None, own())
            dav.call("MKCOL", "Mail")
            mail_admin("PUT", f"inboxes/{own()['id']}", {"name": other_box, "pattern": "{name}", "path": "Mail"})
            fetch()
            check("App: wartender Anhang kommt danach an", files() == ["wartet.pdf"], files())
            check("App: fehlender Mailordner wird angezeigt", change(folder="Gibt es nicht") == 200 and fetch() == "folder", own())
            check("App: Server nicht erreichbar wird angezeigt", change(port=1, password=imap.PASSWORD) == 200 and fetch() == "connect", own())
        finally:
            occ("security:certificates:remove", "cert.pem")
        check("Abholen nur für Admins", http_call("POST", f"/index.php/apps/scandock/admin/inboxes/{own()['id']}/mail", "{}", {**stranger.auth, "OCS-APIRequest": "true"})[0] == 403)
        mail_admin("DELETE", f"inboxes/{own()['id']}")

        # --- mailbox at Microsoft
        class Microsoft(http.server.BaseHTTPRequestHandler):
            codes, refresh, calls, broken = {}, "r1", [], None
            def do_POST(self):
                form = dict(parse_qsl(self.rfile.read(int(self.headers["Content-Length"])).decode()))
                Microsoft.calls.append(form["grant_type"])
                good = form.get("client_secret") == "geheim" and form.get("client_id") == "11111111-2222"
                if form["grant_type"] == "authorization_code":
                    want = Microsoft.codes.pop(form["code"], None)
                    digest = base64.urlsafe_b64encode(hashlib.sha256(form["code_verifier"].encode()).digest()).decode().rstrip("=")
                    fits = want and want["code_challenge"] == digest and want["redirect_uri"] == form["redirect_uri"]
                else:
                    fits = form["refresh_token"] == Microsoft.refresh
                error = Microsoft.broken or (None if good and fits else "invalid_grant" if good else "invalid_client")
                if not error:
                    Microsoft.refresh = "r" + str(len(Microsoft.calls) + 1)
                    mails.token = "zugang-" + Microsoft.refresh
                raw = json.dumps({"error": error} if error else {"access_token": mails.token, "refresh_token": Microsoft.refresh, "expires_in": 60}).encode()
                self.send_response(400 if error else 200); self.send_header("Content-Length", str(len(raw))); self.end_headers(); self.wfile.write(raw)
            def log_message(self, *a): pass
        login = http.server.ThreadingHTTPServer(("127.0.0.1", 0), Microsoft)
        threading.Thread(target=login.serve_forever, daemon=True).start()
        occ("config:system:set", "allow_local_remote_servers", "--type", "bool", "--value", "true")
        occ("config:app:set", "scandock", "microsoft_authority", "--value", f"http://127.0.0.1:{login.server_port}")
        occ("config:app:set", "scandock", "microsoft_imap", "--value", f"localhost:{mails.port}")
        jar = {}
        def browser(method, path, data=None, who=dav):
            c = http.client.HTTPConnection(URL.hostname, URL.port, timeout=60)
            c.request(method, path, json.dumps(data) if data is not None else None, {"Host": "localhost", **who.auth, "OCS-APIRequest": "true",
                "Content-Type": "application/json", "Cookie": "; ".join(f"{k}={v}" for k, v in jar.items())})
            r = c.getresponse(); raw = r.read()
            for h in r.headers.get_all("Set-Cookie") or []:
                k, v = h.split(";")[0].split("=", 1); jar[k] = v
            return r.status, r.headers.get("Location", ""), raw
        try:
            at = "/index.php/apps/scandock/"
            check("Microsoft einrichten", browser("PUT", at + "admin/microsoft", {"clientId": "11111111-2222", "secret": "geheim", "tenant": "common"})[0] == 200)
            check("Microsoft-Schlüssel steht nicht auf der Adminseite", b"geheim" not in browser("GET", at + "admin/state")[2])
            s, _, raw = browser("POST", at + "admin/inboxes", {**new, "mail": {"auth": "microsoft", "user": "scan@firma.ch", "senders": ["@firma.ch"]}})
            check("Microsoft-Postfach angelegt, noch nicht angemeldet", s == 200 and not mailbox()["mail"]["signedIn"], raw)
            def sign_in():
                s, _, raw = browser("POST", at + f"admin/inboxes/{mailbox()['id']}/signin", {})
                return urlsplit(json.loads(raw)["url"])
            page = sign_in(); q = dict(parse_qsl(page.query))
            check("Anmeldeseite mit PKCE und nur IMAP-Recht", page.path == "/common/oauth2/v2.0/authorize" and q["code_challenge_method"] == "S256" and q["login_hint"] == "scan@firma.ch"
                  and q["scope"] == "https://outlook.office.com/IMAP.AccessAsUser.All offline_access", q)
            back = lambda code, state: browser("GET", at + f"oauth/microsoft?code={code}&state={state}")
            Microsoft.codes["c0"] = q
            check("Rückkehr mit falschem Status abgelehnt", "signin=signin" in back("c0", "falsch")[1] and not Microsoft.calls)
            q = dict(parse_qsl(sign_in().query)); Microsoft.codes["c1"] = q
            s, target, _ = back("c1", q["state"])
            check("Anmeldung klappt und führt zurück", s in (302, 303) and target.endswith("signin=ok"), (s, target))
            check("Rückkehr gilt nur einmal", "signin=signin" in back("c1", q["state"])[1])
            state = browser("GET", at + "admin/state")[2].decode()
            check("Adminseite zeigt keine Microsoft-Token", mailbox()["mail"]["signedIn"] and mails.token not in state and '"r2"' not in state)
            restart()
            check("Microsoft-Postfach verbunden", wait(lambda: mailbox()["mail"]["checked"] and not mailbox()["mail"]["error"], 30), mailbox())
            check("Zugang wird erneuert", "refresh_token" in Microsoft.calls, Microsoft.calls)
            mails.deliver(imap.message("x@firma.ch", ("Microsoft.pdf", "application/pdf", PDF("ms"))))
            restart()
            check("Anhang aus dem Microsoft-Postfach kommt an", wait(lambda: [n for n in dav.list("Allgemein") if n.endswith("_Microsoft.pdf")], 30), dav.list("Allgemein"))
            for n in dav.list("Allgemein"):
                if n.endswith("_Microsoft.pdf"):
                    dav.call("DELETE", "Allgemein/" + n)
            occ("security:certificates:import", str(mails.cert))
            mail_admin("POST", "inboxes", {"name": "App-MS " + RUN, "path": "Allgemein", "pattern": "{name}", "mail": {"auth": "microsoft", "user": "scan@firma.ch", "senders": ["@firma.ch"]}})
            ms = lambda: next(i for i in mail_admin("GET", "state")[1]["inboxes"] if i["name"] == "App-MS " + RUN)
            look = lambda: mail_admin("POST", f"inboxes/{ms()['id']}/mail") and ms()["mail"]["error"]
            check("App: Microsoft verlangt Anmeldung", look() == "signin", ms())
            s, _, raw = browser("POST", at + f"admin/inboxes/{ms()['id']}/signin", {})
            q = dict(parse_qsl(urlsplit(json.loads(raw)["url"]).query)); Microsoft.codes["c2"] = q
            back("c2", q["state"])
            check("App: Microsoft-Postfach verbunden", look() is None and ms()["mail"]["checked"], ms())
            mails.deliver(imap.message("x@firma.ch", ("Direkt.pdf", "application/pdf", PDF("direkt-ms"))))
            look()
            check("App: Anhang aus dem Microsoft-Postfach kommt an", "Direkt.pdf" in dav.list("Allgemein"), (dav.list("Allgemein"), ms()))
            dav.call("DELETE", "Allgemein/Direkt.pdf")
            mail_admin("DELETE", f"inboxes/{ms()['id']}")
            occ("security:certificates:remove", "cert.pem")
            for error, code in (("invalid_client", "client"), ("invalid_grant", "signin")):
                Microsoft.broken = error
                restart()
                check(f"Microsoft-Fehler {error} wird angezeigt", wait(lambda: mailbox()["mail"]["error"] == code, 30), mailbox())
            mail_log = (data / "log").read_text()
            check("Kein Token im Protokoll des Empfängers", "zugang-" not in mail_log)
            browser("DELETE", at + f"admin/inboxes/{mailbox()['id']}")
        finally:
            occ("config:system:delete", "allow_local_remote_servers")
            for k in ("authority", "imap", "client_id", "client_secret", "tenant"):
                occ("config:app:delete", "scandock", "microsoft_" + k)
        mails.stop()
    else:
        print("       (Postfach übersprungen, pymap fehlt)")

    # --- the receiver updates itself from the app
    folder = Path(OCC[-1]).resolve().parent / "apps/scandock/receiver"
    state = lambda: json.loads(http_call("GET", "/index.php/apps/scandock/admin/state", headers={**dav.auth, "OCS-APIRequest": "true"})[1])
    shown = lambda: next(r["version"] for r in state()["receivers"] if r["id"] == int(first))
    current = state()["program"]["version"]
    signature = folder / "receiver.sig"
    kept = signature.read_bytes() if signature.exists() else None
    get = lambda tok: http_call("GET", "/index.php/apps/scandock/api/v1/program", headers={"X-ScanDock-Token": tok})[0]
    try:
        signature.unlink(missing_ok=True)
        check("Ohne Unterschrift kein Programm", state()["program"]["available"] is False and get(token) == 404)
        signer = program.Signer(data)
        signature.write_bytes(signer.sign((folder / "receiver.zip").read_bytes()))
        check("Programm nur für gekoppelte Empfänger", get(token) == 200 and get("falsch") == 401)
        old = data / "alt.zip"
        old.write_bytes(program.build("0.4.99"))
        proc.terminate(); proc.wait(10)
        proc = subprocess.Popen([sys.executable, "-B", str(old), "--data", str(data), "run"], cwd=data, stderr=logf,
                                env={**os.environ, "SCANDOCK_UPDATE_KEY": str(signer.public), "SCANDOCK_BASE": "1"})
        check("Empfänger wechselt selbst auf die Fassung der App", wait(lambda: f"Updated to version {current}" in (data / "log").read_text(), 40)
              and "receiver 0.4.99" in (data / "log").read_text() and shown() == current, shown())
        count = len(dav.list("Umbenannt"))
        (inbox2 / "erneuert.pdf").write_bytes(PDF("erneuert"))
        check("Scan kommt mit der neuen Fassung an", wait(lambda: len(dav.list("Umbenannt")) == count + 1, 20))
    finally:
        signature.unlink(missing_ok=True)
        if kept is not None:
            signature.write_bytes(kept)

    # --- access
    def admin(auth):
        return http_call("GET", "/index.php/apps/scandock/admin/state", headers={**auth, "OCS-APIRequest": "true"})
    check("Adminseite nur für Admins", admin(dav.auth)[0] == 200 and admin(stranger.auth)[0] == 403 and admin({})[0] == 401,
          (admin(dav.auth)[0], admin(stranger.auth)[0], admin({})[0]))
    raw = admin(dav.auth)[1].decode()
    check("Adminseite liefert keine Passwörter oder Token", re.search(r"Password: (\S+)", box)[1] not in raw and token not in raw and "hash" not in raw.lower())
    check("Fremder Benutzer sieht den Ordner nicht", stranger.list("Allgemein") is None)
    body = PDF("direkt"); sha = hashlib.sha256(body).hexdigest()
    def put(uid, inbox_id, tok=token, content=body, digest=sha):
        s, raw = http_call("PUT", f"/index.php/apps/scandock/api/v1/scans/{uid}", content, {
            "X-ScanDock-Token": tok, "X-ScanDock-Inbox": inbox_id, "X-ScanDock-Name": "../../x.pdf",
            "X-ScanDock-Time": "1798200000", "X-ScanDock-Sha256": digest, "Content-Type": "application/octet-stream"})
        return s
    check("Eingang eines anderen Empfängers gesperrt", put(str(uuid.uuid4()), foreign) == 404)
    check("Unvollständiger Upload abgelehnt", put(str(uuid.uuid4()), box_id, content=body[:-3]) == 400)
    uid = str(uuid.uuid4())
    results = []
    threads = [threading.Thread(target=lambda: results.append(put(uid, box_id))) for _ in range(4)]
    [x.start() for x in threads]; [x.join() for x in threads]
    check("4 gleiche Uploads parallel: eine Datei", len(dav.list("Allgemein")) == 10 and 200 in results and set(results) <= {200, 423}, (results, dav.list("Allgemein")))
    check("Gleiche ID mit anderem Inhalt abgelehnt", put(uid, box_id, content=PDF("x"), digest=hashlib.sha256(PDF("x")).hexdigest()) == 409)
    check("Token taugt nicht als Nextcloud-Login", http_call("PROPFIND", f"/remote.php/dav/files/{owner}/", headers={"Authorization": "Bearer " + token})[0] == 401)
    check("Falsches Token abgelehnt", put(str(uuid.uuid4()), box_id, tok="falsch") == 401)
finally:
    proc.terminate(); proc.wait(10)
    print("---", ok, "ok,", failed, "Fehler")
    if failed:
        print((data / "log").read_text()[-3000:])
    for u in (owner, other):
        occ("user:delete", u)
    occ("security:bruteforce:reset", "127.0.0.1")
sys.exit(bool(failed))

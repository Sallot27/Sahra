"""
سهرة watchman. Every 30 minutes (GitHub Actions) it plays a tiny evening on the real site, the way a phone and
the big screen do, and reads /api/health. When something is broken, or about to break, it opens a GitHub issue
(GitHub emails and pushes it to the owner); when things are fine again it closes the issue.

  python tests/load/monitor.py https://sahra-production-5pbfil.laravel.cloud [--issue]
"""
import asyncio, json, os, sys, time, urllib.request

import aiohttp

sys.path.insert(0, os.path.dirname(__file__))
from sahra_load import Rec, Sock, b64key, call, site_config, sk  # noqa: E402

OWNER = "Sallot27"


async def synthetic(base):
    """open a room, one phone joins, both talk both ways, close the room. Returns (ok, steps, ms)."""
    rec = Rec("monitor")
    steps = {}
    t0 = time.time()
    async with aiohttp.ClientSession() as s:
        try:
            cfg = await site_config(s, base)
            steps["page"] = True
        except Exception as e:
            return False, {"page": f"failed: {e}"[:120]}, 0
        st, room = await call(rec, s, "host", "create", "POST", base + "/api/rooms")
        steps["open_room"] = st == 201 or st
        if st != 201:
            return False, steps, 0
        code, token = room["code"], room["host_token"]
        try:
            host, phone = Sock(rec, "host", cfg, base), Sock(rec, "phone", cfg, base)
            steps["websocket"] = (await host.open(s)) and (await phone.open(s)) or (host.err + phone.err + [host.closed, phone.closed])
            if steps["websocket"] is not True:
                return False, steps, 0
            chan = "presence-room." + code
            hsk, psk = sk(), sk()
            a = await host.subscribe(s, base, chan, {"sk": hsk, "host_token": token, "ek": b64key(), "vk": b64key()}, "host")
            b = await phone.subscribe(s, base, chan, {"sk": psk, "name": "مراقب", "ek": b64key()}, "phone")
            steps["join"] = (a == 200 and b == 200) or [a, b]
            if steps["join"] is not True:
                return False, steps, 0
            line = f"private-p.{code}.{phone.user_id[2:]}"
            a = await phone.subscribe(s, base, line, {"sk": psk}, "phone")
            b = await host.subscribe(s, base, line, {"sk": hsk, "host_token": token}, "host")
            steps["phone_line"] = (a == 200 and b == 200) or [a, b]
            got = {"host": False, "phone": False}
            host.handlers.append(lambda ev, ch, d, raw: got.__setitem__("host", True) if ev == "client-p" else None)
            phone.handlers.append(lambda ev, ch, d, raw: got.__setitem__("phone", True) if ev == "client-host" else None)
            await asyncio.sleep(0.5)
            await phone.send({"event": "client-p", "channel": line if steps["phone_line"] is True else chan, "data": {"from": phone.user_id, "c": "monitor"}})
            await host.send({"event": "client-host", "channel": chan, "data": {"m": "j{}", "s": "monitor"}})
            for _ in range(50):
                if all(got.values()):
                    break
                await asyncio.sleep(0.1)
            steps["phone_to_screen"] = got["host"]
            steps["screen_to_phone"] = got["phone"]
            await host.close()
            await phone.close()
        finally:
            st, _ = await call(rec, s, "host", "end", "DELETE", f"{base}/api/rooms/{code}", json={"host_token": token})
            steps["close_room"] = st == 200 or st
    ok = all(v is True for v in steps.values())
    return ok, steps, round((time.time() - t0) * 1000)


def health(base):
    try:
        with urllib.request.urlopen(urllib.request.Request(base + "/api/health", headers={"Accept": "application/json", "User-Agent": "sahra-monitor"}), timeout=20) as r:
            return json.loads(r.read())
    except urllib.error.HTTPError as e:
        try:
            return json.loads(e.read())
        except Exception:
            return {"status": "down", "problems": [f"HTTP {e.code}"]}
    except Exception as e:
        return {"status": "down", "problems": [str(e)[:120]]}


LICENSED_TOPICS = {"سبيستون", "أفلام ومسلسلات", "ديزني", "أغاني الأفلام"}
PRIVATE_FILES = ["/audio/welcome_1.mp3", "/audio/huroof_win.mp3", "/audio/huroof_vo/index.json", "/audio/bg/main.mp3",
                 "/video/fab/final.mp4", "/img/memes/extra/anya_cry.webp"]


def _get(url):
    req = urllib.request.Request(url, headers={"Accept": "application/json", "User-Agent": "sahra-monitor"})
    try:
        with urllib.request.urlopen(req, timeout=20) as r:
            return r.status, r.read()
    except urllib.error.HTTPError as e:
        return e.code, b""


def public_edition(base):
    """The public site must be the commercial edition: no licensed topics, and no private file reachable.
    Returns True, or a short list of what leaked."""
    leaks = []
    try:
        st, body = _get(base + "/api/status")
        ed = json.loads(body).get("edition") if st == 200 else f"HTTP {st}"
        if ed != "commercial":
            leaks.append(f"edition={ed}")
        st, body = _get(base + "/api/content")
        if st == 200:
            topics = {q.get("t") for q in json.loads(body).get("questions", [])}
            bad = sorted(topics & LICENSED_TOPICS)
            if bad:
                leaks.append("topics: " + "، ".join(bad))
        for path in PRIVATE_FILES:
            st, _ = _get(base + path)
            if st != 404:
                leaks.append(f"{path} → {st}")
    except Exception as e:
        leaks.append(f"check failed: {e}"[:120])
    return True if not leaks else leaks


def gh(method, path, body=None):
    req = urllib.request.Request("https://api.github.com/repos/" + os.environ["GITHUB_REPOSITORY"] + path, method=method,
                                 data=json.dumps(body).encode() if body else None,
                                 headers={"Authorization": "Bearer " + os.environ["GITHUB_TOKEN"], "Accept": "application/vnd.github+json"})
    with urllib.request.urlopen(req, timeout=20) as r:
        return json.loads(r.read() or b"null")


def run(base):
    h = health(base)
    ok, steps, ms = asyncio.run(synthetic(base))
    if not ok or h.get("status") == "down":
        time.sleep(20)  # one more try: a single hiccup is not an outage
        h = health(base)
        ok, steps, ms = asyncio.run(synthetic(base))
    if "production" in base:
        steps["public_edition"] = public_edition(base)
        ok = ok and steps["public_edition"] is True
    level = "down" if (not ok or h.get("status") == "down") else ("warning" if h.get("status") == "degraded" else "ok")
    return level, h, steps, ms


def main():
    base = sys.argv[1].rstrip("/")
    level, h, steps, ms = run(base)
    report = {"site": base, "level": level, "health": h, "synthetic": steps, "ms": ms, "at": time.strftime("%Y-%m-%d %H:%M UTC", time.gmtime())}
    print(json.dumps(report, ensure_ascii=False, indent=1))
    if "--issue" not in sys.argv:
        sys.exit(0 if level != "down" else 1)

    name = "production" if "production" in base else "staging" if "staging" in base else base
    title_of = {"down": f"🚨 سهرة ({name}): فيه شي خربان", "warning": f"⚠️ سهرة ({name}): قربنا من حد"}
    open_issues = [i for i in gh("GET", "/issues?state=open&labels=monitor&per_page=20") if f"({name})" in i["title"]]
    if level == "ok":
        for i in open_issues:
            gh("POST", f"/issues/{i['number']}/comments", {"body": f"✅ رجع كل شي يشتغل ({report['at']})."})
            gh("PATCH", f"/issues/{i['number']}", {"state": "closed"})
        return
    bad = [k for k, v in steps.items() if v is not True]
    lines = [f"@{OWNER}", "", f"**{title_of[level]}**", ""]
    if bad:
        lines.append("الخطوات اللي فشلت في سهرة تجريبية: " + "، ".join(bad))
    for p in h.get("problems", []) + h.get("warnings", []):
        lines.append("- " + p)
    lines += ["", "<details><summary>التفاصيل</summary>", "", "```json", json.dumps(report, ensure_ascii=False, indent=1), "```", "</details>"]
    body = "\n".join(lines)
    same = [i for i in open_issues if i["title"] == title_of[level]]
    if same:
        gh("POST", f"/issues/{same[0]['number']}/comments", {"body": body})
    else:
        try:
            gh("POST", "/labels", {"name": "monitor", "color": "d93f0b"})
        except Exception:
            pass
        gh("POST", "/issues", {"title": title_of[level], "body": body, "labels": ["monitor"]})
    sys.exit(1 if level == "down" else 0)


if __name__ == "__main__":
    main()

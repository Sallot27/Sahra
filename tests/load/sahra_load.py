"""
سهرة load and abuse test. Talks to a real deployment (staging) the way phones and the big screen do:
HTTP API + the Reverb WebSocket (Pusher protocol), without a browser.

  python tests/load/sahra_load.py house  --base URL --players 19 --seconds 40 --start EPOCH --out house1.json [--flooder]
  python tests/load/sahra_load.py attack --base URL --out attack.json

A "house" is one family: one big screen (host) and N phones, all behind one IP (one CI runner).
Five houses on five runners = 100 people arriving in the same second. The attacker runs on its own runner.
Everything measured goes into a JSON file; tests/load/report.py turns the files into a report.
"""
import argparse, asyncio, base64, json, os, random, secrets, statistics, string, sys, time

import aiohttp

UA = {"User-Agent": "sahra-loadtest/1.0", "Accept": "application/json"}


def now():
    return time.time()


def b64key():
    # 65 random bytes look like an uncompressed P-256 public key to the server's format check
    return base64.b64encode(b"\x04" + os.urandom(64)).decode()


def sk():
    return secrets.token_urlsafe(24)


class Rec:
    """collects every measurement of one process"""

    def __init__(self, label):
        self.d = {"label": label, "http": [], "ws": [], "events": [], "lat": [], "notes": []}

    def http(self, who, what, status, ms):
        self.d["http"].append({"who": who, "what": what, "status": status, "ms": round(ms, 1), "t": round(now(), 3)})

    def ws(self, who, **kw):
        kw["who"] = who
        kw["t"] = round(now(), 3)
        self.d["ws"].append(kw)

    def note(self, s):
        print(s, flush=True)
        self.d["notes"].append(s)


async def call(rec, s, who, what, method, url, **kw):
    t0 = now()
    try:
        async with s.request(method, url, headers={**UA, **kw.pop("headers", {})}, timeout=aiohttp.ClientTimeout(total=20), **kw) as r:
            body = await r.text()
            rec.http(who, what, r.status, (now() - t0) * 1000)
            try:
                return r.status, json.loads(body)
            except Exception:
                return r.status, body
    except Exception as e:
        rec.http(who, what, 0, (now() - t0) * 1000)
        return 0, str(e)


async def site_config(s, base):
    async with s.get(base + "/", headers={"User-Agent": UA["User-Agent"]}) as r:
        html = await r.text()
    i = html.index("window.SAHRA = ") + len("window.SAHRA = ")
    j = html.index(";</script>", i)
    return json.loads(html[i:j])


class Sock:
    """one Pusher-protocol connection to Reverb"""

    def __init__(self, rec, who, cfg, origin):
        self.rec, self.who, self.cfg, self.origin = rec, who, cfg, origin
        self.ws = None
        self.socket_id = None
        self.subscribed = {}
        self.handlers = []
        self.counts = {}
        self.closed = None
        self.err = []
        self.user_id = None

    async def open(self, s):
        R = self.cfg["reverb"]
        scheme = "wss" if R.get("tls") else "ws"
        url = f"{scheme}://{R['host']}:{R['port']}/app/{R['key']}?protocol=7&client=js&version=8.4.0&flash=false"
        t0 = now()
        try:
            self.ws = await s.ws_connect(url, headers={"Origin": self.origin, "User-Agent": UA["User-Agent"]}, heartbeat=None, timeout=15, max_msg_size=0)
        except Exception as e:
            self.rec.ws(self.who, kind="connect", ok=False, ms=round((now() - t0) * 1000), err=str(e)[:120])
            return False
        self.reader = asyncio.create_task(self._read())
        for _ in range(150):
            if self.socket_id or self.closed or self.err:
                break
            await asyncio.sleep(0.1)
        ok = bool(self.socket_id)
        self.rec.ws(self.who, kind="connect", ok=ok, ms=round((now() - t0) * 1000), err=(self.err[0] if self.err else (self.closed or None)))
        return ok

    async def _read(self):
        try:
            async for m in self.ws:
                if m.type != aiohttp.WSMsgType.TEXT:
                    continue
                e = json.loads(m.data)
                ev = e.get("event", "")
                self.counts[ev] = self.counts.get(ev, 0) + 1
                data = e.get("data")
                if isinstance(data, str):
                    try:
                        data = json.loads(data)
                    except Exception:
                        pass
                if ev == "pusher:connection_established":
                    self.socket_id = data["socket_id"]
                elif ev == "pusher_internal:subscription_succeeded":
                    self.subscribed[e.get("channel")] = now()
                elif ev == "pusher:error":
                    code = (data or {}).get("code") if isinstance(data, dict) else None
                    self.err.append(f"pusher:error {code} {(data or {}).get('message', '') if isinstance(data, dict) else data}"[:160])
                elif ev == "pusher:ping":
                    await self.send({"event": "pusher:pong", "data": {}})
                for h in self.handlers:
                    h(ev, e.get("channel"), data, e)
        except Exception as ex:
            self.closed = "read: " + str(ex)[:80]
        if not self.closed:
            self.closed = f"closed {self.ws.close_code}"
        self.closed_t = now()

    async def send(self, obj):
        try:
            await self.ws.send_str(json.dumps(obj, separators=(",", ":"), ensure_ascii=False))
            return True
        except Exception:
            return False

    async def subscribe(self, s, base, channel, body, auth_who):
        body = {**body, "socket_id": self.socket_id, "channel_name": channel}
        st, res = await call(self.rec, s, auth_who, "auth", "POST", base + "/api/rooms/auth", json=body)
        if st != 200 or not isinstance(res, dict):
            self.rec.ws(self.who, kind="subscribe", ok=False, channel=channel.split(".")[0], err=f"auth {st} {str(res)[:80]}")
            return st
        data = {"channel": channel, "auth": res["auth"]}
        if "channel_data" in res:
            data["channel_data"] = res["channel_data"]
            self.user_id = json.loads(res["channel_data"]).get("user_id")
        t0 = now()
        await self.send({"event": "pusher:subscribe", "data": data})
        for _ in range(100):
            if channel in self.subscribed or self.err or self.closed:
                break
            await asyncio.sleep(0.1)
        ok = channel in self.subscribed
        self.rec.ws(self.who, kind="subscribe", ok=ok, channel=channel.split(".")[0], ms=round((now() - t0) * 1000), err=None if ok else (self.err[-1] if self.err else self.closed or "timeout"))
        return 200 if ok else -1

    async def close(self):
        try:
            await self.ws.close()
        except Exception:
            pass


async def house(a):
    rec = Rec(a.label)
    base = a.base.rstrip("/")
    conn = aiohttp.TCPConnector(limit=0, ttl_dns_cache=300)
    async with aiohttp.ClientSession(connector=conn) as s:
        cfg = await site_config(s, base)
        rec.d["reverb_host"] = cfg["reverb"]["host"]
        if a.start:
            wait = a.start - now()
            rec.note(f"waiting {wait:.1f}s for the common start")
            if wait > 0:
                await asyncio.sleep(wait)
        rec.d["t0"] = now()

        # everybody opens the page at once (the html only; assets come from the CDN/edge)
        async def page(who):
            t0 = now()
            try:
                async with s.get(base + "/", headers={"User-Agent": UA["User-Agent"]}, timeout=aiohttp.ClientTimeout(total=20)) as r:
                    await r.read()
                    rec.http(who, "page", r.status, (now() - t0) * 1000)
            except Exception:
                rec.http(who, "page", 0, (now() - t0) * 1000)

        await asyncio.gather(*[page(f"u{i}") for i in range(a.players + 1)])

        # the big screen opens a room
        st, res = await call(rec, s, "host", "create", "POST", base + "/api/rooms")
        if st != 201:
            rec.note(f"room create failed {st} {res}")
            return rec
        code, token = res["code"], res["host_token"]
        rec.d["code"] = code
        chan = "presence-room." + code
        host_sk = sk()
        host = Sock(rec, "host", cfg, base)
        if not await host.open(s):
            rec.note("host websocket failed: " + str(host.err or host.closed))
            return rec
        await host.subscribe(s, base, chan, {"sk": host_sk, "name": "", "host_token": token, "ek": b64key(), "vk": b64key()}, "host")

        # every phone checks the code and joins, all at the same moment
        players = []

        async def join(i):
            who = f"p{i}"
            st, _ = await call(rec, s, who, "check", "GET", f"{base}/api/rooms/{code}")
            if st != 200:
                return None
            p = Sock(rec, who, cfg, base)
            p.sk = sk()
            p.uid = None
            if not await p.open(s):
                return None
            st = await p.subscribe(s, base, chan, {"sk": p.sk, "name": f"لاعب{i}", "host_token": None, "ek": b64key()}, who)
            if st != 200:
                await p.close()
                return None
            return p

        joined = await asyncio.gather(*[join(i) for i in range(a.players)])
        players = [p for p in joined if p]
        rec.d["joined"] = len(players)
        rec.note(f"{code}: {len(players)}/{a.players} phones joined")

        # private phone lines: each phone talks to the big screen on its own channel (builds that have them)
        lines = {}
        if a.private and players:
            async def line(p):
                uid = (p.user_id or "")[2:]
                pc = f"private-p.{code}.{uid}"
                st = await p.subscribe(s, base, pc, {"sk": p.sk, "ek": b64key()}, p.who)
                if st != 200:
                    return st
                st = await host.subscribe(s, base, pc, {"sk": host_sk, "host_token": token, "ek": b64key(), "vk": b64key()}, "host")
                if st == 200:
                    lines[p.who] = pc
                return st
            sts = await asyncio.gather(*[line(p) for p in players])
            rec.d["private_lines"] = len(lines)
            rec.note(f"{code}: private lines {len(lines)}/{len(players)} (statuses {sorted(set(sts))})")
        # host -> phones: one view a second with a timestamp; phones -> host every 3 s
        lat = rec.d["lat"]

        def on_player(p):
            def h(ev, ch, data, raw):
                if ev == "client-host" and isinstance(data, dict) and isinstance(data.get("m"), str) and data["m"].startswith("j"):
                    try:
                        t = json.loads(data["m"][1:])["p"]["t"]
                        lat.append(round((now() - t) * 1000, 1))
                    except Exception:
                        pass
            return h

        for p in players:
            p.handlers.append(on_player(p))
        pad = "".join(random.choice(string.ascii_letters) for _ in range(1400))
        stop = now() + a.seconds

        async def host_loop():
            n = 0
            while now() < stop:
                body = json.dumps({"p": {"t": now(), "k": n, "pad": pad}, "x": {}}, separators=(",", ":"))
                await host.send({"event": "client-host", "channel": chan, "data": {"m": "j" + body, "s": "x" * 88}})
                n += 1
                await asyncio.sleep(1)
            rec.d["host_sent"] = n

        async def player_loop(p):
            await asyncio.sleep(random.random() * 3)
            while now() < stop:
                await p.send({"event": "client-p", "channel": lines.get(p.who, chan), "data": {"from": "p-x", "c": base64.b64encode(os.urandom(220)).decode()}})
                await asyncio.sleep(3)

        async def flooder():
            # a misbehaving phone: 20 messages a second for 10 seconds into the room
            b = Sock(rec, "flooder", cfg, base)
            if not await b.open(s):
                return
            if await b.subscribe(s, base, chan, {"sk": sk(), "name": "بوت", "host_token": None, "ek": b64key()}, "flooder") != 200:
                return
            await asyncio.sleep(5)
            sent, t_end = 0, now() + 10
            rec.d["flood_start"] = now()
            while now() < t_end and not b.closed:
                ok = await b.send({"event": "client-p", "channel": chan, "data": {"from": "p-x", "c": base64.b64encode(os.urandom(600)).decode()}})
                if not ok:
                    break
                sent += 1
                await asyncio.sleep(0.05)
            rec.d["flood_end"] = now()
            await asyncio.sleep(3)
            rec.d["flood"] = {"sent": sent, "closed": b.closed, "closed_at": getattr(b, "closed_t", None), "errors": b.err[:5], "kicked_at": next(iter(kicked.values()), None)}
            await b.close()

        # the big screen's flood guard (the same rule the real big screen runs): a phone sending more than
        # 80 messages in 5 seconds is removed from the room; the server then cuts its connection
        seen = {}
        kicked = {}

        def guard(ev, ch, data, raw):
            if ev != "client-p":
                return
            uid = raw.get("user_id") or ""
            if not uid.startswith("p-"):
                return
            q = seen.setdefault(uid, [])
            t = now()
            q.append(t)
            while q and q[0] < t - 5:
                q.pop(0)
            if len(q) > 80 and uid not in kicked and a.guard:
                kicked[uid] = t
                asyncio.get_event_loop().create_task(call(rec, s, "host", "kick", "POST", f"{base}/api/rooms/{code}/kick", json={"host_token": token, "uid": uid[2:]}))

        host.handlers.append(guard)
        tasks = [host_loop()] + [player_loop(p) for p in players]
        if a.flooder:
            tasks.append(flooder())
        await asyncio.gather(*tasks)
        await asyncio.sleep(2)

        rec.d["recv"] = {
            "host": host.counts,
            "players": [p.counts for p in players],
        }
        rec.d["closed"] = [p.who for p in players if p.closed]
        rec.d["errors"] = [e for p in players for e in p.err] + host.err
        # the big screen ends the evening
        await call(rec, s, "host", "end", "DELETE", f"{base}/api/rooms/{code}", json={"host_token": token})
        for p in players:
            await p.close()
        await host.close()
    return rec


async def attack(a):
    rec = Rec("attacker")
    base = a.base.rstrip("/")
    async with aiohttp.ClientSession(connector=aiohttp.TCPConnector(limit=0)) as s:
        if a.start:
            await asyncio.sleep(max(0, a.start - now() + 10))

        tokens = []
        # 4) one device asking to join over and over (same secret, own room)
        if True:
            st0, r0 = await call(rec, s, "create", "own", "POST", base + "/api/rooms")
            code, tok = (r0["code"], r0["host_token"]) if st0 == 201 else ("AAAA", "")
            if st0 == 201:
                tokens.append((code, tok))
            me = sk()

            async def auth():
                await call(rec, s, "auth", "auth", "POST", base + "/api/rooms/auth",
                           json={"socket_id": f"{random.randint(1, 10**9)}.{random.randint(1, 10**9)}", "channel_name": "presence-room." + code,
                                 "sk": me, "name": "x", "host_token": None, "ek": b64key()})

            await asyncio.gather(*[auth() for _ in range(120)])
        # 1) can a client pretend to be many IPs? (X-Forwarded-For) — 12 error reports, limit is 6 a minute
        res = []
        for i in range(12):
            st, _ = await call(rec, s, "xff", "spoof", "POST", base + "/api/errors",
                               json={"m": "loadtest spoof check", "at": "x"}, headers={"X-Forwarded-For": f"10.{i}.{i}.{i}", "Content-Type": "application/json"})
            res.append(st)
        rec.d["xff"] = res

        # 3) opening rooms in a loop

        async def mk():
            st, r = await call(rec, s, "create", "create", "POST", base + "/api/rooms")
            if st == 201:
                tokens.append((r["code"], r["host_token"]))

        await asyncio.gather(*[mk() for _ in range(40)])

        # 2) guessing room codes: 200 random codes, 20 at a time
        sem = asyncio.Semaphore(20)

        async def guess():
            async with sem:
                c = "".join(random.choice("ABCDEFGHJKLMNPQRSTUVWXYZ") for _ in range(4))
                await call(rec, s, "guess", "guess", "GET", f"{base}/api/rooms/{c}")

        await asyncio.gather(*[guess() for _ in range(200)])

        for code, tok in tokens:
            await call(rec, s, "cleanup", "end", "DELETE", f"{base}/api/rooms/{code}", json={"host_token": tok})
        st, h = await call(rec, s, "probe", "health", "GET", base + "/api/health?ip=1")
        rec.d["health"] = h if st in (200, 503) else st
        st, h2 = await call(rec, s, "probe", "health", "GET", base + "/api/health?ip=1", headers={"X-Forwarded-For": "6.6.6.6"})
        rec.d["seen_ip"] = [h.get("you") if isinstance(h, dict) else None, h2.get("you") if isinstance(h2, dict) else None]
    return rec


async def probe(a):
    """What does the managed WebSocket server enforce? (sender id on messages, outsiders, cutting a phone off)"""
    rec = Rec("probe")
    base = a.base.rstrip("/")
    out = rec.d["probe"] = {}
    async with aiohttp.ClientSession() as s:
        cfg = await site_config(s, base)
        st, room = await call(rec, s, "host", "create", "POST", base + "/api/rooms")
        code, token = room["code"], room["host_token"]
        chan = "presence-room." + code
        host, ph, out_ = Sock(rec, "host", cfg, base), Sock(rec, "phone", cfg, base), Sock(rec, "outsider", cfg, base)
        for x in (host, ph, out_):
            await x.open(s)
        await host.subscribe(s, base, chan, {"sk": sk(), "host_token": token, "ek": b64key(), "vk": b64key()}, "host")
        psk = sk()
        await ph.subscribe(s, base, chan, {"sk": psk, "name": "x", "ek": b64key()}, "phone")
        got = []
        host.handlers.append(lambda ev, ch, d, raw: got.append(raw) if ev == "client-p" else None)
        await asyncio.sleep(0.5)
        await ph.send({"event": "client-p", "channel": chan, "data": {"from": "p-claimed", "c": "member"}})
        await out_.send({"event": "client-p", "channel": chan, "data": {"from": "p-claimed", "c": "outsider"}})
        await asyncio.sleep(2)
        out["member_msg_has_user_id"] = [r.get("user_id") for r in got if (r.get("data") or {}).get("c") == "member"]
        out["outsider_msg_delivered"] = any((r.get("data") or {}).get("c") == "outsider" for r in got)
        out["outsider_errors"] = out_.err
        out["phone_user_id"] = ph.user_id
        # cutting a phone off: kick it, see whether its connection closes
        t0 = now()
        st, _ = await call(rec, s, "host", "kick", "POST", f"{base}/api/rooms/{code}/kick", json={"host_token": token, "uid": ph.user_id[2:]})
        for _ in range(60):
            if ph.closed:
                break
            await asyncio.sleep(0.1)
        out["kick_status"] = st
        out["kicked_phone_closed"] = ph.closed
        out["closed_after_s"] = round(getattr(ph, "closed_t", now()) - t0, 2) if ph.closed else None
        # a message on the room channel 40 times a second for 5 seconds: does the server hold it back?
        n0 = len(got)
        h2 = Sock(rec, "fast", cfg, base)
        await h2.open(s)
        await h2.subscribe(s, base, chan, {"sk": sk(), "name": "y", "ek": b64key()}, "fast")
        for i in range(200):
            await h2.send({"event": "client-p", "channel": chan, "data": {"from": "p-x", "c": str(i)}})
            await asyncio.sleep(0.025)
        await asyncio.sleep(2)
        out["fast_sent"] = 200
        out["fast_delivered"] = len(got) - n0
        out["fast_errors"] = h2.err[:3]
        for x in (host, ph, out_, h2):
            await x.close()
        await call(rec, s, "host", "end", "DELETE", f"{base}/api/rooms/{code}", json={"host_token": token})
    print(json.dumps(out, ensure_ascii=False))
    return rec


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("mode", choices=["house", "attack", "probe"])
    ap.add_argument("--base", required=True)
    ap.add_argument("--players", type=int, default=19)
    ap.add_argument("--seconds", type=int, default=40)
    ap.add_argument("--start", type=float, default=0)
    ap.add_argument("--label", default="house")
    ap.add_argument("--flooder", action="store_true")
    ap.add_argument("--private", action="store_true")
    ap.add_argument("--guard", action="store_true")
    ap.add_argument("--out", required=True)
    a = ap.parse_args()
    rec = asyncio.run(house(a) if a.mode == "house" else attack(a) if a.mode == "attack" else probe(a))
    with open(a.out, "w") as f:
        json.dump(rec.d, f, ensure_ascii=False)
    print(json.dumps({k: v for k, v in rec.d.items() if k in ("label", "code", "joined", "notes", "flood", "xff")}, ensure_ascii=False))


if __name__ == "__main__":
    main()

"""Test harness for سهرة: serves public/, mocks the Laravel API and Pusher (Reverb)
inside the browser, so a host screen and several phones can play a full game headless.

    from harness import Harness
    async with Harness(players=["أبو فهد","نورة","سلطان"]) as h:
        await h.pick("fabraka"); await h.start(); ...
"""
import os
HOSTSIZE = tuple(int(x) for x in os.environ.get("HOSTSIZE", "1366x860").split("x"))
import asyncio, base64, hashlib, json, os, pathlib, random, secrets, string

from playwright.async_api import async_playwright

ROOT = pathlib.Path(os.environ.get("SAHRA_ROOT") or pathlib.Path(__file__).resolve().parents[2])
PUB = ROOT / "public"
PRIV = ROOT / "private" / "media"
SEED = ROOT / "database/seeders/data"
CHROME = os.environ.get("CHROME") or None
LIC = ["سبيستون", "أفلام ومسلسلات", "ديزني", "أغاني الأفلام"]

MOCK_PUSHER = r"""
(function(){
  function phpish(v){if(Array.isArray(v))return v.map(phpish);if(v&&typeof v==="object"){const k=Object.keys(v);
    if(!k.length)return[];if(k.every((x,i)=>x===String(i)))return k.map(x=>phpish(v[x]));const o={};k.forEach(x=>o[x]=phpish(v[x]));return o}return v}
  class Ch{
    constructor(p,name){this.p=p;this.name=name;this.h={};this.members=new Map();this.bc=new BroadcastChannel("mock:"+name);
      this.bc.onmessage=e=>this.onMsg(e.data);
      const auth=p.opts.channelAuthorization.customHandler;
      auth({socketId:"1.1",channelName:name},(err,data)=>{
        if(err){setTimeout(()=>this.emit("pusher:subscription_error",{status:err.status||500}),0);return}
        if(name.startsWith("private-")){this.priv=true;this.me={id:"~"+Math.random()};setTimeout(()=>this.emit("pusher:subscription_succeeded",{}),100);return}
        const cd=JSON.parse(data.channel_data);this.me={id:cd.user_id,info:cd.user_info};this.members.set(this.me.id,this.me.info);
        this.bc.postMessage({t:"join",id:this.me.id,info:this.me.info});
        addEventListener("pagehide",()=>this.bc.postMessage({t:"leave",id:this.me.id}));
        setTimeout(()=>{const self=this;this.emit("pusher:subscription_succeeded",{me:this.me,get count(){return self.members.size},
          each(fn){self.members.forEach((info,id)=>fn({id,info}))}})},250)});
    }
    onMsg(m){if(!this.me)return;
      if(m.t==="join"){const isNew=!this.members.has(m.id);this.members.set(m.id,m.info);this.bc.postMessage({t:"here",id:this.me.id,info:this.me.info,to:m.id});if(isNew)this.emit("pusher:member_added",{id:m.id,info:m.info})}
      else if(m.t==="here"){if(m.to!==this.me.id)return;if(!this.members.has(m.id)){this.members.set(m.id,m.info);this.emit("pusher:member_added",{id:m.id,info:m.info})}}
      else if(m.t==="leave"){if(this.members.delete(m.id))this.emit("pusher:member_removed",{id:m.id})}
      else if(m.t==="ev"){window.__recv=(window.__recv||0)+1;this.emit(m.ev,m.data,this.priv?{}:{user_id:m.from})}}
    bind(ev,fn){(this.h[ev]=this.h[ev]||[]).push(fn)}
    emit(ev,d,meta){(this.h[ev]||[]).forEach(f=>{try{f(d,meta)}catch(e){console.error(e)}})}
    // like Reverb: the event's data goes through PHP json_decode(assoc)+json_encode, so an empty {} comes back as []
    // and {"0":..,"1":..} as a list; and like Reverb's default, a message over 10 KB closes the connection
    trigger(ev,data){const raw=JSON.stringify(data);if(new Blob([raw]).size>10000){console.error("too big for Reverb",ev,raw.length);return}
      if(!this.me)return false;window.__sent=(window.__sent||0)+1;
      this.bc.postMessage({t:"ev",ev,data:phpish(JSON.parse(raw)),from:this.me&&this.me.id});return true}
  }
  window.Pusher=class{constructor(key,opts){this.opts=opts;this.connection={bind(){}}}subscribe(n){const c=new Ch(this,n);(this.chs=this.chs||{})[n]=c;return c}unsubscribe(n){const c=this.chs&&this.chs[n];if(c){c.bc.close();delete this.chs[n]}}disconnect(){}};
})();
"""


import subprocess
import re as _re
_bw = json.loads(subprocess.check_output(["php", "-r", "echo json_encode(require '" + str(ROOT) + "/config/profanity.php');"]))
BAD = {"any": _bw["anywhere"], "whole": _bw["whole"]}


def content(edition="private"):
    qs = json.load(open(SEED / "questions.json"))
    out = []
    for i, q in enumerate(qs):
        if edition == "commercial" and q.get("topic") in LIC:
            continue
        out.append({"id": i + 1, "c": q["category"], "t": q.get("topic", "منوعات"), "l": q.get("lang", "ar"),
                    "q": q["text"], "a": q["answer"], "alt": q.get("alternates", []), "d": q.get("decoys", [])})
    topics = sorted({q["t"] for q in out})
    return {"topics": topics, "questions": out, "prompts": json.load(open(SEED / "draw_prompts.json")),
            "words": json.load(open(SEED / "words.json"))}


BOT_SHIM = _re.search(r"<script[^>]*>\n// a test bot.*?</script>", open(ROOT / "resources/views/game.blade.php").read(), _re.S).group(0).replace("{{ Vite::cspNonce() }}", "test")


CSP = "default-src 'self'; script-src 'self' 'nonce-test'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob: https://i.imgflip.com; font-src 'self'; media-src 'self' blob:; connect-src 'self' wss://x; frame-src 'self'; frame-ancestors 'self'; object-src 'none'; base-uri 'none'; form-action 'self'"
MIN = os.environ.get("MIN") == "1"


class Harness:
    def __init__(self, players=("أبو فهد", "نورة", "سلطان"), edition="private", out=os.environ.get("SHOTS", "/tmp/sahra-shots")):
        self.names = list(players); self.edition = edition; self.private_hits = []; self.out = pathlib.Path(out); self.out.mkdir(parents=True, exist_ok=True)
        self.rooms, self.drawings, self.avatars = {}, {}, {}
        self.errors = []; self.content = content(edition)

    def page_html(self):
        cfg = {"reverb": {"key": "k", "host": "x", "port": 443, "tls": True}, "ready": True, "api": "/api", "debug": True,
               "edition": self.edition, "bots": True, "hostCode": False, "badWords": BAD}
        return f"""<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="stylesheet" href="/css/fonts.css"><link rel="stylesheet" href="/css/sahra.css"><link rel="stylesheet" href="/css/sahra-calm.css"></head><body><div class="stagebg"></div><div id="themebg"></div><canvas id="fx"></canvas>
<div id="app"><div class="wrap narrow" id="root"></div></div>
{BOT_SHIM}<script nonce="test">window.SAHRA={json.dumps(cfg)};</script><script nonce="test">{MOCK_PUSHER}</script>
<script src="/js/{'min/' if MIN else ''}sahra-art{'.min' if MIN else ''}.js"></script><script src="/js/vendor/qrcode-1.4.4.js"></script><script src="/js/{'min/' if MIN else ''}shakli-data{'.min' if MIN else ''}.js"></script><script src="/js/vendor/dicebear-lorelei.js"></script><script src="/js/{'min/' if MIN else ''}pics-bank{'.min' if MIN else ''}.js"></script><script src="/js/{'min/' if MIN else ''}pointless-bank{'.min' if MIN else ''}.js"></script><script src="/js/{'min/' if MIN else ''}wheel-bank{'.min' if MIN else ''}.js"></script><script src="/js/{'min/' if MIN else ''}taleb-bank{'.min' if MIN else ''}.js"></script><script src="/js/{'min/' if MIN else ''}ikhtabir-bank{'.min' if MIN else ''}.js"></script><script src="/js/{'min/' if MIN else ''}sahra-beta{'.min' if MIN else ''}.js"></script><script src="/js/{'min/' if MIN else ''}sahra{'.min' if MIN else ''}.js"></script></body></html>"""

    def api(self, method, path, body):
        if path == "/content": return 200, self.content
        if path == "/rooms" and method == "POST" and getattr(self, "busy_left", 0) > 0:
            self.busy_left -= 1
            return 503, {"message": "busy", "retry_after": 30}
        if path == "/rooms" and method == "POST":
            code = "".join(random.choice("ABCDEFGHJKLMNPQRSTUVWXYZ") for _ in range(4)); tok = secrets.token_hex(8)
            self.rooms[code] = tok; return 201, {"code": code, "host_token": tok}
        if path == "/rooms/auth" and body["channel_name"].startswith("private-p."):
            _, code, owner = body["channel_name"].split(".")
            if code not in self.rooms: return 404, {"message": "room_not_found"}
            uid = hashlib.sha256((code + "|" + body["sk"]).encode()).hexdigest()[:16]
            if body.get("host_token") != self.rooms[code] and uid != owner: return 403, {"message": "forbidden"}
            self.lines = getattr(self, "lines", 0) + 1
            return 200, {"auth": "k:x"}
        if path == "/rooms/auth":
            code = body["channel_name"].split(".", 1)[1]
            if code not in self.rooms: return 404, {"message": "room_not_found"}
            host = body.get("host_token") == self.rooms[code]
            assert _re.match(r"^[A-Za-z0-9_-]{20,64}$", body.get("sk") or ""), "bad sk"
            assert len(body.get("ek") or "") == 88, "bad ek"
            uid = hashlib.sha256((code + "|" + body["sk"]).encode()).hexdigest()[:16]
            if not host and uid in getattr(self, "kicked", []): return 403, {"message": "kicked"}
            info = {"role": "host" if host else "player", "name": body.get("name") or "لاعب", "ek": body["ek"]}
            if host: info["vk"] = body["vk"]
            cd = {"user_id": ("h-" if host else "p-") + uid, "user_info": info}
            return 200, {"auth": "k:x", "channel_data": json.dumps(cd)}
        if path.startswith("/rooms/") and path.endswith("/kick"):
            self.kicked = getattr(self, "kicked", []) + [body.get("uid")]; return 200, {"ok": True}
        if path.startswith("/rooms/") and path.endswith("/drawings"):
            did = secrets.token_hex(10); self.drawings[did] = body["strokes"]; return 201, {"id": did}
        if path.startswith("/rooms/") and path.endswith("/avatars"):
            assert "image" not in body and len(body["d"]) > 100
            did = secrets.token_hex(8); self.avatars[did] = body["d"]; return 201, {"id": did}
        if method == "DELETE" and "/avatars/" in path:
            self.avatars.pop(path.rsplit("/", 1)[1], None); return 200, {"ok": True}
        if method == "DELETE" and path.startswith("/rooms/"):
            c = path.split("/")[2]
            if body.get("host_token") != self.rooms.get(c): return 403, {}
            self.rooms.pop(c, None); self.avatars.clear(); self.deleted = getattr(self, "deleted", []) + [c]; return 200, {"ok": True}
        if path.endswith("/alive"):
            c = path.split("/")[2]
            return (200, {"ok": True}) if self.rooms.get(c) == body.get("host_token") else (404, {})
        if path == "/errors":
            self.reports = getattr(self, "reports", []) + [body]; return 202, {"ok": True}
        if path.startswith("/drawings/"):
            did = path.rsplit("/", 1)[1]
            return (200, {"strokes": self.drawings[did]}) if did in self.drawings else (404, {})
        if path.startswith("/rooms/"):
            return (200, {"code": path.split("/")[2]}) if path.split("/")[2] in self.rooms else (404, {})
        return 404, {}

    async def route(self, r):
        u = r.request.url; path = u.split("sahra.test", 1)[1].split("?")[0]
        if path.startswith("/api/avatars/"):
            d = self.avatars.get(path.rsplit("/", 1)[1], "")
            return await r.fulfill(status=200 if d else 404, content_type="application/octet-stream", body=base64.b64decode(d) if d else b"")
        if path.startswith("/api/"):
            body = json.loads(r.request.post_data) if r.request.post_data else {}
            st, js = self.api(r.request.method, path[4:], body)
            return await r.fulfill(status=st, content_type="application/json", body=json.dumps(js, ensure_ascii=False))
        if path in ("/", "/index.html"):
            return await r.fulfill(status=200, content_type="text/html", body=self.page_html(), headers={"Content-Security-Policy": CSP})
        f = PUB / path.lstrip("/")
        # like the Laravel route: private/media is served only in the private edition (and every request for it is logged)
        if not f.is_file() and path.split("/")[1:2] and path.split("/")[1] in ("audio", "video", "img"):
            pf = PRIV / path.lstrip("/")
            if pf.is_file() and pf.resolve().is_relative_to(PRIV.resolve()):
                self.private_hits.append(path)
                if self.edition == "private":
                    f = pf
        if f.is_file():
            ct = {".css": "text/css", ".js": "application/javascript", ".mp3": "audio/mpeg", ".svg": "image/svg+xml",
                  ".png": "image/png", ".woff2": "font/woff2", ".gif": "image/gif", ".webp": "image/webp", ".mp4": "video/mp4", ".jpg": "image/jpeg"}.get(f.suffix, "application/octet-stream")
            return await r.fulfill(status=200, content_type=ct, body=f.read_bytes())
        return await r.fulfill(status=404, body=b"")

    async def __aenter__(self):
        self.pw = await async_playwright().start()
        self.browser = await self.pw.chromium.launch(executable_path=CHROME, args=["--autoplay-policy=no-user-gesture-required"])
        self.ctx = await self.browser.new_context()
        await self.ctx.route("https://sahra.test/**", self.route)
        await self.ctx.route(lambda u: not u.startswith("https://sahra.test"), lambda r: r.abort())
        self.host = await self.page(*HOSTSIZE, "host")
        await self.host.click("#hostBtn"); await self.host.wait_for_selector(".code", timeout=10000)
        self.code = (await self.host.inner_text(".code")).strip()
        self.phones = []
        for nm in self.names:
            ph = await self.page(390, 844, nm)
            await ph.fill("#nickIn", nm); await ph.fill("#codeIn", self.code); await ph.click("#joinBtn"); self.phones.append(ph)
        await asyncio.sleep(2.5)
        return self

    async def __aexit__(self, *a):
        await self.browser.close(); await self.pw.stop()

    async def page(self, w, h, name):
        pg = await self.ctx.new_page(); await pg.set_viewport_size({"width": w, "height": h})
        pg.on("pageerror", lambda e: self.errors.append(f"{name}: {e}"))
        pg.on("console", lambda m: m.type == "error" and "404" not in m.text and self.errors.append(f"{name} console: {m.text}"))
        await pg.goto("https://sahra.test/"); await pg.wait_for_selector("#hostBtn"); return pg

    async def H(self, expr):
        return await self.host.evaluate(f"(()=>{{const H=window.__H;return {expr}}})()")

    async def pick(self, game, opts=None):
        if opts: await self.host.evaluate(f"window.__H.opts[{json.dumps(game)}]={json.dumps(opts)}")
        await self.host.evaluate(f"document.querySelector('#shelf [data-g={game}]').click()")
        await asyncio.sleep(.6); await self.host.click("#playSel"); await asyncio.sleep(.8)

    async def start(self):
        await self.host.click("#startBtn"); await asyncio.sleep(1)

    async def shot(self, name, phone=None):
        await self.host.screenshot(path=str(self.out / f"{name}.png"))
        if phone is not None: await self.phones[phone].screenshot(path=str(self.out / f"{name}_phone.png"))

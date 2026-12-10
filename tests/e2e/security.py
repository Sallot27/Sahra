"""Security checks: secrets never travel in clear, forged host messages are ignored, selfies are encrypted,
leaving deletes the picture and ending the evening deletes the room."""
import asyncio, json, os, sys
sys.path.insert(0, os.path.dirname(__file__))
from harness import Harness

async def spy(h, pg):
    await pg.evaluate("""c=>{window.__raw=[];const b=new BroadcastChannel("mock:presence-room."+c);b.onmessage=e=>window.__raw.push(JSON.stringify(e.data))}""", h.code)

async def raw(pg): return "\n".join(await pg.evaluate("window.__raw"))

async def main():
    out = {}
    async with Harness(players=["أحمد", "نورة", "سلطان", "ريم"], out="/tmp/sahra-shots/security") as h:
        # a selfie for نورة (the harness joins by name; give her a picture first, then reload to pick it up)
        ph = h.phones[1]
        await ph.evaluate("""()=>{const c=document.createElement('canvas');c.width=c.height=160;const x=c.getContext('2d');
          for(let i=0;i<40;i++){x.fillStyle=`hsl(${i*9},80%,50%)`;x.fillRect(Math.random()*160,Math.random()*160,40,40)}
          sessionStorage.setItem('sahra_selfie',c.toDataURL('image/jpeg',.8));const s=JSON.parse(localStorage.getItem('fabraka')||'{}');s.av='s';localStorage.setItem('fabraka',JSON.stringify(s))}""")
        await ph.reload(); await ph.wait_for_selector("#joinBtn"); await ph.fill("#codeIn", h.code); await ph.click("#joinBtn")
        await spy(h, h.phones[3])
        await asyncio.sleep(5)
        out["avatars_stored"] = len(h.avatars)
        stored = list(h.avatars.values())[0] if h.avatars else ""
        out["avatar_is_ciphertext"] = bool(stored) and not stored.startswith("/9j") and "data:image" not in stored
        out["host_shows_selfie"] = await h.host.evaluate("!!document.querySelector('img.avimg[src^=\"blob:\"]')")

        # برا السالفة: the word and the outsider must never be readable on the wire
        await h.pick("sawalif"); await h.start()
        for _ in range(60):
            if await h.H("H.ph") == "ask": break
            try: await h.host.click("#skipBtn", timeout=300)
            except Exception: pass
            await asyncio.sleep(.7)
        await asyncio.sleep(2)
        word, outsider = await h.H("H.g.word"), await h.H("H.g.out")
        wire = await raw(h.phones[3])
        out["sawalif_word_on_wire"] = word in wire
        out["sawalif_out_on_wire"] = ('"out":"%s"' % outsider) in wire
        shown = []
        for i, p in enumerate(h.phones):
            t = await p.inner_text("#root"); shown.append(("برا السالفة" in t, word in t))
        out["sawalif_phones"] = shown

        # a forged big-screen message (no valid signature) is ignored by the phones
        await h.phones[3].evaluate("""c=>{const b=new BroadcastChannel("mock:presence-room."+c);
          b.postMessage({t:"ev",ev:"client-host",from:"h-fake",data:{p:{role:"host",code:c,game:null,ph:"menu",k:999,order:[],nm:{},sq:Date.now()*10+1e9},x:{},s:"AAAA"}})}""", h.code)
        await asyncio.sleep(1.5)
        out["forged_ignored"] = all([await p.evaluate("!document.body.innerText.includes('أنت المضيف: اختر اللعبة')") for p in h.phones[:1]]) and (await h.phones[0].inner_text("#root")).count("السالفة") > 0

        # each phone talks to the big screen on its own line (not to every phone in the room)
        out["private_lines"] = getattr(h, "lines", 0)

        # a phone flooding the room is removed by the big screen, and the server is told to cut it off
        sk = await h.phones[3].evaluate("sessionStorage.getItem('sahra_sk')")
        import hashlib
        fid = "p-" + hashlib.sha256((h.code + "|" + sk).encode()).hexdigest()[:16]
        # junk thrown into the room's channel (anyone with the code can) is ignored once the phone's line is open
        await h.phones[3].evaluate("""([c,id])=>{const b=new BroadcastChannel("mock:presence-room."+c);
          for(let i=0;i<150;i++)b.postMessage({t:"ev",ev:"client-p",from:id,data:{from:id,c:"x".repeat(200)}})}""", [h.code, fid])
        await asyncio.sleep(1)
        out["room_channel_junk_ignored"] = fid not in (await h.H("H.kicked") or [])
        # flooding on its own line gets the phone removed
        await h.phones[3].evaluate("""([c,id])=>{const b=new BroadcastChannel("mock:private-p."+c+"."+id.slice(2));
          for(let i=0;i<150;i++)b.postMessage({t:"ev",ev:"client-p",from:id,data:{from:id,c:"x".repeat(200)}})}""", [h.code, fid])
        for _ in range(20):
            if fid in (await h.H("H.kicked") or []): break
            await asyncio.sleep(.5)
        out["flooder_kicked_on_screen"] = fid in (await h.H("H.kicked") or [])
        out["flooder_kicked_on_server"] = fid[2:] in getattr(h, "kicked", [])
        out["game_still_running"] = (await h.H("H.ph")) not in (None, "menu")

        # leaving deletes the picture
        before = len(h.avatars)
        b = await h.phones[1].query_selector("[data-leave]"); await b.click(); await asyncio.sleep(.3); await b.click(); await asyncio.sleep(1.5)
        out["leave_deleted_picture"] = (before, len(h.avatars))
        out["leave_wiped_selfie"] = await h.phones[1].evaluate("sessionStorage.getItem('sahra_selfie')===null")

        # ending the evening deletes the room and tells the phones
        await h.host.evaluate("document.getElementById('endBtn').click()"); await asyncio.sleep(.3)
        await h.host.evaluate("document.getElementById('endBtn').click()"); await asyncio.sleep(3)
        out["room_deleted"] = getattr(h, "deleted", [])
        out["phone_end_screen"] = "انتهت السهرة" in await h.phones[0].inner_text("#root")
        out["errors"] = [e for e in h.errors if "404" not in e][:6]
        out["reports"] = getattr(h, "reports", [])[:3]
    print(json.dumps(out, ensure_ascii=False, indent=1))
    ok = (out["avatar_is_ciphertext"] and out["host_shows_selfie"] and not out["sawalif_word_on_wire"] and not out["sawalif_out_on_wire"]
          and out["forged_ignored"] and out["leave_deleted_picture"][1] == 0 and out["leave_wiped_selfie"] and out["room_deleted"]
          and out["phone_end_screen"] and not out["errors"] and out["private_lines"] >= 8
          and out["room_channel_junk_ignored"] and out["flooder_kicked_on_screen"] and out["flooder_kicked_on_server"] and out["game_still_running"])
    if not ok:
        bad = [k for k, v in out.items() if v in (False, [], 0) or (k == "leave_deleted_picture" and v[1] != 0) or (k == "errors" and v)]
        print("::error::security check failed: " + json.dumps({k: out[k] for k in bad}, ensure_ascii=False)[:900])
        sys.exit(1)

asyncio.run(main())

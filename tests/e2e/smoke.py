"""Plays every game for a while with simulated phones: each must start, move through several steps and
throw no errors.   python tests/e2e/smoke.py [game ...]   (SMOKE_EDITION=commercial for the public edition)"""
import asyncio, json, os, random, sys
sys.path.insert(0, os.path.dirname(__file__))
from harness import Harness

WORDS = ["قطوة", "موز", "سيارة", "بحر", "ضحكة", "كرة", "ابوي", "مطر", "قهوة", "نجمة"]
GAMES = ["fabraka", "arsimha", "sawalif", "maksoora", "muhami", "qissa", "sahkidb", "emoji", "latidhak", "insan",
         "lisan", "huroof", "mumathil", "shakli", "ikhtabir", "mafia", "chase", "taleb", "wheel", "pointless", "pics"]
PLAYERS = {"mafia": 5, "mumathil": 4, "pointless": 3}

async def tap(p):
    try:
        for i in await p.query_selector_all("#root input[type=text]:not([disabled]), #root textarea:not([disabled])"):
            if await i.is_visible() and not await i.input_value(): await i.fill(random.choice(WORDS), timeout=800)
        bs = [b for b in await p.query_selector_all("#root button:not([disabled])") if await b.is_visible()]
        bs = [b for b in bs if not await b.get_attribute("data-leave") and (await b.get_attribute("id")) != "rj"]
        if bs and random.random() < .7: await random.choice(bs).click(timeout=800)
    except Exception: pass

async def run(game, secs):
    names = ["أحمد", "نورة", "سلطان", "ريم", "فهد"][:PLAYERS.get(game, 4)]
    ed = os.environ.get("SMOKE_EDITION", "private")
    async with Harness(players=names, edition=ed, out=f"/tmp/sahra-shots/smoke/{ed}/{game}") as h:
        await h.pick(game); await h.start()
        seen, t0, stuck, last = [], asyncio.get_event_loop().time(), 0, None
        while asyncio.get_event_loop().time() - t0 < secs:
            ph = await h.H("H.ph")
            if ph != last: last = ph; stuck = 0; seen.append(ph) if ph not in seen else None
            if ph == "end": break
            await asyncio.gather(*[tap(p) for p in h.phones]); stuck += 1
            if stuck > 6:
                try: await h.host.click("#skipBtn", timeout=400)
                except Exception: pass
            await asyncio.sleep(.6)
        errs = [e for e in h.errors if "ERR_FAILED" not in e and "404" not in e]
        # every phone must be following the big screen (a phone stuck "waiting" means its messages were dropped)
        stuck_ph = [i for i, p in enumerate(h.phones) if "بانتظار الشاشة الكبيرة" in await p.inner_text("#root")]
        if stuck_ph: errs.append(f"phones not receiving the big screen: {stuck_ph}")
        # the public edition must not even ask for a private-edition file (music, show clips, films, memes, host voice)
        if ed == "commercial" and h.private_hits: errs.append(f"asked for private files: {sorted(set(h.private_hits))[:6]}")
        # WebSocket messages (each delivery counts against the plan's daily allowance)
        pages = [h.host] + h.phones
        sent = sum([await p.evaluate("window.__sent||0") for p in pages]); recv = sum([await p.evaluate("window.__recv||0") for p in pages])
        mins = max(.1, (asyncio.get_event_loop().time() - t0) / 60)
        return {"game": game, "steps": seen, "errors": errs[:5], "ws": {"sent": sent, "delivered": recv, "per_min": round((sent + recv) / mins)}}

async def main():
    games = sys.argv[1:] or GAMES; secs = int(os.environ.get("SMOKE_SECS", "45")); bad = 0
    for g in games:
        try: r = await asyncio.wait_for(run(g, secs), secs + 60)
        except Exception as e: r = {"game": g, "crash": repr(e)[:300]}
        ok = not r.get("crash") and not r["errors"] and len(r["steps"]) >= 2
        bad += not ok; print(("✓ " if ok else "✗ ") + json.dumps(r, ensure_ascii=False), flush=True)
    sys.exit(1 if bad else 0)

if __name__ == "__main__":
    asyncio.run(main())

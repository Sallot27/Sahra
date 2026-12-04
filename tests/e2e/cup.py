import asyncio,sys,json
import os; sys.path.insert(0,os.path.dirname(__file__))
from harness import Harness
from smoke import tap
async def main():
    async with Harness(players=["أحمد","نورة","سلطان","ريم","فهد","دانة"],out="/tmp/sahra-shots/cup") as h:
        await h.pick("huroof",{"mode":"cup","prep":"20","rest":"0"}); await h.shot("00_lobby")
        await h.start(); await asyncio.sleep(2); await h.shot("01_cup",0)
        for i in range(6): await h.phones[i].screenshot(path=f"/tmp/sahra-shots/cup/ph{i}.png") if i in (0,5) else None
        seen=[];last=None;t0=asyncio.get_event_loop().time()
        while asyncio.get_event_loop().time()-t0<150:
            ph=await h.H("H.ph")
            if ph!=last:
                last=ph;seen.append(ph);print(ph,flush=True)
                if ph in("hrest","hchamp","end"): await asyncio.sleep(1); await h.shot(f"{len(seen):02d}_{ph}",0)
            if ph=="end":break
            # speed: end boards fast
            if ph in ("hpick","hq","hcat","hres","hswap"):
                await asyncio.sleep(1.5); await h.shot(f"{len(seen):02d}_match",5)
                await h.host.evaluate("(()=>{const H=window.__H;H.g.wins[Math.random()<.5?0:1]=2;window.__G.huroof.cupAfterBoard()})()")
            await asyncio.gather(*[tap(p) for p in h.phones])
            try: await h.host.click("#skipBtn",timeout=200)
            except Exception: pass
            await asyncio.sleep(.4)
        cup=await h.H("H.g.cup&&{res:H.g.cup.res,champ:H.g.cup.champ,stage:H.g.cup.stage,teams:H.g.cup.teams.length}")
        assert cup and cup["champ"] is not None and "end" in seen and not h.errors, (cup, h.errors)
        print(json.dumps({"phases":[p for i,p in enumerate(seen) if p!=(seen[i-1] if i else None)][:60],"cup":cup,"errors":h.errors[:4]},ensure_ascii=False))
asyncio.run(main())

"""
A busy night: the server says it is full when the big screen opens an evening. The screen must wait in line
(سولي says so and counts down), try again by itself, and open the evening once there is room.
  python tests/e2e/busy_line.py
"""
import asyncio, json, sys

from harness import Harness


async def main():
    async with Harness(players=[], out="/tmp/queue/") as h:
        h.busy_left = 1
        ctx = h.ctx
        p = await ctx.new_page()
        errs = []
        p.on("pageerror", lambda e: errs.append(str(e)))
        await p.goto("https://sahra.test/")
        await p.wait_for_selector("#hostBtn")
        await p.click("#hostBtn")
        await p.wait_for_selector("#queueOv", timeout=8000)
        said = await p.inner_text("#queueOv")
        await p.wait_for_selector(".code", timeout=20000)
        out = {"waited_in_line": "زحمة" in said, "countdown": "نحاول" in said, "opened_after": bool(await p.query_selector(".code")),
               "line_gone": not await p.query_selector("#queueOv"), "errors": errs}
        print(json.dumps(out, ensure_ascii=False))
        if not all(v for k, v in out.items() if k != "errors") or errs:
            print("::error::queue test failed: " + json.dumps(out, ensure_ascii=False))
            sys.exit(1)


if __name__ == "__main__":
    asyncio.run(main())

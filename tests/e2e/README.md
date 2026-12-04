# Browser tests

`harness.py` serves `public/`, fakes the Laravel API and the WebSocket server inside the browser, and opens
a big screen plus several phones in headless Chromium, so whole games can be played without a server.

    pip install playwright && playwright install chromium
    python tests/e2e/smoke.py            # every game for 45 s each (SMOKE_SECS=…)
    python tests/e2e/smoke.py mafia xo   # some games
    python tests/e2e/security.py         # encryption, signatures, selfies and room deletion

Set `MIN=1` to test the minified scripts in `public/js/min/`. Screenshots go to /tmp/sahra-shots.

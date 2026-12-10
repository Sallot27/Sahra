"""Turns the JSON files of one load-test run into a short summary (JSON).   python summarize.py runs/<label>-<id>"""
import collections, glob, json, os, statistics, sys


def pct(a, p):
    if not a:
        return None
    a = sorted(a)
    return a[min(len(a) - 1, int(round(p / 100 * (len(a) - 1))))]


def summarize(d):
    houses = [json.load(open(f)) for f in sorted(glob.glob(os.path.join(d, "house*.json")))]
    att = json.load(open(os.path.join(d, "attack.json"))) if os.path.exists(os.path.join(d, "attack.json")) else {}
    out = {"run": os.path.basename(d), "houses": len(houses)}
    http = [h for x in houses for h in x["http"]]
    by = collections.defaultdict(list)
    for h in http:
        by[h["what"]].append(h)
    out["http"] = {k: {"n": len(v), "ok": sum(1 for h in v if 200 <= h["status"] < 300), "codes": dict(collections.Counter(h["status"] for h in v)),
                       "p50": pct([h["ms"] for h in v], 50), "p95": pct([h["ms"] for h in v], 95)} for k, v in by.items()}
    ws = [w for x in houses for w in x["ws"]]
    conn = [w for w in ws if w["kind"] == "connect"]
    out["ws_connect"] = {"tried": len(conn), "ok": sum(w["ok"] for w in conn),
                         "refused_full": sum(1 for w in conn if not w["ok"] and "4004" in (w.get("err") or "")),
                         "p50": pct([w["ms"] for w in conn if w["ok"]], 50), "p95": pct([w["ms"] for w in conn if w["ok"]], 95)}
    sub = [w for w in ws if w["kind"] == "subscribe"]
    out["ws_subscribe"] = {c: {"tried": sum(1 for w in sub if w["channel"] == c), "ok": sum(1 for w in sub if w["channel"] == c and w["ok"]),
                               "p50": pct([w["ms"] for w in sub if w["channel"] == c and w["ok"]], 50)} for c in sorted({w["channel"] for w in sub})}
    lat = [l for x in houses for l in x["lat"]]
    out["delivery_ms"] = {"n": len(lat), "p50": pct(lat, 50), "p95": pct(lat, 95), "p99": pct(lat, 99), "max": max(lat) if lat else None}
    # what each phone received: from the big screen vs other phones' chatter
    per_phone = [p for x in houses if x.get("recv") for p in x["recv"]["players"]]
    out["per_phone_received"] = {"phones": len(per_phone),
                                 "from_screen": round(statistics.mean([p.get("client-host", 0) for p in per_phone]), 1) if per_phone else None,
                                 "from_other_phones": round(statistics.mean([p.get("client-p", 0) for p in per_phone]), 1) if per_phone else None}
    out["joined"] = [x.get("joined") for x in houses]
    out["private_lines"] = [x.get("private_lines") for x in houses]
    fl = [x for x in houses if x.get("flood")]
    if fl:
        f = fl[0]
        fd = f["flood"]
        out["flood"] = {"sent": fd["sent"], "kicked_after_s": round(fd["kicked_at"] - f["flood_start"], 2) if fd.get("kicked_at") else None,
                        "cut_off_after_kick_s": round(fd["closed_at"] - fd["kicked_at"], 2) if fd.get("closed_at") and fd.get("kicked_at") else None,
                        "closed": fd.get("closed"), "errors": fd.get("errors")}
    if att:
        g = [h["status"] for h in att["http"] if h["what"] == "guess"]
        out["attack"] = {
            "xff_spoof_statuses": att.get("xff"),
            "guess": {"tries": len(g), "404": g.count(404), "429": g.count(429), "first_429_at": g.index(429) + 1 if 429 in g else None},
            "create": dict(collections.Counter(h["status"] for h in att["http"] if h["what"] == "create")),
            "same_device_auth": dict(collections.Counter(h["status"] for h in att["http"] if h["what"] == "auth")),
            "health": att.get("health"), "seen_ip": att.get("seen_ip"),
        }
    return out


if __name__ == "__main__":
    print(json.dumps(summarize(sys.argv[1]), ensure_ascii=False, indent=1))

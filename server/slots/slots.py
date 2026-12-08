#!/usr/bin/env python3
"""Stage 7B: expert's secret iCal feeds -> signed, times-only file of free visit and consultation starts
(out/slots-<id>.json).
Run by run.sh as `python -I slots.py`. Nothing printed here may hold a URL, a message or a traceback."""
import contextlib
import datetime as dt
import hashlib
import hmac
import json
import logging
import os
import re
import signal
import sys
import unicodedata
import urllib.request
import warnings
from pathlib import Path
from zoneinfo import ZoneInfo

import holidays
import icalendar
import recurring_ical_events
from astral import Observer
from astral.sun import sun

RIGA = ZoneInfo("Europe/Riga")
UTC = dt.timezone.utc
DAYS = ("mon", "tue", "wed", "thu", "fri", "sat", "sun")
SCHEME = "https://"            # tests switch to http:// for a local server
TIMEOUT = 10
MAX_BODY = 5 * 1024 * 1024
MAX_INSTANCES = 5000
URL_BUDGET = 30                # seconds of wall clock per URL: fetch + parse + expansion
MAX_CACHE_AGE = 7200           # = slots_max_age in the hosting config.php
STRIKES_FAIL = 3
SUNSET_MARGIN = dt.timedelta(minutes=30)
CONSULT_TYPES = ("phone", "video", "onsite", "full")
CALL_GAP = 5                   # minutes around a "Zvans" event when no phone type says otherwise
MAX_OUT = 200 * 1024           # the PHP reader refuses 256 KB: drop consultations before visits are lost
phase = "parse"


def log(msg):
    print(f"== {dt.datetime.now():%F %T} {msg}", flush=True)


def iso(t):
    return t.astimezone(UTC).strftime("%Y-%m-%dT%H:%M:%SZ")


def write_atomic(path, data):
    tmp = path.with_name(path.name + ".tmp")
    with open(os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600), "wb") as f:
        f.write(data)
    os.replace(tmp, path)


def read_json(path):
    try:
        return json.loads(path.read_bytes())
    except (OSError, ValueError):
        return None


# ---------- config

def is_int(v, lo, hi):
    return type(v) is int and lo <= v <= hi


def is_num(v, lo, hi):
    return type(v) in (int, float) and lo <= v <= hi


def minutes_of(s):
    m = re.fullmatch(r"([01]\d|2[0-3]):([0-5]\d)", s) if isinstance(s, str) else None
    return int(m[1]) * 60 + int(m[2]) if m else None


def config_error(e):
    """Name of the first bad field, or None. Fills the defaults. Never returns a value from the file."""
    e.setdefault("daylightOnly", True)
    e.setdefault("workOnHolidays", False)
    e.setdefault("gridHours", [8, 10, 12, 14, 16])
    urls = e.get("icalUrls")
    if not isinstance(urls, list) or not 1 <= len(urls) <= 3:
        return "icalUrls invalid"
    for i, u in enumerate(urls, 1):
        if not isinstance(u, str) or not u.startswith(SCHEME) or len(u) > 500:
            return f"icalUrls url#{i} invalid (https only, max 500 chars)"
    for key, lo, hi in (("noticeHours", 0, 168), ("visitMinutes", 15, 480), ("bufferMinutes", 0, 120), ("horizonDays", 1, 60)):
        if not is_int(e.get(key), lo, hi):
            return f"{key} invalid"
    for key in ("daylightOnly", "workOnHolidays"):
        if type(e[key]) is not bool:
            return f"{key} invalid"
    if not isinstance(e["gridHours"], list) or not all(is_int(h, 0, 23) for h in e["gridHours"]):
        return "gridHours invalid"
    base = e.get("base")
    if e["daylightOnly"] and not (isinstance(base, dict) and is_num(base.get("lat"), -65, 65) and is_num(base.get("lon"), -180, 180)):
        return "base invalid"
    return hours_error(e.get("hours"))


def hours_error(hours):
    if not isinstance(hours, dict) or set(hours) - set(DAYS):
        return "hours invalid"
    for day, intervals in hours.items():
        last = 0
        if not isinstance(intervals, list):
            return f"hours.{day} invalid"
        for iv in intervals:
            a, b = (minutes_of(iv[0]), minutes_of(iv[1])) if isinstance(iv, list) and len(iv) == 2 else (None, None)
            if a is None or b is None or not last <= a < b:
                return f"hours.{day} invalid"
            last = b
    return None


def consult_kinds(e):
    """(visit kind, {type: kind}, bad names). A kind is what candidates() reads; a bad type never stops visits."""
    wanted = e.get("consults", {})
    if not isinstance(wanted, dict):
        wanted, bad = {}, ["consults"]
    else:
        bad = ["consults: unknown type"] if set(wanted) - set(CONSULT_TYPES) else []
    kinds = {}
    for name in CONSULT_TYPES:
        if name not in wanted:
            continue
        c = wanted[name]
        hours = c.get("hours", e["hours"]) if isinstance(c, dict) else None
        notice = c.get("noticeMinutes", e["noticeHours"] * 60) if isinstance(c, dict) else None
        if hours is None or not (is_int(c.get("minutes"), 15, 480) and is_int(c.get("bufferMinutes"), 0, 120)
                                 and is_int(notice, 0, 10080)) or hours_error(hours):
            bad.append(f"consults.{name}")
            continue
        kinds[name] = {**e, "visitMinutes": c["minutes"], "bufferMinutes": c["bufferMinutes"], "hours": hours,
                       "daylightOnly": False, "gridHours": list(range(24)), "noticeMinutes": notice}
    phone = kinds.get("phone")
    gap = phone["bufferMinutes"] if phone else CALL_GAP
    if phone:
        phone["stepMinutes"] = phone["visitMinutes"] + gap      # back to back: 08:00, 08:25, 08:50
    for kind in kinds.values():
        kind["callGap"] = gap
    return {**e, "callGap": gap}, kinds, bad


# ---------- feed

class HttpsOnly(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        if not newurl.startswith(SCHEME):
            raise ValueError("redirect")
        return super().redirect_request(req, fp, code, msg, headers, newurl)


class TooBig(Exception):
    pass


class TooManyInstances(Exception):
    pass


class URLTimeout(BaseException):   # BaseException: no library `except Exception` can swallow it
    pass


@contextlib.contextmanager
def time_limit(seconds):
    """TIMEOUT is per socket read and MAX_INSTANCES counts only yielded events; this bounds the whole URL."""
    if not hasattr(signal, "SIGALRM"):   # Windows: tests only
        yield
        return

    def ring(*_):
        raise URLTimeout

    old = signal.signal(signal.SIGALRM, ring)
    signal.setitimer(signal.ITIMER_REAL, seconds)
    try:
        yield
    finally:
        signal.setitimer(signal.ITIMER_REAL, 0)
        signal.signal(signal.SIGALRM, old)


def fetch(url):
    if not url.startswith(SCHEME):
        raise ValueError("scheme")
    with urllib.request.build_opener(HttpsOnly).open(url, timeout=TIMEOUT) as r:   # no compression asked for
        body = r.read(MAX_BODY + 1)
    if len(body) > MAX_BODY:
        raise TooBig
    return body


def to_utc(t):
    """date = local midnight, floating datetime = Europe/Riga."""
    if not isinstance(t, dt.datetime):
        t = dt.datetime(t.year, t.month, t.day)
    return (t if t.tzinfo else t.replace(tzinfo=RIGA)).astimezone(UTC)


def one_typo(a, b):
    """Equal, or one letter changed, missing, added or swapped with its neighbour."""
    i = next((i for i, (x, y) in enumerate(zip(a, b)) if x != y), min(len(a), len(b)))
    return (a[i + 1:] == b[i + 1:] or a[i:] == b[i + 1:] or a[i + 1:] == b[i:]
            or (a[i + 2:] == b[i + 2:] and a[i:i + 2] == b[i:i + 2][::-1])) and abs(len(a) - len(b)) <= 1


def like(word, key):
    """word is key with any ending and one typo, or key with up to two letters left out."""
    if any(one_typo(word[:n], key) for n in (len(key) - 1, len(key), len(key) + 1)):
        return True
    rest = iter(key)
    return len(word) >= len(key) - 2 and all(c in rest for c in word)


def away_title(title):
    """All-day title that means the expert is away: starts with "!" or says aizņemts / atvaļinājums / slims.
    The title is only looked at here; it is never stored or logged."""
    if title.lstrip().startswith("!"):
        return True
    plain = "".join(c for c in unicodedata.normalize("NFKD", title.casefold()) if not unicodedata.combining(c))
    # both readings: punctuation inside a word ("aiz.ņemts") and between words ("Spānija/aizņemts")
    words = ["".join(c for c in w if c.isalpha()) for w in plain.split()] + re.findall(r"[a-z]+", plain)
    return any(any(like(w, k) for k in ("aiznemt", "aiznemts", "atvalinaj", "atvalinajums"))
               or w.startswith("slim") or (len(w) > 3 and one_typo(w, "slims")) for w in words)


def parse(body, start, end):
    """Busy [from, to) epoch pairs of the instances between start and end; a phone call is [from, to, 1]."""
    if not body.rstrip().endswith(b"END:VCALENDAR"):    # truncated or not a calendar
        raise ValueError("incomplete")
    cal = icalendar.Calendar.from_ical(body)
    for ev in cal.walk("VEVENT"):
        # Sub-hourly rules make the library loop for minutes before it yields anything: refuse them up front.
        rules = ev.get("RRULE", [])
        for rule in rules if isinstance(rules, list) else [rules]:
            if {str(f).upper() for f in rule.get("FREQ", [])} & {"SECONDLY", "MINUTELY"}:
                raise TooManyInstances
    busy = []
    last = end + dt.timedelta(days=1)   # slack: the library orders floating and all-day events a few hours differently
    for n, ev in enumerate(recurring_ical_events.of(cal).after(start), 1):
        if n >= MAX_INSTANCES:
            raise TooManyInstances
        first = ev["DTSTART"].dt
        s = to_utc(first)
        if s >= last:
            break
        free = str(ev.get("TRANSP", "")).upper() == "TRANSPARENT"
        if free and not isinstance(first, dt.datetime):   # Google's all-day default is "free": the title decides
            free = not away_title(str(ev.get("SUMMARY", "")))
        if free or str(ev.get("STATUS", "")).upper() == "CANCELLED":
            continue
        until = ev["DTEND"].dt if "DTEND" in ev else ev.end
        if not isinstance(first, dt.datetime) and until <= first:
            until = first + dt.timedelta(days=1)
        call = isinstance(first, dt.datetime) and str(ev.get("SUMMARY", "")).strip().casefold().startswith("zvans")
        busy.append([int(s.timestamp()), int(to_utc(until).timestamp())] + [1] * call)
    return busy


def pack(fetched_at, busy):
    """Cache form: plain pairs (older code reads them) plus the positions of the calls."""
    return {"fetchedAt": fetched_at, "busy": [iv[:2] for iv in busy], "calls": [i for i, iv in enumerate(busy) if len(iv) > 2]}


def unpack(cached):
    calls = set(cached.get("calls", []))
    return [cached["busy"][i][:2] + [1] * (i in calls) for i in range(len(cached["busy"]))]


def cache_key(eid, url):
    return f"{eid}-{hashlib.sha256(url.encode()).hexdigest()[:12]}"


def calendar_busy(base, state, expert, n, url, now):
    """(fetchedAt, busy) from the live feed, else from a cache younger than MAX_CACHE_AGE, else None."""
    global phase
    eid = expert["id"]
    key = cache_key(eid, url)
    cache = base / "cache" / f"{key}.json"
    midnight = dt.datetime.combine(now.astimezone(RIGA).date(), dt.time(), RIGA)
    # +2 days: a cache used after midnight still covers the new last day
    end = (midnight + dt.timedelta(days=expert["horizonDays"] + 2)).astimezone(UTC)
    phase = "parse"
    try:
        with time_limit(URL_BUDGET):
            got = parse(fetch(url), now - dt.timedelta(days=1), end)
        error = None
    except (Exception, URLTimeout) as x:
        got, error = None, type(x).__name__
    phase = "write"
    state[key] = state.get(key, 0) + 1 if error else 0
    write_atomic(base / "cache" / "state.json", json.dumps(state).encode())
    if got is not None:
        write_atomic(cache, json.dumps(pack(int(now.timestamp()), got), separators=(",", ":")).encode())
        return int(now.timestamp()), got
    old = read_json(cache)
    age = int(now.timestamp()) - old["fetchedAt"] if old else None
    usable = age is not None and age < MAX_CACHE_AGE
    log(f"{eid} url#{n} FAIL {error} strike {state[key]}, " + (f"cache {age // 60} min" if usable else "no usable cache"))
    return (old["fetchedAt"], unpack(old)) if usable else None


# ---------- slots

def local_utc(day, minutes):
    return dt.datetime.combine(day, dt.time(minutes // 60, minutes % 60), RIGA).astimezone(UTC)


def in_hours(start, end, hours):
    day = start.astimezone(RIGA).date()
    return any(local_utc(day, minutes_of(a)) <= start and end <= local_utc(day, minutes_of(b))
               for a, b in hours.get(DAYS[day.weekday()], []))


def grid_of(kind, day):
    """Fixed start times of a day, minutes after local midnight."""
    step = kind.get("stepMinutes")
    if step:
        return [m for a, b in kind["hours"].get(DAYS[day.weekday()], []) for m in range(minutes_of(a), minutes_of(b), step)]
    return sorted({h * 60 for h in kind["gridHours"]})


def gap_of(kind, iv):
    """Seconds kept free around a busy interval. Around a call only the call gap: the drive may overlap it."""
    return (kind.get("callGap", CALL_GAP) if len(iv) > 2 else kind["bufferMinutes"]) * 60


def notice_of(kind):
    """Minutes; a consultation kind may set its own, visits use noticeHours."""
    return kind.get("noticeMinutes", kind["noticeHours"] * 60)


def candidates(expert, busy, now):
    """expert = the visit settings or one consultation kind (consult_kinds)."""
    visit = dt.timedelta(minutes=expert["visitMinutes"])
    earliest = now + dt.timedelta(minutes=notice_of(expert))
    free_days = holidays.country_holidays("LV")
    today = now.astimezone(RIGA).date()
    starts = []
    for i in range(expert["horizonDays"]):
        day = today + dt.timedelta(days=i)
        if not expert["workOnHolidays"] and day in free_days:
            continue
        light = None
        if expert["daylightOnly"]:
            light = sun(Observer(expert["base"]["lat"], expert["base"]["lon"]), date=day, tzinfo=RIGA)

        def fits(start):
            end = start + visit
            if not in_hours(start, end, expert["hours"]) or start < earliest:
                return False
            if light and not (start >= light["sunrise"] and end <= light["sunset"] - SUNSET_MARGIN):
                return False
            return not any(iv[0] < end.timestamp() + gap_of(expert, iv) and iv[1] > start.timestamp() - gap_of(expert, iv)
                           for iv in busy)

        grid = [local_utc(day, m) for m in grid_of(expert, day)]
        picked = {s for s in grid if fits(s)}
        for iv in busy:     # also offer "right after an event" (11:05) where the fixed start before it is not free
            after = dt.datetime.fromtimestamp((iv[1] + gap_of(expert, iv) + 299) // 300 * 300, UTC)
            if after.astimezone(RIGA).date() != day:
                continue
            before = max((g for g in grid if g <= after), default=None)
            if before not in picked and fits(after):
                picked.add(after)
        starts += sorted(picked)
    return starts


def sanity(starts, expert):
    """Last check before signing (M17): drop anything outside the day's hours or running into another local date."""
    visit = dt.timedelta(minutes=expert["visitMinutes"])
    keep = []
    for start in starts:
        end = start + visit
        if start.astimezone(RIGA).date() == end.astimezone(RIGA).date() and in_hours(start, end, expert["hours"]):
            keep.append(start)
        else:
            log(f"{expert['id']} sanity: dropped {iso(start)}")
    return keep


def entries(starts, minutes):
    return [{"start": iso(s), "minutes": minutes} for s in sorted(set(starts))]


def signed(key, expert, generated_at, starts, consult=None):
    """consult = {type: (starts, minutes, notice minutes)}; left out of the file when there is none."""
    doc = {
        "version": 1,
        "generatedAt": iso(dt.datetime.fromtimestamp(generated_at, UTC)),
        "expertId": expert["id"],
        "noticeMinutes": expert["noticeHours"] * 60,
        "slots": entries(starts, expert["visitMinutes"]),
    }
    if consult:
        doc["consult"] = {name: entries(c[0], c[1]) for name, c in consult.items()}
        doc["consultNotice"] = {name: c[2] for name, c in consult.items()}
    body = json.dumps(doc, separators=(",", ":"), ensure_ascii=True).encode()
    if consult and len(body) > MAX_OUT:
        log(f"{expert['id']} consult dropped: size")
        return signed(key, expert, generated_at, starts)
    return hmac.new(key, body, hashlib.sha256).hexdigest().encode() + b"\n" + body


# ---------- run

def run(base, now):
    global phase
    phase = "parse"
    experts = json.loads((base / "experts.json").read_bytes())["experts"]
    experts = [e if isinstance(e, dict) else {} for e in experts]
    ids = [e["id"] for e in experts if isinstance(e.get("id"), str)]
    if len(ids) != len(set(ids)):
        log("config: duplicate expert id, nothing written")
        return 1
    key = (base / "slots.key").read_text().strip().encode("ascii")
    if len(key) < 32:
        log("config: slots.key too short, nothing written")
        return 1
    for d in ("cache", "out"):
        (base / d).mkdir(mode=0o700, exist_ok=True)
    state = read_json(base / "cache" / "state.json") or {}
    code = 0
    for i, expert in enumerate(experts, 1):
        eid = expert.get("id")
        if not isinstance(eid, str) or not re.fullmatch(r"[a-z0-9-]{1,32}", eid):
            log(f"config: expert#{i} id invalid")
            code = 1
            continue
        if expert.get("active", True) is not True:
            continue
        error = config_error(expert)
        if error:
            log(f"config: {eid} {error}")
            code = 1
            continue
        got = [calendar_busy(base, state, expert, n, url, now) for n, url in enumerate(expert["icalUrls"], 1)]
        if any(state.get(cache_key(eid, u), 0) >= STRIKES_FAIL for u in expert["icalUrls"]):
            code = 1
        if None in got:
            log(f"{eid} FAIL no output")
            code = 1
            continue
        phase = "slots"
        busy = [iv for _, intervals in got for iv in intervals]
        visit, kinds, bad = consult_kinds(expert)
        for name in bad:
            log(f"config: {eid} {name} invalid")
            code = 1
        starts = sanity(candidates(visit, busy, now), visit)
        consult = {name: (sanity(candidates(k, busy, now), k), k["visitMinutes"], notice_of(k)) for name, k in kinds.items()}
        data = signed(key, expert, min(at for at, _ in got), starts, consult)   # age = the oldest calendar
        phase = "write"
        write_atomic(base / "out" / f"slots-{eid}.json", data)
        log(f"{eid} OK {len(starts)} slots" + "".join(f", {name} {len(c[0])}" for name, c in consult.items()))
    return code


def main(base=Path(__file__).resolve().parent, now=None):
    warnings.simplefilter("ignore")       # library chatter on stderr would page (run.sh) and may quote event text
    logging.disable(logging.CRITICAL)
    try:
        return run(Path(base), now or dt.datetime.now(UTC))
    except BaseException as x:
        log(f"run FAIL phase={phase} {type(x).__name__}")
        return 1


if __name__ == "__main__":
    sys.exit(main())

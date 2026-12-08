"""Tests for slots.py. Linux: venv/bin/python -m unittest -q   (from this folder)."""
import contextlib
import datetime as dt
import hashlib
import hmac
import http.server
import io
import json
import signal
import tempfile
import threading
import time
import unittest
from pathlib import Path
from unittest import mock

import slots

FIX = Path(__file__).parent / "fixtures"
KEY = "0123456789abcdef" * 4          # dummy test key, also used by php/test-pieteikums.sh
URL = "https://calendar.example/ical/private-abc123/basic.ics"
WEEK = {d: [["08:00", "18:00"]] for d in ("mon", "tue", "wed", "thu", "fri")}
ALL = [8, 10, 12, 14, 16]


def at(s):
    """'2027-01-11 09:30' Riga local -> aware UTC."""
    return dt.datetime.fromisoformat(s).replace(tzinfo=slots.RIGA).astimezone(slots.UTC)


def expert(**kw):
    e = {"id": "e1", "icalUrls": [URL], "base": {"lat": 56.95, "lon": 24.10}, "hours": WEEK, "visitMinutes": 90,
         "bufferMinutes": 30, "noticeHours": 0, "horizonDays": 21, "gridHours": ALL, "daylightOnly": False,
         "workOnHolidays": False}
    e.update(kw)
    return e


def ics(*events):
    body = "".join(f"BEGIN:VEVENT\r\nUID:u{i}\r\n{e}\r\nEND:VEVENT\r\n" for i, e in enumerate(events))
    return f"BEGIN:VCALENDAR\r\nVERSION:2.0\r\n{body}END:VCALENDAR\r\n".encode()


def busy(body, now="2027-01-11 00:00", days=30):
    pairs = slots.parse(body, at(now), at(now) + dt.timedelta(days=days))
    return [tuple(dt.datetime.fromtimestamp(t, slots.UTC).strftime("%d %H:%M") for t in p) for p in pairs]


def hours_on(starts, day):
    return [s.astimezone(slots.RIGA).hour for s in starts if str(s.astimezone(slots.RIGA).date()) == day]


def free(now, day, intervals=(), **kw):
    e = expert(**kw)
    return hours_on(slots.sanity(slots.candidates(e, [list(i) for i in intervals], at(now)), e), day)


class Quiet(unittest.TestCase):
    def setUp(self):
        self.out = io.StringIO()
        r = contextlib.redirect_stdout(self.out)
        r.__enter__()
        self.addCleanup(r.__exit__, None, None, None)


class Feed(Quiet):
    def test_recurrence_status_and_all_day(self):
        got = busy((FIX / "feed.ics").read_bytes())
        self.assertEqual(sorted(got), [
            ("11 08:00", "11 09:00"),      # first weekly instance; 18th is EXDATE
            ("12 22:00", "13 22:00"),      # all-day 13th
            ("18 22:00", "20 22:00"),      # 19th-20th, DTEND exclusive
            ("25 12:00", "25 13:00"),      # moved instance
        ])
        e = expert()
        starts = slots.candidates(e, slots.parse((FIX / "feed.ics").read_bytes(), at("2027-01-11 00:00"), at("2027-02-10 00:00")), at("2027-01-11 00:00"))
        self.assertEqual(hours_on(starts, "2027-01-13"), [])
        self.assertEqual(hours_on(starts, "2027-01-20"), [])
        self.assertEqual(hours_on(starts, "2027-01-21"), ALL)       # the day after the last all-day date is free
        self.assertEqual(hours_on(starts, "2027-01-12"), ALL)       # cancelled + transparent block nothing

    def test_free_all_day_blocks_only_by_title_or_busy(self):
        def day(d, title, transp="TRANSPARENT"):
            return f"DTSTART;VALUE=DATE:202701{d}\r\nSUMMARY:{title}\r\nTRANSP:{transp}"
        got = busy(ics(day(13, "! Spānija"), day(15, "Aizņemts"), day(17, "Samaksāt rēķinu"), day(19, "Rēķins", "OPAQUE"),
                       "DTSTART:20270112T080000Z\r\nDURATION:PT1H\r\nSUMMARY:! aizņemts\r\nTRANSP:TRANSPARENT"))
        self.assertEqual([g[1][:2] for g in got], ["13", "15", "19"])

    def test_away_titles(self):
        for t in ("aizņemts", "AIZNEMTS.", "Aizņemta visu dienu", "aiz.ņemts", "aiznemt", "aiznems", "aizemts", "aiznmets",
                  "azemts", "Spānija/aizņemts", "Atvaļinājums", "atvalinajuma", "atvlinajums", "Esmu slims", "slima",
                  "Slimība", "  !jebkas"):
            self.assertTrue(slots.away_title(t), t)
        for t in ("", "Samaksāt rēķinu", "Dzimšanas diena", "Aizvest auto", "Aiziet uz banku", "Atsūtīt tāmi",
                  "Silta jaka", "Zvanīt!"):
            self.assertFalse(slots.away_title(t), t)

    def test_time_zones(self):
        def one(line):
            return busy(ics(line), "2027-01-14 00:00", 5)
        self.assertEqual(one("DTSTART;TZID=Europe/Riga:20270115T100000\r\nDTEND;TZID=Europe/Riga:20270115T110000"), [("15 08:00", "15 09:00")])
        self.assertEqual(one("DTSTART:20270115T100000\r\nDTEND:20270115T110000"), [("15 08:00", "15 09:00")])
        got = slots.parse(ics("DTSTART;TZID=America/New_York:20270115T100000\r\nDURATION:PT1H"), at("2027-01-14 00:00"), at("2027-01-20 00:00"))
        self.assertEqual(got[0][0], int(at("2027-01-15 17:00").timestamp()))
        self.assertEqual(free("2027-01-15 00:00", "2027-01-15", got), [8, 10, 12, 14])

    def test_not_a_calendar_is_an_error(self):
        for body in (b"<html>login</html>", b"", ics("DTSTART:20270115T100000Z")[:-20], ics("DTSTART:garbage")):
            with self.assertRaises(Exception):
                busy(body)

    def test_cap(self):
        many = ics(*["DTSTART:20270111T000000Z\r\nDURATION:PT1M\r\nRRULE:FREQ=HOURLY"] * 11)
        with self.assertRaises(slots.TooManyInstances):           # 5000th instance
            slots.parse(many, at("2027-01-11 00:00"), at("2027-02-02 00:00"))
        t = time.monotonic()
        with self.assertRaises(slots.TooManyInstances):           # sub-hourly: refused before expansion
            slots.parse(ics("DTSTART:20200101T000000Z\r\nDURATION:PT1S\r\nRRULE:FREQ=MINUTELY"), at("2027-01-11 00:00"), at("2027-02-02 00:00"))
        self.assertLess(time.monotonic() - t, 5)


class Candidates(Quiet):
    def test_buffer_edge(self):
        before = int(at("2027-01-12 09:30").timestamp())          # 10:00 - 30 min
        self.assertIn(10, free("2027-01-11 00:00", "2027-01-12", [(before - 600, before)]))
        self.assertNotIn(10, free("2027-01-11 00:00", "2027-01-12", [(before - 600, before + 60)]))

    def test_hours_gap(self):
        hours = {"mon": [["08:00", "12:00"], ["13:00", "18:00"]]}
        self.assertEqual(free("2027-01-10 00:00", "2027-01-11", hours=hours), [8, 10, 14, 16])

    def test_holidays(self):
        self.assertEqual(free("2027-11-15 00:00", "2027-11-18"), [])
        self.assertEqual(free("2027-11-15 00:00", "2027-11-18", workOnHolidays=True), ALL)
        self.assertEqual(free("2025-05-01 00:00", "2025-05-05"), [])
        self.assertEqual(free("2025-05-01 00:00", "2025-05-05", workOnHolidays=True), ALL)

    def test_daylight(self):
        self.assertEqual(free("2027-12-13 00:00", "2027-12-14", daylightOnly=True), [10, 12])
        self.assertEqual(free("2027-06-14 00:00", "2027-06-15", daylightOnly=True), ALL)
        self.assertEqual(free("2027-12-13 00:00", "2027-12-14", daylightOnly=False), ALL)

    def test_dst_weeks(self):
        every = {d: [["08:00", "18:00"]] for d in slots.DAYS}
        for first in ("2027-03-25", "2027-10-28"):
            e = expert(hours=every, horizonDays=7, workOnHolidays=True)
            starts = slots.candidates(e, [], at(f"{first} 00:00"))
            self.assertEqual(len(set(starts)), 35)
            for i in range(7):
                self.assertEqual(hours_on(starts, str(dt.date.fromisoformat(first) + dt.timedelta(days=i))), ALL)

    def test_notice(self):
        self.assertEqual(free("2027-01-11 09:30", "2027-01-11", noticeHours=4), [14, 16])
        self.assertEqual(free("2027-01-11 08:30", "2027-01-11", noticeHours=4), [14, 16])

    def test_sanity(self):
        self.assertEqual(slots.sanity([at("2027-01-11 23:00"), at("2027-01-11 10:00")], expert()), [at("2027-01-11 10:00")])
        self.assertIn("e1 sanity: dropped", self.out.getvalue())


class Server(http.server.BaseHTTPRequestHandler):
    def do_GET(self):
        if self.path.startswith("/slow"):
            time.sleep(0.6)
        if self.path.startswith("/away"):
            self.send_response(302)
            self.send_header("Location", "ftp://127.0.0.1/x")
            self.end_headers()
            return
        body = b"x" * (6 * 1024 * 1024) if self.path.startswith("/big") else ics("DTSTART:20270112T080000Z\r\nDURATION:PT1H")
        self.send_response(200)
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        with contextlib.suppress(OSError):
            self.wfile.write(body)

    def log_message(self, *a):
        pass


class Server_(http.server.ThreadingHTTPServer):
    def handle_error(self, *a):
        pass


class Run(Quiet):
    @classmethod
    def setUpClass(cls):
        cls.srv = Server_(("127.0.0.1", 0), Server)
        threading.Thread(target=cls.srv.serve_forever, daemon=True).start()
        cls.url = f"http://127.0.0.1:{cls.srv.server_address[1]}"

    @classmethod
    def tearDownClass(cls):
        cls.srv.shutdown()
        cls.srv.server_close()

    def setUp(self):
        super().setUp()
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.dir = Path(tmp.name)
        (self.dir / "slots.key").write_text(KEY + "\n")
        for p in (mock.patch.object(slots, "SCHEME", "http://"), mock.patch.object(slots, "TIMEOUT", 0.3)):
            p.start()
            self.addCleanup(p.stop)
        self.now = at("2027-01-11 07:00")

    def go(self, *experts, minutes=0):
        (self.dir / "experts.json").write_text(json.dumps({"experts": list(experts)}))
        for f in self.dir.glob("out/*"):
            f.unlink()
        return slots.main(self.dir, self.now + dt.timedelta(minutes=minutes))

    def good(self, name="a"):
        return f"{self.url}/ok/private-{name}"

    def bad(self, name="a"):
        return f"{self.url}/slow/private-{name}"

    def result(self, eid="e1"):
        f = self.dir / "out" / f"slots-{eid}.json"
        if not f.exists():
            return None
        sig, body = f.read_bytes().split(b"\n", 1)
        self.assertEqual(sig.decode(), hmac.new(KEY.encode(), body, hashlib.sha256).hexdigest())
        self.assertFalse(body.endswith(b"\n"))
        return json.loads(body)

    def swap(self, url, name):
        """Point the cache of the good URL at a failing one."""
        (self.dir / "cache" / f"{slots.cache_key('e1', url)}.json").replace(self.dir / "cache" / f"{slots.cache_key('e1', name)}.json")

    def assert_clean(self):
        self.assertNotIn("private-", self.out.getvalue())
        self.assertNotIn("://", self.out.getvalue())
        self.assertNotIn("Traceback", self.out.getvalue())

    def test_live_then_cache_then_stale(self):
        e = expert(icalUrls=[self.good()], horizonDays=2, noticeHours=4)
        self.assertEqual(self.go(e), 0)
        first = self.result()
        self.assertEqual((first["generatedAt"], first["noticeMinutes"]), ("2027-01-11T05:00:00Z", 240))
        self.assertNotIn("2027-01-12T08:00:00Z", [s["start"] for s in first["slots"]])
        self.swap(self.good(), self.bad())
        e["icalUrls"] = [self.bad()]
        self.assertEqual(self.go(e, minutes=40), 0)                 # strike 1, cache used
        self.assertEqual(self.result()["generatedAt"], "2027-01-11T05:00:00Z")
        self.assertIn("e1 url#1 FAIL TimeoutError strike 1, cache 40 min", self.out.getvalue())
        self.assertEqual(self.go(e, minutes=55), 0)                 # strike 2
        self.assertEqual(self.go(e, minutes=70), 1)                 # strike 3 pages, file still written
        self.assertIsNotNone(self.result())
        self.assertEqual(self.go(e, minutes=120), 1)                # cache 2 h old
        self.assertIsNone(self.result())
        self.assert_clean()

    def test_success_resets_strikes_and_strikes_are_per_url(self):
        e = expert(icalUrls=[self.good("a"), self.good("b")])
        self.assertEqual(self.go(e), 0)
        state = self.dir / "cache" / "state.json"
        state.write_text(json.dumps({slots.cache_key("e1", self.good("a")): 2}))
        self.assertEqual(self.go(e), 0)
        self.assertEqual(set(json.loads(state.read_text()).values()), {0})
        self.swap(self.good("a"), self.bad("a"))
        self.swap(self.good("b"), self.bad("b"))
        self.assertEqual(self.go(expert(icalUrls=[self.bad("a"), self.good("b")])), 0)
        self.assertEqual(self.go(expert(icalUrls=[self.bad("a"), self.bad("b")])), 0)     # A failed twice, B once

    def test_url_timeout_uses_cache_and_next_url_runs(self):
        e = expert(icalUrls=[self.good("a"), self.good("b")])
        self.assertEqual(self.go(e), 0)
        real = slots.fetch

        def fetch(url):
            if url.endswith("-a"):
                raise slots.URLTimeout
            return real(url)

        with mock.patch.object(slots, "fetch", fetch):
            self.assertEqual(self.go(e, minutes=15), 0)
        self.assertEqual(self.result()["generatedAt"], "2027-01-11T05:00:00Z")      # a from cache
        state = json.loads((self.dir / "cache" / "state.json").read_text())
        self.assertEqual([state[slots.cache_key("e1", u)] for u in e["icalUrls"]], [1, 0])
        self.assertIn("e1 url#1 FAIL URLTimeout strike 1, cache 15 min", self.out.getvalue())
        self.assert_clean()

    @unittest.skipUnless(hasattr(signal, "SIGALRM"), "needs SIGALRM")
    def test_real_timer_stops_an_impossible_rule(self):
        rule = ics("DTSTART:20270101T000000Z\r\nDURATION:PT1H\r\nRRULE:FREQ=HOURLY;BYMONTH=2;BYMONTHDAY=30")
        t = time.monotonic()
        with mock.patch.object(slots, "URL_BUDGET", 1), mock.patch.object(slots, "fetch", return_value=rule):
            self.go(expert(icalUrls=[self.good()]))
        self.assertLess(time.monotonic() - t, 10)
        self.assertIn("FAIL URLTimeout strike 1", self.out.getvalue())

    def test_merge_uses_oldest_fetch(self):
        self.assertEqual(self.go(expert(icalUrls=[self.good("a")])), 0)
        self.swap(self.good("a"), self.bad("a"))
        (self.dir / "cache" / f"{slots.cache_key('e1', self.bad('a'))}.json").write_text(
            json.dumps({"fetchedAt": int(self.now.timestamp()), "busy": [[int(at("2027-01-13 10:00").timestamp()), int(at("2027-01-13 11:00").timestamp())]]}))
        self.assertEqual(self.go(expert(icalUrls=[self.bad("a"), self.good("b")], horizonDays=3), minutes=50), 0)
        got = self.result()
        starts = [s["start"] for s in got["slots"]]
        self.assertEqual(got["generatedAt"], "2027-01-11T05:00:00Z")
        self.assertNotIn("2027-01-12T08:00:00Z", starts)            # from the live feed
        self.assertNotIn("2027-01-13T08:00:00Z", starts)            # from the cache
        self.assertIn("2027-01-12T12:00:00Z", starts)

    def test_fetch_errors(self):
        for path in ("big", "away"):
            self.assertEqual(self.go(expert(icalUrls=[f"{self.url}/{path}/private-x"])), 1)
            self.assertIsNone(self.result())
        self.assertIn("TooBig", self.out.getvalue())
        with mock.patch.object(slots, "SCHEME", "https://"), self.assertRaises(ValueError):
            slots.fetch(self.good())
        self.assert_clean()

    def test_golden_bytes(self):
        e = expert(icalUrls=[self.good()], horizonDays=2, noticeHours=4, gridHours=[10, 14])
        self.assertEqual(self.go(e), 0)
        self.assertEqual((self.dir / "out" / "slots-e1.json").read_bytes(), (FIX / "slots-e1.json").read_bytes())

    def test_empty_list_is_written(self):
        self.assertEqual(self.go(expert(icalUrls=[self.good()], hours={})), 0)
        self.assertEqual(self.result()["slots"], [])

    def test_config(self):
        a = expert(icalUrls=[self.good()])
        self.assertEqual(self.go(a, dict(a)), 1)
        self.assertEqual(list(self.dir.glob("out/*")), [])
        self.assertEqual(self.go(expert(id="e2", icalUrls=[self.good()], noticeHours=200), a), 1)
        self.assertIsNone(self.result("e2"))
        self.assertIsNotNone(self.result())
        with mock.patch.object(slots, "SCHEME", "https://"):
            with mock.patch.object(slots, "fetch", return_value=ics("DTSTART:20270112T080000Z")):
                self.assertEqual(self.go(expert(id="e2", icalUrls=["http://x/private-y"]), expert()), 1)
        self.assertIsNone(self.result("e2"))
        self.assertIsNotNone(self.result())
        self.assertIn("config: e2 icalUrls url#1 invalid", self.out.getvalue())
        self.assertEqual(self.go(expert(hours={"mon": [["12:00", "08:00"]]}, icalUrls=[self.good()])), 1)
        self.assertIn("config: e1 hours.mon invalid", self.out.getvalue())
        self.assertEqual(self.go(expert(active=False, icalUrls=[self.good()])), 0)
        self.assertIsNone(self.result())
        self.assert_clean()

    def test_exception_message_never_logged(self):
        e = expert(icalUrls=[self.good()])
        for target in ("fetch", "candidates", "write_atomic"):
            with mock.patch.object(slots, target, side_effect=RuntimeError(self.good() + " private-leak")):
                self.assertEqual(self.go(e), 1)
        self.assertIn("url#1 FAIL RuntimeError", self.out.getvalue())
        self.assertIn("run FAIL phase=slots RuntimeError", self.out.getvalue())
        self.assertIn("run FAIL phase=write RuntimeError", self.out.getvalue())
        (self.dir / "experts.json").write_text('{"experts": [ private-broken')
        self.assertEqual(slots.main(self.dir, self.now), 1)
        self.assertIn("run FAIL phase=parse JSONDecodeError", self.out.getvalue())
        self.assert_clean()


if __name__ == "__main__":
    unittest.main()

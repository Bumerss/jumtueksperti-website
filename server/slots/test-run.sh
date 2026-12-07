#!/bin/bash
# Tests for run.sh in a temp sandbox: TARGET=local, fake Healthchecks server, fake slots.py. Needs flock, curl and the
# venv (run slots-setup.sh first, or set PY=/path/to/a/venv/bin/python). Run: bash test-run.sh
set -u
SRC=$(cd "$(dirname "$0")" && pwd)
PY=${PY:-$SRC/venv/bin/python}
[ -x "$PY" ] || { echo "no venv python at $PY"; exit 1; }
T=$(mktemp -d); S=$T/slots; PORT=${PORT:-8097}
URL=https://calendar.example/ical/private-abc123/basic.ics
P=0; F=0
check() { if eval "$2"; then P=$((P+1)); else F=$((F+1)); echo "FAIL: $1   [$2]"; fi; }

mkdir -p "$S/venv/bin" "$T/host"
cp "$SRC/run.sh" "$S/"
printf '#!/bin/sh\nexec "%s" "$@"\n' "$PY" > "$S/venv/bin/python"; chmod 700 "$S/venv/bin/python"
echo "http://127.0.0.1:$PORT/ping/t" > "$S/hc-url"
printf 'TARGET=local\nLOCAL_DIR=%s\n' "$T/host" > "$S/upload.env"

cat > "$T/mock.py" <<'EOF'
import http.server, sys
class H(http.server.BaseHTTPRequestHandler):
    def do_POST(self):
        body = self.rfile.read(int(self.headers.get("Content-Length") or 0))
        with open(sys.argv[1], "a") as f:
            f.write(f"{self.path} {body!r}\n")
        self.send_response(200); self.end_headers()
    def log_message(self, *a):
        pass
http.server.ThreadingHTTPServer(("127.0.0.1", int(sys.argv[2])), H).serve_forever()
EOF
python3 -I "$T/mock.py" "$T/pings" "$PORT" & MOCK=$!
trap 'kill $MOCK 2>/dev/null; rm -rf "$T"' EXIT
for i in $(seq 1 50); do curl -s -o /dev/null -X POST "http://127.0.0.1:$PORT/ready" && break; sleep 0.1; done

# the real catch-all with a run() that raises $1
raising() { cat > "$S/slots.py" <<EOF
import sys
sys.path.insert(0, "$SRC")
sys.dont_write_bytecode = True
import slots as real
def boom(*a):
    raise RuntimeError("$1")
real.run = boom
sys.exit(real.main(".", None))
EOF
}
run() { rm -rf "$S/logs"; : > "$T/pings"; SLOTS_DIR=$S bash "$S/run.sh"; rc=$?; }
main_log() { cat "$S"/logs/slots-*.log; }
all_out() { cat "$S"/logs/*.log "$T/pings"; }

raising "fetching $URL failed"; run
check "URL in exception: exit 1, pings /start + /1" '[ $rc = 1 ] && grep -q "^/ping/t/start " "$T/pings" && grep -q "^/ping/t/1 " "$T/pings"'
check "URL in exception: logs and pings clean" '! all_out | grep -q -e private- -e "$URL"'
check "URL in exception: class name logged" 'main_log | grep -q "run FAIL phase=parse RuntimeError"'

raising "something broke"; run
check "plain exception: one line, no traceback" '[ "$(main_log | grep -c "run FAIL")" = 1 ] && ! all_out | grep -q -e Traceback -e "something broke"'

printf 'import sys\nsys.stderr.write("%s")\n' "$URL" > "$S/slots.py"; run
n=${#URL}
check "stderr grew: /fail with the byte count only" 'grep -qxF "/ping/t/fail b'"'"'stderr: $n bytes\n'"'"'" "$T/pings"'
check "stderr grew: exit 1, no /0 or /1" '[ $rc = 1 ] && ! grep -q -e "^/ping/t/0 " -e "^/ping/t/1 " "$T/pings"'
check "stderr grew: main log and pings clean" '! { main_log; cat "$T/pings"; } | grep -q private-'

echo 'open("out/slots-e1.json", "w").write("sig\n{}")' > "$S/slots.py"
mkdir -p "$S/out"; echo old > "$S/out/slots-old.json"; run
check "success: exit 0, /0" '[ $rc = 0 ] && grep -q "^/ping/t/0 " "$T/pings"'
check "uploaded with mode 0640, no .tmp left" '[ "$(stat -c %a "$T/host/slots-e1.json")" = 640 ] && [ "$(ls "$T/host")" = slots-e1.json ]'
check "stale out/ file not uploaded" '[ ! -e "$T/host/slots-old.json" ] && [ ! -e "$S/out/slots-old.json" ]'

printf 'TARGET=local\nLOCAL_DIR=%s\n' "$T/nowhere" > "$S/upload.env"; run
check "upload fails: exit 1, /1" '[ $rc = 1 ] && grep -q "^/ping/t/fail \|^/ping/t/1 " "$T/pings" && main_log | grep -q "FAIL: upload"'

: > "$T/pings"; rm -rf "$S/logs"
exec 8>"$S/.run.lock"; flock -n 8
SLOTS_DIR=$S bash "$S/run.sh" 8>&-; rc=$?
exec 8>&-
check "lock held: quiet exit 0, no ping, no log" '[ $rc = 0 ] && [ ! -s "$T/pings" ] && [ ! -d "$S/logs" ]'

echo "$P passed, $F failed"
[ "$F" = 0 ]

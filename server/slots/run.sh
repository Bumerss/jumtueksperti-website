#!/bin/bash
# Stage 7B job on bum-server (cron, every 15 min): slots.py -> upload out/slots-<id>.json -> Healthchecks.
# Log: ~/slots/logs/slots-YYYYMMDD.log (30 days). Healthchecks ping URL in ~/slots/hc-url; no file = no ping.
# upload.env: TARGET=local (LOCAL_DIR=...) or TARGET=ftp (FTP_HOST, FTP_USER, FTP_PASS, FTP_DIR outside public_html).
# Env override for the sandbox tests only: SLOTS_DIR.
set -u
S=${SLOTS_DIR:-$(cd "$(dirname "$0")" && pwd)}
cd "$S" || exit 1
umask 077
exec 9>"$S/.run.lock"
flock -n 9 || exit 0          # previous run still busy: no ping, the Healthchecks grace catches a hang
mkdir -p logs out
D=$(date +%Y%m%d)
LOG=$S/logs/slots-$D.log
ERR=$S/logs/stderr-$D.log     # stderr may hold anything: it never enters the main log or a ping
exec >>"$LOG" 2>>"$ERR"
HC=$(cat "$S/hc-url" 2>/dev/null)

log() { echo "== $(date '+%F %T') $*"; }
ping_hc() { [ -n "$HC" ] && curl -fsS -m 10 --retry 2 -o /dev/null --data-binary @- "$HC$1" 2>/dev/null || true; }
errsize() { stat -c %s "$ERR" 2>/dev/null || echo 0; }

echo | ping_hc /start
ERR0=$(errsize)
rm -f out/slots-*.json out/slots-*.json.tmp      # only this run's files get uploaded
rc=0
timeout 300 venv/bin/python -I slots.py; py=$?
[ "$py" = 0 ] || { rc=1; [ "$py" = 1 ] || log "FAIL: slots.py exit $py"; }

timeout 180 bash -c '
  [ -f upload.env ] || { echo "== upload FAIL: no upload.env"; exit 1; }
  . ./upload.env
  rc=0
  for f in out/slots-*.json; do
    [ -f "$f" ] || continue
    n=${f#out/}
    case ${TARGET:-} in
      local) install -m 0640 "$f" "$LOCAL_DIR/$n.tmp" && mv "$LOCAL_DIR/$n.tmp" "$LOCAL_DIR/$n" ;;
      ftp) LFTP_PASSWORD=$FTP_PASS lftp --env-password -u "$FTP_USER" -e "set cmd:fail-exit yes; set ftp:ssl-force true; set net:timeout 20; set net:max-retries 2; cd \"$FTP_DIR\"; put \"$f\" -o $n.tmp; mv $n.tmp $n; bye" "$FTP_HOST" >&2 ;;
      *) false ;;
    esac || { echo "== upload FAIL: $n"; rc=1; }
  done
  exit $rc
' || { rc=1; log "FAIL: upload (hosting keeps the old file)"; }

grown=$(( $(errsize) - ERR0 ))
find "$S/logs" -name '*.log' -mtime +30 -delete
if [ "$grown" -gt 0 ]; then
  log "stderr: $grown bytes"
  echo "stderr: $grown bytes" | ping_hc /fail
  exit 1
fi
log "END $rc"
tail -c 2048 "$LOG" | ping_hc "/$rc"
exit $rc

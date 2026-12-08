#!/bin/bash
# One-time setup after copying the files to a folder: sudo bash <folder>/slots-setup.sh  (safe to re-run)
# The job runs as the user who called sudo, from the folder this script is in.
set -eu
[ "$(id -u)" = 0 ] || { echo "run with: sudo bash $0"; exit 1; }
U=${SUDO_USER:-}
[ -n "$U" ] && [ "$U" != root ] || { echo "run with sudo from a normal user, not as root"; exit 1; }
D=$(cd "$(dirname "$0")" && pwd)
apt-get install -y python3-venv
sudo -u "$U" -H bash -eu -s "$D" <<'EOF'
cd "$1"
mkdir -p cache out logs
chmod 700 . cache out logs
python3 -m venv venv
venv/bin/pip install -q -r requirements.txt
for f in experts.json slots.key hc-url upload.env; do
  if [ -f "$f" ]; then chmod 600 "$f"; fi
done
{ crontab -l 2>/dev/null | grep -vF "$1/run.sh" || true
  echo "*/15 * * * * /bin/bash '$1/run.sh'"
} | crontab -
EOF
# A fast clock makes the hosting reject every file as "future".
[ "$(timedatectl show -p NTPSynchronized --value)" = yes ] || { echo "FAIL: clock is not NTP-synchronized"; exit 1; }
ls -l "$D" "$D/venv"
echo SLOTS-SETUP-DONE

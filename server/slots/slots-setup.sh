#!/bin/bash
# One-time setup on bum-server after copying the files to ~/slots: sudo bash ~/slots/slots-setup.sh  (safe to re-run)
set -eu
[ "$(id -u)" = 0 ] || { echo "run with: sudo bash $0"; exit 1; }
apt-get install -y python3-venv
sudo -u eduards -H bash -eu <<'EOF'
cd /home/eduards/slots
mkdir -p cache out logs
chmod 700 . cache out logs
python3 -m venv venv
venv/bin/pip install -q -r requirements.txt
for f in experts.json slots.key hc-url upload.env; do
  if [ -f "$f" ]; then chmod 600 "$f"; fi
done
{ crontab -l 2>/dev/null | grep -vF '/slots/run.sh' || true
  echo '*/15 * * * * /bin/bash /home/eduards/slots/run.sh'
} | crontab -
EOF
# A fast clock makes the hosting reject every file as "future".
[ "$(timedatectl show -p NTPSynchronized --value)" = yes ] || { echo "FAIL: clock is not NTP-synchronized"; exit 1; }
ls -l /home/eduards/slots /home/eduards/slots/venv
echo SLOTS-SETUP-DONE

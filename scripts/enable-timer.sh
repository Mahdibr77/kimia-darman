#!/usr/bin/env bash
set -Eeuo pipefail
[[ $EUID -eq 0 ]]
install -d -m 0700 /etc/kimia-darman
cat >/etc/systemd/system/kimia-tasks.service <<'UNIT'
[Unit]
Description=Kimia Darman scheduled tasks
After=docker.service
[Service]
Type=oneshot
ExecStart=/bin/bash /opt/kimia-darman/scripts/host.sh
TimeoutStartSec=30min
UNIT
cat >/etc/systemd/system/kimia-tasks.timer <<'UNIT'
[Unit]
Description=Process Kimia Darman jobs every minute
[Timer]
OnBootSec=90s
OnUnitInactiveSec=60s
[Install]
WantedBy=timers.target
UNIT
systemctl daemon-reload
systemctl enable --now kimia-tasks.timer

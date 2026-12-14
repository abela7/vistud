#!/bin/bash
# Moves a running ViStud from another server to this one, with its data, settings and master key.
# Run as root on the NEW server (see "Moving to another server" in docs/development/docker-deploy.md):
#
#   bash /opt/vistud/src/deploy/docker/move-in.sh prepare OLD_ADDRESS   builds the box here; the old site keeps running
#   bash /opt/vistud/src/deploy/docker/move-in.sh move OLD_ADDRESS      stops the old site, copies everything, starts it here
#   bash /opt/vistud/src/deploy/docker/move-in.sh tunnel                connects the web address (Cloudflare tunnel)
#   bash /opt/vistud/src/deploy/docker/move-in.sh back OLD_ADDRESS      stops it here and starts the old site again
#
# The copy goes straight from server to server over SSH, and every file is compared before ViStud starts here. Until
# then a failure starts the old site again. Nothing is deleted on the old server, and no secret is printed.
# ViStud is kept away from everything else on this server (guard.sh); the move refuses to go on unless that is proven.
set -euo pipefail

ROOT="${VISTUD_ROOT:-/opt/vistud}"
SRC="$ROOT/src"
DATA="$ROOT/data"
HELPER="${VISTUD_HELPER:-/usr/local/bin/vistud-compose}"
GUARD="$SRC/deploy/docker/guard.sh"
MODE="${1:-}"
OLD="${2:-}"
# What makes a ViStud: its data, its settings (the master key is in vistud.env) and the mark of a started erasure record.
PARTS="data vistud.env db.env .ledger-initialised"

say() { printf '\n== %s\n' "$*"; }
die() { printf '\nSTOP: %s\n' "$*" >&2; exit 1; }

[ "$(id -u)" = 0 ] || die "Run this as the administrator (root)."
[ -f "$SRC/deploy/docker/compose.yml" ] || die "The code must be in $SRC."
command -v docker > /dev/null && docker compose version > /dev/null 2>&1 || die "Docker Compose is not installed on this server."

artisan() { "$HELPER" run --rm -T app php artisan "$@" < /dev/null; }

# ---------- The old server: one SSH connection, so its password is asked once ----------

CONTROL=""
connect() {
  [[ "$OLD" =~ ^[A-Za-z0-9.:-]+$ && "$OLD" != -* ]] || die "Give the old server's address, for example: $0 $MODE 203.0.113.5"
  CONTROL="$(mktemp -d)/ssh"
  say "Connecting to the old server. Type ITS root password (nothing shows while you type)"
  ssh -M -S "$CONTROL" -o ControlPersist=yes -o ServerAliveInterval=30 -fN "root@$OLD" || die "Could not log in to the old server."
  trap disconnect EXIT
}
disconnect() { [ -z "$CONTROL" ] || ssh -S "$CONTROL" -O exit "root@$OLD" 2> /dev/null || true; }
old() { ssh -S "$CONTROL" "root@$OLD" "$1" < /dev/null; }

start_old() {
  old 'set -e; if [ -f /usr/local/bin/vistud-compose.moved ]; then mv /usr/local/bin/vistud-compose.moved /usr/local/bin/vistud-compose; fi
       vistud-compose up -d --wait && vistud-compose exec -T app php artisan up'
}

# One line for all the files under a folder: the same on both servers when every file is the same.
FINGERPRINT='export LC_ALL=C; find data vistud.env db.env -type f -print0 | sort -z | xargs -0 sha256sum | sha256sum | cut -d" " -f1'

case "$MODE" in
  prepare)
    connect
    say "Checking both servers"
    old "cd /opt/vistud && ls -d data/mysql $PARTS > /dev/null" || die "Not all of ViStud was found on the old server."
    revision="$(old 'git -C /opt/vistud/src rev-parse HEAD')"
    git -C "$SRC" merge-base --is-ancestor "$revision" HEAD 2> /dev/null || die "The code here is older than the old server's ($revision). Update the code here first."
    need_mb="$(old 'du -sm /opt/vistud/data | cut -f1')"
    memory_mb="$(awk '/MemAvailable/ {print int($2/1024)}' /proc/meminfo)"
    free_mb="$(df -Pm "$ROOT" | awk 'NR==2 {print $4}')"
    echo "ViStud's data: ${need_mb} MB. Here: ${free_mb} MB of disk and ${memory_mb} MB of memory free."
    [ "$memory_mb" -ge 2500 ] || die "Less than 2.5 GB of memory is free here."
    # Room for the data twice (the copy, and it growing) and 15 GB for building the box.
    [ "$free_mb" -ge $((need_mb * 2 + 15000)) ] || die "Not enough free disk here."
    if ss -ltn 2> /dev/null | awk '{print $4}' | grep '[:.]18081$' > /dev/null; then die "Port 18081 is already used on this server."; fi

    install -m 755 "$SRC/deploy/docker/vistud-compose" "$HELPER"
    git -C "$SRC" rev-parse HEAD > "$SRC/REVISION"
    chmod 644 "$SRC/REVISION"
    say "Building the box (10 to 20 minutes; the old site keeps running)"
    nice -n 19 docker build -f "$SRC/deploy/docker/Dockerfile" -t vistud-app:local "$SRC"
    docker pull -q mysql:8.4
    docker pull -q cloudflare/cloudflared:latest

    say "Building the wall between ViStud and the rest of this server, and testing it"
    touch "$ROOT/guarded"
    bash "$GUARD" install
    bash "$GUARD" test
    say "READY. Nothing has changed on the old server."
    ;;

  move)
    docker image inspect vistud-app:local > /dev/null 2>&1 || die "Run 'prepare' first."
    [ ! -e "$DATA" ] && [ ! -e "$ROOT/vistud.env" ] || die "This server already has ViStud data in $ROOT. Nothing was changed. Ask for help."
    [ -f "$ROOT/guarded" ] || die "The wall is not there. Run 'prepare' first."
    say "Testing the wall between ViStud and the rest of this server"
    bash "$GUARD" install
    bash "$GUARD" test
    connect
    old 'test -x /usr/local/bin/vistud-compose' || die "The old site was already moved, or is not set up as expected."
    say "This takes ViStud offline while its data is copied"
    read -rp "Type MOVE and press Enter to start: " answer
    [ "$answer" = MOVE ] || die "Not started. Nothing was changed."

    incoming="$ROOT/incoming"
    rm -rf "$incoming"
    mkdir -m 700 "$incoming"

    failed() {
      trap '' INT TERM HUP
      trap - ERR
      set +e
      say "Something went wrong. Starting the old site again"
      # The half-made copy is put aside (root only), so the move can be tried again.
      if [ -f "$ROOT/vistud.env" ] && [ -f "$ROOT/db.env" ]; then "$HELPER" down < /dev/null; fi
      aside="$ROOT/failed-$(date +%Y%m%d-%H%M%S)"
      mkdir -m 700 "$aside"
      for part in $PARTS incoming; do [ ! -e "$ROOT/$part" ] || mv "$ROOT/$part" "$aside/"; done
      if start_old; then echo "The old site is running again, with nothing lost."; else echo "THE OLD SITE DID NOT START. Ask for help now."; fi
      die "The move did not finish. Send the lines above."
    }
    trap failed ERR INT TERM HUP

    say "Stopping the old site"
    old 'vistud-compose exec -T app php artisan down --retry=60 && vistud-compose stop -t 120'
    # 0: the database wrote everything to disk and closed properly, so its files can be copied as they are.
    [ "$(old 'docker inspect -f "{{.State.Running}} {{.State.ExitCode}}" vistud-db-1')" = "false 0" ]

    say "Copying the data, straight from server to server"
    ssh -S "$CONTROL" "root@$OLD" "tar -C /opt/vistud --numeric-owner -cf - $PARTS" < /dev/null | tar -C "$incoming" --numeric-owner -xpf -

    say "Comparing every file"
    theirs="$(old "cd /opt/vistud && $FINGERPRINT")"
    ours="$(cd "$incoming" && bash -c "$FINGERPRINT")"
    [ -n "$theirs" ] && [ "$theirs" = "$ours" ]
    echo "Every file is the same on both servers."
    for part in $PARTS; do mv "$incoming/$part" "$ROOT/$part"; done
    rmdir "$incoming"

    say "Starting ViStud here"
    "$HELPER" up -d --wait db < /dev/null
    artisan migrate --database=mysql_keys_owner --path=database/key-migrations --force
    artisan migrate --database=mysql_owner --force
    "$HELPER" up -d --wait < /dev/null
    say "Testing the wall again, now from ViStud's real network"
    bash "$GUARD" test
    artisan up
    curl -fsS http://127.0.0.1:18081/up > /dev/null

    # The old site stays stopped, also after a restart; without its helper an update there can't start it by mistake.
    old 'mv /usr/local/bin/vistud-compose /usr/local/bin/vistud-compose.moved'
    trap - ERR INT TERM HUP
    say "MOVED. ViStud runs on this server. Next, connect the web address: bash $0 tunnel"
    ;;

  tunnel)
    [ -f "$ROOT/vistud.env" ] || die "Run 'move' first."
    say "Paste the tunnel's token (or Cloudflare's whole command with it). Nothing shows while you paste"
    read -rsp "Token: " pasted
    echo
    token="$(grep -oE 'eyJ[A-Za-z0-9_=-]{40,}' <<< "$pasted" | tail -1 || true)"
    unset pasted
    [ -n "$token" ] || die "That has no token in it (it starts with eyJ). Nothing was changed."
    (umask 077; printf 'TUNNEL_TOKEN=%s\n' "$token" > "$ROOT/tunnel.env")
    unset token
    "$HELPER" up -d --wait --no-deps --force-recreate tunnel < /dev/null
    for _ in $(seq 1 20); do
      if "$HELPER" logs tunnel 2>&1 | grep 'Registered tunnel connection' > /dev/null; then say "CONNECTED. The tunnel is running."; exit 0; fi
      sleep 2
    done
    die "The tunnel did not connect. Check the token and run this again."
    ;;

  back)
    connect
    say "This stops ViStud here and starts the old site as it was. Work done here since the move stays only on this server"
    read -rp "Type BACK and press Enter: " answer
    [ "$answer" = BACK ] || die "Nothing was changed."
    [ ! -f "$ROOT/vistud.env" ] || "$HELPER" stop -t 120 < /dev/null
    start_old
    say "The old site is running again. Point the web address back to the old server."
    ;;

  *) die "Use: $0 prepare|move|back OLD_ADDRESS, or $0 tunnel" ;;
esac

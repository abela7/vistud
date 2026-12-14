#!/bin/bash
# Keeps ViStud's containers away from everything else on this server (the owner's ask, 2026-12-14: the server also runs
# private programs). ViStud may reach the internet and its own parts; new connections to the server itself, to any of its
# addresses, and to every private network (so every other container) are dropped.
#
#   bash guard.sh install   puts the rules in and keeps them in: before Docker at every start, and checked every minute
#   bash guard.sh test      proves it: tries every other container and this server from inside ViStud's network
#
# The rules sit in their own chain of the mangle table, before Docker's and ufw's, which never touch it.
set -euo pipefail

BRIDGE=br-vistud
SUBNET=10.250.77.0/24
CHAIN=VISTUD-GUARD
SELF="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/guard.sh"
INSTALLED=/usr/local/sbin/vistud-guard

die() { printf '\nSTOP: %s\n' "$*" >&2; exit 1; }
[ "$(id -u)" = 0 ] || die "Run this as the administrator (root)."

# All the rules at once, so there is no moment without them.
rules() {
  iptables-restore -w --noflush <<RULES
*mangle
:$CHAIN - [0:0]
-A $CHAIN -m conntrack --ctstate ESTABLISHED,RELATED -j RETURN
-A $CHAIN -m addrtype --dst-type LOCAL -j DROP
-A $CHAIN -d $SUBNET -j RETURN
-A $CHAIN -d 0.0.0.0/8 -j DROP
-A $CHAIN -d 10.0.0.0/8 -j DROP
-A $CHAIN -d 100.64.0.0/10 -j DROP
-A $CHAIN -d 127.0.0.0/8 -j DROP
-A $CHAIN -d 169.254.0.0/16 -j DROP
-A $CHAIN -d 172.16.0.0/12 -j DROP
-A $CHAIN -d 192.168.0.0/16 -j DROP
-A $CHAIN -d 224.0.0.0/3 -j DROP
COMMIT
RULES
  iptables -w -t mangle -C PREROUTING -i "$BRIDGE" -j "$CHAIN" 2> /dev/null || iptables -w -t mangle -I PREROUTING 1 -i "$BRIDGE" -j "$CHAIN"
  # ViStud's network has no IPv6: anything that shows up is dropped.
  ip6tables -w -t mangle -C PREROUTING -i "$BRIDGE" -j DROP 2> /dev/null || ip6tables -w -t mangle -I PREROUTING 1 -i "$BRIDGE" -j DROP
}

install_guard() {
  install -m 755 "$SELF" "$INSTALLED"
  cat > /etc/systemd/system/vistud-guard.service <<UNIT
[Unit]
Description=Keeps ViStud's containers away from the rest of this server
Before=docker.service
After=ufw.service

[Service]
Type=oneshot
ExecStart=$INSTALLED rules

[Install]
WantedBy=multi-user.target
UNIT
  cat > /etc/systemd/system/vistud-guard.timer <<UNIT
[Unit]
Description=Checks ViStud's guard every minute

[Timer]
OnBootSec=1min
OnUnitActiveSec=1min
AccuracySec=10s

[Install]
WantedBy=timers.target
UNIT
  systemctl daemon-reload
  systemctl enable vistud-guard.service > /dev/null 2>&1
  systemctl restart vistud-guard.service
  systemctl enable --now vistud-guard.timer > /dev/null 2>&1
  iptables -w -t mangle -C PREROUTING -i "$BRIDGE" -j "$CHAIN" || die "The guard's rules did not go in."
  echo "The guard is on."
}

# Every address and port worth trying: this server's own, and each port the other containers listen on.
targets() {
  local ip port id
  for ip in $(hostname -I | tr ' ' '\n' | grep -v ':'); do
    for port in $(ss -H -ltn | awk '{print $4}' | grep -v '^127\.\|^\[::1\]' | sed 's/.*://' | sort -un); do echo "$ip $port"; done
  done
  for id in $(docker ps -q); do
    [[ "$(docker inspect -f '{{index .Config.Labels "com.docker.compose.project"}}' "$id")" != vistud ]] || continue
    for ip in $(docker inspect -f '{{range .NetworkSettings.Networks}}{{.IPAddress}} {{end}}' "$id"); do
      for port in $(docker inspect -f '{{range $p, $_ := .Config.ExposedPorts}}{{$p}} {{end}}' "$id" | tr ' ' '\n' | sed -n 's#/tcp$##p'); do echo "$ip $port"; done
    done
  done
}

test_guard() {
  docker image inspect vistud-app:local > /dev/null 2>&1 || die "Build ViStud first (move-in.sh prepare)."
  local network=vistud_internal made="" open inside
  if ! docker network inspect "$network" > /dev/null 2>&1; then
    network=vistud-guard-test
    docker network rm "$network" > /dev/null 2>&1 || true
    docker network create --subnet "$SUBNET" -o "com.docker.network.bridge.name=$BRIDGE" "$network" > /dev/null
    made=1
  fi
  # shellcheck disable=SC2064
  [ -z "$made" ] || trap "docker network rm $network > /dev/null 2>&1 || true" EXIT

  echo "Trying every open door on this server from inside ViStud's network (a few minutes)"
  # What answers from the server itself: only those prove anything when ViStud can't reach them.
  open="$(targets | sort -u | while read -r ip port; do if timeout 2 bash -c "exec 3<>/dev/tcp/$ip/$port" 2> /dev/null; then echo "$ip $port"; fi; done)"
  [ -n "$open" ] || die "Nothing to test against was found on this server."
  inside="$(docker run --rm -i --network "$network" --cap-drop ALL --security-opt no-new-privileges --entrypoint bash vistud-app:local -c '
    while read -r ip port; do if timeout 2 bash -c "exec 3<>/dev/tcp/$ip/$port" 2> /dev/null; then echo "REACHED $ip $port"; fi; done
    if timeout 5 bash -c "exec 3<>/dev/tcp/1.1.1.1/443" 2> /dev/null; then echo INTERNET; fi
    if timeout 10 getent hosts github.com > /dev/null; then echo NAMES; fi' <<< "$open")"

  grep INTERNET <<< "$inside" > /dev/null || die "ViStud's network can't reach the internet, so this test proves nothing."
  grep NAMES <<< "$inside" > /dev/null || die "ViStud's network can't look up internet names, so its AI and connections would not work."
  if grep REACHED <<< "$inside"; then die "THE GUARD HAS A HOLE: ViStud's network reached the addresses above."; fi
  echo "PROVEN: ViStud can reach the internet, and none of the $(wc -l <<< "$open") open doors on this server."
}

case "${1:-}" in
  rules) rules ;;
  install) install_guard ;;
  test) test_guard ;;
  *) die "Use: $0 install|test" ;;
esac

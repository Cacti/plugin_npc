#!/bin/bash
# Send passive check results through Livestatus so the test objects reach a
# known mix of states, then mark the container healthy. new1, its service and
# the SNMP service of edge1 get no result and stay pending.
set -eu

# One Livestatus request on standard input, the answer on standard output.
# Livestatus answers a COMMAND with nothing, so the read ends at the timeout.
live() {
	if [ "${NPC_LIVESTATUS_LISTEN:-tcp}" = unix ]; then
		timeout 5 unixcat /var/cache/naemon/live || true
	else
		exec 3<>/dev/tcp/127.0.0.1/6557
		cat >&3
		timeout 5 cat <&3 || true
		exec 3<&-
	fi
}

for i in $(seq 1 150); do
	if printf 'GET status\nColumns: program_version\n\n' | live 2>/dev/null | grep -q .; then
		break
	fi
	sleep 0.2
done

now=$(date +%s)

{
	printf 'COMMAND [%s] PROCESS_HOST_CHECK_RESULT;web1;0;PING OK - rtt 0.4 ms|rta=0.4ms;100;200;0\n' "$now"
	printf 'COMMAND [%s] PROCESS_HOST_CHECK_RESULT;db1;1;CRITICAL - Host Unreachable (192.0.2.21)\n' "$now"
	printf 'COMMAND [%s] PROCESS_HOST_CHECK_RESULT;edge1;2;CRITICAL - Network Unreachable (192.0.2.31)\n' "$now"
	printf 'COMMAND [%s] PROCESS_HOST_CHECK_RESULT;v6host;0;PING OK - rtt 0.2 ms\n' "$now"
	printf 'COMMAND [%s] PROCESS_SERVICE_CHECK_RESULT;web1;HTTP;0;HTTP OK: HTTP/1.1 200 OK - 512 bytes|time=0.01s;;;0\n' "$now"
	printf 'COMMAND [%s] PROCESS_SERVICE_CHECK_RESULT;web1;Disk;1;DISK WARNING - free space: / 900 MB (8%%)|/=9100MB;9000;9500;0;10000\n' "$now"
	printf 'COMMAND [%s] PROCESS_SERVICE_CHECK_RESULT;web1;Load;2;CRITICAL - load average: 12.0, 9.1, 7.5 <script>alert(1)</script>\n' "$now"
	printf 'COMMAND [%s] PROCESS_SERVICE_CHECK_RESULT;db1;MySQL;2;CRITICAL - Can'"'"'t connect to MySQL server\n' "$now"
	printf 'COMMAND [%s] PROCESS_SERVICE_CHECK_RESULT;db1;Ping;3;UNKNOWN - plugin timed out\n' "$now"
	printf 'COMMAND [%s] PROCESS_SERVICE_CHECK_RESULT;v6host;HTTP;0;HTTP OK\n' "$now"
	printf '\n'
} | live >/dev/null

# Wait until every seeded result is visible.
for i in $(seq 1 150); do
	checked=$(printf 'GET services\nStats: has_been_checked = 1\n\n' | live 2>/dev/null || true)
	hosts=$(printf 'GET hosts\nStats: has_been_checked = 1\n\n' | live 2>/dev/null || true)

	if [ "$checked" = 6 ] && [ "$hosts" = 4 ]; then
		touch /var/cache/naemon/seeded
		exit 0
	fi
	sleep 0.2
done

echo 'npc-naemon-seed: the seeded results did not arrive' >&2
exit 1

#!/bin/sh
# Start Naemon in the foreground with Livestatus on TCP port 6557, or on the
# Unix socket /var/cache/naemon/live when NPC_LIVESTATUS_LISTEN=unix, and send
# the seed results once Livestatus answers.
set -eu

listen='inet_addr=0.0.0.0:6557'

if [ "${NPC_LIVESTATUS_LISTEN:-tcp}" = unix ]; then
	listen=/var/cache/naemon/live
	# Let the web server user of another container that mounts this
	# directory reach the socket.
	umask 0000
fi

printf 'broker_module=/usr/lib/naemon/naemon-livestatus/livestatus.so %s\nevent_broker_options=-1\n' "$listen" > /etc/naemon/module-conf.d/livestatus.cfg

rm -f /var/cache/naemon/seeded
/usr/local/bin/npc-naemon-seed &

exec naemon /etc/naemon/naemon.cfg

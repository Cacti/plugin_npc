# +-------------------------------------------------------------------------+
# | Copyright (C) 2004-2026 The Cacti Group                                 |
# |                                                                         |
# | This program is free software; you can redistribute it and/or           |
# | modify it under the terms of the GNU General Public License             |
# | as published by the Free Software Foundation; either version 2          |
# | of the License, or (at your option) any later version.                  |
# +-------------------------------------------------------------------------+

# Naemon 1.6.0 with the Livestatus module, for the end-to-end tests of the
# Livestatus backend. The packages come from the ConSol monitoring repository,
# which publishes Naemon for Debian 13 on amd64. The base image is pinned by
# digest, the repository key by its SHA-256 and the packages by version.
#
# Livestatus listens on TCP port 6557, or on the Unix socket
# /var/cache/naemon/live when NPC_LIVESTATUS_LISTEN=unix (see entrypoint.sh).
# seed.sh sends passive check results once Naemon is up, so the hosts and
# services in npc-test.cfg reach a fixed mix of states.

FROM debian:trixie-slim@sha256:8aa5a7bf5a1955bddbe7d74fcdd0b91ab30e74362a8b73af672b0481b35b44a0

ARG NAEMON_VERSION=1.6.0
ARG CONSOL_KEY_SHA256=4993c83fce13af6982be03d9ef51a51280fe25db691ea5dbba521dffe138de25

RUN apt-get update \
	&& apt-get install -y --no-install-recommends ca-certificates curl \
	&& curl -fsS https://labs.consol.de/repo/stable/monitoring-repo-consol-de-gpg-2026.asc -o /etc/apt/keyrings/consol.asc \
	&& echo "${CONSOL_KEY_SHA256}  /etc/apt/keyrings/consol.asc" | sha256sum -c - \
	&& echo 'deb [signed-by=/etc/apt/keyrings/consol.asc] https://labs.consol.de/repo/stable/debian trixie main' > /etc/apt/sources.list.d/consol.list \
	&& apt-get update \
	&& apt-get install -y --no-install-recommends \
		naemon-core=${NAEMON_VERSION} libnaemon=${NAEMON_VERSION} naemon-livestatus=${NAEMON_VERSION} \
	&& rm -rf /var/lib/apt/lists/* /etc/naemon/conf.d/*

COPY npc-test.cfg /etc/naemon/conf.d/npc-test.cfg
COPY seed.sh /usr/local/bin/npc-naemon-seed
COPY entrypoint.sh /usr/local/bin/npc-naemon

RUN chmod 755 /usr/local/bin/npc-naemon /usr/local/bin/npc-naemon-seed \
	&& mkdir -p /run/naemon /var/cache/naemon/checkresults \
	&& chown -R naemon:naemon /etc/naemon/module-conf.d /run/naemon /var/cache/naemon /var/lib/naemon /var/log/naemon

USER naemon

RUN naemon --verify-config /etc/naemon/naemon.cfg

EXPOSE 6557

HEALTHCHECK --interval=2s --timeout=2s --retries=30 CMD test -f /var/cache/naemon/seeded

ENTRYPOINT ["/usr/local/bin/npc-naemon"]

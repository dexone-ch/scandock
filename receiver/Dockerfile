# SPDX-FileCopyrightText: 2026 ScanDock contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
FROM debian:trixie-slim
RUN apt-get update \
	&& apt-get install -y --no-install-recommends ca-certificates openssl python3 samba samba-common-bin tini \
	&& rm -rf /var/lib/apt/lists/* \
	&& useradd --system --no-create-home --shell /usr/sbin/nologin scandock
COPY update.pem /opt/scandock/update.pem
COPY scandock_receiver /opt/scandock/scandock_receiver
# Raise SCANDOCK_BASE if a new receiver program needs something new from this image, together with __base__
ENV PYTHONPATH=/opt/scandock PYTHONDONTWRITEBYTECODE=1 PYTHONUNBUFFERED=1 SCANDOCK_BASE=1
VOLUME /var/lib/scandock
EXPOSE 445
HEALTHCHECK --interval=60s --start-period=60s CMD ["python3", "-m", "scandock_receiver.main", "health"]
ENTRYPOINT ["tini", "--", "python3", "-m", "scandock_receiver.main"]
CMD ["run", "--samba"]

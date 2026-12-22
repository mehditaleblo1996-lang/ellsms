FROM python:3.13-slim-bookworm
RUN apt-get update && apt-get install -y --no-install-recommends openssh-client passwd && rm -rf /var/lib/apt/lists/* \
 && groupadd --gid 10001 ellsms-collector \
 && useradd --uid 10001 --gid 10001 --create-home --home-dir /home/ellsms-collector --shell /usr/sbin/nologin --no-log-init ellsms-collector \
 && groupadd --gid 10002 ellsms-reader \
 && useradd --uid 10002 --gid 10002 --create-home --home-dir /home/ellsms-reader --shell /usr/sbin/nologin --no-log-init ellsms-reader \
 && chmod 0750 /home/ellsms-collector /home/ellsms-reader \
 && install -d -o 10001 -g 10001 -m 0755 /state /status
RUN python3 -m pip install --no-cache-dir --disable-pip-version-check --only-binary=:all: cryptography==50.0.0
WORKDIR /opt/monitor
COPY *.py *.sql routes.json ./
# Build gate: actually drop privileges to both runtime identities, resolve NSS, and exercise OpenSSH.
RUN python3 test_runtime_users.py
ENV PYTHONDONTWRITEBYTECODE=1 PYTHONUNBUFFERED=1
USER 10001:10001
CMD ["python3","collector.py"]

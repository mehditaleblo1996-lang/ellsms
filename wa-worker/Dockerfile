# WhatsApp service worker (docs/whatsapp-service.md). Node.js + Baileys; no browser. Talks to WhatsApp
# and to the shared MySQL database only. Runs as an unprivileged user and reads campaign media from the
# read-only mount of storage/whatsapp-media at /data/media.
FROM node:22-bookworm-slim
ENV NODE_ENV=production TZ=Asia/Tehran
WORKDIR /opt/wa-worker
COPY package.json package-lock.json ./
RUN npm ci --omit=dev --omit=peer --ignore-scripts --no-audit --no-fund && npm cache clean --force
COPY src ./src
USER node
HEALTHCHECK --interval=60s --timeout=10s --retries=3 CMD ["node", "src/healthcheck.js"]
# node as PID 1 receives SIGTERM directly and closes every connection cleanly (src/main.js).
ENTRYPOINT ["node", "src/main.js"]

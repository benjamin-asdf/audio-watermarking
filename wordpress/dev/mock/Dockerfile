FROM node:22-bookworm-slim
RUN apt-get update && apt-get install -y --no-install-recommends ffmpeg && rm -rf /var/lib/apt/lists/*
COPY server.mjs /srv/server.mjs
USER node
CMD ["node", "/srv/server.mjs"]

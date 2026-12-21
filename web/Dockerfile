# syntax=docker/dockerfile:1.7
# Imagen de la web de Gesfar (spec del hito 8, §4.1): Next.js en modo `standalone` sobre Node 22 LTS. Una sola imagen
# para staging y producción: API_URL, TURNSTILE_SITE_KEY, NEXTAUTH_* y FILES_ORIGIN llegan en ejecución, y
# src/instrumentation.ts impide arrancar sin una API_URL válida o con la clave de pruebas de Turnstile.

FROM node:22.24-bookworm-slim AS base
ENV NEXT_TELEMETRY_DISABLED=1 COREPACK_ENABLE_DOWNLOAD_PROMPT=0
# pnpm en la versión de `packageManager` (package.json).
RUN corepack enable
WORKDIR /app

FROM base AS deps
COPY package.json pnpm-lock.yaml pnpm-workspace.yaml ./
# sharp no ejecuta scripts de instalación (allowBuilds en pnpm-workspace.yaml): usa los binarios precompilados de
# @img/sharp-linux-* que pnpm elige para la plataforma de la imagen.
RUN --mount=type=cache,id=gesfar-web-pnpm,target=/pnpm-store \
    pnpm install --frozen-lockfile --store-dir /pnpm-store

FROM base AS build
COPY --from=deps /app/node_modules ./node_modules
COPY . .
# El repositorio aún no tiene `public/`: se crea vacío para que la etapa final siempre pueda copiarlo.
RUN mkdir -p public && pnpm build

FROM node:22.24-bookworm-slim AS runtime
ENV NODE_ENV=production PORT=3000 HOSTNAME=0.0.0.0 NEXT_TELEMETRY_DISABLED=1
WORKDIR /app
# Solo el servidor standalone, sus estáticos y public/. El código es de root (solo lectura para `node`); lo único
# escribible es la caché de Next (.next/cache, imágenes optimizadas).
COPY --from=build /app/.next/standalone ./
COPY --from=build /app/.next/static ./.next/static
COPY --from=build /app/public ./public
RUN mkdir -p .next/cache && chown node:node .next/cache
USER node
EXPOSE 3000
# Dokploy/Traefik no usan el healthcheck de la imagen; ops/dokploy/smoke.sh comprueba /login.
HEALTHCHECK NONE
# Al final, para no invalidar la caché de capas: versión de los avisos de errores (hito 8, §4.1).
ARG GIT_SHA=""
ENV APP_RELEASE=$GIT_SHA
CMD ["node", "server.js"]

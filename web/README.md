# Gesfar · web

Interfaz web de Gesfar (Next.js, MUI, TanStack Query y NextAuth).

Las reglas del proyecto, la arquitectura y los comandos están en el [`CLAUDE.md`](../CLAUDE.md) de la raíz del repositorio (apartado «Reglas de la web»).

Arranque rápido:

```bash
pnpm install
cp .env.example .env.local   # NEXT_PUBLIC_API_URL, NEXTAUTH_URL, NEXTAUTH_SECRET
pnpm dev
```

Comprobaciones antes de subir cambios: `pnpm lint && pnpm format:check && pnpm typecheck && pnpm test && pnpm build`.

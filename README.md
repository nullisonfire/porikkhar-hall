# Porikkhar Hall (পরীক্ষার হল)

MCQ exam platform for school classes, ICAB, ICMAB and university admission tests.
Bangla-first UI with English. See `docs/AUDIT.md` for the Phase 1 audit and
target architecture, and `docs/DEPLOY_CPANEL.md` for shared-cPanel deployment.

## Stack
- Laravel JSON API + MySQL/MariaDB on shared cPanel (single source of truth)
- React + TypeScript SPA (static, Cloudflare-cached)
- Cloudflare R2 (private uploads), Durable Objects WebSocket relay (support text chat)
- No Firebase.

## Layout
- `backend/` — Laravel API
- `frontend/` — React SPA
- `cloudflare/` — Durable Objects chat relay + R2 worker
- `docs/` — audit, deployment, architecture decisions

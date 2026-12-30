// Site/branding/maintenance payload parsing + pure helpers (fix batch
// 2026-12-29). Backend contract: GET /site ->
// { site:{name_bn/en,logo_url,favicon_url,og_image_url,seo_title_bn/en,
//   meta_description_bn/en,primary_color,accent_color,footer_text_bn/en,
//   footer_links[],social_links[],support_email,tagline_bn/en,
//   default_locale},
//   landing:{hero_* incl hero_cta_text_bn/en,hero_cta_url,
//   hero_cta_secondary_*,faq[],features[]},
//   maintenance:{enabled,active,message_bn/en,ends_at,starts_at,
//   server_time,timezone}, content_blocks[], policies[], flags{},
//   cache_version }
import { localized, str } from './adapters';
import { emptyAppearance, parseAppearance } from './appearance';
import type { AppearanceState } from './appearance';
import type { Rec } from './adapters';
import type { Locale } from '../i18n/messages';

export interface MaintenanceState {
  enabled: boolean;
  active: boolean;
  messageBn: string;
  messageEn: string;
  startsAt: string | null;
  endsAt: string | null;
  /** Server clock at payload time (ISO) + client receipt time (ms) —
   *  together they correct countdowns for client clock skew. */
  serverTime: string | null;
  receivedAt: number;
  timezone: string;
}

export interface SiteConfig {
  loaded: boolean;
  site: Rec;
  landing: Rec;
  maintenance: MaintenanceState;
  contentBlocks: Rec[];
  flags: Rec;
  cacheVersion: number;
  /** Root appearance: snowfall + active platform fonts (bn/en). */
  appearance: AppearanceState;
}

export const emptyMaintenance = (): MaintenanceState => ({
  enabled: false, active: false, messageBn: '', messageEn: '',
  startsAt: null, endsAt: null, serverTime: null,
  receivedAt: Date.now(), timezone: 'Asia/Dhaka',
});

export const emptySiteConfig = (): SiteConfig => ({
  loaded: false, site: {}, landing: {}, maintenance: emptyMaintenance(),
  contentBlocks: [], flags: {}, cacheVersion: 1,
  appearance: emptyAppearance(),
});

const asRec = (v: unknown): Rec =>
  (v && typeof v === 'object' && !Array.isArray(v) ? v as Rec : {});
const asList = (v: unknown): Rec[] =>
  (Array.isArray(v) ? v.filter((x) => x && typeof x === 'object') as Rec[] : []);

export function parseMaintenance(raw: unknown, receivedAt = Date.now()): MaintenanceState {
  const m = asRec(raw);
  const enabled = m.enabled === true || m.enabled === 1;
  // active is authoritative (window + auto-expire computed server-side);
  // fall back to enabled for older payloads without it.
  const active = typeof m.active === 'boolean' ? m.active : enabled;
  return {
    enabled,
    active,
    messageBn: str(m.message_bn),
    messageEn: str(m.message_en),
    startsAt: str(m.starts_at) || null,
    endsAt: str(m.ends_at) || null,
    serverTime: str(m.server_time) || null,
    receivedAt,
    timezone: str(m.timezone) || 'Asia/Dhaka',
  };
}

export function parseSiteConfig(raw: unknown, receivedAt = Date.now()): SiteConfig {
  const root = asRec(raw);
  const inner = asRec(root.data);
  const bag = Object.keys(asRec(root.site)).length || root.maintenance ? root : inner;
  return {
    loaded: true,
    site: asRec(bag.site),
    landing: asRec(bag.landing),
    maintenance: parseMaintenance(bag.maintenance, receivedAt),
    contentBlocks: asList(bag.content_blocks),
    flags: asRec(bag.flags),
    cacheVersion: Number(bag.cache_version) || 1,
    appearance: parseAppearance(bag),
  };
}

/** Milliseconds until maintenance ends, skew-corrected: server "now" is
 *  server_time + elapsed client time since receipt. Null = no end set
 *  (show "coming back soon"); <=0 = window over (auto-reload). */
export function maintenanceRemainingMs(
  m: MaintenanceState, nowMs = Date.now(),
): number | null {
  if (!m.endsAt) return null;
  const ends = Date.parse(m.endsAt);
  if (Number.isNaN(ends)) return null;
  const serverNow = m.serverTime && !Number.isNaN(Date.parse(m.serverTime))
    ? Date.parse(m.serverTime) + (nowMs - m.receivedAt)
    : nowMs;
  return ends - serverNow;
}

export interface CountdownParts { days: number; hours: number; minutes: number; seconds: number }
export function countdownParts(remainingMs: number): CountdownParts {
  const total = Math.max(0, Math.floor(remainingMs / 1000));
  return {
    days: Math.floor(total / 86400),
    hours: Math.floor((total % 86400) / 3600),
    minutes: Math.floor((total % 3600) / 60),
    seconds: total % 60,
  };
}

export const isStaffRole = (role: unknown): boolean =>
  role === 'admin' || role === 'root';

/** Branding field with locale fallback; '' when unset (caller falls back
 *  to i18n defaults). */
export const siteText = (site: Rec, base: string, locale: Locale): string =>
  localized(site, base, locale).trim();

const HEX = /^#[0-9a-fA-F]{6}$/;
export const validColor = (v: unknown): string | null =>
  (typeof v === 'string' && HEX.test(v.trim()) ? v.trim() : null);

/** Safe link target: same-site path or https URL only. */
export function safeHref(v: unknown): string | null {
  const s = str(v).trim();
  if (!s) return null;
  if (s.startsWith('/') && !s.startsWith('//')) return s;
  if (/^https:\/\//i.test(s)) return s;
  if (/^mailto:[^\s@]+@[^\s@]+$/i.test(s)) return s;
  return null;
}

export interface SiteLink { labelBn: string; labelEn: string; url: string; icon: string }
/** footer_links / social_links entries: {label_bn,label_en,url|href,icon?}
 *  (also tolerates {name_bn,name_en,link} and plain {label,url}). */
export function parseSiteLinks(raw: unknown): SiteLink[] {
  if (!Array.isArray(raw)) return [];
  const out: SiteLink[] = [];
  for (const item of raw) {
    const r = asRec(item);
    const url = safeHref(r.url ?? r.href ?? r.link);
    if (!url) continue;
    out.push({
      labelBn: str(r.label_bn ?? r.name_bn ?? r.label ?? r.name).trim(),
      labelEn: str(r.label_en ?? r.name_en ?? r.label ?? r.name).trim(),
      url,
      icon: str(r.icon ?? r.platform).trim().toLowerCase(),
    });
  }
  return out;
}
export const linkLabel = (l: SiteLink, locale: Locale): string =>
  (locale === 'bn' ? l.labelBn || l.labelEn : l.labelEn || l.labelBn) || l.url;

export interface FaqItem { qBn: string; qEn: string; aBn: string; aEn: string }
export function parseFaq(raw: unknown): FaqItem[] {
  if (!Array.isArray(raw)) return [];
  const out: FaqItem[] = [];
  for (const item of raw) {
    const r = asRec(item);
    const qBn = str(r.question_bn ?? r.q_bn ?? r.title_bn).trim();
    const qEn = str(r.question_en ?? r.q_en ?? r.title_en).trim();
    const aBn = str(r.answer_bn ?? r.a_bn ?? r.body_bn).trim();
    const aEn = str(r.answer_en ?? r.a_en ?? r.body_en).trim();
    if (qBn || qEn) out.push({ qBn, qEn, aBn, aEn });
  }
  return out;
}

export interface FeatureItem { titleBn: string; titleEn: string; bodyBn: string; bodyEn: string; icon: string }
export function parseFeatures(raw: unknown): FeatureItem[] {
  if (!Array.isArray(raw)) return [];
  const out: FeatureItem[] = [];
  for (const item of raw) {
    const r = asRec(item);
    const titleBn = str(r.title_bn ?? r.name_bn).trim();
    const titleEn = str(r.title_en ?? r.name_en).trim();
    if (!titleBn && !titleEn) continue;
    out.push({
      titleBn, titleEn,
      bodyBn: str(r.body_bn ?? r.description_bn).trim(),
      bodyEn: str(r.body_en ?? r.description_en).trim(),
      icon: str(r.icon).trim(),
    });
  }
  return out;
}

/** Landing content blocks for a section, in sort order. */
export function contentBlocksFor(blocks: Rec[], section: string): Rec[] {
  return blocks
    .filter((b) => str(b.section) === section && b.is_active !== false)
    .sort((a, b) => (Number(a.sort_order) || 0) - (Number(b.sort_order) || 0));
}

/** Safe same-site return target for auth redirects: internal path only,
 *  never an auth page itself (loop), never protocol-relative/external. */
export function safeReturnTo(raw: string | null | undefined): string | null {
  if (!raw) return null;
  let s = raw.trim();
  try { s = decodeURIComponent(s); } catch { return null; }
  if (!s.startsWith('/') || s.startsWith('//') || s.includes('\\')) return null;
  const pathOnly = s.split(/[?#]/)[0].replace(/\/+$/, '') || '/';
  if (['/login', '/register', '/forgot-password', '/reset-password', '/verify-email']
    .includes(pathOnly)) return null;
  return s;
}

/** Where a signed-in user lands from an auth page. */
export function authLandingPath(
  role: unknown, search: string,
): string {
  const params = new URLSearchParams(search.startsWith('?') ? search.slice(1) : search);
  const back = safeReturnTo(params.get('returnTo') ?? params.get('next'));
  if (back) return back;
  if (role === 'root') return '/root';
  if (role === 'admin') return '/admin';
  return '/dashboard';
}

export type MaintenanceDecision = 'screen' | 'staff-login' | 'app';
/** Maintenance routing: non-staff get the screen on EVERY route; the
 *  only reachable frontend route is unauthenticated /login (staff
 *  sign-in). Admin/root always get the normal app. */
export function maintenanceDecision(args: {
  active: boolean; role: unknown; pathname: string; signedIn: boolean;
}): MaintenanceDecision {
  if (!args.active || isStaffRole(args.role)) return 'app';
  if (args.pathname === '/login' && !args.signedIn) return 'staff-login';
  return 'screen';
}

export const AUTH_REDIRECT_PATHS = ['/login', '/register', '/forgot-password'];
/** Signed-in users hitting auth pages redirect to their landing —
 *  except a non-staff user during maintenance, who gets the screen. */
export function shouldRedirectFromAuth(args: {
  signedIn: boolean; pathname: string; maintenanceActive: boolean; role: unknown;
}): boolean {
  return args.signedIn
    && AUTH_REDIRECT_PATHS.includes(args.pathname)
    && (!args.maintenanceActive || isStaffRole(args.role));
}

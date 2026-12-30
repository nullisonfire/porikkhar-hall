// Fix batch 2026-12-29 frontend: maintenance gate/countdown, branding
// payload parsing, policy pending, announcement queues, auth redirect,
// typed AI errors.
import { describe, expect, it } from 'vitest';
import {
  authLandingPath, countdownParts, maintenanceDecision,
  maintenanceRemainingMs, parseFaq, parseFeatures, parseMaintenance,
  parseSiteConfig, parseSiteLinks, safeReturnTo, shouldRedirectFromAuth,
  siteText, validColor,
} from './site-config';
import { partitionAnnouncements, pendingPolicies, sortPolicies } from './announce-policy';
import { aiErrorText } from '../components/bulk-import';
import { ApiError } from './api';
import type { MessageKey } from '../i18n/messages';

describe('maintenance gate decision', () => {
  it('non-staff gets the screen on every route, incl. /root and /contact', () => {
    for (const pathname of ['/', '/dashboard', '/root', '/admin', '/contact', '/exam/1', '/register']) {
      expect(maintenanceDecision({
        active: true, role: 'student', pathname, signedIn: true,
      })).toBe('screen');
      expect(maintenanceDecision({
        active: true, role: undefined, pathname, signedIn: false,
      })).toBe('screen');
    }
  });
  it('unauthenticated /login stays reachable for staff sign-in', () => {
    expect(maintenanceDecision({
      active: true, role: undefined, pathname: '/login', signedIn: false,
    })).toBe('staff-login');
  });
  it('logged-in student on /login still gets the screen (logout offered)', () => {
    expect(maintenanceDecision({
      active: true, role: 'student', pathname: '/login', signedIn: true,
    })).toBe('screen');
  });
  it('admin and root bypass everywhere; inactive = app', () => {
    for (const role of ['admin', 'root']) {
      expect(maintenanceDecision({
        active: true, role, pathname: '/dashboard', signedIn: true,
      })).toBe('app');
    }
    expect(maintenanceDecision({
      active: false, role: 'student', pathname: '/', signedIn: false,
    })).toBe('app');
  });
});

describe('maintenance countdown (server_time skew correction)', () => {
  it('uses server clock, not a skewed client clock', () => {
    const receivedAt = 1_000_000;
    const m = parseMaintenance({
      enabled: true, active: true,
      ends_at: new Date(Date.parse('2026-12-29T12:10:00Z')).toISOString(),
      server_time: '2026-12-29T12:00:00Z', timezone: 'Asia/Dhaka',
    }, receivedAt);
    // Client clock is 5 minutes fast; 60s of client time has elapsed.
    const remaining = maintenanceRemainingMs(m, receivedAt + 60_000);
    expect(remaining).toBe(9 * 60_000);
    expect(countdownParts(remaining ?? 0)).toEqual({
      days: 0, hours: 0, minutes: 9, seconds: 0,
    });
  });
  it('no ends_at -> null (coming back soon); past ends_at -> <= 0', () => {
    const soon = parseMaintenance({ enabled: true, active: true, ends_at: null });
    expect(maintenanceRemainingMs(soon)).toBeNull();
    const over = parseMaintenance({
      enabled: true, active: true, ends_at: '2020-01-01T00:00:00Z',
      server_time: '2020-01-01T00:00:00Z',
    }, 0);
    expect(maintenanceRemainingMs(over, 0)).toBeLessThanOrEqual(0);
  });
  it('active flag is authoritative over enabled (auto-expire/scheduled)', () => {
    expect(parseMaintenance({ enabled: true, active: false }).active).toBe(false);
    expect(parseMaintenance({ enabled: true }).active).toBe(true);
  });
});

describe('branding payload', () => {
  const payload = {
    site: {
      name_bn: 'পরীক্ষার রুম', name_en: 'Exam Room',
      logo_url: 'https://cdn.example.com/logo.png',
      primary_color: '#123abc', accent_color: 'not-a-color',
      footer_links: [
        { label_bn: 'ব্লগ', label_en: 'Blog', url: 'https://example.com/blog' },
        { label_bn: 'খারাপ', label_en: 'Bad', url: 'javascript:alert(1)' },
        { label_en: 'Internal', url: '/plans' },
      ],
      social_links: [{ label_en: 'Facebook', url: 'https://facebook.com/x' }],
      support_email: 'help@example.com',
    },
    landing: {
      hero_cta_text_bn: 'শুরু করুন', hero_cta_text_en: 'Start',
      hero_cta_url: '/exam/setup',
      faq: [{ question_bn: 'প্রশ্ন', question_en: 'Q', answer_bn: 'উত্তর', answer_en: 'A' }],
      features: [{ title_bn: 'শিরোনাম', title_en: 'Title', body_en: 'Body', icon: 'target' }],
    },
    maintenance: { enabled: false, active: false },
    content_blocks: [
      { id: 2, section: 'landing', title_en: 'B', sort_order: 2, is_active: true },
      { id: 1, section: 'landing', title_en: 'A', sort_order: 1, is_active: true },
      { id: 3, section: 'footer', title_en: 'F', sort_order: 1, is_active: true },
    ],
    cache_version: 7,
  };
  it('parses site/landing/maintenance/blocks and localized name', () => {
    const cfg = parseSiteConfig(payload);
    expect(cfg.loaded).toBe(true);
    expect(siteText(cfg.site, 'name', 'bn')).toBe('পরীক্ষার রুম');
    expect(siteText(cfg.site, 'name', 'en')).toBe('Exam Room');
    expect(cfg.cacheVersion).toBe(7);
    expect(cfg.maintenance.active).toBe(false);
  });
  it('validates colours and link safety', () => {
    expect(validColor('#123abc')).toBe('#123abc');
    expect(validColor('red')).toBeNull();
    expect(validColor(null)).toBeNull();
    const links = parseSiteLinks(payload.site.footer_links);
    expect(links.map((l) => l.url)).toEqual(['https://example.com/blog', '/plans']);
  });
  it('faq/features JSON parses; empty means i18n fallback upstream', () => {
    expect(parseFaq(payload.landing.faq)[0].qBn).toBe('প্রশ্ন');
    expect(parseFeatures(payload.landing.features)[0].icon).toBe('target');
    expect(parseFaq([])).toEqual([]);
    expect(parseFeatures(undefined)).toEqual([]);
  });
});

describe('policy modal selection', () => {
  const rows = [
    { kind: 'refund', version: 2, requires_acceptance: true, accepted: false },
    { kind: 'terms', version: 3, requires_acceptance: true, accepted: true },
    { kind: 'privacy', version: 3, requires_acceptance: true, accepted: false },
    { kind: 'cookies', version: 1, requires_acceptance: false, accepted: false },
  ];
  it('orders terms/privacy/refund tabs', () => {
    expect(sortPolicies(rows).map((r) => r.kind))
      .toEqual(['terms', 'privacy', 'refund', 'cookies']);
  });
  it('pending = requires acceptance and not accepted at current version', () => {
    expect(pendingPolicies(rows).map((r) => r.kind)).toEqual(['privacy', 'refund']);
    // Version bump: accepted flips false server-side -> pending again.
    const bumped = rows.map((r) => (r.kind === 'terms'
      ? { ...r, version: 4, accepted: false } : r));
    expect(pendingPolicies(bumped).map((r) => r.kind))
      .toEqual(['terms', 'privacy', 'refund']);
  });
});

describe('announcement queues', () => {
  const items = [
    { id: 1, type: 'ticker', title_en: 'T1' },
    { id: 2, display_type: 'modal', title_en: 'M1' },
    { id: 3, type: 'banner', title_en: 'B1' },
    { id: 4, type: 'modal', title_en: 'M2', is_important: true },
    { id: 5, type: 'banner', title_en: 'gone', is_dismissed: true },
    { id: 6, type: 'ticker', title_en: 'expired', ends_at: '2020-01-01T00:00:00Z' },
    { id: 7, type: 'banner', title_en: 'dismissed locally' },
  ];
  it('partitions by type, important first, dismissed/expired excluded', () => {
    const q = partitionAnnouncements(items, new Set(['7']));
    expect(q.banner.map((a) => a.id)).toEqual([3]);
    expect(q.modal.map((a) => a.id)).toEqual([4, 2]);
    expect(q.ticker.map((a) => a.id)).toEqual([1]);
  });
  it('dismissing the modal head reveals the next modal, banner untouched', () => {
    const q = partitionAnnouncements(items, new Set(['7', '4']));
    expect(q.modal.map((a) => a.id)).toEqual([2]);
    expect(q.banner.map((a) => a.id)).toEqual([3]);
  });
});

describe('auth route guard', () => {
  it('signed-in users redirect from login/register/forgot', () => {
    for (const pathname of ['/login', '/register', '/forgot-password']) {
      expect(shouldRedirectFromAuth({
        signedIn: true, pathname, maintenanceActive: false, role: 'student',
      })).toBe(true);
    }
    expect(shouldRedirectFromAuth({
      signedIn: false, pathname: '/login', maintenanceActive: false, role: undefined,
    })).toBe(false);
    expect(shouldRedirectFromAuth({
      signedIn: true, pathname: '/dashboard', maintenanceActive: false, role: 'student',
    })).toBe(false);
  });
  it('during maintenance: staff redirect, student gets screen, guest login stays', () => {
    expect(shouldRedirectFromAuth({
      signedIn: true, pathname: '/login', maintenanceActive: true, role: 'admin',
    })).toBe(true);
    expect(shouldRedirectFromAuth({
      signedIn: true, pathname: '/login', maintenanceActive: true, role: 'student',
    })).toBe(false);
    expect(maintenanceDecision({
      active: true, role: undefined, pathname: '/login', signedIn: false,
    })).toBe('staff-login');
  });
  it('role-appropriate landing + safe returnTo/next only', () => {
    expect(authLandingPath('student', '')).toBe('/dashboard');
    expect(authLandingPath('admin', '')).toBe('/admin');
    expect(authLandingPath('root', '')).toBe('/root');
    expect(authLandingPath('student', '?returnTo=/plans')).toBe('/plans');
    expect(authLandingPath('student', '?next=/security')).toBe('/security');
    expect(authLandingPath('student', '?returnTo=https://evil.example')).toBe('/dashboard');
    expect(authLandingPath('student', '?returnTo=//evil.example')).toBe('/dashboard');
    expect(authLandingPath('student', '?returnTo=/login')).toBe('/dashboard');
    expect(safeReturnTo('/exam/setup?track=1')).toBe('/exam/setup?track=1');
    expect(safeReturnTo('javascript:alert(1)')).toBeNull();
  });
});

describe('typed AI errors', () => {
  const t = (key: MessageKey, params?: Record<string, string | number>) =>
    `${key}:${JSON.stringify(params ?? {})}`;
  it('ai_input_too_large carries max/received split guidance', () => {
    const e = new ApiError('ai_input_too_large', 'adm.import.aiTooLarge', 422,
      undefined, undefined,
      { error: { code: 'ai_input_too_large', max_chars: 20000, received_chars: 54321 } });
    const text = aiErrorText(t, 'en', e, 54321);
    expect(text).toContain('adm.import.aiTooLarge');
    expect(text).toContain('20,000');
    expect(text).toContain('54,321');
  });
  it('timeout/rate/unavailable/invalid map to their keys, never raw codes', () => {
    const cases: [string, MessageKey][] = [
      ['ai_timeout', 'adm.import.aiTimeout'],
      ['ai_rate_limited', 'adm.import.aiRateLimited'],
      ['ai_unavailable', 'adm.import.aiUnavailable'],
      ['ai_invalid_response', 'adm.import.aiInvalid'],
    ];
    for (const [code, key] of cases) {
      const e = new ApiError(code, key, 502);
      expect(aiErrorText(t, 'bn', e)).toContain(key);
    }
    const abort = new ApiError('network.timeout', 'error.timeout', 0);
    expect(aiErrorText(t, 'en', abort)).toContain('adm.import.aiTimeout');
  });
});

// Public surfaces (Slice A): landing, catalog drill-down
// (/catalog, /catalog/track/:id, /catalog/level/:id, /catalog/subject/:id),
// terms, privacy, contact, maintenance, 404. Live data from catalog API;
// honest empty/error states, never seed/demo fallback content.
import { useEffect, useMemo, useState } from 'react';
import type { FormEvent } from 'react';
import { useApp } from '../context/AppContext';
import { api, ApiError } from '../lib/api';
import { localized, num, str, unwrapList, unwrapRecord } from '../lib/adapters';
import type { Rec } from '../lib/adapters';
import {
  Badge, Button, EmptyState, ErrorState, PlanPrice, Reveal, Skeleton,
} from '../components/ui';
import { planPricing, planScopeLabel } from '../lib/plans';
import { Icon } from '../components/icons';
import type { IconName } from '../components/icons';
import { GateScreen } from '../components/shells';
import { MaintenanceScreen } from '../components/surfaces';
import { Turnstile, turnstileBlocksSubmit } from '../components/turnstile';
import type { TurnstileState } from '../components/turnstile';
import { formatNumber } from '../i18n/messages';
import {
  contentBlocksFor, parseFaq, parseFeatures, safeHref, siteText,
} from '../lib/site-config';
import type { MessageKey } from '../i18n/messages';

// --- Catalog tree (GET /catalog/tree, cached per session) -------------------
export interface TreeNode {
  id: number; name_bn: string; name_en: string; slug?: string | null;
  is_free?: boolean; unlocked?: boolean; question_count?: number;
  levels?: TreeNode[]; subjects?: TreeNode[]; chapters?: TreeNode[];
}
let treeCache: TreeNode[] | null = null;
let treeCacheOwner: string | null = null;
export function useCatalogTree() {
  const { me } = useApp();
  const owner = me ? String(me.user.id) : 'guest';
  const [tracks, setTracks] = useState<TreeNode[] | null>(
    treeCacheOwner === owner ? treeCache : null);
  const [error, setError] = useState<unknown>(null);
  const load = () => {
    setError(null);
    api<{ data: TreeNode[] }>('/catalog/tree')
      .then((d) => { treeCache = d.data ?? []; treeCacheOwner = owner; setTracks(treeCache); })
      .catch((e: unknown) => {
        // Older backend without /tree: assemble from the three listings.
        Promise.all([
          api<unknown>('/catalog/tracks?per_page=200'),
          api<unknown>('/catalog/levels?per_page=200'),
          api<unknown>('/catalog/subjects?per_page=200'),
        ]).then(([tr, lv, sb]) => {
          const levels = unwrapList(lv).items as Rec[];
          const subjects = unwrapList(sb).items as Rec[];
          treeCacheOwner = owner;
          treeCache = (unwrapList(tr).items as Rec[]).map((track) => ({
            ...(track as unknown as TreeNode),
            levels: levels.filter((l) => num(l.track_id) === num(track.id)).map((level) => ({
              ...(level as unknown as TreeNode),
              subjects: subjects.filter((s) => num(s.level_id) === num(level.id))
                .map((s) => ({ ...(s as unknown as TreeNode), chapters: [] })),
            })),
          }));
          setTracks(treeCache);
        }).catch(() => setError(e));
      });
  };
  // Entitlement is per-user: refetch when the signed-in user changes
  // (login, logout, plan purchase refresh) instead of serving the
  // previous owner's locked/unlocked flags all session.
  useEffect(() => { if (treeCacheOwner !== owner) load(); }, [owner]);
  return { tracks, error, reload: load };
}

/** Back-compat for older imports (ExamSetupPage): levels always present. */
export function useCatalog() {
  const { tracks, error, reload } = useCatalogTree();
  return {
    tracks: tracks?.map((t) => ({ ...t, levels: t.levels ?? [] })) ?? null,
    error, reload,
  };
}

const name = (n: TreeNode, locale: 'bn' | 'en') =>
  (locale === 'bn' ? n.name_bn || n.name_en : n.name_en || n.name_bn);
const countAll = (tracks: TreeNode[], key: 'levels' | 'subjects' | 'chapters'): number =>
  tracks.reduce((sum, t) => sum + (key === 'levels' ? (t.levels?.length ?? 0)
    : key === 'subjects' ? (t.levels ?? []).reduce((a, l) => a + (l.subjects?.length ?? 0), 0)
    : (t.levels ?? []).reduce((a, l) => a + (l.subjects ?? [])
      .reduce((b, s) => b + (s.chapters?.length ?? 0), 0), 0)), 0);
const FEATURE_ICONS: IconName[] = ['target', 'zap', 'rotateCcw', 'users', 'languages', 'gauge', 'sparkles', 'bookOpen', 'graduation', 'shield', 'checkCircle', 'timer'];
const TRACK_ICONS: IconName[] = ['sparkles', 'bookOpen', 'graduation', 'building', 'scale', 'target'];

// --- Landing ------------------------------------------------------------------
// Editorial hero + interactive product panel built from real UI patterns
// (illustrative question, no fake stats/testimonials), benefits, real
// catalog tracks, how-it-works, real plans, FAQ, CTA. No stock photos,
// no gradient bands.
function ProductPanel() {
  const { t, locale } = useApp();
  const [picked, setPicked] = useState(0);
  const fmt = (n: number) => formatNumber(locale, n);
  const options: MessageKey[] = [
    'landing.mock.opt1', 'landing.mock.opt2', 'landing.mock.opt3', 'landing.mock.opt4',
  ];
  const keys = ['A', 'B', 'C', 'D'];
  return (
    <div className="hero-mock">
      <div className="mock-bar">
        <span className="dots" aria-hidden="true"><i /><i /><i /></span>
        <span>{t('landing.mock.title')}</span>
        <span className="mock-live"><span className="dot" aria-hidden="true" />{t('landing.mock.live')}</span>
      </div>
      <div className="mock-body">
        <div className="mock-main">
          <div className="mock-qmeta">
            <span>{t('common.of', { a: fmt(3), b: fmt(10) })}</span>
            <span className="mock-timer"><Icon name="timer" size={15} />{fmt(14)}:{fmt(32)}</span>
          </div>
          <div className="progress" aria-hidden="true">
            <div style={{ transform: 'scaleX(0.3)' }} />
          </div>
          <p className="mock-question">{t('landing.mock.q')}</p>
          <div className="mock-options" role="radiogroup" aria-label={t('landing.mock.try')}>
            {options.map((key, i) => (
              <button key={key} type="button" role="radio" className="mock-option"
                aria-checked={picked === i} onClick={() => setPicked(i)}>
                <span className="key" aria-hidden="true">{keys[i]}</span>
                <span className="u-grow">{t(key)}</span>
                {picked === i && <Icon name="check" size={17} className="mock-check" />}
              </button>
            ))}
          </div>
        </div>
        <div className="mock-side" aria-hidden="true">
          <div>
            <p className="mock-label">{t('landing.mock.palette')}</p>
            <div className="mock-palette">
              {Array.from({ length: 10 }, (_, i) => (
                <span key={i} className={i < 2 ? 'done' : i === 2 ? 'current' : undefined}>
                  {fmt(i + 1)}
                </span>
              ))}
            </div>
          </div>
          <div>
            <p className="mock-label">{t('landing.mock.result')}</p>
            <div className="mock-result">
              <span className="icon-tile tone-success"><Icon name="checkCircle" size={20} /></span>
              <p className="mock-value">{t('landing.b2.title')}</p>
            </div>
          </div>
        </div>
      </div>
      <div className="mock-flow">
        <div className="mock-steps">
          {(['landing.mock.flow1', 'landing.mock.flow2', 'landing.mock.flow3'] as MessageKey[])
            .map((key, i) => (
              <span className="mock-step" key={key}>
                <Icon name={(['bookOpen', 'timer', 'rotateCcw'] as IconName[])[i]} size={17} />
                {t(key)}
              </span>
            ))}
        </div>
      </div>
    </div>
  );
}

export function LandingPage() {
  const { t, locale, navigate, me, site } = useApp();
  const { tracks, error, reload } = useCatalogTree();
  const [plans, setPlans] = useState<Rec[] | null>(null);
  const cms = site.landing;
  const heroTitle = siteText(cms, 'hero_title', locale);
  const heroSub = siteText(cms, 'hero_subtitle', locale);
  const heroImage = str(cms.hero_image_url).trim();
  const ctaText = siteText(cms, 'hero_cta_text', locale);
  const ctaUrl = safeHref(cms.hero_cta_url) ?? '/exam/setup';
  const cta2Text = siteText(cms, 'hero_cta_secondary_text', locale);
  const cta2Url = safeHref(cms.hero_cta_secondary_url) ?? '/catalog';
  const goCta = (url: string) => {
    if (url.startsWith('/')) navigate(url);
    else window.open(url, '_blank', 'noopener,noreferrer');
  };
  const cmsFeatures = parseFeatures(cms.features);
  const cmsFaq = parseFaq(cms.faq);
  const landingBlocks = contentBlocksFor(site.contentBlocks, 'landing');
  const [plansError, setPlansError] = useState<unknown>(null);
  useEffect(() => {
    api<unknown>('/catalog/plans?per_page=50')
      .then((d) => setPlans(unwrapList(d).items as Rec[]))
      .catch((e: unknown) => setPlansError(e));
  }, []);
  const fmt = (n: number) => formatNumber(locale, n);
  const benefits: { icon: IconName; title: MessageKey; body: MessageKey }[] = [
    { icon: 'target', title: 'landing.b1.title', body: 'landing.b1.body' },
    { icon: 'zap', title: 'landing.b2.title', body: 'landing.b2.body' },
    { icon: 'rotateCcw', title: 'landing.b3.title', body: 'landing.b3.body' },
    { icon: 'users', title: 'landing.b4.title', body: 'landing.b4.body' },
    { icon: 'languages', title: 'landing.b5.title', body: 'landing.b5.body' },
    { icon: 'gauge', title: 'landing.b6.title', body: 'landing.b6.body' },
  ];
  const faqs: [MessageKey, MessageKey][] = [
    ['landing.faq.q1', 'landing.faq.a1'], ['landing.faq.q2', 'landing.faq.a2'],
    ['landing.faq.q3', 'landing.faq.a3'], ['landing.faq.q4', 'landing.faq.a4'],
  ];
  const sortedPlans = useMemo(
    () => [...(plans ?? [])].sort((a, b) => num(a.sort_order) - num(b.sort_order)
      || planPricing(a).effective - planPricing(b).effective),
    [plans]);
  return (
    <div className="landing page">
      <section className="hero">
        <div className="wrap">
          <div className="hero-copy stagger">
            <span className="hero-pill"><Icon name="sparkles" size={14} />{t('landing.eyebrow')}</span>
            <h1>{heroTitle || <>{t('landing.hero.headline')} <span className="grad-text">{t('landing.hero.headline2')}</span></>}</h1>
            <p className="hero-sub">{heroSub || t('landing.hero.sub')}</p>
            <div className="hero-cta">
              <Button size="lg" icon="play" onClick={() => goCta(ctaUrl)}>
                {ctaText || t('landing.cta.start')}
              </Button>
              <Button size="lg" variant="secondary" iconEnd="arrowRight"
                onClick={() => goCta(cta2Url)}>
                {cta2Text || t('landing.cta.catalog')}
              </Button>
            </div>
            <p className="hero-trust"><Icon name="checkCircle" size={17} /><span>{t('landing.trust')}</span></p>
            {tracks && tracks.length > 0 && (
              <div className="hero-proof">
                <span><strong>{fmt(tracks.length)}</strong> {t('landing.stats.tracks')}</span>
                <span><strong>{fmt(countAll(tracks, 'levels'))}</strong> {t('landing.stats.levels')}</span>
                <span><strong>{fmt(countAll(tracks, 'subjects'))}</strong> {t('landing.stats.subjects')}</span>
                <span><strong>{fmt(countAll(tracks, 'chapters'))}</strong> {t('landing.stats.chapters')}</span>
              </div>
            )}
          </div>
          {heroImage ? (
            <Reveal className="u-mt-8">
              <img className="hero-image" src={heroImage} alt={t('landing.heroImageAlt')}
                loading="eager" decoding="async" />
            </Reveal>
          ) : (
            <Reveal className="u-mt-8">
              <div className="hero-mock-wrap"><ProductPanel /></div>
            </Reveal>
          )}
        </div>
      </section>

      <section className="section">
        <div className="wrap">
          <Reveal>
            <div className="section-head">
              <p className="eyebrow">{t('landing.benefits.eyebrow')}</p>
              <h2>{t('landing.benefits.title')}</h2>
            </div>
          </Reveal>
          <div className="grid cols-3">
            {cmsFeatures.length > 0
              ? cmsFeatures.map((f, i) => (
                <Reveal key={`${f.titleEn}-${i}`} delay={(i % 3) * 60}>
                  <article className="feature-card">
                    <span className="icon-tile" aria-hidden="true">
                      <Icon name={(FEATURE_ICONS.includes(f.icon as IconName)
                        ? f.icon : 'sparkles') as IconName} size={20} />
                    </span>
                    <h3>{locale === 'bn' ? f.titleBn || f.titleEn : f.titleEn || f.titleBn}</h3>
                    <p>{locale === 'bn' ? f.bodyBn || f.bodyEn : f.bodyEn || f.bodyBn}</p>
                  </article>
                </Reveal>
              ))
              : benefits.map((b, i) => (
                <Reveal key={b.title} delay={(i % 3) * 60}>
                  <article className="feature-card">
                    <span className="icon-tile" aria-hidden="true"><Icon name={b.icon} size={20} /></span>
                    <h3>{t(b.title)}</h3><p>{t(b.body)}</p>
                  </article>
                </Reveal>
              ))}
          </div>
        </div>
      </section>

      <section className="section alt">
        <div className="wrap">
          <Reveal>
            <div className="section-head">
              <p className="eyebrow">{t('landing.tracks.eyebrow')}</p>
              <h2>{t('landing.tracks.title')}</h2>
              <p>{t('landing.tracks.body')}</p>
            </div>
          </Reveal>
          {error ? <ErrorState error={error} onRetry={reload} />
            : !tracks ? <Skeleton rows={3} variant="cards" />
            : tracks.length === 0 ? (
              <EmptyState icon="layers" titleKey="landing.tracks.empty" bodyKey="common.empty.body" />
            ) : (
              <div className="grid cols-3">
                {tracks.map((track, i) => {
                  const levels = track.levels ?? [];
                  const free = levels.filter((l) => l.is_free).length;
                  return (
                    <Reveal key={track.id} delay={(i % 3) * 60}>
                      <article className="card track-card hover-lift">
                        <span className="icon-tile" aria-hidden="true">
                          <Icon name={TRACK_ICONS[i % TRACK_ICONS.length]} size={19} />
                        </span>
                        <h3>{name(track, locale)}</h3>
                        <div className="track-meta">
                          <Badge icon="graduation">{t('catalog.levels', { count: fmt(levels.length) })}</Badge>
                          <Badge icon="bookOpen">{t('catalog.subjectsCount', {
                            count: fmt(levels.reduce((a, l) => a + (l.subjects?.length ?? 0), 0)),
                          })}</Badge>
                          {free > 0 && <Badge tone="success" icon="zap">{t('landing.stats.free')}: {fmt(free)}</Badge>}
                        </div>
                        <Button variant="secondary" iconEnd="arrowRight"
                          onClick={() => navigate(`/catalog/track/${track.id}`)}>
                          {t('catalog.browse')}
                        </Button>
                      </article>
                    </Reveal>
                  );
                })}
              </div>
            )}
        </div>
      </section>

      <section className="section">
        <div className="wrap">
          <Reveal>
            <div className="section-head">
              <p className="eyebrow">{t('landing.how.eyebrow')}</p>
              <h2>{t('landing.how.title')}</h2>
            </div>
          </Reveal>
          <div className="grid cols-3">
            {([
              ['landing.how.s1.title', 'landing.how.s1.body'],
              ['landing.how.s2.title', 'landing.how.s2.body'],
              ['landing.how.s3.title', 'landing.how.s3.body'],
            ] as [MessageKey, MessageKey][]).map(([title, body], i) => (
              <Reveal key={title} delay={i * 60}>
                <article className="how-card">
                  <span className="how-num" aria-hidden="true">0{fmt(i + 1)}</span>
                  <h3>{t(title)}</h3><p>{t(body)}</p>
                </article>
              </Reveal>
            ))}
          </div>
        </div>
      </section>

      <section className="section alt">
        <div className="wrap">
          <Reveal>
            <div className="section-head center">
              <p className="eyebrow">{t('landing.pricing.eyebrow')}</p>
              <h2>{t('landing.pricing.title')}</h2>
              <p>{t('landing.pricing.body')}</p>
            </div>
          </Reveal>
          {plansError ? <ErrorState error={plansError} onRetry={() => window.location.reload()} />
            : !plans ? <Skeleton rows={3} variant="cards" />
            : sortedPlans.length === 0 ? (
              <EmptyState icon="card" titleKey="landing.pricing.empty" bodyKey="landing.pricing.body" />
            ) : (
              <div className="grid cols-3">
                {sortedPlans.slice(0, 6).map((plan, i) => (
                  <Reveal key={str(plan.id)} delay={(i % 3) * 60}>
                    <article className={`card price-card hover-lift${i === 1 ? ' popular' : ''}`}>
                      {i === 1 && <span className="badge pop-badge">{t('landing.pricing.popular')}</span>}
                      <p className="u-row u-mt-0">
                        <Badge>{planScopeLabel(plan, locale, t('plans.scopeFull'), t('plans.scopeLevel'))}</Badge>
                      </p>
                      <h3>{localized(plan, 'name', locale)}</h3>
                      <PlanPrice plan={plan} />
                      <p className="muted">{t('landing.pricing.perDays', { days: fmt(num(plan.duration_days)) })}</p>
                      <Button variant={i === 1 ? 'primary' : 'secondary'}
                        onClick={() => navigate(me ? '/plans' : '/register')}>
                        {t('landing.pricing.choose')}
                      </Button>
                    </article>
                  </Reveal>
                ))}
              </div>
            )}
          <p className="u-center u-mt-6">
            <Button variant="ghost" iconEnd="arrowRight" onClick={() => navigate('/plans')}>
              {t('landing.pricing.all')}
            </Button>
          </p>
        </div>
      </section>

      <section className="section">
        <div className="wrap">
          <Reveal>
            <div className="section-head center">
              <p className="eyebrow">{t('landing.faq.eyebrow')}</p>
              <h2>{t('landing.faq.title')}</h2>
            </div>
          </Reveal>
          <div className="faq">
            {cmsFaq.length > 0
              ? cmsFaq.map((f, i) => (
                <details key={`${f.qEn}-${i}`}>
                  <summary>
                    {locale === 'bn' ? f.qBn || f.qEn : f.qEn || f.qBn}
                    <Icon name="chevronDown" size={18} />
                  </summary>
                  <p>{locale === 'bn' ? f.aBn || f.aEn : f.aEn || f.aBn}</p>
                </details>
              ))
              : faqs.map(([q, a]) => (
                <details key={q}>
                  <summary>{t(q)}<Icon name="chevronDown" size={18} /></summary>
                  <p>{t(a)}</p>
                </details>
              ))}
          </div>
        </div>
      </section>

      {landingBlocks.length > 0 && (
        <section className="section">
          <div className="wrap">
            <div className="grid cols-2">
              {landingBlocks.map((b) => (
                <Reveal key={str(b.id ?? b.key)}>
                  <article className="card content-block">
                    <h3>{localized(b, 'title', locale)}</h3>
                    {localized(b, 'body', locale).split(/\n{2,}/).map((p, i) => (
                      <p key={i} className="muted u-mt-2">{p}</p>
                    ))}
                  </article>
                </Reveal>
              ))}
            </div>
          </div>
        </section>
      )}

      <section className="section u-pt-0">
        <div className="wrap">
          <Reveal>
            <div className="cta-band">
              <h2>{t('landing.cta.title')}</h2>
              <p>{t('landing.cta.body')}</p>
              <div className="hero-cta u-row u-mt-0 u-justify-center">
                <Button size="lg" icon="play" onClick={() => goCta(ctaUrl)}>
                  {ctaText || t('landing.cta.start')}
                </Button>
                {!me && (
                  <Button size="lg" variant="secondary" onClick={() => navigate('/register')}>
                    {t('landing.cta.register')}
                  </Button>
                )}
              </div>
            </div>
          </Reveal>
        </div>
      </section>
    </div>
  );
}

// --- Catalog drill-down ---------------------------------------------------------
function Crumbs({ trail }: { trail: { href?: string; label: string }[] }) {
  const { t, navigate } = useApp();
  return (
    <nav className="crumbs" aria-label={t('catalog.eyebrow')}>
      <a href="/catalog" onClick={(e) => { e.preventDefault(); navigate('/catalog'); }}>
        <Icon name="bookOpen" size={16} />{t('catalog.title')}
      </a>
      {trail.map((c, i) => (
        <span key={i} className="side-group">
          <Icon name="chevronRight" size={15} aria-hidden="true" />
          {c.href ? (
            <a href={c.href} onClick={(e) => { e.preventDefault(); navigate(c.href as string); }}>{c.label}</a>
          ) : <span aria-current="page">{c.label}</span>}
        </span>
      ))}
    </nav>
  );
}

export function CatalogPage() {
  const { t, locale, navigate, path } = useApp();
  const { tracks, error, reload } = useCatalogTree();
  const [query, setQuery] = useState('');
  const fmt = (n: number) => formatNumber(locale, n);
  const seg = path.split('?')[0].split('/').filter(Boolean); // catalog[/track|level|subject/id]
  const kind = seg[1]; const id = Number(seg[2]);

  const found = useMemo(() => {
    if (!tracks || !kind) return null;
    for (const track of tracks) {
      if (kind === 'track' && track.id === id) return { track };
      for (const level of track.levels ?? []) {
        if (kind === 'level' && level.id === id) return { track, level };
        for (const subject of level.subjects ?? []) {
          if (kind === 'subject' && subject.id === id) return { track, level, subject };
        }
      }
    }
    return undefined;
  }, [tracks, kind, id]);

  if (error) return <div className="page"><ErrorState error={error} onRetry={reload} /></div>;
  if (!tracks) return <div className="page"><Skeleton rows={4} variant="cards" /></div>;

  const lockBadge = (level: TreeNode) => level.is_free
    ? <Badge tone="success" icon="zap">{t('common.free')}</Badge>
    : level.unlocked
      ? <Badge tone="success" icon="unlock">{t('catalog.unlocked')}</Badge>
      : <Badge tone="warning" icon="lock">{t('catalog.locked')}</Badge>;

  // Subject detail: chapters
  if (kind === 'subject') {
    if (!found?.subject) return <NotFoundPage />;
    const { track, level, subject } = found as { track: TreeNode; level: TreeNode; subject: TreeNode };
    const chapters = subject.chapters ?? [];
    return (
      <div className="page">
        <Crumbs trail={[
          { href: `/catalog/track/${track.id}`, label: name(track, locale) },
          { href: `/catalog/level/${level.id}`, label: name(level, locale) },
          { label: name(subject, locale) },
        ]} />
        <header className="page-head">
          <div>
            <p className="eyebrow">{t('catalog.subjectDetail')}</p>
            <h1>{name(subject, locale)}</h1>
            <p className="muted">{t('catalog.chaptersCount', { count: fmt(chapters.length) })} · {lockBadge(level)}</p>
          </div>
          <Button icon="play" onClick={() => navigate(
            `/exam/setup?track=${track.id}&level=${level.id}&subject=${subject.id}`)}>
            {t('catalog.start')}
          </Button>
        </header>
        {chapters.length === 0
          ? <EmptyState icon="list" titleKey="catalog.noChapters" bodyKey="common.empty.body" />
          : (
            <div className="row-list stagger">
              {chapters.map((ch, i) => (
                <div className="chapter-row" key={ch.id}>
                  <span className="icon-tile" aria-hidden="true"><strong>{fmt(i + 1)}</strong></span>
                  <div className="row-main u-break-anywhere">
                    <strong>{name(ch, locale)}</strong>
                    {typeof ch.question_count === 'number' && (
                      <span>{t('catalog.questionsCount', { count: fmt(ch.question_count) })}</span>
                    )}
                  </div>
                  {level.unlocked || level.is_free ? (
                    <Button size="sm" icon="play" onClick={() => navigate(
                      `/exam/setup?track=${track.id}&level=${level.id}&subject=${subject.id}&chapter=${ch.id}`)}>
                      {t('catalog.startChapter')}
                    </Button>
                  ) : (
                    <Button size="sm" variant="secondary" icon="lock" onClick={() => navigate('/plans')}>
                      {t('catalog.unlock')}
                    </Button>
                  )}
                </div>
              ))}
            </div>
          )}
      </div>
    );
  }

  // Level detail: subjects
  if (kind === 'level') {
    if (!found?.level) return <NotFoundPage />;
    const { track, level } = found as { track: TreeNode; level: TreeNode };
    const subjects = level.subjects ?? [];
    return (
      <div className="page">
        <Crumbs trail={[
          { href: `/catalog/track/${track.id}`, label: name(track, locale) },
          { label: name(level, locale) },
        ]} />
        <header className="page-head">
          <div>
            <p className="eyebrow">{t('catalog.levelDetail')}</p>
            <h1>{name(level, locale)}</h1>
            <p className="muted">{t('catalog.subjectsCount', { count: fmt(subjects.length) })} · {lockBadge(level)}</p>
          </div>
          {level.unlocked || level.is_free ? (
            <Button icon="play" onClick={() => navigate(`/exam/setup?track=${track.id}&level=${level.id}`)}>
              {t('catalog.startLevel')}
            </Button>
          ) : (
            <Button variant="secondary" icon="lock" onClick={() => navigate('/plans')}>
              {t('catalog.unlock')}
            </Button>
          )}
        </header>
        {subjects.length === 0
          ? <EmptyState icon="bookOpen" titleKey="catalog.noSubjects" bodyKey="common.empty.body" />
          : (
            <div className="grid cols-2 stagger">
              {subjects.map((subject) => (
                <a key={subject.id} className="subject-row" href={`/catalog/subject/${subject.id}`}
                  onClick={(e) => { e.preventDefault(); navigate(`/catalog/subject/${subject.id}`); }}>
                  <span className="icon-tile" aria-hidden="true">
                    <Icon name="book" size={21} />
                  </span>
                  <div className="row-main">
                    <strong>{name(subject, locale)}</strong>
                    <span>{t('catalog.chaptersCount', { count: fmt(subject.chapters?.length ?? 0) })}</span>
                  </div>
                  <Icon name="chevronRight" size={20} />
                </a>
              ))}
            </div>
          )}
      </div>
    );
  }

  // Track detail: levels
  if (kind === 'track') {
    if (!found?.track) return <NotFoundPage />;
    const { track } = found as { track: TreeNode };
    const levels = track.levels ?? [];
    return (
      <div className="page">
        <Crumbs trail={[{ label: name(track, locale) }]} />
        <header className="page-head">
          <div>
            <p className="eyebrow">{t('catalog.eyebrow')}</p>
            <h1>{name(track, locale)}</h1>
            <p className="muted">{t('catalog.levels', { count: fmt(levels.length) })}</p>
          </div>
          <Button icon="play" onClick={() => navigate(`/exam/setup?track=${track.id}`)}>
            {t('catalog.start')}
          </Button>
        </header>
        {levels.length === 0
          ? <EmptyState icon="graduation" titleKey="catalog.noLevels" bodyKey="common.empty.body" />
          : (
            <div className="row-list stagger">
              {levels.map((level) => (
                <a key={level.id} className="level-row" href={`/catalog/level/${level.id}`}
                  onClick={(e) => { e.preventDefault(); navigate(`/catalog/level/${level.id}`); }}>
                  <span className="icon-tile" aria-hidden="true"><Icon name="graduation" size={21} /></span>
                  <div className="row-main">
                    <strong>{name(level, locale)}</strong>
                    <span>{t('catalog.subjectsCount', { count: fmt(level.subjects?.length ?? 0) })}</span>
                  </div>
                  {lockBadge(level)}
                  <Icon name="chevronRight" size={20} />
                </a>
              ))}
            </div>
          )}
      </div>
    );
  }

  // Catalog home: search + track cards
  const q = query.trim().toLowerCase();
  const visible = q
    ? tracks.filter((track) => [track, ...(track.levels ?? []),
      ...(track.levels ?? []).flatMap((l) => l.subjects ?? [])]
      .some((n) => n.name_bn.toLowerCase().includes(q) || n.name_en.toLowerCase().includes(q)))
    : tracks;
  return (
    <div className="page">
      <header className="page-head">
        <div>
          <p className="eyebrow">{t('catalog.eyebrow')}</p>
          <h1>{t('catalog.title')}</h1>
          <p className="muted">{t('catalog.body')}</p>
        </div>
      </header>
      <div className="catalog-tools">
        <div className="search-box u-min-w-0">
          <Icon name="search" size={19} />
          <input className="input" type="search" value={query}
            aria-label={t('common.search')} placeholder={t('catalog.searchPlaceholder')}
            onChange={(e) => setQuery(e.target.value)} />
        </div>
        <Badge icon="layers">
          {q
            ? t('catalog.filteredCount', { shown: fmt(visible.length), total: fmt(tracks.length) })
            : `${t('catalog.allTracks')}: ${fmt(tracks.length)}`}
        </Badge>
      </div>
      {visible.length === 0
        ? (
          <EmptyState icon="search" titleKey="catalog.noResults"
            bodyKey="catalog.noResultsBody"
            action={q ? (
              <Button variant="secondary" icon="x" onClick={() => setQuery('')}>
                {t('catalog.clearSearch')}
              </Button>
            ) : undefined} />
        )
        : (
          <div className="grid cols-3 stagger">
            {visible.map((track, i) => {
              const levels = track.levels ?? [];
              return (
                <article className="card track-card hover-lift" key={track.id}>
                  <span className="icon-tile big" aria-hidden="true">
                    <Icon name={TRACK_ICONS[i % TRACK_ICONS.length]} size={27} />
                  </span>
                  <h3>{name(track, locale)}</h3>
                  <div className="track-meta">
                    <Badge icon="graduation">{t('catalog.levels', { count: fmt(levels.length) })}</Badge>
                    <Badge icon="bookOpen">{t('catalog.subjectsCount', {
                      count: fmt(levels.reduce((a, l) => a + (l.subjects?.length ?? 0), 0)),
                    })}</Badge>
                    {levels.some((l) => l.is_free) && <Badge tone="success" icon="zap">{t('common.free')}</Badge>}
                  </div>
                  <div className="u-row">
                    <Button variant="secondary" onClick={() => navigate(`/catalog/track/${track.id}`)}>
                      {t('catalog.browse')}
                    </Button>
                    <Button icon="play" onClick={() => navigate(`/exam/setup?track=${track.id}`)}>
                      {t('catalog.start')}
                    </Button>
                  </div>
                </article>
              );
            })}
          </div>
        )}
    </div>
  );
}

// --- Terms / privacy ------------------------------------------------------------
function PolicyPage({ kind }: { kind: 'terms' | 'privacy' | 'refund' }) {
  const { t, locale } = useApp();
  const [remote, setRemote] = useState<Rec | null>(null);
  useEffect(() => {
    // Backend policy versions (B2) when available; built-in text otherwise.
    api<unknown>(`/policies/${kind}`)
      .then((d) => setRemote(unwrapRecord(d, 'policy', 'data')))
      .catch(() => setRemote(null));
  }, [kind]);
  const remoteBody = remote ? localized(remote, 'body', locale) : '';
  const paras: MessageKey[] = kind === 'terms'
    ? ['policy.terms.b1', 'policy.terms.b2', 'policy.terms.b3']
    : kind === 'refund'
      ? ['policy.refund.b1', 'policy.refund.b2', 'policy.refund.b3']
      : ['policy.privacy.b1', 'policy.privacy.b2', 'policy.privacy.b3'];
  const remoteTitle = remote ? localized(remote, 'title', locale) : '';
  return (
    <div className="page prose">
      <p className="eyebrow">{t('footer.legal')}</p>
      <h1 className="policy-title">
        {remoteTitle || t(kind === 'terms' ? 'policy.terms.title'
          : kind === 'refund' ? 'policy.refund.title' : 'policy.privacy.title')}
      </h1>
      {!!remote?.updated_at && (
        <p className="muted">{t('policy.updated', {
          date: new Intl.DateTimeFormat(locale === 'bn' ? 'bn-BD' : 'en-GB',
            { dateStyle: 'long' }).format(new Date(str(remote.updated_at))),
        })}</p>
      )}
      {remoteBody
        ? remoteBody.split(/\n{2,}/).map((p, i) => <p key={i}>{p}</p>)
        : paras.map((key) => <p key={key}>{t(key)}</p>)}
    </div>
  );
}
export function TermsPage() { return <PolicyPage kind="terms" />; }
export function PrivacyPage() { return <PolicyPage kind="privacy" />; }
export function RefundPage() { return <PolicyPage kind="refund" />; }

// --- Contact ---------------------------------------------------------------------
export function ContactPage() {
  const { t, me, navigate, site } = useApp();
  const supportEmail = str(site.site.support_email).trim();
  const [form, setForm] = useState({ name: me?.user.name ?? '', email: me?.user.email ?? '', subject: '', message: '' });
  const [state, setState] = useState<'idle' | 'busy' | 'sent' | 'unavailable' | 'error'>('idle');
  const [error, setError] = useState<ApiError | null>(null);
  const [captchaToken, setCaptchaToken] = useState<string | null>(null);
  const [captchaState, setCaptchaState] = useState<TurnstileState>('pending');
  const [captchaReset, setCaptchaReset] = useState(0);
  async function onSubmit(e: FormEvent) {
    e.preventDefault();
    // Field validation FIRST, captcha second (QA): a captcha-disabled
    // submit button previously swallowed native validation entirely.
    const formEl = e.currentTarget as HTMLFormElement;
    if (!formEl.checkValidity()) { formEl.reportValidity(); return; }
    if (turnstileBlocksSubmit(captchaState)) {
      setError(new ApiError('captcha_failed', 'error.captcha', 422));
      setState('error');
      return;
    }
    setState('busy'); setError(null);
    try {
      await api('/contact', {
        method: 'POST',
        body: {
          name: form.name, email: form.email, subject: form.subject,
          body: form.message, 'cf-turnstile-response': captchaToken ?? undefined,
        },
      });
      setState('sent');
    } catch (err) {
      const apiErr = err instanceof ApiError ? err : null;
      setCaptchaReset((n) => n + 1); // token is single-use
      if (apiErr && (apiErr.status === 404 || apiErr.status === 405)) setState('unavailable');
      else { setError(apiErr); setState('error'); }
    }
  }
  const set = (k: keyof typeof form) => (e: { target: { value: string } }) =>
    setForm((f) => ({ ...f, [k]: e.target.value }));
  return (
    <div className="page">
      <header className="page-head">
        <div>
          <p className="eyebrow">{t('nav.contact')}</p>
          <h1>{t('contact.title')}</h1>
          <p className="muted">{t('contact.body')}</p>
        </div>
      </header>
      <div className="contact-grid">
        <div className="card">
          {state === 'sent' ? (
            <div className="empty-state" role="status">
              <span className="icon-tile tone-success big" aria-hidden="true"><Icon name="checkCircle" size={28} /></span>
              <h2>{t('contact.sent')}</h2>
              <Button onClick={() => navigate('/')}>{t('nav.home')}</Button>
            </div>
          ) : (
            <form onSubmit={onSubmit}>
              {state === 'unavailable' && (
                <div className="alert warn" role="alert"><Icon name="alert" size={19} /><span>{t('contact.unavailable')}</span></div>
              )}
              {state === 'error' && error && (
                <div className="alert error" role="alert"><Icon name="alert" size={19} /><span>{t(error.messageKey)}</span></div>
              )}
              <label className="field"><span>{t('auth.name')}</span>
                <input value={form.name} onChange={set('name')} required autoComplete="name" /></label>
              <label className="field"><span>{t('auth.email')}</span>
                <input type="email" value={form.email} onChange={set('email')} required autoComplete="email" /></label>
              <label className="field"><span>{t('contact.subject')}</span>
                <input value={form.subject} onChange={set('subject')} required minLength={3} maxLength={190} /></label>
              <label className="field"><span>{t('contact.message')}</span>
                <textarea value={form.message} onChange={set('message')} required minLength={10} maxLength={5000} /></label>
              <Turnstile onToken={setCaptchaToken} onStateChange={setCaptchaState}
                resetSignal={captchaReset} />
              <Button type="submit" size="lg" icon="send" loading={state === 'busy'} className="u-full">
                {t('contact.send')}
              </Button>
            </form>
          )}
        </div>
        <div className="u-stack-4">
          <article className="card stat-card">
            <span className="icon-tile" aria-hidden="true"><Icon name="headset" size={22} /></span>
            <div>
              <p className="stat-label">{t('support.title')}</p>
              <p className="muted u-mt-2">{t('support.body')}</p>
              {supportEmail && (
                <p className="u-mt-2">
                  <span className="muted">{t('footer.email')}:</span>{' '}
                  <a href={`mailto:${supportEmail}`}>{supportEmail}</a>
                </p>
              )}
              <Button size="sm" variant="secondary" onClick={() => navigate('/support')}>{t('nav.support')}</Button>
            </div>
          </article>
        </div>
      </div>
    </div>
  );
}

// --- Maintenance / 404 -------------------------------------------------------------
export function MaintenancePage() {
  const { site } = useApp();
  return <MaintenanceScreen maintenance={site.maintenance} />;
}

export function NotFoundPage() {
  const { t, navigate } = useApp();
  return (
    <GateScreen icon="search" titleKey="gate.notFound.title" body={t('gate.notFound.body')}
      actions={(
        <>
          <Button icon="home" onClick={() => navigate('/')}>{t('nav.home')}</Button>
          <Button variant="secondary" icon="bookOpen" onClick={() => navigate('/catalog')}>{t('nav.classes')}</Button>
        </>
      )} />
  );
}

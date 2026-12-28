// Public surfaces (Slice A): landing, catalog drill-down
// (/catalog, /catalog/track/:id, /catalog/level/:id, /catalog/subject/:id),
// terms, privacy, contact, maintenance, 404. Live data from catalog API;
// honest empty/error states, never seed/demo fallback content.
import { useEffect, useMemo, useState } from 'react';
import type { FormEvent } from 'react';
import { useApp } from '../context/AppContext';
import { api, ApiError } from '../lib/api';
import { formatMoney, localized, num, str, unwrapList, unwrapRecord } from '../lib/adapters';
import type { Rec } from '../lib/adapters';
import { Badge, Button, EmptyState, ErrorState, Reveal, Skeleton } from '../components/ui';
import { Icon } from '../components/icons';
import type { IconName } from '../components/icons';
import { GateScreen } from '../components/shells';
import { formatNumber } from '../i18n/messages';
import type { MessageKey } from '../i18n/messages';

// --- Catalog tree (GET /catalog/tree, cached per session) -------------------
export interface TreeNode {
  id: number; name_bn: string; name_en: string; slug?: string | null;
  is_free?: boolean; question_count?: number;
  levels?: TreeNode[]; subjects?: TreeNode[]; chapters?: TreeNode[];
}
let treeCache: TreeNode[] | null = null;
export function useCatalogTree() {
  const [tracks, setTracks] = useState<TreeNode[] | null>(treeCache);
  const [error, setError] = useState<unknown>(null);
  const load = () => {
    setError(null);
    api<{ data: TreeNode[] }>('/catalog/tree')
      .then((d) => { treeCache = d.data ?? []; setTracks(treeCache); })
      .catch((e: unknown) => {
        // Older backend without /tree: assemble from the three listings.
        Promise.all([
          api<unknown>('/catalog/tracks?per_page=200'),
          api<unknown>('/catalog/levels?per_page=200'),
          api<unknown>('/catalog/subjects?per_page=200'),
        ]).then(([tr, lv, sb]) => {
          const levels = unwrapList(lv).items as Rec[];
          const subjects = unwrapList(sb).items as Rec[];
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
  useEffect(() => { if (!treeCache) load(); }, []);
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
const TRACK_GRADS = ['grad-teal', 'grad-blue', 'grad-violet', 'grad-amber', 'grad-navy'] as const;
const TRACK_ICONS: IconName[] = ['sparkles', 'bookOpen', 'graduation', 'building', 'scale', 'target'];

// --- Landing ------------------------------------------------------------------
export function LandingPage() {
  const { t, locale, navigate, me } = useApp();
  const { tracks, error, reload } = useCatalogTree();
  const [plans, setPlans] = useState<Rec[] | null>(null);
  const [cms, setCms] = useState<Rec | null>(null);
  useEffect(() => {
    api<unknown>('/site')
      .then((d) => setCms((unwrapRecord(d).landing ?? null) as Rec | null))
      .catch(() => setCms(null));
  }, []);
  const heroTitle = cms ? localized(cms, 'hero_title', locale) : '';
  const heroSub = cms ? localized(cms, 'hero_subtitle', locale) : '';
  const [plansError, setPlansError] = useState<unknown>(null);
  useEffect(() => {
    api<unknown>('/catalog/plans?per_page=50')
      .then((d) => setPlans(unwrapList(d).items as Rec[]))
      .catch((e: unknown) => setPlansError(e));
  }, []);
  const fmt = (n: number) => formatNumber(locale, n);
  const stats: { icon: IconName; value: number | null; labelKey: MessageKey }[] = [
    { icon: 'layers', value: tracks?.length ?? null, labelKey: 'landing.stats.tracks' },
    { icon: 'graduation', value: tracks ? countAll(tracks, 'levels') : null, labelKey: 'landing.stats.levels' },
    { icon: 'bookOpen', value: tracks ? countAll(tracks, 'subjects') : null, labelKey: 'landing.stats.subjects' },
    { icon: 'list', value: tracks ? countAll(tracks, 'chapters') : null, labelKey: 'landing.stats.chapters' },
  ];
  const features: { icon: IconName; title: MessageKey; body: MessageKey }[] = [
    { icon: 'shield', title: 'landing.f1.title', body: 'landing.f1.body' },
    { icon: 'layers', title: 'landing.f2.title', body: 'landing.f2.body' },
    { icon: 'zap', title: 'landing.f3.title', body: 'landing.f3.body' },
    { icon: 'rotateCcw', title: 'landing.f4.title', body: 'landing.f4.body' },
    { icon: 'trending', title: 'landing.f5.title', body: 'landing.f5.body' },
    { icon: 'scale', title: 'landing.f6.title', body: 'landing.f6.body' },
  ];
  const faqs: [MessageKey, MessageKey][] = [
    ['landing.faq.q1', 'landing.faq.a1'], ['landing.faq.q2', 'landing.faq.a2'],
    ['landing.faq.q3', 'landing.faq.a3'], ['landing.faq.q4', 'landing.faq.a4'],
  ];
  const sortedPlans = useMemo(
    () => [...(plans ?? [])].sort((a, b) => num(a.sort_order) - num(b.sort_order) || num(a.price) - num(b.price)),
    [plans]);
  return (
    <div className="landing page">
      <section className="hero">
        <div className="wrap hero-grid">
          <div className="stagger">
            <span className="hero-pill"><Icon name="sparkles" size={15} />{t('landing.eyebrow')}</span>
            <h1>{heroTitle || <>{t('landing.hero.title')} <span className="grad-text">{t('landing.hero.title2')}</span></>}</h1>
            <p className="hero-sub">{heroSub || t('landing.hero.body')}</p>
            <div className="hero-cta">
              <Button size="lg" className="brand" icon="play" onClick={() => navigate('/exam/setup')}>
                {t('landing.cta.start')}
              </Button>
              <Button size="lg" variant="secondary" onClick={() => navigate('/catalog')}>
                {t('landing.cta.catalog')}<Icon name="arrowRight" size={18} className="arrow" />
              </Button>
            </div>
            <p className="hero-trust"><Icon name="checkCircle" size={19} /><span>{t('landing.trust')}</span></p>
          </div>
          <div className="hero-mock-wrap animate-fade-up">
            <div className="hero-mock">
              <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: 14 }}>
                <strong style={{ fontFamily: 'var(--font-display)' }}>{t('landing.mock.title')}</strong>
                <span className="mock-live"><span className="dot" aria-hidden="true" />{t('landing.mock.live')}</span>
              </div>
              <picture>
                <source type="image/webp" sizes="(max-width: 1023px) 100vw, 560px"
                  srcSet="/images/hero-stem-sm.webp 640w, /images/hero-stem.webp 1280w" />
                <img className="mock-photo" src="/images/hero-stem-sm.jpg"
                  srcSet="/images/hero-stem-sm.jpg 640w, /images/hero-stem.jpg 1280w"
                  sizes="(max-width: 1023px) 100vw, 560px" alt={t('landing.img.heroAlt')}
                  width={1280} height={714} fetchPriority="high" decoding="async" />
              </picture>
              <div className="mock-row">
                <div className="glass">
                  <p className="mock-label">{t('landing.stats.levels')}</p>
                  <p className="mock-value">{tracks ? fmt(countAll(tracks, 'levels')) : '—'}</p>
                </div>
                <div className="glass">
                  <p className="mock-label">{t('landing.stats.subjects')}</p>
                  <p className="mock-value">{tracks ? fmt(countAll(tracks, 'subjects')) : '—'}</p>
                </div>
              </div>
              <div className="mock-flow">
                <h3><Icon name="target" size={18} />{t('landing.how.title')}</h3>
                <div className="mock-steps">
                  {(['landing.mock.flow1', 'landing.mock.flow2', 'landing.mock.flow3'] as MessageKey[])
                    .map((key, i) => (
                      <span className="mock-step" key={key}>
                        <span className={`icon-tile ${TRACK_GRADS[i]}`} aria-hidden="true">
                          <Icon name={(['bookOpen', 'timer', 'rotateCcw'] as IconName[])[i]} size={19} />
                        </span>
                        {t(key)}
                      </span>
                    ))}
                </div>
              </div>
            </div>
          </div>
        </div>
      </section>

      <section className="stats-strip" aria-label={t('landing.mock.live')}>
        <div className="wrap stats-grid">
          {stats.map((s) => (
            <div className="stat-cell" key={s.labelKey}>
              <span className="icon-tile" aria-hidden="true"><Icon name={s.icon} size={22} /></span>
              <div>
                <p className="stat-value">{s.value === null ? '—' : fmt(s.value)}</p>
                <p className="stat-label">{t(s.labelKey)}</p>
              </div>
            </div>
          ))}
        </div>
      </section>

      <section className="section">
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
                    <Reveal key={track.id} delay={(i % 3) * 80}>
                      <article className="card track-card hover-lift">
                        <span className={`icon-tile big ${TRACK_GRADS[i % TRACK_GRADS.length]}`} aria-hidden="true">
                          <Icon name={TRACK_ICONS[i % TRACK_ICONS.length]} size={27} />
                        </span>
                        <h3>{name(track, locale)}</h3>
                        <div className="track-meta">
                          <Badge icon="graduation">{t('catalog.levels', { count: fmt(levels.length) })}</Badge>
                          <Badge icon="bookOpen">{t('catalog.subjectsCount', {
                            count: fmt(levels.reduce((a, l) => a + (l.subjects?.length ?? 0), 0)),
                          })}</Badge>
                          {free > 0 && <Badge tone="success" icon="zap">{t('landing.stats.free')}: {fmt(free)}</Badge>}
                        </div>
                        <Button variant="secondary" onClick={() => navigate(`/catalog/track/${track.id}`)}>
                          {t('catalog.browse')}<Icon name="arrowRight" size={17} className="arrow" />
                        </Button>
                      </article>
                    </Reveal>
                  );
                })}
              </div>
            )}
        </div>
      </section>

      <section className="section" style={{ paddingTop: 0 }}>
        <div className="wrap">
          <Reveal>
            <div className="section-head center">
              <p className="eyebrow">{t('landing.how.eyebrow')}</p>
              <h2>{t('landing.how.title')}</h2>
            </div>
          </Reveal>
          <div className="grid cols-3">
            {([
              ['bookOpen', 'landing.how.s1.title', 'landing.how.s1.body'],
              ['timer', 'landing.how.s2.title', 'landing.how.s2.body'],
              ['rotateCcw', 'landing.how.s3.title', 'landing.how.s3.body'],
            ] as [IconName, MessageKey, MessageKey][]).map(([icon, title, body], i) => (
              <Reveal key={title} delay={i * 90}>
                <article className="card how-card hover-lift">
                  <span className="how-num" aria-hidden="true">{fmt(i + 1)}</span>
                  <span className={`icon-tile big ${TRACK_GRADS[i]}`} aria-hidden="true"><Icon name={icon} size={27} /></span>
                  <h3>{t(title)}</h3><p>{t(body)}</p>
                </article>
              </Reveal>
            ))}
          </div>
        </div>
      </section>

      <section className="section features-band">
        <div className="wrap">
          <Reveal>
            <div className="section-head">
              <p className="eyebrow">{t('landing.features.eyebrow')}</p>
              <h2>{t('landing.features.title')}</h2>
            </div>
          </Reveal>
          <div className="grid cols-3">
            {features.map((f, i) => (
              <Reveal key={f.title} delay={(i % 3) * 80}>
                <article className="feature-card hover-lift">
                  <span className="icon-tile" aria-hidden="true"
                    style={{ background: 'rgb(94 234 212 / .14)', color: '#5eead4' }}>
                    <Icon name={f.icon} size={23} />
                  </span>
                  <h3>{t(f.title)}</h3><p>{t(f.body)}</p>
                </article>
              </Reveal>
            ))}
          </div>
        </div>
      </section>

      <section className="section">
        <div className="wrap mentor-grid">
          <Reveal>
            <picture>
              <source type="image/webp" sizes="(max-width: 1023px) 100vw, 560px"
                srcSet="/images/scholar-mentor-sm.webp 320w, /images/scholar-mentor.webp 640w" />
              <img className="mentor-photo" src="/images/scholar-mentor-sm.jpg"
                srcSet="/images/scholar-mentor-sm.jpg 320w, /images/scholar-mentor.jpg 640w"
                sizes="(max-width: 1023px) 100vw, 560px" alt={t('landing.img.mentorAlt')}
                width={640} height={640} loading="lazy" decoding="async" />
            </picture>
          </Reveal>
          <Reveal delay={100}>
            <p className="eyebrow">{t('landing.features.eyebrow')}</p>
            <h2 style={{ fontSize: 'clamp(1.8rem,4vw,2.5rem)', fontWeight: 800, margin: '0 0 14px' }}>
              {t('landing.mentor.title')}
            </h2>
            <p className="muted" style={{ fontSize: '1.05rem', lineHeight: 1.8 }}>{t('landing.mentor.body')}</p>
            <picture>
              <source srcSet="/images/subject-physics-sm.webp" type="image/webp" />
              <img src="/images/subject-physics-sm.jpg" alt={t('landing.img.physicsAlt')}
                width={480} height={358} loading="lazy" decoding="async"
                style={{ width: '100%', height: 190, objectFit: 'cover', borderRadius: 'var(--radius-lg)', marginTop: 22 }} />
            </picture>
          </Reveal>
        </div>
      </section>

      <section className="section" style={{ paddingTop: 0 }}>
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
                  <Reveal key={str(plan.id)} delay={(i % 3) * 80}>
                    <article className={`card price-card hover-lift${i === 1 ? ' popular' : ''}`}>
                      {i === 1 && <Badge tone="accent" icon="star">{t('landing.pricing.popular')}</Badge>}
                      <h3>{localized(plan, 'name', locale)}</h3>
                      <p className="price-amount">{formatMoney(locale, plan.price)}</p>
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
          <p style={{ textAlign: 'center', marginTop: 28 }}>
            <Button variant="ghost" onClick={() => navigate('/plans')}>
              {t('landing.pricing.all')}<Icon name="arrowRight" size={17} className="arrow" />
            </Button>
          </p>
        </div>
      </section>

      <section className="section" style={{ paddingTop: 0 }}>
        <div className="wrap">
          <Reveal>
            <div className="section-head center">
              <p className="eyebrow">{t('landing.faq.eyebrow')}</p>
              <h2>{t('landing.faq.title')}</h2>
            </div>
          </Reveal>
          <div className="faq">
            {faqs.map(([q, a]) => (
              <details key={q}>
                <summary>{t(q)}<Icon name="chevronDown" size={20} /></summary>
                <p>{t(a)}</p>
              </details>
            ))}
          </div>
        </div>
      </section>

      <section className="section" style={{ paddingTop: 0 }}>
        <div className="wrap">
          <Reveal>
            <div className="cta-band">
              <h2>{t('landing.cta.title')}</h2>
              <p>{t('landing.cta.body')}</p>
              <div className="hero-cta" style={{ justifyContent: 'center', marginTop: 0 }}>
                <Button size="lg" icon="play" onClick={() => navigate('/exam/setup')}>
                  {t('landing.cta.start')}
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
        <span key={i} style={{ display: 'contents' }}>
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

  const lockBadge = (free?: boolean) => free
    ? <Badge tone="success" icon="zap">{t('common.free')}</Badge>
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
            <p className="muted">{t('catalog.chaptersCount', { count: fmt(chapters.length) })} · {lockBadge(level.is_free)}</p>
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
                  <div className="row-main">
                    <strong>{name(ch, locale)}</strong>
                    {typeof ch.question_count === 'number' && (
                      <span>{t('catalog.questionsCount', { count: fmt(ch.question_count) })}</span>
                    )}
                  </div>
                  {level.is_free ? (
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
            <p className="muted">{t('catalog.subjectsCount', { count: fmt(subjects.length) })} · {lockBadge(level.is_free)}</p>
          </div>
          {level.is_free ? (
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
              {subjects.map((subject, i) => (
                <a key={subject.id} className="subject-row" href={`/catalog/subject/${subject.id}`}
                  onClick={(e) => { e.preventDefault(); navigate(`/catalog/subject/${subject.id}`); }}>
                  <span className={`icon-tile ${TRACK_GRADS[i % TRACK_GRADS.length]}`} aria-hidden="true">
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
                  {lockBadge(level.is_free)}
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
        <div className="search-box">
          <Icon name="search" size={19} />
          <input className="input" type="search" value={query}
            aria-label={t('common.search')} placeholder={t('catalog.searchPlaceholder')}
            onChange={(e) => setQuery(e.target.value)} />
        </div>
        <Badge icon="layers">{t('catalog.allTracks')}: {fmt(tracks.length)}</Badge>
      </div>
      {visible.length === 0
        ? <EmptyState icon="search" />
        : (
          <div className="grid cols-3 stagger">
            {visible.map((track, i) => {
              const levels = track.levels ?? [];
              return (
                <article className="card track-card hover-lift" key={track.id}>
                  <span className={`icon-tile big ${TRACK_GRADS[i % TRACK_GRADS.length]}`} aria-hidden="true">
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
                  <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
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
function PolicyPage({ kind }: { kind: 'terms' | 'privacy' }) {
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
    : ['policy.privacy.b1', 'policy.privacy.b2', 'policy.privacy.b3'];
  return (
    <div className="page prose">
      <p className="eyebrow">{t('footer.legal')}</p>
      <h1 style={{ fontSize: 'clamp(1.9rem,4vw,2.6rem)', fontWeight: 800, margin: '0 0 10px' }}>
        {t(kind === 'terms' ? 'policy.terms.title' : 'policy.privacy.title')}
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

// --- Contact ---------------------------------------------------------------------
export function ContactPage() {
  const { t, me, navigate } = useApp();
  const [form, setForm] = useState({ name: me?.user.name ?? '', email: me?.user.email ?? '', subject: '', message: '' });
  const [state, setState] = useState<'idle' | 'busy' | 'sent' | 'unavailable' | 'error'>('idle');
  const [error, setError] = useState<ApiError | null>(null);
  async function onSubmit(e: FormEvent) {
    e.preventDefault();
    setState('busy'); setError(null);
    try {
      await api('/contact', { method: 'POST', body: { name: form.name, email: form.email, subject: form.subject, body: form.message } });
      setState('sent');
    } catch (err) {
      const apiErr = err instanceof ApiError ? err : null;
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
        <div className="card" style={{ padding: 28 }}>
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
              <Button type="submit" size="lg" icon="send" loading={state === 'busy'} style={{ width: '100%' }}>
                {t('contact.send')}
              </Button>
            </form>
          )}
        </div>
        <div style={{ display: 'grid', gap: 16 }}>
          <article className="card stat-card">
            <span className="icon-tile grad-teal" aria-hidden="true"><Icon name="headset" size={22} /></span>
            <div>
              <p className="stat-label">{t('support.title')}</p>
              <p className="muted" style={{ margin: '4px 0 10px' }}>{t('support.body')}</p>
              <Button size="sm" variant="secondary" onClick={() => navigate('/support')}>{t('nav.support')}</Button>
            </div>
          </article>
          <picture>
            <source type="image/webp" sizes="(max-width: 1023px) 100vw, 560px"
              srcSet="/images/subject-physics-sm.webp 480w, /images/subject-physics.webp 960w" />
            <img src="/images/subject-physics-sm.jpg"
              srcSet="/images/subject-physics-sm.jpg 480w, /images/subject-physics.jpg 960w"
              sizes="(max-width: 1023px) 100vw, 560px" alt={t('landing.img.physicsAlt')}
              width={960} height={717} loading="lazy" decoding="async"
              style={{ width: '100%', height: 240, objectFit: 'cover', borderRadius: 'var(--radius-lg)' }} />
          </picture>
        </div>
      </div>
    </div>
  );
}

// --- Maintenance / 404 -------------------------------------------------------------
export function MaintenancePage() {
  const { t, navigate } = useApp();
  return (
    <GateScreen icon="wrench" titleKey="gate.maintenance.title" body={t('gate.maintenance.body')}
      actions={(
        <>
          <Button icon="refresh" onClick={() => window.location.reload()}>{t('common.retry')}</Button>
          <Button variant="secondary" icon="mail" onClick={() => navigate('/contact')}>{t('nav.contact')}</Button>
        </>
      )} />
  );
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

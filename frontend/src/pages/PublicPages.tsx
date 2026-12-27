import { useEffect, useState } from 'react';
import { useApp } from '../context/AppContext';
import { api } from '../lib/api';
import type { Track } from '../lib/types';
import { assembleCatalog } from '../lib/contract';
import { EmptyState, ErrorState, Skeleton } from '../components/ui';
import { formatNumber } from '../i18n/messages';

export function LandingPage() {
  const { t, navigate } = useApp();
  const features = [
    ['landing.f1.title', 'landing.f1.body'],
    ['landing.f2.title', 'landing.f2.body'],
    ['landing.f3.title', 'landing.f3.body'],
  ] as const;
  return (
    <div className="page">
      <section className="hero">
        <h1>{t('landing.hero.title')}</h1>
        <p>{t('landing.hero.body')}</p>
        <div className="hero-cta">
          <button className="btn" onClick={() => navigate('/exam/setup')}>{t('landing.cta.start')}</button>
          <button className="btn secondary" onClick={() => navigate('/catalog')}>{t('landing.cta.catalog')}</button>
        </div>
      </section>
      <h2>{t('landing.features.title')}</h2>
      <div className="grid cols-3">
        {features.map(([title, body]) => (
          <article className="card" key={title}><h3>{t(title)}</h3><p className="muted">{t(body)}</p></article>
        ))}
      </div>
    </div>
  );
}

export function useCatalog() {
  const [tracks, setTracks] = useState<Track[] | null>(null);
  const [error, setError] = useState<unknown>(null);
  const load = () => {
    setError(null); setTracks(null);
    // Backend: three paginated listings {data, meta}; assemble nested.
    Promise.all([
      api<{ data: never[] }>('/catalog/tracks?per_page=50'),
      api<{ data: never[] }>('/catalog/levels?per_page=50'),
      api<{ data: never[] }>('/catalog/subjects?per_page=50'),
    ]).then(([t, l, s]) => setTracks(assembleCatalog(t.data, l.data, s.data)))
      .catch(setError);
  };
  useEffect(load, []);
  return { tracks, error, reload: load };
}

export function CatalogPage() {
  const { t, locale, navigate } = useApp();
  const { tracks, error, reload } = useCatalog();
  if (error) return <ErrorState error={error} onRetry={reload} />;
  if (!tracks) return <Skeleton rows={4} />;
  if (tracks.length === 0) return <EmptyState />;
  const name = (x: { name_bn: string; name_en: string }) => (locale === 'bn' ? x.name_bn : x.name_en);
  return (
    <div className="page">
      <h1>{t('catalog.title')}</h1>
      <p className="muted">{t('catalog.body')}</p>
      <div className="grid cols-2">
        {tracks.map((track) => (
          <article className="card" key={track.id}>
            <h2>{name(track)}</h2>
            <p className="muted">{t('catalog.levels', { count: formatNumber(locale, track.levels.length) })}</p>
            <ul>
              {track.levels.map((level) => (
                <li key={level.id}>
                  {name(level)}{' '}
                  {level.is_free && <span className="badge free">{t('common.free')}</span>}
                </li>
              ))}
            </ul>
            <button className="btn" onClick={() => navigate(`/exam/setup?track=${track.id}`)}>
              {t('catalog.start')}
            </button>
          </article>
        ))}
      </div>
    </div>
  );
}

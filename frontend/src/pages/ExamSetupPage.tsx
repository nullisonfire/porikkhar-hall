import { useMemo, useState } from 'react';
import type { FormEvent } from 'react';
import { useApp } from '../context/AppContext';
import { api, ApiError } from '../lib/api';
import { ErrorState, Skeleton } from '../components/ui';
import { useCatalog } from './PublicPages';
import { setupModeToApi } from '../lib/contract';
import type { RawAttempt } from '../lib/contract';

export function ExamSetupPage() {
  const { t, locale, navigate } = useApp();
  const { tracks, error, reload } = useCatalog();
  const preset = new URLSearchParams(window.location.search).get('track') ?? '';
  const [trackId, setTrackId] = useState(preset);
  const [levelId, setLevelId] = useState('');
  const [subjectId, setSubjectId] = useState('');
  const [mode, setMode] = useState<'practice' | 'exam'>('exam');
  const [count, setCount] = useState(20);
  const [duration, setDuration] = useState(20);
  const [difficulty, setDifficulty] = useState('any');
  const [busy, setBusy] = useState(false);
  const [submitError, setSubmitError] = useState<ApiError | null>(null);

  const track = useMemo(() => tracks?.find((x) => String(x.id) === (trackId || String(tracks[0]?.id))), [tracks, trackId]);
  if (error) return <ErrorState error={error} onRetry={reload} />;
  if (!tracks) return <Skeleton rows={4} />;
  const name = (x: { name_bn: string; name_en: string }) => (locale === 'bn' ? x.name_bn : x.name_en);

  async function onSubmit(e: FormEvent) {
    e.preventDefault();
    setBusy(true); setSubmitError(null);
    try {
      const { attempt } = await api<{ attempt: RawAttempt }>('/exams/attempts', {
        method: 'POST',
        body: {
          level_id: Number(levelId || track?.levels[0]?.id),
          subject_id: subjectId ? Number(subjectId) : null,
          mode: setupModeToApi(mode),
          question_count: count, duration_minutes: duration,
          difficulty: difficulty === 'any' ? null : difficulty,
        },
      });
      navigate(`/exam/${attempt.id}`);
    } catch (err) {
      setSubmitError(err instanceof ApiError ? err : new ApiError('unknown', 'error.unknown', 0));
    } finally { setBusy(false); }
  }

  return (
    <div className="page" style={{ maxWidth: 560, margin: '0 auto' }}>
      <h1>{t('setup.title')}</h1>
      {submitError && <div className="alert error" role="alert">{t(submitError.messageKey)}</div>}
      <form onSubmit={onSubmit}>
        <label className="field"><span>{t('setup.track')}</span>
          <select value={track?.id ?? ''} onChange={(e) => { setTrackId(e.target.value); setLevelId(''); }} required>
            {tracks.map((x) => <option key={x.id} value={x.id}>{name(x)}</option>)}
          </select></label>
        <label className="field"><span>{t('setup.level')}</span>
          <select value={levelId || track?.levels[0]?.id || ''} onChange={(e) => setLevelId(e.target.value)} required>
            {(track?.levels ?? []).map((x) => <option key={x.id} value={x.id}>{name(x)}</option>)}
          </select></label>
        {!!track?.subjects?.length && (
          <label className="field"><span>{t('setup.subject')}</span>
            <select value={subjectId} onChange={(e) => setSubjectId(e.target.value)}>
              <option value="">{t('setup.allSubjects')}</option>
              {track.subjects.map((x) => <option key={x.id} value={x.id}>{name(x)}</option>)}
            </select></label>
        )}
        <label className="field"><span>{t('setup.mode')}</span>
          <select value={mode} onChange={(e) => setMode(e.target.value as 'practice' | 'exam')}>
            <option value="practice">{t('setup.mode.practice')}</option>
            <option value="exam">{t('setup.mode.exam')}</option>
          </select></label>
        <div className="grid cols-2">
          <label className="field"><span>{t('setup.count')}</span>
            <input type="number" min={5} max={100} value={count}
              onChange={(e) => setCount(Number(e.target.value))} required /></label>
          <label className="field"><span>{t('setup.duration')}</span>
            <input type="number" min={5} max={240} value={duration}
              onChange={(e) => setDuration(Number(e.target.value))} required /></label>
        </div>
        <label className="field"><span>{t('setup.difficulty')}</span>
          <select value={difficulty} onChange={(e) => setDifficulty(e.target.value)}>
            <option value="any">{t('setup.difficulty.any')}</option>
            <option value="easy">{t('setup.difficulty.easy')}</option>
            <option value="medium">{t('setup.difficulty.medium')}</option>
            <option value="hard">{t('setup.difficulty.hard')}</option>
          </select></label>
        <button className="btn" type="submit" disabled={busy} style={{ width: '100%' }}>
          {t('setup.start')}
        </button>
      </form>
    </div>
  );
}

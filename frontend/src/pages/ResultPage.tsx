import { useEffect, useRef, useState } from 'react';
import { useApp } from '../context/AppContext';
import { api } from '../lib/api';
import type { ExamResult } from '../lib/types';
import { countUpValue, prefersReducedMotion } from '../lib/logic';
import { ErrorState, Skeleton } from '../components/ui';
import { formatNumber } from '../i18n/messages';
import { mapResult } from '../lib/contract';
import type { RawAttempt } from '../lib/contract';

function useCountUp(target: number, durationMs = 900): number {
  const [value, setValue] = useState(() => (prefersReducedMotion() ? target : 0));
  const raf = useRef(0);
  useEffect(() => {
    if (prefersReducedMotion()) { setValue(target); return; }
    const start = performance.now();
    const step = (now: number) => {
      const progress = (now - start) / durationMs;
      setValue(countUpValue(target, progress));
      if (progress < 1) raf.current = requestAnimationFrame(step);
    };
    raf.current = requestAnimationFrame(step);
    return () => cancelAnimationFrame(raf.current);
  }, [target, durationMs]);
  return value;
}

const demoResult = (): ExamResult => ({
  attempt_id: 'demo', score: 2, total_marks: 3, correct: 2, wrong: 1, skipped: 0,
  review: [1, 2, 3].map((n) => ({
    question_id: `demo-q${n}`, text: `ডেমো প্রশ্ন ${n} (Demo question ${n})`,
    options: ['ক', 'খ', 'গ', 'ঘ'].map((label, i) => ({ id: `demo-q${n}-o${i}`, text: `বিকল্প ${label}` })),
    selected_option_id: `demo-q${n}-o0`, correct_option_id: `demo-q${n}-o${n === 3 ? 1 : 0}`,
    explanation: 'ডেমো ব্যাখ্যা — আসল পরীক্ষায় সার্ভার থেকে আসবে।',
    marks_awarded: n === 3 ? 0 : 1,
  })),
});

export function ResultPage({ attemptId }: { attemptId: string }) {
  const { t, locale, navigate } = useApp();
  const [result, setResult] = useState<ExamResult | null>(null);
  const [error, setError] = useState<unknown>(null);
  const load = () => {
    setError(null);
    if (attemptId === 'demo') { setResult(demoResult()); return; }
    // Result is the graded attempt payload; answers/explanations appear only then.
    api<{ attempt: RawAttempt }>(`/exams/attempts/${attemptId}`)
      .then((d) => setResult(mapResult(d.attempt, locale))).catch(setError);
  };
  useEffect(load, [attemptId, locale]);
  const shownScore = useCountUp(result?.score ?? 0);
  if (error) return <ErrorState error={error} onRetry={load} />;
  if (!result) return <Skeleton rows={5} />;
  const pct = result.total_marks ? Math.round((result.score / result.total_marks) * 100) : 0;
  return (
    <div className="page result-reveal" style={{ maxWidth: 760, margin: '0 auto' }}>
      <section className="card" style={{ textAlign: 'center' }}>
        <h1>{t('result.title')}</h1>
        <div className="score-big" aria-label={`${t('result.score')}: ${formatNumber(locale, result.score)} / ${formatNumber(locale, result.total_marks)}`}>
          {formatNumber(locale, Math.round(shownScore * 10) / 10)}
          <span className="muted"> / {formatNumber(locale, result.total_marks)}</span>
        </div>
        <p className="muted">{formatNumber(locale, pct)}%</p>
        <p>
          <span className="badge free">{t('result.correct')}: {formatNumber(locale, result.correct)}</span>{' '}
          <span className="badge">{t('result.wrong')}: {formatNumber(locale, result.wrong)}</span>{' '}
          <span className="badge">{t('result.skipped')}: {formatNumber(locale, result.skipped)}</span>
        </p>
        <div className="hero-cta" style={{ justifyContent: 'center' }}>
          {result.wrong > 0 && attemptId !== 'demo' && (
            <button className="btn" onClick={async () => {
              const { attempt: next } = await api<{ attempt: RawAttempt }>(
                `/exams/attempts/${attemptId}/retry-incorrect`, { method: 'POST', body: {} });
              navigate(`/exam/${next.id}`);
            }}>{t('result.retryWrong')}</button>
          )}
          <button className="btn secondary" onClick={() => navigate('/exam/setup')}>{t('result.newExam')}</button>
        </div>
      </section>
      <section className="card" style={{ marginTop: 16 }}>
        <h2>{t('result.review')}</h2>
        {result.review.map((item, i) => {
          const textOf = (id: number | string | null) => item.options.find((o) => String(o.id) === String(id))?.text ?? '—';
          const right = String(item.selected_option_id) === String(item.correct_option_id);
          return (
            <article className="review-item" key={item.question_id}>
              <p><strong>{formatNumber(locale, i + 1)}.</strong> {item.text}</p>
              <p className={right ? 'right' : 'wrong'}>
                {t('result.yourAnswer')}: {textOf(item.selected_option_id)}
              </p>
              {!right && <p className="right">{t('result.correctAnswer')}: {textOf(item.correct_option_id)}</p>}
              {item.explanation && <p className="muted">{t('result.explanation')}: {item.explanation}</p>}
            </article>
          );
        })}
      </section>
    </div>
  );
}

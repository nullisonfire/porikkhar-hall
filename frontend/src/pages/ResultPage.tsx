// Slice B results: progress ring + count-up + celebration, time/accuracy/
// avg cards, subject & chapter breakdown bars, filtered option-level review
// with explanations, favourite/report from review, retry-wrong, share/copy.
import { useEffect, useMemo, useRef, useState } from 'react';
import { useApp } from '../context/AppContext';
import { api } from '../lib/api';
import { countUpValue, prefersReducedMotion } from '../lib/logic';
import {
  Badge, Button, EmptyState, ErrorState, MathText, PageHeader,
  SafeImage, SegmentedControl, Skeleton, StatusBadge, ToastStack,
  useToasts,
} from '../components/ui';
import { BarChart, ProgressRing } from '../components/charts';
import { useActiveAttemptConflict } from '../components/active-attempt';
import { Icon } from '../components/icons';
import { formatDate, localized, num, str, unwrapList, unwrapRecord } from '../lib/adapters';
import type { Rec } from '../lib/adapters';
import {
  copyText, errText, FavouriteButton, fmt, PassagePanel, ReportButton,
  seedFavourites, useSoftFetch,
} from './student-shared';
import { passageOf } from '../lib/passage';
import type { PassageInfo } from '../lib/passage';

function useCountUp(target: number, durationMs = 900): number {
  const reduced = () => prefersReducedMotion()
    || document.documentElement.dataset.motion === 'reduced';
  const [value, setValue] = useState(() => (reduced() ? target : 0));
  const raf = useRef(0);
  useEffect(() => {
    if (reduced()) { setValue(target); return; }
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

interface ReviewQ {
  id: string; text: string; type: string; difficulty: string;
  subjectId: string; chapterId: string; imageUrl: string;
  options: { id: string; text: string }[];
  selected: string[]; correct: string[]; explanation: string;
  awarded: number | null; isCorrect: boolean | null;
  numericSelected: string; numericCorrect: string;
  parentId: string; passage: PassageInfo | null;
  numericUnit: string; numericTolerance: string;
}
interface Result {
  id: string; status: string; mode: string; score: number; total: number;
  correct: number; wrong: number; skipped: number;
  startedAt: string; submittedAt: string; review: ReviewQ[];
  /** Scheduled/model: answers withheld until the window ends. */
  reviewAvailable: boolean; reviewAvailableAt: string; examId: string;
}

function parseResult(raw: Rec, locale: 'bn' | 'en'): Result {
  return {
    id: str(raw.id), status: str(raw.status), mode: str(raw.mode),
    score: num(raw.score), total: num(raw.max_score),
    correct: num(raw.correct_count), wrong: num(raw.wrong_count),
    skipped: num(raw.skipped_count),
    startedAt: str(raw.started_at), submittedAt: str(raw.submitted_at),
    reviewAvailable: raw.review_available !== false,
    reviewAvailableAt: str(raw.review_available_at),
    examId: str(raw.exam_id),
    review: (Array.isArray(raw.questions) ? raw.questions as Rec[] : []).map((q) => ({
      id: str(q.id), text: localized(q, 'body', locale),
      type: str(q.type), difficulty: str(q.difficulty),
      subjectId: str(q.subject_id), chapterId: str(q.chapter_id),
      imageUrl: str(q.image_url),
      options: (Array.isArray(q.options) ? q.options as Rec[] : []).map((o) => ({
        id: str(o.id), text: localized(o, 'body', locale),
      })),
      selected: Array.isArray(q.selected_option_ids) ? q.selected_option_ids.map(String) : [],
      correct: Array.isArray(q.correct_option_ids) ? q.correct_option_ids.map(String) : [],
      explanation: localized(q, 'explanation', locale),
      awarded: q.awarded_marks === null || q.awarded_marks === undefined
        ? null : num(q.awarded_marks),
      isCorrect: typeof q.is_correct === 'boolean' ? q.is_correct : null,
      numericSelected: q.selected_numeric_answer === null
        || q.selected_numeric_answer === undefined ? '' : str(q.selected_numeric_answer),
      numericCorrect: q.correct_numeric_answer === null
        || q.correct_numeric_answer === undefined ? '' : str(q.correct_numeric_answer),
      parentId: str(q.parent_id), passage: passageOf(q),
      numericUnit: str(q.numeric_unit),
      numericTolerance: q.numeric_tolerance === null
        || q.numeric_tolerance === undefined ? '' : str(q.numeric_tolerance),
    })),
  };
}

const demoResult = (): Result => ({
  id: 'demo', status: 'graded', mode: 'practice', score: 2, total: 3,
  correct: 2, wrong: 1, skipped: 0,
  startedAt: new Date(Date.now() - 180_000).toISOString(),
  submittedAt: new Date().toISOString(),
  reviewAvailable: true, reviewAvailableAt: '', examId: '',
  review: [1, 2, 3].map((n) => ({
    id: `demo-q${n}`, text: `ডেমো প্রশ্ন ${n} (Demo question ${n})`,
    type: 'single_choice', difficulty: 'easy', subjectId: '', chapterId: '',
    imageUrl: '',
    options: ['ক', 'খ', 'গ', 'ঘ'].map((label, i) => ({
      id: `demo-q${n}-o${i}`, text: `বিকল্প ${label}`,
    })),
    selected: [`demo-q${n}-o0`],
    correct: [`demo-q${n}-o${n === 3 ? 1 : 0}`],
    explanation: 'ডেমো ব্যাখ্যা — আসল পরীক্ষায় সার্ভার থেকে আসবে।',
    awarded: n === 3 ? 0 : 1, isCorrect: n !== 3,
    numericSelected: '', numericCorrect: '',
    parentId: '', passage: null, numericUnit: '', numericTolerance: '',
  })),
});

type Filter = 'all' | 'wrong' | 'correct' | 'skipped';
const outcome = (q: ReviewQ): Filter =>
  q.selected.length === 0 && q.numericSelected === '' ? 'skipped'
    : q.isCorrect === true
      || (q.correct.length > 0 && q.selected.length === q.correct.length
        && q.selected.every((s) => q.correct.includes(s)))
      ? 'correct' : 'wrong';

export function ResultPage({ attemptId }: { attemptId: string }) {
  const { t, locale, navigate } = useApp();
  const [toasts, push] = useToasts();
  const [result, setResult] = useState<Result | null>(null);
  const [error, setError] = useState<unknown>(null);
  const [filter, setFilter] = useState<Filter>('all');
  const [retrying, setRetrying] = useState(false);
  const conflict = useActiveAttemptConflict((e) => push(errText(t, e), 'danger'));
  async function retryWrong() {
    setRetrying(true);
    try {
      const res = await api<Rec>(
        `/exams/attempts/${attemptId}/retry-incorrect`,
        { method: 'POST', body: {} });
      navigate(`/exam/${str(unwrapRecord(res, 'attempt').id)}`);
    } catch (e) {
      if (!conflict.handle(e, retryWrong)) push(errText(t, e), 'danger');
      setRetrying(false);
    }
  }
  const [, setTick] = useState(0);
  useEffect(() => {
    if (!result || result.reviewAvailable || !result.reviewAvailableAt) return undefined;
    const id = window.setInterval(() => setTick((v) => v + 1), 1000);
    return () => window.clearInterval(id);
  }, [result]);
  const favourites = useSoftFetch(attemptId === 'demo' ? null : '/favourites?ids_only=1');
  useEffect(() => {
    if (favourites.data) {
      seedFavourites(unwrapList(favourites.data).items
        .map((f) => str((f as Rec).question_id ?? f)));
    }
  }, [favourites.data]);
  const subjects = useSoftFetch('/catalog/subjects?per_page=50');
  const chapters = useSoftFetch('/catalog/chapters?per_page=50');
  const subjectName = useMemo(() => {
    const map = new Map<string, string>();
    (subjects.data ? unwrapList(subjects.data).items : [])
      .forEach((s) => map.set(str(s.id), localized(s, 'name', locale)));
    return map;
  }, [subjects.data, locale]);
  const chapterName = useMemo(() => {
    const map = new Map<string, string>();
    (chapters.data ? unwrapList(chapters.data).items : [])
      .forEach((c) => map.set(str(c.id), localized(c, 'name', locale)));
    return map;
  }, [chapters.data, locale]);

  const load = () => {
    setError(null);
    if (attemptId === 'demo') { setResult(demoResult()); return; }
    api<Rec>(`/exams/attempts/${attemptId}`)
      .then((d) => setResult(parseResult(unwrapRecord(d, 'attempt', 'data'), locale)))
      .catch(setError);
  };
  useEffect(load, [attemptId, locale]); // eslint-disable-line react-hooks/exhaustive-deps
  const shownScore = useCountUp(result?.score ?? 0);

  if (error) return <ErrorState error={error} onRetry={load} />;
  if (!result) return <Skeleton rows={5} variant="cards" />;
  if (result.status !== 'graded') {
    return (
      <EmptyState icon="timer" titleKey="result.notGradedTitle" bodyKey="result.notGradedBody"
        action={result.status === 'in_progress' ? (
          <Button icon="play" onClick={() => navigate(`/exam/${result.id}`)}>
            {t('result.resumeExam')}
          </Button>
        ) : (
          <Button icon="play" onClick={() => navigate('/exam/setup')}>{t('result.newExam')}</Button>
        )} />
    );
  }

  const pct = result.total ? Math.round((result.score / result.total) * 100) : 0;
  const accuracy = result.correct + result.wrong > 0
    ? Math.round((result.correct / (result.correct + result.wrong)) * 100) : 0;
  const seconds = result.startedAt && result.submittedAt
    ? Math.max(0, Math.round(
      (Date.parse(result.submittedAt) - Date.parse(result.startedAt)) / 1000)) : null;
  const avgSeconds = seconds !== null && result.review.length
    ? Math.round(seconds / result.review.length) : null;
  const celebrate = pct >= 85 ? 'result.celebrateGreat'
    : pct >= 65 ? 'result.celebrateGood'
    : pct >= 40 ? 'result.celebrateOkay' : 'result.celebrateLow';
  const timeLabel = seconds === null ? '—'
    : seconds >= 60
      ? t('result.minutesSeconds', {
        minutes: fmt(locale, Math.floor(seconds / 60)),
        seconds: fmt(locale, seconds % 60),
      })
      : t('result.seconds', { count: fmt(locale, seconds) });

  const breakdown = (key: 'subjectId' | 'chapterId', names: Map<string, string>) => {
    const groups = new Map<string, { answered: number; correct: number; skipped: number }>();
    for (const q of result.review) {
      const id = q[key];
      if (!id) continue;
      const g = groups.get(id) ?? { answered: 0, correct: 0, skipped: 0 };
      if (outcome(q) === 'skipped') g.skipped += 1;
      else g.answered += 1;
      if (outcome(q) === 'correct') g.correct += 1;
      groups.set(id, g);
    }
    // Include groups where everything was skipped (accuracy 0 of 0
    // answered) instead of silently dropping them.
    return [...groups.entries()]
      .map(([id, g]) => ({
        label: names.get(id) || id,
        value: g.answered > 0 ? Math.round((g.correct / g.answered) * 100) : 0,
        hint: `${t('analytics.answeredCount', { count: fmt(locale, g.answered) })} · ${t('result.skipped')}: ${fmt(locale, g.skipped)}`,
      }))
      .sort((a, b) => a.value - b.value);
  };
  const bySubject = breakdown('subjectId', subjectName);
  const byChapter = breakdown('chapterId', chapterName);
  const filtered = result.review.filter((q) => filter === 'all' || outcome(q) === filter);
  interface ReviewGroup {
    key: string; passage: PassageInfo | null; items: ReviewQ[];
  }
  const reviewGroups: ReviewGroup[] = [];
  const groupByParent = new Map<string, ReviewGroup>();
  for (const q of filtered) {
    if (q.parentId && q.passage) {
      const existing = groupByParent.get(q.parentId);
      if (existing) { existing.items.push(q); continue; }
      const group: ReviewGroup = {
        key: `passage-${q.parentId}`, passage: q.passage, items: [q],
      };
      groupByParent.set(q.parentId, group);
      reviewGroups.push(group);
    } else {
      reviewGroups.push({ key: `q-${q.id}`, passage: null, items: [q] });
    }
  }
  const summaryText = t('result.shareText', {
    score: fmt(locale, result.score, 1), total: fmt(locale, result.total, 1),
    pct: fmt(locale, pct), correct: fmt(locale, result.correct),
    wrong: fmt(locale, result.wrong), skipped: fmt(locale, result.skipped),
  });

  return (
    <div className="page exam-shell">
      <ToastStack items={toasts} />
      {conflict.modal}
      <PageHeader titleKey="result.title" actions={(
        <Button variant="secondary" size="sm" icon="history"
          onClick={() => navigate('/history')}>{t('result.history')}</Button>
      )} />
      <section className="ds-panel u-center u-stack-4">
        <div className="u-row u-justify-center">
          <ProgressRing value={pct} size={152} stroke={8}
            label={`${fmt(locale, Math.round(shownScore * 10) / 10, 1)} / ${fmt(locale, result.total, 1)}`}
            sublabel={`${fmt(locale, pct)}%`}
            ariaLabel={t('result.ringLabel', {
              score: fmt(locale, result.score, 1), total: fmt(locale, result.total, 1),
              pct: fmt(locale, pct),
            })}
            tone="accent" />
        </div>
        <p className="ds-panel-title">{t(celebrate)}</p>
        <p className="u-row u-justify-center num">
          <Badge tone="success" icon="checkCircle">
            {t('result.correct')}: {fmt(locale, result.correct)}
          </Badge>
          <Badge tone="danger" icon="x">{t('result.wrong')}: {fmt(locale, result.wrong)}</Badge>
          <Badge icon="eyeOff">{t('result.skipped')}: {fmt(locale, result.skipped)}</Badge>
        </p>
        <div className="exam-actions u-justify-center u-mt-0">
          {result.wrong > 0 && result.reviewAvailable && attemptId !== 'demo' && (
            <Button icon="rotateCcw" loading={retrying}
              onClick={() => void retryWrong()}>{t('result.retryWrong')}</Button>
          )}
          {result.wrong > 0 && result.reviewAvailable && (
            <Button variant="secondary" icon="zap"
              onClick={() => navigate('/wrong-questions')}>
              {t('result.wrongDrill')}
            </Button>
          )}
          <Button variant="secondary" icon="play" onClick={() => navigate('/exam/setup')}>
            {t('result.newExam')}
          </Button>
          <Button variant="ghost" icon="dashboard" onClick={() => navigate('/dashboard')}>
            {t('result.dashboard')}
          </Button>
        </div>
        <div className="exam-actions u-justify-center u-mt-0">
          <Button variant="ghost" size="sm" icon="send" onClick={async () => {
            const nav = navigator as Navigator & {
              share?: (d: { text: string }) => Promise<void>;
            };
            if (nav.share) {
              try { await nav.share({ text: summaryText }); return; } catch { /* fall through */ }
            }
            push(await copyText(summaryText) ? t('result.copied') : t('stu.copyFailed'));
          }}>{t('result.share')}</Button>
          <Button variant="ghost" size="sm" icon="download"
            onClick={() => window.print()}>{t('result.print')}</Button>
          <Button variant="ghost" size="sm" icon="copy" onClick={async () => {
            push(await copyText(summaryText) ? t('result.copied') : t('stu.copyFailed'));
          }}>{t('result.copySummary')}</Button>
        </div>
      </section>

      <div className="ds-stat-panel result-stats u-mt-4">
        <div>
          <p className="ds-stat-label">{t('result.accuracyAttempted')}</p>
          <p className="ds-stat-value num">{fmt(locale, accuracy)}%</p>
          <p className="ds-stat-hint num">
            {t('result.accuracyOverall', {
              value: fmt(locale, result.review.length
                ? Math.round((result.correct / result.review.length) * 100) : 0),
            })}
          </p>
        </div>
        <div>
          <p className="ds-stat-label">{t('result.timeTaken')}</p>
          <p className="ds-stat-value num">{timeLabel}</p>
        </div>
        <div>
          <p className="ds-stat-label">{t('result.avgPerQ')}</p>
          <p className="ds-stat-value num">
            {avgSeconds === null ? '—' : t('result.seconds', { count: fmt(locale, avgSeconds) })}
          </p>
        </div>
        <div>
          <p className="ds-stat-label">{t('result.correct')}</p>
          <p className="ds-stat-value num">
            {fmt(locale, result.correct)} / {fmt(locale, result.review.length)}
          </p>
        </div>
      </div>

      {(bySubject.length > 0 || byChapter.length > 0) && (
        <div className="grid cols-2 u-mt-4">
          {bySubject.length > 0 && (
            <section className="ds-panel">
              <div className="ds-panel-head">
                <h2 className="ds-panel-title">{t('result.breakdownSubject')}</h2>
              </div>
              <p className="u-small u-text-2 u-mb-4">{t('result.breakdownHint')}</p>
              <BarChart ariaLabel={t('result.breakdownSubject')} rows={bySubject} />
            </section>
          )}
          {byChapter.length > 0 && (
            <section className="ds-panel">
              <div className="ds-panel-head">
                <h2 className="ds-panel-title">{t('result.breakdownChapter')}</h2>
              </div>
              <p className="u-small u-text-2 u-mb-4">{t('result.breakdownHint')}</p>
              <BarChart ariaLabel={t('result.breakdownChapter')} rows={byChapter} />
            </section>
          )}
        </div>
      )}

      {!result.reviewAvailable ? (
        <section className="ds-panel u-mt-4" role="status">
          <p className="u-row">
            <Icon name="lock" size={18} />
            <strong>{t('scheduled.reviewLocked')}</strong>
          </p>
          {result.reviewAvailableAt && (
            <p className="u-meta u-mt-2">
              {t('scheduled.reviewIn', {
                time: (() => {
                  const total = Math.max(0, Math.floor(
                    (Date.parse(result.reviewAvailableAt) - Date.now()) / 1000));
                  return t('scheduled.countdown', {
                    days: fmt(locale, Math.floor(total / 86400)),
                    hours: fmt(locale, Math.floor((total % 86400) / 3600)),
                    minutes: fmt(locale, Math.floor((total % 3600) / 60)),
                    seconds: fmt(locale, total % 60),
                  });
                })(),
              })}
              {' · '}{t('scheduled.reviewAt', { date: formatDate(locale, result.reviewAvailableAt) })}
            </p>
          )}
          {result.examId && (
            <div className="exam-actions">
              <Button variant="secondary" icon="calendar"
                onClick={() => navigate(`/scheduled/${result.examId}`)}>
                {t('scheduled.detail')}
              </Button>
            </div>
          )}
        </section>
      ) : (
      <section className="ds-panel result-review u-mt-4">
        <div className="ds-panel-head result-review-head">
          <div className="u-stack-2">
            <h2 className="ds-panel-title">{t('result.review')}</h2>
            <p className="u-small u-text-2">{t('result.reviewHint')}</p>
          </div>
          <div className="result-filter">
            <SegmentedControl ariaLabel={t('result.review')} value={filter}
              onChange={(v) => setFilter(v as Filter)}
              options={[
                { value: 'all', label: `${t('result.filterAll')} (${fmt(locale, result.review.length)})` },
                { value: 'wrong', label: `${t('result.filterWrong')} (${fmt(locale, result.wrong)})`, icon: 'x' },
                { value: 'correct', label: `${t('result.filterCorrect')} (${fmt(locale, result.correct)})`, icon: 'check' },
                { value: 'skipped', label: `${t('result.filterSkipped')} (${fmt(locale, result.skipped)})`, icon: 'eyeOff' },
              ]} />
          </div>
        </div>
        {filtered.length === 0
          ? <p className="u-text-2" role="status">{t('result.filterEmpty')}</p>
          : reviewGroups.map((group) => (
            <div key={group.key} className={group.passage ? 'result-passage-group' : undefined}>
              {group.passage && (
                <PassagePanel passage={group.passage} meta={(
                  <Badge tone="neutral">
                    {t('passage.subQuestions', {
                      count: fmt(locale, group.items.length),
                    })}
                  </Badge>
                )} />
              )}
              {group.items.map((q) => {
            const oc = outcome(q);
            const originalIndex = result.review.indexOf(q);
            return (
              <article className="review-item" key={q.id}>
                <p className="u-row num">
                  <strong>{fmt(locale, originalIndex + 1)}.</strong>
                  <Badge tone={oc === 'correct' ? 'success' : oc === 'wrong' ? 'danger' : 'neutral'}
                    icon={oc === 'correct' ? 'checkCircle' : oc === 'wrong' ? 'x' : 'eyeOff'}>
                    {t(oc === 'correct' ? 'result.correct'
                      : oc === 'wrong' ? 'result.wrong' : 'result.skipped')}
                  </Badge>
                  {q.difficulty && <StatusBadge value={q.difficulty} />}
                  {q.awarded !== null && (
                    <Badge>{t('result.marksAwarded', { count: fmt(locale, q.awarded, 2) })}</Badge>
                  )}
                  {subjectName.get(q.subjectId) && <Badge>{subjectName.get(q.subjectId)}</Badge>}
                  {chapterName.get(q.chapterId) && <Badge>{chapterName.get(q.chapterId)}</Badge>}
                </p>
                <p className="question-text"><MathText text={q.text} /></p>
                {q.imageUrl && <SafeImage src={q.imageUrl} alt={t('exam.imageAlt')} />}
                {q.type === 'numeric' ? (
                  <>
                    <p className={oc === 'correct' ? 'right' : 'wrong'}>
                      {q.numericSelected
                        ? t('result.yourNumeric', { value: q.numericSelected })
                        : t('result.noAnswer')}
                    </p>
                    {q.numericCorrect && oc !== 'correct' && (
                      <p className="right">
                        {t('result.correctNumeric', {
                          value: `${q.numericCorrect}${q.numericUnit ? ` ${q.numericUnit}` : ''}`,
                        })}
                        {q.numericTolerance && num(q.numericTolerance) > 0 && (
                          <> · {t('passage.numericTolerance', { value: q.numericTolerance })}</>
                        )}
                      </p>
                    )}
                  </>
                ) : (
                  <ol className="u-stack-2 review-list">
                    {q.options.map((o) => {
                      const isCorrect = q.correct.includes(o.id);
                      const isSelected = q.selected.includes(o.id);
                      return (
                        <li key={o.id}
                          className={isCorrect ? 'right' : isSelected ? 'wrong' : undefined}>
                          <MathText text={o.text} />
                          {isCorrect && <> <Icon name="checkCircle" size={16} /></>}
                          {isSelected && !isCorrect && <> <Icon name="x" size={16} /></>}
                          {isSelected && (
                            <span className="u-text-2"> ({t('result.yourAnswer')})</span>
                          )}
                          {isCorrect && !isSelected && (
                            <span className="u-text-2"> ({t('result.correctAnswer')})</span>
                          )}
                        </li>
                      );
                    })}
                  </ol>
                )}
                {oc === 'skipped' && q.type !== 'numeric' && (
                  <p className="u-text-2">{t('result.noAnswer')}</p>
                )}
                {q.explanation && (
                  <p className="u-text-2 u-mt-3">
                    <strong>{t('result.explanation')}:</strong>{' '}
                    <MathText text={q.explanation} />
                  </p>
                )}
                {attemptId !== 'demo' && (
                  <div className="exam-actions">
                    <FavouriteButton questionId={q.id} />
                    <ReportButton questionId={q.id} />
                  </div>
                )}
              </article>
              );
              })}
            </div>
          ))}
      </section>
      )}
    </div>
  );
}

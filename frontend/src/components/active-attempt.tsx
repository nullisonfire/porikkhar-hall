// Running-exam conflict modal: every start path that can hit the
// backend's 409 active_attempt_exists (exam setup incl. only-wrong /
// only-favourites, catalog -> setup, scheduled list/detail + setup
// mini-list, wrong-question drill, result retry-incorrect) routes the
// error through useActiveAttemptConflict instead of a toast. The modal
// shows the running exam's title, live time remaining and answered
// count, and offers Resume, or End (confirm step: submit-and-grade the
// saved answers, or abandon with no result) after which the original
// start is retried automatically.
import { useCallback, useEffect, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { useApp } from '../context/AppContext';
import { api, ApiError } from '../lib/api';
import { localized, num, str } from '../lib/adapters';
import type { Rec } from '../lib/adapters';
import { formatNumber } from '../i18n/messages';
import { Badge, Button, Modal } from './ui';
import { Icon } from './icons';

export interface ActiveAttemptInfo {
  id: string;
  examId: string;
  mode: string;
  source: string;
  titleEn: string;
  titleBn: string;
  deadlineAt: string;
  /** Seconds left when the 409 arrived (server clock); null if unknown. */
  remainingSeconds: number | null;
  answeredCount: number | null;
  questionCount: number | null;
}

/** Parse a 409 active_attempt_exists ApiError; null for anything else.
 *  Tolerates the older payload ({attempt_id, attempt:{id,deadline_at}}). */
export function activeAttemptFromError(err: unknown): ActiveAttemptInfo | null {
  if (!(err instanceof ApiError) || err.code !== 'active_attempt_exists') return null;
  const body = (err.data ?? {}) as Rec;
  const error = (body.error ?? {}) as Rec;
  const attempt = (error.attempt ?? {}) as Rec;
  return activeAttemptFromRecord({ ...attempt, id: attempt.id ?? error.attempt_id });
}

/** Same payload as a history-list row (serializeActiveAttempt shape). */
export function activeAttemptFromRecord(attempt: Rec): ActiveAttemptInfo | null {
  const id = str(attempt.id);
  if (!id) return null;
  const remaining = attempt.remaining_seconds;
  return {
    id,
    examId: str(attempt.exam_id),
    mode: str(attempt.mode),
    source: str(attempt.source),
    titleEn: str(attempt.title_en),
    titleBn: str(attempt.title_bn),
    deadlineAt: str(attempt.deadline_at),
    remainingSeconds: remaining === null || remaining === undefined
      ? null : Math.max(0, num(remaining)),
    answeredCount: attempt.answered_count === null || attempt.answered_count === undefined
      ? null : num(attempt.answered_count),
    questionCount: attempt.question_count === null || attempt.question_count === undefined
      ? null : num(attempt.question_count),
  };
}

/** mm:ss (h:mm:ss past an hour), locale digits. */
export function remainingLabel(locale: 'bn' | 'en', totalSeconds: number): string {
  const s = Math.max(0, Math.floor(totalSeconds));
  const parts = [Math.floor(s / 3600), Math.floor((s % 3600) / 60), s % 60];
  const shown = parts[0] > 0 ? parts : parts.slice(1);
  return shown
    .map((n, i) => formatNumber(locale, n).padStart(i === 0 ? 1 : 2, locale === 'bn' ? '০' : '0'))
    .join(':');
}

export type EndKind = 'submit' | 'abandon';

/**
 * End a running attempt via the existing endpoints/semantics: submit
 * grades the saved answers (idempotent), abandon cancels with no
 * result. Clears the runner's local draft/resume hint for it.
 */
export async function endActiveAttempt(info: ActiveAttemptInfo, kind: EndKind): Promise<void> {
  await api(`/exams/attempts/${info.id}/${kind}`, {
    method: 'POST',
    body: kind === 'submit' ? { idempotency_key: `submit-${info.id}` } : {},
    ...(kind === 'submit' ? { idempotencyKey: `submit-${info.id}` } : {}),
  });
  try {
    localStorage.removeItem(`ph-draft-${info.id}`);
    if (localStorage.getItem('ph-last-attempt') === info.id) {
      localStorage.removeItem('ph-last-attempt');
    }
  } catch { /* ignore */ }
}

export function ActiveAttemptModal({ info, onClose, onResume, onEnd, ending, context = 'conflict' }: {
  info: ActiveAttemptInfo;
  onClose: () => void;
  onResume: () => void;
  onEnd: (kind: EndKind) => void;
  ending: EndKind | null;
  /** 'history': End reloads the list instead of starting a new exam. */
  context?: 'conflict' | 'history';
}) {
  const { t, locale } = useApp();
  const [confirming, setConfirming] = useState(false);
  // Tick down from the server-reported remaining time (immune to a
  // skewed client clock); reset whenever a fresh conflict arrives.
  const [remaining, setRemaining] = useState(info.remainingSeconds);
  useEffect(() => { setRemaining(info.remainingSeconds); setConfirming(false); }, [info]);
  useEffect(() => {
    if (remaining === null || remaining <= 0) return;
    const timer = window.setTimeout(
      () => setRemaining((r) => (r === null ? r : Math.max(0, r - 1))), 1000);
    return () => window.clearTimeout(timer);
  }, [remaining]);

  const title = localized(
    { title_en: info.titleEn, title_bn: info.titleBn }, 'title', locale)
    || t(info.source === 'wrong_questions' ? 'setup.conflictWrongDrill'
      : info.source === 'retry_incorrect' ? 'setup.conflictRetry'
        : info.mode === 'practice' ? 'setup.conflictPractice' : 'setup.conflictGeneric');
  const timeUp = remaining !== null && remaining <= 0;
  const scheduled = info.mode === 'scheduled' || info.mode === 'model_test';

  return (
    <Modal open onClose={ending ? () => undefined : onClose}
      titleKey={confirming ? 'setup.endActiveTitle' : 'setup.conflictTitle'}>
      <div className="u-stack-4">
        <div className="u-stack-2">
          <p className="ds-panel-title u-row">
            <Icon name="timer" size={18} />{title}
          </p>
          <p className="u-row">
            {remaining !== null && (
              <Badge tone={timeUp ? 'danger' : 'warning'} icon="clock">
                <span className="num" role="timer">
                  {timeUp ? t('setup.conflictTimeUp')
                    : t('exam.timeLeft', { time: remainingLabel(locale, remaining) })}
                </span>
              </Badge>
            )}
            {info.answeredCount !== null && info.questionCount !== null && (
              <Badge tone="neutral" icon="clipboard">
                {t('setup.conflictAnswered', {
                  answered: formatNumber(locale, info.answeredCount),
                  total: formatNumber(locale, info.questionCount),
                })}
              </Badge>
            )}
          </p>
        </div>

        {!confirming ? (
          <>
            <p className="u-text-2">
              {t(context === 'history' ? 'setup.historyRunningBody' : 'setup.conflictBody')}
            </p>
            <div className="exam-actions modal-actions">
              <Button icon="play" onClick={onResume}>{t('setup.resumeActive')}</Button>
              <Button variant="danger" icon="x" onClick={() => setConfirming(true)}>
                {t('setup.endActive')}
              </Button>
              <Button variant="secondary" onClick={onClose}>{t('common.cancel')}</Button>
            </div>
          </>
        ) : (
          <>
            <div className="u-stack-3">
              <div className="u-stack-2">
                <Button icon="check" loading={ending === 'submit'}
                  disabled={ending !== null} onClick={() => onEnd('submit')}>
                  {t('setup.endSubmit')}
                </Button>
                <p className="u-small u-text-2">
                  {t(context === 'history' ? 'setup.endSubmitBodyHistory' : 'setup.endSubmitBody', {
                    count: formatNumber(locale, info.answeredCount ?? 0),
                  })}
                </p>
              </div>
              {/* Past the deadline the attempt auto-grades on next touch;
                  abandoning then would discard a result, so submit only. */}
              {!timeUp && (
                <div className="u-stack-2">
                  <Button variant="danger" icon="trash" loading={ending === 'abandon'}
                    disabled={ending !== null} onClick={() => onEnd('abandon')}>
                    {t('setup.endAbandon')}
                  </Button>
                  <p className="u-small u-text-2">
                    {t(context === 'history' ? 'setup.endAbandonBodyHistory' : 'setup.endAbandonBody')}
                  </p>
                </div>
              )}
              {scheduled && (
                <p className="u-small u-text-2 u-row">
                  <Icon name="info" size={15} />{t('setup.endScheduledNote')}
                </p>
              )}
            </div>
            <div className="exam-actions modal-actions">
              <Button variant="secondary" icon="arrowLeft" disabled={ending !== null}
                onClick={() => setConfirming(false)}>
                {t('common.back')}
              </Button>
            </div>
          </>
        )}
      </div>
    </Modal>
  );
}

/**
 * Wire a start path: `if (!conflict.handle(err, retryStart)) toast(err)`
 * and render `conflict.modal`. Ending the running exam retries the
 * original start automatically; a fresh 409 (race) reopens the modal
 * with the new attempt, other failures go to onError.
 */
export function useActiveAttemptConflict(onError: (err: unknown) => void): {
  handle: (err: unknown, retry: () => Promise<void>) => boolean;
  modal: ReactNode;
} {
  const { navigate } = useApp();
  const [info, setInfo] = useState<ActiveAttemptInfo | null>(null);
  const [ending, setEnding] = useState<EndKind | null>(null);
  const retryRef = useRef<(() => Promise<void>) | null>(null);
  const onErrorRef = useRef(onError);
  onErrorRef.current = onError;

  const handle = useCallback((err: unknown, retry: () => Promise<void>): boolean => {
    const parsed = activeAttemptFromError(err);
    if (!parsed) return false;
    retryRef.current = retry;
    setEnding(null);
    setInfo(parsed);
    return true;
  }, []);

  const end = useCallback(async (kind: EndKind) => {
    if (!info || ending) return;
    setEnding(kind);
    try {
      await endActiveAttempt(info, kind);
      const retry = retryRef.current;
      setInfo(null);
      setEnding(null);
      if (retry) await retry();
    } catch (err) {
      setEnding(null);
      // Retry hit another live attempt (or the end itself raced one):
      // show that conflict instead of a dead-end toast.
      if (retryRef.current && handle(err, retryRef.current)) return;
      setInfo(null);
      onErrorRef.current(err);
    }
  }, [info, ending, handle]);

  const modal = info ? (
    <ActiveAttemptModal
      info={info}
      ending={ending}
      onClose={() => setInfo(null)}
      onResume={() => { setInfo(null); navigate(`/exam/${info.id}`); }}
      onEnd={(kind) => void end(kind)}
    />
  ) : null;

  return { handle, modal };
}

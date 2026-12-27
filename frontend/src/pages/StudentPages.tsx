import { useState } from 'react';
import type { FormEvent } from 'react';
import { useApp } from '../context/AppContext';
import {
  DataTable, Field, ListState, Pagination, Skeleton, StatusBadge, Toast,
  useFetch, useToast,
} from '../components/ui';
import { api, ApiError } from '../lib/api';
import {
  formatDate, formatMoney, localized, num, str, unwrapList, unwrapRecord,
} from '../lib/adapters';
import type { Rec } from '../lib/adapters';

// Student commerce + tools. All UI text via i18n keys; server content
// (plan names, announcements, notifications) renders bilingually.

function LoginGate({ children }: { children: React.ReactNode }) {
  const { t, me, authLoading, navigate } = useApp();
  if (authLoading) return <Skeleton rows={4} />;
  if (!me) {
    return (
      <div className="state card" role="alert">
        <p>{t('common.loginRequired')}</p>
        <button type="button" className="btn" onClick={() => navigate('/login')}>
          {t('nav.login')}</button>
      </div>
    );
  }
  return <>{children}</>;
}

export function PlansPage() {
  const { t, locale, me, navigate } = useApp();
  const [toast, showToast] = useToast();
  const [voucher, setVoucher] = useState('');
  const [redeemCode, setRedeemCode] = useState('');
  const { data, error, loading, reload } = useFetch<unknown>('/catalog/plans?per_page=50');
  const plans = unwrapList(data).items;
  async function buy(plan: Rec) {
    if (!me) { navigate('/login'); return; }
    try {
      await api('/orders', {
        method: 'POST',
        body: { plan_id: num(plan.id), voucher_code: voucher || undefined },
      });
      showToast(t('common.doneOk'));
      navigate('/my-orders');
    } catch (e) {
      showToast(e instanceof ApiError ? t(e.messageKey) : t('common.error.body'));
    }
  }
  return (
    <div className="page">
      <Toast message={toast} />
      <h1>{t('plans.title')}</h1>
      <p className="muted">{t('plans.body')}</p>
      <Field labelKey="plans.voucherOptional">
        <input value={voucher} placeholder={t('voucher.codePlaceholder')}
          onChange={(e) => setVoucher(e.target.value)} />
      </Field>
      <ListState loading={loading} error={error} empty={plans.length === 0} onRetry={reload}>
        <div className="grid cols-3">
          {plans.map((plan) => (
            <article className="card" key={str(plan.id)}>
              <h2>{localized(plan, 'name', locale)}</h2>
              <p className="muted">{localized(plan, 'description', locale)}</p>
              <p className="score-big">{formatMoney(locale, plan.price)}</p>
              <p>{t('plans.perDays', { days: num(plan.duration_days) })}</p>
              <button type="button" className="btn" onClick={() => void buy(plan)}>
                {t('plans.buy')}</button>
            </article>
          ))}
        </div>
      </ListState>
      <section className="card form-card" aria-label={t('voucher.redeemTitle')}>
        <h2>{t('voucher.redeemTitle')}</h2>
        <form onSubmit={async (e: FormEvent) => {
          e.preventDefault();
          if (!me) { navigate('/login'); return; }
          try {
            await api('/vouchers/redeem', { method: 'POST', body: { code: redeemCode } });
            showToast(t('voucher.redeemedOk')); setRedeemCode('');
          } catch (err) {
            showToast(err instanceof ApiError ? t(err.messageKey) : t('common.error.body'));
          }
        }}>
          <Field labelKey="admin.voucherCode">
            <input value={redeemCode} required placeholder={t('voucher.codePlaceholder')}
              onChange={(e) => setRedeemCode(e.target.value)} />
          </Field>
          <button type="submit" className="btn">{t('voucher.redeem')}</button>
        </form>
      </section>
    </div>
  );
}

export function MyOrdersPage() {
  const { t, locale } = useApp();
  const [toast, showToast] = useToast();
  const [paying, setPaying] = useState<Rec | null>(null);
  const [method, setMethod] = useState('bkash');
  const [txid, setTxid] = useState('');
  const [amount, setAmount] = useState('');
  const orders = useFetch<unknown>('/orders?per_page=50');
  const subs = useFetch<unknown>('/subscriptions');
  const payAccounts = useFetch<unknown>('/payment-accounts');
  const accountList = payAccounts.data ? unwrapList(payAccounts.data).items : [];
  const orderList = unwrapList(orders.data).items;
  const subList = subs.data ? unwrapList(subs.data).items : [];
  return (
    <LoginGate>
      <div className="page">
        <Toast message={toast} />
        <h1>{t('orders.title')}</h1>
        <h2>{t('orders.subscriptions')}</h2>
        {subList.length === 0
          ? <p className="muted">{t('orders.noSubscription')}</p>
          : (
            <div className="grid cols-2">
              {subList.map((s) => (
                <article className="card" key={str(s.id)}>
                  <StatusBadge value={s.status} />
                  <p>{t('orders.validUntil', { date: formatDate(locale, s.expires_at ?? s.ends_at) })}</p>
                </article>
              ))}
            </div>
          )}
        <ListState loading={orders.loading} error={orders.error}
          empty={orderList.length === 0} onRetry={orders.reload}>
          <DataTable rows={orderList} rowKey="public_code" columns={[
            { labelKey: 'admin.orderCode', render: (r) => str(r.public_code ?? r.code ?? r.id) },
            { labelKey: 'admin.plan', render: (r) => localized((r.plan as Rec) ?? {}, 'name', locale) || str(r.plan_id) },
            { labelKey: 'common.amount', render: (r) => formatMoney(locale, r.total ?? r.amount) },
            { labelKey: 'common.status', render: (r) => <StatusBadge value={r.status} /> },
            { labelKey: 'common.createdAt', render: (r) => formatDate(locale, r.created_at) },
            { labelKey: 'common.actions', render: (r) => (
              <button type="button" className="btn secondary small"
                onClick={() => { setPaying(r); setAmount(str(r.total ?? r.amount)); }}>
                {t('orders.payNow')}</button>
            ) },
          ]} />
        </ListState>
        {paying && (
          <form className="card form-card" onSubmit={async (e: FormEvent) => {
            e.preventDefault();
            try {
              await api(`/orders/${str(paying.public_code ?? paying.id)}/payments`, {
                method: 'POST',
                body: { method, transaction_id: txid, amount: Number(amount) },
              });
              showToast(t('common.doneOk')); setPaying(null); setTxid(''); orders.reload();
            } catch (err) {
              showToast(err instanceof ApiError ? t(err.messageKey) : t('common.error.body'));
            }
          }}>
            <h2>{t('orders.payNow')}</h2>
            <p className="muted">{t('orders.payHint')}</p>
            <section aria-label={t('orders.paymentAccounts')}>
              <h3>{t('orders.paymentAccounts')}</h3>
              {payAccounts.loading ? <Skeleton rows={2} />
                : accountList.length === 0
                  ? <p className="muted">{t('orders.noPaymentAccounts')}</p>
                  : (
                    <div className="grid cols-2">
                      {accountList.map((a) => (
                        <article className="card" key={str(a.id)}>
                          <h4>{localized(a, 'name', locale) || str(a.method)}</h4>
                          <p>{t('orders.method')}: {str(a.method)}</p>
                          <p>{t('orders.accountNumber')}: {str(a.account_number)}</p>
                          {str(a.account_name) && (
                            <p>{t('orders.accountName')}: {str(a.account_name)}</p>
                          )}
                          {localized(a, 'instructions', locale) && (
                            <p className="muted">
                              {t('orders.instructions')}: {localized(a, 'instructions', locale)}
                            </p>
                          )}
                          <button type="button" className="btn secondary small"
                            onClick={() => setMethod(str(a.method))}>
                            {t('common.select')}</button>
                        </article>
                      ))}
                    </div>
                  )}
            </section>
            <Field labelKey="orders.method">
              <select value={method} onChange={(e) => setMethod(e.target.value)}>
                {(accountList.length
                  ? [...new Set(accountList.map((a) => str(a.method)))]
                  : ['bkash', 'nagad', 'rocket', 'upay', 'bank']).map((m) => (
                  <option key={m} value={m}>{m}</option>
                ))}
              </select>
            </Field>
            <Field labelKey="admin.transactionId">
              <input value={txid} required onChange={(e) => setTxid(e.target.value)} />
            </Field>
            <Field labelKey="common.amount">
              <input type="number" min="0" step="0.01" value={amount} required
                onChange={(e) => setAmount(e.target.value)} />
            </Field>
            <div className="exam-actions">
              <button type="submit" className="btn">{t('common.submit')}</button>
              <button type="button" className="btn secondary"
                onClick={() => setPaying(null)}>{t('common.cancel')}</button>
            </div>
          </form>
        )}
      </div>
    </LoginGate>
  );
}

export function ScheduledPage() {
  const { t, locale, navigate } = useApp();
  const [toast, showToast] = useToast();
  const [board, setBoard] = useState<Rec | null>(null);
  const { data, error, loading, reload } = useFetch<unknown>('/exams/available?per_page=50');
  const exams = unwrapList(data).items;
  const leaderboard = useFetch<unknown>(
    board ? `/exams/${str(board.id)}/leaderboard?per_page=50` : null);
  const rows = leaderboard.data ? unwrapList(leaderboard.data).items : [];
  async function start(exam: Rec) {
    try {
      const res = await api<Rec>('/exams/attempts',
        { method: 'POST', body: { exam_id: num(exam.id) } });
      const attempt = unwrapRecord(res, 'attempt');
      navigate(`/exam/${str(attempt.id)}`);
    } catch (e) {
      showToast(e instanceof ApiError ? t(e.messageKey) : t('common.error.body'));
    }
  }
  return (
    <LoginGate>
      <div className="page">
        <Toast message={toast} />
        <h1>{t('scheduled.title')}</h1>
        <ListState loading={loading} error={error} empty={exams.length === 0} onRetry={reload}>
          <div className="grid cols-2">
            {exams.map((exam) => (
              <article className="card" key={str(exam.id)}>
                <h2>{localized(exam, 'title', locale)}</h2>
                <p>
                  <StatusBadge value={exam.mode} />{' '}
                  {exam.is_open
                    ? <span className="badge free">{t('scheduled.openNow')}</span>
                    : <span>{t('scheduled.startsIn', { date: formatDate(locale, exam.starts_at) })}</span>}
                </p>
                <p className="muted">
                  {t('common.minutes', { count: num(exam.duration_minutes) })}
                  {' · '}{t('common.questions', { count: num(exam.question_count) })}
                  {exam.attempts_remaining !== undefined
                    && ` · ${t('scheduled.attemptsLeft', { count: num(exam.attempts_remaining) })}`}
                </p>
                <div className="exam-actions">
                  <button type="button" className="btn" disabled={!exam.is_open}
                    onClick={() => void start(exam)}>{t('scheduled.start')}</button>
                  {!!exam.leaderboard_enabled && (
                    <button type="button" className="btn secondary"
                      onClick={() => setBoard(exam)}>{t('scheduled.leaderboard')}</button>
                  )}
                </div>
              </article>
            ))}
          </div>
        </ListState>
        {board && (
          <section className="card" aria-label={t('leaderboard.title')}>
            <h2>{t('leaderboard.title')} — {localized(board, 'title', locale)}</h2>
            <ListState loading={leaderboard.loading} error={leaderboard.error}
              empty={rows.length === 0} onRetry={leaderboard.reload}>
              <DataTable rows={rows} rowKey="rank" columns={[
                { labelKey: 'leaderboard.rank', render: (r) => str(r.rank) },
                { labelKey: 'leaderboard.student', render: (r) => (
                  <>{str(r.display_name ?? r.name)}{r.is_me ? ` (${t('leaderboard.you')})` : ''}</>
                ) },
                { labelKey: 'leaderboard.score', render: (r) => str(r.score) },
                { labelKey: 'leaderboard.time', render: (r) => str(r.time_spent_seconds ?? r.duration_seconds) },
              ]} />
            </ListState>
            <p><button type="button" className="btn secondary"
              onClick={() => setBoard(null)}>{t('common.close')}</button></p>
          </section>
        )}
      </div>
    </LoginGate>
  );
}

export function HistoryPage() {
  const { t, locale, navigate } = useApp();
  const [page, setPage] = useState(1);
  const { data, error, loading, reload } =
    useFetch<unknown>(`/exams/history?page=${page}&per_page=20`);
  const list = unwrapList(data);
  return (
    <LoginGate>
      <div className="page">
        <h1>{t('history.title')}</h1>
        <ListState loading={loading} error={error} empty={list.items.length === 0} onRetry={reload}>
          <DataTable rows={list.items} columns={[
            { labelKey: 'common.id', render: (r) => str(r.id) },
            { labelKey: 'admin.mode', render: (r) => <StatusBadge value={r.mode} /> },
            { labelKey: 'common.status', render: (r) => <StatusBadge value={r.status} /> },
            { labelKey: 'leaderboard.score', render: (r) => r.score === null || r.score === undefined
              ? '' : `${str(r.score)} / ${str(r.max_score)}` },
            { labelKey: 'common.date', render: (r) => formatDate(locale, r.started_at ?? r.created_at) },
            { labelKey: 'common.actions', render: (r) => r.status === 'in_progress'
              ? (
                <button type="button" className="btn secondary small"
                  onClick={() => navigate(`/exam/${str(r.id)}`)}>{t('history.resume')}</button>
              ) : (
                <button type="button" className="btn secondary small"
                  onClick={() => navigate(`/results/${str(r.id)}`)}>{t('history.viewResult')}</button>
              ) },
          ]} />
          <Pagination page={list.page} pages={list.pages} onPage={setPage} />
        </ListState>
      </div>
    </LoginGate>
  );
}

export function FavouritesPage() {
  const { t, locale } = useApp();
  const [toast, showToast] = useToast();
  const [notes, setNotes] = useState<Record<string, string>>({});
  const { data, error, loading, reload } = useFetch<unknown>('/favourites?per_page=50');
  const items = unwrapList(data).items;
  return (
    <LoginGate>
      <div className="page">
        <Toast message={toast} />
        <h1>{t('favourites.title')}</h1>
        <ListState loading={loading} error={error} empty={items.length === 0} onRetry={reload}>
          <div className="grid">
            {items.map((fav) => {
              const q = (fav.question as Rec | undefined) ?? fav;
              const qid = str(fav.question_id ?? q.id);
              return (
                <article className="card" key={str(fav.id ?? qid)}>
                  <p className="question-text">{localized(q, 'body', locale)}</p>
                  <Field labelKey="favourites.note">
                    <input value={notes[qid] ?? str(fav.note)}
                      placeholder={t('favourites.notePlaceholder')}
                      onChange={(e) => setNotes({ ...notes, [qid]: e.target.value })} />
                  </Field>
                  <div className="exam-actions">
                    <button type="button" className="btn secondary small" onClick={async () => {
                      try {
                        await api('/favourites', {
                          method: 'POST',
                          body: { question_id: num(qid), note: notes[qid] ?? str(fav.note) },
                        });
                        showToast(t('common.savedOk')); reload();
                      } catch (e) {
                        showToast(e instanceof ApiError ? t(e.messageKey) : t('common.error.body'));
                      }
                    }}>{t('common.save')}</button>
                    <button type="button" className="btn danger small" onClick={async () => {
                      try {
                        await api(`/favourites/${qid}`, { method: 'DELETE' });
                        showToast(t('common.deletedOk')); reload();
                      } catch (e) {
                        showToast(e instanceof ApiError ? t(e.messageKey) : t('common.error.body'));
                      }
                    }}>{t('favourites.remove')}</button>
                  </div>
                </article>
              );
            })}
          </div>
        </ListState>
      </div>
    </LoginGate>
  );
}

function Bars({ rows, locale }: { rows: { label: string; value: number }[]; locale: 'bn' | 'en' }) {
  const max = Math.max(1, ...rows.map((r) => r.value));
  return (
    <div className="bars">
      {rows.map((r, i) => (
        <div className="bar-row" key={`${r.label}-${i}`}>
          <span className="bar-label">{r.label}</span>
          <span className="bar-track" role="img"
            aria-label={`${r.label}: ${new Intl.NumberFormat(locale === 'bn' ? 'bn-BD' : 'en-GB').format(r.value)}`}>
            <span className="bar-fill" style={{ transform: `scaleX(${r.value / max})` }} />
          </span>
          <span>{new Intl.NumberFormat(locale === 'bn' ? 'bn-BD' : 'en-GB').format(r.value)}</span>
        </div>
      ))}
    </div>
  );
}

export function AnalyticsPage() {
  const { t, locale } = useApp();
  const { data, error, loading, reload } = useFetch<Rec>('/analytics/summary');
  const stats = data ? unwrapRecord(data, 'analytics', 'data') : {};
  const bySubject = Array.isArray(stats.by_subject) ? stats.by_subject as Rec[] : [];
  const daily = Array.isArray(stats.daily_last_14_days)
    ? stats.daily_last_14_days as Rec[] : [];
  const empty = !loading && !error && num(stats.total_attempts) === 0;
  return (
    <LoginGate>
      <div className="page">
        <h1>{t('analytics.title')}</h1>
        <ListState loading={loading} error={error} empty={empty} onRetry={reload}>
          <div className="grid cols-3">
            {([
              ['analytics.totalAttempts', 'total_attempts'],
              ['analytics.gradedAttempts', 'graded_attempts'],
              ['analytics.inProgress', 'in_progress_attempts'],
              ['analytics.averageScore', 'avg_score_percent'],
              ['analytics.accuracy', 'accuracy_percent'],
              ['analytics.correctTotal', 'correct_total'],
              ['analytics.wrongTotal', 'wrong_total'],
              ['analytics.skippedTotal', 'skipped_total'],
              ['analytics.streakDays', 'streak_days'],
            ] as const).map(([label, key]) => (
              <article className="card" key={key}>
                <h2>{t(label)}</h2>
                <p className="score-big">
                  {new Intl.NumberFormat(locale === 'bn' ? 'bn-BD' : 'en-GB',
                    { maximumFractionDigits: 1 }).format(num(stats[key]))}
                </p>
              </article>
            ))}
          </div>
          {bySubject.length > 0 && (
            <section className="card">
              <h2>{t('analytics.bySubject')}</h2>
              <Bars locale={locale} rows={bySubject.map((s) => ({
                label: localized(s, 'name', locale) || str(s.subject_id),
                value: num(s.accuracy_percent),
              }))} />
            </section>
          )}
          {daily.length > 0 && (
            <section className="card">
              <h2>{t('analytics.daily')}</h2>
              <Bars locale={locale} rows={daily.map((s) => ({
                label: formatDate(locale, s.day) || str(s.day),
                value: num(s.avg_score_percent),
              }))} />
            </section>
          )}
        </ListState>
      </div>
    </LoginGate>
  );
}

export function NotificationsPage() {
  const { t, locale } = useApp();
  const [toast, showToast] = useToast();
  const { data, error, loading, reload } = useFetch<unknown>('/notifications?per_page=50');
  const items = unwrapList(data).items;
  const unread = items.filter((n) => !n.read_at).length;
  async function mark(path: string) {
    try { await api(path, { method: 'POST', body: {} }); reload(); }
    catch (e) { showToast(e instanceof ApiError ? t(e.messageKey) : t('common.error.body')); }
  }
  return (
    <LoginGate>
      <div className="page">
        <Toast message={toast} />
        <h1>{t('notifications.title')}</h1>
        {unread > 0 && (
          <p>
            <span className="badge">{t('notifications.unread', { count: unread })}</span>{' '}
            <button type="button" className="btn secondary small"
              onClick={() => void mark('/notifications/read-all')}>
              {t('notifications.markAllRead')}</button>
          </p>
        )}
        <ListState loading={loading} error={error} empty={items.length === 0} onRetry={reload}>
          <div className="grid">
            {items.map((n) => (
              <article className="card" key={str(n.id)}>
                <h2>{localized(n, 'title', locale)}</h2>
                <p>{localized(n, 'body', locale)}</p>
                <p className="muted">{formatDate(locale, n.created_at)}</p>
                {!n.read_at && (
                  <button type="button" className="btn secondary small"
                    onClick={() => void mark(`/notifications/${str(n.id)}/read`)}>
                    {t('notifications.markRead')}</button>
                )}
              </article>
            ))}
          </div>
        </ListState>
      </div>
    </LoginGate>
  );
}

export function AnnouncementsPage() {
  const { t, locale } = useApp();
  const { data, error, loading, reload } =
    useFetch<unknown>('/catalog/announcements?per_page=50');
  const items = unwrapList(data).items;
  return (
    <div className="page">
      <h1>{t('announcements.title')}</h1>
      <ListState loading={loading} error={error} empty={items.length === 0} onRetry={reload}>
        <div className="grid">
          {items.map((a) => (
            <article className="card" key={str(a.id)}>
              <h2>{localized(a, 'title', locale)}</h2>
              <p>{localized(a, 'body', locale)}</p>
              <p className="muted">{formatDate(locale, a.created_at)}</p>
            </article>
          ))}
        </div>
      </ListState>
    </div>
  );
}

export function ProfilePage() {
  const { t, locale, setLocale, me, refreshMe } = useApp();
  const [toast, showToast] = useToast();
  const [name, setName] = useState('');
  const [phone, setPhone] = useState('');
  const [current, setCurrent] = useState('');
  const [next, setNext] = useState('');
  const [confirm, setConfirm] = useState('');
  const sessions = useFetch<unknown>('/auth/sessions');
  const sessionRows = sessions.data ? unwrapList(sessions.data).items : [];
  const user = (me?.user ?? {}) as unknown as Rec;
  return (
    <LoginGate>
      <div className="page">
        <Toast message={toast} />
        <h1>{t('profile.title')}</h1>
        <form className="card form-card" onSubmit={async (e: FormEvent) => {
          e.preventDefault();
          try {
            await api('/profile', {
              method: 'PATCH',
              body: {
                name: name || str(user.name), phone: phone || str(user.phone), locale,
              },
            });
            showToast(t('profile.savedOk')); await refreshMe();
          } catch (err) {
            showToast(err instanceof ApiError ? t(err.messageKey) : t('common.error.body'));
          }
        }}>
          <Field labelKey="auth.name">
            <input value={name} placeholder={str(user.name)}
              onChange={(e) => setName(e.target.value)} />
          </Field>
          <Field labelKey="common.email">
            <input value={str(user.email)} disabled aria-readonly="true" />
          </Field>
          <Field labelKey="common.phone">
            <input value={phone} placeholder={str(user.phone)}
              onChange={(e) => setPhone(e.target.value)} />
          </Field>
          <Field labelKey="profile.locale">
            <select value={locale} onChange={(e) => setLocale(e.target.value as 'bn' | 'en')}>
              <option value="bn">বাংলা</option>
              <option value="en">English</option>
            </select>
          </Field>
          <button type="submit" className="btn">{t('common.save')}</button>
        </form>
        <form className="card form-card" onSubmit={async (e: FormEvent) => {
          e.preventDefault();
          if (next !== confirm) { showToast(t('error.validation')); return; }
          try {
            await api('/auth/password/change', {
              method: 'POST',
              body: {
                current_password: current, password: next,
                password_confirmation: confirm,
              },
            });
            showToast(t('profile.passwordChanged'));
            setCurrent(''); setNext(''); setConfirm('');
          } catch (err) {
            showToast(err instanceof ApiError ? t(err.messageKey) : t('common.error.body'));
          }
        }}>
          <h2>{t('profile.changePassword')}</h2>
          <Field labelKey="profile.currentPassword">
            <input type="password" required autoComplete="current-password"
              value={current} onChange={(e) => setCurrent(e.target.value)} />
          </Field>
          <Field labelKey="profile.newPassword">
            <input type="password" required minLength={10} autoComplete="new-password"
              value={next} onChange={(e) => setNext(e.target.value)} />
          </Field>
          <Field labelKey="profile.confirmPassword">
            <input type="password" required autoComplete="new-password"
              value={confirm} onChange={(e) => setConfirm(e.target.value)} />
          </Field>
          <button type="submit" className="btn">{t('profile.changePassword')}</button>
        </form>
        <section className="card" aria-label={t('profile.sessions')}>
          <h2>{t('profile.sessions')}</h2>
          <ListState loading={sessions.loading} error={sessions.error}
            empty={sessionRows.length === 0} onRetry={sessions.reload}>
            <DataTable rows={sessionRows} columns={[
              { labelKey: 'common.id', render: (r) => str(r.id) },
              { labelKey: 'admin.ipAddress', render: (r) => str(r.ip_address ?? r.ip) },
              { labelKey: 'profile.sessions', render: (r) => r.is_current
                ? t('profile.thisDevice')
                : t('profile.lastActive', { date: formatDate(locale, r.last_active_at ?? r.last_activity) }) },
              { labelKey: 'common.actions', render: (r) => !r.is_current && (
                <button type="button" className="btn danger small" onClick={async () => {
                  try {
                    await api(`/auth/sessions/${str(r.id)}`, { method: 'DELETE' });
                    showToast(t('common.doneOk')); sessions.reload();
                  } catch (err) {
                    showToast(err instanceof ApiError ? t(err.messageKey) : t('common.error.body'));
                  }
                }}>{t('profile.revoke')}</button>
              ) },
            ]} />
          </ListState>
        </section>
      </div>
    </LoginGate>
  );
}

// Student commerce routes: plans, orders, subscriptions, redeem voucher
// (lazy chunk, perf P0-1). Design slice E: hairline panels, divided lists,
// tabular money, popular plan = accent border only (no gradient).
// Defensive by design: slice-D endpoints are used when present and degrade
// to honest composed/pending states when not — never fake data. All UI
// text via i18n keys (bn + en). Payment/voucher handlers unchanged.
import { useEffect, useRef, useState } from 'react';
import type { FormEvent } from 'react';
import { useApp } from '../context/AppContext';
import {
  Badge, Button, ConfirmDialog, EmptyState, Field, ListState, PageHeader, Pagination, PlanPrice, ProgressBar, SegmentedControl,
  Skeleton, StatusBadge, ToastStack, useFetch, useToasts,
} from '../components/ui';
import { Icon } from '../components/icons';
import { api, ApiError } from '../lib/api';
import {
  formatDate, formatMoney, localized, num, str, unwrapList,
  unwrapRecord,
} from '../lib/adapters';
import type { Rec } from '../lib/adapters';
import {
  currentPlanIds, isFullScope, orderPlanPricing, planPricing, planScopeLabel,
} from '../lib/plans';
import {
  receiptBlocksSubmit, receiptFailed, receiptIdle, receiptStart,
  receiptSubmitId, receiptSucceeded,
} from '../lib/receipt';
import type { ReceiptUploadState } from '../lib/receipt';
import { ReceiptPreview } from '../components/receipt-preview';
import type { MessageKey } from '../i18n/messages';

// --- shared helpers ----------------------------------------------------------
import {
  LoginGate, copyText, errText, fmt,
  uploadFile, useSoftFetch,
} from './student-shared';
import type { UploadedFile } from './student-shared';

const METHOD_KEY: Record<string, MessageKey> = {
  bkash: 'orders.methodBkash', nagad: 'orders.methodNagad',
  rocket: 'orders.methodRocket', upay: 'orders.methodUpay', bank: 'orders.methodBank',
};
export const methodLabel = (t: (k: MessageKey) => string, m: string): string =>
  METHOD_KEY[m.toLowerCase()] ? t(METHOD_KEY[m.toLowerCase()]) : m;

export function SubscriptionCard({ sub }: { sub: Rec }) {
  const { t, locale, navigate } = useApp();
  const active = sub.is_active === true
    || (str(sub.status) === 'active' && Date.parse(str(sub.expires_at)) > Date.now());
  const daysLeft = Math.max(0,
    Math.ceil((Date.parse(str(sub.expires_at)) - Date.now()) / 86400000));
  const totalDays = Math.max(1, Math.round(
    (Date.parse(str(sub.expires_at)) - Date.parse(str(sub.starts_at))) / 86400000));
  const usedPct = active ? Math.min(100, Math.max(0, 100 - (daysLeft / totalDays) * 100)) : 100;
  return (
    <article className="card u-stack-3">
      <p className="u-row u-mt-0">
        <Badge tone={active ? 'success' : 'neutral'} icon="crown">
          {active ? t('subs.active') : t('subs.past')}
        </Badge>
        <StatusBadge value={sub.status} />
        <Badge tone={isFullScope(sub) ? 'accent' : undefined}>
          {planScopeLabel(sub, locale, t('plans.scopeFull'), t('plans.scopeLevel'))}
        </Badge>
      </p>
      <p className="muted u-mt-0">
        {t('subs.startsOn', { date: formatDate(locale, sub.starts_at) })}
        {' · '}{t('stu.expiresOn', { date: formatDate(locale, sub.expires_at) })}
      </p>
      {active && (
        <>
          <ProgressBar value={usedPct} tone={daysLeft <= 7 ? 'warning' : 'accent'}
            ariaLabel={t('stu.daysLeft', { count: fmt(locale, daysLeft) })} />
          <p className="u-mt-0">
            <strong className="num">{t('stu.daysLeft', { count: fmt(locale, daysLeft) })}</strong>
          </p>
        </>
      )}
      <div className="exam-actions u-mt-0">
        <Button variant={active ? 'secondary' : 'primary'} size="sm" icon="refresh"
          onClick={() => navigate('/plans')}>
          {t('subs.renew')}
        </Button>
      </div>
    </article>
  );
}

export function PlansPage() {
  const { t, locale, me, navigate } = useApp();
  const [toasts, push] = useToasts();
  const [voucher, setVoucher] = useState('');
  const [filter, setFilter] = useState('all');
  const [buying, setBuying] = useState('');
  const { data, error, loading, reload } = useFetch<unknown>('/catalog/plans?per_page=50');
  const subs = useSoftFetch(me ? '/subscriptions' : null);
  // Current-plan marking waits until subscriptions are known: while the
  // fetch is pending/failed, unknown must not render as "Free is your
  // current plan" for a paying subscriber.
  const subsKnown = !me || subs.data !== null;
  const allPlans = unwrapList(data).items;
  const plans = allPlans.filter((p) => {
    if (filter === 'full') return isFullScope(p);
    if (filter === 'level') return !isFullScope(p);
    return true;
  });
  const currentIds = me && subsKnown
    ? currentPlanIds(allPlans, subs.data ? unwrapList(subs.data).items : [])
    : new Set<string>();
  async function buy(plan: Rec) {
    if (!me) { navigate('/login'); return; }
    setBuying(str(plan.id));
    try {
      const res = await api<Rec>('/orders', {
        method: 'POST',
        body: { plan_id: num(plan.id), voucher_code: voucher.trim() || undefined },
      });
      const order = unwrapRecord(res, 'order');
      push(t('plans.orderCreated'));
      navigate(`/my-orders?order=${encodeURIComponent(str(order.public_code ?? order.id))}`);
    } catch (e) { push(errText(t, e), 'danger'); } finally { setBuying(''); }
  }
  return (
    <div className="page">
      <ToastStack items={toasts} />
      <PageHeader titleKey="plans.title" bodyKey="plans.body"
        actions={(
          <Button variant="secondary" icon="ticket" onClick={() => navigate('/redeem-voucher')}>
            {t('nav.redeem')}
          </Button>
        )} />
      <div className="ds-toolbar">
        <SegmentedControl ariaLabel={t('plans.title')} value={filter} onChange={setFilter}
          options={[
            { value: 'all', label: t('plans.filterAll') },
            { value: 'full', label: t('plans.filterFull'), icon: 'crown' },
            { value: 'level', label: t('plans.filterLevel'), icon: 'layers' },
          ]} />
        <span className="spacer" />
        <Field labelKey="plans.voucherOptional">
          <input value={voucher} placeholder={t('voucher.codePlaceholder')} maxLength={64}
            autoComplete="off" autoCapitalize="characters" className="mono"
            onChange={(e) => setVoucher(e.target.value)} />
        </Field>
      </div>
      <p className="u-meta u-mb-4">{t('plans.voucherHint')}</p>
      {!!me && subs.failed && (
        <div className="alert warn u-row u-mb-4" role="alert">
          <Icon name="alert" size={18} />
          <span>{t('plans.subsUnknown')}</span>
          <Button variant="secondary" size="sm" icon="refresh"
            loading={subs.loading} onClick={subs.reload}>
            {t('common.retry')}
          </Button>
        </div>
      )}
      <ListState loading={loading} error={error} empty={plans.length === 0}
        onRetry={reload} skeleton="cards" emptyState={(<EmptyState icon="card" titleKey="plans.title" bodyKey="plans.emptyBody" />)}>
        <div className="grid cols-3 stagger">
          {plans.map((plan) => {
            // Effective price = special/promo when active (what
            // checkout charges); base shown struck through by PlanPrice.
            const price = planPricing(plan).effective;
            const days = Math.max(1, num(plan.duration_days));
            const popular = plan.is_popular === true || plan.popular === true;
            const isCurrent = currentIds.has(str(plan.id));
            const full = isFullScope(plan);
            return (
              <article className={`card price-card${popular ? ' popular' : ''}`} key={str(plan.id)}
                aria-current={popular ? 'true' : undefined}>
                <p className="u-row u-mt-0">
                  {popular && <Badge tone="accent" icon="star">{t('plans.popular')}</Badge>}
                  {isCurrent && <Badge tone="success" icon="checkCircle">{t('plans.current')}</Badge>}
                  <Badge tone={full ? 'success' : undefined}>
                    {planScopeLabel(plan, locale, t('plans.scopeFull'), t('plans.scopeLevel'))}
                  </Badge>
                </p>
                <h2 className="ds-section-title u-mt-0">{localized(plan, 'name', locale)}</h2>
                {localized(plan, 'description', locale) && (
                  <p className="muted u-mt-0">{localized(plan, 'description', locale)}</p>
                )}
                <PlanPrice plan={plan} />
                <ul className="ds-list u-mt-2">
                  <li className="ds-list-row">
                    <Icon name="check" size={16} />
                    <span>{planScopeLabel(plan, locale, t('plans.scopeFull'), t('plans.scopeLevel'))}</span>
                  </li>
                  <li className="ds-list-row">
                    <Icon name="calendar" size={16} />
                    <span className="num">{t('plans.perDays', { days: fmt(locale, days) })}</span>
                  </li>
                  <li className="ds-list-row">
                    <Icon name="card" size={16} />
                    <span className="num">
                      {t('plans.perDay', { amount: formatMoney(locale, price / days) })}
                    </span>
                  </li>
                </ul>
                <Button variant={popular ? 'primary' : 'secondary'}
                  icon={isCurrent ? 'checkCircle' : 'card'}
                  loading={buying === str(plan.id)}
                  disabled={isCurrent || (!!buying && buying !== str(plan.id))}
                  aria-current={isCurrent ? 'true' : undefined}
                  onClick={() => void buy(plan)} className="u-full u-mt-4">
                  {isCurrent ? t('plans.current') : t('plans.buy')}
                </Button>
              </article>
            );
          })}
        </div>
      </ListState>
    </div>
  );
}

function OrderPayForm({ order, onDone }: { order: Rec; onDone: () => void }) {
  const { t, locale } = useApp();
  const [toasts, push] = useToasts();
  const accounts = useFetch<unknown>('/payment-accounts');
  const accountList = accounts.data ? unwrapList(accounts.data).items : [];
  const methods = accountList.length
    ? [...new Set(accountList.map((a) => str(a.method)))]
    : ['bkash', 'nagad', 'rocket', 'upay', 'bank'];
  const [method, setMethod] = useState('bkash');
  useEffect(() => {
    if (methods.length && !methods.includes(method)) setMethod(methods[0]);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [accountList.length]);
  const [txid, setTxid] = useState('');
  const [amount, setAmount] = useState(str(order.total_amount ?? order.total ?? order.amount));
  const [senderName, setSenderName] = useState('');
  const [senderNumber, setSenderNumber] = useState('');
  const [bankName, setBankName] = useState('');
  // Receipt upload state machine (lib/receipt): picking a new file drops
  // the previous verified id at once, submit is disabled while uploading
  // (and the handler awaits the in-flight upload as a backstop, e.g.
  // Enter-key submit), so a stale attachment id can never be sent.
  const [receiptState, setReceiptState] =
    useState<ReceiptUploadState<File, UploadedFile>>(receiptIdle);
  const receiptStateRef = useRef(receiptState);
  const uploadRef = useRef<{ file: File; promise: Promise<UploadedFile> } | null>(null);
  const fileInputRef = useRef<HTMLInputElement>(null);
  const [busy, setBusy] = useState(false);
  const applyReceipt = (
    next: (s: ReceiptUploadState<File, UploadedFile>) => ReceiptUploadState<File, UploadedFile>,
  ) => {
    receiptStateRef.current = next(receiptStateRef.current);
    setReceiptState(receiptStateRef.current);
  };
  const revokePreview = () => {
    const cur = receiptStateRef.current;
    if (cur.status !== 'idle' && cur.previewUrl.startsWith('blob:')) {
      URL.revokeObjectURL(cur.previewUrl);
    }
  };
  const startReceiptUpload = (file: File) => {
    revokePreview();
    const previewUrl = file.type.startsWith('image/') ? URL.createObjectURL(file) : '';
    applyReceipt(() => receiptStart(file, previewUrl));
    const promise = uploadFile(file, 'payment_receipt');
    uploadRef.current = { file, promise };
    promise.then((up) => {
      if (uploadRef.current?.file !== file) return; // removed/replaced
      applyReceipt((st) => receiptSucceeded(st, file, up));
      push(t('orders.receiptAttached'));
    }).catch((err: unknown) => {
      if (uploadRef.current?.file !== file) return;
      applyReceipt((st) => receiptFailed(st, file, err));
      push(err instanceof ApiError && err.code === 'storage_not_configured'
        ? t('stu.storageOff') : errText(t, err), 'danger');
    });
  };
  const removeReceipt = () => {
    uploadRef.current = null;
    revokePreview();
    applyReceipt(() => receiptIdle());
    if (fileInputRef.current) fileInputRef.current.value = '';
  };
  const rejected = str(order.status) === 'rejected';
  return (
    <form className="ds-panel" aria-busy={busy || receiptState.status === 'uploading' || undefined}
      onSubmit={async (e: FormEvent) => {
        e.preventDefault(); if (busy) return; setBusy(true);
        try {
          // Backstop for Enter-key submit while the button is disabled:
          // wait for the in-flight upload, then send its verified id.
          if (receiptStateRef.current.status === 'uploading' && uploadRef.current) {
            try { await uploadRef.current.promise; } catch { return; } // upload handler toasted
          }
          const state = receiptStateRef.current;
          if (state.status === 'error') { push(t('orders.receiptFailed'), 'danger'); return; }
          if (state.status === 'uploading') { push(t('stu.uploading'), 'danger'); return; }
          const receiptId = receiptSubmitId(state);
          await api(`/orders/${encodeURIComponent(str(order.public_code ?? order.id))}/payments`, {
            method: 'POST',
            body: {
              method, transaction_id: txid.trim(), amount: Number(amount),
              sender_name: senderName.trim() || undefined,
              sender_number: senderNumber.trim() || undefined,
              bank_name: bankName.trim() || undefined,
              attachment_id: receiptId, receipt_attachment_id: receiptId,
            },
          });
          push(t('orders.paySubmitted')); onDone();
        } catch (err) { push(errText(t, err), 'danger'); } finally { setBusy(false); }
      }}>
      <ToastStack items={toasts} />
      <div className="ds-panel-head">
        <h3 className="ds-panel-title u-mt-0">{rejected ? t('orders.resubmit') : t('orders.payNow')}</h3>
        <span className="num">
          {formatMoney(locale, order.total_amount ?? order.total ?? order.amount)}
        </span>
      </div>
      {rejected && (
        <div className="alert error" role="alert">
          <Icon name="alert" size={18} /><span>{t('orders.rejectedHint')}</span>
        </div>
      )}
      <p className="muted u-mt-0">{t('orders.payHint')}</p>
      <h4>{t('orders.paymentAccounts')}</h4>
      {accounts.loading ? <Skeleton rows={2} />
        : accountList.length === 0
          ? <p className="muted">{t('orders.noPaymentAccounts')}</p>
          : (
            <div className="grid cols-2 cols-2-wide" role="radiogroup" aria-label={t('orders.method')}>
              {accountList.map((a) => {
                const selected = method === str(a.method);
                return (
                  <article className="option" key={str(a.id)} role="radio" aria-checked={selected}>
                    <div className="u-grow u-stack-2">
                      <p className="u-row u-mt-0">
                        <strong>{localized(a, 'name', locale) || methodLabel(t, str(a.method))}</strong>
                        <Badge tone={selected ? 'accent' : 'neutral'}>{methodLabel(t, str(a.method))}</Badge>
                        {selected && <Icon name="check" size={16} className="u-ms-auto" />}
                      </p>
                      <p className="u-mt-0">
                        <span className="u-meta">{t('orders.accountNumber')}</span>{' '}
                        <strong className="mono num u-break-anywhere">{str(a.account_number)}</strong>
                      </p>
                      {str(a.account_name) && (
                        <p className="u-mt-0 muted">
                          {t('orders.accountName')}: {str(a.account_name)}
                        </p>
                      )}
                      {localized(a, 'instructions', locale) && (
                        <p className="muted u-mt-0">{localized(a, 'instructions', locale)}</p>
                      )}
                      <div className="exam-actions u-mt-2">
                        <Button variant={selected ? 'primary' : 'secondary'} size="sm" icon="check"
                          aria-pressed={selected}
                          onClick={() => setMethod(str(a.method))}>
                          {t('common.select')}
                        </Button>
                        <Button variant="ghost" size="sm" icon="copy" onClick={async () => {
                          push(await copyText(str(a.account_number))
                            ? t('stu.copied') : t('stu.copyFailed'));
                        }}>{t('orders.copyNumber')}</Button>
                      </div>
                    </div>
                  </article>
                );
              })}
            </div>
          )}
      <hr className="ds-divider" />
      <div className="grid cols-2">
        <Field labelKey="orders.method">
          <select value={method} onChange={(e) => setMethod(e.target.value)}>
            {methods.map((m) => <option key={m} value={m}>{methodLabel(t, m)}</option>)}
          </select>
        </Field>
        <Field labelKey="admin.transactionId">
          <input value={txid} required minLength={3} maxLength={128} className="mono"
            autoComplete="off" autoCapitalize="characters"
            onChange={(e) => setTxid(e.target.value)} />
        </Field>
        <Field labelKey="common.amount">
          <input type="number" min="0" step="0.01" value={amount} required
            inputMode="decimal" className="num"
            onChange={(e) => setAmount(e.target.value)} />
        </Field>
        <Field labelKey="orders.senderName">
          <input value={senderName} maxLength={120} autoComplete="name"
            onChange={(e) => setSenderName(e.target.value)} />
        </Field>
        <Field labelKey="orders.senderNumber">
          <input value={senderNumber} maxLength={32} inputMode="tel" autoComplete="tel"
            className="num" onChange={(e) => setSenderNumber(e.target.value)} />
        </Field>
        <Field labelKey="orders.bankName">
          <input value={bankName} maxLength={120}
            onChange={(e) => setBankName(e.target.value)} />
        </Field>
      </div>
      <Field labelKey="orders.receipt" hintKey="common.optional">
        <input ref={fileInputRef} type="file"
          accept="image/jpeg,image/png,image/webp,application/pdf"
          aria-label={t('orders.receipt')} disabled={busy}
          onChange={(e) => {
            const file = e.target.files?.[0];
            if (!file) return;
            if (file.size > 5 * 1024 * 1024) {
              push(t('stu.fileTooBig', { mb: fmt(locale, 5) }), 'danger');
              e.target.value = ''; return;
            }
            startReceiptUpload(file);
          }} />
      </Field>
      {receiptState.status !== 'idle' && (
        <div className="u-stack-2 u-mt-2">
          {receiptState.previewUrl
            ? (
              <img src={receiptState.previewUrl} alt={receiptState.file.name}
                style={{
                  display: 'block', maxWidth: 'min(220px, 100%)', maxHeight: 220,
                  width: 'auto', height: 'auto', borderRadius: 8,
                  border: '1px solid var(--border)',
                }} />
            )
            : (
              <p className="u-row u-mt-0">
                <Icon name="receipt" size={20} />
                <span className="u-break-anywhere u-min-w-0">{receiptState.file.name}</span>
              </p>
            )}
          {receiptState.status === 'uploading' && (
            <p role="status" className="u-row u-mt-0">
              <span className="spinner" aria-hidden="true" />{t('stu.uploading')}
            </p>
          )}
          {receiptState.status === 'ready' && (
            <p className="u-row u-mt-0">
              <Badge tone="success" icon="receipt">
                <span className="u-break-anywhere u-min-w-0">
                  {t('orders.receiptAttached')} · {receiptState.file.name}
                </span>
              </Badge>
            </p>
          )}
          {receiptState.status === 'error' && (
            <div className="alert error" role="alert">
              <Icon name="alert" size={18} /><span>{t('orders.receiptFailed')}</span>
            </div>
          )}
          <p className="u-row u-mt-0">
            {receiptState.status === 'error' && (
              <Button variant="secondary" size="sm" icon="refresh"
                onClick={() => startReceiptUpload(receiptState.file)}>
                {t('orders.receiptRetry')}
              </Button>
            )}
            <Button variant="ghost" size="sm" onClick={removeReceipt}>
              {t('stu.removeFile')}
            </Button>
          </p>
        </div>
      )}
      <Button type="submit" size="lg" loading={busy} icon="send" className="u-full u-mt-4"
        disabled={receiptBlocksSubmit(receiptState)}>
        {rejected ? t('orders.resubmit') : t('common.submit')}
      </Button>
    </form>
  );
}

function OrderDetail({ code, onClose, onChanged }: {
  code: string; onClose: () => void; onChanged?: () => void;
}) {
  const { t, locale } = useApp();
  const [toasts, push] = useToasts();
  const [cancelOpen, setCancelOpen] = useState(false);
  const [cancelling, setCancelling] = useState(false);
  const detail = useFetch<unknown>(`/orders/${encodeURIComponent(code)}`);
  const order = detail.data ? unwrapRecord(detail.data, 'order', 'data') : {};
  const payments: Rec[] = Array.isArray(order.payments) ? order.payments as Rec[] : [];
  const plan = (order.plan ?? {}) as Rec;
  const pricing = orderPlanPricing(order);
  const status = str(order.status);
  const step = status === 'approved' ? 3 : payments.length || status === 'payment_submitted' ? 2 : 1;
  return (
    <section aria-label={t('orders.detail')} className="u-stack-4 u-mt-6">
      <ToastStack items={toasts} />
      <div className="u-row-between">
        <h2 className="ds-section-title u-mt-0">{t('orders.detail')} — <span className="mono u-break-anywhere">{code}</span></h2>
        <Button variant="secondary" size="sm" onClick={onClose}>{t('common.close')}</Button>
      </div>
      <ListState loading={detail.loading} error={detail.error} empty={!detail.data}
        onRetry={detail.reload} skeleton="cards">
        <div className="grid cols-2 cols-2-wide">
          <section className="ds-panel">
            <div className="ds-panel-head">
              <h3 className="ds-panel-title u-mt-0">{t('orders.summary')}</h3>
              <StatusBadge value={status} />
            </div>
            {localized(plan, 'name', locale) && (
              <p className="u-mt-0">
                <strong>{localized(plan, 'name', locale)}</strong>{' '}
                <Badge>{planScopeLabel(plan, locale, t('plans.scopeFull'), t('plans.scopeLevel'))}</Badge>
              </p>
            )}
            <div className="ds-list">
              {pricing?.special !== null && pricing !== null && (
                <p className="ds-list-row u-row-between u-mt-0">
                  <span className="muted">{t('orders.listPrice')}</span>
                  <s className="num">{formatMoney(locale, pricing.base)}</s>
                </p>
              )}
              <p className="ds-list-row u-row-between u-mt-0">
                <span className="muted">
                  {t('orders.subtotal')}
                  {pricing?.special !== null && pricing !== null && (
                    <>
                      {' '}
                      <Badge tone="warning">
                        {t('pricing.specialPrice')}
                        {pricing.savePct !== null && pricing.savePct >= 1
                          ? ` · ${t('pricing.savePct', {
                            value: fmt(locale, pricing.savePct),
                          })}`
                          : ''}
                      </Badge>
                    </>
                  )}
                </span>
                <span className="num">{formatMoney(locale, order.amount)}</span>
              </p>
              {num(order.discount_amount) > 0 && (
                <p className="ds-list-row u-row-between u-mt-0">
                  <span className="muted">{t('orders.discount')}</span>
                  <Badge tone="success">
                    <span className="num">−{formatMoney(locale, order.discount_amount)}</span>
                  </Badge>
                </p>
              )}
              <p className="ds-list-row u-row-between u-mt-0">
                <strong>{t('orders.total')}</strong>
                <strong className="num">
                  {formatMoney(locale, order.total_amount ?? order.total ?? order.amount)}
                </strong>
              </p>
            </div>
            <h4>{t('orders.timeline')}</h4>
            <ol className="ds-list">
              {(['orders.stepCreated', 'orders.stepPaid', 'orders.stepDone'] as MessageKey[])
                .map((key, i) => {
                  const done = step > i;
                  const current = step === i + 1 && status !== 'approved';
                  return (
                    <li key={key} className="ds-list-row"
                      aria-current={current ? 'step' : undefined}>
                      <Icon name={done ? 'checkCircle' : 'circleDot'} size={18}
                        className={done ? undefined : 'u-text-3'} />
                      <span className={done ? undefined : 'u-text-3'}>{t(key)}</span>
                    </li>
                  );
                })}
            </ol>
          </section>
          <section className="ds-panel">
            <div className="ds-panel-head">
              <h3 className="ds-panel-title u-mt-0">{t('orders.paymentsHistory')}</h3>
              {payments.length > 0 && <span className="u-meta num">{fmt(locale, payments.length)}</span>}
            </div>
            {payments.length === 0
              ? <p className="muted u-mt-0">{t('orders.noPayments')}</p>
              : (
                <div className="ds-list">
                  {payments.map((p) => (
                    <article key={str(p.id)} className="ds-list-row">
                      <div className="u-grow u-stack-2">
                        <p className="u-row u-mt-0">
                          <strong>{methodLabel(t, str(p.method))}</strong>
                          <StatusBadge value={p.status} />
                          <span className="num u-ms-auto">{formatMoney(locale, p.amount)}</span>
                        </p>
                        <p className="muted u-mt-0 u-small">
                          {t('admin.transactionId')}: <span className="mono u-break-anywhere">{str(p.transaction_id)}</span>
                          {' · '}{formatDate(locale, p.created_at)}
                          {str(p.sender_number) && ` · ${str(p.sender_number)}`}
                          {str(p.bank_name) && ` · ${str(p.bank_name)}`}
                        </p>
                        <ReceiptPreview payment={p} />
                        {str(p.admin_note ?? p.reject_reason) && (
                          <p className="field-error u-mt-0">{str(p.admin_note ?? p.reject_reason)}</p>
                        )}
                      </div>
                    </article>
                  ))}
                </div>
              )}
          </section>
        </div>
        {status !== 'approved' && status !== 'cancelled' && (
          <OrderPayForm order={order} onDone={detail.reload} />
        )}
        {(status === 'pending' || status === 'rejected') && (
          <div className="exam-actions u-mt-0">
            <Button variant="danger" size="sm" icon="x" onClick={() => setCancelOpen(true)}>
              {t('orders.cancel')}
            </Button>
          </div>
        )}
        <ConfirmDialog open={cancelOpen} titleKey="orders.cancelTitle"
          messageKey="orders.cancelBody" confirmKey="orders.cancelYes"
          onCancel={() => setCancelOpen(false)}
          onConfirm={async () => {
            if (cancelling) return;
            setCancelling(true);
            try {
              await api(`/orders/${encodeURIComponent(code)}/cancel`,
                { method: 'POST', body: {} });
              setCancelOpen(false);
              push(t('orders.cancelledOk'));
              detail.reload(); onChanged?.();
            } catch (e) { push(errText(t, e), 'danger'); }
            finally { setCancelling(false); }
          }} />
      </ListState>
    </section>
  );
}

export function MyOrdersPage() {
  const { t, locale, navigate } = useApp();
  const [page, setPage] = useState(1);
  const [selected, setSelected] = useState(
    () => new URLSearchParams(window.location.search).get('order') ?? '');
  const orders = useFetch<unknown>(`/orders?page=${page}&per_page=20`);
  const list = unwrapList(orders.data);
  return (
    <LoginGate>
      <div className="page">
        <PageHeader titleKey="orders.title" bodyKey="orders.body"
          actions={(
            <Button variant="secondary" icon="crown" onClick={() => navigate('/plans')}>
              {t('orders.viewPlans')}
            </Button>
          )} />
        <ListState loading={orders.loading} error={orders.error}
          empty={list.items.length === 0} onRetry={orders.reload} skeleton="cards" emptyState={(<EmptyState icon="receipt" titleKey="orders.title" bodyKey="orders.emptyBody"
            action={(
              <Button icon="crown" onClick={() => navigate('/plans')}>{t('orders.viewPlans')}</Button>
            )} />)}>
          <section className="ds-panel">
            <div className="ds-list">
              {list.items.map((o) => {
                const plan = (o.plan ?? {}) as Rec;
                const code = str(o.public_code ?? o.id);
                const isSelected = selected === code;
                return (
                  <article className="ds-list-row" key={code}
                    aria-current={isSelected ? 'true' : undefined}>
                    <div className="u-grow u-stack-2">
                      <p className="u-row u-mt-0">
                        <Badge icon="receipt"><span className="mono u-break-anywhere">{code}</span></Badge>
                        <StatusBadge value={o.status} />
                        {isSelected && <Badge tone="accent" icon="check">{t('orders.detail')}</Badge>}
                      </p>
                      <p className="u-mt-0">
                        <strong>{localized(plan, 'name', locale)}</strong>
                        <span className="muted"> · {formatDate(locale, o.created_at)}</span>
                        {num(o.discount_amount) > 0 && (
                          <span className="muted num">
                            {' · '}{t('orders.discount')}: −{formatMoney(locale, o.discount_amount)}
                          </span>
                        )}
                      </p>
                    </div>
                    <span className="num">
                      <strong>{formatMoney(locale, o.total_amount ?? o.total ?? o.amount)}</strong>
                    </span>
                    <Button size="sm" variant={isSelected ? 'secondary' : 'primary'}
                      icon={str(o.status) === 'approved' ? 'eye' : 'card'}
                      aria-pressed={isSelected}
                      onClick={() => setSelected(code)}>
                      {str(o.status) === 'approved' ? t('orders.detail') : t('orders.payNow')}
                    </Button>
                  </article>
                );
              })}
            </div>
          </section>
          <Pagination page={list.page} pages={list.pages} onPage={setPage} />
        </ListState>
        {selected && <OrderDetail code={selected} onClose={() => setSelected('')} onChanged={orders.reload} />}
      </div>
    </LoginGate>
  );
}

export function SubscriptionsPage() {
  const { t, locale, navigate } = useApp();
  const subs = useFetch<unknown>('/subscriptions');
  const orders = useSoftFetch('/orders?per_page=10');
  const list = subs.data ? unwrapList(subs.data).items : [];
  const active = list.filter((s) => s.is_active === true
    || (str(s.status) === 'active' && Date.parse(str(s.expires_at)) > Date.now()));
  const past = list.filter((s) => !active.includes(s));
  const orderList = orders.data ? unwrapList(orders.data).items : [];
  return (
    <LoginGate>
      <div className="page">
        <PageHeader titleKey="subs.title" bodyKey="subs.body"
          actions={(
            <>
              <Button variant="secondary" icon="ticket" onClick={() => navigate('/redeem-voucher')}>
                {t('nav.redeem')}
              </Button>
              <Button icon="crown" onClick={() => navigate('/plans')}>{t('nav.plans')}</Button>
            </>
          )} />
        <ListState loading={subs.loading} error={subs.error} empty={list.length === 0}
          onRetry={subs.reload} skeleton="cards" emptyState={(<EmptyState icon="crown" titleKey="subs.title" bodyKey="subs.emptyBody"
            action={(
              <Button icon="crown" onClick={() => navigate('/plans')}>{t('orders.viewPlans')}</Button>
            )} />)}>
          <div className="u-stack-6">
            {active.length > 0 && (
              <section>
                <h2 className="ds-section-title u-mt-0">{t('subs.active')}</h2>
                <div className="grid cols-2 stagger">
                  {active.map((s) => <SubscriptionCard key={str(s.id)} sub={s} />)}
                </div>
              </section>
            )}
            {past.length > 0 && (
              <section>
                <h2 className="ds-section-title u-mt-0">{t('subs.past')}</h2>
                <div className="grid cols-2">
                  {past.map((s) => <SubscriptionCard key={str(s.id)} sub={s} />)}
                </div>
              </section>
            )}
            {orderList.length > 0 && (
              <section className="ds-panel">
                <div className="ds-panel-head">
                  <h2 className="ds-panel-title u-mt-0">{t('subs.orderHistory')}</h2>
                </div>
                <div className="ds-list">
                  {orderList.map((o) => (
                    <p key={str(o.public_code ?? o.id)} className="ds-list-row u-row u-mt-0">
                      <Badge icon="receipt"><span className="mono u-break-anywhere">{str(o.public_code ?? o.id)}</span></Badge>
                      <StatusBadge value={o.status} />
                      <span className="num">{formatMoney(locale, o.total_amount ?? o.amount)}</span>
                      <span className="muted">{formatDate(locale, o.created_at)}</span>
                      <Button variant="ghost" size="sm" className="u-ms-auto"
                        onClick={() => navigate(`/my-orders?order=${encodeURIComponent(str(o.public_code ?? o.id))}`)}>
                        {t('orders.detail')}
                      </Button>
                    </p>
                  ))}
                </div>
              </section>
            )}
          </div>
        </ListState>
      </div>
    </LoginGate>
  );
}

export function RedeemPage() {
  const { t, locale, navigate } = useApp();
  const [toasts, push] = useToasts();
  const [code, setCode] = useState('');
  const [busy, setBusy] = useState(false);
  const [granted, setGranted] = useState<Rec | null>(null);
  return (
    <LoginGate>
      <div className="page form-card">
        <ToastStack items={toasts} />
        <PageHeader titleKey="redeem.title" bodyKey="redeem.body" />
        {granted ? (
          <section className="ds-panel ds-empty result-reveal" role="status">
            <span className="icon-tile tone-success big" aria-hidden="true">
              <Icon name="trophy" size={26} />
            </span>
            <h2 className="ds-section-title">{t('redeem.successTitle')}</h2>
            <p className="muted">{t('redeem.successBody')}</p>
            {str(granted.expires_at) && (
              <p className="num">{t('orders.validUntil', { date: formatDate(locale, granted.expires_at) })}</p>
            )}
            <div className="exam-actions u-justify-center">
              <Button icon="dashboard" onClick={() => navigate('/dashboard')}>
                {t('redeem.goDashboard')}
              </Button>
              <Button variant="secondary" onClick={() => navigate('/subscriptions')}>
                {t('nav.subscriptions')}
              </Button>
            </div>
          </section>
        ) : (
          <form className="ds-panel" aria-busy={busy || undefined} onSubmit={async (e: FormEvent) => {
            e.preventDefault(); setBusy(true);
            try {
              const res = await api<Rec>('/vouchers/redeem',
                { method: 'POST', body: { code: code.trim() } });
              setGranted(unwrapRecord(res, 'subscription', 'data'));
              push(t('voucher.redeemedOk'));
            } catch (err) { push(errText(t, err), 'danger'); } finally { setBusy(false); }
          }}>
            <div className="u-mb-4"><span className="icon-tile big" aria-hidden="true"><Icon name="ticket" size={26} /></span></div>
            <Field labelKey="admin.voucherCode">
              <input value={code} required maxLength={64} autoComplete="off"
                autoCapitalize="characters" className="mono"
                placeholder={t('voucher.codePlaceholder')}
                onChange={(e) => setCode(e.target.value)} />
            </Field>
            <p className="muted">{t('redeem.discountHint')}</p>
            <Button type="submit" size="lg" loading={busy} icon="ticket" className="u-full">
              {t('voucher.redeem')}
            </Button>
          </form>
        )}
      </div>
    </LoginGate>
  );
}

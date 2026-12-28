// Student commerce routes: plans, orders, subscriptions, redeem voucher
// (lazy chunk, perf P0-1).
// Defensive by design: slice-D endpoints (/dashboard, /wrong-questions,
// /security/overview, /policies/status, targeted /announcements) are used
// when present and degrade to honest composed/pending states when not —
// never fake data. All UI text via i18n keys (bn + en).
import { useEffect, useState } from 'react';
import type { FormEvent } from 'react';
import { useApp } from '../context/AppContext';
import {
  Badge, Button, ConfirmDialog, EmptyState, Field, ListState, PageHeader, Pagination, ProgressBar, SegmentedControl,
  Skeleton, StatusBadge, ToastStack, useFetch, useToasts,
} from '../components/ui';
import { Icon } from '../components/icons';
import { api, ApiError } from '../lib/api';
import {
  formatDate, formatMoney, localized, num, str, unwrapList,
  unwrapRecord,
} from '../lib/adapters';
import type { Rec } from '../lib/adapters';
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
    <article className="card hover-lift">
      <p style={{ display: 'flex', gap: 8, flexWrap: 'wrap', marginTop: 0 }}>
        <Badge tone={active ? 'success' : 'neutral'} icon="crown">
          {active ? t('subs.active') : t('subs.past')}
        </Badge>
        <StatusBadge value={sub.status} />
        {sub.level_id === null || sub.level_id === undefined
          ? <Badge tone="accent">{t('plans.scopeFull')}</Badge>
          : <Badge>{t('plans.scopeLevel')}</Badge>}
      </p>
      <p className="muted">
        {t('subs.startsOn', { date: formatDate(locale, sub.starts_at) })}
        {' · '}{t('stu.expiresOn', { date: formatDate(locale, sub.expires_at) })}
      </p>
      {active && (
        <>
          <ProgressBar value={usedPct} tone={daysLeft <= 7 ? 'warning' : 'accent'}
            ariaLabel={t('stu.daysLeft', { count: fmt(locale, daysLeft) })} />
          <p style={{ fontWeight: 700 }}>
            {t('stu.daysLeft', { count: fmt(locale, daysLeft) })}
          </p>
        </>
      )}
      <div className="exam-actions">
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
  const plans = unwrapList(data).items.filter((p) => {
    if (filter === 'full') return p.level_id === null || p.level_id === undefined;
    if (filter === 'level') return p.level_id !== null && p.level_id !== undefined;
    return true;
  });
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
      <div style={{ display: 'flex', gap: 12, flexWrap: 'wrap', alignItems: 'end', marginBottom: 16 }}>
        <SegmentedControl ariaLabel={t('plans.title')} value={filter} onChange={setFilter}
          options={[
            { value: 'all', label: t('plans.filterAll') },
            { value: 'full', label: t('plans.filterFull'), icon: 'crown' },
            { value: 'level', label: t('plans.filterLevel'), icon: 'layers' },
          ]} />
        <Field labelKey="plans.voucherOptional">
          <input value={voucher} placeholder={t('voucher.codePlaceholder')} maxLength={64}
            onChange={(e) => setVoucher(e.target.value)} />
        </Field>
      </div>
      <p className="muted">{t('plans.voucherHint')}</p>
      <ListState loading={loading} error={error} empty={plans.length === 0}
        onRetry={reload} skeleton="cards">
        <div className="grid cols-3 stagger">
          {plans.map((plan) => {
            const price = num(plan.price);
            const was = num(plan.compare_at_price ?? plan.promo_price ?? plan.original_price);
            const days = Math.max(1, num(plan.duration_days));
            const popular = plan.is_popular === true || plan.popular === true;
            return (
              <article className="card price-card hover-lift" key={str(plan.id)}
                style={popular ? { borderColor: 'var(--accent)' } : undefined}>
                <p style={{ display: 'flex', gap: 8, flexWrap: 'wrap', marginTop: 0 }}>
                  {popular && <Badge tone="accent" icon="star">{t('plans.popular')}</Badge>}
                  {plan.level_id === null || plan.level_id === undefined
                    ? <Badge tone="success">{t('plans.scopeFull')}</Badge>
                    : <Badge>{t('plans.scopeLevel')}</Badge>}
                  {was > price && (
                    <Badge tone="warning">
                      {t('plans.savePct', { value: fmt(locale, Math.round((1 - price / was) * 100)) })}
                    </Badge>
                  )}
                </p>
                <h2 style={{ marginTop: 0 }}>{localized(plan, 'name', locale)}</h2>
                <p className="muted">{localized(plan, 'description', locale)}</p>
                <p className="price-amount">{formatMoney(locale, price)}</p>
                {was > price && (
                  <p className="muted" style={{ textDecoration: 'line-through' }}>
                    {t('plans.wasPrice', { amount: formatMoney(locale, was) })}
                  </p>
                )}
                <p>{t('plans.perDays', { days: fmt(locale, days) })}</p>
                <p className="muted">
                  {t('plans.perDay', { amount: formatMoney(locale, price / days) })}
                </p>
                <Button icon="card" loading={buying === str(plan.id)}
                  onClick={() => void buy(plan)} style={{ width: '100%' }}>
                  {t('plans.buy')}
                </Button>
              </article>
            );
          })}
        </div>
      </ListState>
      {!loading && !error && plans.length === 0 && (
        <EmptyState icon="card" titleKey="plans.title" bodyKey="plans.emptyBody" />
      )}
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
  const [receipt, setReceipt] = useState<UploadedFile | null>(null);
  const [receiptBusy, setReceiptBusy] = useState(false);
  const [busy, setBusy] = useState(false);
  const rejected = str(order.status) === 'rejected';
  return (
    <form className="card" onSubmit={async (e: FormEvent) => {
      e.preventDefault(); setBusy(true);
      try {
        await api(`/orders/${encodeURIComponent(str(order.public_code ?? order.id))}/payments`, {
          method: 'POST',
          body: {
            method, transaction_id: txid.trim(), amount: Number(amount),
            sender_name: senderName.trim() || undefined,
            sender_number: senderNumber.trim() || undefined,
            bank_name: bankName.trim() || undefined,
            // Accepted once slice D lands; ignored harmlessly before that.
            attachment_id: receipt?.id, receipt_attachment_id: receipt?.id,
          },
        });
        push(t('orders.paySubmitted')); onDone();
      } catch (err) { push(errText(t, err), 'danger'); } finally { setBusy(false); }
    }}>
      <ToastStack items={toasts} />
      <h3 style={{ marginTop: 0 }}>{rejected ? t('orders.resubmit') : t('orders.payNow')}</h3>
      {rejected && (
        <div className="alert error" role="alert">
          <Icon name="alert" size={18} /><span>{t('orders.rejectedHint')}</span>
        </div>
      )}
      <p className="muted">{t('orders.payHint')}</p>
      <h4>{t('orders.paymentAccounts')}</h4>
      {accounts.loading ? <Skeleton rows={2} />
        : accountList.length === 0
          ? <p className="muted">{t('orders.noPaymentAccounts')}</p>
          : (
            <div className="grid cols-2">
              {accountList.map((a) => (
                <article className="card" key={str(a.id)}
                  style={method === str(a.method) ? { borderColor: 'var(--accent)' } : undefined}>
                  <h5 style={{ marginTop: 0 }}>
                    {localized(a, 'name', locale) || methodLabel(t, str(a.method))}
                  </h5>
                  <p style={{ margin: '4px 0' }}>
                    {t('orders.method')}: {methodLabel(t, str(a.method))}
                  </p>
                  <p style={{ margin: '4px 0', fontWeight: 700, overflowWrap: 'anywhere' }}>
                    {t('orders.accountNumber')}: {str(a.account_number)}
                  </p>
                  {str(a.account_name) && (
                    <p style={{ margin: '4px 0' }}>
                      {t('orders.accountName')}: {str(a.account_name)}
                    </p>
                  )}
                  {localized(a, 'instructions', locale) && (
                    <p className="muted">{localized(a, 'instructions', locale)}</p>
                  )}
                  <div className="exam-actions">
                    <Button variant="secondary" size="sm" icon="check"
                      onClick={() => setMethod(str(a.method))}>
                      {t('common.select')}
                    </Button>
                    <Button variant="ghost" size="sm" icon="copy" onClick={async () => {
                      push(await copyText(str(a.account_number))
                        ? t('stu.copied') : t('stu.copyFailed'));
                    }}>{t('orders.copyNumber')}</Button>
                  </div>
                </article>
              ))}
            </div>
          )}
      <div className="grid cols-2" style={{ marginTop: 16 }}>
        <Field labelKey="orders.method">
          <select value={method} onChange={(e) => setMethod(e.target.value)}>
            {methods.map((m) => <option key={m} value={m}>{methodLabel(t, m)}</option>)}
          </select>
        </Field>
        <Field labelKey="admin.transactionId">
          <input value={txid} required minLength={3} maxLength={128}
            onChange={(e) => setTxid(e.target.value)} />
        </Field>
        <Field labelKey="common.amount">
          <input type="number" min="0" step="0.01" value={amount} required
            onChange={(e) => setAmount(e.target.value)} />
        </Field>
        <Field labelKey="orders.senderName">
          <input value={senderName} maxLength={120}
            onChange={(e) => setSenderName(e.target.value)} />
        </Field>
        <Field labelKey="orders.senderNumber">
          <input value={senderNumber} maxLength={32} inputMode="tel"
            onChange={(e) => setSenderNumber(e.target.value)} />
        </Field>
        <Field labelKey="orders.bankName">
          <input value={bankName} maxLength={120}
            onChange={(e) => setBankName(e.target.value)} />
        </Field>
      </div>
      <Field labelKey="orders.receipt" hintKey="common.optional">
        <input type="file" accept="image/jpeg,image/png,image/webp,application/pdf"
          aria-label={t('orders.receipt')} disabled={receiptBusy}
          onChange={async (e) => {
            const file = e.target.files?.[0];
            if (!file) return;
            if (file.size > 5 * 1024 * 1024) {
              push(t('stu.fileTooBig', { mb: fmt(locale, 5) }), 'danger'); return;
            }
            setReceiptBusy(true);
            try {
              const up = await uploadFile(file, 'payment_receipt');
              setReceipt(up); push(t('orders.receiptAttached'));
            } catch (err) {
              push(err instanceof ApiError && err.code === 'storage_not_configured'
                ? t('stu.storageOff') : t('stu.uploadFailed'), 'danger');
            } finally { setReceiptBusy(false); }
          }} />
      </Field>
      {receiptBusy && <p role="status">{t('stu.uploading')}</p>}
      {receipt && (
        <p>
          <Badge tone="success" icon="receipt">{receipt.name}</Badge>{' '}
          <Button variant="ghost" size="sm" onClick={() => setReceipt(null)}>
            {t('stu.removeFile')}
          </Button>
        </p>
      )}
      <Button type="submit" loading={busy} icon="send">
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
  const status = str(order.status);
  const step = status === 'approved' ? 3 : payments.length || status === 'payment_submitted' ? 2 : 1;
  return (
    <section aria-label={t('orders.detail')} style={{ display: 'grid', gap: 16, marginTop: 20 }}>
      <ToastStack items={toasts} />
      <div style={{ display: 'flex', justifyContent: 'space-between', gap: 12, flexWrap: 'wrap' }}>
        <h2 style={{ margin: 0 }}>{t('orders.detail')} — {code}</h2>
        <Button variant="secondary" size="sm" onClick={onClose}>{t('common.close')}</Button>
      </div>
      <ListState loading={detail.loading} error={detail.error} empty={!detail.data}
        onRetry={detail.reload} skeleton="cards">
        <div className="grid cols-2">
          <section className="card">
            <h3 style={{ marginTop: 0 }}>{t('orders.summary')}</h3>
            <p>{localized(plan, 'name', locale)}</p>
            <p style={{ display: 'flex', justifyContent: 'space-between' }}>
              <span>{t('orders.subtotal')}</span>
              <span>{formatMoney(locale, order.amount)}</span>
            </p>
            {num(order.discount_amount) > 0 && (
              <p style={{ display: 'flex', justifyContent: 'space-between', color: 'var(--success)' }}>
                <span>{t('orders.discount')}</span>
                <span>−{formatMoney(locale, order.discount_amount)}</span>
              </p>
            )}
            <p style={{ display: 'flex', justifyContent: 'space-between', fontWeight: 800 }}>
              <span>{t('orders.total')}</span>
              <span>{formatMoney(locale, order.total_amount ?? order.total ?? order.amount)}</span>
            </p>
            <p><StatusBadge value={status} /></p>
            <h4>{t('orders.timeline')}</h4>
            <ol style={{ display: 'grid', gap: 8, paddingInlineStart: 20 }}>
              {(['orders.stepCreated', 'orders.stepPaid', 'orders.stepDone'] as MessageKey[])
                .map((key, i) => (
                  <li key={key} style={step > i
                    ? { color: 'var(--success)', fontWeight: 700 } : { color: 'var(--muted)' }}>
                    {t(key)}
                  </li>
                ))}
            </ol>
          </section>
          <section className="card">
            <h3 style={{ marginTop: 0 }}>{t('orders.paymentsHistory')}</h3>
            {payments.length === 0
              ? <p className="muted">{t('orders.noPayments')}</p>
              : payments.map((p) => (
                <article key={str(p.id)} style={{
                  padding: '10px 0', borderTop: '1px solid var(--border-hairline)',
                }}>
                  <p style={{ margin: 0, display: 'flex', gap: 8, flexWrap: 'wrap' }}>
                    <strong>{methodLabel(t, str(p.method))}</strong>
                    <StatusBadge value={p.status} />
                    <span>{formatMoney(locale, p.amount)}</span>
                  </p>
                  <p className="muted" style={{ margin: '4px 0', overflowWrap: 'anywhere' }}>
                    {t('admin.transactionId')}: {str(p.transaction_id)}
                    {' · '}{formatDate(locale, p.created_at)}
                    {str(p.sender_number) && ` · ${str(p.sender_number)}`}
                    {str(p.bank_name) && ` · ${str(p.bank_name)}`}
                  </p>
                  {!!(p.attachment_id ?? p.receipt_attachment_id) && (
                    <Badge tone="success" icon="receipt">{t('orders.receiptAttached')}</Badge>
                  )}
                  {str(p.admin_note ?? p.reject_reason) && (
                    <p className="field-error">{str(p.admin_note ?? p.reject_reason)}</p>
                  )}
                </article>
              ))}
          </section>
        </div>
        {status !== 'approved' && status !== 'cancelled' && (
          <OrderPayForm order={order} onDone={detail.reload} />
        )}
        {(status === 'pending' || status === 'rejected') && (
          <div className="exam-actions">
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
          empty={list.items.length === 0} onRetry={orders.reload} skeleton="cards">
          <div className="grid cols-2 stagger">
            {list.items.map((o) => {
              const plan = (o.plan ?? {}) as Rec;
              const code = str(o.public_code ?? o.id);
              return (
                <article className="card hover-lift" key={code}
                  style={selected === code ? { borderColor: 'var(--accent)' } : undefined}>
                  <p style={{ display: 'flex', gap: 8, flexWrap: 'wrap', marginTop: 0 }}>
                    <Badge icon="receipt">{code}</Badge>
                    <StatusBadge value={o.status} />
                  </p>
                  <h2 style={{ marginTop: 0 }}>{localized(plan, 'name', locale)}</h2>
                  <p className="price-amount">
                    {formatMoney(locale, o.total_amount ?? o.total ?? o.amount)}
                  </p>
                  {num(o.discount_amount) > 0 && (
                    <p className="muted">
                      {t('orders.discount')}: −{formatMoney(locale, o.discount_amount)}
                    </p>
                  )}
                  <p className="muted">{formatDate(locale, o.created_at)}</p>
                  <div className="exam-actions">
                    <Button size="sm" icon={str(o.status) === 'approved' ? 'eye' : 'card'}
                      onClick={() => setSelected(code)}>
                      {str(o.status) === 'approved' ? t('orders.detail') : t('orders.payNow')}
                    </Button>
                  </div>
                </article>
              );
            })}
          </div>
          <Pagination page={list.page} pages={list.pages} onPage={setPage} />
        </ListState>
        {!orders.loading && !orders.error && list.items.length === 0 && (
          <EmptyState icon="receipt" titleKey="orders.title" bodyKey="orders.emptyBody"
            action={(
              <Button icon="crown" onClick={() => navigate('/plans')}>{t('orders.viewPlans')}</Button>
            )} />
        )}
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
          onRetry={subs.reload} skeleton="cards">
          <div style={{ display: 'grid', gap: 20 }}>
            {active.length > 0 && (
              <section>
                <h2>{t('subs.active')}</h2>
                <div className="grid cols-2 stagger">
                  {active.map((s) => <SubscriptionCard key={str(s.id)} sub={s} />)}
                </div>
              </section>
            )}
            {past.length > 0 && (
              <section>
                <h2>{t('subs.past')}</h2>
                <div className="grid cols-2">
                  {past.map((s) => <SubscriptionCard key={str(s.id)} sub={s} />)}
                </div>
              </section>
            )}
            {orderList.length > 0 && (
              <section className="card">
                <h2 style={{ marginTop: 0 }}>{t('subs.orderHistory')}</h2>
                {orderList.map((o) => (
                  <p key={str(o.public_code ?? o.id)} style={{
                    display: 'flex', gap: 10, flexWrap: 'wrap', alignItems: 'center',
                    padding: '8px 0', borderTop: '1px solid var(--border-hairline)', margin: 0,
                  }}>
                    <Badge icon="receipt">{str(o.public_code ?? o.id)}</Badge>
                    <StatusBadge value={o.status} />
                    <span>{formatMoney(locale, o.total_amount ?? o.amount)}</span>
                    <span className="muted">{formatDate(locale, o.created_at)}</span>
                    <Button variant="ghost" size="sm"
                      onClick={() => navigate(`/my-orders?order=${encodeURIComponent(str(o.public_code ?? o.id))}`)}>
                      {t('orders.detail')}
                    </Button>
                  </p>
                ))}
              </section>
            )}
          </div>
        </ListState>
        {!subs.loading && !subs.error && list.length === 0 && (
          <EmptyState icon="crown" titleKey="subs.title" bodyKey="subs.emptyBody"
            action={(
              <Button icon="crown" onClick={() => navigate('/plans')}>{t('orders.viewPlans')}</Button>
            )} />
        )}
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
      <div className="page" style={{ maxWidth: 640, margin: '0 auto' }}>
        <ToastStack items={toasts} />
        <PageHeader titleKey="redeem.title" bodyKey="redeem.body" />
        {granted ? (
          <section className="card result-reveal" style={{ textAlign: 'center' }}>
            <span className="icon-tile tone-success big" aria-hidden="true">
              <Icon name="trophy" size={30} />
            </span>
            <h2>{t('redeem.successTitle')}</h2>
            <p className="muted">{t('redeem.successBody')}</p>
            {str(granted.expires_at) && (
              <p>{t('orders.validUntil', { date: formatDate(locale, granted.expires_at) })}</p>
            )}
            <div className="exam-actions" style={{ justifyContent: 'center' }}>
              <Button icon="dashboard" onClick={() => navigate('/dashboard')}>
                {t('redeem.goDashboard')}
              </Button>
              <Button variant="secondary" onClick={() => navigate('/subscriptions')}>
                {t('nav.subscriptions')}
              </Button>
            </div>
          </section>
        ) : (
          <form className="card" onSubmit={async (e: FormEvent) => {
            e.preventDefault(); setBusy(true);
            try {
              const res = await api<Rec>('/vouchers/redeem',
                { method: 'POST', body: { code: code.trim() } });
              setGranted(unwrapRecord(res, 'subscription', 'data'));
              push(t('voucher.redeemedOk'));
            } catch (err) { push(errText(t, err), 'danger'); } finally { setBusy(false); }
          }}>
            <span className="icon-tile big" aria-hidden="true"><Icon name="ticket" size={28} /></span>
            <Field labelKey="admin.voucherCode">
              <input value={code} required maxLength={64} autoComplete="off"
                placeholder={t('voucher.codePlaceholder')}
                style={{ textTransform: 'uppercase', letterSpacing: '.08em', fontWeight: 700 }}
                onChange={(e) => setCode(e.target.value)} />
            </Field>
            <p className="muted">{t('redeem.discountHint')}</p>
            <Button type="submit" loading={busy} icon="ticket" style={{ width: '100%' }}>
              {t('voucher.redeem')}
            </Button>
          </form>
        )}
      </div>
    </LoginGate>
  );
}

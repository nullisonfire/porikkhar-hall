// Slice C monetization sections: plans/pricing, payment accounts, orders,
// payments verification queue, vouchers (batch + redemptions).
import { useEffect, useState } from 'react';
import type { ReactNode } from 'react';
import { useApp } from '../context/AppContext';
import { api, ApiError } from '../lib/api';
import { VOUCHER_MINT_LIMITS, validateVoucherMint } from '../lib/voucher-mint';
import { localized, str, unwrapList, unwrapRecord } from '../lib/adapters';
import type { Rec } from '../lib/adapters';
import { formatNumber } from '../i18n/messages';
import type { MessageKey } from '../i18n/messages';
import { Icon } from '../components/icons';
import {
  Badge, Button, Field, Modal, ProgressBar, Skeleton, StatusBadge,
} from '../components/ui';
import {
  BoolBadge, DateCell, DetailModal, FormModal, MoneyCell, NumCell, PersonCell, ScrollRegion,
  Subline, TableSection, Unavailable, isUnavailable, scopeErrorKey, statusOptions, useAction,
  useConsole, useCrud, useDeleteWithToast, useOptions,
} from './AdminShared';
import type { FieldDef } from './AdminShared';
import { BulkImportButton } from '../components/bulk-import';
import { ReceiptPreview } from '../components/receipt-preview';
import { resolveReceipt } from '../lib/receipt';
import { planNameWithScope, planPricing, planScopeLabel } from '../lib/plans';

// --- Plans ----------------------------------------------------------------------
export function PlansSection() {
  const { t, locale } = useApp();
  const { variant, can } = useConsole();
  const crud = useCrud('plans');
  const [editing, setEditing] = useState<Rec | null>(null);
  const [creating, setCreating] = useState(false);
  const [reloadKey, setReloadKey] = useState(0);
  const fields: FieldDef[] = [
    { name: 'name_bn', labelKey: 'common.nameBn', required: true },
    { name: 'name_en', labelKey: 'common.nameEn', required: true },
    { name: 'slug', labelKey: 'common.slug' },
    { name: 'price', labelKey: 'common.price', kind: 'number', required: true },
    { name: 'promo_price', labelKey: 'adm.plan.promoPrice', kind: 'number' },
    { name: 'duration_days', labelKey: 'admin.durationDays', kind: 'number', required: true },
    { name: 'scope', labelKey: 'adm.scope.label', kind: 'scope' },
    { name: 'description_bn', labelKey: 'common.descriptionBn', kind: 'textarea' },
    { name: 'description_en', labelKey: 'common.descriptionEn', kind: 'textarea' },
    { name: 'sort_order', labelKey: 'common.sortOrder', kind: 'number' },
    { name: 'is_active', labelKey: 'common.active', kind: 'switch' },
  ];
  const validatePlan = (payload: Rec): MessageKey | null => {
    if (!str(payload.name_bn).trim() || !str(payload.name_en).trim()
      || payload.price === '' || payload.price === null
      || payload.duration_days === '' || payload.duration_days === null) {
      return 'common.required';
    }
    return scopeErrorKey(payload);
  };
  const save = async (payload: Rec) => {
    // payload already carries scope_type/track_id/level_ids (scope field).
    const ok = editing ? await crud.update(editing.id, payload) : await crud.create(payload);
    if (ok) { setEditing(null); setCreating(false); setReloadKey((v) => v + 1); }
    return ok;
  };
  return (
    <div>
      <p className="u-text-2 u-small u-mb-4">{t('adm.plan.scopeHint')}</p>
      <TableSection endpoint="/admin/plans" searchParam={null} emptyIcon="card" reloadKey={reloadKey}
        toolbar={(
          <>
            {can('manage_plans') && (
              <BulkImportButton kind="plans" titleKey="adm.sec.plans"
                onImported={() => setReloadKey((v) => v + 1)} />
            )}
            <Button variant={variant} size="sm" icon="plus" onClick={() => setCreating(true)}>{t('admin.newItem')}</Button>
          </>
        )}
        columns={[
          { key: 'name', labelKey: 'common.name', render: (r) => <strong>{localized(r, 'name', locale)}</strong> },
          { key: 'price', labelKey: 'common.price', render: (r) => {
            const pricing = planPricing(r);
            return (
              <span>
                <MoneyCell value={pricing.effective} />
                {pricing.special !== null && (
                  <>
                    {' '}<s className="u-text-2"><MoneyCell value={pricing.base} /></s>
                    {pricing.savePct !== null && pricing.savePct >= 1 && (
                      <> <Badge tone="warning">
                        {t('pricing.savePct', {
                          value: formatNumber(locale, pricing.savePct),
                        })}
                      </Badge></>
                    )}
                  </>
                )}
              </span>
            );
          } },
          { key: 'duration_days', labelKey: 'admin.durationDays', render: (r) => <NumCell value={r.duration_days} /> },
          { key: 'scope', labelKey: 'adm.scope.label', render: (r) =>
            planScopeLabel(r, locale, t('adm.plan.allLevels'), t('adm.scope.levels')) },
          { key: 'sort_order', labelKey: 'common.sortOrder', render: (r) => <NumCell value={r.sort_order} /> },
          { key: 'is_active', labelKey: 'common.status', render: (r) => <BoolBadge value={r.is_active} /> },
        ]}
        bulk={[
          { labelKey: 'adm.bulkActivate', icon: 'checkCircle', run: async (rows) => {
            for (const r of rows) await api(`/admin/plans/${str(r.id)}`, { method: 'PUT', body: { is_active: true } });
          } },
          { labelKey: 'adm.bulkDeactivate', icon: 'ban', run: async (rows) => {
            for (const r of rows) await api(`/admin/plans/${str(r.id)}`, { method: 'PUT', body: { is_active: false } });
          } },
        ]}
        rowActions={(row, reload) => (
          <>
            <Button variant="secondary" size="sm" icon="pencil" onClick={() => setEditing(row)}>{t('common.edit')}</Button>
            <Button variant="danger" size="sm" icon="trash" onClick={() => void crud.remove(row, reload)}>{t('common.delete')}</Button>
          </>
        )} />
      <FormModal open={creating} titleKey="admin.newItem" fields={fields}
        initial={{ is_active: true, duration_days: 30 }}
        validate={validatePlan}
        onClose={() => setCreating(false)} onSubmit={save} />
      <FormModal open={!!editing} titleKey="admin.editItem" fields={fields} initial={editing}
        validate={validatePlan}
        onClose={() => setEditing(null)} onSubmit={save} />
    </div>
  );
}

// --- Payment accounts ---------------------------------------------------------------
const METHODS = ['bkash', 'nagad', 'rocket', 'upay', 'bank'];
export function PaymentAccountsSection() {
  const { t, locale } = useApp();
  const { variant, can } = useConsole();
  const crud = useCrud('payment-accounts');
  const [editing, setEditing] = useState<Rec | null>(null);
  const [creating, setCreating] = useState(false);
  const [preview, setPreview] = useState<Rec | null>(null);
  const [reloadKey, setReloadKey] = useState(0);
  const fields: FieldDef[] = [
    { name: 'method', labelKey: 'adm.acct.method', kind: 'select', required: true,
      options: METHODS.map((m) => ({ value: m, labelKey: `adm.method.${m}` as MessageKey })) },
    { name: 'name_bn', labelKey: 'common.nameBn', required: true },
    { name: 'name_en', labelKey: 'common.nameEn', required: true },
    { name: 'account_number', labelKey: 'adm.acct.accountNumber', required: true },
    { name: 'account_name', labelKey: 'adm.acct.accountName' },
    { name: 'bank_name', labelKey: 'adm.acct.bankName' },
    { name: 'branch', labelKey: 'adm.acct.branch' },
    { name: 'routing_number', labelKey: 'adm.acct.routing' },
    { name: 'instructions_bn', labelKey: 'adm.acct.instructionsBn', kind: 'textarea' },
    { name: 'instructions_en', labelKey: 'adm.acct.instructionsEn', kind: 'textarea' },
    { name: 'sort_order', labelKey: 'common.sortOrder', kind: 'number' },
    { name: 'is_active', labelKey: 'common.active', kind: 'switch' },
  ];
  const save = async (payload: Rec) => {
    const ok = editing ? await crud.update(editing.id, payload) : await crud.create(payload);
    if (ok) { setEditing(null); setCreating(false); setReloadKey((v) => v + 1); }
    return ok;
  };
  return (
    <div>
      <TableSection endpoint="/admin/payment-accounts" searchParam={null} emptyIcon="building" reloadKey={reloadKey}
        toolbar={(
          <>
            {can('manage_payment_accounts') && (
              <BulkImportButton kind="payment-accounts" titleKey="adm.sec.paymentAccounts"
                onImported={() => setReloadKey((v) => v + 1)} />
            )}
            <Button variant={variant} size="sm" icon="plus" onClick={() => setCreating(true)}>{t('admin.newItem')}</Button>
          </>
        )}
        columns={[
          { key: 'method', labelKey: 'adm.acct.method', render: (r) => <Badge tone="accent">{str(r.method)}</Badge> },
          { key: 'name', labelKey: 'common.name', render: (r) => <strong>{localized(r, 'name', locale)}</strong> },
          { key: 'account_number', labelKey: 'adm.acct.accountNumber',
            render: (r) => <span className="mono">{str(r.account_number)}</span> },
          { key: 'account_name', labelKey: 'adm.acct.accountName' },
          { key: 'sort_order', labelKey: 'common.sortOrder', render: (r) => <NumCell value={r.sort_order} /> },
          { key: 'is_active', labelKey: 'common.status', render: (r) => <BoolBadge value={r.is_active} /> },
        ]}
        bulk={[
          { labelKey: 'adm.bulkActivate', icon: 'checkCircle', run: async (rows) => {
            for (const r of rows) await api(`/admin/payment-accounts/${str(r.id)}`, { method: 'PUT', body: { is_active: true } });
          } },
          { labelKey: 'adm.bulkDeactivate', icon: 'ban', run: async (rows) => {
            for (const r of rows) await api(`/admin/payment-accounts/${str(r.id)}`, { method: 'PUT', body: { is_active: false } });
          } },
        ]}
        rowActions={(row, reload) => (
          <>
            <Button variant="secondary" size="sm" icon="eye" onClick={() => setPreview(row)}>{t('adm.preview')}</Button>
            <Button variant="secondary" size="sm" icon="pencil" onClick={() => setEditing(row)}>{t('common.edit')}</Button>
            <Button variant="danger" size="sm" icon="trash" onClick={() => void crud.remove(row, reload)}>{t('common.delete')}</Button>
          </>
        )} />
      <FormModal open={creating} titleKey="admin.newItem" fields={fields}
        initial={{ is_active: true, method: 'bkash' }}
        onClose={() => setCreating(false)} onSubmit={save} />
      <FormModal open={!!editing} titleKey="admin.editItem" fields={fields} initial={editing}
        onClose={() => setEditing(null)} onSubmit={save} />
      <DetailModal open={!!preview} titleKey="adm.studentPreview" onClose={() => setPreview(null)}
        rows={preview ? [
          ['adm.acct.method', str(preview.method)],
          ['common.name', localized(preview, 'name', locale)],
          ['adm.acct.accountNumber', <span className="mono">{str(preview.account_number)}</span>],
          ['adm.acct.accountName', str(preview.account_name)],
          ['adm.acct.bankName', str(preview.bank_name)],
          ['adm.acct.branch', str(preview.branch)],
          ['adm.acct.routing', str(preview.routing_number)],
          ['adm.acct.instructionsBn', str(preview.instructions_bn)],
          ['adm.acct.instructionsEn', str(preview.instructions_en)],
        ] : []} />
    </div>
  );
}

// --- Orders ---------------------------------------------------------------------------
export function OrdersSection() {
  const { t, locale } = useApp();
  const { can } = useConsole();
  const { approve, stepUpModal } = usePaymentApproval();
  const [detail, setDetail] = useState<Rec | null>(null);
  const submittedPayment = (row: Rec): Rec | null => {
    const payments = Array.isArray(row.payments) ? row.payments as Rec[] : [];
    return payments.find((pay) => pay.status === 'submitted') ?? null;
  };
  return (
    <div>
      <TableSection endpoint="/admin/orders" searchParam="q" emptyIcon="receipt"
        exportType="orders" dateRange
        filters={[{ param: 'status', labelKey: 'common.status',
          options: statusOptions(['pending', 'payment_submitted', 'approved', 'rejected', 'cancelled', 'expired', 'refunded']) }]}
        columns={[
          { key: 'public_code', labelKey: 'admin.orderCode',
            render: (r) => <span className="mono">{str(r.public_code ?? r.id)}</span> },
          { key: 'user', labelKey: 'admin.customer', render: (r) => <PersonCell rec={r.user} fallback={r.user_id} /> },
          { key: 'plan', labelKey: 'admin.plan', render: (r) => {
            const plan = (r.plan ?? {}) as Rec;
            return localized(plan, 'name', locale) || str(r.plan_id);
          } },
          { key: 'total_amount', labelKey: 'adm.order.total', render: (r) => <MoneyCell value={r.total_amount ?? r.amount} /> },
          { key: 'discount_amount', labelKey: 'adm.order.discount', render: (r) => <MoneyCell value={r.discount_amount} /> },
          { key: 'status', labelKey: 'common.status' },
          { key: 'created_at', labelKey: 'common.createdAt', render: (r) => <DateCell value={r.created_at} /> },
        ]}
        rowActions={(row, reload) => (
          <>
            <Button variant="secondary" size="sm" icon="eye" onClick={() => setDetail(row)}>{t('common.view')}</Button>
            {row.status === 'payment_submitted' && can('approve_payments')
              && submittedPayment(row) && (
              <Button variant="primary" size="sm" icon="check"
                onClick={() => void approve(submittedPayment(row) as Rec, reload)}>
                {t('admin.approve')}
              </Button>
            )}
          </>
        )} />
      {stepUpModal}
      <DetailModal open={!!detail} titleKey="adm.sec.orders" onClose={() => setDetail(null)}
        rows={detail ? [
          ['admin.orderCode', str(detail.public_code ?? detail.id)],
          ['admin.customer', <PersonCell rec={detail.user} fallback={detail.user_id} />],
          ['adm.order.total', <MoneyCell value={detail.total_amount ?? detail.amount} />],
          ['adm.order.discount', <MoneyCell value={detail.discount_amount} />],
          ['common.status', <StatusBadge value={detail.status} />],
          ...(submittedPayment(detail)
            ? [['adm.payment.receipt', (
              <ReceiptPreview payment={submittedPayment(detail) as Rec} />
            )] as [MessageKey, ReactNode]]
            : []),
          ['common.createdAt', <DateCell value={detail.created_at} />],
          ['common.updatedAt', <DateCell value={detail.updated_at} />],
        ] : []} />
    </div>
  );
}

// --- Payments queue ---------------------------------------------------------------------
/** Localised sender-flag reason; unknown codes pass through as data. */
function useSenderFlagReason() {
  const { t } = useApp();
  return (row: Rec): string => (str(row.sender_flag_reason) === 'sender_number_mismatch'
    ? t('adm.payment.senderFlagReasonNumber')
    : str(row.sender_flag_reason));
}

function SenderMismatchBadge({ row }: { row: Rec }) {
  const { t } = useApp();
  const reasonText = useSenderFlagReason();
  if (!row.sender_mismatch) return null;
  const reason = reasonText(row);
  return (
    <span>
      <Badge tone="warning" icon="alert">{t('adm.payment.senderMismatch')}</Badge>
      {reason && <Subline>{reason}</Subline>}
    </span>
  );
}

/**
 * Step-up approval: backend requires a password confirmation (session
 * confirmed within 15 min, or current_password in the approve body) to
 * approve a sender-mismatched payment; a stale session answers
 * 403 step_up_required, and a wrong password answers the same.
 */
function StepUpApproveModal({ row, onClose, onDone }: {
  row: Rec; onClose: () => void; onDone: () => void;
}) {
  const { t } = useApp();
  const { toast } = useConsole();
  const [password, setPassword] = useState('');
  const [busy, setBusy] = useState(false);
  const [failed, setFailed] = useState(false);
  const submit = async () => {
    if (!password || busy) return;
    setBusy(true); setFailed(false);
    try {
      await api(`/admin/payments/${str(row.id)}/approve`,
        { method: 'POST', body: { current_password: password } });
      toast(t('common.doneOk'));
      onDone();
    } catch (e) {
      if (e instanceof ApiError && e.code === 'step_up_required') setFailed(true);
      else toast(e instanceof ApiError ? t(e.messageKey) : t('common.error.body'), 'danger');
    } finally { setBusy(false); setPassword(''); }
  };
  return (
    <Modal open onClose={onClose} titleKey="adm.stepUp.title">
      {row.sender_mismatch ? (
        <div className="alert warn" role="alert">
          <Icon name="alert" size={18} />
          <span>
            <SenderMismatchBadge row={row} />
            {t('adm.payment.senderMismatchHint')}
          </span>
        </div>
      ) : <p className="u-text-2">{t('adm.stepUp.body')}</p>}
      <form onSubmit={(e) => { e.preventDefault(); void submit(); }}>
        <Field labelKey="auth.password" error={failed ? t('adm.stepUp.failed') : undefined}>
          <input type="password" required autoComplete="current-password" value={password}
            onChange={(e) => setPassword(e.target.value)} />
        </Field>
        <div className="u-row u-mt-4">
          <Button variant="primary" type="submit" loading={busy} icon="check">
            {t('admin.approve')}
          </Button>
          <Button variant="secondary" onClick={onClose}>{t('common.cancel')}</Button>
        </div>
      </form>
    </Modal>
  );
}

/** Approve one submitted payment; shared by Payments + Orders sections. */
function usePaymentApproval() {
  const { t } = useApp();
  const { confirm, toast } = useConsole();
  const [stepUp, setStepUp] = useState<{ row: Rec; reload: () => void } | null>(null);
  const approve = async (row: Rec, reload: () => void) => {
    // Sender-mismatched payments always go through the password prompt;
    // a fresh session may still pass without it, but the admin sees why.
    if (row.sender_mismatch) { setStepUp({ row, reload }); return; }
    if (!(await confirm('common.confirmAction', { danger: false, confirmKey: 'admin.approve' }))) return;
    try {
      await api(`/admin/payments/${str(row.id)}/approve`, { method: 'POST', body: {} });
      toast(t('common.doneOk'));
      reload();
    } catch (e) {
      if (e instanceof ApiError && e.code === 'step_up_required') setStepUp({ row, reload });
      else {
        toast(e instanceof ApiError ? t(e.messageKey) : t('common.error.body'), 'danger');
        if (e instanceof ApiError && e.code === 'payment_already_reviewed') reload();
      }
    }
  };
  const stepUpModal = stepUp ? (
    <StepUpApproveModal row={stepUp.row} onClose={() => setStepUp(null)}
      onDone={() => { const { reload } = stepUp; setStepUp(null); reload(); }} />
  ) : null;
  return { approve, stepUpModal };
}

export function PaymentsSection() {
  const { t, locale } = useApp();
  const { can } = useConsole();
  const { run } = useAction();
  const { approve, stepUpModal } = usePaymentApproval();
  const [detail, setDetail] = useState<Rec | null>(null);
  const [rejecting, setRejecting] = useState<Rec | null>(null);
  const [refunding, setRefunding] = useState<Rec | null>(null);
  const [txCounts, setTxCounts] = useState<Record<string, number>>({});
  const [pending, setPending] = useState<number | null>(null);
  const [reloadKey, setReloadKey] = useState(0);
  const loadPending = () => {
    api<unknown>('/admin/payments?status=submitted&per_page=1')
      .then((d) => setPending(unwrapList(d).total)).catch(() => setPending(null));
  };
  useEffect(loadPending, [reloadKey]);
  const refresh = () => setReloadKey((v) => v + 1);
  return (
    <div>
      {pending !== null && pending > 0 && (
        <p className="u-mb-4"><Badge tone="warning" icon="clock">
          {t('adm.payment.pendingCount', { count: formatNumber(locale, pending) })}
        </Badge></p>
      )}
      <TableSection endpoint="/admin/payments" searchParam="q" emptyIcon="wallet"
        exportType="payments" dateRange reloadKey={reloadKey}
        filters={[{ param: 'status', labelKey: 'common.status',
          options: statusOptions(['submitted', 'approved', 'rejected', 'refunded']) }]}
        onData={(items) => {
          const counts: Record<string, number> = {};
          for (const r of items) {
            const tx = str(r.transaction_id);
            if (tx) counts[tx] = (counts[tx] ?? 0) + 1;
          }
          setTxCounts(counts);
        }}
        columns={[
          { key: 'order_code', labelKey: 'admin.orderCode',
            render: (r) => <span className="mono">{str(r.order_code ?? r.order_id)}</span> },
          { key: 'user', labelKey: 'admin.customer', render: (r) => <PersonCell rec={r.user} fallback={r.user_id} /> },
          { key: 'method', labelKey: 'admin.paymentMethod', render: (r) => <Badge tone="accent">{str(r.method)}</Badge> },
          { key: 'transaction_id', labelKey: 'admin.transactionId', render: (r) => (
            <span><span className="mono">{str(r.transaction_id)}</span>
              {(txCounts[str(r.transaction_id)] ?? 0) > 1 && (
                <Badge tone="danger" icon="alert">{t('adm.payment.duplicateTx')}</Badge>)}
            </span>) },
          { key: 'amount', labelKey: 'common.amount', render: (r) => <MoneyCell value={r.amount} /> },
          { key: 'sender_number', labelKey: 'adm.payment.senderNumber', render: (r) => (
            <span>{str(r.sender_number)}<SenderMismatchBadge row={r} /></span>) },
          { key: 'status', labelKey: 'common.status' },
          { key: 'created_at', labelKey: 'common.createdAt', render: (r) => <DateCell value={r.created_at} /> },
        ]}
        rowActions={(row, reload) => (
          <>
            <Button variant="secondary" size="sm" icon="eye" onClick={() => setDetail(row)}>{t('common.view')}</Button>
            {row.status === 'submitted' && can('approve_payments') && (
              <Button variant="primary" size="sm" icon="check"
                onClick={() => void approve(row, () => { reload(); refresh(); })}>
                {t('admin.approve')}
              </Button>
            )}
            {row.status === 'submitted' && can('reject_payments') && (
              <Button variant="danger" size="sm" icon="x" onClick={() => setRejecting(row)}>
                {t('admin.reject')}
              </Button>
            )}
            {row.status === 'approved' && can('approve_payments') && (
              <Button variant="danger" size="sm" icon="rotateCcw" onClick={() => setRefunding(row)}>
                {t('adm.payment.refund')}
              </Button>
            )}
          </>
        )} />
      <DetailModal open={!!detail} titleKey="adm.sec.payments" onClose={() => setDetail(null)}
        rows={detail ? [
          ['admin.orderCode', str(detail.order_code ?? detail.order_id)],
          ['admin.customer', <PersonCell rec={detail.user} fallback={detail.user_id} />],
          ['admin.paymentMethod', str(detail.method)],
          ['admin.transactionId', <span className="mono">{str(detail.transaction_id)}</span>],
          ['common.amount', <MoneyCell value={detail.amount} />],
          ['adm.payment.sender', str(detail.sender_name)],
          ['adm.payment.senderNumber', str(detail.sender_number)],
          ...(detail.sender_mismatch
            ? [['adm.payment.senderFlag', (
              <span>
                <SenderMismatchBadge row={detail} />
                <Subline>{t('adm.payment.senderMismatchHint')}</Subline>
              </span>)] as [MessageKey, ReactNode]]
            : []),
          ['adm.payment.bank', str(detail.bank_name)],
          ['adm.payment.receipt', resolveReceipt(detail).hasReceipt
            ? <ReceiptPreview payment={detail} />
            : t('adm.payment.noReceipt')],
          ['adm.payment.adminNote', str(detail.admin_note)],
          ['common.status', <StatusBadge value={detail.status} />],
          ['common.createdAt', <DateCell value={detail.created_at} />],
        ] : []} />
      {stepUpModal}
      <FormModal open={!!rejecting} titleKey="admin.reject" submitKey="admin.reject"
        fields={[
          { name: 'reason', labelKey: 'admin.rejectReason', kind: 'textarea', required: true },
          { name: 'admin_note', labelKey: 'adm.payment.adminNote', kind: 'textarea' },
        ]}
        onClose={() => setRejecting(null)}
        onSubmit={async (payload) => {
          const ok = await run(() => api(`/admin/payments/${str(rejecting?.id)}/reject`,
            { method: 'POST', body: payload }), 'common.doneOk');
          if (ok) { setRejecting(null); refresh(); }
          return ok;
        }} />
      <FormModal open={!!refunding} titleKey="adm.payment.refund" submitKey="adm.payment.refund"
        fields={[{ name: 'reason', labelKey: 'adm.reason', kind: 'textarea', required: true }]}
        onClose={() => setRefunding(null)}
        onSubmit={async (payload) => {
          const ok = await run(() => api(`/admin/payments/${str(refunding?.id)}/refund`,
            { method: 'POST', body: payload }), 'common.doneOk');
          if (ok) { setRefunding(null); refresh(); }
          return ok;
        }}>
        <p className="u-text-2">{t('adm.payment.refundHint')}</p>
      </FormModal>
    </div>
  );
}

// --- Vouchers ------------------------------------------------------------------------------
function VoucherCodesModal({ codes, onClose }: { codes: string[]; onClose: () => void }) {
  const { t } = useApp();
  const { toast } = useConsole();
  return (
    <Modal open onClose={onClose} titleKey="admin.voucherCode">
      <div className="alert warn" role="alert"><Icon name="alert" size={18} />{t('adm.voucher.codeOnce')}</div>
      <ScrollRegion maxHeight={320}><div className="ds-list">
        {codes.map((code) => (
          <div key={code} className="ds-list-row">
            <span className="mono u-grow">{code}</span>
            <Button variant="secondary" size="sm" icon="copy"
              onClick={() => void navigator.clipboard?.writeText(code).then(() => toast(t('adm.copied')))}>
              {t('adm.copy')}
            </Button>
          </div>
        ))}
      </div></ScrollRegion>
      <div className="u-row u-mt-3">
        <Button variant="secondary" icon="copy"
          onClick={() => void navigator.clipboard?.writeText(codes.join('\n')).then(() => toast(t('adm.copied')))}>
          {t('adm.copy')}
        </Button>
        <Button variant="secondary" onClick={onClose}>{t('common.close')}</Button>
      </div>
    </Modal>
  );
}

function RedemptionsModal({ voucher, onClose }: { voucher: Rec; onClose: () => void }) {
  const { t } = useApp();
  const [rows, setRows] = useState<Rec[] | null>(null);
  const [error, setError] = useState<unknown>(null);
  useEffect(() => {
    let live = true;
    api<unknown>(`/admin/vouchers/${str(voucher.id)}/redemptions?per_page=50`)
      .then((d) => { if (live) setRows(unwrapList(d).items); })
      .catch((e: unknown) => { if (live) setError(e); });
    return () => { live = false; };
  }, [voucher.id]);
  return (
    <Modal open onClose={onClose} wide titleKey="adm.voucher.redemptions">
      {error ? <Unavailable error={error} />
        : rows === null ? <Skeleton rows={3} variant="table" />
        : rows.length === 0 ? <p className="u-text-2">{t('common.empty.title')}</p>
        : (
          <div className="table-wrap"><table className="table">
            <thead><tr>
              <th scope="col">{t('admin.customer')}</th>
              <th scope="col">{t('admin.orderCode')}</th>
              <th scope="col">{t('common.createdAt')}</th>
            </tr></thead>
            <tbody>
              {rows.map((r, i) => (
                <tr key={str(r.id ?? i)}>
                  <td><PersonCell rec={r.user} fallback={r.user_id} /></td>
                  <td className="mono">{str(r.order_code ?? r.order_id)}</td>
                  <td><DateCell value={r.created_at ?? r.redeemed_at} /></td>
                </tr>
              ))}
            </tbody>
          </table></div>
        )}
    </Modal>
  );
}

type MintKind = 'create' | 'batch';
type MintOutcome = 'ok' | 'step-up' | 'failed' | 'error';

/**
 * Step-up for voucher minting (X-1): create/batch require password
 * confirmation — a session confirmed within 15 min passes silently,
 * otherwise the backend answers 403 step_up_required and this prompt
 * retries the same payload with current_password. A wrong password
 * answers the same 403, so it stays open with a localised failure.
 */
function VoucherStepUpModal({ onClose, onConfirm }: {
  onClose: () => void;
  onConfirm: (password: string) => Promise<MintOutcome>;
}) {
  const { t } = useApp();
  const [password, setPassword] = useState('');
  const [busy, setBusy] = useState(false);
  const [failed, setFailed] = useState(false);
  const submit = async () => {
    if (!password || busy) return;
    setBusy(true); setFailed(false);
    try {
      const outcome = await onConfirm(password);
      if (outcome === 'failed' || outcome === 'step-up') setFailed(true);
      else if (outcome === 'error') onClose();
      // 'ok': the section unmounts this modal and shows the codes.
    } finally { setBusy(false); setPassword(''); }
  };
  return (
    <Modal open onClose={onClose} titleKey="adm.stepUp.title">
      <p className="u-text-2">{t('adm.voucher.stepUpBody')}</p>
      <form onSubmit={(e) => { e.preventDefault(); void submit(); }}>
        <Field labelKey="auth.password" error={failed ? t('adm.stepUp.failed') : undefined}>
          <input type="password" required autoComplete="current-password" value={password}
            onChange={(e) => setPassword(e.target.value)} />
        </Field>
        <div className="u-row u-mt-4">
          <Button variant="primary" type="submit" loading={busy} icon="lock">
            {t('common.confirm')}
          </Button>
          <Button variant="secondary" onClick={onClose}>{t('common.cancel')}</Button>
        </div>
      </form>
    </Modal>
  );
}

export function VouchersSection() {
  const { t, locale } = useApp();
  const { variant, can, toast, isRoot } = useConsole();
  const crud = useCrud('vouchers');
  const { deleteMany } = useDeleteWithToast();
  const plans = useOptions('plans');
  const [creating, setCreating] = useState(false);
  const [batching, setBatching] = useState(false);
  const [editing, setEditing] = useState<Rec | null>(null);
  const [codes, setCodes] = useState<string[]>([]);
  const [redemptionsFor, setRedemptionsFor] = useState<Rec | null>(null);
  const [reloadKey, setReloadKey] = useState(0);
  // Mint payload waiting on step-up password confirmation (X-1). The
  // create/batch form stays open underneath, so cancelling the prompt
  // keeps the entered values.
  const [stepUpMint, setStepUpMint] = useState<{ kind: MintKind; body: Rec } | null>(null);

  // X-1 caps: mandatory + bounded for non-root minting, optional for
  // root (unlimited scholarship vouchers). Editing keeps them optional
  // so staff can still deactivate a root-minted uncapped voucher; the
  // backend mirror rejects cap-raising edits.
  const makeFields = (mode: MintKind | 'edit'): FieldDef[] => {
    const capsRequired = mode !== 'edit' && !isRoot;
    return [
      { name: 'type', labelKey: 'admin.voucherType', kind: 'select', required: true, options: [
        { value: 'access', labelKey: 'status.access' }, { value: 'discount', labelKey: 'status.discount' }] },
      { name: 'discount_type', labelKey: 'admin.discountType', kind: 'select', options: [
        { value: 'percent', labelKey: 'status.percent' }, { value: 'fixed', labelKey: 'status.fixed' }] },
      { name: 'discount_value', labelKey: 'admin.discountValue', kind: 'number', min: 0,
        // Percent discounts cap at 99 for non-root (100 = free, root
        // only); fixed discounts are uncapped here. validateVoucherMint
        // re-checks, the server is authoritative.
        // Edit keeps 100 so staff can still open/deactivate a root-minted
        // 100% voucher; the backend rejects non-root raises above 99.
        maxWhen: { field: 'discount_type', equals: 'percent',
          max: isRoot || mode === 'edit' ? 100 : VOUCHER_MINT_LIMITS.maxPercent },
        hintKey: isRoot ? undefined : 'adm.voucher.percentCapHint' },
      { name: 'plan_id', labelKey: 'admin.plan', kind: 'select',
        options: plans.map((p) => ({ value: str(p.id),
          label: planNameWithScope(p, locale, t('adm.plan.allLevels'), t('adm.scope.levels')) })) },
      { name: 'scope', labelKey: 'adm.scope.label', kind: 'scope' },
      { name: 'max_redemptions', labelKey: 'admin.maxRedemptions', kind: 'number',
        required: capsRequired, min: 1, step: 1,
        max: isRoot ? undefined : VOUCHER_MINT_LIMITS.maxRedemptions,
        hintKey: mode !== 'edit' && isRoot ? 'common.optional' : undefined },
      { name: 'per_user_limit', labelKey: 'admin.perUserLimit', kind: 'number',
        required: capsRequired, min: 1, step: 1,
        max: isRoot ? undefined : VOUCHER_MINT_LIMITS.perUserLimit,
        hintKey: mode !== 'edit' && isRoot ? 'common.optional' : undefined },
      { name: 'min_order_amount', labelKey: 'adm.voucher.minOrder', kind: 'number' },
      { name: 'max_discount_amount', labelKey: 'adm.voucher.maxDiscount', kind: 'number' },
      { name: 'allowed_email', labelKey: 'adm.voucher.allowedEmail', kind: 'email' },
      { name: 'starts_at', labelKey: 'common.startsAt', kind: 'datetime' },
      { name: 'expires_at', labelKey: 'common.expiresAt', kind: 'datetime' },
      { name: 'is_active', labelKey: 'common.active', kind: 'switch' },
    ];
  };
  const normalize = (payload: Rec): Rec => ({
    ...payload,
    plan_id: payload.plan_id ? Number(payload.plan_id) : null,
    // scope_type/track_id/level_ids ride through from the scope field.
    max_redemptions: payload.max_redemptions === null || payload.max_redemptions === undefined
      || payload.max_redemptions === '' ? null : Number(payload.max_redemptions),
    per_user_limit: payload.per_user_limit === null || payload.per_user_limit === undefined
      || payload.per_user_limit === '' ? null : Number(payload.per_user_limit),
  });
  /** Localised mint error: field/bounds errors get their specific bn/en key. */
  const mintErrorKey = (e: unknown): MessageKey => {
    if (!(e instanceof ApiError)) return 'common.error.body';
    if (e.fields?.max_redemptions) {
      return isRoot ? 'adm.voucher.errCapsInvalid' : 'adm.voucher.errMaxRedemptions';
    }
    if (e.fields?.per_user_limit) {
      return isRoot ? 'adm.voucher.errCapsInvalid' : 'adm.voucher.errPerUserLimit';
    }
    if (e.fields?.discount_value && !isRoot) return 'adm.voucher.errPercentCap';
    if (e.fields?.count) {
      return isRoot ? 'adm.voucher.errBatchCountRoot' : 'adm.voucher.errBatchCount';
    }
    if (e.code === 'forbidden') return 'adm.voucher.forbidden';
    return e.messageKey;
  };
  const submitMint = async (
    kind: MintKind, body: Rec, password?: string,
  ): Promise<MintOutcome> => {
    try {
      const res = await api<Rec>(kind === 'batch' ? '/admin/vouchers/batch' : '/admin/vouchers', {
        method: 'POST',
        body: password ? { ...body, current_password: password } : body,
      });
      if (kind === 'batch') {
        const list = Array.isArray(res.codes) ? res.codes.map(str)
          : Array.isArray(res.data) ? (res.data as Rec[]).map((r) => str(r.code)).filter(Boolean) : [];
        if (list.length) setCodes(list);
      } else {
        const rec = unwrapRecord(res, 'voucher', 'data');
        const code = str(res.code ?? rec.code);
        if (code) setCodes([code]);
      }
      toast(t('common.doneOk'));
      setStepUpMint(null);
      setCreating(false); setBatching(false); setReloadKey((v) => v + 1);
      return 'ok';
    } catch (e) {
      if (e instanceof ApiError && e.code === 'step_up_required') {
        // Stale session (no password sent yet) → prompt; wrong password
        // (one was sent) → keep the prompt open with a failure note.
        if (!password) setStepUpMint({ kind, body });
        return password ? 'failed' : 'step-up';
      }
      if (kind === 'batch' && isUnavailable(e)) toast(t('adm.unavailable.body'), 'warning');
      else toast(t(mintErrorKey(e)), 'danger');
      return 'error';
    }
  };
  const create = async (payload: Rec) =>
    (await submitMint('create', normalize(payload))) === 'ok';
  const createBatch = async (payload: Rec) =>
    (await submitMint('batch', { ...normalize(payload), count: Number(payload.count) })) === 'ok';
  const capsHint = (
    <div className="alert info" role="status">
      <Icon name="alert" size={18} />
      {t(isRoot ? 'adm.voucher.capsHintRoot' : 'adm.voucher.capsHint')}
    </div>
  );
  return (
    <div>
      <TableSection endpoint="/admin/vouchers" searchParam={null} emptyIcon="ticket" reloadKey={reloadKey}
        toolbar={(
          <>
            {can('manage_vouchers') && (
              <BulkImportButton kind="vouchers" titleKey="adm.sec.vouchers"
                onImported={() => setReloadKey((v) => v + 1)} />
            )}
            <Button variant="secondary" size="sm" icon="layers" onClick={() => setBatching(true)}>
              {t('adm.voucher.batch')}
            </Button>
            <Button variant={variant} size="sm" icon="plus" onClick={() => setCreating(true)}>
              {t('admin.newItem')}
            </Button>
          </>
        )}
        columns={[
          { key: 'type', labelKey: 'admin.voucherType', render: (r) => <StatusBadge value={r.type} /> },
          { key: 'scope', labelKey: 'adm.scope.label', render: (r) =>
            planScopeLabel(r, locale, t('adm.plan.allLevels'), t('adm.scope.levels')) },
          { key: 'discount', labelKey: 'admin.discountValue', render: (r) => r.type === 'discount'
            ? <span className="num">{str(r.discount_value)}{r.discount_type === 'percent' ? '%' : ''}</span>
            : <span className="u-text-2">{'—'}</span> },
          { key: 'usage', labelKey: 'adm.voucher.usage', render: (r) => {
            const used = Number(r.redeemed_count) || 0;
            const max = Number(r.max_redemptions) || 0;
            return (
              <span className="u-stack-2">
                <span className="num">{formatNumber(locale, used)}{max ? ` / ${formatNumber(locale, max)}` : ''}</span>
                {max > 0 && <ProgressBar value={(used / max) * 100} ariaLabel={t('adm.voucher.usage')} />}
              </span>);
          } },
          { key: 'per_user_limit', labelKey: 'admin.perUserLimit', render: (r) => <NumCell value={r.per_user_limit} /> },
          { key: 'expires_at', labelKey: 'common.expiresAt', render: (r) => <DateCell value={r.expires_at} /> },
          { key: 'is_active', labelKey: 'common.status', render: (r) => <BoolBadge value={r.is_active} /> },
        ]}
        bulk={[
          { labelKey: 'adm.bulkActivate', icon: 'checkCircle', run: async (rows) => {
            for (const r of rows) await api(`/admin/vouchers/${str(r.id)}`, { method: 'PUT', body: { is_active: true } });
          } },
          { labelKey: 'adm.bulkDeactivate', icon: 'ban', run: async (rows) => {
            for (const r of rows) await api(`/admin/vouchers/${str(r.id)}`, { method: 'PUT', body: { is_active: false } });
          } },
          { labelKey: 'adm.bulkDelete', icon: 'trash', danger: true,
            run: (rows) => deleteMany(rows.map((r) => `/admin/vouchers/${str(r.id)}`)) },
        ]}
        rowActions={(row, reload) => (
          <>
            <Button variant="secondary" size="sm" icon="history" onClick={() => setRedemptionsFor(row)}>
              {t('adm.voucher.redemptions')}
            </Button>
            <Button variant="secondary" size="sm" icon="pencil" onClick={() => setEditing(row)}>{t('common.edit')}</Button>
            <Button variant="danger" size="sm" icon="trash" onClick={() => void crud.remove(row, reload)}>{t('common.delete')}</Button>
          </>
        )} />
      <FormModal open={creating} titleKey="admin.newItem"
        fields={[{ name: 'code', labelKey: 'admin.voucherCode', hintKey: 'common.optional' },
          ...makeFields('create')]}
        initial={{ type: 'access', is_active: true, per_user_limit: 1,
          ...(isRoot ? {} : { max_redemptions: 1 }) }}
        validate={(payload) => scopeErrorKey(payload) ?? validateVoucherMint(payload, { isRoot, batch: false })}
        onClose={() => { if (!stepUpMint) setCreating(false); }} onSubmit={create}>
        {capsHint}
      </FormModal>
      <FormModal open={batching} titleKey="adm.voucher.batch"
        fields={[
          { name: 'count', labelKey: 'adm.voucher.batchCount', kind: 'number', required: true,
            min: 1, step: 1,
            max: isRoot ? VOUCHER_MINT_LIMITS.rootBatchCount : VOUCHER_MINT_LIMITS.batchCount },
          { name: 'prefix', labelKey: 'adm.voucher.batchPrefix' },
          ...makeFields('batch'),
        ]}
        initial={{ type: 'access', is_active: true, per_user_limit: 1, count: 20,
          ...(isRoot ? {} : { max_redemptions: 1 }) }}
        validate={(payload) => scopeErrorKey(payload) ?? validateVoucherMint(payload, { isRoot, batch: true })}
        onClose={() => { if (!stepUpMint) setBatching(false); }} onSubmit={createBatch}>
        {capsHint}
      </FormModal>
      {stepUpMint && (
        <VoucherStepUpModal onClose={() => setStepUpMint(null)}
          onConfirm={(password) => submitMint(stepUpMint.kind, stepUpMint.body, password)} />
      )}
      <FormModal open={!!editing} titleKey="admin.editItem" fields={makeFields('edit')} initial={editing}
        validate={(payload) => scopeErrorKey(payload)}
        onClose={() => setEditing(null)}
        onSubmit={async (payload) => {
          const ok = await crud.update(editing?.id, normalize(payload));
          if (ok) { setEditing(null); setReloadKey((v) => v + 1); }
          return ok;
        }} />
      {codes.length > 0 && <VoucherCodesModal codes={codes} onClose={() => setCodes([])} />}
      {redemptionsFor && (
        <RedemptionsModal voucher={redemptionsFor} onClose={() => setRedemptionsFor(null)} />
      )}
    </div>
  );
}

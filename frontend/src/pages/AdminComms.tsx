// Slice C communication sections: announcements (targeting/display), email
// center (templates/logs/send/broadcast/test/config), contact inbox,
// support inbox (assign/canned replies/close/reopen).
import { useEffect, useRef, useState } from 'react';
import { useApp } from '../context/AppContext';
import { api } from '../lib/api';
import { localized, num, str, unwrapList, unwrapRecord } from '../lib/adapters';
import type { Rec } from '../lib/adapters';
import { Icon } from '../components/icons';
import {
  Badge, Button, Field, Modal, Skeleton, StatusBadge, TabPanel, Tabs,
} from '../components/ui';
import {
  BoolBadge, DateCell, DetailModal, FormModal, Panel, PersonCell, PreWrap,
  Subline, TableSection, Unavailable, statusOptions, useAction, useConsole, useCrud,
  useDeleteWithToast, useOptions,
} from './AdminShared';
import type { FieldDef } from './AdminShared';
import { BulkImportButton } from '../components/bulk-import';
import { getMicStream, uploadFile, voiceErrorKey } from './student-shared';
import type { UploadedFile } from './student-shared';

// --- Announcements ----------------------------------------------------------------
export function AnnouncementsSection() {
  const { t, locale } = useApp();
  const { variant, can } = useConsole();
  const crud = useCrud('announcements');
  const { deleteMany } = useDeleteWithToast();
  const levels = useOptions('levels');
  const [editing, setEditing] = useState<Rec | null>(null);
  const [creating, setCreating] = useState(false);
  const [reloadKey, setReloadKey] = useState(0);
  const fields: FieldDef[] = [
    { name: 'title_bn', labelKey: 'common.titleBn', required: true },
    { name: 'title_en', labelKey: 'common.titleEn', required: true },
    { name: 'body_bn', labelKey: 'common.bodyBn', kind: 'textarea', required: true },
    { name: 'body_en', labelKey: 'common.bodyEn', kind: 'textarea', required: true },
    { name: 'target_type', labelKey: 'adm.ann.targetType', kind: 'select', options: [
      { value: 'all', labelKey: 'adm.ann.targetAll' },
      { value: 'role', labelKey: 'adm.ann.targetRole' },
      { value: 'level', labelKey: 'adm.ann.targetLevel' }] },
    { name: 'target_role', labelKey: 'common.role', kind: 'select', options: [
      { value: 'student', labelKey: 'status.student' }, { value: 'admin', labelKey: 'status.admin' }] },
    { name: 'target_level_id', labelKey: 'adm.level', kind: 'select',
      options: levels.map((l) => ({ value: str(l.id), label: localized(l, 'name', locale) })) },
    { name: 'display_type', labelKey: 'adm.ann.displayType', kind: 'select', options: [
      { value: 'banner', labelKey: 'adm.ann.displayBanner' },
      { value: 'modal', labelKey: 'adm.ann.displayModal' },
      { value: 'ticker', labelKey: 'adm.ann.ticker' }] },
    { name: 'is_important', labelKey: 'adm.ann.important', kind: 'switch' },
    { name: 'published_at', labelKey: 'common.startsAt', kind: 'datetime' },
    { name: 'ends_at', labelKey: 'common.endsAt', kind: 'datetime' },
    { name: 'is_active', labelKey: 'common.active', kind: 'switch' },
  ];
  const save = async (payload: Rec) => {
    const body = { ...payload,
      target_level_id: payload.target_level_id ? Number(payload.target_level_id) : null };
    const ok = editing ? await crud.update(editing.id, body) : await crud.create(body);
    if (ok) { setEditing(null); setCreating(false); setReloadKey((v) => v + 1); }
    return ok;
  };
  return (
    <div>
      <TableSection endpoint="/admin/announcements" searchParam={null} emptyIcon="megaphone" reloadKey={reloadKey}
        toolbar={(
          <>
            {can('manage_announcements') && (
              <BulkImportButton kind="announcements" titleKey="adm.sec.announcements"
                onImported={() => setReloadKey((v) => v + 1)} />
            )}
            <Button variant={variant} size="sm" icon="plus" onClick={() => setCreating(true)}>{t('admin.newItem')}</Button>
          </>
        )}
        columns={[
          { key: 'title_en', labelKey: 'common.titleEn', render: (r) => (
            <span><strong>{str(r.title_en) || '—'}</strong>
              {r.is_important ? <> <Badge tone="warning" icon="flag">{t('adm.ann.important')}</Badge></> : null}
              <Subline>{str(r.title_bn)}</Subline>
              <Subline>{localized(r, 'body', locale).slice(0, 110)}</Subline></span>) },
          { key: 'target_type', labelKey: 'adm.ann.targetType', render: (r) => (
            <span>{str(r.target_type ?? 'all')}
              {r.target_role ? ` · ${str(r.target_role)}` : ''}
              {r.target_level_id ? ` · ${str(r.target_level_id)}` : ''}</span>) },
          { key: 'display_type', labelKey: 'adm.ann.displayType' },
          { key: 'published_at', labelKey: 'common.startsAt', render: (r) => <DateCell value={r.published_at} /> },
          { key: 'ends_at', labelKey: 'common.endsAt', render: (r) => <DateCell value={r.ends_at} /> },
          { key: 'is_active', labelKey: 'common.status', render: (r) => <BoolBadge value={r.is_active} /> },
        ]}
        bulk={[
          { labelKey: 'adm.bulkActivate', icon: 'checkCircle', run: async (rows) => {
            for (const r of rows) await api(`/admin/announcements/${str(r.id)}`, { method: 'PUT', body: { is_active: true } });
          } },
          { labelKey: 'adm.bulkDeactivate', icon: 'ban', run: async (rows) => {
            for (const r of rows) await api(`/admin/announcements/${str(r.id)}`, { method: 'PUT', body: { is_active: false } });
          } },
          { labelKey: 'adm.bulkDelete', icon: 'trash', danger: true,
            run: (rows) => deleteMany(rows.map((r) => `/admin/announcements/${str(r.id)}`)) },
        ]}
        rowActions={(row, reload) => (
          <>
            <Button variant="secondary" size="sm" icon="pencil" onClick={() => setEditing(row)}>{t('common.edit')}</Button>
            <Button variant="danger" size="sm" icon="trash" onClick={() => void crud.remove(row, reload)}>{t('common.delete')}</Button>
          </>
        )} />
      <FormModal open={creating} titleKey="admin.newItem" fields={fields}
        initial={{ is_active: true, target_type: 'all', display_type: 'banner' }}
        onClose={() => setCreating(false)} onSubmit={save} />
      <FormModal open={!!editing} titleKey="admin.editItem" fields={fields} initial={editing}
        onClose={() => setEditing(null)} onSubmit={save} />
    </div>
  );
}

// --- Email center ---------------------------------------------------------------------
function EmailTemplates() {
  const { t, locale } = useApp();
  const { variant, can } = useConsole();
  const crud = useCrud('email/templates');
  const [editing, setEditing] = useState<Rec | null>(null);
  const [creating, setCreating] = useState(false);
  const [reloadKey, setReloadKey] = useState(0);
  const fields: FieldDef[] = [
    { name: 'key', labelKey: 'adm.email.templateKey', required: true },
    { name: 'name_bn', labelKey: 'common.nameBn' },
    { name: 'name_en', labelKey: 'common.nameEn', required: true },
    { name: 'subject_bn', labelKey: 'adm.email.subjectBn' },
    { name: 'subject_en', labelKey: 'adm.email.subjectEn', required: true },
    { name: 'body_bn', labelKey: 'common.bodyBn', kind: 'textarea' },
    { name: 'body_en', labelKey: 'common.bodyEn', kind: 'textarea', required: true },
    { name: 'is_active', labelKey: 'common.active', kind: 'switch' },
  ];
  const save = async (payload: Rec) => {
    const ok = editing ? await crud.update(editing.id, payload) : await crud.create(payload);
    if (ok) { setEditing(null); setCreating(false); setReloadKey((v) => v + 1); }
    return ok;
  };
  return (
    <div>
      <TableSection endpoint="/admin/email/templates" searchParam={null} emptyIcon="mail" reloadKey={reloadKey}
        toolbar={(
          <>
            {can('manage_email') && (
              <BulkImportButton kind="email-templates" titleKey="adm.email.templates"
                onImported={() => setReloadKey((v) => v + 1)} />
            )}
            <Button variant={variant} size="sm" icon="plus" onClick={() => setCreating(true)}>{t('admin.newItem')}</Button>
          </>
        )}
        columns={[
          { key: 'key', labelKey: 'adm.email.templateKey', render: (r) => <span className="mono">{str(r.key)}</span> },
          { key: 'name', labelKey: 'common.name', render: (r) => <strong>{localized(r, 'name', locale)}</strong> },
          { key: 'subject', labelKey: 'adm.email.subjectEn', render: (r) => localized(r, 'subject', locale) },
          { key: 'is_active', labelKey: 'common.status', render: (r) => <BoolBadge value={r.is_active} /> },
          { key: 'updated_at', labelKey: 'common.updatedAt', render: (r) => <DateCell value={r.updated_at} /> },
        ]}
        rowActions={(row, reload) => (
          <>
            <Button variant="secondary" size="sm" icon="pencil" onClick={() => setEditing(row)}>{t('common.edit')}</Button>
            <Button variant="danger" size="sm" icon="trash" onClick={() => void crud.remove(row, reload)}>{t('common.delete')}</Button>
          </>
        )} />
      <FormModal open={creating} titleKey="admin.newItem" fields={fields}
        initial={{ is_active: true }} onClose={() => setCreating(false)} onSubmit={save} />
      <FormModal open={!!editing} titleKey="admin.editItem" fields={fields} initial={editing}
        onClose={() => setEditing(null)} onSubmit={save} />
    </div>
  );
}

function EmailLogs() {
  const { t } = useApp();
  const [detail, setDetail] = useState<Rec | null>(null);
  const openDetail = async (row: Rec) => {
    setDetail(row);
    try {
      const data = await api<unknown>(`/admin/email/logs/${str(row.id)}`);
      setDetail(unwrapRecord(data, 'email_log', 'data'));
    } catch { /* keep list row */ }
  };
  return (
    <div>
      <TableSection endpoint="/admin/email/logs" searchParam="q" emptyIcon="list" dateRange
        filters={[{ param: 'status', labelKey: 'common.status',
          options: statusOptions(['queued', 'sent', 'failed']) }]}
        columns={[
          { key: 'to_email', labelKey: 'adm.email.to' },
          { key: 'subject', labelKey: 'adm.email.subjectEn' },
          { key: 'template_key', labelKey: 'adm.email.templateKey',
            render: (r) => <span className="mono">{str(r.template_key)}</span> },
          { key: 'status', labelKey: 'common.status' },
          { key: 'error', labelKey: 'adm.failed', render: (r) => str(r.error).slice(0, 80) },
          { key: 'created_at', labelKey: 'common.createdAt', render: (r) => <DateCell value={r.created_at} /> },
        ]}
        rowActions={(row) => (
          <Button variant="secondary" size="sm" icon="eye" onClick={() => void openDetail(row)}>{t('common.view')}</Button>
        )} />
      <DetailModal open={!!detail} titleKey="adm.email.logs" onClose={() => setDetail(null)}
        rows={detail ? [
          ['adm.email.to', str(detail.to_email)],
          ['adm.email.subjectEn', str(detail.subject)],
          ['common.status', <StatusBadge value={detail.status} />],
          ['adm.failed', str(detail.error)],
          ['common.bodyEn', <PreWrap>{str(detail.body)}</PreWrap>],
          ['common.createdAt', <DateCell value={detail.created_at} />],
        ] : []} />
    </div>
  );
}

function EmailSend() {
  const { t, locale, me } = useApp();
  const { variant, toast } = useConsole();
  const { run, busy } = useAction();
  const levels = useOptions('levels');
  const [templates, setTemplates] = useState<Rec[]>([]);
  const [config, setConfig] = useState<Rec | null>(null);
  const [configError, setConfigError] = useState<unknown>(null);
  const [testTo, setTestTo] = useState('');
  const [single, setSingle] = useState<Record<string, string>>({ template_key: '', to: '', subject: '', body: '' });
  const [broadcast, setBroadcast] = useState<Record<string, string>>(
    { template_key: '', segment: 'all_students', subject: '', body: '', level_id: '', limit: '500' });
  useEffect(() => {
    api<unknown>('/admin/email/templates?per_page=100')
      .then((d) => setTemplates(unwrapList(d).items)).catch(() => setTemplates([]));
    api<Rec>('/admin/email/verify-config')
      .then(setConfig).catch((e: unknown) => setConfigError(e));
  }, []);
  const templateOptions = templates.map((tpl) => (
    <option key={str(tpl.key)} value={str(tpl.key)}>{localized(tpl, 'name', locale)} ({str(tpl.key)})</option>
  ));
  const smtp = (config?.smtp ?? {}) as Rec;
  return (
    <div className="grid cols-2">
      <Panel titleKey="adm.email.config">
        {configError ? <Unavailable error={configError} />
          : !config ? <Skeleton rows={3} />
          : (
            <div className="ds-list u-mb-4">
              <div className="ds-list-row"><span className="u-meta">{t('adm.email.mailer')}</span>
                <span className="mono u-grow">{str(config.mailer)}</span></div>
              <div className="ds-list-row"><span className="u-meta">{t('adm.email.from')}</span>
                <span className="u-grow">{str(config.from_name)} {str(config.from_address)}</span></div>
              <div className="ds-list-row"><span className="u-meta">{t('adm.email.smtpHost')}</span>
                <span className="u-grow">{smtp.host_configured ? t('adm.ops.configured') : t('adm.ops.notConfigured')}</span></div>
              <div className="ds-list-row"><span className="u-meta">{t('adm.email.queue')}</span>
                <span className="mono u-grow">{str(config.queue_connection)}</span></div>
            </div>
          )}
        <Field labelKey="adm.email.to">
          <input type="email" value={testTo} placeholder={str(me?.user.email)}
            onChange={(e) => setTestTo(e.target.value)} />
        </Field>
        <Button variant={variant} icon="send" loading={busy}
          onClick={() => void run(() => api('/admin/email/test-send',
            { method: 'POST', body: { to: testTo || undefined } }), 'common.doneOk')}>
          {t('adm.testSend')}
        </Button>
      </Panel>

      <Panel titleKey="adm.send">
        <Field labelKey="adm.email.to">
          <input type="email" value={single.to}
            onChange={(e) => setSingle((c) => ({ ...c, to: e.target.value }))} />
        </Field>
        <Field labelKey="adm.email.templateKey">
          <select value={single.template_key}
            onChange={(e) => setSingle((c) => ({ ...c, template_key: e.target.value }))}>
            <option value="">{t('common.select')}</option>{templateOptions}
          </select>
        </Field>
        {!single.template_key && (
          <>
            <Field labelKey="adm.email.subjectEn">
              <input value={single.subject}
                onChange={(e) => setSingle((c) => ({ ...c, subject: e.target.value }))} />
            </Field>
            <Field labelKey="common.bodyEn">
              <textarea value={single.body} rows={4}
                onChange={(e) => setSingle((c) => ({ ...c, body: e.target.value }))} />
            </Field>
          </>
        )}
        <Button variant={variant} icon="send" loading={busy} disabled={!single.to}
          onClick={() => void run(() => api('/admin/email/send', {
            method: 'POST',
            body: single.template_key
              ? { to: single.to, template_key: single.template_key }
              : { to: single.to, subject: single.subject, body: single.body },
          }), 'common.doneOk')}>
          {t('adm.send')}
        </Button>
      </Panel>

      <Panel titleKey="adm.email.broadcast">
        <p className="u-text-2 u-small u-mb-4">{t('adm.email.broadcastHint')}</p>
        <Field labelKey="adm.email.segment">
          <select value={broadcast.segment}
            onChange={(e) => setBroadcast((c) => ({ ...c, segment: e.target.value }))}>
            <option value="all_students">{t('adm.email.segAllStudents')}</option>
            <option value="active_students">{t('adm.email.segActiveStudents')}</option>
            <option value="subscribers">{t('adm.email.segSubscribers')}</option>
            <option value="admins">{t('adm.email.segAdmins')}</option>
          </select>
        </Field>
        {broadcast.segment === 'subscribers' && (
          <Field labelKey="adm.level">
            <select value={broadcast.level_id}
              onChange={(e) => setBroadcast((c) => ({ ...c, level_id: e.target.value }))}>
              <option value="">{t('common.all')}</option>
              {levels.map((l) => (
                <option key={str(l.id)} value={str(l.id)}>{localized(l, 'name', locale)}</option>
              ))}
            </select>
          </Field>
        )}
        <Field labelKey="adm.email.templateKey">
          <select value={broadcast.template_key}
            onChange={(e) => setBroadcast((c) => ({ ...c, template_key: e.target.value }))}>
            <option value="">{t('common.select')}</option>{templateOptions}
          </select>
        </Field>
        {!broadcast.template_key && (
          <>
            <Field labelKey="adm.email.subjectEn">
              <input value={broadcast.subject}
                onChange={(e) => setBroadcast((c) => ({ ...c, subject: e.target.value }))} />
            </Field>
            <Field labelKey="common.bodyEn">
              <textarea value={broadcast.body} rows={4}
                onChange={(e) => setBroadcast((c) => ({ ...c, body: e.target.value }))} />
            </Field>
          </>
        )}
        <Button variant={variant} icon="megaphone" loading={busy}
          onClick={() => void (async () => {
            const ok = await run(async () => {
              const res = await api<Rec>('/admin/email/broadcast', {
                method: 'POST',
                body: {
                  segment: broadcast.segment,
                  level_id: broadcast.level_id ? Number(broadcast.level_id) : null,
                  limit: Number(broadcast.limit) || 500,
                  ...(broadcast.template_key
                    ? { template_key: broadcast.template_key }
                    : { subject: broadcast.subject, body: broadcast.body }),
                },
              });
              toast(t('adm.email.queued', { count: Number(res.queued ?? res.recipients ?? 0) }));
            }, 'common.doneOk');
            void ok;
          })()}>
          {t('adm.email.broadcast')}
        </Button>
      </Panel>
    </div>
  );
}

export function EmailSection() {
  const { t } = useApp();
  const [tab, setTab] = useState<'send' | 'templates' | 'logs'>('send');
  return (
    <div>
      <Tabs idPrefix="adm-email" value={tab} onChange={setTab} ariaLabel={t('adm.sec.email')}
        options={[
          { value: 'send', label: t('adm.email.sendTab'), icon: 'send' },
          { value: 'templates', label: t('adm.email.templates'), icon: 'file' },
          { value: 'logs', label: t('adm.email.logs'), icon: 'list' },
        ]} />
      <TabPanel idPrefix="adm-email" value={tab} className="u-mt-4">
        {tab === 'send' && <EmailSend />}
        {tab === 'templates' && <EmailTemplates />}
        {tab === 'logs' && <EmailLogs />}
      </TabPanel>
    </div>
  );
}

// --- Contact inbox -----------------------------------------------------------------------
export function ContactSection() {
  const { t } = useApp();
  const { run } = useAction();
  const [detail, setDetail] = useState<Rec | null>(null);
  const [replyFor, setReplyFor] = useState<Rec | null>(null);
  const [newCount, setNewCount] = useState(0);
  const setStatus = async (row: Rec, status: string, reload: () => void) => {
    if (await run(() => api(`/admin/contact-messages/${str(row.id)}`,
      { method: 'PATCH', body: { status } }), 'common.doneOk')) reload();
  };
  return (
    <div>
      {newCount > 0 && (
        <div className="alert info" role="status">
          <Icon name="mail" size={18} />{t('adm.contact.newCount', { count: newCount })}
        </div>
      )}
      <TableSection endpoint="/admin/contact-messages" searchParam="q" emptyIcon="mail"
        exportType="contact-messages" dateRange
        onData={(_items, raw) => {
          const counts = (raw.counts ?? {}) as Rec;
          setNewCount(Number(counts.new) || 0);
        }}
        filters={[{ param: 'status', labelKey: 'common.status',
          options: statusOptions(['new', 'read', 'replied', 'closed', 'spam']) }]}
        columns={[
          { key: 'name', labelKey: 'common.name', render: (r) => <PersonCell rec={r} /> },
          { key: 'subject', labelKey: 'adm.email.subjectEn' },
          { key: 'body', labelKey: 'common.bodyEn', render: (r) => str(r.body).slice(0, 100) },
          { key: 'status', labelKey: 'common.status' },
          { key: 'created_at', labelKey: 'common.createdAt', render: (r) => <DateCell value={r.created_at} /> },
        ]}
        bulk={[
          { labelKey: 'adm.close', icon: 'checkCircle', run: async (rows) => {
            for (const r of rows) await api(`/admin/contact-messages/${str(r.id)}`, { method: 'PATCH', body: { status: 'closed' } });
          } },
          { labelKey: 'adm.contact.markSpam', icon: 'ban', danger: true, run: async (rows) => {
            for (const r of rows) await api(`/admin/contact-messages/${str(r.id)}`, { method: 'PATCH', body: { status: 'spam' } });
          } },
        ]}
        rowActions={(row, reload) => (
          <>
            <Button variant="secondary" size="sm" icon="eye" onClick={() => setDetail(row)}>{t('common.view')}</Button>
            <Button variant="secondary" size="sm" icon="send" onClick={() => setReplyFor(row)}>{t('adm.reply')}</Button>
            <Button variant="secondary" size="sm" icon="check" onClick={() => void setStatus(row, 'closed', reload)}>
              {t('adm.close')}
            </Button>
          </>
        )} />
      <DetailModal open={!!detail} titleKey="adm.sec.contact" onClose={() => setDetail(null)}
        rows={detail ? [
          ['common.name', <PersonCell rec={detail} />],
          ['adm.email.subjectEn', str(detail.subject)],
          ['common.bodyEn', <PreWrap>{str(detail.body)}</PreWrap>],
          ['adm.reply', str(detail.reply_body)],
          ['common.status', <StatusBadge value={detail.status} />],
          ['adm.ip', str(detail.ip_address)],
          ['common.createdAt', <DateCell value={detail.created_at} />],
        ] : []} />
      <FormModal open={!!replyFor} titleKey="adm.reply" submitKey="adm.send"
        fields={[{ name: 'body', labelKey: 'common.bodyEn', kind: 'textarea', required: true }]}
        onClose={() => setReplyFor(null)}
        onSubmit={async (payload) => {
          const ok = await run(() => api(`/admin/contact-messages/${str(replyFor?.id)}/reply`,
            { method: 'POST', body: payload }), 'common.doneOk');
          if (ok) setReplyFor(null);
          return ok;
        }} />
    </div>
  );
}

// --- Support inbox --------------------------------------------------------------------------
function CannedReplies({ onPick }: { onPick: (body: string) => void }) {
  const { t, locale } = useApp();
  const { variant, can } = useConsole();
  const crud = useCrud('support/canned-replies');
  const [rows, setRows] = useState<Rec[] | null>(null);
  const [error, setError] = useState<unknown>(null);
  const [creating, setCreating] = useState(false);
  const [editing, setEditing] = useState<Rec | null>(null);
  const load = () => {
    api<unknown>('/admin/support/canned-replies?per_page=50')
      .then((d) => { setRows(unwrapList(d).items); setError(null); })
      .catch((e: unknown) => setError(e));
  };
  useEffect(load, []);
  const fields: FieldDef[] = [
    { name: 'title', labelKey: 'adm.support.cannedTitle', required: true },
    { name: 'body_bn', labelKey: 'common.bodyBn', kind: 'textarea' },
    { name: 'body_en', labelKey: 'common.bodyEn', kind: 'textarea', required: true },
    { name: 'is_active', labelKey: 'common.active', kind: 'switch' },
  ];
  if (error) return <Unavailable error={error} onRetry={load} />;
  if (!rows) return <Skeleton rows={3} />;
  return (
    <div>
      <div className="u-row-between u-mb-4">
        <strong className="ds-panel-title">{t('adm.support.canned')}</strong>
        <span className="row-actions">
          {can('manage_support') && (
            <BulkImportButton kind="canned-replies" titleKey="adm.support.canned"
              onImported={load} />
          )}
          <Button variant={variant} size="sm" icon="plus" onClick={() => setCreating(true)}>
            {t('admin.newItem')}
          </Button>
        </span>
      </div>
      {rows.length === 0 ? <p className="u-text-2">{t('common.empty.title')}</p> : (
        <div className="ds-list">
          {rows.map((r) => (
            <div key={str(r.id)} className="ds-list-row">
              <span className="u-grow">
                <strong>{str(r.title)}</strong>
                <Subline>{localized(r, 'body', locale)}</Subline>
              </span>
              <span className="row-actions">
                <Button variant="secondary" size="sm" icon="send"
                  onClick={() => onPick(localized(r, 'body', locale))}>{t('adm.support.useCanned')}</Button>
                <Button variant="secondary" size="sm" icon="pencil" onClick={() => setEditing(r)}>
                  {t('common.edit')}
                </Button>
                <Button variant="danger" size="sm" icon="trash"
                  onClick={() => void crud.remove(r, load)}>{t('common.delete')}</Button>
              </span>
            </div>
          ))}
        </div>
      )}
      <FormModal open={creating} titleKey="admin.newItem" fields={fields}
        initial={{ is_active: true }} onClose={() => setCreating(false)}
        onSubmit={async (payload) => {
          const ok = await crud.create(payload);
          if (ok) { setCreating(false); load(); }
          return ok;
        }} />
      <FormModal open={!!editing} titleKey="admin.editItem" fields={fields} initial={editing}
        onClose={() => setEditing(null)}
        onSubmit={async (payload) => {
          const ok = await crud.update(editing?.id, payload);
          if (ok) { setEditing(null); load(); }
          return ok;
        }} />
    </div>
  );
}

function ConversationView({ conversation, onClose, onChanged }: {
  conversation: Rec; onClose: () => void; onChanged: () => void;
}) {
  const { t, me } = useApp();
  const { variant } = useConsole();
  const { run, busy } = useAction();
  const [messages, setMessages] = useState<Rec[] | null>(null);
  const [draft, setDraft] = useState('');
  const [pendingFile, setPendingFile] = useState<UploadedFile | null>(null);
  const [fileBusy, setFileBusy] = useState(false);
  const [recording, setRecording] = useState(false);
  const recorderRef = useRef<MediaRecorder | null>(null);
  const [showCanned, setShowCanned] = useState(false);
  const [note, setNote] = useState(str(conversation.internal_note));
  const saveNote = async () => {
    const ok = await run(() => api(
      `/admin/support/conversations/${str(conversation.id)}/internal-note`,
      { method: 'PUT', body: { internal_note: note || null } }), 'common.savedOk');
    if (ok) onChanged();
  };
  const logRef = useRef<HTMLDivElement>(null);
  const lastId = useRef(0);
  const merge = (incoming: Rec[]) => setMessages((cur) => {
    const byId = new Map((cur ?? []).map((m) => [str(m.id), m]));
    for (const m of incoming) {
      const prev = byId.get(str(m.id));
      const att = (m.attachment && typeof m.attachment === 'object')
        ? m.attachment as Rec : null;
      const prevAtt = (prev?.attachment && typeof prev.attachment === 'object')
        ? prev.attachment as Rec : null;
      byId.set(str(m.id), prev ? {
        ...prev, ...m,
        body: str(m.body) || prev.body,
        attachment_id: m.attachment_id ?? prev.attachment_id,
        attachment: (att && str(att.download_url)) ? att : (prevAtt ?? att),
        attachment_url: str(m.attachment_url) || prev.attachment_url,
      } : m);
    }
    const merged = [...byId.values()]
      .sort((a, b) => num(a.id) - num(b.id));
    if (merged.length) lastId.current = num(merged[merged.length - 1].id);
    return merged;
  });
  const load = (sinceId?: number) => {
    api<unknown>(`/support/conversations/${str(conversation.id)}/messages?since_id=${sinceId ?? lastId.current}`)
      .then((d) => merge(unwrapList(d).items))
      .catch(() => setMessages((cur) => cur ?? []));
  };
  // Staff realtime: WS relay subscription + polling fallback, so a
  // student reply appears without reload (QA). Polling runs always
  // (slower when the socket is live) in case broadcast is silent.
  useEffect(() => {
    let cancelled = false;
    let ws: WebSocket | null = null;
    let live = false;
    let timer: number | undefined;
    lastId.current = 0;
    setMessages(null);
    const poll = async () => {
      if (cancelled) return;
      try {
        const d = await api<unknown>(
          `/support/conversations/${str(conversation.id)}/messages?since_id=${lastId.current}`);
        if (!cancelled) merge(unwrapList(d).items);
      } catch { if (!cancelled) setMessages((cur) => cur ?? []); }
      if (!cancelled) timer = window.setTimeout(poll, live ? 8000 : 3000);
    };
    void poll();
    (async () => {
      try {
        const grant = await api<Rec>('/support/chat-token',
          { method: 'POST', body: { conversation_id: num(conversation.id) } });
        const url = str(grant.websocket_url);
        if (!url || cancelled) return;
        ws = new WebSocket(url, ['ph-chat', str(grant.token)]);
        ws.onopen = () => { live = true; };
        ws.onclose = () => { live = false; };
        ws.onerror = () => ws?.close();
        ws.onmessage = (ev) => {
          try {
            const frame = JSON.parse(String(ev.data)) as Rec;
            const raw = (frame.message && typeof frame.message === 'object')
              ? frame.message as Rec : null;
            if (raw) {
              merge([{
                id: raw.id, sender_id: raw.senderId ?? raw.sender_id,
                body: raw.body, attachment_id: raw.attachmentId ?? raw.attachment_id,
                attachment: raw.attachment ?? null,
                attachment_url: raw.attachmentUrl ?? raw.attachment_url,
                created_at: raw.createdAt ?? raw.created_at,
              }]);
              // Enrich attachment metadata from REST immediately.
              load(Math.max(0, num(raw.id) - 1));
              onChanged();
            }
          } catch { /* ignore malformed frames */ }
        };
      } catch { /* polling covers it */ }
    })();
    return () => { cancelled = true; ws?.close(); window.clearTimeout(timer); };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [conversation.id]);
  useEffect(() => {
    logRef.current?.scrollTo({ top: logRef.current.scrollHeight });
  }, [messages]);
  const send = async () => {
    if ((!draft.trim() && !pendingFile) || fileBusy) return;
    const file = pendingFile;
    const ok = await run(async () => {
      const res = await api<Rec>(`/support/conversations/${str(conversation.id)}/messages`,
        { method: 'POST', body: { body: draft.trim() || undefined, attachment_id: file?.id } });
      const msg = unwrapRecord(res, 'message', 'data');
      if (file?.localUrl && !str((msg.attachment as Rec | undefined)?.download_url)) {
        msg.attachment = { download_url: file.localUrl, content_type: file.type,
          original_name: file.name };
      }
      merge([msg]);
    }, 'common.doneOk');
    if (ok) { setDraft(''); setPendingFile(null); load(); onChanged(); }
  };
  const attach = async (file: File) => {
    const localUrl = URL.createObjectURL(file);
    setPendingFile(null); // never send the previous file while this uploads
    setFileBusy(true);
    try {
      const ok = await run(async () => {
        setPendingFile({ ...(await uploadFile(file, 'support')), localUrl });
      }, 'stu.uploadedOk');
      if (!ok) setPendingFile(null);
    } finally { setFileBusy(false); }
  };
  // Voice note for staff too: mic click prompts for permission first;
  // denial/unsupported surfaces through the action toast.
  const toggleVoice = async () => {
    if (recording) { recorderRef.current?.stop(); return; }
    const ok = await run(async () => {
      const stream = await getMicStream().catch((e) => { throw new Error(t(voiceErrorKey(e))); });
      const mime = ['audio/webm', 'audio/ogg', 'audio/mp4']
        .find((m) => MediaRecorder.isTypeSupported(m)) ?? '';
      const recorder = new MediaRecorder(stream, mime ? { mimeType: mime } : undefined);
      const chunks: Blob[] = [];
      recorder.ondataavailable = (ev) => { if (ev.data.size) chunks.push(ev.data); };
      recorder.onstop = async () => {
        stream.getTracks().forEach((track) => track.stop());
        setRecording(false);
        const type = recorder.mimeType || 'audio/webm';
        const ext = type.includes('ogg') ? 'ogg' : type.includes('mp4') ? 'm4a' : 'webm';
        const voiceFile = new File(chunks, `voice-note.${ext}`, { type });
        setFileBusy(true);
        let up;
        try { up = await uploadFile(voiceFile, 'support'); }
        finally { setFileBusy(false); }
        const res = await api<Rec>(`/support/conversations/${str(conversation.id)}/messages`,
          { method: 'POST', body: { attachment_id: up.id } });
        const msg = unwrapRecord(res, 'message', 'data');
        if (!str((msg.attachment as Rec | undefined)?.download_url)) {
          msg.attachment = { download_url: URL.createObjectURL(voiceFile),
            content_type: type, original_name: voiceFile.name };
        }
        merge([msg]);
        load(); onChanged();
      };
      recorderRef.current = recorder;
      recorder.start();
      setRecording(true);
    }, 'support.voiceStart');
    if (!ok) setRecording(false);
  };
  const act = async (action: 'assign' | 'close' | 'reopen', body: Rec = {}) => {
    const ok = await run(() => api(
      `/admin/support/conversations/${str(conversation.id)}/${action}`,
      { method: 'POST', body }), 'common.doneOk');
    if (ok) onChanged();
  };
  return (
    <Modal open onClose={onClose} wide titleKey="adm.support.conversation">
      <div className="u-row u-mb-4">
        <PersonCell rec={conversation.user} fallback={conversation.user_id} />
        <StatusBadge value={conversation.status} />
        <span className="u-text-2">{str(conversation.subject)}</span>
        <span className="u-grow" />
        <span className="row-actions">
          <Button variant="secondary" size="sm" icon="userCog" loading={busy}
            onClick={() => void act('assign', { assigned_to: Number(me?.user.id) })}>
            {t('adm.support.assignMe')}
          </Button>
          {conversation.status !== 'closed' ? (
            <Button variant="danger" size="sm" icon="x" loading={busy}
              onClick={() => void act('close')}>{t('adm.close')}</Button>
          ) : (
            <Button variant="secondary" size="sm" icon="refresh" loading={busy}
              onClick={() => void act('reopen')}>{t('adm.reopen')}</Button>
          )}
        </span>
      </div>
      <div className="ds-panel u-mb-4">
        <label className="field">
          <span>{t('adm.support.internalNote')}</span>
          <textarea rows={2} value={note} onChange={(e) => setNote(e.target.value)} />
          <small className="u-text-2">{t('adm.support.internalNoteHint')}</small>
        </label>
        <Button variant="secondary" size="sm" icon="check" loading={busy}
          onClick={() => void saveNote()}>{t('common.save')}</Button>
      </div>
      <div ref={logRef} className="chat-log">
        {messages === null ? <Skeleton rows={3} />
          : messages.length === 0 ? <p className="u-text-2">{t('support.empty')}</p>
          : messages.map((m) => {
            const mine = str(m.sender_id) === str(me?.user.id);
            const att = (m.attachment && typeof m.attachment === 'object')
              ? m.attachment as Rec : null;
            const attUrl = att ? str(att.download_url ?? att.signed_url ?? att.url)
              : str(m.attachment_url);
            const attType = att ? str(att.content_type) : '';
            const attName = att ? str(att.original_name) : '';
            return (
              <div key={str(m.id)} className={`bubble${mine ? ' mine' : ''}`}>
                {str(m.body) && <p><PreWrap>{str(m.body)}</PreWrap></p>}
                {(att || attUrl) && (
                  <span className="u-stack-2">
                    {attUrl && attType.startsWith('image/') && (
                      <img src={attUrl} alt={attName || t('support.attachment')}
                        loading="lazy" className="u-full" />
                    )}
                    {attUrl && attType.startsWith('video/') && (
                      <video controls src={attUrl} preload="metadata" className="u-full" />
                    )}
                    {attUrl && attType.startsWith('audio/') && (
                      <audio controls src={attUrl} preload="metadata" className="u-full" />
                    )}
                    {attUrl && (
                      <a href={attUrl} target="_blank" rel="noreferrer" download
                        className="btn secondary small">
                        <Icon name="download" size={15} />
                        {t('support.download')}{attName ? ` · ${attName}` : ''}
                      </a>
                    )}
                  </span>
                )}
                <span className="u-meta">
                  {mine ? t('support.staff') : t('support.student')} · <DateCell value={m.created_at} />
                </span>
              </div>
            );
          })}
      </div>
      {showCanned && (
        <div className="u-mt-3">
          <CannedReplies onPick={(body) => { setDraft(body); setShowCanned(false); }} />
        </div>
      )}
      {conversation.status === 'closed' ? (
        <div className="alert warn u-mt-3" role="status">
          <Icon name="lock" size={17} /><span>{t('support.closedNote')}</span>
        </div>
      ) : (
        <div className="chat-form">
          <input className="input" value={draft} placeholder={t('adm.support.messagePlaceholder')}
            aria-label={t('adm.reply')}
            onChange={(e) => setDraft(e.target.value)}
            onKeyDown={(e) => { if (e.key === 'Enter') void send(); }} />
          <label className="btn secondary icon-only" aria-label={t('support.attach')}>
            <Icon name="paperclip" size={18} />
            <input type="file" hidden disabled={fileBusy} onChange={(e) => {
              const f = e.target.files?.[0]; if (f) void attach(f); e.target.value = '';
            }} />
          </label>
          <Button variant="secondary" icon={recording ? 'x' : 'mic'} disabled={fileBusy && !recording}
            aria-label={recording ? t('support.voiceStop') : t('support.voiceStart')}
            onClick={() => void toggleVoice()} />
          <Button variant="secondary" icon="message" onClick={() => setShowCanned((v) => !v)}>
            {t('adm.support.canned')}
          </Button>
          <Button variant={variant} icon="send" loading={busy} disabled={fileBusy || (!draft.trim() && !pendingFile)}
            onClick={() => void send()}>{t('adm.send')}</Button>
          {pendingFile && (
            <span className="u-stack-2">
              {pendingFile.localUrl && pendingFile.type.startsWith('image/') && (
                <img src={pendingFile.localUrl} alt={pendingFile.name} className="u-full" />
              )}
              {pendingFile.localUrl && pendingFile.type.startsWith('video/') && (
                <video controls src={pendingFile.localUrl} preload="metadata" className="u-full" />
              )}
              <span className="u-meta">{pendingFile.name}</span>
            </span>
          )}
        </div>
      )}
    </Modal>
  );
}

export function SupportSection() {
  const { t, me } = useApp();
  const { run } = useAction();
  const [open, setOpen] = useState<Rec | null>(null);
  const [reloadKey, setReloadKey] = useState(0);
  const [assignFor, setAssignFor] = useState<Rec | null>(null);
  // Inbox list stays live (new student replies bump last_message_at /
  // unread) without a manual reload.
  useEffect(() => {
    const id = window.setInterval(() => {
      if (!document.hidden) setReloadKey((v) => v + 1);
    }, 15000);
    return () => window.clearInterval(id);
  }, []);
  const act = async (row: Rec, action: string, body: Rec, reload: () => void) => {
    if (await run(() => api(`/admin/support/conversations/${str(row.id)}/${action}`,
      { method: 'POST', body }), 'common.doneOk')) reload();
  };
  return (
    <div>
      <TableSection endpoint="/admin/support/conversations" searchParam="q" emptyIcon="headset"
        reloadKey={reloadKey}
        filters={[
          { param: 'status', labelKey: 'common.status', options: statusOptions(['open', 'pending', 'closed']) },
          { param: 'unassigned', labelKey: 'adm.assignedTo', options: [{ value: '1', labelKey: 'adm.unassigned' }] },
        ]}
        columns={[
          { key: 'user', labelKey: 'admin.customer', render: (r) => <PersonCell rec={r.user} fallback={r.user_id} /> },
          { key: 'subject', labelKey: 'adm.email.subjectEn' },
          { key: 'status', labelKey: 'common.status' },
          { key: 'assigned_to', labelKey: 'adm.assignedTo',
            render: (r) => r.assigned_to
              ? <span className="mono">{str(r.assigned_to)}</span>
              : <Badge tone="warning">{t('adm.unassigned')}</Badge> },
          { key: 'last_message_at', labelKey: 'adm.support.lastMessage',
            render: (r) => <DateCell value={r.last_message_at ?? r.created_at} /> },
        ]}
        bulk={[
          { labelKey: 'adm.close', icon: 'checkCircle', run: async (rows) => {
            for (const r of rows) await api(`/admin/support/conversations/${str(r.id)}/close`, { method: 'POST', body: {} });
          } },
          { labelKey: 'adm.reopen', icon: 'refresh', run: async (rows) => {
            for (const r of rows) await api(`/admin/support/conversations/${str(r.id)}/reopen`, { method: 'POST', body: {} });
          } },
        ]}
        rowActions={(row, reload) => (
          <>
            <Button variant="secondary" size="sm" icon="message" onClick={() => setOpen(row)}>
              {t('adm.support.conversation')}
            </Button>
            <Button variant="secondary" size="sm" icon="userCog"
              onClick={() => void act(row, 'assign', { assigned_to: Number(me?.user.id) }, reload)}>
              {t('adm.support.assignMe')}
            </Button>
            <Button variant="secondary" size="sm" icon="users" onClick={() => setAssignFor(row)}>
              {t('adm.assign')}
            </Button>
            {row.status !== 'closed' ? (
              <Button variant="danger" size="sm" icon="x"
                onClick={() => void act(row, 'close', {}, reload)}>{t('adm.close')}</Button>
            ) : (
              <Button variant="secondary" size="sm" icon="refresh"
                onClick={() => void act(row, 'reopen', {}, reload)}>{t('adm.reopen')}</Button>
            )}
          </>
        )} />
      {open && (
        <ConversationView conversation={open} onClose={() => setOpen(null)}
          onChanged={() => setReloadKey((v) => v + 1)} />
      )}
      <FormModal open={!!assignFor} titleKey="adm.assign" submitKey="adm.assign"
        fields={[{ name: 'assigned_to', labelKey: 'adm.sub.userId', kind: 'number' }]}
        onClose={() => setAssignFor(null)}
        onSubmit={async (payload) => {
          const ok = await run(() => api(
            `/admin/support/conversations/${str(assignFor?.id)}/assign`,
            { method: 'POST', body: { assigned_to: payload.assigned_to ? Number(payload.assigned_to) : null } }),
          'common.doneOk');
          if (ok) { setAssignFor(null); setReloadKey((v) => v + 1); }
          return ok;
        }} />
    </div>
  );
}

// Admin + root question editor modal for all five canonical types.
// Fields change dynamically with the type selector: single_choice
// (radio correct), multiple_choice (checkbox correct), true_false
// (two fixed True/False options), numeric (answer + tolerance + unit,
// no options) and passage (title/text/intro + add/remove/reorder
// sub-questions, each with its own type/options/marks/explanation).
// Editing an existing passage loads children[] and syncs by child id.
// Draft/payload/validation logic lives in lib/question-editor.ts.
import { useEffect, useRef, useState } from 'react';
import { useApp } from '../context/AppContext';
import { api } from '../lib/api';
import { str, unwrapRecord } from '../lib/adapters';
import type { Rec } from '../lib/adapters';
import { formatNumber } from '../i18n/messages';
import type { MessageKey } from '../i18n/messages';
import { Badge, Button, Field, MathText, Modal, Switch } from '../components/ui';
import {
  CascadePicker, emptyCascade, statusOptions, useAction, useConsole, useOptions,
} from './AdminShared';
import type { CascadeValue } from './AdminShared';
import { cascadeFromQuestion } from '../lib/question-import';
import { CHILD_TYPES, QUESTION_TYPES, normalizeQuestionType } from '../lib/passage';
import type { ChildType, QuestionType } from '../lib/passage';
import {
  blankAnswerable, blankDraft, draftFromRecord, draftToPayload,
  draftTotalMarks, switchAnswerableType, switchQuestionType, validateDraft,
} from '../lib/question-editor';
import type {
  AnswerableDraft, DraftError, QuestionDraft,
} from '../lib/question-editor';

const pick = (locale: 'bn' | 'en', bn: string, en: string): string =>
  locale === 'bn' ? bn || en : en || bn;

function OptionsEditor({ draft, onChange, namePrefix }: {
  draft: AnswerableDraft;
  onChange: (next: AnswerableDraft) => void;
  namePrefix: string;
}) {
  const { t } = useApp();
  const fixed = draft.type === 'true_false';
  const multiple = draft.type === 'multiple_choice';
  const setOption = (i: number, patch: Partial<AnswerableDraft['options'][number]>) =>
    onChange({
      ...draft,
      options: draft.options.map((o, j) => (j === i ? { ...o, ...patch } : o)),
    });
  return (
    <div>
      <h3 className="ds-panel-title u-mb-4">{t('admin.options')}</h3>
      {draft.options.map((o, i) => (
        <div key={i} className="u-row u-mb-4">
          <label className="u-stack-2 u-grow">
            <span className="u-meta">{t('admin.optionBn', { n: i + 1 })}</span>
            <input className="input" value={o.body_bn} readOnly={fixed}
              onChange={(e) => setOption(i, { body_bn: e.target.value })} />
          </label>
          <label className="u-stack-2 u-grow">
            <span className="u-meta">{t('admin.optionEn', { n: i + 1 })}</span>
            <input className="input" value={o.body_en} readOnly={fixed}
              onChange={(e) => setOption(i, { body_en: e.target.value })} />
          </label>
          <label className="perm-item">
            <input type={multiple ? 'checkbox' : 'radio'}
              name={`${namePrefix}-correct`} checked={o.is_correct}
              onChange={(e) => onChange({
                ...draft,
                options: draft.options.map((x, j) => ({
                  ...x,
                  is_correct: multiple
                    ? (j === i ? e.target.checked : x.is_correct)
                    : j === i,
                })),
              })} />
            {t('adm.q.correct')}
          </label>
          {!fixed && draft.options.length > 2 && (
            <Button variant="ghost" size="sm" icon="trash"
              aria-label={t('adm.q.removeOption')}
              onClick={() => onChange({
                ...draft,
                options: draft.options.filter((_, j) => j !== i),
              })} />
          )}
        </div>
      ))}
      {!fixed && draft.options.length < 10 && (
        <Button variant="secondary" size="sm" icon="plus"
          onClick={() => onChange({
            ...draft,
            options: [...draft.options,
              { body_bn: '', body_en: '', is_correct: false }],
          })}>
          {t('adm.q.addOption')}
        </Button>
      )}
    </div>
  );
}

function NumericFields({ draft, onChange }: {
  draft: AnswerableDraft; onChange: (next: AnswerableDraft) => void;
}) {
  const set = (k: keyof AnswerableDraft, v: string) =>
    onChange({ ...draft, [k]: v });
  return (
    <div className="grid cols-3">
      <Field labelKey="adm.q.numericAnswer">
        <input type="number" step="any" inputMode="decimal"
          value={draft.numeric_answer}
          onChange={(e) => set('numeric_answer', e.target.value)} />
      </Field>
      <Field labelKey="adm.q.numericTolerance">
        <input type="number" step="any" min="0" inputMode="decimal"
          value={draft.numeric_tolerance}
          onChange={(e) => set('numeric_tolerance', e.target.value)} />
      </Field>
      <Field labelKey="adm.q.numericUnit">
        <input value={draft.numeric_unit} maxLength={64}
          onChange={(e) => set('numeric_unit', e.target.value)} />
      </Field>
    </div>
  );
}

/** Body + type-specific fields + marks/explanation for one answerable
 *  question (standalone top level or a passage sub-question). */
function AnswerableFields({ draft, onChange, namePrefix, withMeta }: {
  draft: AnswerableDraft;
  onChange: (next: AnswerableDraft) => void;
  namePrefix: string;
  /** Sub-questions carry difficulty/marks/negative inline; the top
   *  level shows them in the shared meta grid instead. */
  withMeta?: boolean;
}) {
  const { t } = useApp();
  const set = (k: keyof AnswerableDraft, v: string) =>
    onChange({ ...draft, [k]: v });
  return (
    <>
      <div className="grid cols-2">
        <Field labelKey="admin.questionBodyBn">
          <textarea value={draft.body_bn} rows={3}
            onChange={(e) => set('body_bn', e.target.value)} />
        </Field>
        <Field labelKey="admin.questionBodyEn">
          <textarea value={draft.body_en} rows={3}
            onChange={(e) => set('body_en', e.target.value)} />
        </Field>
      </div>
      {draft.type === 'numeric'
        ? <NumericFields draft={draft} onChange={onChange} />
        : <OptionsEditor draft={draft} onChange={onChange} namePrefix={namePrefix} />}
      {withMeta && (
        <div className="grid cols-3 u-mt-3">
          <Field labelKey="adm.q.difficulty">
            <select value={draft.difficulty}
              onChange={(e) => set('difficulty', e.target.value)}>
              {['easy', 'medium', 'hard'].map((v) => (
                <option key={v} value={v}>{t(`status.${v}` as MessageKey)}</option>
              ))}
            </select>
          </Field>
          <Field labelKey="admin.marks">
            <input type="number" step="any" min="0" value={draft.marks}
              onChange={(e) => set('marks', e.target.value)} />
          </Field>
          <Field labelKey="admin.negativeMarks">
            <input type="number" step="any" min="0" value={draft.negative_marks}
              onChange={(e) => set('negative_marks', e.target.value)} />
          </Field>
        </div>
      )}
      <div className="grid cols-2">
        <Field labelKey="admin.explanationBn">
          <textarea value={draft.explanation_bn} rows={2}
            onChange={(e) => set('explanation_bn', e.target.value)} />
        </Field>
        <Field labelKey="admin.explanationEn">
          <textarea value={draft.explanation_en} rows={2}
            onChange={(e) => set('explanation_en', e.target.value)} />
        </Field>
      </div>
    </>
  );
}

export function QuestionEditor({ open, initial, onClose, onSaved }: {
  open: boolean; initial: Rec | null; onClose: () => void; onSaved: () => void;
}) {
  const { t, locale } = useApp();
  const { variant } = useConsole();
  const { run, busy } = useAction();
  const [cascade, setCascade] = useState<CascadeValue>(emptyCascade);
  const [draft, setDraft] = useState<QuestionDraft>(blankDraft);
  const [errors, setErrors] = useState<DraftError[]>([]);
  const [preview, setPreview] = useState(false);
  const dirtyRef = useRef(false);
  const subjectOptions = useOptions('subjects');
  const levelOptions = useOptions('levels');

  const applyRecord = (r: Rec) => {
    setCascade(cascadeFromQuestion(r, subjectOptions, levelOptions));
    setDraft(draftFromRecord(r));
    setErrors([]);
    setPreview(false);
  };

  useEffect(() => {
    if (!open) return;
    dirtyRef.current = false;
    applyRecord(initial ?? {});
    // List rows may omit nested children/numeric fields; the detail
    // payload is authoritative. Applied only while untouched.
    if (initial?.id) {
      let live = true;
      api<unknown>(`/admin/questions/${str(initial.id)}`)
        .then((data) => {
          if (live && !dirtyRef.current) {
            applyRecord(unwrapRecord(data, 'data', 'question'));
          }
        })
        .catch(() => undefined);
      return () => { live = false; };
    }
    return undefined;
    // Options may not have loaded yet; the fill-in effect below
    // re-derives track/level when they arrive.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [open, initial]);

  // Async options: fill only still-blank track/level (never overwrite
  // a user pick) while the subject is still the question's own.
  useEffect(() => {
    if (!open || !initial) return;
    const derived = cascadeFromQuestion(initial, subjectOptions, levelOptions);
    if (!derived.track_id && !derived.level_id) return;
    setCascade((cur) => (cur.subject_id !== derived.subject_id
      || (cur.track_id && cur.level_id)
      ? cur
      : {
        ...cur,
        track_id: cur.track_id || derived.track_id,
        level_id: cur.level_id || derived.level_id,
      }));
  }, [open, initial, subjectOptions, levelOptions]);

  if (!open) return null;

  const update = (next: QuestionDraft) => {
    dirtyRef.current = true;
    setDraft(next);
  };
  const set = (k: keyof QuestionDraft, v: string) =>
    update({ ...draft, [k]: v });
  const setChild = (i: number, child: AnswerableDraft) =>
    update({
      ...draft,
      children: draft.children.map((c, j) => (j === i ? child : c)),
    });
  const moveChild = (i: number, delta: number) => {
    const j = i + delta;
    if (j < 0 || j >= draft.children.length) return;
    const children = [...draft.children];
    [children[i], children[j]] = [children[j], children[i]];
    update({ ...draft, children });
  };

  const existingType = initial ? normalizeQuestionType(initial.type) : null;
  const existingChild = !!initial
    && initial.parent_id !== null && initial.parent_id !== undefined;
  const typeOptions: readonly QuestionType[] = existingType === 'passage'
    ? ['passage'] : existingChild ? CHILD_TYPES : QUESTION_TYPES;

  const save = async () => {
    const found = validateDraft(draft, cascade.subject_id);
    setErrors(found);
    if (found.length) return;
    const payload = draftToPayload(draft, cascade.subject_id, cascade.chapter_id);
    const ok = await run(() => initial?.id
      ? api(`/admin/questions/${str(initial.id)}`, { method: 'PUT', body: payload })
      : api('/admin/questions', { method: 'POST', body: payload }), 'common.savedOk');
    if (ok) { onClose(); onSaved(); }
  };

  const answerable: AnswerableDraft = {
    ...draft,
    type: draft.type === 'passage' ? 'single_choice' : draft.type,
  };
  const previewAnswerable = (d: AnswerableDraft, key: string) => (
    <div key={key} className="u-mb-4">
      <p className="question-text">
        <MathText text={pick(locale, d.body_bn, d.body_en)} />
      </p>
      {d.type === 'numeric' ? (
        <p className="u-small">
          {t('adm.q.numericAnswer')}: {d.numeric_answer}
          {d.numeric_unit ? ` ${d.numeric_unit}` : ''}
          {d.numeric_tolerance ? ` (±${d.numeric_tolerance})` : ''}
        </p>
      ) : (
        <div className="options-list">
          {d.options.map((o, i) => (
            <div key={i} className="option" aria-disabled="true">
              <MathText text={pick(locale, o.body_bn, o.body_en)} />
              {o.is_correct && (
                <Badge tone="success" icon="check">{t('adm.q.correct')}</Badge>
              )}
            </div>
          ))}
        </div>
      )}
      {pick(locale, d.explanation_bn, d.explanation_en) && (
        <p className="u-small">
          <strong>{t('result.explanation')}:</strong>{' '}
          <MathText text={pick(locale, d.explanation_bn, d.explanation_en)} />
        </p>
      )}
    </div>
  );

  return (
    <Modal open={open} onClose={onClose} wide
      titleKey={initial?.id ? 'admin.editItem' : 'admin.newItem'}>
      <form onSubmit={(e) => { e.preventDefault(); void save(); }}>
        <CascadePicker value={cascade}
          onChange={(v) => { dirtyRef.current = true; setCascade(v); }}
          requiredSubject />
        <div className="grid cols-2">
          <Field labelKey="admin.questionType">
            <select value={draft.type} disabled={typeOptions.length === 1}
              onChange={(e) => update(switchQuestionType(
                draft, e.target.value as QuestionType))}>
              {typeOptions.map((v) => (
                <option key={v} value={v}>{t(`status.${v}` as MessageKey)}</option>
              ))}
            </select>
          </Field>
          <p className="u-text-2 u-small">
            {t(`adm.q.typeHint.${draft.type}` as MessageKey)}
            {existingType === 'passage' && <> {t('adm.q.typeLockedPassage')}</>}
            {existingChild && <> {t('adm.q.typeLockedChild')}</>}
          </p>
        </div>

        {draft.type === 'passage' ? (
          <>
            <div className="grid cols-2">
              <Field labelKey="adm.q.passageTitleBn">
                <input value={draft.passage_title_bn}
                  onChange={(e) => set('passage_title_bn', e.target.value)} />
              </Field>
              <Field labelKey="adm.q.passageTitleEn">
                <input value={draft.passage_title_en}
                  onChange={(e) => set('passage_title_en', e.target.value)} />
              </Field>
              <Field labelKey="adm.q.passageTextBn">
                <textarea value={draft.passage_bn} rows={6}
                  onChange={(e) => set('passage_bn', e.target.value)} />
              </Field>
              <Field labelKey="adm.q.passageTextEn">
                <textarea value={draft.passage_en} rows={6}
                  onChange={(e) => set('passage_en', e.target.value)} />
              </Field>
              <Field labelKey="adm.q.passageIntroBn">
                <textarea value={draft.body_bn} rows={2}
                  onChange={(e) => set('body_bn', e.target.value)} />
              </Field>
              <Field labelKey="adm.q.passageIntroEn">
                <textarea value={draft.body_en} rows={2}
                  onChange={(e) => set('body_en', e.target.value)} />
              </Field>
            </div>
            <h3 className="ds-panel-title u-mb-4">
              {t('adm.q.subQuestions')}
              {' · '}
              {t('adm.q.childCount', {
                count: formatNumber(locale, draft.children.length),
              })}
              {' · '}
              {t('adm.q.totalMarks', {
                count: formatNumber(locale, draftTotalMarks(draft)),
              })}
            </h3>
            {draft.children.map((child, i) => (
              <section key={child.id ?? `new-${i}`} className="qeditor-child">
                <div className="qeditor-child-head">
                  <strong>
                    {t('adm.q.subQuestion', { n: formatNumber(locale, i + 1) })}
                  </strong>
                  <select aria-label={t('admin.questionType')} value={child.type}
                    onChange={(e) => setChild(i, switchAnswerableType(
                      child, e.target.value as ChildType))}>
                    {CHILD_TYPES.map((v) => (
                      <option key={v} value={v}>
                        {t(`status.${v}` as MessageKey)}
                      </option>
                    ))}
                  </select>
                  <span className="spacer u-grow" />
                  <Button variant="ghost" size="sm" icon="chevronUp"
                    aria-label={t('adm.q.moveUp')} disabled={i === 0}
                    onClick={() => moveChild(i, -1)} />
                  <Button variant="ghost" size="sm" icon="chevronDown"
                    aria-label={t('adm.q.moveDown')}
                    disabled={i === draft.children.length - 1}
                    onClick={() => moveChild(i, 1)} />
                  <Button variant="ghost" size="sm" icon="trash"
                    aria-label={t('adm.q.removeSubQuestion', {
                      n: formatNumber(locale, i + 1),
                    })}
                    disabled={draft.children.length <= 1}
                    onClick={() => update({
                      ...draft,
                      children: draft.children.filter((_, j) => j !== i),
                    })} />
                </div>
                <p className="u-text-2 u-small u-mb-4">
                  {t(`adm.q.typeHint.${child.type}` as MessageKey)}
                </p>
                <AnswerableFields draft={child} withMeta
                  namePrefix={`child-${i}`}
                  onChange={(next) => setChild(i, next)} />
              </section>
            ))}
            {draft.children.length < 50 && (
              <Button variant="secondary" size="sm" icon="plus"
                onClick={() => update({
                  ...draft, children: [...draft.children, blankAnswerable()],
                })}>
                {t('adm.q.addSubQuestion')}
              </Button>
            )}
          </>
        ) : (
          <AnswerableFields draft={answerable} namePrefix="question"
            onChange={(next) => update({ ...draft, ...next, type: draft.type })} />
        )}

        <div className="grid cols-3 u-mt-3">
          <Field labelKey="adm.q.difficulty">
            <select value={draft.difficulty}
              onChange={(e) => set('difficulty', e.target.value)}>
              {['easy', 'medium', 'hard'].map((v) => (
                <option key={v} value={v}>{t(`status.${v}` as MessageKey)}</option>
              ))}
            </select>
          </Field>
          <Field labelKey="admin.accessScope">
            <select value={draft.access_scope}
              onChange={(e) => set('access_scope', e.target.value)}>
              {['free', 'subscription'].map((v) => (
                <option key={v} value={v}>{t(`status.${v}` as MessageKey)}</option>
              ))}
            </select>
          </Field>
          <Field labelKey="adm.q.status">
            <select value={draft.status}
              onChange={(e) => set('status', e.target.value)}>
              {statusOptions(['draft', 'active', 'published', 'inactive', 'archived'])
                .map((o) => (
                  <option key={o.value} value={o.value}>
                    {o.labelKey ? t(o.labelKey) : o.label}
                  </option>
                ))}
            </select>
          </Field>
          {draft.type !== 'passage' && (
            <>
              <Field labelKey="admin.marks">
                <input type="number" step="any" min="0" value={draft.marks}
                  onChange={(e) => set('marks', e.target.value)} />
              </Field>
              <Field labelKey="admin.negativeMarks">
                <input type="number" step="any" min="0"
                  value={draft.negative_marks}
                  onChange={(e) => set('negative_marks', e.target.value)} />
              </Field>
            </>
          )}
          <Field labelKey="adm.q.source">
            <input value={draft.source}
              onChange={(e) => set('source', e.target.value)} />
          </Field>
          <Field labelKey="adm.q.tags">
            <input value={draft.tags}
              onChange={(e) => set('tags', e.target.value)} />
          </Field>
          <Field labelKey="adm.q.imageUrl">
            <input value={draft.image_url}
              onChange={(e) => set('image_url', e.target.value)} />
          </Field>
        </div>

        <div className="u-row u-mt-2 u-mb-4">
          <Switch checked={preview} onChange={setPreview}
            label={t('adm.studentPreview')} />
          <span>{t('adm.studentPreview')}</span>
        </div>
        {preview && (
          <div className="ds-panel u-mb-4">
            {draft.type === 'passage' ? (
              <>
                {pick(locale, draft.passage_title_bn, draft.passage_title_en) && (
                  <h3 className="passage-title">
                    <MathText text={pick(
                      locale, draft.passage_title_bn, draft.passage_title_en)} />
                  </h3>
                )}
                <p className="passage-text">
                  <MathText text={pick(locale, draft.passage_bn, draft.passage_en)} />
                </p>
                {pick(locale, draft.body_bn, draft.body_en) && (
                  <p className="passage-intro">
                    <MathText text={pick(locale, draft.body_bn, draft.body_en)} />
                  </p>
                )}
                {draft.children.map((child, i) =>
                  previewAnswerable(child, `preview-${i}`))}
              </>
            ) : previewAnswerable(answerable, 'preview')}
            {draft.image_url
              ? <img src={draft.image_url} alt={t('adm.preview')} /> : null}
          </div>
        )}

        {errors.length > 0 && (
          <div className="alert error qeditor-errors" role="alert">
            <div>
              <strong>{t('adm.q.err.title')}</strong>
              <ul>
                {errors.map((e, i) => (
                  <li key={i}>{t(e.key, e.params)}</li>
                ))}
              </ul>
            </div>
          </div>
        )}
        <div className="u-row u-mt-6">
          <Button variant={variant} type="submit" loading={busy} icon="check">
            {t('common.save')}
          </Button>
          <Button variant="secondary" onClick={onClose}>
            {t('common.cancel')}
          </Button>
        </div>
      </form>
    </Modal>
  );
}

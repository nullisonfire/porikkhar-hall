// Receipt preview/download for a payment record, shared by the student
// order detail and the admin payment review. Renders an image thumbnail
// (linking to the full file), a PDF download, or — when the API sent an
// attachment id but no URL — the plain "attached" badge.
import { useApp } from '../context/AppContext';
import { resolveReceipt } from '../lib/receipt';
import type { Rec } from '../lib/adapters';
import { Badge } from './ui';
import { Icon } from './icons';

export function ReceiptPreview({ payment }: { payment: Rec }) {
  const { t } = useApp();
  const r = resolveReceipt(payment);
  if (!r.hasReceipt) return null;
  if (!r.url) {
    return (
      <Badge tone="success" icon="receipt">
        {t('receipt.attached')}{r.name ? ` · ${r.name}` : ''}
      </Badge>
    );
  }
  if (r.isImage) {
    return (
      <span className="u-stack-2">
        <a href={r.url} target="_blank" rel="noreferrer" aria-label={t('receipt.view')}>
          <img src={r.url} alt={r.name || t('receipt.view')} loading="lazy"
            style={{
              display: 'block', maxWidth: 'min(220px, 100%)', maxHeight: 220,
              width: 'auto', height: 'auto', borderRadius: 8,
              border: '1px solid var(--border)',
            }} />
        </a>
        <span className="u-row">
          <a href={r.url} target="_blank" rel="noreferrer" className="btn secondary small">
            <Icon name="eye" size={15} />{t('receipt.view')}
          </a>
          <a href={r.url} target="_blank" rel="noreferrer" download={r.name || undefined}
            className="btn ghost small">
            <Icon name="download" size={15} />{t('receipt.download')}
          </a>
          {r.name && <span className="u-meta u-break-anywhere">{r.name}</span>}
        </span>
      </span>
    );
  }
  // PDF (or unknown type): icon + filename + download, never an <img>.
  return (
    <span className="u-row">
      <Badge tone="success" icon="receipt">
        <span className="u-break-anywhere u-min-w-0">
          {r.name || (r.isPdf ? t('receipt.pdf') : t('receipt.attached'))}
        </span>
      </Badge>
      <a href={r.url} target="_blank" rel="noreferrer" download={r.name || undefined}
        className="btn secondary small">
        <Icon name="download" size={15} />{t('receipt.download')}
      </a>
    </span>
  );
}

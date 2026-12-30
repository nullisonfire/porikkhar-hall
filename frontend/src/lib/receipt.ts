// Payment-receipt helpers: (1) resolve a receipt URL/name/type from the
// many shapes payment records arrive in, (2) a tiny upload state machine
// so a form can never submit a previous file's attachment id while a
// replacement is still uploading (or after it failed).
import { str } from './adapters';
import type { Rec } from './adapters';

export interface ReceiptInfo {
  /** Download/preview URL, '' when the API sent none. */
  url: string;
  name: string;
  contentType: string;
  isPdf: boolean;
  isImage: boolean;
  /** True when a receipt exists at all (url or an attachment id). */
  hasReceipt: boolean;
}

const asRec = (v: unknown): Rec =>
  (v && typeof v === 'object' && !Array.isArray(v)) ? v as Rec : {};

/** First non-empty string among the candidates. */
const firstStr = (...vals: unknown[]): string => {
  for (const v of vals) { const s = str(v).trim(); if (s) return s; }
  return '';
};

const looksPdf = (contentType: string, name: string, url: string): boolean =>
  contentType.toLowerCase().includes('pdf')
  || /\.pdf$/i.test(name.trim())
  || /\.pdf$/i.test(url.split(/[?#]/)[0]);

const looksImage = (contentType: string, name: string, url: string): boolean =>
  contentType.toLowerCase().startsWith('image/')
  || /\.(jpe?g|png|webp|gif|avif)$/i.test(name.trim())
  || /\.(jpe?g|png|webp|gif|avif)$/i.test(url.split(/[?#]/)[0]);

/**
 * Normalise a payment record's receipt. Backend variants seen/planned:
 * `receipt: {url|download_url|signed_url, original_name, content_type}`,
 * `attachment: {...same}`, flat `receipt_url` / `attachment_url`, and
 * id-only `attachment_id` / `receipt_attachment_id` / `receipt.id`.
 */
export function resolveReceipt(payment: Rec): ReceiptInfo {
  const receipt = asRec(payment.receipt);
  const attachment = asRec(payment.attachment);
  const url = firstStr(
    receipt.url, receipt.download_url, receipt.signed_url,
    payment.receipt_url, payment.receipt_download_url,
    attachment.url, attachment.download_url, attachment.signed_url,
    payment.attachment_url,
  );
  const name = firstStr(
    receipt.original_name, receipt.name, receipt.filename, receipt.file_name,
    attachment.original_name, attachment.name, attachment.filename,
    payment.receipt_name,
  );
  const contentType = firstStr(
    receipt.content_type, receipt.mime_type, receipt.type,
    attachment.content_type, attachment.mime_type, attachment.type,
    payment.receipt_content_type,
  );
  const isPdf = looksPdf(contentType, name, url);
  return {
    url, name, contentType, isPdf,
    isImage: !isPdf && looksImage(contentType, name, url),
    hasReceipt: !!url
      || !!(payment.attachment_id ?? payment.receipt_attachment_id
        ?? receipt.id ?? attachment.id),
  };
}

// --- Upload state machine ---------------------------------------------------
// Selecting a file moves to `uploading` and drops any previously uploaded
// id immediately; only a completion for that exact File object may move
// to `ready`, so a slow earlier upload can never overwrite a newer pick.

export type ReceiptUploadState<F, U> =
  | { status: 'idle' }
  | { status: 'uploading'; file: F; previewUrl: string }
  | { status: 'ready'; file: F; previewUrl: string; uploaded: U }
  | { status: 'error'; file: F; previewUrl: string; error: unknown };

export const receiptIdle = <F, U>(): ReceiptUploadState<F, U> => ({ status: 'idle' });

/** New pick (or retry of the same File): previous uploaded id is gone. */
export function receiptStart<F, U>(file: F, previewUrl: string): ReceiptUploadState<F, U> {
  return { status: 'uploading', file, previewUrl };
}

export function receiptSucceeded<F, U>(
  state: ReceiptUploadState<F, U>, file: F, uploaded: U,
): ReceiptUploadState<F, U> {
  if (state.status === 'idle' || state.file !== file) return state; // stale completion
  return { status: 'ready', file, previewUrl: state.previewUrl, uploaded };
}

export function receiptFailed<F, U>(
  state: ReceiptUploadState<F, U>, file: F, error: unknown,
): ReceiptUploadState<F, U> {
  if (state.status === 'idle' || state.file !== file) return state;
  return { status: 'error', file, previewUrl: state.previewUrl, error };
}

/** Attachment id safe to submit: only the ready (verified) upload's. */
export function receiptSubmitId<F, U extends { id: number }>(
  state: ReceiptUploadState<F, U>,
): number | undefined {
  return state.status === 'ready' ? state.uploaded.id : undefined;
}

/** Submit must wait while uploading, and after a failure the user must
 *  retry or remove — never silently submit without the intended file. */
export function receiptBlocksSubmit<F, U>(state: ReceiptUploadState<F, U>): boolean {
  return state.status === 'uploading' || state.status === 'error';
}

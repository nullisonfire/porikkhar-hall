// Receipt URL resolution across API variants + upload state machine:
// reselecting clears the old id, stale completions are ignored, and
// submit is blocked while uploading / after a failure.
import { describe, expect, it } from 'vitest';
import {
  receiptBlocksSubmit, receiptFailed, receiptIdle, receiptStart,
  receiptSubmitId, receiptSucceeded, resolveReceipt,
} from './receipt';
import type { ReceiptUploadState } from './receipt';

describe('resolveReceipt', () => {
  it('reads receipt.url with name/type (image)', () => {
    const r = resolveReceipt({
      attachment_id: 13,
      receipt: { id: 13, url: 'https://cdn.example.com/r/13.jpg?sig=x',
        original_name: 'bkash.jpg', content_type: 'image/jpeg' },
    });
    expect(r).toMatchObject({ url: 'https://cdn.example.com/r/13.jpg?sig=x',
      name: 'bkash.jpg', isImage: true, isPdf: false, hasReceipt: true });
  });
  it('reads flat receipt_url / attachment_url variants', () => {
    expect(resolveReceipt({ receipt_url: 'https://x/a.png' }).url).toBe('https://x/a.png');
    expect(resolveReceipt({ attachment_url: 'https://x/b.webp' }).isImage).toBe(true);
    expect(resolveReceipt({ attachment: { download_url: 'https://x/c.jpg' } }).url)
      .toBe('https://x/c.jpg');
  });
  it('detects PDF by type, name, or URL path (query ignored)', () => {
    expect(resolveReceipt({ receipt: { url: 'https://x/r', content_type: 'application/pdf' } }).isPdf).toBe(true);
    expect(resolveReceipt({ receipt_url: 'https://x/slip.PDF?sig=1' }).isPdf).toBe(true);
    expect(resolveReceipt({ receipt: { url: 'https://x/r?f=a.pdf' } }).isPdf).toBe(false);
  });
  it('id-only receipt has no url but still counts as attached', () => {
    const r = resolveReceipt({ receipt_attachment_id: 12 });
    expect(r.url).toBe(''); expect(r.hasReceipt).toBe(true);
    expect(resolveReceipt({}).hasReceipt).toBe(false);
  });
});

describe('receipt upload state machine', () => {
  type S = ReceiptUploadState<string, { id: number }>;
  const ready12: S = receiptSucceeded(receiptStart('fileA', 'blob:a'), 'fileA', { id: 12 });

  it('ready state exposes its verified id and does not block submit', () => {
    expect(receiptSubmitId(ready12)).toBe(12);
    expect(receiptBlocksSubmit(ready12)).toBe(false);
    expect(receiptSubmitId(receiptIdle<string, { id: number }>())).toBeUndefined();
  });
  it('selecting a new file immediately clears the old id and blocks submit', () => {
    const uploading: S = receiptStart('fileB', 'blob:b');
    expect(receiptSubmitId(uploading)).toBeUndefined(); // never stale 12
    expect(receiptBlocksSubmit(uploading)).toBe(true);
    const ready13 = receiptSucceeded(uploading, 'fileB', { id: 13 });
    expect(receiptSubmitId(ready13)).toBe(13);
  });
  it('a stale completion for an earlier file cannot overwrite the new pick', () => {
    const uploading: S = receiptStart('fileB', 'blob:b');
    expect(receiptSucceeded(uploading, 'fileA', { id: 12 })).toBe(uploading);
    expect(receiptFailed(uploading, 'fileA', new Error('x'))).toBe(uploading);
  });
  it('failure blocks submit until retry succeeds or the file is removed', () => {
    const failed = receiptFailed(receiptStart<string, { id: number }>('fileB', 'blob:b'),
      'fileB', new Error('net'));
    expect(receiptBlocksSubmit(failed)).toBe(true);
    expect(receiptSubmitId(failed)).toBeUndefined();
    const retried = receiptSucceeded(receiptStart<string, { id: number }>('fileB', 'blob:b'), 'fileB', { id: 13 });
    expect(receiptBlocksSubmit(retried)).toBe(false);
    expect(receiptSubmitId(retried)).toBe(13);
  });
});

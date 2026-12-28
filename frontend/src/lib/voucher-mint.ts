// Voucher minting bounds, mirroring the backend X-1 policy
// (VoucherService::assertMintAllowed): minting a voucher is minting
// money/access, so non-root admins must set finite usage caps —
// max_redemptions 1–1000 and per_user_limit 1–10 — and a batch is at
// most 50 codes with count × per-code cap ≤ 1000 in total. Root is
// exempt (unlimited scholarship vouchers stay possible; the batch
// endpoint itself still caps count at 200). The server re-checks
// everything and also requires step-up password confirmation; this
// validation only gives the admin a localised message before submit.
import type { MessageKey } from '../i18n/messages';

export const VOUCHER_MINT_LIMITS = {
  // Y-2 mirror: non-root percent discounts cap at 99 exactly (99.01–100
  // would leave a sub-taka epsilon total); root may mint 100% (free).
  maxPercent: 99,
  maxRedemptions: 1000,
  perUserLimit: 10,
  batchCount: 50,
  rootBatchCount: 200,
} as const;

/** Integer cap value, or null when absent/blank, or NaN when malformed. */
function capValue(v: unknown): number | null {
  if (v === null || v === undefined || v === '') return null;
  const n = Number(v);
  return Number.isInteger(n) ? n : Number.NaN;
}

/**
 * Validate a voucher create/batch payload. Returns the i18n key of the
 * first problem (bn/en via the catalogue), or null when mintable.
 */
export function validateVoucherMint(
  payload: Record<string, unknown>,
  opts: { isRoot: boolean; batch: boolean },
): MessageKey | null {
  const { isRoot, batch } = opts;
  const maxRedemptions = capValue(payload.max_redemptions);
  const perUserLimit = capValue(payload.per_user_limit);

  if (!isRoot && (maxRedemptions === null || perUserLimit === null)) {
    return 'adm.voucher.errCapsRequired';
  }
  if (maxRedemptions !== null
    && (Number.isNaN(maxRedemptions) || maxRedemptions < 1
      || (!isRoot && maxRedemptions > VOUCHER_MINT_LIMITS.maxRedemptions))) {
    return isRoot ? 'adm.voucher.errCapsInvalid' : 'adm.voucher.errMaxRedemptions';
  }
  if (perUserLimit !== null
    && (Number.isNaN(perUserLimit) || perUserLimit < 1
      || (!isRoot && perUserLimit > VOUCHER_MINT_LIMITS.perUserLimit))) {
    return isRoot ? 'adm.voucher.errCapsInvalid' : 'adm.voucher.errPerUserLimit';
  }

  // Percent cap applies only to percent discounts — a fixed discount
  // above 99 BDT stays allowed (bounded server-side by min order).
  if (!isRoot && payload.discount_type === 'percent'
    && payload.discount_value !== null && payload.discount_value !== undefined
    && payload.discount_value !== ''
    && Number(payload.discount_value) > VOUCHER_MINT_LIMITS.maxPercent) {
    return 'adm.voucher.errPercentCap';
  }

  if (batch) {
    const count = capValue(payload.count);
    const countMax = isRoot
      ? VOUCHER_MINT_LIMITS.rootBatchCount : VOUCHER_MINT_LIMITS.batchCount;
    if (count === null || Number.isNaN(count) || count < 1 || count > countMax) {
      return isRoot ? 'adm.voucher.errBatchCountRoot' : 'adm.voucher.errBatchCount';
    }
    // Per-code caps default to 1 server-side when omitted (root only —
    // non-root caps are required above), so the total is count × cap.
    if (!isRoot && count * (maxRedemptions ?? 1) > VOUCHER_MINT_LIMITS.maxRedemptions) {
      return 'adm.voucher.errBatchTotal';
    }
  }
  return null;
}

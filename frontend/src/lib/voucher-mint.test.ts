import { describe, expect, it } from 'vitest';
import { validateVoucherMint } from './voucher-mint';

const single = { isRoot: false, batch: false };
const batch = { isRoot: false, batch: true };
const rootSingle = { isRoot: true, batch: false };
const rootBatch = { isRoot: true, batch: true };

describe('validateVoucherMint (non-root caps are mandatory)', () => {
  it('requires both caps on create', () => {
    expect(validateVoucherMint({}, single)).toBe('adm.voucher.errCapsRequired');
    expect(validateVoucherMint({ max_redemptions: 10 }, single))
      .toBe('adm.voucher.errCapsRequired');
    expect(validateVoucherMint({ per_user_limit: 1 }, single))
      .toBe('adm.voucher.errCapsRequired');
    expect(validateVoucherMint({ max_redemptions: null, per_user_limit: 1 }, single))
      .toBe('adm.voucher.errCapsRequired');
    expect(validateVoucherMint({ max_redemptions: '', per_user_limit: 1 }, single))
      .toBe('adm.voucher.errCapsRequired');
  });

  it('bounds max_redemptions to 1–1000 integers', () => {
    for (const bad of [0, -1, 1001, 1.5, 'x']) {
      expect(validateVoucherMint(
        { max_redemptions: bad, per_user_limit: 1 }, single,
      )).toBe('adm.voucher.errMaxRedemptions');
    }
    expect(validateVoucherMint({ max_redemptions: 1, per_user_limit: 1 }, single)).toBeNull();
    expect(validateVoucherMint({ max_redemptions: 1000, per_user_limit: 10 }, single)).toBeNull();
  });

  it('bounds per_user_limit to 1–10 integers', () => {
    for (const bad of [0, 11, 2.5]) {
      expect(validateVoucherMint(
        { max_redemptions: 10, per_user_limit: bad }, single,
      )).toBe('adm.voucher.errPerUserLimit');
    }
  });

  it('caps a non-root batch at 50 codes', () => {
    const caps = { max_redemptions: 1, per_user_limit: 1 };
    expect(validateVoucherMint({ ...caps, count: 50 }, batch)).toBeNull();
    expect(validateVoucherMint({ ...caps, count: 51 }, batch))
      .toBe('adm.voucher.errBatchCount');
    expect(validateVoucherMint({ ...caps, count: 0 }, batch))
      .toBe('adm.voucher.errBatchCount');
    expect(validateVoucherMint({ ...caps }, batch)).toBe('adm.voucher.errBatchCount');
    expect(validateVoucherMint({ count: 10 }, batch)).toBe('adm.voucher.errCapsRequired');
  });

  it('bounds count × per-code cap to 1000 in a batch', () => {
    expect(validateVoucherMint(
      { count: 50, max_redemptions: 20, per_user_limit: 1 }, batch,
    )).toBeNull();
    expect(validateVoucherMint(
      { count: 50, max_redemptions: 21, per_user_limit: 1 }, batch,
    )).toBe('adm.voucher.errBatchTotal');
  });
});

describe('validateVoucherMint (root is exempt)', () => {
  it('allows unlimited / oversized caps for root', () => {
    expect(validateVoucherMint({}, rootSingle)).toBeNull();
    expect(validateVoucherMint(
      { max_redemptions: null, per_user_limit: null }, rootSingle,
    )).toBeNull();
    expect(validateVoucherMint(
      { max_redemptions: 100000, per_user_limit: 100 }, rootSingle,
    )).toBeNull();
  });

  it('still rejects malformed root caps', () => {
    expect(validateVoucherMint({ max_redemptions: 0 }, rootSingle))
      .toBe('adm.voucher.errCapsInvalid');
    expect(validateVoucherMint({ per_user_limit: 1.5 }, rootSingle))
      .toBe('adm.voucher.errCapsInvalid');
  });

  it('allows root batches up to the endpoint cap of 200', () => {
    expect(validateVoucherMint({ count: 200 }, rootBatch)).toBeNull();
    expect(validateVoucherMint({ count: 201 }, rootBatch))
      .toBe('adm.voucher.errBatchCountRoot');
    expect(validateVoucherMint(
      { count: 200, max_redemptions: 1000, per_user_limit: 10 }, rootBatch,
    )).toBeNull();
  });
});

describe('validateVoucherMint (non-root percent cap 99, Y-2 mirror)', () => {
  const caps = { max_redemptions: 10, per_user_limit: 1 };
  it('allows percent up to and including 99', () => {
    expect(validateVoucherMint(
      { ...caps, discount_type: 'percent', discount_value: 99 }, single,
    )).toBeNull();
    expect(validateVoucherMint(
      { ...caps, discount_type: 'percent', discount_value: 50 }, single,
    )).toBeNull();
  });
  it('rejects percent above 99, including the 99.01 epsilon', () => {
    for (const bad of [99.01, 99.99, 100]) {
      expect(validateVoucherMint(
        { ...caps, discount_type: 'percent', discount_value: bad }, single,
      )).toBe('adm.voucher.errPercentCap');
      expect(validateVoucherMint(
        { ...caps, count: 5, discount_type: 'percent', discount_value: bad }, batch,
      )).toBe('adm.voucher.errPercentCap');
    }
  });
  it('does not cap fixed discounts above 99 BDT', () => {
    expect(validateVoucherMint(
      { ...caps, discount_type: 'fixed', discount_value: 500 }, single,
    )).toBeNull();
  });
  it('lets root mint 100 percent', () => {
    expect(validateVoucherMint(
      { discount_type: 'percent', discount_value: 100 }, rootSingle,
    )).toBeNull();
  });
});

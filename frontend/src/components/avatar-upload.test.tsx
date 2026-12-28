// Avatar display + upload error mapping: image when avatar_url present,
// initials fallback otherwise; CORS (TypeError) vs HTTP rejection.
import { describe, expect, it } from 'vitest';
import { renderToStaticMarkup } from 'react-dom/server';
import { Avatar } from './ui';
import { uploadPutError } from '../pages/student-shared';

describe('Avatar', () => {
  it('renders image when src given', () => {
    const html = renderToStaticMarkup(
      <Avatar name="Test User" size={40} src="https://cdn.example.com/avatar/1/a.jpg" />);
    expect(html).toContain('<img');
    expect(html).toContain('https://cdn.example.com/avatar/1/a.jpg');
  });
  it('falls back to initials without src', () => {
    const html = renderToStaticMarkup(<Avatar name="Test User" size={40} src={null} />);
    expect(html).not.toContain('<img');
    expect(html).toContain('TU');
  });
});

describe('uploadPutError', () => {
  it('TypeError (CORS/network block) maps to upload_cors', () => {
    const e = uploadPutError(new TypeError('Failed to fetch'));
    expect(e.code).toBe('upload_cors');
    expect(e.messageKey).toBe('stu.uploadCors');
  });
  it('other errors map to generic upload failure', () => {
    expect(uploadPutError(new Error('x')).code).toBe('upload_failed');
  });
});

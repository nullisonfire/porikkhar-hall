// SVG chart primitives (no chart library). Import from lazy pages only so
// they stay out of the initial bundle. All take an ariaLabel (i18n string
// from the caller) and render role="img"; values also shown as text nearby.
import { useId } from 'react';

const clamp = (v: number) => Math.max(0, Math.min(100, v));

/** Progress / accuracy ring with centred label. value = percent 0..100. */
export function ProgressRing({ value, size = 128, stroke = 8, label, sublabel, ariaLabel, tone }: {
  value: number; size?: number; stroke?: number; label: string;
  sublabel?: string; ariaLabel: string; tone?: 'accent' | 'success' | 'warning' | 'danger';
}) {
  const r = (size - stroke) / 2;
  const c = 2 * Math.PI * r;
  const color = tone === 'success' ? 'var(--success)' : tone === 'warning'
    ? 'var(--warning)' : tone === 'danger' ? 'var(--danger)' : 'var(--accent)';
  return (
    <div className="ring" role="img" aria-label={ariaLabel}
      style={{
        width: `min(${size}px, 40vw)`, maxWidth: '100%',
        aspectRatio: '1 / 1', height: 'auto',
      }}>
      <svg width="100%" height="100%" viewBox={`0 0 ${size} ${size}`} aria-hidden="true"
        style={{ display: 'block', maxWidth: '100%', height: 'auto' }}>
        <circle cx={size / 2} cy={size / 2} r={r} fill="none"
          stroke="var(--surface-3)" strokeWidth={stroke} />
        <circle cx={size / 2} cy={size / 2} r={r} fill="none" stroke={color}
          strokeWidth={stroke} strokeLinecap="round"
          strokeDasharray={c} strokeDashoffset={c * (1 - clamp(value) / 100)}
          transform={`rotate(-90 ${size / 2} ${size / 2})`} className="ring-arc" />
      </svg>
      <div className="ring-label" aria-hidden="true">
        <strong>{label}</strong>
        {sublabel && <span>{sublabel}</span>}
      </div>
    </div>
  );
}

/** Smooth-ish line/area chart for a numeric series (e.g. accuracy trend). */
export function LineChart({ points, ariaLabel, height = 160, format }: {
  points: { label: string; value: number }[]; ariaLabel: string;
  height?: number; format?: (v: number) => string;
}) {
  const gid = useId().replace(/:/g, '');
  if (points.length === 0) return null;
  const W = 640; const H = height; const pad = 28;
  const max = Math.max(100, ...points.map((p) => p.value));
  const x = (i: number) => pad + (i * (W - pad * 2)) / Math.max(1, points.length - 1);
  const y = (v: number) => H - 24 - (clamp((v / max) * 100) / 100) * (H - 48);
  const line = points.map((p, i) => `${i === 0 ? 'M' : 'L'}${x(i).toFixed(1)},${y(p.value).toFixed(1)}`).join(' ');
  const area = `${line} L${x(points.length - 1)},${H - 24} L${x(0)},${H - 24} Z`;
  const fmt = format ?? ((v: number) => `${Math.round(v)}%`);
  return (
    <figure className="chart" style={{ minWidth: 0, maxWidth: '100%' }}>
      <span className="visually-hidden">{ariaLabel}</span>
      <svg viewBox={`0 0 ${W} ${H}`} preserveAspectRatio="none" aria-hidden="true"
        style={{
          width: '100%', maxWidth: '100%', display: 'block',
          height: `clamp(96px, ${height}px, 42dvh)`,
        }}>
        <defs>
          <linearGradient id={gid} x1="0" y1="0" x2="0" y2="1">
            <stop offset="0%" stopColor="var(--accent)" stopOpacity="0.10" />
            <stop offset="100%" stopColor="var(--accent)" stopOpacity="0" />
          </linearGradient>
        </defs>
        {[0.25, 0.5, 0.75, 1].map((f) => (
          <line key={f} x1={pad} x2={W - pad} y1={y(max * f)} y2={y(max * f)}
            stroke="var(--border)" strokeDasharray="3 5" strokeWidth="1" />
        ))}
        <path d={area} fill={`url(#${gid})`} />
        <path d={line} fill="none" stroke="var(--accent)" strokeWidth="2"
          strokeLinejoin="round" strokeLinecap="round" vectorEffect="non-scaling-stroke" />
        {points.map((p, i) => (
          <circle key={i} cx={x(i)} cy={y(p.value)} r="3.5" fill="var(--surface)"
            stroke="var(--accent)" strokeWidth="2" />
        ))}
      </svg>
      <figcaption className="chart-axis">
        <span className="chart-axis-label" title={points[0].label}>{points[0].label}</span>
        <span className="chart-peak">{fmt(Math.max(...points.map((p) => p.value)))}</span>
        <span className="chart-axis-label" title={points[points.length - 1].label}>
          {points[points.length - 1].label}
        </span>
      </figcaption>
    </figure>
  );
}

/** Horizontal subject/chapter bars with tone by value (weak = warning/danger). */
export function BarChart({ rows, ariaLabel, format }: {
  rows: { label: string; value: number; hint?: string }[]; ariaLabel: string;
  format?: (v: number) => string;
}) {
  const fmt = format ?? ((v: number) => `${Math.round(v)}%`);
  return (
    <div className="bars" role="list" aria-label={ariaLabel}>
      {rows.map((row, i) => (
        <div className="bar-row" role="listitem" key={`${row.label}-${i}`}>
          <span className="bar-label" title={row.hint ? `${row.label} · ${row.hint}` : row.label}>
            {row.label}{row.hint ? ` · ${row.hint}` : ''}
          </span>
          <span className="bar-track" aria-hidden="true">
            <span className={`bar-fill${row.value < 40 ? ' danger' : row.value < 65 ? ' warning' : ''}`}
              style={{ transform: `scaleX(${clamp(row.value) / 100})` }} />
          </span>
          <strong className="bar-value">{fmt(row.value)}</strong>
        </div>
      ))}
    </div>
  );
}

/** Tiny inline trend sparkline for stat cards / history rows. */
export function Sparkline({ values, ariaLabel, width = 120, height = 36 }: {
  values: number[]; ariaLabel: string; width?: number; height?: number;
}) {
  if (values.length < 2) return null;
  const max = Math.max(...values, 1); const min = Math.min(...values, 0);
  const x = (i: number) => 2 + (i * (width - 4)) / (values.length - 1);
  const y = (v: number) => height - 3 - ((v - min) / Math.max(1, max - min)) * (height - 6);
  const d = values.map((v, i) => `${i === 0 ? 'M' : 'L'}${x(i).toFixed(1)},${y(v).toFixed(1)}`).join(' ');
  return (
    <svg className="sparkline" width={width} height={height} role="img" aria-label={ariaLabel}
      viewBox={`0 0 ${width} ${height}`} preserveAspectRatio="none"
      style={{ width: '100%', maxWidth: '100%', height, display: 'block' }}>
      <path d={d} fill="none" stroke="var(--accent)" strokeWidth="2"
        strokeLinejoin="round" strokeLinecap="round" vectorEffect="non-scaling-stroke" />
      <circle cx={x(values.length - 1)} cy={y(values[values.length - 1])} r="3" fill="var(--accent)" />
    </svg>
  );
}

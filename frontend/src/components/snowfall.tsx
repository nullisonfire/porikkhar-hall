// Snowfall overlay (root toggle in /site appearance). Canvas, fixed,
// pointer-events:none, aria-hidden. Light on low-end phones: flake cap
// by viewport/density/memory, devicePixelRatio capped at 1.5, pauses
// when the tab is hidden, and never renders under prefers-reduced-motion
// or Save-Data.
import { useEffect, useRef } from 'react';
import { useApp } from '../context/AppContext';
import { snowfallFlakeCount } from '../lib/appearance';

interface Flake {
  x: number; y: number; r: number; speed: number; drift: number; phase: number;
}

export function Snowfall() {
  const { site } = useApp();
  const canvasRef = useRef<HTMLCanvasElement | null>(null);
  const enabled = site.loaded && site.appearance.snowfallEnabled;
  const density = site.appearance.snowfallDensity;

  useEffect(() => {
    if (!enabled) return undefined;
    const canvas = canvasRef.current;
    if (!canvas) return undefined;
    const ctx = canvas.getContext('2d');
    if (!ctx) return undefined;

    const nav = navigator as Navigator & {
      deviceMemory?: number; connection?: { saveData?: boolean };
    };
    const reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches
      || document.documentElement.dataset.motion === 'reduced';

    let flakes: Flake[] = [];
    let raf = 0;
    let running = true;
    let last = performance.now();

    const resize = () => {
      const dpr = Math.min(1.5, window.devicePixelRatio || 1);
      const w = window.innerWidth;
      const h = window.innerHeight;
      canvas.width = Math.round(w * dpr);
      canvas.height = Math.round(h * dpr);
      canvas.style.width = `${w}px`;
      canvas.style.height = `${h}px`;
      ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
      const count = snowfallFlakeCount({
        width: w, height: h, density,
        reducedMotion: reduced,
        saveData: nav.connection?.saveData === true,
        deviceMemory: nav.deviceMemory,
      });
      flakes = Array.from({ length: count }, () => ({
        x: Math.random() * w,
        y: Math.random() * h,
        r: 1 + Math.random() * 2.2,
        speed: 18 + Math.random() * 42, // px per second
        drift: 6 + Math.random() * 18,
        phase: Math.random() * Math.PI * 2,
      }));
    };

    const frame = (now: number) => {
      if (!running) return;
      const dt = Math.min(0.05, (now - last) / 1000);
      last = now;
      const w = window.innerWidth;
      const h = window.innerHeight;
      ctx.clearRect(0, 0, w, h);
      const dark = document.documentElement.dataset.theme === 'dark';
      ctx.fillStyle = dark ? 'rgba(255,255,255,0.85)' : 'rgba(120,140,180,0.55)';
      ctx.beginPath();
      for (const f of flakes) {
        f.y += f.speed * dt;
        f.phase += dt * 0.9;
        f.x += Math.sin(f.phase) * f.drift * dt;
        if (f.y > h + 4) { f.y = -4; f.x = Math.random() * w; }
        if (f.x > w + 4) f.x = -4;
        if (f.x < -4) f.x = w + 4;
        ctx.moveTo(f.x + f.r, f.y);
        ctx.arc(f.x, f.y, f.r, 0, Math.PI * 2);
      }
      ctx.fill();
      raf = requestAnimationFrame(frame);
    };

    const onVisibility = () => {
      if (document.hidden) {
        running = false;
        cancelAnimationFrame(raf);
      } else if (!running && flakes.length > 0) {
        running = true;
        last = performance.now();
        raf = requestAnimationFrame(frame);
      }
    };

    resize();
    if (flakes.length === 0) return undefined;
    raf = requestAnimationFrame(frame);
    window.addEventListener('resize', resize);
    document.addEventListener('visibilitychange', onVisibility);
    return () => {
      running = false;
      cancelAnimationFrame(raf);
      window.removeEventListener('resize', resize);
      document.removeEventListener('visibilitychange', onVisibility);
    };
  }, [enabled, density]);

  if (!enabled) return null;
  return <canvas ref={canvasRef} className="snowfall-canvas" aria-hidden="true" />;
}

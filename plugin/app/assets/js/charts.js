// Tiny dependency-free canvas charts.

function cssVar(name, fallback) {
  const v = getComputedStyle(document.documentElement).getPropertyValue(name).trim();
  return v || fallback;
}

export class LineChart {
  constructor(canvas, opts = {}) {
    this.canvas = canvas;
    this.ctx = canvas.getContext('2d');
    this.series = (opts.series || [{ key: 'v', color: '#5b93ff' }]).map((s) => ({
      fill: true,
      width: 2,
      ...s,
    }));
    this.points = Math.max(10, opts.points || 70);
    this.fixedMax = opts.max ?? null;
    this.min = opts.min ?? 0;
    this.data = [];
    this.dpr = Math.min(2, window.devicePixelRatio || 1);
    this.pad = opts.pad ?? 6;
    this._ro = new ResizeObserver(() => this.draw());
    this._ro.observe(canvas);
    this._onTheme = () => this.refreshColors();
    window.addEventListener('tn:theme', this._onTheme);
    this.draw();
  }

  refreshColors() {
    this.grid = cssVar('--border', 'rgba(120,140,170,.18)');
    this.draw();
  }

  push(values) {
    this.data.push({ ...values });
    if (this.data.length > this.points) this.data.shift();
    this.draw();
  }

  setData(rows) {
    this.data = rows.slice(-this.points);
    this.draw();
  }

  destroy() {
    this._ro.disconnect();
    window.removeEventListener('tn:theme', this._onTheme);
  }

  draw() {
    const rect = this.canvas.getBoundingClientRect();
    const w = Math.max(10, Math.round(rect.width));
    const h = Math.max(10, Math.round(rect.height));
    if (this.canvas.width !== w * this.dpr || this.canvas.height !== h * this.dpr) {
      this.canvas.width = w * this.dpr;
      this.canvas.height = h * this.dpr;
    }
    const ctx = this.ctx;
    ctx.setTransform(this.dpr, 0, 0, this.dpr, 0, 0);
    ctx.clearRect(0, 0, w, h);
    const pad = this.pad;
    const innerW = w - pad * 2;
    const innerH = h - pad * 2;
    const data = this.data;
    if (data.length < 2) {
      ctx.strokeStyle = cssVar('--border', '#24324a');
      ctx.lineWidth = 1;
      ctx.setLineDash([3, 4]);
      ctx.beginPath();
      ctx.moveTo(pad, h - pad);
      ctx.lineTo(w - pad, h - pad);
      ctx.stroke();
      ctx.setLineDash([]);
      return;
    }
    let max = this.fixedMax;
    if (max === null) {
      max = 0;
      for (const row of data) {
        for (const s of this.series) max = Math.max(max, Number(row[s.key]) || 0);
      }
      max = max <= 0 ? 1 : max * 1.18;
    }
    const min = this.min;
    const span = Math.max(1e-6, max - min);
    // Stretch the available samples across the full width while the buffer fills;
    // once it is full this becomes a normal scrolling window.
    const stepX = innerW / Math.max(1, data.length - 1);
    const offset = 0;

    // grid
    ctx.strokeStyle = cssVar('--border', 'rgba(120,140,170,.16)');
    ctx.lineWidth = 1;
    for (let i = 1; i <= 2; i++) {
      const y = pad + (innerH * i) / 3;
      ctx.beginPath();
      ctx.moveTo(pad, y);
      ctx.lineTo(w - pad, y);
      ctx.stroke();
    }

    this.series.forEach((s, idx) => {
      const pts = data.map((row, i) => {
        const val = Math.max(min, Math.min(max, Number(row[s.key]) || 0));
        return [pad + (offset + i) * stepX, pad + innerH - ((val - min) / span) * innerH];
      });
      if (!pts.length) return;
      if (s.fill) {
        const grad = ctx.createLinearGradient(0, pad, 0, h - pad);
        grad.addColorStop(0, this.alpha(s.color, 0.28));
        grad.addColorStop(1, this.alpha(s.color, 0.01));
        ctx.beginPath();
        ctx.moveTo(pts[0][0], h - pad);
        pts.forEach(([x, y]) => ctx.lineTo(x, y));
        ctx.lineTo(pts[pts.length - 1][0], h - pad);
        ctx.closePath();
        ctx.fillStyle = grad;
        ctx.fill();
      }
      ctx.beginPath();
      pts.forEach(([x, y], i) => { if (i === 0) ctx.moveTo(x, y); else ctx.lineTo(x, y); });
      ctx.strokeStyle = s.color;
      ctx.lineWidth = s.width || 2;
      ctx.lineJoin = 'round';
      ctx.lineCap = 'round';
      ctx.stroke();
      if (idx === 0) {
        const [lx, ly] = pts[pts.length - 1];
        ctx.beginPath();
        ctx.arc(lx, ly, 2.6, 0, Math.PI * 2);
        ctx.fillStyle = s.color;
        ctx.fill();
      }
    });
  }

  alpha(color, a) {
    if (color.startsWith('#')) {
      const hex = color.slice(1);
      const n = hex.length === 3 ? hex.split('').map((c) => c + c).join('') : hex;
      const r = parseInt(n.slice(0, 2), 16);
      const g = parseInt(n.slice(2, 4), 16);
      const b = parseInt(n.slice(4, 6), 16);
      return `rgba(${r},${g},${b},${a})`;
    }
    return color;
  }
}

export function seriesColors() {
  return {
    primary: '#5b93ff',
    green: '#34d399',
    cyan: '#38bdf8',
    pink: '#f472b6',
    amber: '#fbbf24',
    purple: '#a78bfa',
  };
}

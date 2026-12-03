/**
 * assets/js/charts.js
 * Minimal, dependency-free chart rendering on <canvas>. Written by hand
 * because Chart.js (or any CDN library) can't load on an offline/LAN-only
 * XAMPP host - see README. Covers exactly what the executive dashboard
 * needs: a donut/pie and a grouped bar chart, each with an HTML legend
 * (crisper and easier to style than drawing legend text on canvas).
 *
 * Usage:
 *   drawDonutChart(canvasEl, [{label, value, color}], { donut: true, legendEl })
 *   drawGroupedBarChart(canvasEl, categories, [{name, color, values}], { legendEl })
 */

function _setupCanvasDPR(canvas) {
  const dpr = window.devicePixelRatio || 1;
  const rect = canvas.getBoundingClientRect();
  canvas.width = rect.width * dpr;
  canvas.height = rect.height * dpr;
  const ctx = canvas.getContext('2d');
  ctx.scale(dpr, dpr);
  return { ctx, width: rect.width, height: rect.height };
}

function _formatCompact(n) {
  n = Number(n) || 0;
  if (Math.abs(n) >= 1000000) return (n / 1000000).toFixed(1) + 'M';
  if (Math.abs(n) >= 1000) return (n / 1000).toFixed(1) + 'K';
  return n.toFixed(0);
}

function drawDonutChart(canvas, data, opts = {}) {
  const { ctx, width, height } = _setupCanvasDPR(canvas);
  ctx.clearRect(0, 0, width, height);

  const total = data.reduce((s, d) => s + d.value, 0);
  const cx = width / 2, cy = height / 2;
  const radius = Math.min(width, height) / 2 - 10;
  const innerRadius = opts.donut === false ? 0 : radius * 0.6;

  if (total === 0) {
    ctx.fillStyle = '#94a3b8';
    ctx.font = '13px -apple-system, sans-serif';
    ctx.textAlign = 'center';
    ctx.fillText('No data yet', cx, cy);
    if (opts.legendEl) opts.legendEl.innerHTML = '';
    return;
  }

  let startAngle = -Math.PI / 2;
  data.forEach(d => {
    const sliceAngle = (d.value / total) * Math.PI * 2;
    ctx.beginPath();
    ctx.moveTo(cx, cy);
    ctx.arc(cx, cy, radius, startAngle, startAngle + sliceAngle);
    ctx.closePath();
    ctx.fillStyle = d.color;
    ctx.fill();
    startAngle += sliceAngle;
  });

  if (innerRadius > 0) {
    ctx.beginPath();
    ctx.arc(cx, cy, innerRadius, 0, Math.PI * 2);
    ctx.fillStyle = '#ffffff';
    ctx.fill();
    ctx.fillStyle = '#1e293b';
    ctx.font = 'bold 18px -apple-system, sans-serif';
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
    ctx.fillText(_formatCompact(total), cx, cy - 8);
    ctx.font = '11px -apple-system, sans-serif';
    ctx.fillStyle = '#64748b';
    ctx.fillText('total', cx, cy + 12);
  }

  if (opts.legendEl) {
    opts.legendEl.innerHTML = data.map(d => `
      <div class="flex items-center gap-2 text-sm mb-1">
        <span style="display:inline-block; width:10px; height:10px; border-radius:3px; background:${d.color};"></span>
        <span>${d.label}</span>
        <span class="text-faint" style="margin-left:auto;">${d.value} (${total > 0 ? Math.round(d.value / total * 100) : 0}%)</span>
      </div>
    `).join('');
  }
}

function drawGroupedBarChart(canvas, categories, series, opts = {}) {
  const { ctx, width, height } = _setupCanvasDPR(canvas);
  ctx.clearRect(0, 0, width, height);

  const paddingLeft = 56, paddingBottom = 32, paddingTop = 16, paddingRight = 12;
  const chartWidth = width - paddingLeft - paddingRight;
  const chartHeight = height - paddingTop - paddingBottom;

  const maxValue = Math.max(1, ...series.flatMap(s => s.values));
  const niceMax = maxValue <= 0 ? 1 : Math.pow(10, Math.ceil(Math.log10(maxValue))) * (maxValue / Math.pow(10, Math.ceil(Math.log10(maxValue))) > 0.5 ? 1 : 0.5);

  // Gridlines + y-axis labels
  ctx.strokeStyle = '#f1f5f9';
  ctx.fillStyle = '#94a3b8';
  ctx.font = '10px -apple-system, sans-serif';
  ctx.textAlign = 'right';
  const ySteps = 4;
  for (let i = 0; i <= ySteps; i++) {
    const y = paddingTop + chartHeight - (chartHeight * i / ySteps);
    ctx.beginPath();
    ctx.moveTo(paddingLeft, y);
    ctx.lineTo(width - paddingRight, y);
    ctx.stroke();
    ctx.fillText(_formatCompact(niceMax * i / ySteps), paddingLeft - 8, y + 3);
  }

  const groupWidth = chartWidth / categories.length;
  const barGap = 4;
  const barWidth = (groupWidth - barGap * (series.length + 1)) / series.length;

  categories.forEach((cat, catIndex) => {
    const groupX = paddingLeft + catIndex * groupWidth;
    series.forEach((s, seriesIndex) => {
      const value = s.values[catIndex] || 0;
      const barHeight = (value / niceMax) * chartHeight;
      const x = groupX + barGap + seriesIndex * (barWidth + barGap);
      const y = paddingTop + chartHeight - barHeight;
      ctx.fillStyle = s.color;
      ctx.fillRect(x, y, barWidth, barHeight);
    });

    ctx.fillStyle = '#64748b';
    ctx.font = '10px -apple-system, sans-serif';
    ctx.textAlign = 'center';
    ctx.fillText(cat, groupX + groupWidth / 2, height - paddingBottom + 14);
  });

  // Axis line
  ctx.strokeStyle = '#e2e8f0';
  ctx.beginPath();
  ctx.moveTo(paddingLeft, paddingTop + chartHeight);
  ctx.lineTo(width - paddingRight, paddingTop + chartHeight);
  ctx.stroke();

  if (opts.legendEl) {
    opts.legendEl.innerHTML = series.map(s => `
      <span class="flex items-center gap-1 text-xs" style="display:inline-flex; margin-right:16px;">
        <span style="display:inline-block; width:10px; height:10px; border-radius:3px; background:${s.color};"></span>
        ${s.name}
      </span>
    `).join('');
  }
}

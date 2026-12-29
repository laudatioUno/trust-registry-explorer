/*
 * Saisonales Gimmick (Neujahr): Klick auf den Chip startet ein kurzes Feuerwerk,
 * um Mitternacht (data-target, Epoch-ms) wechselt der Chip auf den Neujahrsgruss
 * und das Feuerwerk startet von selbst. Bei "reduzierter Bewegung" gibt es keine
 * Animation. Keine externen Ressourcen.
 */
(function () {
    'use strict';

    var chip = document.querySelector('.season-chip');
    if (!chip) { return; }
    var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    var running = false;

    function fireworks() {
        if (reduce || running) { return; }
        running = true;
        var canvas = document.createElement('canvas');
        canvas.className = 'season-fireworks';
        canvas.setAttribute('aria-hidden', 'true');
        document.body.appendChild(canvas);
        var ctx = canvas.getContext('2d');
        var dpr = window.devicePixelRatio || 1;
        var w = window.innerWidth, h = window.innerHeight;
        canvas.width = w * dpr; canvas.height = h * dpr;
        ctx.scale(dpr, dpr);
        var colors = ['#0F6B72', '#4FB8AE', '#D9A62B', '#E8B93E', '#6FD3C9', '#F2C94C'];
        var parts = [];
        var start = performance.now(), last = start, nextBurst = 0, bursts = 0;

        function burst() {
            var cx = w * (0.15 + Math.random() * 0.7), cy = h * (0.12 + Math.random() * 0.4);
            var color = colors[Math.floor(Math.random() * colors.length)];
            for (var i = 0; i < 60; i++) {
                var a = Math.random() * Math.PI * 2, v = 60 + Math.random() * 180;
                parts.push({ x: cx, y: cy, vx: Math.cos(a) * v, vy: Math.sin(a) * v, life: 1, color: color });
            }
        }

        function frame(now) {
            var dt = Math.min(0.05, (now - last) / 1000);
            last = now;
            if (bursts < 6 && now - start >= nextBurst) {
                burst(); bursts++; nextBurst += 450 + Math.random() * 350;
            }
            ctx.clearRect(0, 0, w, h);
            for (var i = parts.length - 1; i >= 0; i--) {
                var p = parts[i];
                p.vy += 120 * dt; p.vx *= 0.985; p.vy *= 0.985;
                p.x += p.vx * dt; p.y += p.vy * dt; p.life -= dt * 0.55;
                if (p.life <= 0) { parts.splice(i, 1); continue; }
                ctx.globalAlpha = Math.max(0, p.life);
                ctx.fillStyle = p.color;
                ctx.beginPath(); ctx.arc(p.x, p.y, 2.4, 0, Math.PI * 2); ctx.fill();
            }
            ctx.globalAlpha = 1;
            if (bursts < 6 || parts.length) {
                requestAnimationFrame(frame);
            } else {
                canvas.remove(); running = false;
            }
        }
        requestAnimationFrame(frame);
    }

    chip.addEventListener('click', fireworks);

    var target = parseInt(chip.getAttribute('data-target') || '0', 10);
    var wait = target - Date.now();
    if (chip.getAttribute('data-phase') === 'before' && wait > 0 && wait < 3 * 86400000) {
        window.setTimeout(function () {
            var text = chip.querySelector('.season-chip-text');
            if (text) { text.textContent = chip.getAttribute('data-happy') || ''; }
            chip.setAttribute('data-phase', 'after');
            fireworks();
        }, wait);
    }
})();

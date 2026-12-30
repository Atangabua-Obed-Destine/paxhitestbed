/*
 * The season's greeting: the sky, the tree of lights, the fireworks, the
 * confetti and the countdown (markup: partials/festive/scene.blade.php).
 *
 * It draws only while it is on the screen and the tab is in front, at most 30
 * times a second, and everything it draws is worked out here: no pictures, no
 * library, nothing to download but this file. For someone who asked their
 * device for less motion it draws one still picture and throws no confetti.
 */
(function () {
    'use strict';

    if (window.festive) { return; }

    var calm = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
    var LIGHTS = ['#ffd873', '#fff3d0', '#ff5d50', '#58aaff', '#5fdc97', '#ffd873'];
    var PAPER = ['#f3c55b', '#c8352f', '#2f9e64', '#3d8fe0', '#ffffff', '#8fb5f0'];
    var glows = {};

    function rnd(a, b) { return a + Math.random() * (b - a); }

    /** A soft point of light, painted once for each colour and then only copied. */
    function glow(colour) {
        if (glows[colour]) { return glows[colour]; }
        var c = document.createElement('canvas'), x = c.getContext('2d'), g;
        c.width = c.height = 64;
        g = x.createRadialGradient(32, 32, 0, 32, 32, 32);
        g.addColorStop(0, '#fff');
        g.addColorStop(.14, colour);
        g.addColorStop(.4, colour + '55');
        g.addColorStop(1, colour + '00');
        x.fillStyle = g;
        x.fillRect(0, 0, 64, 64);
        return (glows[colour] = c);
    }

    function Scene(root) {
        this.root = root;
        this.canvas = root.querySelector('.fx__sky');
        this.spot = root.querySelector('.fx__tree');
        this.pen = this.canvas.getContext('2d');
        this.party = root.classList.contains('is-newyear');
        this.seen = true;
        this.t = 6;                 // the tree is already lit when the page comes
        this.last = 0;
        this.sparks = [];
        this.next = 1;
        this.measure();
    }

    Scene.prototype.measure = function () {
        var box = this.root.getBoundingClientRect(), tree = this.spot.getBoundingClientRect(), i;
        if (!box.width || !box.height) { this.w = 0; return; }
        if (this.w === box.width && this.h === box.height) { return; }
        var ratio = Math.min(window.devicePixelRatio || 1, 1.5);
        this.w = box.width; this.h = box.height;
        this.canvas.width = Math.round(this.w * ratio);
        this.canvas.height = Math.round(this.h * ratio);
        this.pen.setTransform(ratio, 0, 0, ratio, 0, 0);

        var high = tree.height, wide = Math.min(tree.width, high * .78);
        this.tree = {
            x: tree.left - box.left + tree.width / 2, top: tree.top - box.top + high * .1,
            h: high * .76, r: wide * .46, foot: tree.top - box.top + high, k: Math.max(.5, Math.min(1.5, high / 330)),
        };

        this.stars = [];
        for (i = 0; i < Math.min(110, this.w * this.h / 5200); i++) {
            this.stars.push({ x: rnd(0, this.w), y: rnd(0, this.h * .8), s: rnd(.5, 1.5), p: rnd(0, 6.3) });
        }
        this.flecks = [];
        for (i = 0; i < Math.min(60, this.w * this.h / 9000); i++) {
            this.flecks.push({ x: rnd(0, this.w), y: rnd(0, this.h), s: rnd(1, 2.8), v: rnd(9, 26), p: rnd(0, 6.3), gold: Math.random() < .35 });
        }
        this.needles = [];
        for (i = 0; i < 620 * Math.min(1, this.tree.k); i++) {
            var at = Math.sqrt(Math.random());
            this.needles.push({ t: at, a: rnd(0, 6.283), in: rnd(.45, 1), c: ['#2a8a5a', '#1b6b46', '#37a56d', '#145639'][i % 4], l: rnd(4, 10) });
        }
        this.bulbs = [];
        var n = Math.round(150 * Math.min(1.2, .45 + this.tree.k * .6));
        for (i = 0; i < n; i++) {
            var u = Math.pow((i + .5) / n, .62);   // evenly spaced along a string that widens as it goes down
            this.bulbs.push({ t: u, a: u * 6.283 * 6.5, c: LIGHTS[i % LIGHTS.length], p: i * 1.7 });
        }
    };

    /** How far the branches reach at this height: a fir stands in tiers. */
    function reach(t) { return t * (.7 + .3 * ((t * 5) % 1)) + .02; }

    Scene.prototype.dot = function (colour, x, y, size, alpha) {
        this.pen.globalAlpha = alpha < 0 ? 0 : alpha > 1 ? 1 : alpha;
        this.pen.drawImage(glow(colour), x - size / 2, y - size / 2, size, size);
    };

    Scene.prototype.drawTree = function () {
        var pen = this.pen, T = this.tree, turn = this.t * .45, k = T.k, i, b, x, y, d, r;

        // The foot: a warm pool of light, the trunk, and what lies under the tree.
        pen.globalCompositeOperation = 'lighter';
        pen.globalAlpha = .5;
        pen.drawImage(glow('#c8952a'), T.x - T.r * 1.7, T.top + T.h - T.r * .32, T.r * 3.4, T.r * .85);
        pen.globalCompositeOperation = 'source-over';
        pen.globalAlpha = 1;
        pen.fillStyle = '#4a2f1b';
        pen.fillRect(T.x - 6 * k, T.top + T.h - 8 * k, 12 * k, 30 * k);

        for (i = 0; i < this.needles.length; i++) {
            b = this.needles[i];
            r = reach(b.t) * T.r * b.in;
            d = Math.sin(b.a + turn);
            x = T.x + Math.cos(b.a + turn) * r;
            y = T.top + b.t * T.h + d * r * .16;
            pen.globalAlpha = .55 + .45 * (d + 1) / 2;
            pen.strokeStyle = b.c;
            pen.lineWidth = 1.5 * k;
            pen.beginPath();
            pen.moveTo(x, y);
            pen.lineTo(x + Math.cos(b.a + turn) * b.l * k, y + b.l * .62 * k);
            pen.stroke();
        }

        this.gift(T.x - T.r * .62, 30 * k, 22 * k, '#c8352f', '#ffe3a1');
        this.gift(T.x + T.r * .34, 36 * k, 26 * k, '#2f6fb8', '#ffe3a1');
        this.gift(T.x - T.r * .12, 24 * k, 16 * k, '#f3c55b', '#c8352f');

        pen.globalCompositeOperation = 'lighter';
        for (i = 0; i < this.bulbs.length; i++) {
            b = this.bulbs[i];
            r = reach(b.t) * T.r * 1.04;
            d = Math.sin(b.a + turn);
            x = T.x + Math.cos(b.a + turn) * r;
            y = T.top + b.t * T.h + d * r * .16;
            this.dot(b.c, x, y, (d > 0 ? 17 : 11) * k, (d > 0 ? .95 : .35) * (.62 + .38 * Math.sin(this.t * 2.6 + b.p)));
        }

        // The star.
        var beat = 1 + .1 * Math.sin(this.t * 2.2), s = 25 * k * beat;
        this.dot('#ffd873', T.x, T.top - 6 * k, 120 * k * beat, .75);
        pen.globalAlpha = 1;
        pen.fillStyle = '#fff6d8';
        pen.beginPath();
        for (i = 0; i < 16; i++) {
            r = i % 2 ? s * .15 : (i % 4 ? s * .42 : (i === 8 ? s * 1.45 : s));
            d = i * Math.PI / 8 - Math.PI / 2;
            pen[i ? 'lineTo' : 'moveTo'](T.x + Math.cos(d) * r, T.top - 6 * k + Math.sin(d) * r);
        }
        pen.fill();
        pen.globalCompositeOperation = 'source-over';
    };

    Scene.prototype.gift = function (x, w, h, box, tie) {
        var pen = this.pen, y = Math.min(this.tree.top + this.tree.h + 26 * this.tree.k, this.h - 5) - h;
        pen.globalAlpha = 1;
        pen.fillStyle = box; pen.fillRect(x, y, w, h);
        pen.fillStyle = 'rgba(255,255,255,.16)'; pen.fillRect(x - 1, y, w + 2, h * .24);
        pen.fillStyle = tie; pen.fillRect(x + w * .42, y, w * .16, h);
        pen.strokeStyle = tie; pen.lineWidth = Math.max(1.2, w * .07);
        pen.beginPath(); pen.ellipse(x + w * .36, y - h * .1, w * .16, h * .13, .5, 0, 6.3); pen.stroke();
        pen.beginPath(); pen.ellipse(x + w * .64, y - h * .1, w * .16, h * .13, -.5, 0, 6.3); pen.stroke();
    };

    Scene.prototype.firework = function () {
        var x = rnd(this.w * .12, this.w * .94), y = rnd(this.h * .08, this.h * .42), c = LIGHTS[Math.floor(rnd(0, 5))];
        var n = Math.round(rnd(26, 44)), v = rnd(60, 110) * Math.min(1.3, this.h / 260), i, a;
        for (i = 0; i < n; i++) {
            a = i / n * 6.283;
            this.sparks.push({ x: x, y: y, vx: Math.cos(a) * v * rnd(.75, 1), vy: Math.sin(a) * v * rnd(.75, 1), life: 1, c: i % 5 ? c : '#fff3d0' });
        }
    };

    Scene.prototype.draw = function (dt) {
        var pen = this.pen, i, o;
        this.t += dt;
        pen.clearRect(0, 0, this.w, this.h);

        pen.fillStyle = '#fff';
        for (i = 0; i < this.stars.length; i++) {
            o = this.stars[i];
            pen.globalAlpha = .35 + .35 * Math.sin(this.t * 1.4 + o.p);
            pen.fillRect(o.x, o.y, o.s, o.s);
        }

        this.drawTree();

        for (i = 0; i < this.flecks.length; i++) {
            o = this.flecks[i];
            o.y += o.v * dt;
            if (o.y > this.h + 6) { o.y = -6; o.x = rnd(0, this.w); }
            var x = o.x + Math.sin(this.t * .8 + o.p) * 9;
            if (o.gold) {
                this.dot('#ffd873', x, o.y, o.s * 4.4, .6 + .4 * Math.sin(this.t * 4 + o.p));
            } else {
                pen.globalAlpha = .62; pen.fillStyle = '#fff';
                pen.beginPath(); pen.arc(x, o.y, o.s * .7, 0, 6.3); pen.fill();
            }
        }

        if (this.party) {
            this.next -= dt;
            if (this.next < 0) { this.firework(); this.next = rnd(1.1, 2.6); }
            pen.globalCompositeOperation = 'lighter';
            for (i = this.sparks.length - 1; i >= 0; i--) {
                o = this.sparks[i];
                o.life -= dt * .62;
                if (o.life <= 0) { this.sparks.splice(i, 1); continue; }
                o.vx *= 1 - 1.5 * dt; o.vy = o.vy * (1 - 1.5 * dt) + 26 * dt;
                o.x += o.vx * dt; o.y += o.vy * dt;
                this.dot(o.c, o.x, o.y, 9 * o.life + 3, o.life);
            }
            pen.globalCompositeOperation = 'source-over';
        }
        pen.globalAlpha = 1;
    };

    // ── Confetti: small squares over the whole window, gone after a few seconds ──

    var sheet = null, bits = [];

    function confetti(from, many) {
        if (calm) { return; }
        var box = from.getBoundingClientRect(), x = box.left + box.width / 2, y = box.top + box.height * .55, i, a, v;
        if (!sheet) {
            sheet = document.createElement('canvas');
            sheet.className = 'fx-confetti';
            sheet.setAttribute('aria-hidden', 'true');
            sheet.width = innerWidth; sheet.height = innerHeight;
            document.body.appendChild(sheet);
        }
        for (i = 0; i < many; i++) {
            a = rnd(-2.75, -.4); v = rnd(260, 780);
            bits.push({ x: x, y: y, vx: Math.cos(a) * v, vy: Math.sin(a) * v, s: rnd(5, 10), r: rnd(0, 6.3), q: rnd(-7, 7), c: PAPER[i % PAPER.length], life: rnd(2.2, 3.6) });
        }
        wake();
    }

    function drawConfetti(dt) {
        var pen = sheet.getContext('2d'), i, b;
        pen.clearRect(0, 0, sheet.width, sheet.height);
        for (i = bits.length - 1; i >= 0; i--) {
            b = bits[i];
            b.life -= dt;
            if (b.life <= 0 || b.y > sheet.height + 20) { bits.splice(i, 1); continue; }
            b.vx *= 1 - 1.3 * dt; b.vy = b.vy * (1 - 1.3 * dt) + 620 * dt;
            b.x += b.vx * dt; b.y += b.vy * dt; b.r += b.q * dt;
            pen.save();
            pen.translate(b.x, b.y); pen.rotate(b.r); pen.scale(1, Math.cos(b.r * 1.7));
            pen.globalAlpha = Math.min(1, b.life * 1.6); pen.fillStyle = b.c;
            pen.fillRect(-b.s / 2, -b.s / 2, b.s, b.s);
            pen.restore();
        }
        if (!bits.length) { sheet.remove(); sheet = null; }
    }

    // ── One clock for everything that moves ──

    var scenes = [], running = false, before = 0;

    function busy() {
        return !document.hidden && (bits.length || (!calm && scenes.some(function (s) { return s.seen && s.w; })));
    }

    function tick(now) {
        if (!busy()) { running = false; return; }
        requestAnimationFrame(tick);
        if (now - before < 30) { return; }
        var dt = Math.min(.08, (now - before) / 1000);
        before = now;
        scenes.forEach(function (s) { if (s.seen && s.w && !calm) { s.draw(dt); } });
        if (sheet) { drawConfetti(dt); }
    }

    function wake() {
        if (!running && busy()) { running = true; before = performance.now(); requestAnimationFrame(tick); }
    }

    // ── The countdown, by the school's clock and not the phone's ──

    function countdown(root, scene) {
        var el = root.querySelector('[data-fx-count]'), out = el && el.querySelector('b');
        if (!el) { return; }
        var ahead = Date.now() - Number(root.getAttribute('data-now')), end = Number(root.getAttribute('data-midnight'));
        if (Math.abs(ahead) < 60000) { ahead = 0; }      // only the page's own travel time
        function two(n) { return (n < 10 ? '0' : '') + n; }
        function say() {
            var left = Math.floor((end - (Date.now() - ahead)) / 1000);
            if (left <= 0) {
                clearInterval(timer);
                el.textContent = 'Happy New Year!';
                scene.party = true;
                confetti(root, 160);
                return;
            }
            var d = Math.floor(left / 86400), h = Math.floor(left / 3600) % 24, m = Math.floor(left / 60) % 60;
            out.textContent = (d ? d + (d === 1 ? ' day ' : ' days ') : '') + two(h) + ':' + two(m) + ':' + two(left % 60);
        }
        var timer = setInterval(say, 1000);
        el.hidden = false;
        say();
    }

    function start(root) {
        var scene = new Scene(root), tree = root.querySelector('[data-fx-tree]'), shut = root.querySelector('[data-fx-close]');
        scenes.push(scene);
        if (scene.w) { scene.draw(0); }
        countdown(root, scene);

        tree.addEventListener('click', function () { confetti(tree, 90); });
        if (shut) {
            shut.addEventListener('click', function () {
                root.hidden = true;
                scene.seen = false;
                try { localStorage.setItem(root.getAttribute('data-key'), '1'); } catch (e) { /* it only comes back */ }
            });
        }
        if (window.ResizeObserver) {
            new ResizeObserver(function () { scene.measure(); if (scene.w) { scene.draw(0); wake(); } }).observe(root);
        }
        if (window.IntersectionObserver) {
            new IntersectionObserver(function (seen) { scene.seen = seen[seen.length - 1].isIntersecting && !root.hidden; wake(); }).observe(root);
        }
        if (document.fonts && document.fonts.ready) { document.fonts.ready.then(function () { scene.measure(); }); }

        // One burst for each visit, once the wish has landed.
        try {
            var key = root.getAttribute('data-key') + '-seen' + (root.classList.contains('fx--note') ? '-note' : '');
            if (!root.hidden && !sessionStorage.getItem(key)) {
                sessionStorage.setItem(key, '1');
                setTimeout(function () { if (scene.seen && !root.hidden) { confetti(tree, 110); } }, 1300);
            }
        } catch (e) { /* no store: no burst */ }
    }

    window.festive = { confetti: confetti };

    Array.prototype.forEach.call(document.querySelectorAll('[data-fx]'), start);
    document.addEventListener('visibilitychange', wake);
    window.addEventListener('resize', function () { if (sheet) { sheet.width = innerWidth; sheet.height = innerHeight; } });
    wake();
})();

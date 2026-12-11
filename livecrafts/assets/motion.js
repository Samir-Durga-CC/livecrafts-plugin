/*! Livecrafts motion (see motion.css). No dependencies; Lenis only when smooth scrolling is switched on. */
(function () {
	"use strict";
	var d = document, cfg = window.lcMotionConfig || {};
	if (window.lcMotion) return;
	window.lcMotion = { version: 1 };
	var reduce = !!(window.matchMedia && matchMedia("(prefers-reduced-motion: reduce)").matches);
	var all = function (s, c) { return Array.prototype.slice.call((c || d).querySelectorAll(s)); };

	// Split text into words (each in a mask). Screen readers read the original text.
	all(".lc-split-text").forEach(function (el) {
		if (el.getAttribute("data-lc-split")) return;
		el.setAttribute("data-lc-split", "1");
		var i = 0;
		if (/^(H[1-6]|P|A|LI|SPAN|BLOCKQUOTE|FIGCAPTION)$/.test(el.tagName) && !el.getAttribute("aria-label")) el.setAttribute("aria-label", el.textContent.replace(/\s+/g, " ").trim());
		(function walk(n) {
			Array.prototype.slice.call(n.childNodes).forEach(function (c) {
				if (c.nodeType === 3) {
					var f = d.createDocumentFragment();
					c.textContent.split(/(\s+)/).forEach(function (p) {
						if (!p) return;
						if (/^\s+$/.test(p)) { f.appendChild(d.createTextNode(p)); return; }
						var w = d.createElement("span"), s = d.createElement("span");
						w.className = "lc-w"; w.setAttribute("aria-hidden", "true");
						s.textContent = p; s.style.setProperty("--lc-i", i++);
						w.appendChild(s); f.appendChild(w);
					});
					c.parentNode.replaceChild(f, c);
				} else if (c.nodeType === 1 && !/^(SCRIPT|STYLE|BR|SVG|IMG)$/i.test(c.tagName)) walk(c);
			});
		})(el);
	});

	all(".lc-stagger").forEach(function (el) {
		Array.prototype.forEach.call(el.children, function (c, i) { c.style.setProperty("--lc-i", i); });
	});

	// Marquee: the row twice in one track, so the loop has no seam.
	all(".lc-marquee").forEach(function (el) {
		if (el.querySelector(".lc-marquee-track")) return;
		var t = d.createElement("div");
		t.className = "lc-marquee-track";
		while (el.firstChild) t.appendChild(el.firstChild);
		Array.prototype.slice.call(t.childNodes).forEach(function (c) {
			var k = c.cloneNode(true);
			if (k.nodeType === 1) { k.setAttribute("aria-hidden", "true"); all("a,button,input", k).forEach(function (x) { x.setAttribute("tabindex", "-1"); }); }
			t.appendChild(k);
		});
		var s = parseFloat(el.getAttribute("data-lc-speed"));
		if (s > 0) el.style.setProperty("--lc-marquee-dur", s + "s");
		el.appendChild(t);
	});

	function count(el) {
		var original = el.getAttribute("data-lc-text") || el.textContent;
		el.setAttribute("data-lc-text", original);
		var m = original.match(/\d[\d,]*(\.\d+)?/);
		if (!m || reduce) return;
		var target = parseFloat(m[0].replace(/,/g, "")), dec = (m[1] || "").length - (m[1] ? 1 : 0), commas = m[0].indexOf(",") > -1;
		var dur = parseFloat(el.getAttribute("data-lc-duration")) || 1600, t0 = 0;
		function fmt(v) {
			var s = v.toFixed(dec);
			return commas ? Number(s).toLocaleString("en-US", { minimumFractionDigits: dec, maximumFractionDigits: dec }) : s;
		}
		function step(ts) {
			if (!t0) t0 = ts;
			var p = Math.min(1, (ts - t0) / dur), e = 1 - Math.pow(1 - p, 3);
			el.textContent = original.replace(m[0], fmt(target * e));
			if (p < 1) requestAnimationFrame(step); else el.textContent = original;
		}
		requestAnimationFrame(step);
	}

	// Reveal once, when the element comes into view.
	var targets = all(".lc-reveal,.lc-stagger,.lc-split-text,.lc-image-reveal,.lc-counter");
	targets.forEach(function (el) {
		var v = parseFloat(el.getAttribute("data-lc-delay"));
		if (v) el.style.setProperty("--lc-delay", v + "s");
	});
	var show = function (el) { el.classList.add("lc-in"); if (el.classList.contains("lc-counter")) count(el); };
	if (reduce || !("IntersectionObserver" in window)) targets.forEach(show);
	else {
		var io = new IntersectionObserver(function (es) {
			es.forEach(function (e) { if (e.isIntersecting) { show(e.target); io.unobserve(e.target); } });
		}, { rootMargin: "0px 0px -10% 0px", threshold: 0.01 });
		targets.forEach(function (el) { io.observe(el); });
	}

	// Scroll-linked: parallax (where CSS cannot), scrub and pin progress in --lc-p.
	if (!reduce) {
		var cssParallax = !!(window.CSS && CSS.supports && CSS.supports("animation-timeline: view()"));
		var px = cssParallax ? [] : all(".lc-parallax");
		var scrub = all(".lc-scrub,.lc-scrub-scale,.lc-scrub-x,.lc-scrub-fade,.lc-pin");
		all(".lc-parallax[data-lc-speed]").forEach(function (el) { el.style.setProperty("--lc-speed", parseFloat(el.getAttribute("data-lc-speed")) || 0.2); });
		var measure = function () {
			all(".lc-pin").forEach(function (el) {
				var tr = el.querySelector(".lc-pin-x");
				if (tr) el.style.setProperty("--lc-track", Math.max(0, tr.scrollWidth - el.clientWidth) + "px");
			});
		};
		var ticking = false;
		var frame = function () {
			ticking = false;
			var vh = window.innerHeight;
			px.forEach(function (el) {
				var r = el.getBoundingClientRect();
				if (r.bottom < -300 || r.top > vh + 300) return;
				var sp = parseFloat(el.getAttribute("data-lc-speed")) || 0.2, c = (r.top + r.height / 2 - vh / 2) / vh;
				el.style.setProperty("--lc-y", (-c * sp * 120).toFixed(1) + "px");
			});
			scrub.forEach(function (el) {
				var r = el.getBoundingClientRect();
				if (r.bottom < -vh || r.top > vh * 2) return;
				var p = el.classList.contains("lc-pin") ? -r.top / Math.max(1, r.height - vh) : (vh - r.top) / (vh + r.height);
				p = Math.max(0, Math.min(1, p));
				el.style.setProperty("--lc-p", p.toFixed(4));
				// the track inside a pin reads --lc-p from its pin; --lc-track is set on the pin too
			});
		};
		if (px.length || scrub.length) {
			var onScroll = function () { if (!ticking) { ticking = true; requestAnimationFrame(frame); } };
			addEventListener("scroll", onScroll, { passive: true });
			addEventListener("resize", function () { measure(); onScroll(); });
			addEventListener("load", function () { measure(); onScroll(); });
			measure(); frame();
		}
		if (cfg.smooth && typeof window.Lenis === "function") {
			var lenis = new window.Lenis({ lerp: 0.1, smoothWheel: true });
			window.lcMotion.lenis = lenis;
			(function raf(t) { lenis.raf(t); requestAnimationFrame(raf); })(0);
		}
	}
})();

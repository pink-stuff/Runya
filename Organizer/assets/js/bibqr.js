/* Draws every [data-qr] element as an inline SVG QR code (uses the bundled qrcode-generator, works offline). */
(function () {
  function draw() {
    if (typeof qrcode !== 'function') return;
    document.querySelectorAll('[data-qr]').forEach(function (el) {
      var text = el.getAttribute('data-qr');
      if (!text || el.firstChild) return;
      try {
        var q = qrcode(0, 'M'); q.addData(text); q.make();
        el.innerHTML = q.createSvgTag({ scalable: true, margin: 0 });
      } catch (e) { el.textContent = text.slice(-8); }
    });
  }
  if (document.readyState !== 'loading') draw(); else document.addEventListener('DOMContentLoaded', draw);
})();

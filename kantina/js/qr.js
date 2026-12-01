/*
 * Real QR codes on the receipt, tracking, reservation and Show ID pages.
 *
 *   Qr.show(box, 'KTN-90214', 'Pickup QR code for order KTN-90214')
 *
 * Asks our API (GET /qr), which gets the picture from the QR code API once and keeps it.
 * If that fails, the box shows the reference as text, which the counter can still type in.
 * Needs js/api.js first.
 */
var Qr = (function () {
  var shown = new WeakMap();   // box → text it already shows (tracking re-renders every 5 s)

  function show(box, data, label) {
    if (!box || !data || shown.get(box) === data) return;
    shown.set(box, data);
    box.classList.add('qr-loading');
    box.setAttribute('aria-busy', 'true');
    Api.get('/qr', { data: data })
      .then(function (res) {
        var img = document.createElement('img');
        img.className = 'qr-img';
        img.src = res.image;
        img.alt = label || ('QR code: ' + data);
        box.replaceChildren(img);
      })
      .catch(function () {
        var text = document.createElement('span');
        text.className = 'qr-fallback';
        text.textContent = data;
        box.replaceChildren(text);
        shown.delete(box);   // try again next time
      })
      .finally(function () {
        box.classList.remove('qr-loading');
        box.removeAttribute('aria-busy');
      });
  }

  return { show: show };
})();

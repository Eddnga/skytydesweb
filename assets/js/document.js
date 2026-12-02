// Print / "Save as PDF" button and a little confirmation on the accept form.
document.querySelectorAll('[data-print]').forEach(function (b) { b.addEventListener('click', function () { window.print(); }); });
document.querySelectorAll('form[data-accept]').forEach(function (f) {
  f.addEventListener('submit', function (e) {
    var n = f.querySelector('input[name=by]');
    if (n && !n.value.trim()) { e.preventDefault(); n.focus(); }
  });
});

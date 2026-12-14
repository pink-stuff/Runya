/* Runya - event details: scroll-spy for the section tabs */
document.addEventListener('DOMContentLoaded', function () {
  var tabs = document.querySelectorAll('#evTabs a');
  if (!tabs.length || !('IntersectionObserver' in window)) return;
  var map = {};
  tabs.forEach(function (a) {
    var id = a.getAttribute('href').slice(1);
    var el = document.getElementById(id);
    if (el) map[id] = a;
  });
  var io = new IntersectionObserver(function (entries) {
    entries.forEach(function (en) {
      if (en.isIntersecting && map[en.target.id]) {
        tabs.forEach(function (t) { t.classList.remove('is-active'); });
        map[en.target.id].classList.add('is-active');
        map[en.target.id].scrollIntoView({ block: 'nearest', inline: 'center' });
      }
    });
  }, { rootMargin: '-30% 0px -60% 0px' });
  Object.keys(map).forEach(function (id) { io.observe(document.getElementById(id)); });
});

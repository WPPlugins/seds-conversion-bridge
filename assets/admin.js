(function () {
  'use strict';

  var buttons = document.querySelectorAll('.wpcb-subtab-btn');
  var panels = document.querySelectorAll('.wpcb-subtab-panel');
  if (!buttons.length || !panels.length) return;

  function activateTab(target) {
    var found = false;
    buttons.forEach(function (btn) {
      var active = btn.getAttribute('data-wpcb-panel') === target;
      btn.classList.toggle('is-active', active);
      btn.setAttribute('aria-selected', active ? 'true' : 'false');
      if (active) found = true;
    });
    if (!found) {
      target = buttons[0].getAttribute('data-wpcb-panel');
      buttons[0].classList.add('is-active');
      buttons[0].setAttribute('aria-selected', 'true');
    }
    panels.forEach(function (panel) {
      var match = panel.getAttribute('data-wpcb-panel-id') === target;
      if (match) panel.removeAttribute('hidden');
      else panel.setAttribute('hidden', 'hidden');
    });
  }

  buttons.forEach(function (btn) {
    btn.addEventListener('click', function () {
      var id = btn.getAttribute('data-wpcb-panel');
      activateTab(id);
      if (window.history && window.history.replaceState) {
        window.history.replaceState(null, '', '#' + id);
      }
    });
  });

  var initial = window.location.hash ? window.location.hash.replace('#', '') : '';
  activateTab(initial || buttons[0].getAttribute('data-wpcb-panel'));
})();

// Shared page behaviors: top-bar popup menus, auto-submit search forms,
// confirm buttons, and auth-page focus.

// Popup menus (Admin dropdown, profile menu) — toggle button + panel pairs.
function setupPopupMenus() {
  var pairs = [
    ['adminToggle', 'adminMenu'],
    ['profileToggle', 'profileMenu'],
  ];

  var menus = [];

  pairs.forEach(function (pair) {
    var btn = document.getElementById(pair[0]);
    var menu = document.getElementById(pair[1]);
    if (!btn || !menu) return;
    menus.push({ btn: btn, menu: menu });

    btn.addEventListener('click', function (e) {
      e.preventDefault();
      var willOpen = menu.classList.contains('hidden');
      closeAllMenus();
      if (willOpen) {
        menu.classList.remove('hidden');
        menu.setAttribute('aria-hidden', 'false');
        btn.setAttribute('aria-expanded', 'true');
      }
    });
  });

  function closeAllMenus() {
    menus.forEach(function (m) {
      m.menu.classList.add('hidden');
      m.menu.setAttribute('aria-hidden', 'true');
      m.btn.setAttribute('aria-expanded', 'false');
    });
  }

  document.addEventListener('click', function (e) {
    var inside = menus.some(function (m) {
      return m.btn.contains(e.target) || m.menu.contains(e.target);
    });
    if (!inside) closeAllMenus();
  });

  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') closeAllMenus();
  });
}

// Auto-submit forms with debouncing (opt in with data-auto-submit)
function setupAutoSubmit() {
  var forms = document.querySelectorAll('form[data-auto-submit]');

  forms.forEach(function (form) {
    var inputs = form.querySelectorAll('input, select');
    var timeout;

    inputs.forEach(function (input) {
      input.addEventListener('input', function () {
        clearTimeout(timeout);
        timeout = setTimeout(function () {
          if (typeof form.requestSubmit === 'function') {
            form.requestSubmit();
          } else {
            form.submit();
          }
        }, 600);
      });
    });
  });
}

// Confirm buttons/links (opt in with data-confirm="message")
function setupConfirmButtons() {
  var buttons = document.querySelectorAll('[data-confirm]');
  buttons.forEach(function (button) {
    button.addEventListener('click', function (e) {
      var message = this.getAttribute('data-confirm') || 'Are you sure?';
      if (!confirm(message)) {
        e.preventDefault();
      }
    });
  });
}

// Copy buttons (opt in with data-copy-from="id of an input")
function setupCopyButtons() {
  document.querySelectorAll('[data-copy-from]').forEach(function (button) {
    button.addEventListener('click', function () {
      var input = document.getElementById(button.getAttribute('data-copy-from'));
      if (!input) return;
      input.select();
      var done = function () {
        var label = button.textContent;
        button.textContent = 'Copied!';
        setTimeout(function () { button.textContent = label; }, 1600);
      };
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(input.value).then(done, function () { document.execCommand('copy'); done(); });
      } else {
        document.execCommand('copy');
        done();
      }
    });
  });
}

document.addEventListener('DOMContentLoaded', function () {
  setupCopyButtons();
  setupPopupMenus();
  setupAutoSubmit();
  setupConfirmButtons();

  // Focus first input on auth pages
  if (document.body.classList.contains('auth')) {
    var firstInput = document.querySelector('input[type="email"], input[type="text"]');
    if (firstInput) {
      firstInput.focus();
    }
  }
});

// ---- Fireworks ---------------------------------------------------------
// celebrate() fills the window with a few seconds of fireworks, drawn on a
// canvas laid over the page. Used when an answer is right and when a trophy
// is won. Readers who have asked their device for less motion get a quiet
// burst of stars that does not move instead.
function celebrate() {
  var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  var canvas = document.createElement('canvas');
  canvas.className = 'fireworks';
  canvas.setAttribute('aria-hidden', 'true');
  document.body.appendChild(canvas);
  var ctx = canvas.getContext('2d');
  var ratio = Math.min(window.devicePixelRatio || 1, 2);
  var w, h;
  function size() {
    w = window.innerWidth; h = window.innerHeight;
    canvas.width = w * ratio; canvas.height = h * ratio;
    ctx.setTransform(ratio, 0, 0, ratio, 0, 0);
  }
  size();
  var colours = ['#ff5e7e', '#ffd166', '#4db6ff', '#7bdc6b', '#c86bff', '#ff9a3c', '#ffffff'];
  var pick = function (list) { return list[Math.floor(Math.random() * list.length)]; };

  if (reduce) {
    for (var i = 0; i < 40; i++) {
      ctx.fillStyle = pick(colours);
      ctx.font = (14 + Math.random() * 26) + 'px serif';
      ctx.fillText('✦', Math.random() * w, Math.random() * h);
    }
    setTimeout(function () { canvas.remove(); }, 2200);
    return;
  }

  var sparks = [];
  function burst(x, y) {
    var colour = pick(colours), second = pick(colours);
    var count = 70 + Math.floor(Math.random() * 40);
    for (var i = 0; i < count; i++) {
      var angle = Math.random() * Math.PI * 2;
      var speed = 1.5 + Math.random() * 5.5;
      sparks.push({
        x: x, y: y, vx: Math.cos(angle) * speed, vy: Math.sin(angle) * speed,
        life: 1, fade: 0.008 + Math.random() * 0.014,
        colour: Math.random() < 0.7 ? colour : second, size: 1.6 + Math.random() * 2.2
      });
    }
  }
  var launches = 0;
  var timer = setInterval(function () {
    burst(w * (0.15 + Math.random() * 0.7), h * (0.12 + Math.random() * 0.45));
    if (++launches >= 9) clearInterval(timer);
  }, 280);
  burst(w / 2, h * 0.3);

  var started = Date.now();
  window.addEventListener('resize', size);
  (function frame() {
    ctx.clearRect(0, 0, w, h);
    for (var i = sparks.length - 1; i >= 0; i--) {
      var s = sparks[i];
      s.x += s.vx; s.y += s.vy;
      s.vy += 0.06;                 // gravity
      s.vx *= 0.985; s.vy *= 0.985; // air
      s.life -= s.fade;
      if (s.life <= 0) { sparks.splice(i, 1); continue; }
      ctx.globalAlpha = Math.max(s.life, 0);
      ctx.fillStyle = s.colour;
      ctx.beginPath();
      ctx.arc(s.x, s.y, s.size, 0, Math.PI * 2);
      ctx.fill();
    }
    ctx.globalAlpha = 1;
    if (sparks.length > 0 || Date.now() - started < 3200) {
      requestAnimationFrame(frame);
    } else {
      window.removeEventListener('resize', size);
      canvas.remove();
    }
  })();
}

// ---- The "Your answer" box on a puzzle (SiteUI::answerBoxHtml) -----------
// Posts the answer to /answer_eval.php without leaving the page, shows the
// verdict, and celebrates a right answer and any trophies it won.
function setupAnswerForms() {
  document.querySelectorAll('form[data-answer-form]').forEach(function (form) {
    var box = form.closest('.answer-box');
    var verdict = box.querySelector('[data-answer-verdict]');
    var button = form.querySelector('button[type="submit"]');

    form.addEventListener('submit', function (e) {
      e.preventDefault();
      button.disabled = true;
      verdict.className = 'answer-verdict';
      verdict.textContent = 'Checking…';
      fetch(form.action, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Accept': 'application/json' },
        body: new URLSearchParams(new FormData(form))
      }).then(function (r) {
        return r.json();
      }).then(function (reply) {
        verdict.textContent = reply.message || '';
        if (!reply.ok || !reply.correct) {
          verdict.classList.add('wrong');
          // Shake the box so a wrong answer is felt, not just read.
          box.classList.remove('shake');
          void box.offsetWidth;
          box.classList.add('shake');
          form.querySelector('input[name="answer"]').select();
          return;
        }
        verdict.classList.add('right');
        box.classList.add('solved');
        var solvers = box.querySelector('[data-answer-solvers]');
        if (solvers && reply.solvers) solvers.textContent = reply.solvers;
        var solution = document.querySelector('[data-answer-solution]');
        if (solution && typeof reply.solution_html === 'string' && solution.innerHTML === '') solution.innerHTML = reply.solution_html;
        var next = box.querySelector('[data-answer-next]');
        if (next && typeof reply.next_html === 'string' && next.innerHTML === '') next.innerHTML = reply.next_html;
        var explanations = box.querySelector('[data-answer-explanations]');
        if (explanations && typeof reply.explanations_html === 'string') explanations.innerHTML = reply.explanations_html;
        if (reply.trophies && reply.trophies.length) showTrophies(reply.trophies, box);
        celebrate();
      }).catch(function () {
        verdict.classList.add('wrong');
        verdict.textContent = 'That did not go through. Check your connection and try again.';
      }).finally(function () {
        button.disabled = false;
      });
    });
  });
}

// A banner for trophies just won, built the way SiteUI::newTrophiesHtml does.
function showTrophies(trophies, before) {
  var banner = document.createElement('div');
  banner.className = 'trophy-banner';
  banner.setAttribute('role', 'status');
  var title = document.createElement('p');
  title.className = 'trophy-banner-title';
  title.textContent = trophies.length === 1 ? 'You won a trophy!' : 'You won ' + trophies.length + ' trophies!';
  var list = document.createElement('ul');
  list.className = 'trophy-shelf';
  trophies.forEach(function (t) {
    var item = document.createElement('li');
    item.className = 'trophy won';
    item.innerHTML = t.icon_svg;                 // drawn by the server (SiteUI::trophyIconSvg)
    var name = document.createElement('b');
    name.textContent = t.title;
    var how = document.createElement('span');
    how.textContent = t.how;
    item.appendChild(name);
    item.appendChild(how);
    list.appendChild(item);
  });
  banner.appendChild(title);
  banner.appendChild(list);
  before.parentNode.insertBefore(banner, before);
}

document.addEventListener('DOMContentLoaded', function () {
  setupAnswerForms();
  // A page that arrives with something to celebrate: a trophy won on the way
  // here, or a right answer sent without JavaScript's help.
  if (document.querySelector('[data-celebrate]') || /[?&]answer=right\b/.test(window.location.search)) {
    celebrate();
  }
});

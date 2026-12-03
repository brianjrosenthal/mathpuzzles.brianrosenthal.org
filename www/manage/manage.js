// Authoring-page behaviours: the Markdown editors' Preview button, and the
// waiting page for a puzzle being written (puzzle_generate.php).

(function () {
  'use strict';

  // ---- Markdown preview -----------------------------------------------
  // Each [data-md-preview-for] button posts its textarea to
  // markdown_preview_eval.php and drops the returned fragment into the
  // matching preview box. Click again to hide it.
  function setupMarkdownPreview() {
    document.querySelectorAll('[data-md-preview-for]').forEach(function (btn) {
      var textarea = document.getElementById(btn.getAttribute('data-md-preview-for'));
      var preview = document.getElementById(btn.getAttribute('data-md-preview-for') + '_preview');
      if (!textarea || !preview) return;

      btn.addEventListener('click', function () {
        if (preview.innerHTML !== '' && btn.textContent === 'Hide preview') {
          preview.innerHTML = '';
          btn.textContent = 'Preview';
          return;
        }
        btn.disabled = true;
        var body = new URLSearchParams();
        body.set('markdown', textarea.value);
        fetch('/manage/markdown_preview_eval.php', {
          method: 'POST',
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
          body: body.toString()
        }).then(function (r) {
          if (!r.ok) throw new Error('Preview failed (' + r.status + ')');
          return r.text();
        }).then(function (html) {
          preview.innerHTML = html;
          btn.textContent = 'Hide preview';
        }).catch(function (e) {
          preview.innerHTML = '<p class="error-text">' + e.message + '</p>';
        }).finally(function () {
          btn.disabled = false;
        });
      });
    });
  }

  // ---- Waiting for a generated puzzle -----------------------------------
  // #generate-wait polls puzzle_generate_status_eval.php every few seconds;
  // when the puzzle is published the reply carries its URL on the site.
  function setupGenerateWait() {
    var box = document.getElementById('generate-wait');
    if (!box || box.getAttribute('data-done') === '1') return;
    var body = new URLSearchParams();
    body.set('id', box.getAttribute('data-job'));
    body.set('csrf', box.getAttribute('data-csrf'));

    function fail(message) {
      document.getElementById('generate-title').textContent = 'That did not work';
      var text = document.getElementById('generate-text');
      text.textContent = message;
      text.className = 'error';
      document.getElementById('generate-spinner').hidden = true;
      document.getElementById('generate-actions').hidden = false;
      var cancel = document.getElementById('generate-cancel');
      if (cancel) cancel.hidden = true;
    }

    function poll() {
      fetch('/manage/puzzle_generate_status_eval.php', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: body.toString()
      }).then(function (r) {
        return r.json();
      }).then(function (state) {
        if (state.redirect) {
          window.location.href = state.redirect;
        } else if (state.status === 'failed') {
          fail(state.message || 'The puzzle could not be written. Please try again.');
        } else {
          setTimeout(poll, 4000);
        }
      }).catch(function () {
        // A dropped connection is not a failed puzzle: keep asking.
        setTimeout(poll, 8000);
      });
    }
    setTimeout(poll, 4000);
  }

  function init() {
    setupMarkdownPreview();
    setupGenerateWait();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();

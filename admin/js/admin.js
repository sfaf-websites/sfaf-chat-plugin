/**
 * SFAF Chat admin screens: the live appearance preview and the question set editor.
 * Nothing here saves anything. Both screens are ordinary forms, and PHP has the last
 * word on every value.
 */
(function () {
  'use strict';

  var DATA = window.sfafChatAdmin || {};

  /* ============================== APPEARANCE ============================== */

  function rgb(hex) {
    return [1, 3, 5].map(function (i) { return parseInt(hex.substr(i, 2), 16); });
  }

  function luminance(hex) {
    var c = rgb(hex).map(function (v) {
      v /= 255;
      return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4);
    });
    return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2];
  }

  function contrast(a, b) {
    var x = luminance(a);
    var y = luminance(b);
    return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05);
  }

  // KEEP IN STEP WITH SFAF_Chat_Appearance::on_accent().
  function onAccent(values) {
    var list = [values.dark, '#373433', '#000000', '#ffffff'];
    for (var i = 0; i < list.length; i++) {
      if (contrast(list[i], values.accent) >= 4.5) return list[i];
    }
    return '#000000';
  }

  function validHex(v) {
    return /^#[0-9a-f]{6}$/i.test(v);
  }

  function initAppearance() {
    var form = document.getElementById('sfaf-chat-appearance');
    var preview = document.getElementById('sfaf-chat-preview');
    var report = document.getElementById('sfaf-chat-contrast');
    if (!form || !preview || !report) return;

    var fields = form.querySelectorAll('[data-color]');

    function values() {
      var out = {};
      Array.prototype.forEach.call(fields, function (f) { out[f.getAttribute('data-color')] = f.value.trim(); });
      return out;
    }

    function setVar(name, value) {
      preview.style.setProperty('--p-' + name, value);
    }

    function showReport(problems) {
      report.textContent = '';
      report.classList.toggle('is-ok', !problems.length);
      var p = document.createElement('p');
      if (!problems.length) {
        p.textContent = 'All text meets the readable contrast standard (WCAG AA).';
        report.appendChild(p);
        return;
      }
      var strong = document.createElement('strong');
      strong.textContent = 'Some text is hard to read:';
      p.appendChild(strong);
      report.appendChild(p);
      var ul = document.createElement('ul');
      problems.forEach(function (text) {
        var li = document.createElement('li');
        li.textContent = text;
        ul.appendChild(li);
      });
      report.appendChild(ul);
    }

    function refresh() {
      var v = values();
      var problems = [];

      Object.keys(v).forEach(function (key) {
        if (validHex(v[key])) setVar(key.replace(/_/g, '-'), v[key]);
      });

      var allValid = Object.keys(v).every(function (key) { return validHex(v[key]); });
      if (allValid) {
        setVar('on-accent', onAccent(v));
        (DATA.pairs || []).forEach(function (pair) {
          var ratio = contrast(v[pair[0]], v[pair[1]]);
          if (ratio < 4.5) {
            problems.push(pair[2] + ' is ' + (Math.floor(ratio * 100) / 100).toFixed(2) + ' to 1. Readable text needs at least 4.5 to 1.');
          }
        });
        showReport(problems);
      }

      var radius = parseInt(form.elements.radius.value, 10);
      setVar('radius', (isNaN(radius) ? 0 : Math.max(0, radius)) + 'px');

      var site = form.querySelector('[name="font_mode"][value="site"]').checked;
      setVar('font', site ? 'inherit' : (form.elements.font.value.trim() || 'inherit'));
      form.elements.font.readOnly = site;

      // Name, logo and launcher icon (1.37.6). The logo shows only for an https address.
      var title = form.elements.title ? (form.elements.title.value.trim() || 'Ask SFAF') : '';
      Array.prototype.forEach.call(preview.querySelectorAll('.p-title'), function (n) { n.textContent = title; });
      var logo = form.elements.logo ? form.elements.logo.value.trim() : '';
      var okLogo = /^https:\/\/[^\s"<>]+$/i.test(logo);
      Array.prototype.forEach.call(preview.querySelectorAll('.p-logo, .p-icon img'), function (img) {
        if (okLogo) img.src = logo;
        else img.removeAttribute('src');
      });
      var headLogo = preview.querySelector('.p-logo');
      if (headLogo) headLogo.hidden = !okLogo;
      var icon = preview.querySelector('.p-icon');
      if (icon && form.elements.icon) icon.setAttribute('data-icon', form.elements.icon.value === 'logo' && !okLogo ? 'bubble' : form.elements.icon.value);
    }

    // The logo from the Media Library, when WordPress offers it on this screen.
    var pick = document.getElementById('sfaf-logo-pick');
    if (pick && window.wp && wp.media && form.elements.logo) {
      var frame = null;
      pick.addEventListener('click', function () {
        if (!frame) {
          frame = wp.media({ title: 'Choose a logo', library: { type: 'image' }, multiple: false });
          frame.on('select', function () {
            var a = frame.state().get('selection').first();
            if (a) { form.elements.logo.value = a.get('url'); refresh(); }
          });
        }
        frame.open();
      });
    } else if (pick) {
      pick.hidden = true;
    }

    // The swatch and the hex box stay the same color, whichever is used.
    Array.prototype.forEach.call(form.querySelectorAll('[data-swatch-for]'), function (swatch) {
      var text = document.getElementById(swatch.getAttribute('data-swatch-for'));
      swatch.addEventListener('input', function () {
        text.value = swatch.value;
        refresh();
      });
      text.addEventListener('input', function () {
        if (validHex(text.value.trim())) swatch.value = text.value.trim().toLowerCase();
      });
    });

    form.addEventListener('input', refresh);
    form.addEventListener('change', refresh);
    refresh();
  }

  /* ============================ QUESTION SETS ============================= */

  function initQuestions() {
    var form = document.getElementById('sfaf-chat-starters');
    var list = document.getElementById('sfaf-chat-sets');
    var template = document.getElementById('sfaf-chat-set-template');
    var addBtn = document.getElementById('sfaf-chat-add-set');
    var status = document.getElementById('sfaf-chat-moved');
    if (!form || !list || !template || !addBtn) return;

    // Form indexes only have to be unique: PHP keeps the order they arrive in.
    var next = list.querySelectorAll('[data-set]').length;

    function say(text) {
      if (status) status.textContent = text;
    }

    // A control at the end of a list that can't go further is switched off.
    function refreshButtons() {
      Array.prototype.forEach.call(form.querySelectorAll('[data-questions]'), function (ol) {
        var rows = ol.children;
        Array.prototype.forEach.call(rows, function (li, i) {
          li.querySelector('[data-move="up"]').disabled = i === 0;
          li.querySelector('[data-move="down"]').disabled = i === rows.length - 1;
        });
      });
      var sets = list.querySelectorAll('[data-set]');
      Array.prototype.forEach.call(sets, function (set, i) {
        set.querySelector('[data-set-move="up"]').disabled = i === 0;
        set.querySelector('[data-set-move="down"]').disabled = i === sets.length - 1;
      });
    }

    // Moving a disabled button would lose focus, so land on the other arrow instead.
    function keepFocus(button, other) {
      refreshButtons();
      (button.disabled ? other : button).focus();
    }

    form.addEventListener('click', function (e) {
      var t = e.target;
      if (!t.closest) return;

      var move = t.closest('[data-move]');
      if (move) {
        var li = move.closest('li');
        var up = move.getAttribute('data-move') === 'up';
        var sibling = up ? li.previousElementSibling : li.nextElementSibling;
        if (sibling) {
          li.parentNode.insertBefore(li, up ? sibling : sibling.nextElementSibling);
          keepFocus(move, li.querySelector('[data-move="' + (up ? 'down' : 'up') + '"]'));
          say(up ? 'Question moved up.' : 'Question moved down.');
        }
        return;
      }

      var setMove = t.closest('[data-set-move]');
      if (setMove) {
        var set = setMove.closest('[data-set]');
        var goUp = setMove.getAttribute('data-set-move') === 'up';
        var near = goUp ? set.previousElementSibling : set.nextElementSibling;
        if (near) {
          set.parentNode.insertBefore(set, goUp ? near : near.nextElementSibling);
          keepFocus(setMove, set.querySelector('[data-set-move="' + (goUp ? 'down' : 'up') + '"]'));
          say(goUp ? 'Set moved up.' : 'Set moved down.');
        }
        return;
      }

      var remove = t.closest('[data-set-remove]');
      if (remove) {
        if (window.confirm('Remove this set? It is gone once you save.')) {
          remove.closest('[data-set]').remove();
          refreshButtons();
          addBtn.focus();
          say('Set removed.');
        }
      }
    });

    addBtn.addEventListener('click', function () {
      var holder = document.createElement('div');
      holder.innerHTML = template.innerHTML.replace(/__i__/g, String(next++));
      var set = holder.firstElementChild;
      list.appendChild(set);
      refreshButtons();
      set.querySelector('input').focus();
    });

    refreshButtons();
  }

  /* ================================ TEAMS ================================= */

  // Contact screen (1.22.0): add and remove team rows. Nothing changes until Save.
  function initTeams() {
    var body = document.getElementById('sfaf-chat-teams');
    var template = document.getElementById('sfaf-chat-team-template');
    var addBtn = document.getElementById('sfaf-chat-add-team');
    var limit = document.getElementById('sfaf-chat-team-limit');
    var status = document.getElementById('sfaf-chat-team-status');
    if (!body || !template || !addBtn) return;

    var max = parseInt(body.getAttribute('data-max'), 10) || 50;
    // Form indexes only have to be unique: PHP keeps the order they arrive in.
    var next = body.querySelectorAll('[data-team]').length;

    function say(text) {
      if (status) status.textContent = text;
    }

    function refresh() {
      var full = body.querySelectorAll('[data-team]').length >= max;
      addBtn.disabled = full;
      if (limit) limit.hidden = !full;
    }

    function filled(row) {
      return Array.prototype.some.call(row.querySelectorAll('input, textarea'), function (f) {
        return f.value.trim() !== '';
      });
    }

    body.addEventListener('click', function (e) {
      var remove = e.target.closest && e.target.closest('[data-team-remove]');
      if (!remove) return;
      var row = remove.closest('[data-team]');
      if (filled(row) && !window.confirm('Remove this team? It is gone once you save.')) return;
      row.remove();
      refresh();
      addBtn.focus();
      say('Team removed.');
    });

    addBtn.addEventListener('click', function () {
      if (body.querySelectorAll('[data-team]').length >= max) return;
      var holder = document.createElement('tbody');
      holder.innerHTML = template.innerHTML.replace(/__i__/g, String(next++));
      var row = holder.firstElementChild;
      body.appendChild(row);
      refresh();
      row.querySelector('input').focus();
      say('Team added.');
    });

    refresh();
  }

  /* ================================ REPORT ================================ */

  // Insights screen (1.23.0 report, 1.28.0): print, sort earlier questions with progress, confirm Reset.
  function initReport() {
    Array.prototype.forEach.call(document.querySelectorAll('[data-print]'), function (b) {
      b.addEventListener('click', function () { window.print(); });
    });

    var reset = document.getElementById('sfaf-report-reset');
    if (reset) {
      reset.addEventListener('submit', function (e) {
        if (!window.confirm(reset.getAttribute('data-confirm'))) e.preventDefault();
      });
    }

    var form = document.getElementById('sfaf-backfill');
    var status = document.getElementById('sfaf-backfill-status');
    if (!form || !status || !window.fetch) return;
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      var button = form.querySelector('button');
      button.disabled = true;
      status.textContent = 'Sorting...';
      function step() {
        var body = new URLSearchParams();
        body.set('action', form.querySelector('[name="action"]').value);
        body.set('_ajax_nonce', form.getAttribute('data-nonce'));
        fetch(form.getAttribute('data-ajax'), { method: 'POST', body: body, credentials: 'same-origin' })
          .then(function (r) { return r.json(); })
          .then(function (d) {
            if (!d || !d.ok) {
              status.textContent = 'Stopped: ' + ((d && d.error) || 'something went wrong') + ' Press the button to continue.';
              button.disabled = false;
              return;
            }
            if (d.done) {
              status.textContent = 'Done. Reloading the report...';
              window.location.reload();
              return;
            }
            status.textContent = d.left + ' left...';
            step();
          })
          .catch(function () {
            status.textContent = 'Stopped: the connection dropped. Press the button to continue.';
            button.disabled = false;
          });
      }
      step();
    });
  }

  /* ============================ VOICE PREVIEW ============================ */
  // General screen (1.27.0): plays a short sample in the chosen voice. The server
  // calls Google; this only plays what comes back. Nothing is saved.
  function initVoice() {
    var cfg = document.getElementById('sfaf-voice-preview-config');
    if (!cfg) return;
    var player = null;
    Array.prototype.forEach.call(document.querySelectorAll('.sfaf-voice-preview'), function (btn) {
      var status = btn.parentNode.querySelector('.sfaf-voice-status');
      btn.addEventListener('click', function () {
        var select = document.getElementById(btn.getAttribute('data-for'));
        if (!select || !select.value) return;
        if (player) { player.pause(); player = null; }
        btn.disabled = true;
        status.textContent = 'Loading...';
        var body = new FormData();
        body.append('action', cfg.getAttribute('data-action'));
        body.append('_ajax_nonce', cfg.getAttribute('data-nonce'));
        body.append('voice', select.value);
        fetch(cfg.getAttribute('data-ajax'), { method: 'POST', body: body, credentials: 'same-origin' })
          .then(function (r) { return r.json(); })
          .then(function (d) {
            if (!d || !d.ok || typeof d.audio !== 'string') throw new Error((d && d.message) || 'No audio.');
            player = new Audio('data:' + (d.type || 'audio/mpeg') + ';base64,' + d.audio);
            status.textContent = 'Playing.';
            player.onended = function () { status.textContent = ''; };
            return player.play();
          })
          .catch(function (e) { status.textContent = (e && e.message) || 'Could not play the sample.'; })
          .then(function () { btn.disabled = false; });
      });
    });
  }

  /* =============================== PROFILES =============================== */

  // A profile's script tag, copied with one press (1.37.6).
  function initCopy() {
    Array.prototype.forEach.call(document.querySelectorAll('[data-copy]'), function (btn) {
      btn.addEventListener('click', function () {
        var input = document.getElementById(btn.getAttribute('data-copy'));
        if (!input) return;
        input.select();
        var done = function () { btn.textContent = 'Copied'; setTimeout(function () { btn.textContent = 'Copy'; }, 2000); };
        if (navigator.clipboard && navigator.clipboard.writeText) {
          navigator.clipboard.writeText(input.value).then(done, function () { document.execCommand('copy'); done(); });
        } else {
          document.execCommand('copy');
          done();
        }
      });
    });
  }

  initAppearance();
  initCopy();
  initQuestions();
  initTeams();
  initReport();
  initVoice();
})();

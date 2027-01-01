(function () {
  'use strict';

  var dirty = false;
  document.querySelectorAll('form[data-track]').forEach(function (form) {
    form.addEventListener('input', function () { dirty = true; });
    form.addEventListener('submit', function () { dirty = false; });
  });
  window.addEventListener('beforeunload', function (e) {
    if (dirty) { e.preventDefault(); e.returnValue = ''; }
  });

  document.querySelectorAll('[data-confirm]').forEach(function (button) {
    button.addEventListener('click', function (e) {
      if (!window.confirm(button.dataset.confirm)) { e.preventDefault(); }
    });
  });

  document.querySelectorAll('.field [maxlength]').forEach(function (input) {
    var counter = document.createElement('small');
    counter.className = 'counter';
    function update() { counter.textContent = input.value.length + ' / ' + input.maxLength + ' znaków'; }
    input.after(counter);
    input.addEventListener('input', update);
    update();
  });

  document.querySelectorAll('[data-format]').forEach(function (button) {
    button.addEventListener('click', function () {
      var area = button.closest('.field').querySelector('textarea');
      var start = area.selectionStart;
      var end = area.selectionEnd;
      var selected = area.value.slice(start, end);
      var text;
      if (button.dataset.format === 'bold') {
        text = '**' + (selected || 'pogrubiony tekst') + '**';
      } else if (button.dataset.format === 'list') {
        text = (selected || 'punkt listy').split('\n').map(function (line) { return '- ' + line; }).join('\n');
        if (start > 0 && area.value[start - 1] !== '\n') { text = '\n' + text; }
      } else {
        var url = window.prompt('Adres linku:', 'https://');
        if (!url) { return; }
        text = '[' + (selected || 'tekst linku') + '](' + url.trim() + ')';
      }
      area.setRangeText(text, start, end, 'end');
      area.focus();
      area.dispatchEvent(new Event('input', { bubbles: true }));
    });
  });

  document.querySelectorAll('input[type=file][data-max-mb]').forEach(function (input) {
    input.addEventListener('change', function () {
      var file = input.files[0];
      if (file && file.size > Number(input.dataset.maxMb) * 1024 * 1024) {
        window.alert('To zdjęcie jest za duże (maksymalnie ' + input.dataset.maxMb + ' MB).');
        input.value = '';
      }
    });
  });
})();

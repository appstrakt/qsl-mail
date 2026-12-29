  <script>
    (function () {
      document.querySelectorAll('.file-pick').forEach(function (pick) {
        var input = pick.querySelector('.file-pick-input');
        var name = pick.querySelector('.file-pick-name');
        if (!input || !name) {
          return;
        }
        var sync = function () {
          var file = input.files && input.files[0];
          name.textContent = file ? file.name : (name.getAttribute('data-empty') || '');
        };
        input.addEventListener('change', sync);
        // Browsers may restore a chosen file when the page is shown again.
        window.addEventListener('pageshow', sync);
        sync();
      });
    })();
  </script>

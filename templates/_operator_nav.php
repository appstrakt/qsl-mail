<?php
declare(strict_types=1);
$navItems = [
    'overview' => ['label' => 'Übersicht', 'path' => '/'],
    'received' => ['label' => 'Erhaltene Karten', 'path' => '/erhaltene-karten'],
    'templates' => ['label' => 'E-Mail-Vorlagen', 'path' => '/vorlagen'],
    'design' => ['label' => 'Kartendesign', 'path' => '/kartendesign'],
    'protocol' => ['label' => 'Protokoll', 'path' => '/protokoll'],
];
$navCurrent = (string) ($navCurrent ?? '');
$navCurrent = isset($navItems[$navCurrent]) ? $navCurrent : 'overview';
$navQuery = (string) ($navStationQuery ?? '');
?>
      <nav class="top-nav" aria-label="Hauptnavigation">
        <details class="nav-menu" data-nav-menu>
          <summary class="nav-menu-toggle">
            <span class="nav-menu-icon" aria-hidden="true"></span>
            <span class="nav-sr-only">Menü, aktuelle Seite: </span>
            <span class="nav-menu-current"><?= $h($navItems[$navCurrent]['label']) ?></span>
            <span class="nav-menu-caret" aria-hidden="true"></span>
          </summary>
          <div class="nav-menu-list">
<?php foreach ($navItems as $navKey => $navItem): ?>
            <a href="<?= $h($basePath . $navItem['path'] . $navQuery) ?>"<?= $navKey === $navCurrent ? ' class="active" aria-current="page"' : '' ?>><?= $h($navItem['label']) ?></a>
<?php endforeach; ?>
          </div>
        </details>
      </nav>
      <script>
      (() => {
        document.querySelectorAll('details[data-nav-menu]').forEach((menu) => {
          const toggle = menu.querySelector('summary');
          const links = () => Array.from(menu.querySelectorAll('.nav-menu-list a'));
          const close = (restoreFocus) => {
            if (!menu.open) {
              return;
            }
            menu.open = false;
            if (restoreFocus && toggle) {
              toggle.focus();
            }
          };
          const focusLink = (index) => {
            const items = links();
            if (items.length === 0) {
              return;
            }
            items[(index + items.length) % items.length].focus();
          };

          if (toggle) {
            toggle.addEventListener('keydown', (event) => {
              if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') {
                return;
              }
              event.preventDefault();
              menu.open = true;
              focusLink(event.key === 'ArrowDown' ? 0 : -1);
            });
          }

          menu.addEventListener('keydown', (event) => {
            const items = links();
            const index = items.indexOf(event.target);
            if (index === -1) {
              return;
            }
            if (event.key === 'ArrowDown') {
              event.preventDefault();
              focusLink(index + 1);
            } else if (event.key === 'ArrowUp') {
              event.preventDefault();
              focusLink(index - 1);
            } else if (event.key === 'Home') {
              event.preventDefault();
              focusLink(0);
            } else if (event.key === 'End') {
              event.preventDefault();
              focusLink(-1);
            }
          });

          menu.addEventListener('focusout', (event) => {
            if (event.relatedTarget && !menu.contains(event.relatedTarget)) {
              close(false);
            }
          });

          document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && menu.open) {
              event.preventDefault();
              close(true);
            }
          });

          document.addEventListener('click', (event) => {
            if (menu.open && !menu.contains(event.target)) {
              close(false);
            }
          });
        });
      })();
      </script>

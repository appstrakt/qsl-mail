<?php
declare(strict_types=1);
require_once __DIR__ . '/_i18n.php';
$navItems = [
    'overview' => [
        'label' => $tr('nav.overview'),
        'path' => '/',
        'icon' => '<path d="M8 1.2.6 7.6l.9 1L2.5 7.8V14.5h4.25v-4h2.5v4h4.25V7.8l1 .8.9-1z"/>',
    ],
    'received' => [
        'label' => $tr('nav.received'),
        'path' => '/erhaltene-karten',
        'icon' => '<path fill-rule="evenodd" d="M1.25 2.5h13.5c.7 0 1.25.55 1.25 1.25v8.5c0 .7-.55 1.25-1.25 1.25H1.25C.55 13.5 0 12.95 0 12.25v-8.5c0-.7.55-1.25 1.25-1.25M4.75 5a1.6 1.6 0 1 0 0 3.2 1.6 1.6 0 0 0 0-3.2M2 11.5h5.5c0-1.35-1.2-2.4-2.75-2.4S2 10.15 2 11.5m7.5-6h4.5v1.25H9.5zm0 2.5h4.5v1.25H9.5z"/>',
    ],
    'requests' => [
        'label' => $tr('nav.requests'),
        'path' => '/anfragen',
        'icon' => '<path fill-rule="evenodd" d="M8 0a8 8 0 1 0 0 16A8 8 0 0 0 8 0M5.5 5.75C5.5 4.4 6.6 3.5 8 3.5s2.5.9 2.5 2.2c0 1-.6 1.5-1.2 2-.4.3-.55.5-.55 1V9.3h-1.5v-.7c0-1 .45-1.5 1.05-2 .45-.35.7-.55.7-.95 0-.5-.4-.85-1-.85s-1 .4-1 1.05zm2.5 4.6a.95.95 0 1 1 0 1.9.95.95 0 0 1 0-1.9"/>',
    ],
    'templates' => [
        'label' => $tr('nav.templates'),
        'path' => '/vorlagen',
        'icon' => '<path d="M1.5 2.5h13c.55 0 1 .45 1 1v.4L8 9 .5 3.9v-.4c0-.55.45-1 1-1M.5 5.4 8 10.5l7.5-5.1v6.6c0 .8-.7 1.5-1.5 1.5H2c-.8 0-1.5-.7-1.5-1.5z"/>',
    ],
    'design' => [
        'label' => $tr('nav.design'),
        'path' => '/kartendesign',
        'icon' => '<path fill-rule="evenodd" d="M1.5 2h13c.83 0 1.5.67 1.5 1.5v9c0 .83-.67 1.5-1.5 1.5h-13C.67 14 0 13.33 0 12.5v-9C0 2.67.67 2 1.5 2M2 4v8h12V4zm9 .75a1.25 1.25 0 1 1 0 2.5 1.25 1.25 0 0 1 0-2.5M2.75 11.25 6 7.25l2.5 3 1.75-1.75 3 2.75z"/>',
    ],
    'protocol' => [
        'label' => $tr('nav.protocol'),
        'path' => '/protokoll',
        'icon' => '<path d="M.5 2.5h2.5V5H.5zm4 .5h11v1.5h-11zM.5 6.75h2.5v2.5H.5zm4 .5h11v1.5h-11zM.5 11h2.5v2.5H.5zm4 .5h11V13h-11z"/>',
    ],
    'handbook' => [
        'label' => $tr('nav.handbook'),
        'path' => '/handbuch',
        'icon' => '<path fill-rule="evenodd" d="M2 2.5h5.2c.7 0 1.3.3 1.8.8.5-.5 1.1-.8 1.8-.8H16v10.2h-5c-.6 0-1.1.2-1.5.6L8 14.8l-1.5-1.5c-.4-.4-.9-.6-1.5-.6H2V2.5zm5.5 1.3v8.4c.3-.1.6-.2 1-.2h.2V4.6c-.3-.5-.8-.8-1.2-.8zm2.8.8V12c.4 0 .7.1 1 .2V3.8c-.4 0-.9.3-1 .8z"/>',
    ],
];
$navUser = isset($authUser) && $authUser instanceof \QslMail\AuthUser ? $authUser : null;
if ($navUser !== null && $navUser->isAdmin()) {
    $navItems['users'] = [
        'label' => $tr('nav.users'),
        'path' => '/benutzer',
        'icon' => '<path d="M5.5 2a2.75 2.75 0 1 1 0 5.5 2.75 2.75 0 0 1 0-5.5M0 13.5c0-2.5 2.45-4.5 5.5-4.5s5.5 2 5.5 4.5V14H0zM11.25 3.5a2.25 2.25 0 1 1 0 4.5 2.25 2.25 0 0 1 0-4.5M12 9.1c2.3.3 4 1.95 4 3.9v1h-3.75v-.5c0-1.75-.85-3.3-2.2-4.35q.95-.15 1.95-.05"/>',
    ];
}
if (!empty($inboxNav)) {
    $navItems['inbox'] = [
        'label' => $tr('nav.inbox'),
        'path' => '/posteingang',
        'icon' => '<path d="M7.25 1h1.5v6.2l2.2-2.2 1.05 1.05L8 10.06 4 6.05 5.05 5l2.2 2.2zM1 9h4l1 2.5h4L11 9h4v6H1zm1.5 1.5v3h11v-3h-1.55L11 12.5H5l-.95-2z"/>',
    ];
}
if (!empty($noticeNav)) {
    $navItems['notices'] = [
        'label' => $tr('nav.notices'),
        'path' => '/benachrichtigung',
        'icon' => '<path d="M1.5 2.5h13c.55 0 1 .45 1 1v.4L8 9 .5 3.9v-.4c0-.55.45-1 1-1M.5 5.4 8 10.5l7.5-5.1v6.6c0 .8-.7 1.5-1.5 1.5H2c-.8 0-1.5-.7-1.5-1.5z"/>',
    ];
}
if (!empty($backupNav)) {
    $navItems['backup'] = [
        'label' => $tr('nav.backup'),
        'path' => '/sicherung',
        'icon' => '<path fill-rule="evenodd" d="M0 2.5C0 1.95.45 1.5 1 1.5h14c.55 0 1 .45 1 1v2c0 .55-.45 1-1 1v8c0 .55-.45 1-1 1H2c-.55 0-1-.45-1-1v-8c-.55 0-1-.45-1-1zM1.5 3v1h13V3zM2.5 5.5V13h11V5.5zM5.5 7.5h5V9h-5z"/>',
    ];
}
if ($navUser !== null) {
    $navItems['account'] = [
        'label' => $tr('nav.account'),
        'path' => '/konto',
        'icon' => '<path d="M8 1.5a3.25 3.25 0 1 1 0 6.5 3.25 3.25 0 0 1 0-6.5M1.5 14.25C1.5 11.4 4.4 9.25 8 9.25s6.5 2.15 6.5 5v.25h-13z"/>',
    ];
}
$navCurrent = (string) ($navCurrent ?? '');
$navCurrent = isset($navItems[$navCurrent]) ? $navCurrent : 'overview';
$navQuery = (string) ($navStationQuery ?? '');
$navLast = array_key_last($navItems);
?>
      <div class="header-tools">
<?php if ($navUser !== null): ?>
        <p class="header-user" aria-label="<?= $h($tr('nav.signed_in', $navUser->username)) ?>">
          <?php /* Font Awesome Free 6.7.2 solid user (fa-user), CC BY 4.0. Wavelog shows the same icon next to the callsign. */ ?>
          <svg class="header-user-icon fa-user" viewBox="0 0 448 512" aria-hidden="true" focusable="false"><path d="M224 256A128 128 0 1 0 224 0a128 128 0 1 0 0 256zm-45.7 48C79.8 304 0 383.8 0 482.3C0 498.7 13.3 512 29.7 512l388.6 0c16.4 0 29.7-13.3 29.7-29.7C448 383.8 368.2 304 269.7 304l-91.4 0z"/></svg>
          <span class="callsign"><?= $h($navUser->username) ?></span>
        </p>
<?php endif; ?>
      <nav class="top-nav" aria-label="<?= $h($tr('nav.aria')) ?>">
        <ul class="navbar-nav">
          <li class="nav-item">
            <details class="dropdown" data-nav-menu>
              <summary class="nav-link dropdown-toggle"><span class="nav-sr-only"><?= $h($tr('nav.menu')) ?></span><span class="nav-menu-current"><?= $h($navItems[$navCurrent]['label']) ?></span></summary>
              <ul class="dropdown-menu dropdown-menu-end header-dropdown">
<?php foreach ($navItems as $navKey => $navItem): ?>
                <li><a class="dropdown-item<?= $navKey === $navCurrent ? ' active' : '' ?>" href="<?= $h($basePath . $navItem['path'] . $navQuery) ?>"<?= $navKey === $navCurrent ? ' aria-current="page"' : '' ?>><svg class="nav-icon" width="12" height="12" viewBox="0 0 16 16" aria-hidden="true" focusable="false"><?= $navItem['icon'] ?></svg> <?= $h($navItem['label']) ?></a></li>
<?php if ($navKey !== $navLast): ?>
                <li><hr class="dropdown-divider"></li>
<?php endif; ?>
<?php endforeach; ?>
<?php if (($langSwitchPath ?? '') !== ''): ?>
                <li class="nav-lang-item">
<?php $langSwitchInMenu = true; require __DIR__ . '/_lang_switch.php'; $langSwitchInMenu = false; ?>
                </li>
<?php endif; ?>
<?php if ($navUser !== null): ?>
                <li><hr class="dropdown-divider"></li>
                <li>
                  <form class="nav-logout-form" method="post" action="<?= $h($basePath) ?>/abmelden">
                    <?= $csrfField ?? '' ?>
                    <button type="submit" class="dropdown-item"><svg class="nav-icon" width="12" height="12" viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M1.5 1.5h7v2H3.5v9h5v2h-7zm9.25 2.75L14.5 8l-3.75 3.75-1.4-1.4L10.7 9H5.5V7h5.2L9.35 5.65z"/></svg> <?= $h($tr('nav.logout')) ?> (<span class="username"><?= $h($navUser->username) ?></span>)</button>
                  </form>
                </li>
<?php endif; ?>
              </ul>
            </details>
          </li>
        </ul>
      </nav>
      <script>
      (() => {
        const hoverQuery = window.matchMedia('(min-width: 992px) and (hover: hover)');
        document.querySelectorAll('details[data-nav-menu]').forEach((menu) => {
          const toggle = menu.querySelector('summary');
          const panel = menu.querySelector('.dropdown-menu');
          const links = () => Array.from(menu.querySelectorAll('.dropdown-item, .nav-lang a'));
          let openedByHover = false;
          let hoverSuppressed = false;
          let leaveTimer = null;
          const close = (restoreFocus) => {
            openedByHover = false;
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

          menu.addEventListener('toggle', () => {
            if (toggle) {
              toggle.classList.toggle('show', menu.open);
            }
            if (panel) {
              panel.classList.toggle('show', menu.open);
            }
            if (!menu.open) {
              openedByHover = false;
            }
          });

          menu.addEventListener('pointerenter', (event) => {
            if (event.pointerType !== 'mouse' || !hoverQuery.matches) {
              return;
            }
            clearTimeout(leaveTimer);
            if (!menu.open && !hoverSuppressed) {
              openedByHover = true;
              menu.open = true;
            }
          });

          menu.addEventListener('pointerleave', (event) => {
            if (event.pointerType !== 'mouse') {
              return;
            }
            hoverSuppressed = false;
            clearTimeout(leaveTimer);
            leaveTimer = setTimeout(() => {
              if (openedByHover) {
                close(false);
              }
            }, 200);
          });

          if (toggle) {
            toggle.addEventListener('click', (event) => {
              if (openedByHover && menu.open) {
                event.preventDefault();
                openedByHover = false;
              }
            });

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
              hoverSuppressed = menu.matches(':hover');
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
      </div>

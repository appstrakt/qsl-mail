<?php if (!empty($landingTeaser)): ?>
    <aside class="landing-teaser">
      <a class="landing-teaser-link" href="<?= $h($landingTeaser['url']) ?>" target="_blank" rel="noopener noreferrer">
        <svg class="landing-teaser-art" viewBox="0 0 64 48" width="64" height="48" aria-hidden="true" focusable="false">
          <rect x="6" y="5" width="44" height="29" rx="3" transform="rotate(-9 28 20)" fill="currentColor" opacity=".35"/>
          <rect x="12" y="13" width="46" height="30" rx="3" fill="currentColor"/>
          <g class="landing-teaser-ink">
            <rect x="17" y="19" width="22" height="5" rx="1.5"/>
            <rect x="17" y="28" width="30" height="2.5" rx="1.25" opacity=".8"/>
            <rect x="17" y="34" width="20" height="2.5" rx="1.25" opacity=".8"/>
            <circle cx="50" cy="21" r="3"/>
          </g>
        </svg>
        <span class="landing-teaser-copy">
          <strong><?= $h($landingTeaser['title']) ?></strong>
          <span class="landing-teaser-text"><?= $h($landingTeaser['text']) ?></span>
          <span class="landing-teaser-cta"><?= $h($landingTeaser['cta']) ?> <span aria-hidden="true">→</span></span>
        </span>
      </a>
    </aside>
<?php endif; ?>

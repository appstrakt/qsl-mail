<?php if (!empty($landingTeaser)): ?>
    <aside class="landing-teaser">
      <a class="landing-teaser-link" href="<?= $h($landingTeaser['url']) ?>" target="_blank" rel="noopener noreferrer">
        <span class="landing-teaser-body">
          <img class="landing-teaser-art" src="<?= $h($basePath ?? '') ?>/static/teaser-karten.webp" width="300" height="215" alt="">
          <span class="landing-teaser-copy">
            <strong class="landing-teaser-title"><?= $h($landingTeaser['title']) ?></strong>
            <span class="landing-teaser-text"><?= $h($landingTeaser['text']) ?></span>
            <span class="landing-teaser-cta"><?= $h($landingTeaser['cta']) ?><span class="landing-teaser-arrow" aria-hidden="true">→</span></span>
          </span>
        </span>
      </a>
    </aside>
<?php endif; ?>

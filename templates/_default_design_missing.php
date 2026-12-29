<?php if (is_array($default_design ?? null) && empty($default_design['available'])): ?>
    <div class="banner warning" id="default-design-missing" role="status">
      <span><?= $h($tr('design.default_missing', (string) $default_design['name'])) ?></span>
      <form method="post" action="<?= $h($basePath) ?>/kartendesign/vorgabe">
        <?= $csrfField ?? '' ?>
        <input type="hidden" name="station_id" value="<?= (int) ($station['id'] ?? 0) ?>">
        <input type="hidden" name="design" value="">
        <?php if (!empty($defaultDismissToOverview)): ?><input type="hidden" name="zurueck" value="uebersicht"><?php endif; ?>
        <button type="submit" class="secondary"><?= $h($tr('design.default_dismiss')) ?></button>
      </form>
    </div>
<?php endif; ?>

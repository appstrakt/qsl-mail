<?php
declare(strict_types=1);

$editorToolbar = static function (string $target, bool $withCard = true) use ($h, $tr): void {
    ?>
    <div class="mail-editor-toolbar" data-editor-toolbar="<?= $h($target) ?>">
      <button type="button" class="mail-editor-btn" data-cmd="bold" title="<?= $h($tr('templates.fmt_bold')) ?>"><strong>B</strong></button>
      <button type="button" class="mail-editor-btn" data-cmd="italic" title="<?= $h($tr('templates.fmt_italic')) ?>"><em>I</em></button>
      <button type="button" class="mail-editor-btn" data-cmd="underline" title="<?= $h($tr('templates.fmt_underline')) ?>"><span style="text-decoration:underline">U</span></button>
      <button type="button" class="mail-editor-btn" data-cmd="insertUnorderedList" title="<?= $h($tr('templates.fmt_ul')) ?>">• Liste</button>
      <button type="button" class="mail-editor-btn" data-cmd="insertOrderedList" title="<?= $h($tr('templates.fmt_ol')) ?>">1. Liste</button>
      <button type="button" class="mail-editor-btn" data-cmd="createLink" title="<?= $h($tr('templates.fmt_link')) ?>"><?= $h($tr('templates.fmt_link')) ?></button>
      <button type="button" class="mail-editor-btn" data-insert="logo" title="<?= $h($tr('templates.insert_logo')) ?>"><?= $h($tr('templates.insert_logo')) ?></button>
<?php if ($withCard): ?>
      <button type="button" class="mail-editor-btn" data-insert="card" title="<?= $h($tr('templates.insert_card')) ?>"><?= $h($tr('templates.insert_card')) ?></button>
<?php endif; ?>
    </div>
    <?php
};

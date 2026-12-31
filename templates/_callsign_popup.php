<?php
declare(strict_types=1);
$popupBase = htmlspecialchars((string) ($basePath ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$popupStation = (int) ($station['id'] ?? ($station_id ?? 0));
$popupCsrf = '';
if (!empty($csrfField) && preg_match('/value="([^"]*)"/', (string) $csrfField, $csrfMatch) === 1) {
    $popupCsrf = $csrfMatch[1];
}
$popupText = static function (string $key, mixed ...$args) use ($tr): string {
    return isset($tr) && is_callable($tr) ? $tr($key, ...$args) : \QslMail\I18n::t($key, ...$args);
};
?>
<div id="callsign-popup" class="callsign-popup" hidden
  data-base="<?= $popupBase ?>"
  data-station-id="<?= $popupStation ?>"
  data-csrf="<?= htmlspecialchars($popupCsrf, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"
  data-confirm-status="<?= htmlspecialchars($popupText('popup.confirm_status'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"
  data-ask-all="<?= htmlspecialchars($popupText('popup.ask_all'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"
  data-offer-lock="<?= htmlspecialchars($popupText('popup.offer_lock'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"
  data-saved="<?= htmlspecialchars($popupText('popup.saved'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"
  data-failed="<?= htmlspecialchars($popupText('popup.failed'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
  <div class="callsign-popup-backdrop" data-close="1"></div>
  <div class="callsign-popup-dialog" role="dialog" aria-modal="true" aria-labelledby="callsign-popup-title">
    <div class="callsign-popup-head">
      <h2 id="callsign-popup-title"><strong class="callsign"></strong></h2>
      <button type="button" class="secondary callsign-popup-close" data-close="1"><?= htmlspecialchars($popupText('popup.close'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></button>
    </div>
    <p class="banner error callsign-popup-error" hidden></p>
    <p class="banner notice callsign-popup-notice" hidden></p>
    <div class="callsign-popup-sections">
      <section class="callsign-popup-section">
        <h3><?= htmlspecialchars($popupText('popup.owner'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></h3>
        <dl class="callsign-popup-owner"></dl>
      </section>
      <section class="callsign-popup-section">
        <h3><?= htmlspecialchars($popupText('popup.qso'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></h3>
        <dl class="callsign-popup-qso"></dl>
      </section>
      <section class="callsign-popup-section callsign-popup-qsl-section">
        <h3><?= htmlspecialchars($popupText('popup.qsl'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></h3>
        <dl class="callsign-popup-qsl"></dl>
      </section>
      <section class="callsign-popup-section">
        <h3><?= htmlspecialchars($popupText('popup.status'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?> <?= qsl_help_tip('popup_status') ?></h3>
        <p class="callsign-popup-confirm"></p>
        <p class="callsign-popup-upload"></p>
        <p class="callsign-popup-send"></p>
        <div class="row callsign-popup-status-actions"></div>
        <div class="callsign-popup-confirm-box" hidden>
          <p class="callsign-popup-confirm-text"></p>
          <div class="row">
            <button type="button" class="callsign-popup-confirm-yes"><?= htmlspecialchars($popupText('popup.confirm_yes'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></button>
            <button type="button" class="secondary callsign-popup-confirm-no"><?= htmlspecialchars($popupText('popup.confirm_no'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></button>
          </div>
        </div>
      </section>
      <section class="callsign-popup-section callsign-popup-section-wide">
        <h3><?= htmlspecialchars($popupText('popup.email'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?> <?= qsl_help_tip('popup_email') ?></h3>
        <form class="callsign-popup-email-form">
          <label>
            <?= htmlspecialchars($popupText('popup.email'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
            <span class="email-lock-line">
              <input type="email" name="email" class="text-input" autocomplete="off" required>
              <button type="button" class="email-lock callsign-popup-lock" data-locked="0"></button>
            </span>
          </label>
          <button type="submit" class="callsign-popup-save" disabled><?= htmlspecialchars($popupText('popup.save_email'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></button>
        </form>
        <div class="callsign-popup-all-box" hidden>
          <p class="callsign-popup-all-text"></p>
          <div class="row">
            <button type="button" class="callsign-popup-all-yes"><?= htmlspecialchars($popupText('popup.all_yes'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></button>
            <button type="button" class="secondary callsign-popup-all-no"><?= htmlspecialchars($popupText('popup.all_no'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></button>
          </div>
        </div>
        <div class="callsign-popup-lock-box" hidden>
          <p><?= htmlspecialchars($popupText('popup.offer_lock'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p>
          <div class="row">
            <button type="button" class="callsign-popup-lock-yes"><?= htmlspecialchars($popupText('popup.lock_yes'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></button>
            <button type="button" class="secondary callsign-popup-lock-no"><?= htmlspecialchars($popupText('popup.lock_no'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></button>
          </div>
        </div>
      </section>
    </div>
  </div>
</div>
<script src="<?= $popupBase ?>/static/callsign-popup.js"></script>

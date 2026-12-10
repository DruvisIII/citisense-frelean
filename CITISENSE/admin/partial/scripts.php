<?php
/*
 * CitiSense admin — shared UI scripts and the reusable confirm dialog.
 * Include just before </body>, before any page-specific <script>.
 */
?>
<div class="cs-toast-region" id="csToastRegion" role="status" aria-live="polite"></div>

<div class="cs-modal cs-modal-sm" id="csConfirmModal" role="dialog" aria-modal="true" aria-labelledby="csConfirmTitle">
    <div class="cs-modal-dialog">
        <div class="cs-modal-body">
            <span class="cs-confirm-icon" id="csConfirmIcon"><i class="bi bi-question-lg" aria-hidden="true"></i></span>
            <h2 id="csConfirmTitle">Are you sure?</h2>
            <p class="cs-muted" id="csConfirmMessage"></p>
        </div>
        <div class="cs-modal-footer">
            <button type="button" class="cs-btn cs-btn-ghost" data-confirm-cancel>Cancel</button>
            <button type="button" class="cs-btn cs-btn-primary" data-confirm-ok>Confirm</button>
        </div>
    </div>
</div>

<script src="../js/citisense.js?v=<?= $csAssetVersion ?? "2.0" ?>"></script>
<script src="../js/keep-place.js?v=<?= $csAssetVersion ?? "2.0" ?>"></script>
<?php if (isset($navReportCounts) && is_array($navReportCounts)): ?>
<!-- Report counts when the page was made; js/report-live.js keeps them up to date. -->
<script type="application/json" id="csReportCounts"><?= json_encode($navReportCounts, JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<script src="../js/report-live.js?v=<?= $csAssetVersion ?? "2.0" ?>"></script>
<?php endif; ?>

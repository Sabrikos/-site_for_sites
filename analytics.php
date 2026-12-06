<?php
require_once __DIR__ . '/services/PublicAssets.php'; // Shared public-page analytics entry point. ?>
<link rel="stylesheet" href="<?= vegaAssetUrl('analytics-consent.css') ?>">
<?php require_once __DIR__ . '/services/AnalyticsConsentService.php'; ?>
<script src="<?= vegaAssetUrl('analytics-consent.js') ?>" data-consent-version="<?= htmlspecialchars(AnalyticsConsentService::VERSION, ENT_QUOTES, 'UTF-8') ?>" async></script>

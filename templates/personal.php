<?php

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/** @var \OCP\IL10N $l */
/** @var array $_ */
?>
<div id="paperless-direct-search-personal" class="section pds-settings">
	<h2><?php p($l->t('Paperless Direct Search')); ?></h2>
	<?php if (!$_['allowed']) { ?>
		<p class="settings-hint"><?php p($l->t('You are not allowed to use Paperless search.')); ?></p>
	<?php } elseif (!$_['configured']) { ?>
		<p class="settings-hint"><?php p($l->t('An administrator has not configured Paperless yet.')); ?></p>
	<?php } else { ?>
		<p class="settings-hint"><?php p($l->t('Enter your personal Paperless API token to search your documents from Nextcloud.')); ?></p>
		<noscript><p class="pds-help"><?php p($l->t('This page needs JavaScript. Without it nothing can be saved.')); ?></p></noscript>
		<?php if ($_['needsRenewal']) { ?>
			<p id="pds-token-state" class="pds-badge pds-badge--warn" role="status"><?php p($l->t('The server address changed. Please enter your token again.')); ?></p>
		<?php } elseif ($_['hasToken']) { ?>
			<p id="pds-token-state" class="pds-badge pds-badge--ok" role="status"><?php p($l->t('A token is saved.')); ?></p>
		<?php } else { ?>
			<p id="pds-token-state" class="pds-badge pds-badge--none" role="status"><?php p($l->t('No token saved.')); ?></p>
		<?php } ?>
		<?php if ($_['insecureTransport']) { ?>
			<div class="pds-notice" role="alert"><span aria-hidden="true">⚠</span>
				<p><strong><?php p($l->t('Unencrypted connection.')); ?></strong> <?php p($l->t('This connection is not encrypted (HTTP). Anyone listening on the network can read your token and your searches.')); ?></p>
			</div>
		<?php } ?>
		<form id="pds-personal-form" method="post" autocomplete="off" data-target="<?php p($_['targetUrl']); ?>">
			<?php if ($_['targetUrl'] !== '') { ?>
				<div class="pds-field">
					<p class="pds-help"><?php p($l->t('Your token and your searches are sent to this address:')); ?></p>
					<p><code id="pds-target" class="pds-target"><?php p($_['targetUrl']); ?></code></p>
				</div>
			<?php } ?>
			<div class="pds-field">
				<div class="pds-label-row">
					<label for="pds-token"><?php p($l->t('API token')); ?></label>
					<button type="button" id="pds-help-toggle" class="pds-iconbtn" aria-expanded="false"
						aria-controls="pds-token-help" title="<?php p($l->t('Where do I find my token?')); ?>">
						<svg width="20" height="20" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="10" fill="none" stroke="currentColor" stroke-width="2"/><path d="M12 11v6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/><circle cx="12" cy="7.5" r="1.3" fill="currentColor"/></svg>
						<span class="hidden-visually"><?php p($l->t('Where do I find my token?')); ?></span>
					</button>
				</div>
				<div id="pds-token-help" class="pds-info" hidden>
					<p><strong><?php p($l->t('How to find your token')); ?></strong></p>
					<ol>
						<li><?php p($l->t('Open Paperless and sign in.')); ?></li>
						<li><?php p($l->t('Click your name in the top right corner and choose “My Profile”.')); ?></li>
						<li><?php p($l->t('Next to “API Auth Token”, click the copy icon and paste the token here.')); ?></li>
					</ol>
					<p><?php p($l->t('Each person has exactly one token in Paperless; you cannot create more. Do not click “Regenerate auth token”: the old token stops working at once, also in other programs that already use it.')); ?></p>
				</div>
				<div class="pds-secret">
					<input type="password" id="pds-token" class="pds-input" autocomplete="off"
						maxlength="128" spellcheck="false" autocapitalize="off" autocorrect="off"
						data-gramm="false" data-gramm_editor="false" data-enable-grammarly="false" data-lt-active="false"
						placeholder="<?php p($l->t('Paste the token from Paperless')); ?>" aria-describedby="pds-token-note pds-token-rights" disabled>
					<button type="button" id="pds-token-reveal" class="pds-iconbtn" aria-pressed="false"
						aria-controls="pds-token" aria-label="<?php p($l->t('Show token')); ?>" title="<?php p($l->t('Show token')); ?>" disabled>
						<svg width="20" height="20" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/><circle cx="12" cy="12" r="3" fill="currentColor"/></svg>
					</button>
				</div>
				<p id="pds-token-note" class="pds-help"><?php p($l->t('For your safety the field stays empty even when a token is saved.')); ?></p>
				<p id="pds-token-rights" class="pds-help"><?php p($l->t('The token has all rights of its Paperless account. Recommended: use an account that may only view documents.')); ?></p>
			</div>
			<div class="pds-actions">
				<button type="submit" id="pds-token-save" class="primary" disabled><?php p($l->t('Save token')); ?></button>
				<button type="button" id="pds-delete" class="pds-danger" disabled><?php p($l->t('Remove token')); ?></button>
				<span id="pds-personal-status" class="pds-status" role="status"></span>
			</div>
		</form>
		<fieldset class="pds-group">
			<legend><?php p($l->t('Search')); ?></legend>
			<div class="pds-field">
				<input type="checkbox" id="pds-auto-search" class="checkbox" autocomplete="off"
					<?php if ($_['autoSearch']) { ?>checked="checked"<?php } ?>
					disabled aria-describedby="pds-auto-search-help">
				<label for="pds-auto-search"><?php p($l->t('Ask Paperless on every search')); ?></label>
				<p id="pds-auto-search-help" class="pds-help"><?php p($l->t('On: everything you type into the Nextcloud search is also sent to Paperless. Off: only searches that start with “pl:” are sent, for example “pl: invoice”.')); ?></p>
				<span id="pds-search-status" class="pds-status" role="status"></span>
			</div>
		</fieldset>
	<?php } ?>
</div>

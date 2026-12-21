<?php

// SPDX-FileCopyrightText: 2026 s20hubby
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/** @var \OCP\IL10N $l */
/** @var array $_ */
?>
<div id="paperless-direct-search-admin" class="section pds-settings">
	<h2><?php p($l->t('Paperless Direct Search')); ?></h2>
	<p class="settings-hint"><?php p($l->t('Search the full text of Paperless-ngx from Nextcloud. Results open in Paperless; nothing is copied.')); ?>
		<?php p($l->t('Each person enters their own Paperless token in their personal settings.')); ?></p>
	<?php if ($_['insecureTransport']) { ?>
		<div class="pds-notice" role="alert"><span aria-hidden="true">⚠</span>
			<p><strong><?php p($l->t('Unencrypted connection.')); ?></strong> <?php p($l->t('The connection to Paperless is not encrypted (HTTP). Anyone listening on the network can read the access tokens. Use an HTTPS address instead.')); ?></p>
		</div>
	<?php } ?>
	<form id="pds-admin-form" autocomplete="off">
		<fieldset class="pds-group">
			<legend><?php p($l->t('Connection')); ?></legend>
			<div class="pds-field">
				<div class="pds-label-row"><label for="pds-internal-url"><?php p($l->t('Internal Paperless URL')); ?></label></div>
				<input type="text" id="pds-internal-url" name="internalUrl" class="pds-input" maxlength="2048"
					placeholder="http://192.0.2.10:8000" value="<?php p($_['internalUrl']); ?>"
					aria-describedby="pds-internal-url-help" spellcheck="false" autocapitalize="off">
				<p id="pds-internal-url-help" class="pds-help"><?php p($l->t('The Nextcloud server queries Paperless at this address. It must be reachable from the server, not from the browser.')); ?></p>
			</div>
			<div class="pds-field">
				<div class="pds-label-row"><label for="pds-public-url"><?php p($l->t('Public Paperless URL')); ?> <span class="pds-optional"><?php p($l->t('(optional)')); ?></span></label></div>
				<input type="text" id="pds-public-url" name="publicUrl" class="pds-input" maxlength="2048"
					placeholder="https://paperless.example.org" value="<?php p($_['publicUrl']); ?>"
					aria-describedby="pds-public-url-help" spellcheck="false" autocapitalize="off">
				<p id="pds-public-url-help" class="pds-help"><?php p($l->t('Links to results are built with this address. Leave empty if it is the same as the internal one.')); ?></p>
			</div>
			<div class="pds-field">
				<input type="checkbox" id="pds-allow-local" name="allowLocal" class="checkbox"
					<?php if ($_['allowLocal']) { ?>checked="checked"<?php } ?>
					aria-describedby="pds-allow-local-help">
				<label for="pds-allow-local"><?php p($l->t('Allow this server to contact a local network address')); ?></label>
				<p id="pds-allow-local-help" class="pds-help"><?php p($l->t('Needed when Paperless runs in your local network (for example 192.168.x.x). Without it, Nextcloud blocks such addresses to prevent misuse.')); ?></p>
			</div>
		</fieldset>
		<fieldset class="pds-group">
			<legend><?php p($l->t('Access')); ?></legend>
			<p class="pds-help pds-intro"><?php p($l->t('Only members of these groups can use the Paperless search and save a token.')); ?> <?php p($l->t('What someone can see in Paperless is still decided by the permissions in Paperless.')); ?></p>
			<div class="pds-field">
				<div class="pds-label-row"><label for="pds-groups"><?php p($l->t('Allowed Nextcloud groups')); ?></label></div>
				<textarea id="pds-groups" name="groups" class="pds-textarea" rows="4" spellcheck="false"
					aria-describedby="pds-groups-help"><?php p(implode("\n", $_['groups'])); ?></textarea>
				<p id="pds-groups-help" class="pds-help"><?php p($l->t('One group ID per line, as shown under Accounts. Empty = everyone may search.')); ?></p>
			</div>
		</fieldset>
		<div class="pds-actions">
			<button type="submit" class="primary"><?php p($l->t('Save')); ?></button>
			<span id="pds-admin-status" class="pds-status" role="status"></span>
		</div>
	</form>
</div>

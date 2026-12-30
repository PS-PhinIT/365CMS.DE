<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
	exit;
}

if (!defined('CMS_ADMIN_SYSTEM_VIEW')) {
	exit;
}

$settings = $data['email_alerts'] ?? [];
$securityAlerts = is_array($data['security_alerts'] ?? null) ? $data['security_alerts'] : [];
$securitySnapshot = is_array($securityAlerts['snapshot'] ?? null) ? $securityAlerts['snapshot'] : [];
$securityLastRun = is_array($securityAlerts['last_run'] ?? null) ? $securityAlerts['last_run'] : [];
$securityLastSent = is_array($securityAlerts['last_sent'] ?? null) ? $securityAlerts['last_sent'] : [];
?>
<div class="page-header d-print-none">
	<div class="container-xl">
		<div class="row g-2 align-items-center">
			<div class="col">
				<div class="page-pretitle">Monitoring</div>
				<h1 class="page-title">Alarme</h1>
				<div class="text-secondary mt-1">Offene Alarme bestätigen, Alarm-Einstellungen festlegen und einen Testalarm auslösen; dazu Empfänger, Monitoring-Schwellen und Security-Alarmierung.</div>
			</div>
		</div>
	</div>
</div>

<div class="page-body">
	<div class="container-xl">
		<?php $alertData = $alert; $alertMarginClass = 'mb-4'; require __DIR__ . '/../partials/flash-alert.php'; ?>

		<?php require __DIR__ . '/subnav.php'; ?>

		<?php
		$alertOverview = is_array($data['alerts'] ?? null) ? $data['alerts'] : [];
		$alertRows = is_array($alertOverview['alerts'] ?? null) ? $alertOverview['alerts'] : [];
		$alertSettings = is_array($alertOverview['settings'] ?? null) ? $alertOverview['settings'] : [];
		$alertLabels = is_array($alertOverview['severity_labels'] ?? null) ? $alertOverview['severity_labels'] : [];
		$alertCanManage = !empty($alertOverview['can_manage']);
		$alertAvailable = !empty($alertOverview['available']);
		$alertBadges = ['critical' => 'bg-red text-red-fg', 'error' => 'bg-red-lt text-red', 'warning' => 'bg-yellow-lt text-yellow', 'info' => 'bg-azure-lt text-azure'];
		$alertEsc = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
		?>
		<div class="row row-cards mb-4">
			<div class="col-12">
				<div class="card">
					<div class="card-header">
						<h2 class="card-title">Offene Alarme</h2>
						<div class="card-actions text-secondary small">Zeiten in UTC</div>
					</div>
					<div class="card-body">
						<?php if (!$alertAvailable): ?>
							<div class="alert alert-info mb-0">Alarme sind nach dem Datenbank-Update auf Schema v28 verfügbar (<em>Updates</em> oder <code>php cli.php schema:update</code>).</div>
						<?php else: ?>
							<?php if (!empty($alertOverview['quiet_until'])): ?>
								<div class="alert alert-info">Schonfrist nach dem Upgrade bis <?php echo $alertEsc($alertOverview['quiet_until']); ?>: Zustände wie ein stehender Cron oder eine alte Sicherung erscheinen bis dahin nur hier und als Admin-Hinweis, nicht per Mail oder Webhook.</div>
							<?php endif; ?>
							<?php if ($alertRows === []): ?>
								<div class="text-secondary">Keine offenen oder unbestätigten Alarme.</div>
							<?php else: ?>
								<div class="table-responsive">
									<table class="table table-vcenter card-table">
										<thead>
											<tr>
												<th>Schwere</th>
												<th>Alarm</th>
												<th>Seit</th>
												<th>Zuletzt</th>
												<th class="text-end">Anzahl</th>
												<th>Stand</th>
												<th><span class="visually-hidden">Aktionen</span></th>
											</tr>
										</thead>
										<tbody>
										<?php foreach ($alertRows as $row): ?>
											<?php
											$severity = (string) ($row['severity'] ?? 'warning');
											$resolved = !empty($row['resolved_at']);
											$acknowledged = !empty($row['acknowledged_at']);
											?>
											<tr>
												<td><span class="badge <?php echo $alertEsc($alertBadges[$severity] ?? 'bg-secondary-lt'); ?>"><?php echo $alertEsc($alertLabels[$severity] ?? $severity); ?></span></td>
												<td>
													<div class="fw-semibold"><?php echo $alertEsc($row['title'] ?? ''); ?></div>
													<div class="text-secondary small"><code><?php echo $alertEsc($row['alert_key'] ?? ''); ?></code> · <?php echo $alertEsc($row['source'] ?? ''); ?></div>
													<div class="small mt-1"><?php echo $alertEsc($row['message'] ?? ''); ?></div>
												</td>
												<td class="text-nowrap small"><?php echo $alertEsc($row['first_raised_at'] ?? ''); ?></td>
												<td class="text-nowrap small"><?php echo $alertEsc($row['last_raised_at'] ?? ''); ?></td>
												<td class="text-end"><?php echo (int) ($row['occurrences'] ?? 0); ?><?php if ((int) ($row['suppressed_count'] ?? 0) > 0): ?><div class="text-secondary small"><?php echo (int) $row['suppressed_count']; ?> unterdrückt</div><?php endif; ?></td>
												<td class="small">
													<?php echo $resolved ? 'entwarnt ' . $alertEsc($row['resolved_at']) : 'offen'; ?>
													<?php if ($acknowledged): ?><div class="text-secondary">bestätigt <?php echo $alertEsc($row['acknowledged_at']); ?></div><?php endif; ?>
													<?php if (!empty($row['mail_failed'])): ?><div class="text-danger">Mail nicht zugestellt</div><?php endif; ?>
												</td>
												<td class="text-end">
													<?php if ($alertCanManage && !$acknowledged): ?>
														<form method="post" class="d-inline">
															<input type="hidden" name="csrf_token" value="<?php echo $alertEsc($csrfToken ?? ''); ?>">
															<input type="hidden" name="action" value="acknowledge_alert">
															<input type="hidden" name="alert_key" value="<?php echo $alertEsc($row['alert_key'] ?? ''); ?>">
															<button type="submit" class="btn btn-sm btn-outline-secondary">Bestätigen</button>
														</form>
													<?php endif; ?>
													<?php if ($alertCanManage && !$resolved): // Audit 4.3 ALERT-05: Entwarnen von Hand (zugleich bestätigen) ?>
														<form method="post" class="d-inline" data-confirm-title="Alarm entwarnen" data-confirm-message="Alarm <?php echo $alertEsc($row['alert_key'] ?? ''); ?> von Hand entwarnen und bestätigen? Der Zustand wird dabei nicht geprüft; besteht er weiter, meldet die Quelle ihn erneut." data-confirm-text="Entwarnen" data-confirm-class="btn-warning" data-confirm-status-class="bg-warning">
															<input type="hidden" name="csrf_token" value="<?php echo $alertEsc($csrfToken ?? ''); ?>">
															<input type="hidden" name="action" value="resolve_alert">
															<input type="hidden" name="alert_key" value="<?php echo $alertEsc($row['alert_key'] ?? ''); ?>">
															<button type="submit" class="btn btn-sm btn-outline-warning">Entwarnen</button>
														</form>
													<?php endif; ?>
												</td>
											</tr>
										<?php endforeach; ?>
										</tbody>
									</table>
								</div>
							<?php endif; ?>
						<?php endif; ?>
					</div>
				</div>
			</div>

			<div class="col-12 col-xl-8">
				<div class="card h-100">
					<div class="card-header"><h2 class="card-title">Alarm-Einstellungen</h2></div>
					<div class="card-body">
						<div class="text-secondary small mb-4">Gilt für alle Alarme. Empfänger und Mail-Schalter stehen unten bei der E-Mail-Konfiguration.<?php if (!$alertCanManage): ?> Ändern erfordert das Recht <code>manage_alerts</code>.<?php endif; ?></div>
						<form method="post">
							<input type="hidden" name="csrf_token" value="<?php echo $alertEsc($csrfToken ?? ''); ?>">
							<input type="hidden" name="action" value="save_alert_settings">
							<fieldset<?php echo $alertCanManage ? '' : ' disabled'; ?>>
								<div class="row">
									<?php foreach (['mail' => 'Mail ab', 'webhook' => 'Webhook ab'] as $channel => $label): ?>
										<?php $option = 'alerts.' . $channel . '_min_severity'; ?>
										<div class="col-md-6 mb-3">
											<label for="fld-alerts_<?php echo $channel; ?>_min_severity" class="form-label"><?php echo $label; ?></label>
											<select id="fld-alerts_<?php echo $channel; ?>_min_severity" class="form-select" name="alerts_<?php echo $channel; ?>_min_severity">
												<?php foreach ($alertLabels as $severity => $severityLabel): ?>
													<option value="<?php echo $alertEsc($severity); ?>"<?php echo ($alertSettings[$option] ?? 'warning') === $severity ? ' selected' : ''; ?>><?php echo $alertEsc($severityLabel); ?></option>
												<?php endforeach; ?>
											</select>
										</div>
									<?php endforeach; ?>
								</div>
								<div class="form-label">Cooldown je Schwere (Minuten, 5 bis 10 080)</div>
								<div class="row">
									<?php foreach (['critical', 'error', 'warning', 'info'] as $severity): ?>
										<?php $field = 'alerts_cooldown_minutes_' . $severity; ?>
										<div class="col-6 col-md-3 mb-3">
											<label for="fld-<?php echo $field; ?>" class="form-label small text-secondary"><?php echo $alertEsc($alertLabels[$severity] ?? $severity); ?></label>
											<input id="fld-<?php echo $field; ?>" class="form-control" type="number" min="5" max="10080" name="<?php echo $field; ?>" value="<?php echo $alertEsc($alertSettings['alerts.cooldown_minutes.' . $severity] ?? ''); ?>">
										</div>
									<?php endforeach; ?>
								</div>
								<div class="row">
									<div class="col-md-4 mb-3">
										<label for="fld-alerts_max_mails_per_hour" class="form-label">Höchstens Mails je Stunde</label>
										<input id="fld-alerts_max_mails_per_hour" class="form-control" type="number" min="1" max="500" name="alerts_max_mails_per_hour" value="<?php echo $alertEsc($alertSettings['alerts.max_mails_per_hour'] ?? ''); ?>">
									</div>
									<div class="col-md-4 mb-3">
										<label for="fld-alerts_backup_max_age_hours" class="form-label">Sicherung höchstens alt (Std.)</label>
										<input id="fld-alerts_backup_max_age_hours" class="form-control" type="number" min="1" max="720" name="alerts_backup_max_age_hours" value="<?php echo $alertEsc($alertSettings['alerts.backup_max_age_hours'] ?? ''); ?>">
									</div>
									<div class="col-md-4 mb-3">
										<label for="fld-alerts_mail_queue_max_age_minutes" class="form-label">Mail wartet höchstens (Min.)</label>
										<input id="fld-alerts_mail_queue_max_age_minutes" class="form-control" type="number" min="5" max="1440" name="alerts_mail_queue_max_age_minutes" value="<?php echo $alertEsc($alertSettings['alerts.mail_queue_max_age_minutes'] ?? ''); ?>">
									</div>
									<div class="col-md-4 mb-3">
										<label for="fld-alerts_lock_overdue_percent" class="form-label">Sperre überfällig ab (% der vorgesehenen Laufzeit, 0 = aus)</label>
										<input id="fld-alerts_lock_overdue_percent" class="form-control" type="number" min="0" max="1000" name="alerts_lock_overdue_percent" value="<?php echo $alertEsc($alertSettings['alerts.lock_overdue_percent'] ?? ''); ?>">
									</div>
								</div>
								<label class="form-check form-switch mb-4">
									<input class="form-check-input" type="checkbox" name="alerts_send_resolved" value="1"<?php echo ($alertSettings['alerts.send_resolved'] ?? '1') === '1' ? ' checked' : ''; ?>>
									<span class="form-check-label">Entwarnung per Mail nach Fehlern und kritischen Alarmen</span>
								</label>
								<button type="submit" class="btn btn-primary">Alarm-Einstellungen speichern</button>
							</fieldset>
						</form>
					</div>
				</div>
			</div>

			<div class="col-12 col-xl-4">
				<div class="card h-100">
					<div class="card-header"><h2 class="card-title">Testalarm</h2></div>
					<div class="card-body">
						<p class="text-secondary small">Löst den Alarm <code>system.test</code> aus und entwarnt ihn sofort. Er läuft über alle Kanäle wie ein echter Alarm, mit Mindestschwere und Mail-Budget; bei Fehler und Kritisch folgt eine Entwarnungsmail, der Admin-Hinweis bleibt bis zur Bestätigung.</p>
						<form method="post" class="d-flex flex-column gap-3">
							<input type="hidden" name="csrf_token" value="<?php echo $alertEsc($csrfToken ?? ''); ?>">
							<input type="hidden" name="action" value="send_test_alert">
							<fieldset class="d-flex flex-column gap-3"<?php echo $alertCanManage && $alertAvailable ? '' : ' disabled'; ?>>
								<div>
									<label for="fld-test_severity" class="form-label">Schwere</label>
									<select id="fld-test_severity" class="form-select" name="test_severity">
										<?php foreach ($alertLabels as $severity => $severityLabel): ?>
											<option value="<?php echo $alertEsc($severity); ?>"<?php echo $severity === 'warning' ? ' selected' : ''; ?>><?php echo $alertEsc($severityLabel); ?></option>
										<?php endforeach; ?>
									</select>
								</div>
								<div class="text-secondary small">Empfänger der Mail: <?php echo (int) ($alertOverview['recipients'] ?? 0); ?> gültige Adresse(n) aus „Empfänger-E-Mail“.</div>
								<button type="submit" class="btn btn-outline-primary">Testalarm auslösen</button>
							</fieldset>
						</form>
					</div>
				</div>
			</div>
		</div>

		<?php $alertPluginTypes = is_array($alertOverview['plugin_types'] ?? null) ? $alertOverview['plugin_types'] : []; ?>
		<div class="row row-cards mb-4">
			<div class="col-12">
				<div class="card">
					<div class="card-header"><h2 class="card-title">Plugin-Alarmtypen</h2></div>
					<div class="card-body">
						<?php if ($alertPluginTypes === []): ?>
							<div class="text-secondary">Kein aktives Plugin meldet Alarmtypen an (Filter <code>cms_alert_types</code>).</div>
						<?php else: ?>
							<div class="text-secondary small mb-4">Ausgeschaltete Typen nimmt die Alarmierung nicht an. Die Schwere ersetzt die des Plugins; Schwellen liest das Plugin mit <code>AlertService::threshold()</code>.<?php if (!$alertCanManage): ?> Ändern erfordert das Recht <code>manage_alerts</code>.<?php endif; ?></div>
							<form method="post">
								<input type="hidden" name="csrf_token" value="<?php echo $alertEsc($csrfToken ?? ''); ?>">
								<input type="hidden" name="action" value="save_plugin_alert_types">
								<fieldset<?php echo $alertCanManage ? '' : ' disabled'; ?>>
									<?php foreach ($alertPluginTypes as $alertSlug => $alertTypes): ?>
										<h3 class="h4 mb-2">Plugin <code><?php echo $alertEsc($alertSlug); ?></code></h3>
										<div class="table-responsive mb-4">
											<table class="table table-vcenter card-table">
												<thead><tr><th>Ein</th><th>Alarmtyp</th><th>Schwere</th><th>Schwellen</th></tr></thead>
												<tbody>
													<?php foreach ($alertTypes as $alertType): ?>
														<?php
														$alertTypeKey = (string) ($alertType['key'] ?? '');
														$alertField = 'plugin_alert[' . $alertTypeKey . ']';
														$alertId = 'fld-pa-' . preg_replace('/[^a-z0-9_-]/', '-', $alertTypeKey);
														?>
														<tr>
															<td>
																<label class="form-check form-switch m-0">
																	<input id="<?php echo $alertEsc($alertId); ?>-enabled" class="form-check-input" type="checkbox" name="<?php echo $alertEsc($alertField); ?>[enabled]" value="1"<?php echo !empty($alertType['enabled']) ? ' checked' : ''; ?> aria-label="<?php echo $alertEsc((string) ($alertType['label'] ?? '')); ?> einschalten">
																</label>
															</td>
															<td>
																<div class="fw-semibold"><?php echo $alertEsc($alertType['label'] ?? ''); ?></div>
																<div class="text-secondary small"><code><?php echo $alertEsc($alertTypeKey); ?></code><?php echo ($alertType['description'] ?? '') !== '' ? ' · ' . $alertEsc($alertType['description']) : ''; ?></div>
															</td>
															<td>
																<select id="<?php echo $alertEsc($alertId); ?>-severity" class="form-select" name="<?php echo $alertEsc($alertField); ?>[severity]" aria-label="Schwere für <?php echo $alertEsc((string) ($alertType['label'] ?? '')); ?>">
																	<?php foreach ($alertLabels as $severity => $severityLabel): ?>
																		<option value="<?php echo $alertEsc($severity); ?>"<?php echo ($alertType['severity'] ?? '') === $severity ? ' selected' : ''; ?>><?php echo $alertEsc($severityLabel); ?><?php echo ($alertType['default_severity'] ?? '') === $severity ? ' (Standard)' : ''; ?></option>
																	<?php endforeach; ?>
																</select>
															</td>
															<td>
																<?php $alertThresholds = is_array($alertType['thresholds'] ?? null) ? $alertType['thresholds'] : []; ?>
																<?php if ($alertThresholds === []): ?>
																	<span class="text-secondary">–</span>
																<?php endif; ?>
																<?php foreach ($alertThresholds as $alertName => $alertThreshold): ?>
																	<label for="<?php echo $alertEsc($alertId . '-' . $alertName); ?>" class="form-label small text-secondary mb-1"><?php echo $alertEsc($alertThreshold['label'] ?? $alertName); ?><?php echo ($alertThreshold['unit'] ?? '') !== '' ? ' (' . $alertEsc($alertThreshold['unit']) . ')' : ''; ?>, <?php echo (int) ($alertThreshold['min'] ?? 0); ?> bis <?php echo (int) ($alertThreshold['max'] ?? 0); ?></label>
																	<input id="<?php echo $alertEsc($alertId . '-' . $alertName); ?>" class="form-control mb-2" type="number" min="<?php echo (int) ($alertThreshold['min'] ?? 0); ?>" max="<?php echo (int) ($alertThreshold['max'] ?? 0); ?>" name="<?php echo $alertEsc($alertField); ?>[threshold][<?php echo $alertEsc($alertName); ?>]" value="<?php echo (int) ($alertThreshold['value'] ?? 0); ?>">
																<?php endforeach; ?>
															</td>
														</tr>
													<?php endforeach; ?>
												</tbody>
											</table>
										</div>
									<?php endforeach; ?>
									<button type="submit" class="btn btn-primary">Plugin-Alarmtypen speichern</button>
								</fieldset>
							</form>
						<?php endif; ?>
					</div>
				</div>
			</div>
		</div>

		<div class="row row-cards">
			<div class="col-12 col-xl-8">
				<div class="card h-100">
					<div class="card-header"><h2 class="card-title">E-Mail und Schwellen</h2></div>
					<div class="card-body">
						<div class="text-secondary small mb-4">Monitoring- und Security-Mails verwenden dieselbe Zieladresse und dieselbe bestehende Queue-/Mail-Infrastruktur. Die Auslösung bleibt read-only über den stündlichen Cron-Pfad; es werden keine Tokens in URLs eingebaut.<?php if (!$alertCanManage): ?> Ändern erfordert das Recht <code>manage_alerts</code>.<?php endif; ?></div>
						<form method="post">
							<input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken ?? ''); ?>">
							<input type="hidden" name="action" value="save_monitoring_alerts">
							<fieldset<?php echo $alertCanManage ? '' : ' disabled'; ?>>
								<label class="form-check form-switch mb-4">
									<input class="form-check-input" type="checkbox" name="monitor_email_notifications_enabled" value="1" <?php echo ($settings['monitor_email_notifications_enabled'] ?? '0') === '1' ? 'checked' : ''; ?>>
									<span class="form-check-label">Alarm-Mails aktivieren (Betrieb; Sicherheit über den eigenen Schalter unten)</span>
								</label>

								<div class="row">
									<div class="col-md-6">
										<div class="mb-3">
											<label for="fld-monitor_alert_email" class="form-label">Empfänger-E-Mail</label>
											<div class="form-hint mb-2">Bis zu fünf Adressen, durch Komma getrennt.</div>
											<input id="fld-monitor_alert_email" class="form-control" type="email" multiple name="monitor_alert_email" value="<?php echo htmlspecialchars((string)($settings['monitor_alert_email'] ?? '')); ?>">
										</div>
									</div>
									<div class="col-md-3">
										<div class="mb-3">
											<label for="fld-monitor_response_threshold_ms" class="form-label">Antwortzeit-Schwelle (ms)</label>
											<input id="fld-monitor_response_threshold_ms" class="form-control" type="number" min="100" name="monitor_response_threshold_ms" value="<?php echo htmlspecialchars((string)($settings['monitor_response_threshold_ms'] ?? '800')); ?>">
										</div>
									</div>
									<div class="col-md-3">
										<div class="mb-3">
											<label for="fld-monitor_disk_threshold_percent" class="form-label">Disk-Warnung ab (%)</label>
											<input id="fld-monitor_disk_threshold_percent" class="form-control" type="number" min="1" max="99" name="monitor_disk_threshold_percent" value="<?php echo htmlspecialchars((string)($settings['monitor_disk_threshold_percent'] ?? '85')); ?>">
										</div>
									</div>
								</div>

								<label class="form-check form-switch mb-3">
									<input class="form-check-input" type="checkbox" name="monitor_health_endpoint_enabled" value="1" <?php echo ($settings['monitor_health_endpoint_enabled'] ?? '0') === '1' ? 'checked' : ''; ?>>
									<span class="form-check-label">Lokalen Health-Endpunkt aktiv prüfen</span>
								</label>

								<div class="mb-4">
									<label for="fld-monitor_health_endpoint_path" class="form-label">Health-Endpunkt-Pfad</label>
									<div class="form-hint mb-2">Nur lokale Pfade wie <code>/health</code> oder <code>/status/health</code>. Der Health-Check ruft diesen Pfad real gegen die eigene Installation auf.</div>
									<input id="fld-monitor_health_endpoint_path" class="form-control" type="text" name="monitor_health_endpoint_path" value="<?php echo htmlspecialchars((string)($settings['monitor_health_endpoint_path'] ?? '/health')); ?>">
								</div>

								<hr class="my-4">

								<div class="d-flex align-items-start justify-content-between gap-3 flex-wrap mb-3">
									<div>
										<h2 class="card-title mb-1">Security-Alarmierung</h2>
										<div class="text-secondary small">Schwellenwert-basierte Mails für Login-Brute-Force, AntiSpam-Spitzen und Firewall-Blocks. Der Lauf verwendet die vorhandene Monitoring-Mail-Pipeline und den stündlichen Core-Cron.</div>
									</div>
									<span class="badge <?php echo !empty($securityAlerts['enabled']) ? 'bg-green-lt text-green' : 'bg-secondary-lt text-secondary'; ?>">
										<?php echo !empty($securityAlerts['enabled']) ? 'Aktiv' : 'Inaktiv'; ?>
									</span>
								</div>

								<label class="form-check form-switch mb-4">
									<input class="form-check-input" type="checkbox" name="security_email_notifications_enabled" value="1" <?php echo ($settings['security_email_notifications_enabled'] ?? '0') === '1' ? 'checked' : ''; ?>>
									<span class="form-check-label">Security-Alarmierung aktivieren</span>
								</label>

								<div class="row">
									<div class="col-md-4">
										<div class="mb-3">
											<label for="fld-security_alert_window_minutes" class="form-label">Betrachtungsfenster (Min.)</label>
											<input id="fld-security_alert_window_minutes" class="form-control" type="number" min="5" max="1440" name="security_alert_window_minutes" value="<?php echo htmlspecialchars((string)($settings['security_alert_window_minutes'] ?? '60')); ?>">
										</div>
									</div>
									<div class="col-md-4">
										<div class="mb-3">
											<label for="fld-security_alert_cooldown_minutes" class="form-label">Cooldown (Min.)</label>
											<input id="fld-security_alert_cooldown_minutes" class="form-control" type="number" min="15" max="10080" name="security_alert_cooldown_minutes" value="<?php echo htmlspecialchars((string)($settings['security_alert_cooldown_minutes'] ?? '180')); ?>">
										</div>
									</div>
								</div>

								<div class="row">
									<div class="col-md-4">
										<div class="mb-3">
											<label for="fld-security_alert_bruteforce_threshold" class="form-label">Login-Brute-Force ab</label>
											<input id="fld-security_alert_bruteforce_threshold" class="form-control" type="number" min="1" max="10000" name="security_alert_bruteforce_threshold" value="<?php echo htmlspecialchars((string)($settings['security_alert_bruteforce_threshold'] ?? '15')); ?>">
										</div>
									</div>
									<div class="col-md-4">
										<div class="mb-3">
											<label for="fld-security_alert_antispam_threshold" class="form-label">AntiSpam-Spitze ab</label>
											<input id="fld-security_alert_antispam_threshold" class="form-control" type="number" min="1" max="10000" name="security_alert_antispam_threshold" value="<?php echo htmlspecialchars((string)($settings['security_alert_antispam_threshold'] ?? '10')); ?>">
										</div>
									</div>
									<div class="col-md-4">
										<div class="mb-3">
											<label for="fld-security_alert_firewall_threshold" class="form-label">Firewall-Blocks ab</label>
											<input id="fld-security_alert_firewall_threshold" class="form-control" type="number" min="1" max="10000" name="security_alert_firewall_threshold" value="<?php echo htmlspecialchars((string)($settings['security_alert_firewall_threshold'] ?? '10')); ?>">
										</div>
									</div>
								</div>

								<button type="submit" class="btn btn-primary">Einstellungen speichern</button>
							</fieldset>
						</form>
					</div>
				</div>
			</div>

			<div class="col-12 col-xl-4">
				<div class="card mb-4">
					<div class="card-header"><h2 class="card-title">Test-E-Mail</h2></div>
					<div class="card-body">
						<p class="text-secondary small">Prüft direkt im Backend, ob die zentrale Mail-Implementierung des CMS Nachrichten an die konfigurierte Monitoring-Adresse versenden kann.</p>

						<form method="post" class="d-flex flex-column gap-3">
							<input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken ?? ''); ?>">
							<input type="hidden" name="action" value="send_monitoring_test_email">

							<div>
								<label for="fld-test_email_recipient" class="form-label">Test-E-Mail an</label>
								<input id="fld-test_email_recipient" class="form-control" type="email" name="test_email_recipient" value="<?php echo htmlspecialchars((string)(preg_split('/[\s,;]+/', (string)($settings['monitor_alert_email'] ?? ''), -1, PREG_SPLIT_NO_EMPTY)[0] ?? '')); ?>" placeholder="monitoring@example.com">
							</div>

							<button type="submit" class="btn btn-outline-primary">Test-E-Mail senden</button>
						</form>
					</div>
				</div>

				<div class="card h-100">
					<div class="card-header"><h2 class="card-title">Security-Alert-Status</h2></div>
					<div class="card-body">
						<div class="small text-secondary mb-3">Aktuelles Fenster: <?php echo (int)($securityAlerts['window_minutes'] ?? 60); ?> Minuten</div>
						<div class="list-group list-group-flush">
							<div class="list-group-item px-0 d-flex justify-content-between">
								<span>Login-Brute-Force</span>
								<strong><?php echo (int)($securitySnapshot['bruteforce']['count'] ?? 0); ?></strong>
							</div>
							<div class="list-group-item px-0 d-flex justify-content-between">
								<span>AntiSpam-Rejections</span>
								<strong><?php echo (int)($securitySnapshot['antispam']['count'] ?? 0); ?></strong>
							</div>
							<div class="list-group-item px-0 d-flex justify-content-between">
								<span>Firewall-Blocks</span>
								<strong><?php echo (int)($securitySnapshot['firewall']['count'] ?? 0); ?></strong>
							</div>
						</div>

						<div class="mt-4 small text-secondary">
							<div><strong>Letzter Scan:</strong> <?php echo htmlspecialchars((string)($securityLastRun['executed_at'] ?? 'Noch keiner')); ?></div>
							<div class="mt-1"><strong>Letzte Mail:</strong>
								<?php
								$lastSentTimes = [];
								foreach ($securityLastSent as $type => $entry) {
									if (!is_array($entry) || empty($entry['sent_at'])) {
										continue;
									}
									$lastSentTimes[] = (string)$entry['sent_at'] . ' (' . (string)$type . ')';
								}
								echo htmlspecialchars($lastSentTimes !== [] ? implode(', ', $lastSentTimes) : 'Noch keine', ENT_QUOTES, 'UTF-8');
								?>
							</div>
						</div>
					</div>
				</div>
			</div>
		</div>
	</div>
</div>

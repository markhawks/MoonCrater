<?php
declare(strict_types=1);

function onboardingDnsReason(array $dns): ?string
{
    if (!$dns['addresses']) return 'No address returned by the forward lookup';
    if (count($dns['confirmed']) > 1) return 'Multiple forward-confirmed reverse names';
    if (!$dns['confirmed']) return 'No forward-confirmed fully qualified reverse name';
    foreach ($dns['addresses'] as $names) {
        if (!$names) return 'At least one address has no reverse record';
        if ($names !== $dns['confirmed']) return 'Reverse names differ between addresses or from the confirmed name';
    }
    return array_diff($dns['forward'], $dns['confirmed']) ? 'Forward and reverse names differ' : null;
}

function onboardingRecordDnsChecks(PDO $pdo, array $hosts): void
{
    $upsert = $pdo->prepare("INSERT INTO onboarding_dns_anomalies (hostname, status, reason, details)
        VALUES (?, ?, ?, CAST(? AS jsonb)) ON CONFLICT (hostname) DO UPDATE
        SET status = EXCLUDED.status, reason = EXCLUDED.reason, details = EXCLUDED.details, last_checked_at = statement_timestamp()");
    $resolve = $pdo->prepare('DELETE FROM onboarding_dns_anomalies WHERE hostname = ?');
    foreach ($hosts as $host) {
        $dns = $host['dns'] ?? null;
        if ($dns === null || !$dns['complete']) continue;
        $details = json_encode($dns, JSON_THROW_ON_ERROR);
        $reason = onboardingDnsReason($dns);
        if ($reason === null) {
            $resolve->execute([$host['hostname']]);
        } else {
            $upsert->execute([$host['hostname'], $host['fqdn'] === null ? 'blocked' : 'review', $reason, $details]);
        }
    }
}

<?php
declare(strict_types=1);

const SATELLITE_EXPORT_KEY = '/etc/mooncrater/inventory-export-ssh-key';

function satellite_export_valid_name(string $name): bool
{
    return preg_match('/\Aexport_satellite_completo-[0-9]{8}(?:-[0-9]{4})?\.csv\z/', $name) === 1;
}

function satellite_export_ssh(string $command, int $maxBytes): string
{
    $profilePath = '/etc/mooncrater/onboarding-hammer.json';
    if (!is_readable(SATELLITE_EXPORT_KEY) || !is_readable($profilePath) || !function_exists('proc_open')) {
        throw new RuntimeException('Satellite export access is not configured.');
    }
    $profile = json_decode((string) file_get_contents($profilePath), true);
    $server = $profile['host'] ?? '';
    $account = $profile['user'] ?? '';
    if (!is_string($server) || !preg_match('/\A[a-z0-9][a-z0-9.-]*\z/i', $server)
        || !is_string($account) || !preg_match('/\A[a-z_][a-z0-9_-]*\z/i', $account)) {
        throw new RuntimeException('Invalid Satellite SSH profile.');
    }
    $process = proc_open([
        '/usr/bin/timeout', '15s', '/usr/bin/ssh', '-F', '/dev/null',
        '-o', 'BatchMode=yes', '-o', 'StrictHostKeyChecking=yes',
        '-o', 'UserKnownHostsFile=/etc/mooncrater/onboarding_known_hosts',
        '-o', 'IdentitiesOnly=yes', '-i', SATELLITE_EXPORT_KEY,
        $account . '@' . $server, $command,
    ], [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes);
    if (!is_resource($process)) throw new RuntimeException('Satellite SSH could not start.');
    $output = stream_get_contents($pipes[1], $maxBytes + 1);
    fclose($pipes[1]);
    if (proc_close($process) !== 0 || !is_string($output) || strlen($output) > $maxBytes) {
        throw new RuntimeException('Satellite SSH request failed or exceeded its size limit.');
    }
    return $output;
}

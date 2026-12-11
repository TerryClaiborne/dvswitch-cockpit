<?php
declare(strict_types=1);

// Optional additional local application root, configured by root outside the
// distributable application. No development paths or web-supplied roots.
function dc_p25d_trusted_file(string $path): bool {
    clearstatcache(true, $path);
    $s = @lstat($path);
    return is_array($s) && ($s['mode'] & 0170000) === 0100000 &&
        $s['uid'] === 0 && $s['nlink'] === 1 && ($s['mode'] & 0022) === 0;
}
function dc_p25d_roots(): array {
    $roots = ['/var/www/html/alltune2'];
    $file = '/etc/dvswitch-cockpit/alltune2-observer-root';
    if (dc_p25d_trusted_file($file)) {
        $root = trim((string)@file_get_contents($file, false, null, 0, 4096));
        if (preg_match('~^/[A-Za-z0-9_./-]+$~D', $root) && realpath($root) === $root && is_dir($root)) $roots[] = $root;
    }
    return array_values(array_unique($roots));
}
function dc_p25d_id(string $value): bool {
    return preg_match('/^[1-9][0-9]{0,7}$/D', $value) === 1 && (int)$value <= 16777215;
}
function dc_p25d_observation(string $root, string $proc = '/proc'): array {
    $path = $root . '/run/alltune2-p25d.state';
    if (!dc_p25d_trusted_file($path) || @filesize($path) > 4096) return [];
    $state = @parse_ini_file($path, false, INI_SCANNER_RAW);
    if (!is_array($state) || ($state['format'] ?? '') !== 'alltune2-observation-v1' || ($state['active'] ?? '') !== 'true') return [];
    $pid = (string)($state['pid'] ?? ''); $target = (string)($state['target'] ?? '');
    $ticks = (string)($state['start_ticks'] ?? ''); $mode = (string)($state['mode'] ?? '');
    if (!preg_match('/^[1-9][0-9]{0,9}$/D', $pid) || !preg_match('/^[1-9][0-9]{0,19}$/D', $ticks) || !dc_p25d_id($target) ||
        !in_array($mode, ['reflector','local_parrot'], true) || ($mode === 'local_parrot' && $target !== '10')) return [];
    $cmd = explode("\0", (string)@file_get_contents($proc . '/' . $pid . '/cmdline'));
    if (!in_array($cmd[0] ?? '', [$root.'/p25d/bin/p25d-arm64', $root.'/p25d/bin/p25d-amd64'], true) || ($cmd[1] ?? '') !== '--config' ||
        ($cmd[2] ?? '') !== $root.'/run/p25d-effective.ini') return [];
    $stat = (string)@file_get_contents($proc . '/' . $pid . '/stat');
    $end = strrpos($stat, ')');
    if ($end === false) return [];
    $fields = preg_split('/\s+/', trim(substr($stat, $end + 1)));
    // /proc/PID/stat field 22, after the executable's parenthesized name.
    if (($fields[19] ?? '') !== $ticks || in_array($fields[0] ?? '', ['Z','X','x'], true)) return [];
    return ['pid'=>$pid,'target'=>$target,'mode'=>$mode,'root'=>$root];
}
function dc_p25d_active_observation(?array $roots = null, string $proc = '/proc'): array {
    $found = [];
    foreach ($roots ?? dc_p25d_roots() as $root) {
        $s = dc_p25d_observation($root, $proc);
        if ($s) $found[] = $s;
    }
    // Never guess which of two simultaneous owners is authoritative.
    return count($found) === 1 ? $found[0] : [];
}
function dc_p25d_tail(string $path): array {
    if (!dc_p25d_trusted_file($path)) return [];
    $f = @fopen($path, 'rb');
    if (!$f) return [];
    $size = fstat($f)['size'] ?? 0;
    if ($size > 131072) { fseek($f, -131072, SEEK_END); fgets($f); }
    $raw = stream_get_contents($f, 131072); fclose($f);
    if (!is_string($raw)) return [];
    // Only complete lines: the backend can be writing while Cockpit polls.
    if (!str_ends_with($raw, "\n")) $raw = substr($raw, 0, (int)strrpos($raw, "\n"));
    return explode("\n", $raw);
}
function dc_p25d_rows(array $lines, string $tz): array {
    $rows = []; $open = [];
    foreach ($lines as $line) {
        if (!preg_match('/^(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d) P25 (RX|TX) (BEGIN|ID|DEST|END) (.*)$/D', $line, $m)) continue;
        [, $stamp, $dir, $event, $fields] = $m;
        try { $dt = new DateTimeImmutable($stamp, new DateTimeZone('UTC')); $display = $dt->setTimezone(new DateTimeZone($tz))->format('H:i:s M d'); } catch (Throwable $e) { continue; }
        if ($event === 'BEGIN' && preg_match('/^src=(unknown|[1-9][0-9]{0,7}) dst=([1-9][0-9]{0,7})$/D', $fields, $v) && dc_p25d_id($v[2]) && ($v[1] === 'unknown' || dc_p25d_id($v[1]))) {
            $row = dc_make_row($stamp, $display, 'P25', $v[1] === 'unknown' ? '--' : $v[1], 'TG '.$v[2], $dir === 'RX' ? 'Net' : 'LNet');
            $row['identity_confidence'] = $v[1] === 'unknown' ? 'p25d_unknown' : 'p25d_source_id';
            $rows[] = $row; $open[$dir] = count($rows)-1; continue;
        }
        if (!isset($open[$dir])) continue;
        $i = $open[$dir];
        if ($dir === 'RX' && $event === 'ID' && preg_match('/^src=([1-9][0-9]{0,7})$/D', $fields, $v) && dc_p25d_id($v[1])) {
            // Don't manufacture an identity or merge a second source into this row.
            if ($rows[$i]['callsign'] === '--') {
                $rows[$i]['callsign'] = $v[1]; $rows[$i]['identity_confidence'] = 'p25d_source_id';
                $rows[$i] = dc_enrich_row_identity($rows[$i]);
            }
        } elseif ($dir === 'RX' && $event === 'DEST' && preg_match('/^dst=([1-9][0-9]{0,7})$/D', $fields, $v) && dc_p25d_id($v[1])) {
            $rows[$i]['p25_received_destination'] = $v[1];
        } elseif ($event === 'END' && preg_match('/^frames=([0-9]{1,9})$/D', $fields, $v)) {
            $rows[$i]['dur'] = number_format((int)$v[1] * 0.02, 2, '.', ''); unset($open[$dir]);
        }
    }
    // An unidentified live stream can show activity but must not create a
    // fabricated last-heard station or an unreconcilable persisted history row.
    $rows = array_values(array_filter($rows, fn($r) => $r['callsign'] !== '--'));
    return array_slice(array_reverse($rows), 0, 60);
}
function dc_adapter_p25d(string $tz, ?array $roots = null, string $proc = '/proc'): array {
    $s = dc_p25d_active_observation($roots, $proc);
    $idle = dc_idle_adapter('P25'); $idle['adapter'] = 'p25d';
    if (!$s) return $idle;
    $root = $s['root']; $target = 'TG '.$s['target'];
    $rows = dc_p25d_rows(dc_p25d_tail($root.'/logs/p25d.log'), $tz);
    $last = '--';
    if ($s['mode'] === 'local_parrot') {
        foreach ($rows as &$r) { if ($r['src'] === 'Net' && $r['target'] === 'TG 10') { $r['src'] = 'Local'; $r['p25_local_echo'] = true; } }
        unset($r);
    }
    foreach ($rows as $r) { if (($r['src'] ?? '') === 'Net') { $last = $r['callsign_display'] ?? $r['callsign']; break; } }
    return ['adapter'=>'p25d','provider'=>'P25','network'=>'P25','connection_state'=>'Connected',
        'path_label'=>'P25D + direct USRP','target_display'=>$target,
        'target_note'=>$s['mode'] === 'local_parrot' ? '(native local Parrot; no reflector)' : '(native P25 reflector)',
        'last_heard'=>$last,'rows'=>$rows,'left_label'=>'Current Target','left_value'=>$target,
        'signal_epoch'=>time(),'observer_root'=>$root];
}
